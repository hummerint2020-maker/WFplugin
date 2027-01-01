<?php
namespace WorkforceOne\DailyWorkers;

if (!defined('ABSPATH')) exit;

/** Who belongs to a site on a day: the worker's last move on or before it (3.31.236). Pure: no WordPress calls. */
final class SiteRoster
{
    /**
     * @param list<array{id:int,worker:int,site:int,from:string}> $moves in any order
     * @return list<int> the workers whose site on $date is $site
     */
    public static function at(array $moves, int $site, string $date): array
    {
        $last = [];
        foreach ($moves as $m) {
            if ($m['from'] > $date) continue;
            $w = $m['worker'];
            if (!isset($last[$w]) || [$m['from'], $m['id']] > [$last[$w]['from'], $last[$w]['id']]) $last[$w] = $m;
        }
        $out = [];
        foreach ($last as $w => $m) if ($m['site'] === $site) $out[] = $w;
        sort($out);
        return $out;
    }
}
