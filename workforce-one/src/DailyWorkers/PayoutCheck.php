<?php
namespace WorkforceOne\DailyWorkers;

if (!defined('ABSPATH')) exit;

/**
 * What is missing from a payout before it locks its days (3.31.236, docs/tasks/daily-worker-payouts.md §2). Pure: no WordPress calls.
 *
 * Kinds: no_sheet (the foreman saved no sheet), no_sign_in (nobody signed in at a site where workers do it themselves), today_self (its last day is today and some have not
 * signed in yet), unmarked (a saved day without a mark for somebody of the site), waiting (a change nobody decided); rest (a rest day without a sheet: only said).
 */
final class PayoutCheck
{
    /**
     * @param array{site:int,start:string,end:string,today:string,mode:string,site_start:?string,site_end:?string,rest:list<int>,
     *   moves:list<array{id:int,worker:int,site:int,from:string}>,sheets:list<string>,records:list<array{worker:int,date:string,site:int}>,
     *   changes:list<array{id:int,date:string,worker:int}>} $f records: the days recorded in the period, at any site, of the site's workers and of anybody at it
     * @return list<array{kind:string,date:string,workers:list<int>,signed:int,change:int}>
     */
    public static function items(array $f): array
    {
        $recorded = $here = $away = [];
        $lastHere = '';
        foreach ($f['records'] as $r) {
            $recorded[$r['date']][$r['worker']] = true;
            if ($r['site'] !== $f['site']) {
                $away[$r['date']][$r['worker']] = true;
                continue;
            }
            $here[$r['date']] = ($here[$r['date']] ?? 0) + 1;
            $lastHere = max($lastHere, $r['date']);
        }
        $foreman = SiteRules::allows($f['mode'], 'foreman');
        $out = [];
        for ($d = $f['start']; $d <= $f['end'] && $d <= $f['today']; $d = PayPeriods::day($d, 1)) {
            if ($f['site_start'] && $d < $f['site_start']) continue;
            if ($f['site_end'] && $d > $f['site_end'] && $d > $lastHere) continue;   // over; unless it went on and somebody was recorded after it
            $signed = $here[$d] ?? 0;
            $belong = $missing = [];
            foreach (SiteRoster::at($f['moves'], $f['site'], $d) as $w) {
                if (isset($away[$d][$w])) continue;   // recorded at another site that day
                $belong[] = $w;
                if (!isset($recorded[$d][$w])) $missing[] = $w;
            }
            if (!$belong) continue;
            if (in_array($d, $f['sheets'], true)) $kind = $missing ? 'unmarked' : '';
            elseif ($foreman) $kind = $d === $f['today'] || ($f['mode'] === 'foreman' && $signed && !$missing) ? '' : 'no_sheet';   // today's can still be saved, and paying is refused until it is; signed in themselves before the site became foreman only: nobody is missing
            elseif ($d === $f['today']) $kind = $d === $f['end'] && $missing ? 'today_self' : '';
            else $kind = $signed ? '' : 'no_sign_in';   // some came: not signing in is how absence looks there
            if ($kind === '') continue;
            if ($kind !== 'unmarked' && !$signed && in_array((int) gmdate('w', (int) strtotime($d . ' 12:00:00 UTC')), $f['rest'], true)) $kind = 'rest';
            $out[] = ['kind' => $kind, 'date' => $d, 'workers' => $missing, 'signed' => $signed, 'change' => 0];
        }
        foreach ($f['changes'] as $c) $out[] = ['kind' => 'waiting', 'date' => $c['date'], 'workers' => [$c['worker']], 'signed' => 0, 'change' => $c['id']];
        usort($out, static function ($a, $b) { return [$a['date'], $a['change']] <=> [$b['date'], $b['change']]; });
        return $out;
    }

    /** @param list<array{kind:string}> $items */
    public static function needsYes(array $items): bool
    {
        foreach ($items as $i) if ($i['kind'] !== 'rest') return true;
        return false;
    }

    /**
     * What the person looked at, in short: another one means that a figure or the list is not what they saw.
     * @param array<int,array<string,mixed>> $lines
     * @param list<array{kind:string,date:string,workers:list<int>,signed:int,change:int}> $items
     */
    public static function seal(int $site, string $start, string $end, array $lines, array $items): string
    {
        $l = [];
        foreach ($lines as $x) $l[] = implode('|', [(int) $x['worker_id'], ...array_map(static function ($k) use ($x) { return number_format((float) $x[$k], 2, '.', ''); }, ['days', 'extra_hours', 'amount', 'advance', 'net'])]);
        $i = [];
        foreach ($items as $x) {
            $w = $x['workers'];
            sort($w);
            $i[] = implode('|', [$x['kind'], $x['date'], $x['change'], implode(',', $w)]);
        }
        sort($l);
        sort($i);
        return substr(hash('sha256', implode("\n", [$site . '|' . $start . '|' . $end, implode(';', $l), implode(';', $i)])), 0, 32);
    }

    /** For the Audit Log: what was accepted. No amounts. @param list<array{kind:string,date:string,workers:list<int>,signed:int,change:int}> $items */
    public static function auditText(array $items): string
    {
        $out = [];
        foreach ($items as $i) {
            $n = count($i['workers']);
            if ($i['kind'] === 'no_sheet') $out[] = $i['date'] . ' no sheet';
            elseif ($i['kind'] === 'no_sign_in') $out[] = $i['date'] . ' nobody signed in';
            elseif ($i['kind'] === 'today_self') $out[] = $i['date'] . ' ' . $n . ' not signed in yet';
            elseif ($i['kind'] === 'unmarked') $out[] = $i['date'] . ' ' . $n . ' not marked';
            elseif ($i['kind'] === 'waiting') $out[] = 'change #' . $i['change'] . ' waiting';
        }
        return implode('; ', $out);
    }
}
