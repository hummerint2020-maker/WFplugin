<?php
namespace WorkforceOne\Requests;

if (!defined('ABSPATH')) exit;

/**
 * Presentation rules of the wp-admin request pages (Requests Hub, Face Reset Requests).
 * Pure: no WordPress calls.
 */
final class Hub
{
    /** Request types the hub can decide; the value is the row title prefix. */
    public const TYPES = ['leave', 'leave_cancellation', 'overtime', 'early_leave', 'shift_swap', 'face_reset', 'legacy_vacation', 'correction', 'day_off_work', 'hr_letter', 'schedule_change'];

    /** Outcomes of a decision; also the ?request_notice= / ?face_reset_notice= values. */
    public const APPROVED = 'approved';
    public const REJECTED = 'rejected';
    public const ADVANCED = 'advanced';
    public const ERROR = 'error';
    /** A swap the administrator approved last but whose schedule changed since the request: nothing was changed (3.31.120). */
    public const CHANGED = 'changed';
    /** The request moved to another approval level since the page was opened: nothing was changed (3.31.122). */
    public const MOVED = 'moved';
    /** A schedule change approved with some days not applied (changed since, too far back, a closed month...) (3.31.169). */
    public const SC_PARTIAL = 'sc_partial';
    /** A schedule change not approved: a day changed since the request and the setting is "apply nothing" (3.31.169). */
    public const SC_CHANGED = 'sc_changed';

    /** Payroll was being closed: nothing was changed, trying again helps (3.31.235). */
    public const PAYROLL_BUSY = 'payroll_busy';
    /** A vacation request from before version 3 that covers a closed payroll month: recorded from Leaves instead (3.31.235, owner). */
    public const CLOSED_MONTH = 'closed_month';

    public static function isDecision(string $decision): bool
    {
        return $decision === 'approve' || $decision === 'reject';
    }

    /** Outcome of a decision that completed (not moved to the next approval level). */
    public static function outcome(string $decision): string
    {
        return $decision === 'approve' ? self::APPROVED : self::REJECTED;
    }

    /** Outcome of a decision the approval engine refused: MOVED for a level that moved on, else ERROR (3.31.122). */
    public static function fromEngineError(string $code): string
    {
        return $code === 'approval_moved' ? self::MOVED : self::ERROR;
    }

    /** Outcome after the approval engine acted: final status, or ADVANCED while levels remain. */
    public static function workflowOutcome(?string $approvalStatus): string
    {
        $status = strtoupper((string) $approvalStatus);
        if ($status === 'APPROVED') return self::APPROVED;
        if ($status === 'REJECTED') return self::REJECTED;
        return self::ADVANCED;
    }

    /** True while an approval request still waits for a decision. */
    public static function isOpenApproval(?string $approvalStatus): bool
    {
        return $approvalStatus !== null && !in_array(strtoupper($approvalStatus), ['APPROVED', 'REJECTED'], true);
    }

    /**
     * "Approval" column: workflow level, peer (swaps) or a direct decision. A level with the administrators says why (QA 8):
     * $reason is an AdminReason code; '' or 'unknown' (rows saved before the reason was kept) give a neutral text.
     */
    public static function approvalLabel(string $type, int $approvalId, ?int $stepOrder, bool $assigned, bool $forAdministrators = false, string $reason = ''): string
    {
        if ($approvalId) {
            $label = 'Approval #' . $approvalId;
            if ($stepOrder !== null) $label .= ' · Level ' . $stepOrder . ($assigned ? ' · Assigned' : ($forAdministrators ? ' · ' . self::forAdministrators($reason) : ''));
            return $label;
        }
        return $type === 'shift_swap' ? 'Peer' : 'Legacy / direct';
    }

    /** "For an administrator (why)" for a level with the administrators. */
    public static function forAdministrators(string $reason): string
    {
        $why = ['self' => 'the approver made the request', 'no_manager' => 'no direct manager', 'no_managers_manager' => "no manager's manager",
            'no_team_manager' => 'no team manager', 'no_department_manager' => 'no department manager', 'no_hr' => 'HR not set', 'no_finance' => 'Finance not set',
            'approver_gone' => 'approver no longer active', 'no_login' => 'approver has no user account', 'moved_up' => 'moved up, nobody above'];
        return isset($why[$reason]) ? 'For an administrator (' . $why[$reason] . ')' : 'For an administrator';
    }

    /** "2h 5m" for a number of minutes. */
    public static function duration(int $minutes): string
    {
        return intdiv($minutes, 60) . 'h ' . ($minutes % 60) . 'm';
    }

    /** Joins the non-empty parts of a details cell with " · ". */
    public static function details(string ...$parts): string
    {
        return implode(' · ', array_values(array_filter($parts, static function ($p) { return $p !== ''; })));
    }

    /**
     * Oldest first, so the requests waiting longest are on top.
     * @param array<int, array{requested_at: string}> $rows
     * @return array<int, array{requested_at: string}>
     */
    public static function sortOldestFirst(array $rows): array
    {
        usort($rows, static function ($a, $b) { return strcmp((string) $a['requested_at'], (string) $b['requested_at']); });
        return $rows;
    }

    /** Notice shown after a hub decision, or null for an unknown key. */
    public static function hubNotice(string $key): ?string
    {
        $messages = [
            self::APPROVED => 'Request approved successfully.',
            self::REJECTED => 'Request rejected successfully.',
            self::ADVANCED => 'Approval recorded and moved to the next level.',
            self::ERROR => 'The request could not be processed.',
            self::CHANGED => 'Nothing was changed: a schedule day of this swap changed since the request. You can reject it.',
            self::MOVED => 'This request moved to another level since you opened the page; nothing was changed.',
            self::SC_PARTIAL => 'Approved, but not every day was applied; My requests and the Audit Log say why for each day.',
            self::PAYROLL_BUSY => 'Payroll is being closed or changed right now. Nothing was saved; try again in a moment.',
            self::CLOSED_MONTH => 'This request covers a closed payroll month, so it cannot be approved here. Reject it, then record the leave from Leaves.',
            self::SC_CHANGED => 'Nothing was changed: a day of this schedule change changed since the request. You can reject it.',
        ];
        return $messages[$key] ?? null;
    }

    /** The hub notice is shown as an error. */
    public static function isErrorNotice(string $key): bool
    {
        return $key === self::ERROR || $key === self::CHANGED || $key === self::MOVED || $key === self::SC_CHANGED || $key === self::PAYROLL_BUSY || $key === self::CLOSED_MONTH;
    }

    /** Notice shown after a Face Reset page decision, or null for an unknown key. */
    public static function faceResetNotice(string $key): ?string
    {
        $messages = [
            self::APPROVED => 'Face reset approved. The employee can now enroll a new face.',
            self::REJECTED => 'Face reset request rejected. The current enrollment remains active.',
            self::ADVANCED => 'Approval recorded and moved to the next level.',
            self::ERROR => 'The face reset request could not be processed.',
            self::MOVED => 'This request moved to another level since you opened the page; nothing was changed.',
        ];
        return $messages[$key] ?? null;
    }
}
