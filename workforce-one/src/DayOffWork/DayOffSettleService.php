<?php
namespace WorkforceOne\DayOffWork;

use WorkforceOne\DayOffWork\Data\DayOffRequestStore;
use WorkforceOne\DayOffWork\Data\SubstituteDayStore;
use WorkforceOne\Platform\AuditLog;
use WorkforceOne\Platform\Clock;
use WorkforceOne\Platform\Transaction;

if (!defined('ABSPATH')) exit;

/**
 * What a worked day off came to (3.31.237, docs/tasks/work-on-day-off.md §5.3): the minutes inside the asked hours, and the substitute day
 * they earn. Called after every event that closes or changes the day (Sign Out, an offline press, a correction, a record by HR) and by the
 * hourly job. It can run any number of times: it reads the day again and makes the request and its earned day agree with it.
 *
 * Money is not written here: the reports and Payroll read the approved request and the day's events themselves.
 */
final class DayOffSettleService
{
    /** @var DayOffRequestStore */
    private $store;
    /** @var SubstituteDayStore */
    private $days;
    /** @var DayOffPorts */
    private $site;
    /** @var Transaction */
    private $tx;
    /** @var AuditLog */
    private $audit;
    /** @var Clock */
    private $clock;

    public function __construct(DayOffRequestStore $store, SubstituteDayStore $days, DayOffPorts $site, Transaction $tx, AuditLog $audit, Clock $clock)
    {
        $this->store = $store;
        $this->days = $days;
        $this->site = $site;
        $this->tx = $tx;
        $this->audit = $audit;
        $this->clock = $clock;
    }

    /** The approved request of this person and day, when there is one. @return bool false when it could not be saved (the job tries again) */
    public function settle(int $employeeId, string $date): bool
    {
        $r = $this->store->approvedOn($employeeId, $date);
        return $r ? $this->settleOrWait((int) $r->id) : true;
    }

    /** Once more when it could not be saved (two people at the same moment); after that it is marked as not settled, so the job takes it up, also one that was settled before. */
    private function settleOrWait(int $id): bool
    {
        if ($this->settleRequest($id) || $this->settleRequest($id)) return true;
        $this->store->claim($id, [DayOffRules::APPROVED], ['settled_at' => null]);
        return false;
    }

    /** The job: the days that are over and nobody settled (nobody came, or no Sign Out). @return int settled */
    public function settleDue(): int
    {
        $n = 0;
        foreach ($this->store->unsettledBefore($this->site->today(), 500) as $r) if ($this->settleOrWait((int) $r->id)) $n++;
        return $n;
    }

    private function settleRequest(int $id): bool
    {
        if (!$this->tx->begin()) return false;
        $fail = function (): bool { $this->tx->rollback(); return false; };
        $r = $this->store->lock($id);   // first: two events of one day are settled one after the other, each reading the day after the other
        if (!$r || (string) $r->status !== DayOffRules::APPROVED) { $this->tx->rollback(); return true; }
        $date = (string) $r->work_date;
        $p = $this->site->presence((int) $r->employee_id, $date);
        if ($p === null) return $fail();
        $today = $this->site->today();
        $minutes = DayOffRules::minutesInside($date, $p['in'], $p['out'], substr((string) $r->start_time, 0, 5), substr((string) $r->end_time, 0, 5), (string) $r->reward === DayOffRules::DAY);
        $outcome = DayOffRules::outcome((string) $r->reward, $minutes, (int) $r->min_minutes, $p['in'], $p['out'], $date < $today);
        $was = $r->outcome !== null ? (string) $r->outcome : null;
        $now = $this->clock->now();
        $events = [];
        if ($outcome !== $was || (int) $r->worked_minutes !== $minutes || ($outcome !== null && $r->settled_at === null)) {
            $n = $this->store->claim($id, [DayOffRules::APPROVED], ['worked_minutes' => $outcome === null ? null : $minutes, 'outcome' => $outcome, 'settled_at' => $outcome === null ? null : $now, 'updated_at' => $now]);
            if ($n === false) return $fail();
        }
        if ((string) $r->reward === DayOffRules::DAY && !$this->settleDay($r, $outcome === DayOffRules::DAY, $minutes, $today, $now, $events)) return $fail();
        if (!$this->tx->commit()) return $fail();
        if ($outcome !== $was && in_array($outcome, [DayOffRules::SHORT, DayOffRules::OPEN], true)) $events[] = [$outcome, $r, ['minutes' => $minutes]];
        if ($outcome !== $was && $outcome !== null) {
            $this->audit->record('day_off_settled', 'day_off_request', $id, sprintf('%s · %s · %d min · %s', $this->site->personName((int) $r->employee_id), $date, $minutes, $outcome));
        }
        foreach ($events as [$event, $row, $detail]) $this->site->notify($event, $row, $detail);
        return true;
    }

    /**
     * The earned day made to agree with the worked one, inside the caller's transaction. A day already promised to a leave, or taken, is
     * never taken back: HR is told to look at it. A day HR removed by hand stays removed.
     * @param list<array{0:string,1:object,2:array<string,mixed>}> $events who to tell after COMMIT
     */
    private function settleDay(object $r, bool $earned, int $minutes, string $today, string $now, array &$events): bool
    {
        $d = $this->days->lockByRequest((int) $r->id);
        if (!$d) {
            if (!$earned) return true;
            $last = DayOffRules::lastDay((string) $r->work_date, (int) $r->expire_days);
            $state = $last < $today ? SubstituteDayStore::EXPIRED : SubstituteDayStore::FREE;
            $id = $this->days->insert(['employee_id' => (int) $r->employee_id, 'request_id' => (int) $r->id, 'worked_date' => (string) $r->work_date, 'worked_minutes' => $minutes, 'earned_at' => $now,
                'expires_on' => $last, 'state' => $state, 'to_check' => $state === SubstituteDayStore::EXPIRED ? 'late' : '', 'updated_at' => $now]);
            if (!$id) return false;
            $row = $this->days->find($id);
            if ($row) $events[] = [$state === SubstituteDayStore::FREE ? 'earned' : 'check', $row, ['why' => 'late']];
            return true;
        }
        $state = (string) $d->state;
        $promised = in_array($state, [SubstituteDayStore::HELD, SubstituteDayStore::USED], true);
        if ($earned) {
            $back = $state === SubstituteDayStore::REMOVED && !(int) $d->changed_by;   // the system took it away for too few hours
            $set = ['worked_minutes' => $minutes, 'updated_at' => $now] + ((string) $d->to_check === 'hours' ? ['to_check' => ''] : []);
            if ($back) $set = ['state' => (string) $d->expires_on < $today ? SubstituteDayStore::EXPIRED : SubstituteDayStore::FREE, 'change_reason' => ''] + $set;
            elseif ((int) $d->worked_minutes === $minutes && count($set) === 2) return true;
            if ($this->days->change((int) $d->id, [$state], $set) === false) return false;
            if ($back && $set['state'] === SubstituteDayStore::FREE) $events[] = ['earned', $d, []];
            return true;
        }
        if ($state === SubstituteDayStore::REMOVED) return true;
        if ($promised) {
            if ((string) $d->to_check === 'hours') return true;
            if ($this->days->change((int) $d->id, [$state], ['worked_minutes' => $minutes, 'to_check' => 'hours', 'updated_at' => $now]) === false) return false;
            $events[] = ['check', $d, ['why' => 'hours', 'minutes' => $minutes]];
            return true;
        }
        if ($this->days->change((int) $d->id, [$state], ['state' => SubstituteDayStore::REMOVED, 'worked_minutes' => $minutes, 'changed_by' => 0, 'change_reason' => 'hours', 'to_check' => '', 'updated_at' => $now]) === false) return false;
        if ($state === SubstituteDayStore::FREE) $events[] = ['lost', $d, ['minutes' => $minutes]];
        return true;
    }
}
