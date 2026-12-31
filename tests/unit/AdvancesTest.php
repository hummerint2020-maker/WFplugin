<?php
use PHPUnit\Framework\TestCase;
use WorkforceOne\Payroll\Advances as A;

/** Salary advances (3.31.109): limits, checks, instalments. */
final class AdvancesTest extends TestCase
{
    public function testSettingsDefaults(): void
    {
        $this->assertSame(['months_salary' => 1.0, 'max_amount' => 0.0, 'max_instalments' => 12, 'one_open' => 1, 'min_service_months' => 0, 'max_moves' => 1], A::settings(null));
        $this->assertSame(0, A::settings(['max_moves' => 0])['max_moves'], '0 = no limit');
        $this->assertSame(60, A::settings(['max_instalments' => 500])['max_instalments']);
        $this->assertSame(0, A::settings(['one_open' => 0])['one_open']);
    }

    public function testLimit(): void
    {
        $s = A::settings(null);
        $this->assertSame(12000.0, A::limit(12000.0, $s), 'one month of salary');
        $this->assertSame(5000.0, A::limit(12000.0, ['max_amount' => 5000] + $s), 'the fixed most is lower');
        $this->assertNull(A::limit(null, $s), 'no salary on file and no fixed most');
        $this->assertSame(5000.0, A::limit(null, ['max_amount' => 5000] + $s));
        $this->assertTrue(is_infinite(A::limit(null, ['months_salary' => 0] + $s)), 'no limit at all');
        $this->assertSame(18000.0, A::limit(12000.0, ['months_salary' => 1.5] + $s));
    }

    public function testCheck(): void
    {
        $s = A::settings(null);
        $f = ['amount' => 8000.0, 'instalments' => 8, 'limit' => 12000.0, 'open' => false, 'service_months' => 36];
        $this->assertNull(A::check($f, $s));
        $this->assertSame('amount', A::check(['amount' => 0.0] + $f, $s));
        $this->assertSame('instalments', A::check(['instalments' => 13] + $f, $s));
        $this->assertSame('amount', A::check(['amount' => 0.03, 'instalments' => 4] + $f, $s), 'an instalment is at least one cent');
        $this->assertNull(A::check(['amount' => 0.04, 'instalments' => 4] + $f, $s));
        $this->assertSame('amount', A::check(['amount' => 10000000.0, 'limit' => INF] + $f, $s), 'more than the column holds');
        $this->assertSame('no_salary', A::check(['limit' => null] + $f, $s));
        $this->assertSame('limit', A::check(['amount' => 12000.01] + $f, $s));
        $this->assertNull(A::check(['amount' => 12000.0] + $f, $s), 'exactly the limit');
        $this->assertSame('open', A::check(['open' => true] + $f, $s));
        $this->assertNull(A::check(['open' => true] + $f, ['one_open' => 0] + $s));
        $this->assertSame('service', A::check(['service_months' => 2] + $f, ['min_service_months' => 3] + $s));
    }

    public function testSplitAddsUp(): void
    {
        $this->assertSame([1000.0, 1000.0, 1000.0, 1000.0, 1000.0, 1000.0, 1000.0, 1000.0], A::split(8000, 8));
        $p = A::split(1000, 3);
        $this->assertSame([333.33, 333.33, 333.34], $p);
        $this->assertSame(1000.0, round(array_sum($p), 2));
        $this->assertSame([5.1, 5.1], A::split(10.2, 2), 'whole cents, no float drift');
        $this->assertSame([0.0, 0.0, 0.0, 0.03], A::split(0.03, 4), 'the last one takes the rounding');
        $this->assertSame(1234.57, round(array_sum(A::split(1234.57, 7)), 2));
    }

    public function testMonthsStartTheMonthAfterPayment(): void
    {
        $this->assertSame(['2026-11', '2026-12', '2027-01'], A::months('2026-10-31', 3));
        $this->assertSame(['2026-02'], A::months('2026-01-31', 1), 'end of January: February');
        $this->assertSame('2027-02', A::after(['2026-12', '2027-01']));
    }

    public function testServiceMonths(): void
    {
        $this->assertSame(31, A::serviceMonths('2023-03-01 09:00:00', '2025-10-17'));
        $this->assertSame(0, A::serviceMonths('2026-10-01', '2026-10-17'));
    }

    /** @param array<int,float> $parts id => amount */
    private static function line(string $reason, array $parts, bool $rest = false): array
    {
        $out = [];
        foreach ($parts as $id => $amount) $out[] = ['id' => $id, 'amount' => $amount];
        return ['reason' => $reason, 'parts' => $out, 'rest' => $rest];
    }

    public function test_an_advance_takes_only_what_the_pay_covers(): void
    {
        $two = [self::line('late', [1 => 750.0]), self::line('this month', [2 => 750.0])];
        foreach ([[2000.0, 1500.0, [1, 2]], [1500.0, 1500.0, [1, 2]], [1499.99, 1499.99, [1, 2]], [750.0, 750.0, [1]], [0.01, 0.01, [1]], [0.0, 0.0, []], [-500.0, 0.0, []]] as [$pay, $taken, $ids]) {
            $c = A::cover($pay, $two);
            $this->assertSame([1500.0, $taken, round(1500 - $taken, 2)], [(float) $c['due'], (float) $c['taken'], (float) $c['left']], (string) $pay);
            $this->assertSame($ids, array_merge([], ...array_column($c['lines'], 'ids')), (string) $pay);
            $this->assertEqualsWithDelta($c['left'], array_sum(array_column($c['open'], 'amount')), 0.001);
            $this->assertEqualsWithDelta($c['taken'], array_sum(array_column($c['lines'], 'amount')), 0.001);
        }
        $c = A::cover(1000.0, $two);
        $this->assertNull($c['lines'][0]['part']);
        $this->assertEquals(['id' => 2, 'taken' => 250.0, 'of' => 750.0], $c['lines'][1]['part']);
        $this->assertEquals([['id' => 2, 'reason' => 'this month', 'amount' => 500.0]], $c['open']);
    }

    public function test_the_rest_of_someone_who_left_is_taken_as_far_as_it_goes(): void
    {
        $lines = [self::line('first', [5 => 2500.0]), self::line('the rest', [6 => 2500.0, 7 => 2500.0, 8 => 2500.0], true)];
        $c = A::cover(967.75, $lines);
        $this->assertEquals([['reason' => 'first', 'amount' => 967.75, 'ids' => [5], 'rest' => false, 'part' => ['id' => 5, 'taken' => 967.75, 'of' => 2500.0], 'of' => 2500.0]], $c['lines']);
        $this->assertEquals([['id' => 5, 'reason' => 'first', 'amount' => 1532.25], ['id' => 0, 'reason' => 'the rest', 'amount' => 7500.0]], $c['open']);
        $c = A::cover(6000.0, $lines);
        $this->assertSame([6, 7], $c['lines'][1]['ids'], 'one that got nothing is not on the payslip');
        $this->assertEquals(['id' => 7, 'taken' => 1000.0, 'of' => 2500.0], $c['lines'][1]['part']);
        $this->assertEquals(4000.0, $c['left']);
    }

    private static function row(int $id, float $amount, int $run, string $month = '2026-11', int $seq = 1, int $moved = 0, int $advance = 9): object
    {
        return (object) ['id' => (string) $id, 'advance_id' => (string) $advance, 'month' => $month, 'seq' => (string) $seq, 'amount' => number_format($amount, 2, '.', ''), 'moved' => (string) $moved, 'taken_run_id' => (string) $run];
    }

    public function test_reopening_joins_a_part_and_the_rest_of_it(): void
    {
        $j = A::rejoin([self::row(20, 1532.25, 0), self::row(5, 967.75, 7, '2026-11', 1, 1), self::row(6, 2500.0, 0, '2026-12', 2)], 7);
        $this->assertCount(1, $j);
        $this->assertSame('5', $j[0]['keep']->id, 'the first row stays');
        $this->assertEquals([2500.0, 1, ['20']], [$j[0]['amount'], $j[0]['moved'], array_column($j[0]['drop'], 'id')]);
        $this->assertSame([], A::rejoin([self::row(5, 967.75, 7), self::row(20, 1532.25, 8)], 7), 'a later month has the rest');
        $this->assertCount(1, A::rejoin([self::row(5, 967.75, 0), self::row(20, 1532.25, 8)], 8), 'and gives it back');
        $this->assertCount(2, A::rejoin([self::row(5, 1.0, 0), self::row(20, 2.0, 8), self::row(21, 3.0, 8)], 8)[0]['drop'], 'three months took one instalment');
        $this->assertSame([], A::rejoin([self::row(5, 967.75, 7), self::row(20, 1532.25, 0, '2027-04')], 7), 'the rest was moved');
        $this->assertSame([], A::rejoin([self::row(5, 100.0, 7), self::row(6, 100.0, 0, '2026-11', 1, 0, 10)], 7), 'another advance');
        $this->assertSame([], A::rejoin([self::row(5, 1.0, 0), self::row(6, 2.0, 0)], 7), 'nothing of this month');
    }

    /** 3.31.233 §13.2: what was missed first, then from the end. */
    public function test_which_instalments_a_payment_covers(): void
    {
        $rows = [self::row(11, 750, 0, '2026-12', 2), self::row(10, 750, 0, '2026-11', 1), self::row(13, 750, 0, '2027-02', 4), self::row(12, 750, 0, '2027-01', 3)];
        $closed = ['2026-11'];
        $this->assertEquals(['whole' => [10], 'part' => ['id' => 13, 'taken' => 250.0, 'of' => 750.0]], A::repay(1000.0, $rows, $closed));
        $this->assertEquals(['whole' => [10, 13, 12, 11], 'part' => null], A::repay(3000.0, $rows, $closed), 'all of it');
        $this->assertNull(A::repay(3000.01, $rows, $closed), 'more than is left');
        $this->assertEquals(['whole' => [], 'part' => ['id' => 10, 'taken' => 0.01, 'of' => 750.0]], A::repay(0.01, $rows, $closed));
        $this->assertEquals(['whole' => [13], 'part' => null], A::repay(750.0, $rows, []), 'nothing missed: from the end');
        $two = [self::row(10, 300, 0, '2026-10', 1), self::row(11, 750, 0, '2026-11', 2)];
        $this->assertSame([10, 11], A::repay(1050.0, $two, ['2026-10', '2026-11'])['whole'], 'the oldest first');
    }

    public function test_a_payment_is_not_a_payslip(): void
    {
        $this->assertSame([false, true, true, false], array_map([A::class, 'byPayslip'], [0, 1, 4999, A::OUTSIDE + 1]));
        $this->assertSame([], A::rejoin([self::row(5, 967.75, 7), self::row(20, 1532.25, A::OUTSIDE + 3)], 7), 'reopening the month leaves what was paid back');
        $this->assertCount(1, A::rejoin([self::row(5, 967.75, 0), self::row(20, 1532.25, A::OUTSIDE + 3)], A::OUTSIDE + 3), 'undoing it joins them');
    }
}
