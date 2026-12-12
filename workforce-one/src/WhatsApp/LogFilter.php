<?php
namespace WorkforceOne\WhatsApp;

if (!defined('ABSPATH')) exit;

/**
 * The WhatsApp log's filters from the page's query string, checked (docs/tasks/whatsapp-log.md §3): outcome, employee, kind, period
 * (today, 7 days, 30 days, or from-to within the 30 days kept), and the keyset cursor (before / after an id).
 *
 * Pure: no WordPress calls.
 */
final class LogFilter
{
    public const PERIODS = ['today', '7', '30', 'custom'];

    /**
     * @param array<string,mixed> $get @param list<string> $kinds
     * @return array{bucket:string,user:int,kind:string,period:string,from:string,to:string,before:int,after:int}
     */
    public static function fromQuery(array $get, string $todayLocal, array $kinds): array
    {
        $bucket = (string) ($get['outcome'] ?? '');
        $kind = (string) ($get['kind'] ?? '');
        $period = (string) ($get['period'] ?? '7');
        if (!in_array($period, self::PERIODS, true)) $period = '7';
        $today = strtotime($todayLocal . ' 00:00:00 UTC');
        $oldest = gmdate('Y-m-d', $today - 29 * 86400);
        $from = gmdate('Y-m-d', $period === 'today' ? $today : $today - ((int) ($period === '30' ? 29 : 6)) * 86400);
        $to = $todayLocal;
        if ($period === 'custom') {
            $f = self::date((string) ($get['from'] ?? '')) ?? $from;
            $t = self::date((string) ($get['to'] ?? '')) ?? $todayLocal;
            if ($f > $t) [$f, $t] = [$t, $f];
            $from = max($f, $oldest);
            $to = min(max($t, $from), $todayLocal);
        }
        return ['bucket' => in_array($bucket, LogRow::BUCKETS, true) ? $bucket : '', 'user' => max(0, (int) ($get['user'] ?? 0)),
            'kind' => in_array($kind, $kinds, true) ? $kind : '', 'period' => $period, 'from' => $from, 'to' => $to,
            'before' => max(0, (int) ($get['before'] ?? 0)), 'after' => max(0, (int) ($get['after'] ?? 0))];
    }

    private static function gmdate(string $d): ?string
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && checkdate((int) substr($d, 5, 2), (int) substr($d, 8, 2), (int) substr($d, 0, 4)) ? $d : null;
    }
}
