<?php
namespace WorkforceOne\Payroll;

if (!defined('ABSPATH')) exit;

/**
 * The people somebody must look at before a month is closed (3.31.233, issue #122; docs/tasks/net-below-zero.md §4): a net below zero, an advance the
 * pay did not cover, and a month with no attendance. Pure: no WordPress calls.
 */
final class BeforeClosing
{
    /**
     * @param array<int,array{employee:object,pay:?array<string,mixed>}> $people payroll_month() rows, or the payslips of a closed month (an old one may not have the new keys)
     * @return list<array{id:int,name:string,net:float,before:float,below:bool,advance:array{due:float,taken:float,left:float}|null,unpaid:float|null}>
     */
    public static function people(array $people): array
    {
        $out = [];
        foreach ($people as $x) {
            $p = $x['pay'];
            if ($p === null) continue;
            $net = (float) $p['net'];
            $advance = $p['advance'] ?? null;
            $advance = $advance && (float) $advance['left'] > 0 ? ['due' => (float) $advance['due'], 'taken' => (float) $advance['taken'], 'left' => (float) $advance['left']] : null;
            $none = $p['no_attendance'] ?? null;
            if ($net >= 0 && !$advance && !$none) continue;
            $out[] = ['id' => (int) $x['employee']->id, 'name' => (string) $x['employee']->name, 'net' => $net, 'before' => (float) ($p['before_advance'] ?? $net),
                'below' => $net < 0, 'advance' => $advance, 'unpaid' => $none ? (float) $none['amount'] : null];
        }
        return $out;
    }

    /** The list as one fixed text: the same people with the same figures give the same text, whatever their order; one cent more gives another. @param list<array<string,mixed>> $list */
    public static function text(array $list): string
    {
        $f = static function ($v) { return $v === null ? '-' : number_format((float) $v, 2, '.', ''); };
        $lines = array_map(static function ($p) use ($f) {
            return implode(':', [(int) $p['id'], $f($p['net']), $f($p['before']), $f($p['advance']['due'] ?? null), $f($p['advance']['taken'] ?? null), $f($p['unpaid'])]);
        }, $list);
        sort($lines);
        return implode('|', $lines);
    }

    /** How many of each, for the Audit Log. No amounts: it is open to more people than payroll. @param list<array<string,mixed>> $list */
    public static function counts(array $list): string
    {
        $n = ['below zero' => 0, 'advance not covered' => 0, 'no attendance' => 0];
        foreach ($list as $p) foreach (self::reasons($p) as $r) $n[$r]++;
        $out = [];
        foreach ($n as $what => $count) if ($count) $out[] = $count . ' ' . $what;
        return implode(', ', $out);
    }

    /** @param array<string,mixed> $p one of people() @return list<string> below zero | advance not covered | no attendance */
    public static function reasons(array $p): array
    {
        return array_keys(array_filter(['below zero' => $p['below'], 'advance not covered' => $p['advance'] !== null, 'no attendance' => $p['unpaid'] !== null]));
    }
}
