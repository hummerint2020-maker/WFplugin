<?php
namespace WorkforceOne\Leave;

if (!defined('ABSPATH')) exit;

/**
 * Days carried from one leave year into the next (3.31.234, docs/tasks/leave-carry.md): what the type's rule gives, how the days already carried follow a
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

    /** What HR's number means beside the rule's: fewer days are the most that may be carried, more are days on top. @return array{cap:?float,extra:float} */
    public static function choice(float $carried, float $rule): array
    {
        if (self::same($carried, $rule)) return ['cap' => null, 'extra' => 0.0];
        return $carried < $rule ? ['cap' => $carried, 'extra' => 0.0] : ['cap' => null, 'extra' => round($carried - $rule, 2)];
    }

    /** Whether HR set these carried days itself, or said that they are right. */
    public static function chosen(object $row): bool
    {
        return ($row->carry_cap ?? null) !== null || (float) ($row->carry_extra ?? 0) > 0;
    }

    /**
     * HR's choice, taken again where it no longer gives the carried days that are saved: the old year had no balance when HR wrote them, or the type's rule was
     * changed since. Null: it still does, or there is none. @param object $year the year before, after $moved days went back to it or were taken from it
     * @return array{cap:?float,extra:float}|null
     */
    public static function again(array $config, object $row, object $year, float $moved): ?array
    {
        if (!self::chosen($row)) return null;
        $had = (float) ($row->carried ?? 0);
        $was = TypeRules::carried($config, (float) $year->entitlement - $moved, (float) $year->used, (float) $year->pending);
        $gives = min(($row->carry_cap ?? null) === null ? $was : (float) $row->carry_cap, $was) + (float) ($row->carry_extra ?? 0);
        return self::same($gives, $had) ? null : self::choice($had, $was);
    }

    /**
     * The carried days after $moved days went back to the year before (+) or were taken from it (-), its figures being the new ones.
     * - By the rule, or with HR's choice: what these say now. So days that are taken and come back leave them as they were.
     * - Neither, on a balance from before 3.31.234 that nobody checked yet: moved with the rule, and never further from it.
     * @param object $row the balance that has the carried days
     */
    public static function follow(array $config, object $row, object $year, float $moved): float
    {
        $had = (float) ($row->carried ?? 0);
        $now = self::rule($config, $year);
        if (self::chosen($row)) return round(min(($row->carry_cap ?? null) === null ? $now : (float) $row->carry_cap, $now) + (float) ($row->carry_extra ?? 0), 2);
        $was = TypeRules::carried($config, (float) $year->entitlement - $moved, (float) $year->used, (float) $year->pending);
        if ($had < $was && $moved < 0) return round(min($had, $now), 2);
        return round(max(0.0, $had + $now - $was), 2);
    }

    /**
     * The carried days HR's form asks for. $typed: the field, null when the form had none; $seen: the number the form said the rule gives; $shown: the carried
     * days it showed; $had: what is saved now.
     * @return array{code:string,carried:float,choice:array{cap:?float,extra:float}|null} code: '' or why nothing is saved; choice: null = the field was left as it was
     */
    public static function posted(array $config, ?string $typed, ?float $seen, ?float $shown, float $rule, float $had): array
    {
        $typed = $typed === null ? '' : trim($typed);
        $by = self::choice(0.0, 0.0);
        if ($typed === '') return ['code' => $had > 0 || $rule > 0 ? self::ASK : '', 'carried' => 0.0, 'choice' => $by];
        $n = round(max(0.0, (float) $typed), 2);
        if ($seen !== null && self::same($n, $seen)) return ['code' => '', 'carried' => $rule, 'choice' => $by];   // the rule's number, which may have moved since the page was shown
        if ($shown !== null && self::same($n, $shown)) return ['code' => '', 'carried' => $had, 'choice' => null];   // only the year's own days were changed
        if ($n > $had && !self::same($n, $rule)) {
            if (!self::on($config)) return ['code' => self::NONE, 'carried' => $n, 'choice' => $by];
            if ($config['carry'] === 'max' && $n > $config['carry_max']) return ['code' => self::MAX, 'carried' => $n, 'choice' => $by];
        }
        return ['code' => '', 'carried' => $n, 'choice' => self::choice($n, $rule)];
    }

    public static function same(float $a, float $b): bool
    {
        return abs($a - $b) < 0.005;
    }
}
