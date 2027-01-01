<?php
namespace WorkforceOne\DayOffWork;

if (!defined('ABSPATH')) exit;

/**
 * The rules of working on a day off (3.31.237, docs/tasks/work-on-day-off.md): which day may be asked for, how many minutes of it
 * count, what it earns, and which earned days a leave takes. Times are the site's ('Y-m-d', 'H:i', 'Y-m-d H:i:s'). Pure.
 */
final class DayOffRules
{
    /** What a worked day off earns, kept with each request: a later change of the settings never changes what somebody was promised. */
    public const MONEY = 'money';
    public const DAY = 'day';
    public const REWARDS = [self::MONEY, self::DAY];

    /** ews_day_off_requests.status. The live ones hold open_key, so a person has one of them a day. */
    public const ASKED = 'asked';          // the manager asked, the employee has not answered
    public const PENDING = 'pending';      // waits for an approval level
    public const APPROVED = 'approved';    // Sign In opens; stays so once the day is worked
    public const REJECTED = 'rejected';
    public const DECLINED = 'declined';    // the employee said no to the manager
    public const WITHDRAWN = 'withdrawn';  // by the one who asked, before the decision
    public const CANCELLED = 'cancelled';  // after the decision, before the Sign In
    public const CLOSED = 'closed';        // by the system (decision_note says why)
    public const LIVE = [self::ASKED, self::PENDING, self::APPROVED];
    public const WAITING = [self::ASKED, self::PENDING];

    /** ews_day_off_requests.outcome, once the day is over. */
    public const PAID = 'paid';
    public const SHORT = 'short';
    public const NO_SHOW = 'no_show';
    public const OPEN = 'open';            // signed in, no Sign Out

    /** The longest time ahead that can be asked for. */
    public const MAX_AHEAD_DAYS = 365;

    /** Sign In opens this many minutes before the asked start, so who asks for exactly the minimum can work all of it. The time counts from the start. */
    public const OPENS_EARLY = 15;

    /**
     * Why this day cannot be asked for, '' when it can.
     * Facts: date, today, now (H:i), start, end (H:i), reason; attendance (bool), from, until (the employee's first and last day, '' unknown),
     * working_day (bool), holiday (bool), holidays (bool: the setting), rest_type (bool: a working weekday planned with a type that needs no Sign In),
     * leave ('' none | pending | approved), overtime, live (bool), type (bool: the schedule type exists and needs Sign In), night_until (H:i, '' none: the shift of the night
     * before still runs until then), reward, min_minutes.
     * @param array<string,mixed> $f
     */
    public static function refusal(array $f): string
    {
        $date = (string) ($f['date'] ?? '');
        if (!self::isDate($date)) return 'date';
        $day = self::dayRefusal($f);
        if ($day !== '') return $day;
        $start = (string) ($f['start'] ?? '');
        $end = (string) ($f['end'] ?? '');
        if (!self::isTime($start) || !self::isTime($end) || $end <= $start) return 'time';
        if ($date === (string) $f['today'] && $end <= (string) ($f['now'] ?? '')) return 'over';
        if ((string) ($f['night_until'] ?? '') !== '' && $start <= (string) $f['night_until']) return 'night';
        if (($f['reward'] ?? '') === self::DAY && self::minutes($date === (string) $f['today'] ? max($start, (string) ($f['now'] ?? '')) : $start, $end) < (int) ($f['min_minutes'] ?? 0)) return 'hours';
        if (empty($f['type'])) return 'type';
        if (trim((string) ($f['reason'] ?? '')) === '') return 'reason';
        return '';
    }

    /** The part of refusal() that is about the day and the person only (the days offered, the manager's list of people). @param array<string,mixed> $f */
    public static function dayRefusal(array $f): string
    {
        $date = (string) $f['date'];
        $today = (string) $f['today'];
        if ($date < $today) return 'past';
        if ($date > self::addDays($today, self::MAX_AHEAD_DAYS)) return 'far';
        if (empty($f['attendance'])) return 'attendance';
        if (((string) ($f['from'] ?? '') !== '' && $date < (string) $f['from']) || ((string) ($f['until'] ?? '') !== '' && $date > (string) $f['until'])) return 'employment';
        if (!empty($f['live'])) return 'live';
        if (!empty($f['leave'])) return 'leave';
        if (!empty($f['holiday'])) {
            if (empty($f['holidays'])) return 'holiday';
        } elseif (!empty($f['working_day'])) {
            return !empty($f['rest_type']) ? 'rest_type' : 'working_day';
        }
        if (!empty($f['overtime'])) return 'overtime';
        return '';
    }

    /** Minutes between two times of one day. */
    public static function minutes(string $start, string $end): int
    {
        return self::isTime($start) && self::isTime($end) ? max(0, intdiv((int) strtotime('1970-01-01 ' . $end . ' UTC') - (int) strtotime('1970-01-01 ' . $start . ' UTC'), 60)) : 0;
    }

    /**
     * The minutes of presence inside the asked hours, breaks not taken off: the number DayMetrics::offDayOvertime() gives Payroll for one window
     * (a unit test holds the two together). $byTheMinute: the seconds of both are left out, so nobody misses the minimum by them. @param string|null $in first Sign In @param string|null $out last Sign Out
     */
    public static function minutesInside(string $date, ?string $in, ?string $out, string $start, string $end, bool $byTheMinute = false): int
    {
        if (!$in || !$out) return 0;
        if ($byTheMinute) { $in = substr($in, 0, 16); $out = substr($out, 0, 16); }
        $from = max((int) strtotime($date . ' ' . $start), (int) strtotime($in));
        $to = min((int) strtotime($date . ' ' . $end), (int) strtotime($out));
        return max(0, intdiv($to - $from, 60));
    }

    /**
     * What the day came to, or null while it is not over: today without a Sign Out.
     * @param string|null $in first Sign In @param string|null $out last Sign Out
     */
    public static function outcome(string $reward, int $minutes, int $min, ?string $in, ?string $out, bool $dayOver): ?string
    {
        if (!$in && !$out) return $dayOver ? self::NO_SHOW : null;
        if (!$in || !$out) return $dayOver ? self::OPEN : null;
        if ($reward === self::DAY) return $minutes >= $min ? self::DAY : self::SHORT;
        return $minutes > 0 ? self::PAID : self::SHORT;
    }

    /** The last day an earned day can be taken on. */
    public static function lastDay(string $workedDate, int $days): string
    {
        return self::addDays($workedDate, $days);
    }

    /**
     * Which earned days a leave takes: for each of its days the one that ends first and is still good on it. Days ascending and the nearest end
     * first leaves the longest ones for the later days, so when any choice covers the leave this one does.
     * @param object[] $rows free days: id, expires_on @param string[] $days the leave's working days
     * @return array<string,int>|null leave day => row id; null when they do not cover it
     */
    public static function pick(array $rows, array $days): ?array
    {
        usort($rows, static function ($a, $b) { return [(string) $a->expires_on, (int) $a->id] <=> [(string) $b->expires_on, (int) $b->id]; });
        sort($days);
        $out = [];
        foreach ($days as $d) {
            foreach ($rows as $i => $r) {
                if ((string) $r->expires_on < $d) continue;
                $out[$d] = (int) $r->id;
                unset($rows[$i]);
                continue 2;
            }
            return null;
        }
        return $out;
    }

    public static function openKey(int $employeeId, string $date): string
    {
        return $employeeId . '|' . $date;
    }

    public static function addDays(string $date, int $days): string
    {
        return gmdate('Y-m-d', (int) strtotime($date . ' 12:00:00 UTC') + $days * 86400);
    }

    public static function isDate(string $d): bool
    {
        return (bool) preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && checkdate((int) substr($d, 5, 2), (int) substr($d, 8, 2), (int) substr($d, 0, 4));
    }

    public static function isTime(string $t): bool
    {
        return (bool) preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $t);
    }
}
