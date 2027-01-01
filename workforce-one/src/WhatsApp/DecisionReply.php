<?php
namespace WorkforceOne\WhatsApp;

if (!defined('ABSPATH')) exit;

/**
 * What a decision from WhatsApp did (W2, docs/tasks/whatsapp-w2.md §2.2.9): the token's next state, its outcome, and the answer
 * sent back. In: leave_decide()'s code and outcome.
 *
 * Pure: no WordPress calls.
 */
final class DecisionReply
{
    /** @return array{state:string,outcome:string,reply:string} state: used | void | open (try again) */
    public static function map(string $code, string $outcome): array
    {
        if ($code === 'done' && $outcome === 'APPROVED') return ['state' => 'used', 'outcome' => 'approved', 'reply' => 'approved'];
        if ($code === 'rejected' || ($code === 'done' && $outcome === 'REJECTED')) return ['state' => 'used', 'outcome' => 'rejected', 'reply' => 'rejected'];
        if ($code === 'done' && strpos($outcome, 'WAITING') === 0) return ['state' => 'used', 'outcome' => 'advanced', 'reply' => 'advanced'];
        if ($code === 'done') return ['state' => 'void', 'outcome' => 'decided', 'reply' => 'decided'];
        if ($code === 'moved') return ['state' => 'void', 'outcome' => 'moved', 'reply' => 'moved'];
        if (in_array($code, ['access', 'self', 'employee'], true)) return ['state' => 'void', 'outcome' => 'access', 'reply' => 'access'];
        if ($code === 'approval_note_required' || $code === 'note') return ['state' => 'open', 'outcome' => '', 'reply' => 'note'];
        if ($code === 'payroll_busy') return ['state' => 'open', 'outcome' => '', 'reply' => 'busy'];   // a month is being closed (3.31.235): the same reply works in a moment
        if ($code === 'save') return ['state' => 'open', 'outcome' => '', 'reply' => 'failed'];
        return ['state' => 'void', 'outcome' => 'failed', 'reply' => 'failed'];
    }
}
