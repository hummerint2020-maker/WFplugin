<?php
namespace WorkforceOne\Payroll;

if (!defined('ABSPATH')) exit;

/**
 * Whether nobody saw the employee at work for a whole month, so that the salary of the month is zero (3.31.233, owner's decision R7;
 * docs/tasks/net-below-zero.md §2.2). Pure: no WordPress calls.
 *
 * Only their paid days count: from the first salary's start to the last working day.
 * - Present: a Sign In or a Sign Out on any day (a day off and a holiday too).
 * - Not zero either: leave paid above 0% (or planned by a manager without a request), a mission or training.
 * - Missed: absent, or leave paid at 0%. Every other day says nothing: a holiday, a day off, no plan, a planned type that needs no Sign In (a "Day Off" of a
 *   company with rotating rest days is one). A month with nothing missed is paid as always.
 */
final class NoAttendance
{
    /**
     * @param array<int,array<string,mixed>> $days report_days() rows of the employee, with 'leave_paid' on leave days that have a request
     * @param string $from the first paid day @param string $to the last paid day @param string $today
     */
    public static function applies(array $days, string $from, string $to, string $today, float $absence_days): bool
    {
        if ($absence_days <= 0) return false;   // the company chose that an absent day deducts nothing
        if ($to >= $today) return false;        // somebody may still come
        $missed = false;
        foreach ($days as $d) {
            $date = (string) $d['date'];
            if ($date < $from || $date > $to) continue;
            $day = self::day($d);
            if ($day === 'present') return false;
            if ($day === 'missed') $missed = true;
        }
        return $missed;
    }

    /** @param array<string,mixed> $d @return string present | missed | '' (says nothing) */
    private static function day(array $d): string
    {
        if ((string) ($d['sign_in'] ?? '') !== '' || (string) ($d['sign_out'] ?? '') !== '') return 'present';
        $bucket = (string) ($d['bucket'] ?? '');
        if ($bucket === 'Business Trip') return 'present';
        if ($bucket === 'Leave') return (int) ($d['leave_paid'] ?? 100) > 0 ? 'present' : 'missed';
        return (string) ($d['result'] ?? '') === 'Absent' ? 'missed' : '';
    }
}
