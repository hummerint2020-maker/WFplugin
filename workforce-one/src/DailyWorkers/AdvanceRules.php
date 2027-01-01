<?php
namespace WorkforceOne\DailyWorkers;

if (!defined('ABSPATH')) exit;

/** What a payout may take of a worker's advances (3.31.236). Pure: no WordPress calls. */
final class AdvanceRules
{
    /**
     * The advances given up to $until that no payout has taken: the lowest it gets from that day on. Without a later payout that is simply "given up to $until, less taken"; with one
     * (an earlier period paid again after a cancel) what the later one took is not taken a second time.
     * @param list<array{on:string,amount:float}> $given
     * @param list<array{on:string,amount:float}> $taken by payouts that are not cancelled; on = the last day of the payout's period
     */
    public static function available(array $given, array $taken, string $until): float
    {
        $days = [$until => true];
        foreach ($taken as $t) if ($t['on'] > $until) $days[$t['on']] = true;
        $least = null;
        foreach (array_keys($days) as $d) {
            $left = 0.0;
            foreach ($given as $g) if ($g['on'] <= $d) $left += $g['amount'];
            foreach ($taken as $t) if ($t['on'] <= $d) $left -= $t['amount'];
            $least = $least === null ? $left : min($least, $left);
        }
        return max(0.0, PayRules::money((float) $least));
    }
}
