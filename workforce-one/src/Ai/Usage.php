<?php
namespace WorkforceOne\Ai;

if (!defined('ABSPATH')) exit;

/**
 * Questions asked today (AI on reports, 3.31.172): one counter per person and one for the site, each {date, n}, reset when the
 * site's date changes. A question is counted before Google is asked.
 * Pure: no WordPress calls.
 */
final class Usage
{
    /** @param mixed $state */
    public static function used($state, string $today): int
    {
        return is_array($state) && ($state['date'] ?? '') === $today ? max(0, (int) ($state['n'] ?? 0)) : 0;
    }

    public static function left($state, string $today, int $limit): int
    {
        return max(0, $limit - self::used($state, $today));
    }

    /**
     * One more, when the limit allows it.
     * @param mixed $state @return array{0:bool,1:array{date:string,n:int}} allowed, the new state
     */
    public static function take($state, string $today, int $limit): array
    {
        $n = self::used($state, $today);
        if ($n >= $limit) return [false, ['date' => $today, 'n' => $n]];
        return [true, ['date' => $today, 'n' => $n + 1]];
    }
}
