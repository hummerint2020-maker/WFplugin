<?php
namespace WorkforceOne\DailyWorkers;

if (!defined('ABSPATH')) exit;

/**
 * The maximum daily rate of a trade (3.31.236, R40; decided by the owner on 31 December 2026), and what the Audit Log says about a rate. Pure: no WordPress calls.
 */
final class RateRules
{
    /** @param array<string,mixed> $settings DailyWorkerSettings::config() @return float|null null = no maximum */
    public static function maximum(array $settings, string $trade): ?float
    {
        $own = (float) ($settings['max_rates'][$trade] ?? 0);
        if ($own > 0) return $own;
        $other = (float) ($settings['max_rate_other'] ?? 0);   // also for a trade without one: else choosing it would be the way around
        return $other > 0 ? $other : null;
    }

    /**
     * May this rate be saved? Asked only when the rate or the trade changes: a worker who is already above it can still be edited.
     * @param array{rate:float,hourly:?float,trade:string}|null $old null = a new worker
     * @param array{rate:float,hourly:?float,trade:string} $new
     * @param bool $site added at the site (also by a manager): never above it, and no hourly rate above the company's
     * @param bool $sure a manager in wp-admin said yes to a rate above it
     * @return string '' | rate_max | rate_over (ask the manager) | hourly_max
     */
    public static function check(?array $old, array $new, ?float $max, float $companyHourly, bool $site, bool $sure): string
    {
        $changed = $old === null || abs($old['rate'] - $new['rate']) >= 0.005 || $old['trade'] !== $new['trade'];
        if ($changed && self::above($new['rate'], $max)) {
            if ($site) return 'rate_max';
            if (!$sure) return 'rate_over';
        }
        if ($site && $new['hourly'] !== null && $new['hourly'] > $companyHourly + 0.005 && ($companyHourly > 0 || $max !== null)) return 'hourly_max';
        return '';
    }

    public static function above(float $rate, ?float $max): bool
    {
        return $max !== null && $rate > $max + 0.005;
    }

    /**
     * The Audit Log rows of a worker's save: every rate and every change of one.
     * @param array{rate:float,hourly:?float,trade:string}|null $old
     * @param array{rate:float,hourly:?float,trade:string} $new
     * @return array{0:string,1:string}|null [action, details]
     */
    public static function audit(string $name, ?array $old, array $new, ?float $max): ?array
    {
        $over = self::above($new['rate'], $max);
        $trade = 'trade ' . ($new['trade'] !== '' ? $new['trade'] : 'none') . ($max !== null ? ($over ? ' (above the maximum ' : ' (maximum ') . self::n($max) . ')' : '');
        if ($old === null) return ['dw_rate_set', $name . ': daily rate ' . self::n($new['rate']) . ($new['hourly'] !== null ? ', hourly rate ' . self::n($new['hourly']) : '') . ', ' . $trade];
        $said = [];
        if (abs($old['rate'] - $new['rate']) >= 0.005) $said[] = 'daily rate ' . self::n($old['rate']) . ' -> ' . self::n($new['rate']);
        if (self::hourly($old['hourly']) !== self::hourly($new['hourly'])) $said[] = 'hourly rate ' . self::hourly($old['hourly']) . ' -> ' . self::hourly($new['hourly']);
        if (!$said && $old['trade'] !== $new['trade'] && $over) $said[] = 'daily rate ' . self::n($new['rate']) . ' kept';
        return $said ? ['dw_rate_change', $name . ': ' . implode(', ', $said) . ', ' . $trade] : null;
    }

    /**
     * What changed in the rules themselves, for the Audit Log; '' = nothing.
     * @param array<string,mixed> $old
     * @param array<string,mixed> $new
     */
    public static function rulesText(array $old, array $new): string
    {
        $out = [];
        $a = (array) ($old['max_rates'] ?? []);
        $b = (array) ($new['max_rates'] ?? []);
        foreach (array_keys($a + $b) as $t) {
            $x = self::most((float) ($a[$t] ?? 0));
            $y = self::most((float) ($b[$t] ?? 0));
            if ($x !== $y) $out[] = $t . ': maximum ' . $x . ' -> ' . $y;
        }
        $x = self::most((float) ($old['max_rate_other'] ?? 0));
        $y = self::most((float) ($new['max_rate_other'] ?? 0));
        if ($x !== $y) $out[] = 'any other trade: maximum ' . $x . ' -> ' . $y;
        if (abs((float) $old['hourly_rate'] - (float) $new['hourly_rate']) >= 0.005) $out[] = 'default hourly rate ' . self::n((float) $old['hourly_rate']) . ' -> ' . self::n((float) $new['hourly_rate']);
        return implode('; ', $out);
    }

    private static function most(float $v): string
    {
        return $v > 0 ? self::n($v) : 'none';
    }

    private static function hourly(?float $v): string
    {
        return $v === null || $v <= 0 ? 'company default' : self::n($v);
    }

    private static function n(float $v): string
    {
        return number_format($v, 2, '.', '');
    }
}
