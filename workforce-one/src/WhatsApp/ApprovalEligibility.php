<?php
namespace WorkforceOne\WhatsApp;

if (!defined('ABSPATH')) exit;

/**
 * Whether a waiting leave level is sent to its approver as a WhatsApp prompt (W2, docs/tasks/whatsapp-w2.md §1.1), and why not.
 * The order is the order of the checks; '' means yes.
 *
 * Pure: no WordPress calls.
 */
final class ApprovalEligibility
{
    public const REASONS = ['off', 'not_linked', 'reconfirm', 'not_opted', 'self', 'days', 'cap', 'account', 'gone'];

    /**
     * @param object|null $contact the approver's WhatsApp contact (state, approve, confirmed_at)
     * @param array<string,mixed> $s ApprovalSettings::get()
     * @param array{requester_user_id:int,days:float}|null $facts the request (null: no longer waiting)
     * @param bool $needsReconfirm W1's 180-day rule for this contact
     * @param bool $accountOk an active employee, or an administrator with no employee record
     */
    public static function why(?object $contact, array $s, int $approverUserId, ?array $facts, bool $needsReconfirm, bool $accountOk, int $promptsToday): string
    {
        if (empty($s['leave'])) return 'off';
        if (!$contact || (string) ($contact->state ?? '') !== 'confirmed') return 'not_linked';
        if ($needsReconfirm) return 'reconfirm';
        if (empty($contact->approve)) return 'not_opted';
        if ($facts === null) return 'gone';
        if ((int) $facts['requester_user_id'] === $approverUserId) return 'self';   // their own request: in the app (owner OQ7)
        if ((float) $facts['days'] > (float) $s['max_days']) return 'days';
        if (!$accountOk) return 'account';
        if ($promptsToday >= (int) $s['daily']) return 'cap';
        return '';
    }
}
