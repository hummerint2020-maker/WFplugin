<?php
namespace WorkforceOne\Schedule;

if (!defined('ABSPATH')) exit;

/**
 * An employee's preferred days (schedule planner, 3.31.168): seven letters, Sunday first: 'o' the office, 'h' home, '-' either.
 * Pure: no WordPress calls.
 */
final class PlannerPrefs
{
    public const NONE = '-------';

    /** @return array<int,string> weekday => 'o'|'h' (either is left out) */
    public static function decode(?string $raw): array
    {
        $out = [];
        $raw = (string) $raw;
        for ($w = 0; $w < 7; $w++) {
            $c = $raw[$w] ?? '-';
            if ($c === 'o' || $c === 'h') $out[$w] = $c;
        }
        return $out;
    }

    /**
     * From the form: weekday => 'o'|'h'|'-'. Days that are not working days are always '-'.
     * @param array<int|string,mixed> $post @param int[] $workingDays
     */
    public static function encode(array $post, array $workingDays): string
    {
        $s = '';
        for ($w = 0; $w < 7; $w++) {
            $v = (string) ($post[$w] ?? '-');
            $s .= in_array($w, $workingDays, true) && ($v === 'o' || $v === 'h') ? $v : '-';
        }
        return $s;
    }
}
