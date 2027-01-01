<?php
namespace WorkforceOne\Tests\Fakes;

use WorkforceOne\DailyWorkers\Data\PayoutStore;

/** Payouts in memory. Days: [id, worker_id, name, trade, location_id, work_date, mark, extra_hours, daily_rate, amount, payout_id]. */
final class MemoryPayoutStore implements PayoutStore
{
    /** @var array<int,array<string,mixed>> */ public $days = [];
    /** @var array<int,object> */ public $payouts = [];
    /** @var list<array<string,mixed>> */ public $lines = [];
    /** @var list<array<string,mixed>> */ public $advances = [];
    /** @var list<string> */ public $sheetDays = [];
    /** @var list<array{id:int,worker:int,site:int,from:string}> */ public $moved = [];
    /** @var list<array{id:int,date:string,worker:int}> */ public $changes = [];
    /** @var string the write that the database refuses: payout | line | days | cancel | open | advance | photo */ public $refuse = '';

    public function valid(int $site, string $from): array
    {
        $out = [];
        foreach ($this->payouts as $p) if ((int) $p->location_id === $site && !$p->cancel_slot && $p->period_end >= $from) $out[] = ['id' => $p->id, 'start' => $p->period_start, 'end' => $p->period_end];
        return $out;
    }
    public function payout(int $id, bool $wait = false): ?object { return isset($this->payouts[$id]) ? clone $this->payouts[$id] : null; }
    public function covering(int $site, string $date): ?object
    {
        foreach ($this->payouts as $p) if ((int) $p->location_id === $site && !$p->cancel_slot && $p->period_start <= $date && $p->period_end >= $date) return $p;
        return null;
    }
    public function latest(int $site, int $most): array { return array_slice(array_reverse(array_values($this->payouts)), 0, $most); }
    public function cancelled(int $site, string $start, string $end): array { return array_values(array_filter($this->payouts, static function ($p) { return (bool) $p->cancel_slot; })); }
    public function lines(int $payout): array
    {
        return array_values(array_map(static function ($l) { return (object) ($l + ['name' => 'W' . $l['worker_id'], 'trade' => 'Helper']); }, array_filter($this->lines, static function ($l) use ($payout) { return $l['payout_id'] === $payout; })));
    }
    public function paidDays(int $payout): array { return array_values(array_filter($this->days, static function ($d) use ($payout) { return $d['payout_id'] === $payout; })); }
    public function openDays(int $site, string $start, string $end): array
    {
        return array_values(array_filter($this->days, static function ($d) use ($site, $start, $end) { return $d['location_id'] === $site && $d['payout_id'] === null && $d['work_date'] >= $start && $d['work_date'] <= $end; }));
    }
    public function owedDates(int $site, string $before, int $most): array
    {
        $x = [];
        foreach ($this->days as $d) if ($d['location_id'] === $site && $d['payout_id'] === null && $d['amount'] > 0 && $d['work_date'] < $before) $x[$d['work_date']] = 1;
        krsort($x);
        return array_slice(array_keys($x), 0, $most);
    }
    public function hasSheet(int $site, string $date): bool { return in_array($date, $this->sheetDays, true); }
    public function sheets(int $site, string $start, string $end): array { return $this->sheetDays; }
    public function moves(int $site, string $until): array { return $this->moved; }
    public function records(int $site, string $start, string $end): array { return array_values(array_map(static function ($d) { return ['worker' => $d['worker_id'], 'date' => $d['work_date'], 'site' => $d['location_id']]; }, $this->days)); }
    public function waiting(int $site, string $start, string $end): array { return $this->changes; }
    public function names(array $workers): array { $x = []; foreach ($workers as $w) $x[$w] = 'W' . $w; return $x; }
    public function advancesGiven(array $workers): array
    {
        $x = [];
        foreach ($this->advances as $a) if (in_array($a['worker_id'], $workers, true)) $x[$a['worker_id']][] = ['on' => $a['given_on'], 'amount' => (float) $a['amount']];
        return $x;
    }
    public function advancesTaken(array $workers): array
    {
        $x = [];
        foreach ($this->lines as $l) if (in_array($l['worker_id'], $workers, true) && !$this->payouts[$l['payout_id']]->cancel_slot && $l['advance'] > 0) $x[$l['worker_id']][] = ['on' => $this->payouts[$l['payout_id']]->period_end, 'amount' => (float) $l['advance']];
        return $x;
    }
    public function addPayout(array $row): int
    {
        if ($this->refuse === 'payout') return 0;
        $id = count($this->payouts) + 1;
        $this->payouts[$id] = (object) ($row + ['id' => $id, 'cancel_slot' => 0, 'cancelled_by' => null, 'cancelled_at' => null, 'cancel_reason' => null, 'photos_before' => null]);
        return $id;
    }
    public function addLine(array $row): bool { if ($this->refuse === 'line') return false; $this->lines[] = $row; return true; }
    public function addAdvance(array $row): bool { if ($this->refuse === 'advance') return false; $this->advances[] = $row; return true; }
    public function payDays(array $days, int $payout): int
    {
        $n = 0;
        foreach ($days as $id) if ($this->refuse !== 'days' && $this->days[$id]['payout_id'] === null) { $this->days[$id]['payout_id'] = $payout; $n++; }
        return $n;
    }
    public function openPaidDays(int $payout)
    {
        if ($this->refuse === 'open') return false;
        $n = 0;
        foreach ($this->days as $id => $d) if ($d['payout_id'] === $payout) { $this->days[$id]['payout_id'] = null; $n++; }
        return $n;
    }
    public function cancel(int $payout, int $by, string $at, string $reason): bool
    {
        if ($this->refuse === 'cancel' || $this->payouts[$payout]->cancel_slot) return false;
        $this->payouts[$payout] = (object) (['cancel_slot' => $payout, 'cancelled_by' => $by, 'cancelled_at' => $at, 'cancel_reason' => $reason] + (array) $this->payouts[$payout]);
        return true;
    }
    public function setPhoto(int $payout, string $was, string $key, string $before): bool
    {
        if ($this->refuse === 'photo' || $this->payouts[$payout]->photo_key !== $was) return false;
        $this->payouts[$payout]->photo_key = $key;
        $this->payouts[$payout]->photos_before = $before;
        return true;
    }
    public function savedWithPhoto(string $key): bool { foreach ($this->payouts as $p) if ($p->photo_key === $key) return true; return false; }
}
