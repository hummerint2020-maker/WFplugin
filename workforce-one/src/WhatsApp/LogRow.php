<?php
namespace WorkforceOne\WhatsApp;

if (!defined('ABSPATH')) exit;

/**
 * What happened to one outbox row, as a bucket and a reason code (docs/tasks/whatsapp-log.md §3). The words are the trait's.
 * Buckets: sent, delivered, waiting, failed, not_sent. A queued row waits because the number is not working (disconnected) or the
 * site is paused after a refusal (gw_paused), read from the health option at view time; otherwise for its own reason.
 *
 * Pure: no WordPress calls.
 */
final class LogRow
{
    public const BUCKETS = ['sent', 'delivered', 'waiting', 'failed', 'not_sent'];

    /**
     * @param object $r an outbox row (status, reason, gw_status) @param array<string,mixed> $health
     * @return array{bucket:string,reason:string,tone:string}
     */
    public static function describe(object $r, array $health, int $now): array
    {
        $status = (string) ($r->status ?? '');
        $reason = (string) ($r->reason ?? '');
        $gw = strtoupper((string) ($r->gw_status ?? ''));
        switch ($status) {
            case 'sent':
                if ($gw === 'READ') return ['bucket' => 'delivered', 'reason' => 'read', 'tone' => 'ok'];
                if ($gw === 'DELIVERED') return ['bucket' => 'delivered', 'reason' => 'delivered', 'tone' => 'ok'];
                return ['bucket' => 'sent', 'reason' => '', 'tone' => 'ok'];
            case 'merged':
                return ['bucket' => 'sent', 'reason' => 'summary', 'tone' => 'ok'];
            case 'queued':
            case 'sending':
                // The number's state now wins over an older hold (quiet hours, a limit) written when it was held (review 12).
                if ((int) ($health['stop_until'] ?? 0) > $now) $reason = 'gw_paused';
                elseif (($health['status'] ?? '') !== 'ACTIVE') $reason = 'disconnected';
                return ['bucket' => 'waiting', 'reason' => $reason, 'tone' => 'wait'];
            case 'unknown':
                return ['bucket' => 'waiting', 'reason' => 'checking', 'tone' => 'wait'];
            case 'expired':
                return ['bucket' => 'not_sent', 'reason' => $reason !== '' ? $reason : 'ttl', 'tone' => 'bad'];
            case 'failed':
                return ['bucket' => 'failed', 'reason' => $reason !== '' ? $reason : 'gw_error', 'tone' => 'bad'];
        }
        return ['bucket' => 'not_sent', 'reason' => $reason, 'tone' => 'off'];
    }

    /** The statuses (and gateway states) a bucket filter selects. @return array{status:list<string>,gw:list<string>} */
    public static function filter(string $bucket): array
    {
        switch ($bucket) {
            case 'sent': return ['status' => ['sent', 'merged'], 'gw' => []];
            case 'delivered': return ['status' => ['sent'], 'gw' => ['DELIVERED', 'READ']];
            case 'waiting': return ['status' => ['queued', 'sending', 'unknown'], 'gw' => []];
            case 'failed': return ['status' => ['failed'], 'gw' => []];
            case 'not_sent': return ['status' => ['expired'], 'gw' => []];
        }
        return ['status' => [], 'gw' => []];
    }
}
