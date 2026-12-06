<?php
namespace WorkforceOne\WhatsApp;

if (!defined('ABSPATH')) exit;

/**
 * Which received messages to ask the gateway for (§13.2). From the last message handled, less ten minutes (a message can reach
 * the gateway late with an older time), never further back than the catch-up window. Each message is handled once whatever the
 * overlap: the inbound table's unique key is the claim.
 *
 * Pure: no WordPress calls.
 */
final class PollWindow
{
    public const OVERLAP = 600;

    /** The "after" time (UTC timestamp) for the next read. $cursor 0: from $start (when it was switched on). */
    public static function after(int $cursor, int $start, int $now, int $catchupHours): int
    {
        $from = ($cursor > 0 ? $cursor : $start) - self::OVERLAP;
        return max($from, $now - max(1, $catchupHours) * 3600);
    }

    /** The cursor after handling a message sent at $at. */
    public static function advance(int $cursor, int $at): int
    {
        return max($cursor, $at);
    }

    /** Older than the catch-up window: recorded, never acted on. */
    public static function tooOld(int $at, int $now, int $catchupHours): bool
    {
        return $at > 0 && $at < $now - max(1, $catchupHours) * 3600;
    }

    /** Read late (more than two hours): handled, but a reply that is not needed is not sent (a reconnect never floods people). */
    public static function late(int $at, int $now): bool
    {
        return $at > 0 && $at < $now - 7200;
    }

    /** An ISO 8601 time from the gateway as a UTC timestamp (0 when unreadable). */
    public static function time(string $iso): int
    {
        if ($iso === '') return 0;
        $t = strtotime($iso);
        return $t === false ? 0 : $t;
    }

    public static function iso(int $ts): string
    {
        return gmdate('Y-m-d\TH:i:s.000\Z', $ts);
    }
}
