<?php
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use WorkforceOne\Payroll\NoAttendance as N;

/** 3.31.232 (R7): a month in which nobody saw the employee at work. docs/tasks/net-below-zero.md §2.2 */
final class NoAttendanceTest extends TestCase
{
    /** @param array<string,mixed> $f */
    private static function day(string $result, array $f = [], string $date = '2026-11-10'): array
    {
        return $f + ['date' => $date, 'result' => $result, 'bucket' => $result, 'sign_in' => '', 'sign_out' => ''];
    }

    private static function absent(string $date = '2026-11-11'): array
    {
        return self::day('Absent', [], $date);
    }

    private static function zero(array $days, string $today = '2026-12-05', string $from = '2026-11-01', string $to = '2026-11-30', float $absence = 1.0): bool
    {
        return N::applies($days, $from, $to, $today, $absence);
    }

    public static function days(): array
    {
        return [
            // the day, zero when it is the only one, zero with an absent day beside it
            'absent' => [self::day('Absent'), true, true],
            'leave paid 0%' => [self::day('Leave', ['leave_paid' => 0]), true, true],
            'leave paid 1%' => [self::day('Leave', ['leave_paid' => 1]), false, false],
            'leave paid 50%' => [self::day('Leave', ['leave_paid' => 50]), false, false],
            'leave planned by a manager' => [self::day('Leave'), false, false],
            'on time' => [self::day('Present', ['sign_in' => '09:00', 'sign_out' => '17:00']), false, false],
            'late' => [self::day('Late', ['sign_in' => '10:00', 'sign_out' => '17:00']), false, false],
            'no Sign Out' => [self::day('Present', ['sign_in' => '09:00']), false, false],
            'only a Sign Out' => [self::day('Absent', ['sign_out' => '17:00']), false, false],
            'worked on a day off' => [self::day('Off Day', ['sign_in' => '09:00']), false, false],
            'worked on a holiday' => [self::day('Holiday', ['sign_in' => '09:00']), false, false],
            'worked with no plan' => [self::day('Not Scheduled', ['sign_in' => '09:00']), false, false],
            'mission' => [self::day('Business Trip'), false, false],
            'training' => [self::day('Training Course', ['bucket' => 'Business Trip']), false, false],
            'a type that needs no Sign In (a rest day)' => [self::day('Not Scheduled', ['planned_type' => 'Day Off']), false, true],
            'holiday' => [self::day('Holiday'), false, true],
            'day off with approved overtime, not worked' => [self::day('Off Day'), false, true],
            'no plan' => [self::day('Not Scheduled'), false, true],
        ];
    }

    #[DataProvider('days')]
    public function test_each_day(array $day, bool $alone, bool $with_absence): void
    {
        $this->assertSame($alone, self::zero([$day]), 'alone');
        $this->assertSame($with_absence, self::zero([self::absent(), $day]), 'with an absent day');
        $this->assertSame($with_absence, self::zero([$day, self::absent()]), 'in the other order');
    }

    public function test_no_days_at_all_is_not_zero(): void
    {
        $this->assertFalse(self::zero([]), 'attendance not tracked: nothing was missed');
    }

    public function test_it_waits_until_the_last_paid_day_has_passed(): void
    {
        $this->assertFalse(self::zero([self::absent()], '2026-11-12'));
        $this->assertFalse(self::zero([self::absent()], '2026-11-30'), 'the last day is today');
        $this->assertTrue(self::zero([self::absent()], '2026-12-01'));
        $this->assertTrue(self::zero([self::absent()], '2026-11-21', '2026-11-01', '2026-11-20'), 'they left on the 20th');
    }

    public function test_only_their_paid_days_count(): void
    {
        $in = self::day('Present', ['sign_in' => '09:00'], '2026-11-03');
        $this->assertTrue(self::zero([$in, self::absent()], '2026-12-05', '2026-11-10'), 'before the first paid day');
        $this->assertFalse(self::zero([self::absent('2026-11-03')], '2026-12-05', '2026-11-10'), 'nothing missed among the paid days');
        $this->assertFalse(self::zero([self::absent('2026-11-25')], '2026-12-05', '2026-11-01', '2026-11-20'), 'after the last working day');
    }

    public function test_not_where_absence_deducts_nothing(): void
    {
        $this->assertFalse(self::zero([self::absent()], '2026-12-05', '2026-11-01', '2026-11-30', 0.0));
        $this->assertTrue(self::zero([self::absent()], '2026-12-05', '2026-11-01', '2026-11-30', 0.5));
    }
}
