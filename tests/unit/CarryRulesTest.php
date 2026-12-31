<?php
use PHPUnit\Framework\TestCase;
use WorkforceOne\Leave\CarryRules;
use WorkforceOne\Leave\TypeRules;

/** Days carried into the next leave year follow the year they came from (3.31.234, docs/tasks/leave-carry.md). */
final class CarryRulesTest extends TestCase
{
    private static function year(float $total, float $used = 0.0, float $pending = 0.0, float $carried = 0.0): object
    {
        return (object) ['entitlement' => (string) $total, 'used' => (string) $used, 'pending' => (string) $pending, 'carried' => (string) $carried];
    }

    private static function type(string $mode, float $max = 0.0): array
    {
        return TypeRules::config(['carry_mode' => $mode, 'carry_max' => $max]);
    }

    public function testATypeThatCarriesNothing(): void
    {
        $this->assertFalse(CarryRules::on(self::type('none')));
        $this->assertFalse(CarryRules::on(self::type('max', 0)));
        $this->assertTrue(CarryRules::on(self::type('max', 0.5)));
        $this->assertTrue(CarryRules::on(self::type('all')));
    }

    public function testTheRuleAndTheYearsOwnDays(): void
    {
        $this->assertSame(10.0, CarryRules::rule(self::type('all'), self::year(21, 9, 2)));
        $this->assertSame(5.0, CarryRules::rule(self::type('max', 5), self::year(21, 9, 2)));
        $this->assertSame(0.0, CarryRules::rule(self::type('all'), null));
        $this->assertSame(0.0, CarryRules::rule(self::type('all'), self::year(21, 25)));   // taken past the balance
        $this->assertSame(21.0, CarryRules::own(self::year(26, 0, 0, 5)));
        $this->assertSame(0.0, CarryRules::own(self::year(3, 0, 0, 5)));
    }

    /** @return array<string,array{0:array,1:object,2:object,3:float,4:float}> type, the new year's row, the old year's figures now, days moved, carried after */
    public static function moves(): array
    {
        $row = static function (float $carried, ?float $cap = null, float $extra = 0.0): object { return (object) ['carried' => (string) $carried, 'carry_cap' => $cap === null ? null : (string) $cap, 'carry_extra' => (string) $extra]; };
        return [
            '10 left and carried, 5 more taken' => [self::type('all'), $row(10), self::year(21, 11, 5), -5.0, 5.0],
            'at most 5 carried of 10 left: 3 taken change nothing' => [self::type('max', 5), $row(5), self::year(21, 14), -3.0, 5.0],
            '... and 4 more leave 3' => [self::type('max', 5), $row(5), self::year(21, 18), -4.0, 3.0],
            'back again, up to the limit' => [self::type('max', 5), $row(3), self::year(21, 12), 6.0, 5.0],
            'waiting over New Year, then refused' => [self::type('all'), $row(5), self::year(21, 11), 5.0, 10.0],
            'taken past the balance: nothing is left to carry' => [self::type('all'), $row(3), self::year(21, 25), -7.0, 0.0],
            'half days' => [self::type('all'), $row(2.5), self::year(21, 19), -0.5, 2.0],
            'HR lets 3 through of 10 left: 2 taken of the other 7' => [self::type('all'), $row(3, 3.0), self::year(21, 13), -2.0, 3.0],
            '... until fewer are left' => [self::type('all'), $row(3, 3.0), self::year(21, 20), -9.0, 1.0],
            '... and back, never more than HR said' => [self::type('all'), $row(1, 3.0), self::year(21, 11), 9.0, 3.0],
            'HR gave none on purpose' => [self::type('all'), $row(0, 0.0), self::year(21, 11), 5.0, 0.0],
            'HR gave 3 on top of the 5 left' => [self::type('all'), $row(8, null, 3.0), self::year(21, 18), -2.0, 6.0],
            'from before, not checked: 5 too many stay 5 too many' => [self::type('all'), $row(10), self::year(21, 18), -2.0, 8.0],
            'from before, not checked: too few are not made fewer' => [self::type('all'), $row(2), self::year(21, 13), -2.0, 2.0],
            '... and days that come back are carried' => [self::type('all'), $row(2), self::year(21, 11), 2.0, 4.0],
            'a table without HR\'s columns yet' => [self::type('all'), (object) ['carried' => '10'], self::year(21, 16), -5.0, 5.0],
        ];
    }

    /** @dataProvider moves */
    public function testTheCarriedDaysFollow(array $type, object $row, object $year, float $moved, float $after): void
    {
        $this->assertSame($after, CarryRules::follow($type, $row, $year, $moved));
    }

    /** Asking for days and taking the request back, as often as one likes, leaves the carried days as they were. */
    public function testDaysTakenAndGivenBackChangeNothing(): void
    {
        foreach ([[self::type('all'), 10.0], [self::type('max', 5), 5.0]] as [$type, $rule]) {
            foreach ([0.0, 3.0, $rule, $rule + 4] as $carried) {
                $choice = CarryRules::choice($carried, $rule);
                $row = (object) ['carried' => $carried, 'carry_cap' => $choice['cap'], 'carry_extra' => $choice['extra']];
                foreach ([2.0, 7.0, 10.0] as $days) {
                    $row->carried = CarryRules::follow($type, $row, self::year(21, 11, $days), -$days);
                    $row->carried = CarryRules::follow($type, $row, self::year(21, 11), $days);
                    $this->assertSame($carried, $row->carried);
                }
            }
        }
    }

    /** @return array<string,array<int,mixed>> type, typed, the rule's number seen, the carried days shown, the rule now, saved now, code, carried, choice (null: as it was) */
    public static function forms(): array
    {
        $all = self::type('all');
        $max = self::type('max', 5);
        $none = self::type('none');
        $by = ['cap' => null, 'extra' => 0.0];
        return [
            'the year\'s days alone while days are carried (R47)' => [$all, null, null, null, 5.0, 5.0, 'carry_ask', 0.0, $by],
            'nothing carried yet, but the rule carries some' => [$all, '', null, null, 5.0, 0.0, 'carry_ask', 0.0, $by],
            'nothing carried and nothing to carry' => [$all, '', null, null, 0.0, 0.0, '', 0.0, $by],
            'the rule\'s number' => [$all, '5', 5.0, 0.0, 5.0, 0.0, '', 5.0, $by],
            'the rule\'s number, moved since the page was shown' => [$all, '10', 10.0, 10.0, 7.0, 10.0, '', 7.0, $by],
            'only the year\'s own days were changed: a wrong number is not HR\'s' => [$all, '10', 5.0, 10.0, 5.0, 10.0, '', 10.0, null],
            '... and one that moved meanwhile is not put back' => [$all, '10', 5.0, 10.0, 3.0, 8.0, '', 8.0, null],
            'more than the rule' => [$all, '8', 5.0, 5.0, 5.0, 5.0, '', 8.0, ['cap' => null, 'extra' => 3.0]],
            'less than the rule' => [$all, '3', 5.0, 5.0, 5.0, 5.0, '', 3.0, ['cap' => 3.0, 'extra' => 0.0]],
            'none on purpose' => [$all, '0', 5.0, 5.0, 5.0, 5.0, '', 0.0, ['cap' => 0.0, 'extra' => 0.0]],
            'over the type\'s limit' => [$max, '6', 5.0, 5.0, 5.0, 5.0, 'carry_max', 6.0, $by],
            '... already there before the limit was set: lowered' => [$max, '7', 5.0, 8.0, 5.0, 8.0, '', 7.0, ['cap' => null, 'extra' => 2.0]],
            'a type that carries nothing' => [$none, '3', null, null, 0.0, 0.0, 'carry_none', 3.0, $by],
            '... with days from before' => [$none, '3', null, 3.0, 0.0, 3.0, '', 3.0, null],
            'less than nothing' => [$all, '-4', null, null, 0.0, 0.0, '', 0.0, $by],
        ];
    }

    /** @dataProvider forms */
    public function testWhatHrsFormAsks(array $type, ?string $typed, ?float $seen, ?float $shown, float $rule, float $had, string $code, float $carried, ?array $choice): void
    {
        $this->assertSame(['code' => $code, 'carried' => $carried, 'choice' => $choice], CarryRules::posted($type, $typed, $seen, $shown, $rule, $had));
    }
}
