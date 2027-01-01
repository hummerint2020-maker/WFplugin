<?php
namespace WorkforceOne\Payroll;

if (!defined('ABSPATH')) exit;

/**
 * The difference an attendance correction of a closed month carries to a later one (docs/tasks/money-atomic.md §11): how its adjustment is worded, and which
 * adjustments of later months a month takes back when it is reopened, as it is then worked out from the corrected attendance again. Pure: no WordPress calls.
 */
final class CarriedDifference
{
    /** How each of them begins: narrows the search, match() decides. */
    public const BEGINS = 'Attendance correction #';

    /** The adjustment's reason. Never changed: it is how the rows already on a site are known. */
    public static function reason(int $correctionId, string $date): string
    {
        return self::BEGINS . $correctionId . ' for ' . $date . ' (closed month ' . substr($date, 0, 7) . ')';
    }

    /**
     * @param object[] $adjustments id, employee_id, month, kind, reason: of any month
     * @param object[] $corrections id, employee_id, work_date, payroll_note: the approved corrections of $month
     * @return array{remove:list<object>,check:list<object>,left:list<object>,months:list<string>} the adjustments carried from $month; for somebody to look at, the
     *         corrections whose difference is said to be carried, or could not be, and is in none of them, and the adjustments that are worded like one of $month
     *         and are none; and the months the first ones are in
     */
    public static function match(array $adjustments, array $corrections, string $month): array
    {
        $by = [];
        foreach ($corrections as $c) $by[(int) $c->id] = $c;
        $remove = $months = $found = $left = [];
        foreach ($adjustments as $a) {
            if ((string) $a->month <= $month || !preg_match('/^' . preg_quote(self::BEGINS, '/') . '(\d+) for (\d{4}-\d{2}-\d{2})(?!\d)/', (string) $a->reason, $m) || substr($m[2], 0, 7) !== $month) continue;
            $c = $by[(int) $m[1]] ?? null;
            if (!$c || (string) $c->work_date !== $m[2] || (int) $c->employee_id !== (int) $a->employee_id || (string) $a->reason !== self::reason((int) $m[1], $m[2])) {
                $left[] = [(int) $m[1] . ' ' . (int) $a->employee_id, $a];
                continue;
            }
            $remove[] = $a;
            $found[(int) $c->id] = true;
            $months[(string) $a->month] = (string) $a->month;
        }
        ksort($months);
        $check = [];
        foreach ($corrections as $c) if (trim((string) ($c->payroll_note ?? '')) !== '' && !isset($found[(int) $c->id])) $check[] = $c;
        $said = array_map(static function ($c) { return (int) $c->id . ' ' . (int) $c->employee_id; }, $check);   // each once
        $left = array_column(array_filter($left, static function ($x) use ($said) { return !in_array($x[0], $said, true); }), 1);
        return ['remove' => $remove, 'check' => $check, 'left' => $left, 'months' => array_values($months)];
    }

    /**
     * The other changes whose difference goes to a later month (3.31.235, docs/tasks/leave-closed-month.md §13.3), and how each is worded: %1$d the request, %2$s the
     * day, %3$s the closed month, %4$d which change of that day. Never translated and never changed: it is how the rows already on a site are known.
     */
    public const KINDS = [
        'leave' => 'Leave #%1$d (closed month %3$s)',
        'leave_cancel' => 'Leave #%1$d cancelled (closed month %3$s)',
        'overtime' => 'Overtime #%1$d for %2$s (closed month %3$s)',
        'early_leave' => 'Early leave #%1$d for %2$s (closed month %3$s)',
        'day' => 'Sign In / Out of %2$s, change %4$d (closed month %3$s)',
    ];
    /** How they begin: narrows the search, matchCarried() decides. */
    public const OTHERS_BEGIN = ['Leave #', 'Overtime #', 'Early leave #', 'Sign In / Out of '];

    public static function reasonFor(string $kind, int $id, string $date, string $month, int $change = 1): string
    {
        return sprintf(self::KINDS[$kind], $id, $date, $month, $change);
    }

    /** What the reasons of one request, or of one day, all begin with. */
    public static function begins(string $kind, int $id, string $date): string
    {
        return $kind === 'day' ? 'Sign In / Out of ' . $date . ', change ' : substr(sprintf(self::KINDS[$kind], $id, $date, '', 1), 0, -1);
    }

    /** Which change of this day the next one is. @param string[] $reasons the employee's that begin like it */
    public static function nextChange(array $reasons, string $date): int
    {
        $n = 0;
        foreach ($reasons as $r) if (preg_match('/^' . preg_quote(self::begins('day', 0, $date), '/') . '(\d{1,6}) \(/', $r, $m)) $n = max($n, (int) $m[1]);
        return $n + 1;
    }

    /**
     * The adjustments of later months that a month takes back when it is reopened. By their exact words: what they came from may be gone (Reset Day), and does not
     * matter, as the month is worked out again from what is there now.
     * @param object[] $adjustments id, employee_id, month, kind, reason: of any month
     * @return array{remove:list<object>,left:list<object>,months:list<string>,kinds:array<string,int>} left: worded like one of $month, and none
     */
    public static function matchCarried(array $adjustments, string $month): array
    {
        $remove = $left = $months = $kinds = [];
        foreach ($adjustments as $a) {
            if ((string) $a->month <= $month) continue;
            $kind = self::kindOf((string) $a->reason, $month);
            if ($kind !== '') {
                $remove[] = $a;
                $months[(string) $a->month] = (string) $a->month;
                $kinds[$kind] = ($kinds[$kind] ?? 0) + 1;
            } elseif (strpos((string) $a->reason, $month) !== false && self::beginsLikeOne((string) $a->reason)) {
                $left[] = $a;
            }
        }
        ksort($months);
        return ['remove' => $remove, 'left' => $left, 'months' => array_values($months), 'kinds' => $kinds];
    }

    /** Which of KINDS these words are, carried from $month; '' = none. */
    private static function kindOf(string $reason, string $month): string
    {
        if (!preg_match('/^(Leave|Overtime|Early leave) #(\d+)( cancelled)?(?: for (\d{4}-\d{2}-\d{2}))? \(|^(Sign In \/ Out) of (\d{4}-\d{2}-\d{2}), change (\d{1,6}) \(/', $reason, $m)) return '';
        $day = isset($m[5]) && $m[5] !== '';
        $kind = $day ? 'day' : ['Leave' => !empty($m[3]) ? 'leave_cancel' : 'leave', 'Overtime' => 'overtime', 'Early leave' => 'early_leave'][$m[1]];
        $date = $day ? $m[6] : ($m[4] ?? '');
        if ($kind !== 'leave' && $kind !== 'leave_cancel' && substr($date, 0, 7) !== $month) return '';
        return $reason === self::reasonFor($kind, $day ? 0 : (int) $m[2], $date, $month, $day ? (int) $m[7] : 1) ? $kind : '';
    }

    /** "1 attendance correction, 2 leaves and 1 overtime request": what a reopened month took back. @param array<string,int> $counts kind (or "correction") => how many */
    public static function said(array $counts): string
    {
        $words = ['correction' => ['attendance correction', 'attendance corrections'], 'leave' => ['leave', 'leaves'], 'leave_cancel' => ['cancelled leave', 'cancelled leaves'],
            'overtime' => ['overtime request', 'overtime requests'], 'early_leave' => ['early leave request', 'early leave requests'], 'day' => ['change of Sign In / Out records', 'changes of Sign In / Out records']];
        $out = [];
        foreach ($words as $k => $w) if (($counts[$k] ?? 0) > 0) $out[] = $counts[$k] . ' ' . $w[$counts[$k] === 1 ? 0 : 1];
        $last = array_pop($out);
        return $out ? implode(', ', $out) . ' and ' . $last : (string) $last;
    }

    /** The counts in a link, as "leave.1,overtime.2"; anything else in it is left out. @return array<string,int> */
    public static function counts(string $csv): array
    {
        $out = [];
        foreach (explode(',', substr($csv, 0, 200)) as $x) if (preg_match('/^([a-z_]+)\.(\d{1,5})$/D', $x, $m) && isset(self::KINDS[$m[1]])) $out[$m[1]] = (int) $m[2];
        return $out;
    }

    private static function beginsLikeOne(string $reason): bool
    {
        foreach (self::OTHERS_BEGIN as $b) if (strpos($reason, $b) === 0) return true;
        return false;
    }

    /** The months in a link, as "2026-11,2026-12"; anything else in it is left out. @return list<string> */
    public static function months(string $csv): array
    {
        return array_values(array_unique(array_filter(explode(',', substr($csv, 0, 400)), static function ($m) { return (bool) preg_match('/^\d{4}-(0[1-9]|1[0-2])$/D', $m); })));
    }
}
