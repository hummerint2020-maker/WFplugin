<?php
use PHPUnit\Framework\TestCase;
use WorkforceOne\DayOffWork\DayOffRules as R;
use WorkforceOne\DayOffWork\DayOffSettings;
use WorkforceOne\Reports\DayMetrics;

/** Work on a day off (3.31.237, docs/tasks/work-on-day-off.md §6, §7): what can be asked for, what a worked day comes to, and the settings. */
final class DayOffRulesTest extends TestCase
{
    /** @return array<string,mixed> a Friday a week ahead that can be asked for */
    private function ok(array $over = []): array
    {
        return $over + ['date' => '2027-01-08', 'today' => '2027-01-01', 'now' => '10:00', 'start' => '09:00', 'end' => '15:00', 'reason' => 'Stock count', 'attendance' => true, 'from' => '', 'until' => '',
            'working_day' => false, 'holiday' => false, 'holidays' => true, 'rest_type' => false, 'leave' => '', 'overtime' => false, 'live' => false, 'type' => true, 'night_until' => '', 'reward' => 'day', 'min_minutes' => 240];
    }

    /** @return array<string,array{0:array<string,mixed>,1:string}> */
    public static function refusals(): array
    {
        return [
            'a day off' => [[], ''],
            'no day' => [['date' => ''], 'date'], 'a day that does not exist' => [['date' => '2027-02-30'], 'date'],
            'yesterday' => [['date' => '2026-12-31'], 'past'],
            'today, still to come' => [['date' => '2027-01-01'], ''],
            'today, already over' => [['date' => '2027-01-01', 'now' => '15:00'], 'over'],
            'today, one minute left' => [['date' => '2027-01-01', 'now' => '14:59', 'reward' => 'money'], ''],
            'today, too late for the minimum' => [['date' => '2027-01-01', 'now' => '11:01'], 'hours'], 'today, just enough left' => [['date' => '2027-01-01', 'now' => '11:00'], ''],
            'a year ahead' => [['date' => '2028-01-01'], ''], 'more than a year' => [['date' => '2028-01-02'], 'far'],
            'attendance off' => [['attendance' => false], 'attendance'],
            'before the first day' => [['from' => '2027-01-09'], 'employment'], 'on the first day' => [['from' => '2027-01-08'], ''],
            'after the last day' => [['until' => '2027-01-07'], 'employment'], 'on the last day' => [['until' => '2027-01-08'], ''],
            'asked already' => [['live' => true], 'live'],
            'on leave' => [['leave' => 'approved'], 'leave'], 'a leave waiting' => [['leave' => 'pending'], 'leave'],
            'a working day' => [['working_day' => true], 'working_day'],
            'a rest day that rotates' => [['working_day' => true, 'rest_type' => true], 'rest_type'],
            'a holiday on a working day' => [['working_day' => true, 'holiday' => true], ''],
            'holidays not allowed' => [['working_day' => true, 'holiday' => true, 'holidays' => false], 'holiday'],
            'a holiday on a day off, holidays not allowed' => [['holiday' => true, 'holidays' => false], 'holiday'],
            'overtime on that day' => [['overtime' => true], 'overtime'],
            'end before start' => [['start' => '15:00', 'end' => '09:00'], 'time'], 'the same time' => [['start' => '09:00', 'end' => '09:00'], 'time'],
            'past midnight' => [['start' => '20:00', 'end' => '02:00'], 'time'], 'not a time' => [['start' => '9'], 'time'], '24:00' => [['end' => '24:00'], 'time'],
            'the night shift before still runs' => [['night_until' => '09:00'], 'night'], '...ended' => [['night_until' => '08:59'], ''],
            'less than the minimum' => [['end' => '12:59'], 'hours'], 'exactly the minimum' => [['end' => '13:00'], ''],
            'money has no minimum' => [['end' => '09:30', 'reward' => 'money'], ''],
            'a type with no Sign In' => [['type' => false], 'type'],
            'no reason' => [['reason' => "  \n"], 'reason'],
        ];
    }

    /** @dataProvider refusals */
    public function test_refusal(array $over, string $code): void
    {
        $this->assertSame($code, R::refusal($this->ok($over)));
    }

    public function test_minutes_inside_the_asked_hours(): void
    {
        $d = '2027-01-08';
        $m = static function ($in, $out) use ($d) { return R::minutesInside($d, $in ? "$d $in" : null, $out ? (strlen($out) > 8 ? $out : "$d $out") : null, '09:00', '15:00'); };
        $this->assertSame(360, $m('09:00:00', '15:00:00'));
        $this->assertSame(360, $m('08:10:00', '17:30:00'), 'early in and late out add nothing');
        $this->assertSame(240, $m('10:00:00', '14:00:00'));
        $this->assertSame(239, $m('10:00:30', '14:00:00'), 'whole minutes');
        $this->assertSame(240, R::minutesInside($d, "$d 10:00:30", "$d 14:00:01", '09:00', '15:00', true), 'by the minute');
        $this->assertSame(0, $m('15:30:00', '17:00:00'));
        $this->assertSame(0, $m('07:00:00', '08:59:00'));
        $this->assertSame(0, $m('09:00:00', null));
        $this->assertSame(0, $m(null, '15:00:00'));
        $this->assertSame(360, $m('09:00:00', '2027-01-09 01:00:00'), 'a Sign Out after midnight');
    }

    /** The number the reports and Payroll use for the same day and hours. */
    public function test_the_minutes_are_the_reports_own(): void
    {
        $d = '2027-01-08';
        foreach ([['09:00:00', '15:00:00'], ['08:00:00', '12:31:40'], ['10:15:20', '16:00:00'], ['14:59:30', '15:00:10'], ['15:00:00', '18:00:00']] as [$in, $out]) {
            $ot = DayMetrics::offDayOvertime($d, "$d $in", "$d $out", [['start' => '09:00', 'end' => '15:00']]);
            $this->assertSame($ot['actual'], R::minutesInside($d, "$d $in", "$d $out", '09:00', '15:00'), "$in-$out");
        }
    }

    public function test_outcome(): void
    {
        foreach ([[239, 'short'], [240, 'day'], [241, 'day']] as [$min, $want]) $this->assertSame($want, R::outcome('day', $min, 240, 'x', 'y', false));
        $this->assertNull(R::outcome('day', 0, 240, null, null, false));
        $this->assertSame('no_show', R::outcome('day', 0, 240, null, null, true));
        $this->assertNull(R::outcome('day', 0, 240, 'x', null, false), 'still at work');
        $this->assertSame('open', R::outcome('day', 0, 240, 'x', null, true));
        $this->assertSame('open', R::outcome('money', 0, 0, null, 'y', true));
        $this->assertSame('paid', R::outcome('money', 1, 0, 'x', 'y', true));
        $this->assertSame('short', R::outcome('money', 0, 0, 'x', 'y', true));
    }

    public function test_last_day_over_months_and_years(): void
    {
        $this->assertSame('2027-03-09', R::lastDay('2027-01-08', 60));
        $this->assertSame('2027-01-30', R::lastDay('2026-12-01', 60));
        $this->assertSame('2028-02-29', R::lastDay('2027-12-31', 60));
        $this->assertSame('2028-12-30', R::lastDay('2027-12-31', 365));
    }

    public function test_pick_takes_the_nearest_end_first_and_covers_every_day(): void
    {
        $d = static function ($id, $to) { return (object) ['id' => $id, 'expires_on' => $to]; };
        $rows = [$d(1, '2027-03-01'), $d(2, '2027-02-01'), $d(3, '2027-02-01')];
        $this->assertSame(['2027-01-10' => 2], R::pick($rows, ['2027-01-10']));
        $this->assertSame(['2027-01-10' => 2, '2027-01-11' => 3, '2027-02-20' => 1], R::pick($rows, ['2027-02-20', '2027-01-11', '2027-01-10']));
        $this->assertSame(['2027-02-02' => 1], R::pick($rows, ['2027-02-02']), 'one that ends before the day cannot pay for it');
        $this->assertSame(['2027-02-01' => 2], R::pick($rows, ['2027-02-01']), 'its last day is still good');
        $this->assertNull(R::pick($rows, ['2027-02-02', '2027-02-03']));
        $this->assertNull(R::pick([], ['2027-01-10']));
        $this->assertSame(['2027-01-31' => 1, '2027-02-20' => 2], R::pick([$d(1, '2027-02-01'), $d(2, '2027-03-01')], ['2027-02-20', '2027-01-31']));
    }

    public function test_settings(): void
    {
        $this->assertSame(['reward' => 'day', 'min_hours' => 4.0, 'expire_days' => 60, 'holidays' => 1, 'manager_asks' => 1], DayOffSettings::config(false));
        $this->assertSame(['reward' => 'money', 'min_hours' => 4.0, 'expire_days' => 90, 'holidays' => 0, 'manager_asks' => 1], DayOffSettings::config(['reward' => 'money', 'min_hours' => 99, 'expire_days' => '90', 'holidays' => 0]));
        $this->assertSame(240, DayOffSettings::minMinutes(DayOffSettings::config(null)));
        $post = ['dow_reward' => 'day', 'dow_min_hours' => '4,5', 'dow_expire_days' => '30', 'dow_holidays' => '1'];
        $this->assertSame([['reward' => 'day', 'min_hours' => 4.5, 'expire_days' => 30, 'holidays' => 1, 'manager_asks' => 0], ''], DayOffSettings::fromPost($post));
        foreach (['', '0', '0.25', '12.25', '4.1', 'x', '-4'] as $bad) $this->assertSame('hours', DayOffSettings::fromPost(['dow_min_hours' => $bad] + $post)[1], $bad);
        foreach (['', '6', '366', '30.5', 'x'] as $bad) $this->assertSame('days', DayOffSettings::fromPost(['dow_expire_days' => $bad] + $post)[1], $bad);
        $this->assertSame('reward', DayOffSettings::fromPost(['dow_reward' => 'x'] + $post)[1]);
    }
}
