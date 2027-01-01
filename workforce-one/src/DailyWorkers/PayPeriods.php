<?php
namespace WorkforceOne\DailyWorkers;

if (!defined('ABSPATH')) exit;

/**
 * Which days a payout covers (3.31.236, docs/tasks/daily-worker-payouts.md). Pure: no WordPress calls.
 *
 * A period used to be found by its first day only, so a site that went from daily to weekly pay in the middle of a week read as paid for the whole week and its other days
 * could not be paid (R39). Now a day belongs to the valid payout that covers it; the days between two payouts are a period of their own.
 */
final class PayPeriods
{
    /**
     * @param string $kind daily | weekly
     * @param int $weekStart 0 = Sunday … 6 = Saturday
     * @param list<array{id:int,start:string,end:string}> $paid the site's payouts that are not cancelled
     * @return array{start:string,end:string,payout:int} payout: the one that covers the day, 0 when none does
     */
    public static function stretch(string $date, string $kind, int $weekStart, array $paid): array
    {
        $p = self::covering($date, $paid);
        if ($p !== null) return ['start' => $p['start'], 'end' => $p['end'], 'payout' => $p['id']];
        [$first, $last] = PayRules::period($date, $kind, $weekStart);
        $start = $end = $date;
        while ($start > $first && self::covering(self::day($start, -1), $paid) === null) $start = self::day($start, -1);
        while ($end < $last && self::covering(self::day($end, 1), $paid) === null) $end = self::day($end, 1);
        return ['start' => $start, 'end' => $end, 'payout' => 0];
    }

    /**
     * The periods that days not paid yet are in, newest first.
     * @param list<string> $days
     * @param list<array{id:int,start:string,end:string}> $paid
     * @return list<array{start:string,end:string}>
     */
    public static function unpaid(array $days, string $kind, int $weekStart, array $paid, int $most): array
    {
        rsort($days);
        $out = [];
        foreach ($days as $d) {
            $s = self::stretch($d, $kind, $weekStart, $paid);
            if ($s['payout']) continue;   // left behind in a paid period: its page says so
            $out[$s['start']] = ['start' => $s['start'], 'end' => $s['end']];
            if (count($out) >= $most) break;
        }
        return array_values($out);
    }

    /** A payout's number on paper and in the Audit Log. */
    public static function number(string $start, int $id): string
    {
        return 'DW-' . substr($start, 0, 4) . '-' . str_pad((string) $id, 3, '0', STR_PAD_LEFT);
    }

    public static function day(string $date, int $add): string
    {
        return gmdate('Y-m-d', (int) strtotime($date . ' 12:00:00 UTC') + $add * 86400);
    }

    /** The one that starts on the day first: two over the same days (versions before 3.31.236) are each opened by their own first day. @param list<array{id:int,start:string,end:string}> $paid @return array{id:int,start:string,end:string}|null */
    private static function covering(string $date, array $paid): ?array
    {
        foreach ($paid as $p) if ($p['start'] === $date) return $p;
        foreach ($paid as $p) if ($p['start'] <= $date && $p['end'] >= $date) return $p;
        return null;
    }
}
