<?php
namespace WorkforceOne\Tests\Fakes;

use WorkforceOne\DayOffWork\Data\DayOffRequestStore;
use WorkforceOne\DayOffWork\Data\SubstituteDayStore;
use WorkforceOne\DayOffWork\DayOffRules;

/** DayOffRequestStore in memory (3.31.237): the UNIQUE open_key is enforced. */
final class MemoryDayOffRequestStore implements DayOffRequestStore
{
    /** @var array<int,object> */
    public $rows = [];
    public $fail = false;
    private $dup = false;

    public function insert(array $row): int
    {
        $this->dup = false;
        if ($this->fail) return 0;
        foreach ($this->rows as $r) if ($r->open_key !== null && $r->open_key === $row['open_key']) { $this->dup = true; return 0; }
        $id = count($this->rows) + 1;
        $this->rows[$id] = (object) (['id' => (string) $id, 'worked_minutes' => null, 'outcome' => null, 'settled_at' => null, 'answered_at' => null, 'decided_by' => null, 'decided_at' => null] + $row);
        return $id;
    }

    /** @return object[] */
    private function where(callable $f): array
    {
        return array_values(array_map(static function ($r) { return clone $r; }, array_filter($this->rows, $f)));
    }

    public function lastWasDuplicate(): bool { return $this->dup; }
    public function find(int $id): ?object { return isset($this->rows[$id]) ? clone $this->rows[$id] : null; }
    public function lock(int $id): ?object { return $this->find($id); }

    public function claim(int $id, array $from, array $set)
    {
        if ($this->fail) return false;
        if (!isset($this->rows[$id]) || !in_array($this->rows[$id]->status, $from, true)) return 0;
        foreach ($set as $k => $v) $this->rows[$id]->$k = $v;
        return 1;
    }

    public function approvedOn(int $e, string $d): ?object { return $this->where(static function ($r) use ($e, $d) { return (int) $r->employee_id === $e && $r->work_date === $d && $r->status === 'approved'; })[0] ?? null; }
    public function approvedBetween(?array $ids, string $a, string $b): ?array { return $this->where(static function ($r) use ($ids, $a, $b) { return ($ids === null || in_array((int) $r->employee_id, $ids, true)) && $r->work_date >= $a && $r->work_date <= $b && $r->status === 'approved'; }); }
    public function liveBetween(array $ids, string $a, string $b): array { return $this->where(static function ($r) use ($ids, $a, $b) { return in_array((int) $r->employee_id, $ids, true) && $r->work_date >= $a && $r->work_date <= $b && in_array($r->status, DayOffRules::LIVE, true); }); }
    public function ofEmployee(int $e, int $limit): array { return $this->where(static function ($r) use ($e) { return (int) $r->employee_id === $e; }); }
    public function askedBy(int $u, int $limit): array { return $this->where(static function ($r) use ($u) { return (int) $r->requested_by === $u && $r->source === 'manager'; }); }
    public function pending(int $limit): array { return $this->inState(['pending'], $limit); }
    public function inState(array $states, int $limit): array { return $this->where(static function ($r) use ($states) { return in_array($r->status, $states, true); }); }
    public function openFrom(string $d, int $limit): array { return $this->where(static function ($r) use ($d) { return in_array($r->status, DayOffRules::LIVE, true) && $r->work_date >= $d && $r->outcome === null; }); }
    public function undecidedBefore(string $d, int $limit): array { return $this->where(static function ($r) use ($d) { return in_array($r->status, DayOffRules::WAITING, true) && $r->work_date < $d; }); }
    public function unsettledBefore(string $d, int $limit): array { return $this->where(static function ($r) use ($d) { return $r->status === 'approved' && $r->work_date < $d && $r->settled_at === null; }); }
    public function approvedFrom(string $d, int $limit): array { return $this->where(static function ($r) use ($d) { return $r->status === 'approved' && $r->work_date >= $d; }); }
    public function notEarned(string $from, ?array $ids, int $limit): array { return $this->where(static function ($r) use ($from) { return $r->status === 'approved' && $r->work_date >= $from && in_array($r->outcome, ['short', 'open'], true); }); }
    public function openCounts(string $today): array { return []; }
}

/** SubstituteDayStore in memory (3.31.237): one row a request. */
final class MemorySubstituteDayStore implements SubstituteDayStore
{
    /** @var array<int,object> */
    public $rows = [];
    public $fail = false;

    public function insert(array $row): int
    {
        if ($this->fail) return 0;
        foreach ($this->rows as $r) if ((int) $r->request_id === (int) $row['request_id']) return 0;
        $id = count($this->rows) + 1;
        $this->rows[$id] = (object) (['id' => (string) $id, 'leave_request_id' => null, 'leave_date' => null, 'reminded_at' => null, 'changed_by' => 0, 'change_reason' => ''] + $row);
        return $id;
    }

    /** @return object[] */
    private function where(callable $f): array
    {
        $out = array_values(array_map(static function ($r) { return clone $r; }, array_filter($this->rows, $f)));
        usort($out, static function ($a, $b) { return [$a->expires_on, (int) $a->id] <=> [$b->expires_on, (int) $b->id]; });
        return $out;
    }

    public function find(int $id): ?object { return isset($this->rows[$id]) ? clone $this->rows[$id] : null; }
    public function lock(int $id): ?object { return $this->find($id); }
    public function lockByRequest(int $q): ?object { return $this->where(static function ($r) use ($q) { return (int) $r->request_id === $q; })[0] ?? null; }
    public function lockFree(int $e): ?array { return $this->fail ? null : $this->where(static function ($r) use ($e) { return (int) $r->employee_id === $e && $r->state === 'free'; }); }
    public function lockOfLeave(int $l): ?array { return $this->fail ? null : $this->where(static function ($r) use ($l) { return (int) $r->leave_request_id === $l && in_array($r->state, ['held', 'used'], true); }); }

    public function change(int $id, array $from, array $set)
    {
        if ($this->fail) return false;
        if (!isset($this->rows[$id]) || !in_array($this->rows[$id]->state, $from, true)) return 0;
        foreach ($set as $k => $v) $this->rows[$id]->$k = $v;
        return 1;
    }

    public function ofEmployee(int $e, int $limit): array { return $this->where(static function ($r) use ($e) { return (int) $r->employee_id === $e; }); }

    public function free(array $ids, string $today): array
    {
        $out = [];
        foreach ($this->where(static function ($r) use ($ids, $today) { return in_array((int) $r->employee_id, $ids, true) && $r->state === 'free' && $r->expires_on >= $today; }) as $r) {
            $e = (int) $r->employee_id;
            $out[$e] = ['free' => ($out[$e]['free'] ?? 0) + 1, 'first' => $out[$e]['first'] ?? $r->expires_on];
        }
        return $out;
    }

    public function expire(int $id, string $today, string $now) { return ($this->rows[$id]->expires_on ?? '9') < $today ? $this->change($id, ['free'], ['state' => 'expired', 'updated_at' => $now]) : 0; }
    public function overdue(string $today, int $limit): array { return $this->where(static function ($r) use ($today) { return $r->state === 'free' && $r->expires_on < $today; }); }
    public function toRemind(string $a, string $b, int $limit): array { return $this->where(static function ($r) use ($a, $b) { return $r->state === 'free' && $r->reminded_at === null && $r->expires_on >= $a && $r->expires_on <= $b; }); }
    public function totals(string $today, string $soon, ?array $ids): array { return ['free' => 0, 'ending' => 0, 'check' => 0]; }
    public function page(?array $ids, string $state, string $today, string $soon, int $limit, int $offset): array { return ['rows' => array_values($this->rows), 'total' => count($this->rows)]; }
}
