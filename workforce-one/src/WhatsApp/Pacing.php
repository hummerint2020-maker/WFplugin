<?php
namespace WorkforceOne\WhatsApp;

if (!defined('ABSPATH')) exit;

/**
 * When a message may go (§13.6, owner N3 and Q14): per-person and site-wide limits, a slow start for a new number, quiet hours
 * for notifications, and a random gap between sends. Replies to what a person sent us (confirmations, STOP, HELP) are never held.
 *
 * Pure: no WordPress calls.
 */
final class Pacing
{
    public const SEND = 'send';
    /** Not now: try again in a minute (the site's minute limit). */
    public const LATER = 'later';
    /** Not today, or not during quiet hours: wait for the given time. */
    public const WAIT = 'wait';

    /**
     * @param array<string,mixed> $s WhatsAppSettings::get()
     * @param array{person_day:int,person_hour:int,site_day:int,site_minute:int} $counts sent so far
     * @param bool $warm still in the slow start
     * @param bool $reply an answer to the person (never held by quiet hours or the per-person limits)
     */
    public static function decide(array $s, array $counts, bool $warm, bool $reply, bool $timely = false): string
    {
        // A Sign In / Out reminder (owner, 2026-12-06): no daily limit, the person's or the site's; the minute and hour limits stay.
        if ($timely && !$reply) {
            if ($counts['site_minute'] >= (int) $s['site_per_minute']) return self::LATER;
            if ($counts['person_hour'] >= (int) $s['person_hourly']) return self::LATER;
            return self::SEND;
        }
        $siteDay = $warm ? min((int) $s['site_daily'], (int) $s['warmup_daily']) : (int) $s['site_daily'];
        if ($counts['site_minute'] >= (int) $s['site_per_minute']) return self::LATER;
        if ($counts['site_day'] >= $siteDay) return $reply ? self::LATER : self::WAIT;
        if ($reply) return self::SEND;
        if ($counts['person_day'] >= (int) $s['person_daily']) return self::WAIT;
        if ($counts['person_hour'] >= (int) $s['person_hourly']) return self::LATER;
        return self::SEND;
    }

    /** Which limit holds a message ('' when none): site_minute, site_day, warmup, person_day, person_hour (for the log). @param array<string,mixed> $s @param array{person_day:int,person_hour:int,site_day:int,site_minute:int} $counts */
    public static function reason(array $s, array $counts, bool $warm, bool $reply, bool $timely = false): string
    {
        if ($timely && !$reply) {
            if ($counts['site_minute'] >= (int) $s['site_per_minute']) return 'site_minute';
            if ($counts['person_hour'] >= (int) $s['person_hourly']) return 'person_hour';
            return '';
        }
        if ($counts['site_minute'] >= (int) $s['site_per_minute']) return 'site_minute';
        $siteDay = $warm ? min((int) $s['site_daily'], (int) $s['warmup_daily']) : (int) $s['site_daily'];
        if ($counts['site_day'] >= $siteDay) return $warm && $counts['site_day'] < (int) $s['site_daily'] ? 'warmup' : 'site_day';
        if ($reply) return '';
        if ($counts['person_day'] >= (int) $s['person_daily']) return 'person_day';
        if ($counts['person_hour'] >= (int) $s['person_hourly']) return 'person_hour';
        return '';
    }

    /** Minutes since midnight of "HH:MM", or -1. */
    public static function minutes(string $hm): int
    {
        return preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/', $hm, $m) ? (int) $m[1] * 60 + (int) $m[2] : -1;
    }

    /** Whether $now (minutes since midnight) is inside quiet hours from $from to $until (which may cross midnight). Equal ends: none. */
    public static function quiet(int $now, int $from, int $until): bool
    {
        if ($from < 0 || $until < 0 || $from === $until) return false;
        return $from < $until ? ($now >= $from && $now < $until) : ($now >= $from || $now < $until);
    }

    /** Minutes from $now until quiet hours end (0 when not quiet). */
    public static function untilOpen(int $now, int $from, int $until): int
    {
        if (!self::quiet($now, $from, $until)) return 0;
        return ($until - $now + 1440) % 1440;
    }

    /** Seconds to wait between two sends: 4 to 12, from a random number. */
    public static function gap(int $random): int
    {
        return 4 + abs($random) % 9;
    }

    /** Whether a number first seen working on $firstActive (a timestamp, 0 unknown) is still in its slow start at $now. */
    public static function warm(int $firstActive, int $now, int $days): bool
    {
        return $days > 0 && ($firstActive <= 0 || $now - $firstActive < $days * 86400);
    }
}
