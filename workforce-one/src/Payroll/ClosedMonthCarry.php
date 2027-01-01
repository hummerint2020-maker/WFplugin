<?php
namespace WorkforceOne\Payroll;

use WorkforceOne\Platform\AuditLog;

if (!defined('ABSPATH')) exit;

/**
 * A change that is approved or made after its payroll month was closed (3.31.235, docs/tasks/leave-closed-month.md): the payslip stays as it is, and the
 * difference in pay goes to the first later month that is not closed, as one bonus or deduction saved together with the change, or neither is saved.
 *
 * guarded() goes around the transaction, before() and carry() inside it, around what changes the day. A change whose closed month guarded() did not
 * prepare is refused by before(). Who decides never learns the amount: it shows in Payroll and on the employee's own payslip.
 *
 * Days are lists of {employee, from, to}: editing a record can move it to another day, month or employee.
 */
final class ClosedMonthCarry
{
    /** The answer when the month is being closed or its adjustments changed right now: nothing was saved, trying again helps. */
    public const BUSY = 'payroll_busy';
    /** The answer when the pay, or whether the month is closed, could not be read: nothing was saved. */
    public const FAILED = 'save';

    /** @var AdjustmentStore */
    private $store;
    /** @var ClosedMonthPorts */
    private $ports;
    /** @var AuditLog */
    private $audit;
    /** @var array<string,true>|null "employee month" that guarded() read under the lock it holds now; null = it holds none */
    private $ready = null;
    /** @var bool guarded() holds the lock */
    private $held = false;
    /** @var array<string,list<string>> the closed months that guarded() read under the lock it holds now, by days: not read again inside the transaction, as that may make a table */
    private $known = [];
    /** @var list<array{employee:int,from:string,to:string,paid:bool}> what the last guarded() carried */
    private $carried = [];

    public function __construct(AdjustmentStore $store, ClosedMonthPorts $ports, AuditLog $audit)
    {
        $this->store = $store;
        $this->ports = $ports;
        $this->audit = $audit;
    }

    /** The closed months between two days. Nothing is read for days of this month or later: it cannot be closed yet. @return list<string>|null null = not known */
    public function monthsIn(string $from, string $to): ?array
    {
        if (!$this->past($from)) return [];
        if (isset($this->known["$from $to"])) return $this->known["$from $to"];
        $months = $this->ports->closedMonths($from, $to);
        if ($months === null) return null;
        sort($months);
        if ($this->held) $this->known["$from $to"] = $months;
        return $months;
    }

    /** The first month after $month that is not closed: where its differences go. @return string|null null = not known */
    public function target(string $month): ?string
    {
        $closed = $this->store->closedAfter($month);
        if ($closed === null) return null;
        do $month = self::next($month);
        while (in_array($month, $closed, true));
        return $month;
    }

    /**
     * Runs $work under the lock of closing a month, when a day is before this month; otherwise just runs it. What the pay is worked out from is read once
     * before, as that can make a table, which would end the transaction $work opens.
     * @param list<array{employee:int,from:string,to:string}> $days
     * @return mixed what $work returned, or BUSY or FAILED (then it did not run)
     */
    public function guarded(array $days, callable $work, int $wait = 20)
    {
        $this->carried = [];
        $past = false;
        foreach ($days as $d) $past = $past || $this->past($d['from']);
        if (!$past) return $work();
        return $this->ports->lock(function () use ($days, $work) {
            $this->held = true;
            try {
                $todo = $this->closed($days);
                if ($todo === null || ($todo && !$this->ports->schemaReady())) return self::FAILED;
                foreach ($todo as $x) {
                    if ($this->ports->pay($x['employee'], $x['month']) === false) return self::FAILED;
                }
                $this->ready = array_fill_keys(array_keys($todo), true);
                return $work();
            } finally {
                $this->held = false;
                $this->known = [];
                $this->ready = null;
            }
        }, self::BUSY, $wait);
    }

    /**
     * Inside the transaction, before the change: the pay of each closed month it touches.
     * @param list<array{employee:int,from:string,to:string}> $days as guarded() got them
     * @return array<string,array{employee:int,month:string,date:string,pay:float|null}>|null null = the change must not be made
     */
    public function before(array $days): ?array
    {
        $todo = $this->closed($days);
        if ($todo === null) return null;
        foreach ($todo as $k => $x) {
            if (!isset($this->ready[$k])) return null;
            $pay = $this->ports->pay($x['employee'], $x['month']);
            if ($pay === false) return null;
            $todo[$k]['pay'] = $pay;
        }
        return $todo;
    }

    /**
     * Inside the same transaction, after the change: the difference in each of those months goes to an open one.
     * @param array<string,array{employee:int,month:string,date:string,pay:float|null}> $before
     * @param string $kind a key of CarriedDifference::KINDS
     * @return bool false = the change must be taken back
     */
    public function carry(array $before, string $kind, int $id = 0): bool
    {
        foreach ($before as $x) {
            if ($x['pay'] === null) {   // not paid that month; or paid, and not in it any more (archived since, without a last working day)
                $slip = $this->ports->hasPayslip($x['employee'], $x['month']);
                if ($slip === null) return false;
                if (!$slip) continue;
                $this->audit->record('pay_adjustment_failed', 'employee', $x['employee'], $this->ports->name($x['employee']) . ' ' . $x['month'] . ': changed after it was closed, and their pay cannot be worked out again, so no difference was added: settle it by hand');
                $this->carried[] = ['employee' => $x['employee'], 'from' => $x['month'], 'to' => '', 'paid' => false];
                continue;
            }
            $after = $this->ports->pay($x['employee'], $x['month']);
            if ($after === false) return false;
            $diff = $after === null ? 0.0 : round($after - $x['pay'], 2);
            if (abs($diff) < 0.01) continue;
            $to = $this->target($x['month']);
            if ($to === null) return false;
            $n = 1;
            $said = $this->store->reasons($x['employee'], CarriedDifference::begins($kind, $id, $x['date']));
            if ($said === null) return false;
            if ($kind === 'day') $n = CarriedDifference::nextChange($said, $x['date']);   // a day can be changed many times, and each has its own difference
            $reason = CarriedDifference::reasonFor($kind, $id, $x['date'], $x['month'], $n);
            if (in_array($reason, $said, true)) continue;   // a request is approved once, so its difference is added once
            $paid = $this->ports->paidIn($x['employee'], $to);   // somebody who left gets no pay there: the row stays for who settles it
            if ($paid === null) return false;
            $bonus = $diff > 0 ? 'bonus' : 'deduction';
            if (!$this->store->add($x['employee'], $to, $bonus, abs($diff), $reason, $this->ports->actorId(), $this->ports->now())) return false;
            $this->audit->record('pay_adjustment_added', 'employee', $x['employee'], $this->ports->name($x['employee']) . ' ' . $to . ': ' . $bonus . ' — ' . $reason . ($paid ? '' : ' — no pay in that month: settle it by hand'));
            $this->carried[] = ['employee' => $x['employee'], 'from' => $x['month'], 'to' => $to, 'paid' => $paid];
        }
        return true;
    }

    /** What the last guarded() carried, once its work was saved. To '' = a payslip that could not be worked out again. @return list<array{employee:int,from:string,to:string,paid:bool}> */
    public function carried(): array
    {
        return $this->carried;
    }

    /**
     * The employees' closed months among the days, each once; its date is the last one given for it.
     * @param list<array{employee:int,from:string,to:string}> $days
     * @return array<string,array{employee:int,month:string,date:string,pay:null}>|null
     */
    private function closed(array $days): ?array
    {
        $out = [];
        foreach ($days as $d) {
            $months = $this->monthsIn($d['from'], $d['to']);
            if ($months === null) return null;
            foreach ($months as $m) $out[$d['employee'] . ' ' . $m] = ['employee' => $d['employee'], 'month' => $m, 'date' => $d['to'], 'pay' => null];
        }
        return $out;
    }

    private function past(string $day): bool
    {
        return substr($day, 0, 7) < $this->ports->thisMonth();
    }

    private static function next(string $month): string
    {
        return gmdate('Y-m', (int) strtotime($month . '-01 +1 month UTC'));
    }
}
