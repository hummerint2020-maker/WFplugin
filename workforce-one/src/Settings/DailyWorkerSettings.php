<?php
namespace WorkforceOne\Settings;

if (!defined('ABSPATH')) exit;

/**
 * Daily workers settings (3.31.76, option ews_dw_settings; each site can override the recording
 * mode and the pay period). Pure: no WordPress calls.
 */
final class DailyWorkerSettings
{
    /** foreman: the foreman records the day sheet; self: workers sign in themselves (mobile + PIN); both */
    public const MODES = ['foreman', 'self', 'both'];
    public const PERIODS = ['daily', 'weekly'];
    /** Built-in trades and their order; kept in English, shown translated. */
    public const TRADES = ['Formwork carpenter', 'Steel fixer', 'Helper', 'Plasterer', 'Plumber', 'Electrician', 'Painter'];

    public const DEFAULTS = [
        'mode' => 'foreman',
        'period' => 'weekly',
        'week_start' => 6,          // Saturday
        'hourly_rate' => 0.0,       // default for extra hours when a worker has none
        'photo' => 1,               // the day sheet needs a group photo
        'self_decide' => 0,         // a manager may decide their own change request (administrators always may)
        'trades' => self::TRADES,
        'subcontractors' => [],
        'max_rates' => [],          // the most a day per trade (3.31.236); a trade that is not in it has none of its own
        'max_rate_other' => 0.0,    // for the trades without one and for no trade; 0 = no maximum
        'rest_days' => [5],         // weekdays (0 = Sunday) a site usually rests: a day without a sheet is not asked about
    ];

    /** @param mixed $saved @return array{mode:string,period:string,week_start:int,hourly_rate:float,photo:int,self_decide:int,trades:list<string>,subcontractors:list<string>,max_rates:array<string,float>,max_rate_other:float,rest_days:list<int>} */
    public static function config($saved): array
    {
        $s = is_array($saved) ? $saved : [];
        $c = self::DEFAULTS;
        if (in_array($s['mode'] ?? '', self::MODES, true)) $c['mode'] = $s['mode'];
        if (in_array($s['period'] ?? '', self::PERIODS, true)) $c['period'] = $s['period'];
        if (isset($s['week_start']) && is_numeric($s['week_start']) && (int) $s['week_start'] >= 0 && (int) $s['week_start'] <= 6) $c['week_start'] = (int) $s['week_start'];
        if (isset($s['hourly_rate']) && is_numeric($s['hourly_rate']) && (float) $s['hourly_rate'] >= 0) $c['hourly_rate'] = round((float) $s['hourly_rate'], 2);
        if (isset($s['photo'])) $c['photo'] = (int) (bool) $s['photo'];
        if (isset($s['self_decide'])) $c['self_decide'] = (int) (bool) $s['self_decide'];
        if (isset($s['trades']) && is_array($s['trades'])) $c['trades'] = self::names($s['trades']);
        if (isset($s['subcontractors']) && is_array($s['subcontractors'])) $c['subcontractors'] = self::names($s['subcontractors']);
        foreach ((array) ($s['max_rates'] ?? []) as $trade => $v) if (in_array((string) $trade, $c['trades'], true) && is_numeric($v) && (float) $v > 0) $c['max_rates'][(string) $trade] = round((float) $v, 2);
        if (isset($s['max_rate_other']) && is_numeric($s['max_rate_other']) && (float) $s['max_rate_other'] > 0) $c['max_rate_other'] = round((float) $s['max_rate_other'], 2);
        if (isset($s['rest_days']) && is_array($s['rest_days'])) $c['rest_days'] = self::weekdays($s['rest_days']);
        return $c;
    }

    /**
     * Settings from the wp-admin form (already unslashed and sanitized as text).
     * The trades come as rows (dw_trade[], dw_max[] of the same keys) or, from a form without them, as the text dw_trades, which keeps the maximums. So do the rest days.
     * @param array<string,mixed> $post
     * @param array<string,mixed> $was config() as saved now: what a form without a field keeps
     * @return array{0:array<string,mixed>,1:string} [settings, error: '' | mode | period | rate | trades | max]
     */
    public static function fromPost(array $post, array $was = []): array
    {
        $mode = (string) ($post['dw_mode'] ?? '');
        if (!in_array($mode, self::MODES, true)) return [[], 'mode'];
        $period = (string) ($post['dw_period'] ?? '');
        if (!in_array($period, self::PERIODS, true)) return [[], 'period'];
        $rate = (string) ($post['dw_hourly_rate'] ?? '0');
        if ($rate === '') $rate = '0';
        if (!is_numeric($rate) || (float) $rate < 0 || (float) $rate > 100000) return [[], 'rate'];
        $max = (array) ($was['max_rates'] ?? []);
        $other = (float) ($was['max_rate_other'] ?? 0);
        if (isset($post['dw_trade']) && is_array($post['dw_trade'])) {
            $trades = self::names($post['dw_trade']);
            $max = [];
            foreach ($post['dw_trade'] as $k => $name) {
                $name = self::names([$name])[0] ?? '';
                $v = self::most($post['dw_max'][$k] ?? '');
                if ($v === null) return [[], 'max'];
                if ($name !== '' && $v > 0 && !isset($max[$name])) $max[$name] = $v;
            }
            $v = self::most($post['dw_max_other'] ?? '');
            if ($v === null) return [[], 'max'];
            $other = $v;
        } else {
            $trades = self::names(self::lines((string) ($post['dw_trades'] ?? '')));
        }
        if (!$trades) return [[], 'trades'];
        $week = (int) ($post['dw_week_start'] ?? 6);
        return [[
            'mode' => $mode, 'period' => $period, 'week_start' => ($week >= 0 && $week <= 6) ? $week : 6,
            'hourly_rate' => round((float) $rate, 2), 'photo' => empty($post['dw_photo']) ? 0 : 1, 'self_decide' => isset($post['dw_self_decide_shown']) ? (empty($post['dw_self_decide']) ? 0 : 1) : (int) ($post['dw_self_decide_kept'] ?? 0),
            'trades' => $trades, 'subcontractors' => self::names(self::lines((string) ($post['dw_subcontractors'] ?? ''))),
            'max_rates' => array_intersect_key($max, array_flip($trades)), 'max_rate_other' => $other,
            'rest_days' => isset($post['dw_rest_shown']) ? self::weekdays((array) ($post['dw_rest_days'] ?? [])) : ($was['rest_days'] ?? self::DEFAULTS['rest_days']),
        ], ''];
    }

    /** A maximum as typed: 0 = none; null = not an amount. @param mixed $v */
    private static function most($v): ?float
    {
        $v = trim((string) $v);
        if ($v === '') return 0.0;
        return is_numeric($v) && (float) $v >= 0 && (float) $v <= 1000000 ? round((float) $v, 2) : null;
    }

    /** @param array<mixed> $days @return list<int> */
    private static function weekdays(array $days): array
    {
        $out = [];
        foreach ($days as $d) if (is_numeric($d) && (int) $d >= 0 && (int) $d <= 6) $out[(int) $d] = (int) $d;
        sort($out);
        return $out;
    }

    /** A site's mode / period: its own when set, else the company's. */
    public static function forSite(array $config, string $siteMode, string $sitePeriod): array
    {
        return [
            'mode' => in_array($siteMode, self::MODES, true) ? $siteMode : $config['mode'],
            'period' => in_array($sitePeriod, self::PERIODS, true) ? $sitePeriod : $config['period'],
        ];
    }

    /** @return list<string> */
    private static function lines(string $text): array
    {
        return preg_split('/\r\n|\r|\n|,|،/u', $text) ?: [];
    }

    /** @param array<mixed> $list @return list<string> trimmed, unique, at most 60 of 60 characters */
    private static function names(array $list): array
    {
        $out = [];
        foreach ($list as $v) {
            $v = trim(preg_replace('/\s+/u', ' ', (string) $v) ?? '');
            if ($v === '' || in_array($v, $out, true)) continue;
            $out[] = mb_substr($v, 0, 60);
            if (count($out) >= 60) break;
        }
        return $out;
    }
}
