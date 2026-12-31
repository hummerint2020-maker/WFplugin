<?php
namespace WorkforceOne\Payroll;

if (!defined('ABSPATH')) exit;

/**
 * Salary advances (3.31.109, approvals stage 5; owner decisions 2026-10-17, docs/tasks/approvals.md,
 * mockup docs/mockups/new-types/): the limits, the checks on a request, and the instalments taken off
 * the pay. Pure: no WordPress calls.
 */
final class Advances
{
    public const DEFAULTS = [
        'months_salary' => 1.0,   // the most per advance, in months of salary (0 = no limit by salary)
        'max_amount' => 0.0,      // a fixed most per advance (0 = none)
        'max_instalments' => 12,
        'one_open' => 1,          // one open advance at a time (owner decision 1)
        'min_service_months' => 0,
        'max_moves' => 1,         // how many times Finance may move an instalment to the end, per advance (0 = no limit)
    ];

    /** @param mixed $saved @return array{months_salary:float,max_amount:float,max_instalments:int,one_open:int,min_service_months:int,max_moves:int} */
    public static function settings($saved): array
    {
        $s = is_array($saved) ? $saved : [];
        $num = static function ($v, float $d, float $min, float $max): float { return is_numeric($v) ? max($min, min($max, round((float) $v, 2))) : $d; };
        return [
            'months_salary' => $num($s['months_salary'] ?? null, self::DEFAULTS['months_salary'], 0, 24),
            'max_amount' => $num($s['max_amount'] ?? null, self::DEFAULTS['max_amount'], 0, 10000000),
            'max_instalments' => (int) $num($s['max_instalments'] ?? null, self::DEFAULTS['max_instalments'], 1, 60),
            'one_open' => array_key_exists('one_open', $s) ? (empty($s['one_open']) ? 0 : 1) : self::DEFAULTS['one_open'],
            'min_service_months' => (int) $num($s['min_service_months'] ?? null, self::DEFAULTS['min_service_months'], 0, 120),
            'max_moves' => (int) $num($s['max_moves'] ?? null, self::DEFAULTS['max_moves'], 0, 12),
        ];
    }

    /**
     * The most one employee may ask for (INF = no limit), or null when it cannot be known: the limit is in
     * months of salary, the salary is not on file and there is no fixed most.
     */
    public static function limit(?float $salary, array $settings): ?float
    {
        $fixed = $settings['max_amount'] > 0 ? (float) $settings['max_amount'] : INF;
        if ($settings['months_salary'] <= 0) return $fixed;
        if ($salary === null || $salary <= 0) return is_finite($fixed) ? $fixed : null;
        return min(round($salary * $settings['months_salary'], 2), $fixed);
    }

    /**
     * Why a request cannot be sent, or null.
     * @param array{amount:float,instalments:int,limit:?float,open:bool,service_months:int} $f
     */
    public static function check(array $f, array $settings): ?string
    {
        if (!($f['amount'] > 0) || $f['amount'] > self::MOST) return 'amount';
        if ($f['instalments'] < 1 || $f['instalments'] > $settings['max_instalments']) return 'instalments';
        if ((int) round($f['amount'] * 100) < $f['instalments']) return 'amount';   // an instalment is at least one cent
        if ($f['limit'] === null) return 'no_salary';
        if ($f['amount'] > $f['limit'] + 0.004) return 'limit';
        if ($settings['one_open'] && $f['open']) return 'open';
        if ($f['service_months'] < $settings['min_service_months']) return 'service';
        return null;
    }

    /**
     * An instalment paid back outside payroll (3.31.232, docs/tasks/net-below-zero.md §13) has this plus the number of its payment in taken_run_id: it is not open,
     * so no payslip takes it, and it is not of a closed month, so reopening one does not give it back. Months are never numbered that high.
     */
    public const OUTSIDE = 2000000000;

    /** Whether taken_run_id is a closed month's: the instalment is on a payslip. */
    public static function byPayslip(int $taken): bool
    {
        return $taken > 0 && $taken <= self::OUTSIDE;
    }

    /** The most one advance can be (the column holds 12 digits with 2 decimals). */
    public const MOST = 9999999.99;

    /** Equal instalments in whole cents; the last one takes the rounding so they add up to the amount. @return list<float> */
    public static function split(float $amount, int $instalments): array
    {
        $instalments = max(1, $instalments);
        $cents = (int) round($amount * 100);
        $each = intdiv($cents, $instalments);
        $out = array_fill(0, $instalments, (float) ($each / 100));
        $out[$instalments - 1] = (float) (($cents - $each * ($instalments - 1)) / 100);
        return $out;
    }

    /** The months from the one after $paid_date (Y-m-d), one per instalment. @return list<string> Y-m */
    public static function months(string $paid_date, int $instalments): array
    {
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $paid_date) ?: new \DateTimeImmutable('today');
        $d = $d->modify('first day of next month');
        $out = [];
        for ($i = 0; $i < max(1, $instalments); $i++) $out[] = $d->modify('+' . $i . ' month')->format('Y-m');
        return $out;
    }

    /** The month after the last of these months (where a skipped instalment goes). @param list<string> $months */
    public static function after(array $months): string
    {
        sort($months);
        $last = $months ? end($months) : gmdate('Y-m');
        return (new \DateTimeImmutable($last . '-01'))->modify('+1 month')->format('Y-m');
    }

    /** Whole months between two days (service). */
    public static function serviceMonths(string $since, string $today): int
    {
        $a = \DateTimeImmutable::createFromFormat('!Y-m-d', substr($since, 0, 10));
        $b = \DateTimeImmutable::createFromFormat('!Y-m-d', $today);
        if (!$a || !$b || $a > $b) return 0;
        $diff = $a->diff($b);
        return $diff->y * 12 + $diff->m;
    }

    /**
     * What an advance may take of a month's pay (3.31.232, issue #122): only what is left after everything else, so it never brings the net below zero.
     * The instalments are taken whole, in the order given (the oldest first), until the money ends; at most one is taken in part.
     * @param float $available the pay before the advance
     * @param list<array{reason:string,parts:list<array{id:int,amount:float}>,rest?:bool}> $lines one per line of the payslip
     * @return array{due:float,taken:float,left:float,lines:list<array{reason:string,amount:float,ids:list<int>,rest:bool,part:array{id:int,taken:float,of:float}|null,of?:float}>,open:list<array{id:int,reason:string,amount:float}>}
     */
    public static function cover(float $available, array $lines): array
    {
        $money = max(0, (int) round($available * 100));
        $due = 0;
        $taken = 0;
        $out = [];
        $open = [];
        foreach ($lines as $l) {
            $ids = [];
            $sum = 0;
            $left = 0;
            $part = null;
            foreach ($l['parts'] as $p) {
                $of = (int) round((float) $p['amount'] * 100);
                $due += $of;
                $take = min($of, $money);
                $money -= $take;
                $sum += $take;
                $left += $of - $take;
                if ($take <= 0) continue;
                $ids[] = (int) $p['id'];
                if ($take < $of) $part = ['id' => (int) $p['id'], 'taken' => $take / 100, 'of' => $of / 100];
            }
            $taken += $sum;
            if ($ids) $out[] = ['reason' => (string) $l['reason'], 'amount' => $sum / 100, 'ids' => $ids, 'rest' => !empty($l['rest']), 'part' => $part] + ($left > 0 ? ['of' => ($sum + $left) / 100] : []);
            if ($left > 0) $open[] = ['id' => empty($l['rest']) ? (int) $l['parts'][0]['id'] : 0, 'reason' => (string) $l['reason'], 'amount' => $left / 100];
        }
        return ['due' => $due / 100, 'taken' => $taken / 100, 'left' => ($due - $taken) / 100, 'lines' => $out, 'open' => $open];
    }

    /**
     * The rows that become one again when a month is reopened: an instalment it had taken in part, and the rest of it, both open in the same month.
     * @param object[] $rows the instalments of its advances as they are while it is still closed: id, advance_id, month, seq, amount, moved, taken_run_id
     * @return list<array{keep:object,amount:float,moved:int,drop:list<object>}>
     */
    public static function rejoin(array $rows, int $run): array
    {
        $groups = [];
        foreach ($rows as $r) {
            if ((int) $r->taken_run_id !== 0 && (int) $r->taken_run_id !== $run) continue;   // another month has it
            $groups[(int) $r->advance_id . '|' . (int) $r->seq . '|' . $r->month][] = $r;
        }
        $out = [];
        foreach ($groups as $g) {
            if (count($g) < 2 || !array_filter($g, static function ($r) use ($run) { return (int) $r->taken_run_id === $run; })) continue;
            usort($g, static function ($a, $b) { return (int) $a->id <=> (int) $b->id; });
            $cents = 0;
            $moved = 0;
            foreach ($g as $r) { $cents += (int) round((float) $r->amount * 100); $moved += (int) $r->moved; }
            $out[] = ['keep' => $g[0], 'amount' => $cents / 100, 'moved' => min(255, $moved), 'drop' => array_slice($g, 1)];
        }
        return $out;
    }

    /**
     * Which instalments an amount paid back another way covers: first the ones a closed month should have taken, the oldest first; then from the last one back, so that
     * next month's deduction stays as it is and the advance ends earlier.
     * @param object[] $rows the open instalments of the advance: id, month, seq, amount
     * @param list<string> $closed the closed months (Y-m)
     * @return array{whole:list<int>,part:array{id:int,taken:float,of:float}|null}|null null: more than what is left
     */
    public static function repay(float $amount, array $rows, array $closed): ?array
    {
        usort($rows, static function ($a, $b) use ($closed) {
            $x = in_array((string) $a->month, $closed, true);
            $y = in_array((string) $b->month, $closed, true);
            if ($x !== $y) return $x ? -1 : 1;
            $order = [(string) $a->month, (int) $a->seq, (int) $a->id] <=> [(string) $b->month, (int) $b->seq, (int) $b->id];
            return $x ? $order : -$order;
        });
        $money = (int) round($amount * 100);
        $whole = [];
        $part = null;
        foreach ($rows as $r) {
            if ($money <= 0) break;
            $of = (int) round((float) $r->amount * 100);
            if ($of <= $money) { $whole[] = (int) $r->id; $money -= $of; continue; }
            $part = ['id' => (int) $r->id, 'taken' => $money / 100, 'of' => $of / 100];
            $money = 0;
        }
        return $money > 0 ? null : ['whole' => $whole, 'part' => $part];
    }
}
