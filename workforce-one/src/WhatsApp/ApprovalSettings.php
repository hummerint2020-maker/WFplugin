<?php
namespace WorkforceOne\WhatsApp;

if (!defined('ABSPATH')) exit;

/**
 * Approving leave by replying on WhatsApp (W2, 3.31.179, docs/tasks/whatsapp-w2.md, owner 2026-12-06): its switch and limits.
 * Off by default. Each approver also opts in on My Profile. Leave of up to 3 days, 20 decisions (and prompts) per approver a day,
 * each prompt valid 24 hours (owner Q10).
 *
 * Pure: no WordPress calls.
 */
final class ApprovalSettings
{
    public const DEFAULTS = ['leave' => 0, 'max_days' => 3.0, 'daily' => 20, 'hours' => 24, 'on_at' => 0];
    /** [min, max] of each number. */
    public const BOUNDS = ['max_days' => [0.5, 30], 'daily' => [1, 100], 'hours' => [1, 72]];

    /** @param mixed $saved @return array{leave:int,max_days:float,daily:int,hours:int,on_at:int} */
    public static function get($saved): array
    {
        $s = self::DEFAULTS;
        if (!is_array($saved)) return $s;
        $s['leave'] = !empty($saved['leave']) ? 1 : 0;
        foreach (self::BOUNDS as $k => [$min, $max]) {
            if (!isset($saved[$k]) || !is_numeric($saved[$k])) continue;
            $v = $k === 'max_days' ? round((float) $saved[$k] * 2) / 2 : (int) $saved[$k];
            if ($v >= $min && $v <= $max) $s[$k] = $k === 'max_days' ? (float) $v : (int) $v;
        }
        $s['on_at'] = max(0, (int) ($saved['on_at'] ?? 0));
        return $s;
    }

    /**
     * The form's values, or the error code (wa_approve_limits). $was: the saved settings; $now: when it is switched on.
     * @param array<string,mixed> $post @param array<string,mixed> $was @return array<string,mixed>|string
     */
    public static function fromPost(array $post, array $was, int $now)
    {
        $out = ['leave' => !empty($post['wa_approve_leave']) ? 1 : 0];
        foreach (['max_days' => 'wa_approve_max_days', 'daily' => 'wa_approve_daily', 'hours' => 'wa_approve_hours'] as $k => $field) {
            $raw = trim((string) ($post[$field] ?? ''));
            if ($raw === '') { $out[$k] = $was[$k] ?? self::DEFAULTS[$k]; continue; }
            if (!is_numeric($raw)) return 'wa_approve_limits';
            [$min, $max] = self::BOUNDS[$k];
            $v = $k === 'max_days' ? round((float) $raw * 2) / 2 : (float) $raw;
            if ($v < $min || $v > $max || ($k !== 'max_days' && floor($v) != $v)) return 'wa_approve_limits';
            $out[$k] = $k === 'max_days' ? (float) $v : (int) $v;
        }
        // The time it was switched on: prompts only for levels that reach someone after it (owner, 2026-12-06).
        $out['on_at'] = $out['leave'] ? (empty($was['leave']) ? $now : (int) ($was['on_at'] ?? $now)) : 0;
        return $out;
    }
}
