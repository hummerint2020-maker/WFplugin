<?php
use PHPUnit\Framework\TestCase;
use WorkforceOne\Payroll\PayCalculator as C;
use WorkforceOne\Payroll\PayRules as R;

final class PayrollTest extends TestCase
{
    private const RULES = ['day_divisor' => 30, 'day_base' => 'gross', 'absence_days' => 1.0, 'overtime_rate' => 1.35, 'overtime_rate_off' => 2.0, 'max_deduction_days' => 0.0];
    private const RATE = ['basic' => 9000.0, 'allowances' => [['name' => 'Transport', 'amount' => 600.0], ['name' => 'Meals', 'amount' => 900.0]], 'effective_from' => '2026-01-01'];

    /** @param array<string,mixed> $f */
    private static function day(string $date, array $f = []): array
    {
        return $f + ['date' => $date, 'result' => 'Present', 'bucket' => 'Present', 'expected' => true, 'late_minutes' => 0, 'early_minutes' => 0,
            'net_minutes' => 480, 'missing_sign_out' => false, 'ot_actual' => 0, 'approved_early' => 0, 'sign_in' => '08:00', 'sign_out' => '16:00'];
    }

    public function testAFullMonthWithEveryKindOfDay(): void
    {
        $days = [
            self::day('2026-09-01'),
            self::day('2026-09-02', ['result' => 'Absent', 'bucket' => 'Absent', 'net_minutes' => 0]),
            self::day('2026-09-03', ['result' => 'Late', 'late_minutes' => 12, 'sign_in' => '08:12']),
            self::day('2026-09-06', ['early_minutes' => 20]),
            self::day('2026-09-07', ['early_minutes' => 30, 'approved_early' => 30]),
            self::day('2026-09-08', ['missing_sign_out' => true, 'net_minutes' => 0]),
            self::day('2026-09-09', ['result' => 'Leave', 'bucket' => 'Leave', 'expected' => false, 'net_minutes' => 0, 'leave_type' => 'Unpaid Leave', 'leave_paid' => 0]),
            self::day('2026-09-10', ['result' => 'Leave', 'bucket' => 'Leave', 'expected' => false, 'net_minutes' => 0, 'leave_type' => 'Sick Leave', 'leave_paid' => 50]),
            self::day('2026-09-13', ['result' => 'Leave', 'bucket' => 'Leave', 'expected' => false, 'net_minutes' => 0]),
            self::day('2026-09-14', ['ot_actual' => 90]),
            self::day('2026-09-11', ['result' => 'Off Day', 'bucket' => 'Off Day', 'expected' => false, 'ot_actual' => 240]),
        ];
        $p = C::month(self::RATE, self::RULES, $days, 480, '2026-09');
        $this->assertSame(350.0, $p['day_value']);
        $this->assertSame(10500.0, $p['earned']);
        $this->assertSame(350.0, $p['absence']['amount']);
        $this->assertSame([['date' => '2026-09-03', 'minutes' => 12, 'sign_in' => '08:12', 'amount' => 8.75]], $p['late']['days']);
        $this->assertSame(14.58, $p['early']['amount'], 'approved early leave is not deducted');
        $this->assertSame(['Unpaid Leave', 'Sick Leave'], array_keys($p['leave']['types']), 'leave without a request (planned) is paid');
        $this->assertSame(525.0, $p['leave']['amount']);
        $this->assertSame([88.59, 350.0], array_column($p['overtime']['days'], 'amount'), '× 1.35 on work days, × 2 on a day off');
        $this->assertSame([['date' => '2026-09-08', 'reason' => 'No Sign Out']], $p['review']);
        $this->assertSame(round(10500 + 438.59 - 350 - 8.75 - 14.58 - 525, 2), $p['net']);
        $this->assertSame(1, $p['stats']['absent_days']);
    }

    public function testRulesChangeTheFigures(): void
    {
        $days = [self::day('2026-09-02', ['result' => 'Absent', 'bucket' => 'Absent'])];
        $basicOnly = C::month(self::RATE, ['day_base' => 'basic'] + self::RULES, $days, 480, '2026-09');
        $this->assertSame(300.0, $basicOnly['absence']['amount'], 'a day\'s pay from the basic salary only');
        $twoDays = C::month(self::RATE, ['absence_days' => 2.0] + self::RULES, $days, 480, '2026-09');
        $this->assertSame(700.0, $twoDays['absence']['amount']);
        $by26 = C::month(self::RATE, ['day_divisor' => 26] + self::RULES, $days, 480, '2026-09');
        $this->assertSame(403.85, $by26['absence']['amount']);
    }

    public function testDeductionsCanBeCapped(): void
    {
        $days = [self::day('2026-09-02', ['result' => 'Absent']), self::day('2026-09-03', ['result' => 'Absent'])];
        $p = C::month(self::RATE, ['max_deduction_days' => 1.0] + self::RULES, $days, 480, '2026-09');
        $this->assertSame(700.0, $p['deductions_before_cap']);
        $this->assertSame(350.0, $p['deductions']);
        $this->assertSame(10150.0, $p['net']);
    }

    public function testAFirstSalaryStartingMidMonthPaysFromItsStart(): void
    {
        $rate = ['basic' => 6000.0, 'allowances' => [], 'effective_from' => '2026-09-16'];
        $days = [self::day('2026-09-02', ['result' => 'Absent']), self::day('2026-09-17', ['result' => 'Late', 'late_minutes' => 15])];
        $p = C::month($rate, self::RULES, $days, 480, '2026-09');
        $this->assertSame(['from' => '2026-09-16', 'to' => '2026-09-30', 'left' => false, 'days' => 15, 'rate' => 200.0, 'amount' => 3000.0], $p['prorated']);
        $this->assertSame([], $p['absence']['days'], 'days before the salary started are not counted');
        $this->assertSame(1, count($p['late']['days']));
        $this->assertSame(6000.0, C::month(['effective_from' => '2026-09-01'] + $rate, self::RULES, [], 480, '2026-09')['earned']);
        $feb = C::month(['basic' => 3000.0, 'allowances' => [], 'effective_from' => '2026-01-01'], self::RULES, [], 480, '2026-02');
        $this->assertSame(3000.0, $feb['earned'], 'a full month is the monthly pay, whatever its length');
    }

    public function testAnArchivedEmployeeIsPaidUpToTheLastWorkingDay(): void
    {
        $rate = ['basic' => 6000.0, 'allowances' => [], 'effective_from' => '2026-01-01', 'last_working_day' => '2026-09-20'];
        $days = [self::day('2026-09-10', ['late_minutes' => 30]), self::day('2026-09-22', ['result' => 'Absent'])];
        $p = C::month($rate, self::RULES, $days, 480, '2026-09');
        $this->assertSame(['from' => '2026-09-01', 'to' => '2026-09-20', 'left' => true, 'days' => 20, 'rate' => 200.0, 'amount' => 4000.0], $p['prorated']);
        $this->assertSame(1, count($p['late']['days']), 'days up to the last working day count');
        $this->assertSame([], $p['absence']['days'], 'days after it are not counted (not absent)');
        $this->assertSame(6000.0, C::month(['last_working_day' => '2026-10-02'] + $rate, self::RULES, [], 480, '2026-09')['earned'], 'leaving after the month: a full month');
        $this->assertNull(C::month(['last_working_day' => '2026-10-02'] + $rate, self::RULES, [], 480, '2026-09')['prorated']);
        $both = C::month(['effective_from' => '2026-09-11'] + $rate, self::RULES, [], 480, '2026-09');
        $this->assertSame(['from' => '2026-09-11', 'to' => '2026-09-20', 'left' => true, 'days' => 10, 'rate' => 200.0, 'amount' => 2000.0], $both['prorated'], 'joined and left in the same month');
        $this->assertSame(0.0, C::month(['effective_from' => '2026-09-25'] + $rate, self::RULES, [], 480, '2026-09')['earned'], 'left before the salary started: nothing');
    }

    public function testTheCapCoversAttendanceOnlyUnpaidLeaveIsDeductedInFull(): void
    {
        $days = [self::day('2026-09-02', ['result' => 'Absent', 'bucket' => 'Absent']), self::day('2026-09-03', ['result' => 'Absent', 'bucket' => 'Absent']),
            self::day('2026-09-09', ['result' => 'Leave', 'bucket' => 'Leave', 'expected' => false, 'leave_paid' => 0, 'leave_type' => 'Unpaid']), self::day('2026-09-10', ['result' => 'Leave', 'bucket' => 'Leave', 'expected' => false, 'leave_paid' => 0, 'leave_type' => 'Unpaid']),
            self::day('2026-09-11', ['result' => 'Leave', 'bucket' => 'Leave', 'expected' => false, 'leave_paid' => 0, 'leave_type' => 'Unpaid'])];
        $p = C::month(self::RATE, ['max_deduction_days' => 1.0] + self::RULES, $days, 480, '2026-09');
        $this->assertSame(700.0, $p['deductions_before_cap'], 'attendance only');
        $this->assertSame(350.0, $p['cap']);
        $this->assertSame(1050.0, $p['leave']['amount']);
        $this->assertSame(1400.0, $p['deductions'], 'the capped attendance plus the whole unpaid leave');
        $none = C::month(self::RATE, self::RULES, $days, 480, '2026-09');
        $this->assertSame(1750.0, $none['deductions']);
        $this->assertNull($none['cap']);
    }

    public function testJoiningMidMonthUsesTheMonthsRealDays(): void
    {
        $rate = ['basic' => 6200.0, 'allowances' => [], 'effective_from' => '2026-10-02'];
        $oct = C::month($rate, self::RULES, [], 480, '2026-10');
        $this->assertSame(200.0, $oct['prorated']['rate']);
        $this->assertSame(6000.0, $oct['earned'], '30 of 31 days');
        $feb = C::month(['basic' => 2800.0, 'effective_from' => '2027-02-02', 'allowances' => []], self::RULES, [], 480, '2027-02');
        $this->assertSame(100.0, $feb['prorated']['rate']);
        $this->assertSame(2700.0, $feb['earned'], '27 of 28 days');
        $mar = C::month(['basic' => 3100.0, 'effective_from' => '2027-03-02', 'allowances' => []], self::RULES, [], 480, '2027-03');
        $this->assertSame(3000.0, $mar['earned'], 'the same share of the month in a 31-day month');
    }

    public function testBonusesAndManualDeductionsAreOutsideTheCap(): void
    {
        $days = [self::day('2026-09-02', ['result' => 'Absent'])];
        $adj = [['id' => 1, 'kind' => 'bonus', 'amount' => 500.0, 'reason' => 'Project'], ['id' => 2, 'kind' => 'deduction', 'amount' => 100.0, 'reason' => 'Advance']];
        $p = C::month(self::RATE, ['max_deduction_days' => 0.5] + self::RULES, $days, 480, '2026-09', $adj);
        $this->assertSame(175.0, $p['deductions'], 'the cap applies to attendance');
        $this->assertSame(100.0, $p['manual']['amount']);
        $this->assertSame(275.0, $p['total_deductions']);
        $this->assertSame([['id' => 1, 'reason' => 'Project', 'amount' => 500.0]], $p['bonuses']['items']);
        $this->assertSame(10500.0 - 175 + 500 - 100, $p['net']);
        [$a, $e] = R::adjustment(['kind' => 'bonus', 'amount' => '50', 'reason' => ' Thanks ']);
        $this->assertSame(['kind' => 'bonus', 'amount' => 50.0, 'reason' => 'Thanks'], $a);
        $this->assertSame('adjust_amount', R::adjustment(['kind' => 'bonus', 'amount' => '0', 'reason' => 'x'])[1]);
        $this->assertSame('adjust_reason', R::adjustment(['kind' => 'deduction', 'amount' => '5', 'reason' => ' '])[1]);
        $this->assertSame('adjust_kind', R::adjustment(['kind' => 'gift', 'amount' => '5', 'reason' => 'x'])[1]);
    }

    public function testLateArrivalByTiers(): void
    {
        $tiers = [['after' => 10, 'days' => 0.25], ['after' => 30, 'days' => 0.5]];
        $this->assertSame(0.0, C::tier(10, $tiers), 'exactly 10 minutes is not more than 10');
        $this->assertSame(0.25, C::tier(12, $tiers));
        $this->assertSame(0.5, C::tier(31, $tiers));
        $days = [self::day('2026-09-03', ['result' => 'Late', 'late_minutes' => 12]), self::day('2026-09-04', ['result' => 'Late', 'late_minutes' => 45])];
        $p = C::month(self::RATE, ['late_mode' => 'tiers', 'late_tiers' => $tiers] + self::RULES, $days, 480, '2026-09');
        $this->assertSame([87.5, 175.0], array_column($p['late']['days'], 'amount'));
        [$r, $e] = R::rules(['currency' => 'EGP', 'day_divisor' => '30', 'day_base' => 'gross', 'absence_days' => '1', 'overtime_rate' => '1.35', 'overtime_rate_off' => '2', 'max_deduction_days' => '0',
            'late_mode' => 'tiers', 'late_tier_minutes' => ['30', '10', ''], 'late_tier_days' => ['0.5', '0.25', '']]);
        $this->assertNull($e);
        $this->assertSame([['after' => 10, 'days' => 0.25], ['after' => 30, 'days' => 0.5]], $r['late_tiers'], 'sorted by minutes');
        $base = ['currency' => 'EGP', 'day_divisor' => '30', 'day_base' => 'gross', 'absence_days' => '1', 'overtime_rate' => '1.35', 'overtime_rate_off' => '2', 'max_deduction_days' => '0'];
        $this->assertSame('tiers', R::rules($base + ['late_mode' => 'tiers'])[1], 'tiers need a row');
        $this->assertSame('tiers', R::rules($base + ['late_tier_minutes' => ['10', '10'], 'late_tier_days' => ['0.25', '0.5']])[1], 'each minutes value once');
        $this->assertSame('minute', R::rules($base)[0]['late_mode']);
    }

    public function testSalaryForm(): void
    {
        [$r, $e] = R::rate(['basic' => '9000', 'effective_from' => '2026-09-01', 'allowance_name' => ['Transport', '', 'Meals'], 'allowance_amount' => ['600', '', '900.5'], 'note' => 'x']);
        $this->assertNull($e);
        $this->assertSame([['name' => 'Transport', 'amount' => 600.0], ['name' => 'Meals', 'amount' => 900.5]], $r['allowances']);
        $this->assertSame('basic', R::rate(['basic' => '-1', 'effective_from' => '2026-09-01'])[1]);
        $this->assertSame('basic', R::rate(['basic' => 'abc', 'effective_from' => '2026-09-01'])[1]);
        $this->assertSame('date', R::rate(['basic' => '1', 'effective_from' => '2026-02-30'])[1]);
        $this->assertSame('allowance_name', R::rate(['basic' => '1', 'effective_from' => '2026-09-01', 'allowance_name' => [''], 'allowance_amount' => ['5']])[1]);
        $this->assertSame('allowance_amount', R::rate(['basic' => '1', 'effective_from' => '2026-09-01', 'allowance_name' => ['Bus'], 'allowance_amount' => ['-5']])[1]);
        $this->assertNotSame('', R::message('basic'));
    }

    public function testRulesForm(): void
    {
        $ok = ['currency' => 'egp', 'day_divisor' => '30', 'day_base' => 'gross', 'absence_days' => '1', 'overtime_rate' => '1.35', 'overtime_rate_off' => '2', 'max_deduction_days' => '0'];
        [$r, $e] = R::rules($ok);
        $this->assertNull($e);
        $this->assertSame('EGP', $r['currency']);
        foreach (['currency' => 'EG', 'day_divisor' => '0', 'day_base' => 'net', 'absence_days' => '9', 'overtime_rate' => '0.5', 'max_deduction_days' => '-1'] as $k => $bad) {
            $this->assertNotNull(R::rules([$k => $bad] + $ok)[1], $k);
        }
        $this->assertSame('day_divisor', array_keys(R::DEFAULTS)[1]);
        $this->assertSame('9,690.26', R::money(9690.26));
    }

    /** 3.31.228: a month that could not be read, and a bonus that was not saved, are said as such. */
    public function test_the_new_refusals_have_words(): void
    {
        $this->assertStringContainsString('could not be read', R::message('unread'));
        $this->assertStringContainsString('Nothing was closed', R::message('unread'));
        $this->assertStringContainsString('could not be saved', R::message('not_saved'));
    }

    /** @param array<int,float> $parts */
    private static function advance(array $parts, string $reason = 'Advance instalment', bool $rest = false): array
    {
        $p = [];
        foreach ($parts as $id => $amount) $p[] = ['id' => $id, 'amount' => $amount];
        return ['id' => 0, 'kind' => 'deduction', 'amount' => array_sum($parts), 'reason' => $reason, 'parts' => $p, 'rest' => $rest];
    }

    private static function absent(int $n, string $month = '2026-11', array $f = []): array
    {
        $out = [];
        for ($i = 1; $i <= $n; $i++) $out[] = self::day($month . '-' . str_pad((string) $i, 2, '0', STR_PAD_LEFT), $f + ['result' => 'Absent', 'bucket' => 'Absent', 'net_minutes' => 0, 'sign_in' => '', 'sign_out' => '']);
        return $out;
    }

    private static function pay(float $salary, array $days, array $adjust = [], array $rules = [], array $rate = [], string $month = '2026-11', ?string $today = '2026-12-05'): array
    {
        return C::month($rate + ['basic' => $salary, 'allowances' => [], 'effective_from' => '2020-01-01'], $rules + self::RULES, $days, 480, $month, $adjust, $today === null ? [] : ['today' => $today]);
    }

    /** Whatever the case, the lines of a payslip add up to its net. */
    private function assertAddsUp(array $p): void
    {
        $this->assertEqualsWithDelta($p['net'], $p['earned'] + $p['overtime']['amount'] + $p['bonuses']['amount'] - $p['total_deductions'], 0.001);
        $this->assertEqualsWithDelta($p['manual']['amount'], array_sum(array_column($p['manual']['items'], 'amount')), 0.001);
        $this->assertGreaterThanOrEqual(min(0, $p['before_advance']), $p['net'], 'an advance never brings the net below zero');
    }

    public function test_the_case_of_issue_122(): void
    {
        $lines = [self::advance([1 => 2500.0], 'first'), self::advance([2 => 2500.0, 3 => 2500.0, 4 => 2500.0], 'the rest', true)];
        $p = self::pay(6000.0, [self::day('2026-10-01')], $lines, [], ['last_working_day' => '2026-10-05'], '2026-10');
        $this->assertSame([967.75, 967.75, 0.0], [$p['earned'], $p['before_advance'], $p['net']]);
        $this->assertEquals(['due' => 10000.0, 'taken' => 967.75, 'left' => 9032.25], array_diff_key($p['advance'], ['open' => 1]));
        $this->assertCount(1, $p['manual']['items'], 'one that got nothing is not on the payslip');
        $this->assertEquals(['id' => 0, 'reason' => 'first', 'amount' => 967.75, 'instalment_id' => 1, 'part' => ['id' => 1, 'taken' => 967.75, 'of' => 2500.0], 'of' => 2500.0], $p['manual']['items'][0]);
        $this->assertAddsUp($p);
    }

    public function test_an_advance_the_pay_covers_is_as_before(): void
    {
        $p = self::pay(8000.0, [self::day('2026-11-02')], [['id' => 3, 'kind' => 'deduction', 'amount' => 100.0, 'reason' => 'Phone'], self::advance([1 => 750.0])]);
        $this->assertSame([7150.0, 850.0, 850.0], [$p['net'], $p['manual']['amount'], $p['total_deductions']]);
        $this->assertEquals([['id' => 3, 'reason' => 'Phone', 'amount' => 100.0], ['id' => 0, 'reason' => 'Advance instalment', 'amount' => 750.0, 'instalment_id' => 1]], $p['manual']['items']);
        $this->assertEquals([750.0, 0.0, []], [$p['advance']['taken'], $p['advance']['left'], $p['advance']['open']]);
        $this->assertAddsUp($p);
        $this->assertNull(self::pay(8000.0, [])['advance']);
    }

    public function test_a_deduction_by_hand_can_still_bring_it_below_zero(): void
    {
        $p = self::pay(1500.0, [self::day('2026-11-02')], [self::advance([1 => 750.0]), ['id' => 3, 'kind' => 'deduction', 'amount' => 2000.0, 'reason' => 'Laptop']]);
        $this->assertSame([-500.0, -500.0], [$p['before_advance'], $p['net']]);
        $this->assertEquals([0.0, 750.0], [$p['advance']['taken'], $p['advance']['left']], 'the advance is last, whatever the order given');
        $this->assertAddsUp($p);
    }

    public function test_a_month_with_no_attendance_is_zero(): void
    {
        $bonus = ['id' => 1, 'kind' => 'bonus', 'amount' => 500.0, 'reason' => 'Eid'];
        $leave = static function (int $paid) { return ['result' => 'Leave', 'bucket' => 'Leave', 'leave_type' => 'Leave', 'leave_paid' => $paid]; };
        foreach ([
            // days, adjustments, rules, the salary not paid, net
            '26 absent' => [self::absent(26), [], [], 1200.0, 0.0],
            'divisor 22' => [self::absent(26), [], ['day_divisor' => 22], 0.0, 0.0],
            'an absent day deducts 2' => [self::absent(26), [], ['absence_days' => 2.0], 0.0, 0.0],
            '...and one worked' => [array_merge(self::absent(25), [self::day('2026-11-26')]), [], ['absence_days' => 2.0], null, 0.0],
            'limit of 5 days' => [self::absent(26), [], ['max_deduction_days' => 5.0], 7500.0, 0.0],
            'leave at 0%' => [self::absent(26, '2026-11', $leave(0)), [], [], 1200.0, 0.0],
            'leave at 50%' => [self::absent(26, '2026-11', $leave(50)), [], [], null, 5100.0],
            '25 absent, 1 worked' => [array_merge(self::absent(25), [self::day('2026-11-26')]), [], [], null, 1500.0],
            'absence deducts nothing' => [self::absent(26), [], ['absence_days' => 0.0], null, 9000.0],
            'with a bonus and an advance' => [self::absent(26), [$bonus, self::advance([1 => 750.0])], [], 1200.0, 0.0],
            'with 300 carried' => [self::absent(26), [['id' => 2, 'kind' => 'bonus', 'amount' => 300.0, 'reason' => 'carried']], [], 1200.0, 300.0],
        ] as $case => [$days, $adjust, $rules, $unpaid, $net]) {
            $p = self::pay(9000.0, $days, $adjust, $rules);
            $this->assertSame($unpaid, $p['no_attendance']['amount'] ?? null, $case);
            $this->assertSame($net, $p['net'], $case);
            $this->assertAddsUp($p);
        }
        $this->assertEquals([500.0, 250.0], [($a = self::pay(9000.0, self::absent(26), [$bonus, self::advance([1 => 750.0])])['advance'])['taken'], $a['left']]);
    }

    /** Owner, 31 December 2026: what attendance and unpaid leave take is the salary at most; what is entered by hand still goes below. */
    public function test_attendance_takes_the_salary_at_most(): void
    {
        $worked = array_merge(self::absent(25), [self::day('2026-11-26')]);
        $p = self::pay(9000.0, $worked, [['id' => 1, 'kind' => 'bonus', 'amount' => 500.0, 'reason' => 'Eid'], self::advance([1 => 750.0])], ['absence_days' => 2.0]);
        $this->assertSame([6000.0, null, 500.0, 0.0], [$p['over_salary'], $p['no_attendance'], $p['before_advance'], $p['net']], 'a bonus is still paid');
        $this->assertAddsUp($p);
        $p = self::pay(9000.0, $worked, [['id' => 1, 'kind' => 'deduction', 'amount' => 200.0, 'reason' => 'Laptop']], ['absence_days' => 2.0]);
        $this->assertSame([6000.0, -200.0], [$p['over_salary'], $p['net']]);
        $this->assertAddsUp($p);
        $this->assertNull(self::pay(9000.0, self::absent(3))['over_salary']);
        $old = self::pay(9000.0, $worked, [], ['absence_days' => 2.0], [], '2026-11', null);
        $this->assertSame([null, -6000.0], [$old['over_salary'], $old['net']], 'a month closed before the rule');
    }

    public function test_the_rule_is_not_used_where_it_is_not_asked_for(): void
    {
        $p = self::pay(9000.0, self::absent(26), [], [], [], '2026-11', null);
        $this->assertSame(1200.0, $p['net'], 'a month closed before the rule');
        $this->assertArrayHasKey('no_attendance', $p);
        $this->assertSame(8700.0, self::pay(9000.0, self::absent(1), [], [], [], '2026-11', '2026-11-02')['net'], 'the month is still going on');
    }
}
