<?php
namespace WorkforceOne\Payroll;

if (!defined('ABSPATH')) exit;

/**
 * One employee's pay for a month, from their salary, the payroll rules and the report engine's
 * days (src/Reports/DayMetrics.php via report_days()). Pure: no WordPress calls.
 *
 * - Day value = (basic + allowances, or basic only) ÷ the day divisor (30 by default).
 *   Minute value = day value ÷ the minutes of the employee's working day (shift − break allowance).
 * - $rate['effective_from'] is when the employee's first salary started: if that is after the 1st,
 *   the month is paid for the days from it (monthly pay ÷ the month's real days × days, at most the
 *   full month) and days before it are not counted. The plugin passes the salary in effect on the month's last day.
 * - $rate['last_working_day'] (an archived employee, 3.31.90): the month is paid up to that day, the
 *   same way (monthly pay ÷ the month's real days × days, at most the full month), and days after it are
 *   not counted.
 * - Absent (a planned working day with no Sign In): absence days × day value.
 * - Late: the report's late minutes (counted from the shift start, only once past the grace), each
 *   minute at the minute value; or, by tiers, the share of a day of the highest tier passed
 *   (for example more than 15 minutes = 0.25 day).
 * - Early leave: the report's early minutes, less an approved Early Leave request that day.
 * - Leave: (100 − the leave type's paid %) of a day's value for each leave day; leave without a
 *   request (planned by a manager) is paid.
 * - Overtime: the approved overtime actually worked (inside approved windows) × the minute value ×
 *   the work-day rate, or the days-off rate on a day off or company holiday.
 * - Deductions for attendance (absence, late, early leave) can be capped at a number of days' value
 *   (0 = no cap); unpaid leave is always deducted in full.
 * - Bonuses and deductions added by hand (with a reason) are added or taken off as they are; the
 *   cap does not apply to them.
 * - Nobody saw them at work the whole month (NoAttendance, 3.31.232): the salary, less what was already deducted from it, is not paid.
 * - A salary advance comes last (Advances::cover(), 3.31.232): it takes what is left of the pay, never more.
 * - A day without a Sign Out counts as worked and is listed for review.
 * Every day's amount is rounded to 2 decimals; totals are sums of the rounded amounts.
 */
final class PayCalculator
{
    /**
     * @param array{basic:float,allowances:array<int,array{name:string,amount:float}>,effective_from:string,last_working_day?:string} $rate
     * @param array{day_divisor:int,day_base:string,absence_days:float,overtime_rate:float,overtime_rate_off:float,max_deduction_days:float} $rules
     * @param array<int,array<string,mixed>> $days report_days() rows of this employee and month (with off days), each
     *        with 'approved_early' (minutes) and, on leave days, 'leave_paid' (0–100) and 'leave_type'
     * @param int $dayMinutes minutes of the employee's working day
     * @param string $month 'Y-m'
     * @param array<int,array<string,mixed>> $adjustments bonuses and deductions added by hand (id, kind, amount, reason); and salary advance instalments, with
     *        'parts' (the id and the amount of each)
     * @param array{today?:string} $context today: the month is zero when nobody was present; without it that rule is not used (a month closed before the rule)
     * @return array<string,mixed>
     */
    public static function month(array $rate, array $rules, array $days, int $dayMinutes, string $month, array $adjustments = [], array $context = []): array
    {
        $basic = round((float) $rate['basic'], 2);
        $allowances = array_values(array_filter((array) $rate['allowances'], static function ($a) { return is_array($a) && (float) ($a['amount'] ?? 0) > 0; }));
        $allowTotal = round(array_sum(array_map(static function ($a) { return (float) $a['amount']; }, $allowances)), 2);
        $monthly = $basic + $allowTotal;
        $divisor = max(1, (int) $rules['day_divisor']);
        $dayValue = (($rules['day_base'] ?? 'gross') === 'basic' ? $basic : $monthly) / $divisor;
        $minuteValue = $dayMinutes > 0 ? $dayValue / $dayMinutes : 0.0;

        $first = $month . '-01';
        $last = gmdate('Y-m-t', (int) strtotime($first));
        $from = max($first, (string) $rate['effective_from']);
        $to = !empty($rate['last_working_day']) ? min($last, (string) $rate['last_working_day']) : $last;
        $earned = $monthly;
        $prorated = null;
        if ($to < $from) {
            $earned = 0.0;
            $prorated = ['from' => $from, 'to' => $to, 'left' => true, 'days' => 0, 'amount' => 0.0];
        } elseif ($from > $first || $to < $last) {
            $paidDays = (int) ((strtotime($to) - strtotime($from)) / 86400) + 1;
            $daysInMonth = (int) gmdate('t', (int) strtotime($first));
            $rateDay = round($monthly / $daysInMonth, 2);
            $earned = min($monthly, round($rateDay * $paidDays, 2));
            $prorated = ['from' => $from, 'to' => $to, 'left' => $to < $last, 'days' => $paidDays, 'rate' => $rateDay, 'amount' => $earned];
        }

        $out = [
            'basic' => $basic, 'allowances' => $allowances, 'allowances_total' => $allowTotal, 'monthly' => round($monthly, 2),
            'earned' => round($earned, 2), 'prorated' => $prorated,
            'day_value' => round($dayValue, 2), 'minute_value' => $minuteValue, 'day_minutes' => $dayMinutes,
            'absence' => ['days' => [], 'amount' => 0.0],
            'late' => ['days' => [], 'minutes' => 0, 'amount' => 0.0],
            'early' => ['days' => [], 'minutes' => 0, 'amount' => 0.0],
            'leave' => ['days' => [], 'types' => [], 'amount' => 0.0],
            'overtime' => ['days' => [], 'minutes' => 0, 'amount' => 0.0],
            'review' => [],
            'stats' => ['worked_days' => 0, 'expected_days' => 0, 'late_days' => 0, 'absent_days' => 0, 'leave_days' => 0],
        ];
        foreach ($days as $d) {
            $date = (string) $d['date'];
            if ($date < $from || $date > $to) continue;
            $off = $d['result'] === 'Off Day' || $d['result'] === 'Holiday';
            if (!empty($d['expected'])) $out['stats']['expected_days']++;
            if (!empty($d['expected']) && ((int) ($d['net_minutes'] ?? 0) > 0 || !empty($d['missing_sign_out']))) $out['stats']['worked_days']++;

            if ($d['result'] === 'Absent') {
                $amount = round($dayValue * (float) $rules['absence_days'], 2);
                $out['absence']['days'][] = ['date' => $date, 'amount' => $amount];
                $out['absence']['amount'] += $amount;
                $out['stats']['absent_days']++;
            }
            $late = (int) ($d['late_minutes'] ?? 0);
            if ($late > 0) {
                $amount = round(($rules['late_mode'] ?? 'minute') === 'tiers' ? $dayValue * self::tier($late, (array) ($rules['late_tiers'] ?? [])) : $late * $minuteValue, 2);
                $out['late']['days'][] = ['date' => $date, 'minutes' => $late, 'sign_in' => (string) ($d['sign_in'] ?? ''), 'amount' => $amount];
                $out['late']['minutes'] += $late;
                $out['late']['amount'] += $amount;
                $out['stats']['late_days']++;
            }
            $early = max(0, (int) ($d['early_minutes'] ?? 0) - (int) ($d['approved_early'] ?? 0));
            if ($early > 0) {
                $amount = round($early * $minuteValue, 2);
                $out['early']['days'][] = ['date' => $date, 'minutes' => $early, 'sign_out' => (string) ($d['sign_out'] ?? ''), 'amount' => $amount];
                $out['early']['minutes'] += $early;
                $out['early']['amount'] += $amount;
            }
            if (($d['bucket'] ?? '') === 'Leave') {
                $out['stats']['leave_days']++;
                $paid = max(0, min(100, (int) ($d['leave_paid'] ?? 100)));
                if ($paid < 100) {
                    $amount = round($dayValue * (100 - $paid) / 100, 2);
                    $type = (string) ($d['leave_type'] ?? 'Leave');
                    $out['leave']['days'][] = ['date' => $date, 'type' => $type, 'paid' => $paid, 'amount' => $amount];
                    $out['leave']['amount'] += $amount;
                    $t = $out['leave']['types'][$type] ?? ['days' => 0, 'paid' => $paid, 'amount' => 0.0, 'dates' => []];
                    $t['days']++; $t['amount'] = round($t['amount'] + $amount, 2); $t['dates'][] = $date;
                    $out['leave']['types'][$type] = $t;
                }
            }
            $ot = (int) ($d['ot_actual'] ?? 0);
            if ($ot > 0) {
                $factor = $off ? (float) $rules['overtime_rate_off'] : (float) $rules['overtime_rate'];
                $amount = round($ot * $minuteValue * $factor, 2);
                $out['overtime']['days'][] = ['date' => $date, 'minutes' => $ot, 'off' => $off, 'rate' => $factor, 'amount' => $amount];
                $out['overtime']['minutes'] += $ot;
                $out['overtime']['amount'] += $amount;
            }
            if (!empty($d['missing_sign_out'])) $out['review'][] = ['date' => $date, 'reason' => 'No Sign Out'];
        }
        foreach (['absence', 'late', 'early', 'leave', 'overtime'] as $k) $out[$k]['amount'] = round($out[$k]['amount'], 2);

        $attendance = round($out['absence']['amount'] + $out['late']['amount'] + $out['early']['amount'], 2);
        $cap = (float) $rules['max_deduction_days'] > 0 ? round($dayValue * (float) $rules['max_deduction_days'], 2) : null;
        $out['deductions_before_cap'] = $attendance;
        $out['cap'] = $cap !== null && $attendance > $cap ? $cap : null;
        $out['deductions'] = round(($out['cap'] ?? $attendance) + $out['leave']['amount'], 2);
        $out['bonuses'] = ['items' => [], 'amount' => 0.0];
        $out['manual'] = ['items' => [], 'amount' => 0.0];
        $advances = [];
        foreach ($adjustments as $a) {
            if (!empty($a['parts'])) { $advances[] = $a; continue; }
            $key = $a['kind'] === 'bonus' ? 'bonuses' : 'manual';
            $amount = round(max(0, (float) $a['amount']), 2);
            $out[$key]['items'][] = ['id' => (int) ($a['id'] ?? 0), 'reason' => (string) $a['reason'], 'amount' => $amount];
            $out[$key]['amount'] = round($out[$key]['amount'] + $amount, 2);
        }
        // The key is there from 3.31.232 on: a payslip without it was closed before the rule, and a correction of its month does not use it.
        $salary = round($out['earned'] - $out['deductions'], 2);
        // Absence, lateness and unpaid leave take the salary at most (owner): one day at work never leaves somebody owing more than no day at all.
        $out['over_salary'] = isset($context['today']) && $salary < 0 ? -$salary : null;
        if ($out['over_salary'] !== null) $salary = 0.0;
        $out['no_attendance'] = isset($context['today']) && $out['earned'] > 0 && NoAttendance::applies($days, $from, $to, (string) $context['today'], (float) $rules['absence_days']) ? ['amount' => $salary] : null;
        $none = $out['no_attendance']['amount'] ?? 0.0;
        $out['before_advance'] = round($salary - $none + $out['overtime']['amount'] + $out['bonuses']['amount'] - $out['manual']['amount'], 2);
        $out['advance'] = null;
        if ($advances) {
            $c = Advances::cover($out['before_advance'], $advances);
            $out['advance'] = ['due' => $c['due'], 'taken' => $c['taken'], 'left' => $c['left'], 'open' => $c['open']];
            foreach ($c['lines'] as $l) {
                $out['manual']['items'][] = ['id' => 0, 'reason' => $l['reason'], 'amount' => $l['amount']] + ($l['rest'] ? ['instalment_ids' => $l['ids']] : ['instalment_id' => $l['ids'][0]]) + ($l['part'] ? ['part' => $l['part']] : []) + (isset($l['of']) ? ['of' => $l['of']] : []);
            }
            $out['manual']['amount'] = round($out['manual']['amount'] + $c['taken'], 2);
        }
        $out['total_deductions'] = round($out['deductions'] - ($out['over_salary'] ?? 0.0) + $none + $out['manual']['amount'], 2);
        $out['net'] = round($out['before_advance'] - ($out['advance']['taken'] ?? 0.0), 2);
        return $out;
    }

    /**
     * Share of a day for a number of late minutes: the highest tier whose minutes are passed.
     * @param array<int,array{after:int,days:float}> $tiers
     */
    public static function tier(int $minutes, array $tiers): float
    {
        $share = 0.0;
        foreach ($tiers as $t) {
            if ($minutes > (int) $t['after']) $share = max($share, (float) $t['days']);
        }
        return $share;
    }

    /** 90 → "1:30". */
    public static function hm(int $minutes): string
    {
        return intdiv($minutes, 60) . ':' . str_pad((string) ($minutes % 60), 2, '0', STR_PAD_LEFT);
    }
}
