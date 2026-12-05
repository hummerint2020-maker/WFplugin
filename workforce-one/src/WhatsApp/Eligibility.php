<?php
namespace WorkforceOne\WhatsApp;

if (!defined('ABSPATH')) exit;

/**
 * Whether a notification may go to a person on WhatsApp, and if not why (docs/tasks/whatsapp-log.md §1). One rule for the shutdown
 * flush (which counts the reasons) and the log page ("would she get it now?"), so the two always agree.
 *
 * Pure: no WordPress calls.
 */
final class Eligibility
{
    public const REASONS = ['kind_off', 'not_linked', 'paused', 'stopped', 'reconfirm', 'person_off'];

    /**
     * '' when it may be queued, else the reason. Order: the administrator's column, then the person's link, then re-confirm, then
     * the person's own choice.
     * @param object|null $contact a contacts row (any state) @param array<string,int> $policy kind => on @param array<string,mixed> $s settings
     */
    public static function why(?object $contact, array $policy, array $s, string $category, int $now): string
    {
        if (empty($policy[$category])) return 'kind_off';
        $state = $contact ? (string) ($contact->state ?? '') : '';
        if ($state === 'paused') return 'paused';
        if ($state === 'stopped') return 'stopped';
        if ($state !== 'confirmed') return 'not_linked';
        $days = (int) ($s['reconfirm_days'] ?? 0);
        $at = !empty($contact->confirmed_at) ? strtotime((string) $contact->confirmed_at . ' UTC') : false;
        if ($days > 0 && $at !== false && $at < $now - $days * 86400) return 'reconfirm';
        $off = json_decode((string) ($contact->prefs ?? ''), true);
        if (is_array($off) && in_array($category, $off, true)) return 'person_off';
        return '';
    }
}
