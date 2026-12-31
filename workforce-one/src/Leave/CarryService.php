<?php
namespace WorkforceOne\Leave;

use WorkforceOne\Leave\Data\LeaveCarryQuery;
use WorkforceOne\Leave\Data\LeaveCarryStore;
use WorkforceOne\Platform\AuditLog;
use WorkforceOne\Platform\Clock;
use WorkforceOne\Platform\WholeSave;
use WorkforceOne\Support\Format;

if (!defined('ABSPATH')) exit;

/**
 * Days carried into the next leave year follow the year they came from (3.31.233, docs/tasks/leave-carry.md).
 *
 * moved() runs inside the caller's transaction, right after the year's own row changed. make(), setByHr() and settle() own theirs. The older year's row is
 * always taken first, so two of them wait for each other and never block each other.
 */
final class CarryService
{
    /** How many years a change goes on through, at most. */
    private const YEARS = 5;

    /** @var LeaveCarryStore */
    private $store;
    /** @var LeaveCarryQuery */
    private $query;
    /** @var WholeSave */
    private $save;
    /** @var AuditLog */
    private $audit;
    /** @var Clock */
    private $clock;

    public function __construct(LeaveCarryStore $store, LeaveCarryQuery $query, WholeSave $save, AuditLog $audit, Clock $clock)
    {
        $this->store = $store;
        $this->query = $query;
        $this->save = $save;
        $this->audit = $audit;
        $this->clock = $clock;
    }

    /**
     * Days went back to a year's balance ($moved > 0) or were taken from it (< 0): what was carried out of it follows, and what was carried on from there.
     * Nothing is read for a type that carries nothing. $refuse: not when the carried days are already used in the year after.
     * @param object $type anything with the type's carry_mode and carry_max (a type, or a leave read with them)
     * @return array{code:string,added:float} code: '', save or carry_used; added: what the next year's carried days changed by
     */
    public function moved(object $type, int $balanceId, float $moved, string $ref, bool $refuse = false): array
    {
        $config = TypeRules::config($type);
        $added = 0.0;
        if (CarryRules::same($moved, 0.0) || !CarryRules::on($config)) return ['code' => '', 'added' => $added];
        $year = $this->store->lock($balanceId);
        if (!is_object($year)) return ['code' => 'save', 'added' => $added];
        for ($i = 0; $i < self::YEARS; $i++) {
            $next = $this->store->lockYear((int) $year->employee_id, (int) $year->leave_type_id, (int) $year->leave_year + 1);
            if ($next === false) return ['code' => 'save', 'added' => $added];
            if ($next === null) break;   // not made yet: it carries these figures when it is
            $stored = (float) ($next->carried ?? 0);
            $again = CarryRules::again($config, $next, $year, $moved);
            if ($again !== null) {
                if (!$this->store->keep((int) $next->id, $again, $this->clock->now())) return ['code' => 'save', 'added' => $added];
                $next->carry_cap = $again['cap'];
                $next->carry_extra = $again['extra'];
            }
            $carried = CarryRules::follow($config, $next, $year, $moved);
            $change = round($carried - $stored, 2);
            if (CarryRules::same($change, 0.0)) break;
            $total = (float) $next->entitlement;
            if ($refuse && $change < 0 && Balance::remaining($total + $change, (float) $next->used, (float) $next->pending) < -0.0001) return ['code' => 'carry_used', 'added' => $added];
            if (!$this->store->moveCarried((int) $next->id, $change, $this->clock->now())) return ['code' => 'save', 'added' => $added];
            $n = [Format::class, 'number'];
            $this->audit->record($change > 0 ? 'leave_carry_topped_up' : 'leave_carry_lowered', 'leave_balance', (int) $next->id, $ref . ': ' . (int) $year->leave_year . ' → ' . (int) $next->leave_year . ' '
                . ($change > 0 ? '+' : '') . $n($change) . ' carried (' . $n($stored) . ' → ' . $n($carried) . ', total ' . $n($total) . ' → ' . $n(max(0.0, $total + $change)) . ')');
            if (!$i) $added = $change;
            $next->carried = $carried;
            $next->entitlement = max(0.0, $total + $change);
            $year = $next;
            $moved = $change;
        }
        return ['code' => '', 'added' => $added];
    }

    /** The balance of a year that has none yet: the year's own days, and what the rule carries out of the year before, read under its lock. */
    public function make(int $employeeId, object $type, int $year): ?object
    {
        $typeId = (int) $type->id;
        $prev = $this->store->before($employeeId, $typeId, $year);
        if ($prev === false) return null;
        $this->save->run(function () use ($employeeId, $type, $typeId, $year, $prev) {
            $this->save->about('leave_balance', $prev ? (int) $prev->id : 0);
            $p = $prev ? $this->store->lock((int) $prev->id) : null;
            if ($p === false) return 'save';
            $own = $p ? CarryRules::own($p) : (float) ($type->annual_entitlement ?? 0);
            // Only what was left of the year just before is carried.
            $carried = $p && (int) $p->leave_year === $year - 1 ? CarryRules::rule(TypeRules::config($type), $p) : 0.0;
            return $this->store->insert($employeeId, $typeId, $year, $own + $carried, $carried, CarryRules::choice(0.0, 0.0)) ? true : 'save';
        });
        $row = $this->store->lockYear($employeeId, $typeId, $year);   // also one that somebody else made meanwhile
        return is_object($row) ? $row : null;
    }

    /**
     * What HR's form shows of a year: its own days and the carried ones (what they will be, while the row is not made yet), what the rule gives now and what is
     * left of the year before (null without one).
     * @return array{own:float,carried:float,rule:?float,left:?float,row:?object}|null null: it could not be read
     */
    public function look(int $employeeId, object $type, int $year): ?array
    {
        $row = $this->store->find($employeeId, (int) $type->id, $year);
        $prev = $this->store->before($employeeId, (int) $type->id, $year);
        if ($row === false || $prev === false) return null;
        $last = $prev && (int) $prev->leave_year === $year - 1 ? $prev : null;
        $rule = $last ? CarryRules::rule(TypeRules::config($type), $last) : null;
        return ['own' => $row ? CarryRules::own($row) : ($prev ? CarryRules::own($prev) : (float) ($type->annual_entitlement ?? 0)), 'carried' => $row ? (float) ($row->carried ?? 0) : (float) $rule,
            'rule' => $rule, 'left' => $last ? Balance::remaining((float) $last->entitlement, (float) $last->used, (float) $last->pending) : null, 'row' => $row];
    }

    /**
     * HR sets a year's own days and the days carried into it (the caller holds the employee's leave lock). The year after follows.
     * @param string|null $typed the carried days as sent, null when the form had no such field @param float|null $seen the number the form said the rule gives
     * @param float|null $shown the carried days the form showed, null when it showed none that are saved
     * @return string '' = saved, or save | carry_ask | carry_max | carry_none
     */
    public function setByHr(int $employeeId, object $type, int $year, float $own, ?string $typed, ?float $seen, ?float $shown, string $who, ?object $on = null): string
    {
        $done = $this->save->run(function () use ($employeeId, $type, $year, $own, $typed, $seen, $shown, $who) {
            $typeId = (int) $type->id;
            $config = TypeRules::config($type);
            $prev = $this->store->lockYear($employeeId, $typeId, $year - 1);
            $row = $this->store->lockYear($employeeId, $typeId, $year);
            $this->save->about('leave_balance', $row ? (int) $row->id : 0);
            if ($prev === false || $row === false) return 'save';
            $rule = CarryRules::rule($config, $prev);
            $had = $row ? (float) ($row->carried ?? 0) : 0.0;
            // The rule's number and HR's own are the same today: left as it is, it stays HR's.
            if ($row && $seen !== null && $shown !== null && CarryRules::chosen($row) && CarryRules::same($seen, $shown)) $seen = null;
            $ask = CarryRules::posted($config, $typed, $seen, $row ? $shown : null, $rule, $had);
            if ($ask['code'] !== '') return $ask['code'];
            $total = round($own + $ask['carried'], 2);
            $choice = $ask['choice'] ?? CarryRules::choice(0.0, 0.0);   // null, the carried days as they were, only with a row
            $now = $this->clock->now();
            if (!($row ? $this->store->write((int) $row->id, $total, $ask['carried'], $this->known($row, $ask['choice']), $now) : $this->store->insert($employeeId, $typeId, $year, $total, $ask['carried'], $choice))) return 'save';
            $new = $row ?: $this->store->lockYear($employeeId, $typeId, $year);
            if (!is_object($new)) return 'save';
            if (!$row && !(CarryRules::same((float) $new->entitlement, $total) && CarryRules::same((float) ($new->carried ?? 0), $ask['carried']))) return 'save';   // somebody else made it meanwhile
            $n = [Format::class, 'number'];
            $was = $row ? [$n(CarryRules::own($row)) . ' → ', $n($had) . ' → ', $n((float) $row->entitlement) . ' → '] : ['', '', ''];
            $this->audit->record('leave_balance_update', 'leave_balance', (int) $new->id, $who . ' ' . $year . ': days of the year ' . $was[0] . $n($own) . ', carried ' . $was[1] . $n($ask['carried'])
                . (CarryRules::same($ask['carried'], $rule) ? ' (by the rule)' : ($ask['choice'] === null ? ' (as they were; the rule gives ' : ' (written by HR; the rule gives ') . $n($rule) . ')') . ', total ' . $was[2] . $n($total));
            return $this->follow($type, $new, $row ? $total - (float) $row->entitlement : 0.0, $who . ' ' . $year);
        }, null, $on);
        return $done === true ? '' : (is_string($done) ? $done : 'save');
    }

    /** What to write of HR's choice: nothing when there is none, on a table that has no columns for it yet. @param array{cap:?float,extra:float}|null $choice @return array{cap:?float,extra:float}|null */
    private function known(object $row, ?array $choice): ?array
    {
        return $choice === null || ($choice['cap'] === null && $choice['extra'] <= 0 && !property_exists($row, 'carry_cap')) ? null : $choice;
    }

    /** After HR changed a year's total. @return true|string */
    private function follow(object $type, object $row, float $change, string $ref)
    {
        if (!(int) $type->deduct_balance) return true;
        $code = $this->moved($type, (int) $row->id, round($change, 2), $ref)['code'];
        return $code === '' ? true : $code;
    }

    /**
     * The balances of a year whose carried days are not what the rule gives today, for HR to choose. Only types that carry and deduct.
     * @param object[] $types @return list<array{id:int,employee:string,type:string,left:float,carried:float,rule:float,after:float}>
     */
    public function differences(array $types, int $year): array
    {
        $configs = [];
        foreach ($types as $t) if ((int) $t->deduct_balance && CarryRules::on($c = TypeRules::config($t))) $configs[(int) $t->id] = $c;
        $out = [];
        foreach ($configs ? $this->query->pairs(array_keys($configs), $year) : [] as $r) {
            $prev = (object) ['entitlement' => $r->prev_entitlement, 'used' => $r->prev_used, 'pending' => $r->prev_pending];
            $rule = CarryRules::rule($configs[(int) $r->leave_type_id], $prev);
            $had = (float) ($r->carried ?? 0);
            if (CarryRules::same($rule, $had)) continue;
            $out[] = ['id' => (int) $r->id, 'employee' => (string) $r->employee_name, 'type' => (string) $r->type_name, 'left' => Balance::remaining((float) $prev->entitlement, (float) $prev->used, (float) $prev->pending),
                'carried' => $had, 'rule' => $rule, 'after' => Balance::remaining((float) $r->entitlement + $rule - $had, (float) $r->used, (float) $r->pending)];
        }
        return $out;
    }

    /** One of those balances. @return object|null */
    public function balance(int $id): ?object
    {
        $r = $this->store->byId($id);
        return is_object($r) ? $r : null;
    }

    /**
     * HR's answer for one of them (the caller holds the employee's leave lock): the rule's number, or keep it as it is.
     * @return string '' = saved, or save | gone
     */
    public function settle(object $balance, bool $byRule, string $who, ?object $on = null): string
    {
        $done = $this->save->run(function () use ($balance, $byRule, $who) {
            $this->save->about('leave_balance', (int) $balance->id);
            $type = $this->store->type((int) $balance->leave_type_id);
            $prev = $this->store->lockYear((int) $balance->employee_id, (int) $balance->leave_type_id, (int) $balance->leave_year - 1);
            $row = $this->store->lock((int) $balance->id);
            if ($type === false || $prev === false || $row === false) return 'save';
            if (!$type || !$prev || !$row || !(int) $type->deduct_balance || !CarryRules::on($config = TypeRules::config($type))) return 'gone';   // no longer carried: the days stay as they are
            $rule = CarryRules::rule($config, $prev);
            $had = (float) ($row->carried ?? 0);
            $n = [Format::class, 'number'];
            $ref = $who . ' ' . (int) $row->leave_year;
            if (!$byRule) {
                if (!$this->store->keep((int) $row->id, CarryRules::choice($had, $rule), $this->clock->now())) return 'save';
                $this->audit->record('leave_carry_kept', 'leave_balance', (int) $row->id, $ref . ': carried ' . $n($had) . ' kept by HR; the rule gives ' . $n($rule));
                return true;
            }
            if (CarryRules::same($rule, $had)) return true;   // it follows already
            $total = max(0.0, round((float) $row->entitlement + $rule - $had, 2));
            if (!$this->store->write((int) $row->id, $total, $rule, $this->known($row, CarryRules::choice($rule, $rule)), $this->clock->now())) return 'save';
            $this->audit->record('leave_carry_set', 'leave_balance', (int) $row->id, $ref . ': carried ' . $n($had) . ' → ' . $n($rule) . ' (by the rule), total ' . $n((float) $row->entitlement) . ' → ' . $n($total));
            return $this->follow($type, $row, $total - (float) $row->entitlement, $ref);
        }, null, $on);
        return $done === true ? '' : (is_string($done) ? $done : 'save');
    }
}
