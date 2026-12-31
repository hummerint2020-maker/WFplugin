<?php
namespace WorkforceOne\Leave;

if (!defined('ABSPATH')) exit;

/**
 * Days carried from one leave year into the next (3.31.233, docs/tasks/leave-carry.md): what the type's rule gives, how the days already carried follow a
 * change of the year they came from, and what HR's form means. Pure: no WordPress calls.
 */
final class CarryRules
{
    /** HR wrote more than the type lets through. */
    public const MAX = 'carry_max';
    /** HR wrote carried days on a type that carries none. */
    public const NONE = 'carry_none';
    /** HR sent the year's days alone, and there are carried days to keep or to change. */
    public const ASK = 'carry_ask';

    /** @param array{carry:string,carry_max:float} $config TypeRules::config() */
    public static function on(array $config): bool
    {
        return $config['carry'] === 'all' || ($config['carry'] === 'max' && $config['carry_max'] > 0);
    }

    /** What the rule carries out of a year's balance, as it is now (0 without one). */
    public static function rule(array $config, ?object $year): float
    {
        return $year ? TypeRules::carried($config, (float) $year->entitlement, (float) $year->used, (float) $year->pending) : 0.0;
    }

    /** The days a year has of its own: without what was carried into it. */
    public static function own(object $year): float
    {
        return round(max(0.0, (float) $year->entitlement - (float) ($year->carried ?? 0)), 2);
    }

    /**
     * The carried days after $moved days went back to the year before (+) or were taken from it (-), its figures being the new ones: towards what the rule
     * gives, by no more than the days that moved. So carried days that HR wrote are moved, never replaced.
     */
    public static function follow(array $config, float $stored, object $year, float $moved): float
    {
        if ($moved > 0) return round($stored + ReturnRules::carryTopUp($config, (float) $year->entitlement, (float) $year->used, (float) $year->pending, $stored, $moved), 2);
        return round($stored - min(-$moved, max(0.0, $stored - self::rule($config, $year))), 2);
    }

    /**
     * The carried days HR's form asks for. $typed: the field, null when the form had none; $seen: the number the form said the rule gives.
     * @return array{code:string,carried:float,kept:bool} code: '' or why nothing is saved; kept: a number of HR's own, not the rule's
     */
    public static function posted(array $config, ?string $typed, ?float $seen, float $rule, float $had): array
    {
        $typed = $typed === null ? '' : trim($typed);
        if ($typed === '') return ['code' => $had > 0 || $rule > 0 ? self::ASK : '', 'carried' => 0.0, 'kept' => false];
        $n = round(max(0.0, (float) $typed), 2);
        if ($seen !== null && self::same($n, $seen)) $n = $rule;   // the rule's number, which may have moved since the page was shown
        if ($n > $had && !self::same($n, $rule)) {
            if (!self::on($config)) return ['code' => self::NONE, 'carried' => $n, 'kept' => false];
            if ($config['carry'] === 'max' && $n > $config['carry_max']) return ['code' => self::MAX, 'carried' => $n, 'kept' => false];
        }
        return ['code' => '', 'carried' => $n, 'kept' => !self::same($n, $rule)];
    }

    public static function same(float $a, float $b): bool
    {
        return abs($a - $b) < 0.005;
    }
}
