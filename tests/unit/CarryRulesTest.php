<?php
use PHPUnit\Framework\TestCase;
use WorkforceOne\Leave\CarryRules;
use WorkforceOne\Leave\TypeRules;

/** Days carried into the next leave year follow the year they came from (3.31.233, docs/tasks/leave-carry.md). */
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

    /** @return array<string,array{0:array,1:float,2:object,3:float,4:float}> type, carried, the year's figures now, days moved, carried after */
    public static function moves(): array
    {
        return [
            '10 left and carried, 5 more taken' => [self::type('all'), 10.0, self::year(21, 11, 5), -5.0, 5.0],
            'at most 5 carried of 10 left: 3 taken change nothing' => [self::type('max', 5), 5.0, self::year(21, 14), -3.0, 5.0],
            '... and 4 more leave 3' => [self::type('max', 5), 5.0, self::year(21, 18), -4.0, 3.0],
            'back again, up to the limit' => [self::type('max', 5), 3.0, self::year(21, 12), 6.0, 5.0],
            'waiting over New Year, then refused' => [self::type('all'), 5.0, self::year(21, 11), 5.0, 10.0],
            'HR wrote 8 where the rule gave 5: they move with it' => [self::type('all'), 8.0, self::year(21, 18), -2.0, 6.0],
            'HR wrote 2 where the rule gives 10: taking days does not touch them' => [self::type('all'), 2.0, self::year(21, 13), -2.0, 2.0],
            '... and days that come back are carried' => [self::type('all'), 2.0, self::year(21, 11), 2.0, 4.0],
            'taken past the balance: nothing is left to carry' => [self::type('all'), 3.0, self::year(21, 25), -7.0, 0.0],
            'half days' => [self::type('all'), 2.5, self::year(21, 19), -0.5, 2.0],
        ];
    }

    /** @dataProvider moves */
    public function testTheCarriedDaysFollow(array $type, float $carried, object $year, float $moved, float $after): void
    {
        $this->assertSame($after, CarryRules::follow($type, $carried, $year, $moved));
    }

    /** @return array<string,array{0:array,1:?string,2:?float,3:float,4:float,5:string,6:float,7:bool}> type, typed, seen, rule now, had, code, carried, kept */
    public static function forms(): array
    {
        $all = self::type('all');
        $max = self::type('max', 5);
        $none = self::type('none');
        return [
            'the year\'s days alone while days are carried (R47)' => [$all, null, null, 5.0, 5.0, 'carry_ask', 0.0, false],
            'nothing carried yet, but the rule carries some' => [$all, '', null, 5.0, 0.0, 'carry_ask', 0.0, false],
            'nothing carried and nothing to carry' => [$all, '', null, 0.0, 0.0, '', 0.0, false],
            'the rule\'s number' => [$all, '5', 5.0, 5.0, 0.0, '', 5.0, false],
            'the rule\'s number, moved since the page was shown' => [$all, '10', 10.0, 7.0, 10.0, '', 7.0, false],
            'a number of HR\'s own' => [$all, '8', 5.0, 5.0, 5.0, '', 8.0, true],
            'none on purpose' => [$all, '0', 5.0, 5.0, 5.0, '', 0.0, true],
            'over the type\'s limit' => [$max, '6', 5.0, 5.0, 5.0, 'carry_max', 6.0, false],
            '... already there before the limit was set: kept or lowered' => [$max, '7', 5.0, 5.0, 8.0, '', 7.0, true],
            'a type that carries nothing' => [$none, '3', null, 0.0, 0.0, 'carry_none', 3.0, false],
            '... with days from before' => [$none, '3', null, 0.0, 3.0, '', 3.0, true],
            'less than nothing' => [$all, '-4', null, 0.0, 0.0, '', 0.0, false],
        ];
    }

    /** @dataProvider forms */
    public function testWhatHrsFormAsks(array $type, ?string $typed, ?float $seen, float $rule, float $had, string $code, float $carried, bool $kept): void
    {
        $this->assertSame(['code' => $code, 'carried' => $carried, 'kept' => $kept], CarryRules::posted($type, $typed, $seen, $rule, $had));
    }
}
