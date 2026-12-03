<?php
namespace WorkforceOne\Ai;

if (!defined('ABSPATH')) exit;

/**
 * AI on reports, the attendance schedule (3.31.175, docs/tasks/ai-reports-2.md §3–§4): the category of a planned day, the plan
 * against attendance, and the changes made to a final week read back from the Audit Log rows the week lock writes.
 *
 * Pure: no WordPress calls.
 */
final class ScheduleFacts
{
    /** The Audit Log actions a change to a final week writes; schedule_locked_refused (nothing changed) is not one. */
    public const ACTION_PREFIX = 'schedule_locked_';
    public const REQUEST_SOURCES = ['leave', 'leave_cancel', 'leave_restore', 'leave_holiday_refund', 'swap', 'schedule_change'];

    /**
     * The category of a planned day: office (the office-minimum statuses), home (WFH, or a type with the home icon), leave,
     * business_trip, off (no Sign In needed), not_set (no row, or Not Set), or other (a Sign In type that is none of these).
     * @param array<string,mixed>|null $type schedule_type_config() of the status @param list<string> $office
     */
    public static function category(string $status, ?array $type, array $office): string
    {
        $status = trim($status);
        if ($status === '' || $status === 'Not Set') return 'not_set';
        if (in_array($status, $office, true)) return 'office';
        $rule = $type ? (string) ($type['attendance_rule'] ?? '') : '';
        if ($status === 'Vacation' || $status === 'Leave' || $rule === 'leave') return 'leave';
        if ($rule === 'business_trip') return 'business_trip';
        if ($status === 'WFH' || ($type && (string) ($type['icon'] ?? '') === '🏠')) return 'home';
        if ($type === null) return 'not_set';
        if (empty($type['requires_sign_in'])) return 'off';
        return 'other';
    }

    /**
     * One day of the plan against attendance (owner, Q3): planned_office_present, planned_office_absent, came_unplanned or ''.
     * Came when not planned: a Sign In on an off, not-set or leave day, on a non-working day, or on a home day at a branch.
     * $result: report_days()'s result; $atBranch: the Sign In was at a branch (read locally, never sent).
     */
    public static function versus(string $category, string $result, bool $signedIn, bool $atBranch, bool $workingDay): string
    {
        if (!$workingDay) return $signedIn ? 'came_unplanned' : '';
        if ($category === 'office') {
            if (in_array($result, ['Present', 'Late'], true)) return 'planned_office_present';
            if ($result === 'Absent') return 'planned_office_absent';
            return '';
        }
        if (!$signedIn) return '';
        if (in_array($category, ['off', 'not_set', 'leave'], true)) return 'came_unplanned';
        if ($category === 'home' && $atBranch) return 'came_unplanned';
        return '';
    }

    /**
     * The changes one Audit Log row records (design §4). Formats:
     *  schedule_locked_edit:     "Y-m-d | grid|single|import|branch | OLD → NEW (final week)"
     *  schedule_locked_by_<src>: "<ref> | Y-m-d, Y-m-d (final week)", or since 3.31.175 "<ref> | Y-m-d: A → B, Y-m-d: C → D (final week)"
     * A day whose from and to are the same is dropped (G3), except a branch change. from/to are '' when the row does not say.
     * @return list<array{date:string,from:string,to:string,how:string,source:string,ref_type:string,ref_id:int}>
     */
    public static function lockedChange(string $action, string $details): array
    {
        if (strpos($action, self::ACTION_PREFIX) !== 0 || $action === 'schedule_locked_refused') return [];
        $body = preg_replace('/\s*\(final week\)\s*$/u', '', trim($details));
        $body = is_string($body) ? $body : '';
        if ($action === 'schedule_locked_edit') {
            $p = array_map('trim', explode('|', $body));
            if (count($p) < 3 || !self::isDate($p[0])) return [];
            [$from, $to] = self::arrow($p[2]);
            $how = $p[1] === 'branch' ? 'branch' : 'edit';
            if ($how === 'edit' && $from === $to) return [];
            return [['date' => $p[0], 'from' => $from, 'to' => $to, 'how' => $how, 'source' => $p[1], 'ref_type' => '', 'ref_id' => 0]];
        }
        $source = substr($action, strlen('schedule_locked_by_'));
        if (!in_array($source, self::REQUEST_SOURCES, true)) return [];
        $cut = strrpos($body, '|');
        if ($cut === false) return [];
        $ref = trim(substr($body, 0, $cut));
        $list = trim(substr($body, $cut + 1));
        $refId = preg_match('/#(\d+)/', $ref, $m) ? (int) $m[1] : 0;
        $refType = strpos($ref, 'legacy vacation') === 0 ? 'legacy_vacation' : $source;
        $out = [];
        foreach (array_filter(array_map('trim', explode(',', $list)), 'strlen') as $item) {
            $date = substr($item, 0, 10);
            if (!self::isDate($date)) continue;
            $from = $to = '';
            $rest = trim(substr($item, 10));
            if ($rest !== '' && $rest[0] === ':') [$from, $to] = self::arrow(substr($rest, 1));
            if ($from !== '' && $from === $to) continue;
            $out[] = ['date' => $date, 'from' => $from, 'to' => $to, 'how' => 'request', 'source' => $source, 'ref_type' => $refType, 'ref_id' => $refId];
        }
        return $out;
    }

    /** "A → B" as [A, B] ('' when absent). @return array{0:string,1:string} */
    private static function arrow(string $s): array
    {
        $p = explode('→', $s, 2);
        if (count($p) !== 2) return ['', ''];
        return [trim($p[0]), trim($p[1])];
    }

    /** The days of a request record, with from and to, for week_lock_record_request() (3.31.175, forward). @param array<string,array{0:string,1:string}> $changes date => [from, to] @param list<string> $dates */
    public static function recordList(array $dates, array $changes): string
    {
        $out = [];
        foreach ($dates as $d) {
            $c = $changes[$d] ?? null;
            // A status name with a separator of the row (",", "|", ":", "→") would break the reading: that day is recorded without from and to.
            if ($c && preg_match('/[,|:→]/u', $c[0] . $c[1])) $c = null;
            $out[] = $c ? $d . ': ' . ($c[0] !== '' ? $c[0] : 'Not Set') . ' → ' . ($c[1] !== '' ? $c[1] : 'Not Set') : $d;
        }
        return implode(', ', $out);
    }

    private static function isDate(string $d): bool
    {
        return (bool) preg_match('/^\d{4}-\d{2}-\d{2}$/', $d);
    }
}
