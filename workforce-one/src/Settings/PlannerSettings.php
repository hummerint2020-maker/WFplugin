<?php
namespace WorkforceOne\Settings;

if (!defined('ABSPATH')) exit;

/**
 * Schedule planner settings (3.31.168, option ews_schedule_planner; the switches are ews_feature_schedule_planner and
 * ews_feature_planner_gemini). Keys at their defaults are never stored.
 * Pure: no WordPress calls.
 */
final class PlannerSettings
{
    public const DEFAULTS = ['office_days' => 3, 'prefs' => 1, 'rotation' => 1];

    /** @param mixed $saved @return array{office_days:int,prefs:int,rotation:int} */
    public static function config($saved): array
    {
        $s = is_array($saved) ? $saved : [];
        $c = self::DEFAULTS;
        if (isset($s['office_days']) && is_numeric($s['office_days']) && (int) $s['office_days'] >= 0 && (int) $s['office_days'] <= 7) $c['office_days'] = (int) $s['office_days'];
        if (isset($s['prefs'])) $c['prefs'] = (int) (bool) $s['prefs'];
        if (isset($s['rotation'])) $c['rotation'] = (int) (bool) $s['rotation'];
        return $c;
    }

    /**
     * From Feature Configuration (unslashed): sp_office_days, sp_prefs, sp_rotation.
     * @param array<string,mixed> $post
     * @return array{value:array<string,int>,error:string} the value to store (defaults left out), or an error code
     */
    public static function fromPost(array $post): array
    {
        $raw = trim((string) ($post['sp_office_days'] ?? ''));
        if ($raw === '' || !ctype_digit($raw) || (int) $raw > 7) return ['value' => [], 'error' => 'sp_days'];
        $c = ['office_days' => (int) $raw, 'prefs' => empty($post['sp_prefs']) ? 0 : 1, 'rotation' => empty($post['sp_rotation']) ? 0 : 1];
        return ['value' => array_diff_assoc($c, self::DEFAULTS), 'error' => ''];
    }

    /** An employee's own number from their profile: null = the company's; false = not valid. @return int|null|false */
    public static function officeDaysFromPost(string $mode, string $days, int $workingDays)
    {
        if ($mode === 'default') return null;
        $days = trim($days);
        if ($mode !== 'own' || $days === '' || !ctype_digit($days) || (int) $days > max(0, min(7, $workingDays))) return false;
        return (int) $days;
    }

    /** A Gemini API key as pasted: letters, digits, - _ and . (the newer keys start "AQ."); nothing that could break a header. */
    public static function validKey(string $key): bool
    {
        return (bool) preg_match('/^[A-Za-z0-9_.\-]{30,200}$/', $key);
    }
}
