<?php
namespace WorkforceOne\DayOffWork;

if (!defined('ABSPATH')) exit;

/**
 * The settings of "Work on a day off" (3.31.237, docs/tasks/work-on-day-off.md §4): option ews_day_off_work, edited on Feature
 * Configuration → Requests & approvals. The switch is ews_feature_day_off_work. Pure.
 */
final class DayOffSettings
{
    public const DEFAULTS = ['reward' => DayOffRules::DAY, 'min_hours' => 4.0, 'expire_days' => 60, 'holidays' => 1, 'manager_asks' => 1];

    public const MIN_HOURS = [0.5, 12.0];
    public const EXPIRE_DAYS = [7, 365];

    /**
     * @param mixed $saved the stored option
     * @return array{reward:string,min_hours:float,expire_days:int,holidays:int,manager_asks:int}
     */
    public static function config($saved): array
    {
        $s = is_array($saved) ? $saved : [];
        $c = self::DEFAULTS;
        if (in_array($s['reward'] ?? '', DayOffRules::REWARDS, true)) $c['reward'] = (string) $s['reward'];
        if (self::hours($s['min_hours'] ?? null) !== null) $c['min_hours'] = (float) self::hours($s['min_hours']);
        if (self::days($s['expire_days'] ?? null) !== null) $c['expire_days'] = (int) self::days($s['expire_days']);
        foreach (['holidays', 'manager_asks'] as $k) if (isset($s[$k])) $c[$k] = $s[$k] ? 1 : 0;
        return $c;
    }

    /**
     * The card's fields, checked. @param array<string,mixed> $post unslashed: dow_reward, dow_min_hours, dow_expire_days, dow_holidays, dow_manager_asks
     * @return array{0:array<string,mixed>,1:string} the settings, and '' or the field that is wrong (reward | hours | days)
     */
    public static function fromPost(array $post): array
    {
        $reward = (string) ($post['dow_reward'] ?? '');
        $hours = self::hours(str_replace(',', '.', trim((string) ($post['dow_min_hours'] ?? ''))));
        $days = self::days(trim((string) ($post['dow_expire_days'] ?? '')));
        if (!in_array($reward, DayOffRules::REWARDS, true)) return [self::DEFAULTS, 'reward'];
        if ($hours === null) return [self::DEFAULTS, 'hours'];
        if ($days === null) return [self::DEFAULTS, 'days'];
        return [['reward' => $reward, 'min_hours' => $hours, 'expire_days' => $days, 'holidays' => empty($post['dow_holidays']) ? 0 : 1, 'manager_asks' => empty($post['dow_manager_asks']) ? 0 : 1], ''];
    }

    /** The fewest minutes that earn a day. @param array<string,mixed> $c config() */
    public static function minMinutes(array $c): int
    {
        return (int) round((float) $c['min_hours'] * 60);
    }

    /** @param mixed $v @return float|null quarter hours inside the limits */
    private static function hours($v): ?float
    {
        if (!is_numeric($v)) return null;
        $v = (float) $v;
        if ($v < self::MIN_HOURS[0] || $v > self::MIN_HOURS[1] || abs($v * 4 - round($v * 4)) > 0.0001) return null;
        return round($v * 4) / 4;
    }

    /** @param mixed $v */
    private static function days($v): ?int
    {
        if (!is_numeric($v) || (float) $v !== floor((float) $v)) return null;
        $v = (int) $v;
        return $v < self::EXPIRE_DAYS[0] || $v > self::EXPIRE_DAYS[1] ? null : $v;
    }
}
