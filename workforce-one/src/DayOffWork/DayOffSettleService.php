<?php
namespace WorkforceOne\DayOffWork;

use WorkforceOne\DayOffWork\Data\DayOffRequestStore;
use WorkforceOne\DayOffWork\Data\SubstituteDayStore;
use WorkforceOne\Platform\AuditLog;
use WorkforceOne\Platform\Clock;
use WorkforceOne\Platform\WholeSave;

if (!defined('ABSPATH')) exit;

/**
 * What a worked day off came to (3.31.237, docs/tasks/work-on-day-off.md §5.3): the minutes inside the asked hours, and the substitute day
 * they earn. Called after every event that closes or changes the day (Sign Out, an offline press, a correction, a record by HR) and by the
 * hourly job. It can run any number of times: it reads the day again and makes the request and its earned day agree with it, both in one
 * save (WholeSave), so a lost connection leaves neither a day counted without its substitute day nor one without the other.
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
    /** @var WholeSave */
    private $save;
    /** @var AuditLog */
    private $audit;
    /** @var Clock */
    private $clock;

    public function __construct(DayOffRequestStore $store, SubstituteDayStore $days, DayOffPorts $site, WholeSave $save, AuditLog $audit, Clock $clock)
    {
        $this->store = $store;
        $this->days = $days;
        $this->site = $site;
        $this->save = $save;
        $this->audit = $audit;
        $this->clock = $clock;
    }

    /** The approved request of this person and day, when there is one. @return bool false when it could not be saved (the job tries again) */
    public function settle(int $employeeId, string $date): bool
    {
        for ($i = 0; $i < 2; $i++) {
            $on = $this->save->connection();
            $r = $this->store->approvedOn($employeeId, $date);
            if ($r) return $this->settleOrWait((int) $r->id);
            if ($this->save->same($on)) return true;   // else "no request" may be a read that was lost: once more
        }
        return false;
    }

    /** Twice more when it could not be saved (two people at the same moment, a connection that was lost and made again); after that it is marked as not settled, so the job takes it up, also one that was settled before. */
    private function settleOrWait(int $id): bool
    {
        for ($i = 0; $i < 3; $i++) if ($this->settleRequest($id)) return true;
        $this->save->one(function () use ($id) {
            $this->save->about('day_off_request', $id);
            return $this->store->claim($id, [DayOffRules::APPROVED], ['settled_at' => null]);
        });
        return false;
    }

    /** Days worked up to this long ago are looked at again, this many at a time. */
    private const AGAIN_DAYS = 45, AGAIN_ROWS = 300;

    /**
     * The job, once a day for each of them: a day whose times were changed while nothing could be written (or the request ended there) agrees with
     * them again. One that agrees already is only read. @param int $after the last one looked at today @return int the last one looked at now, 0 when there are no more
     */
    public function settleAgain(int $after): int
    {
        $on = $this->save->connection();
        $today = $this->site->today();
        $rows = $this->store->approvedBetween(null, DayOffRules::addDays($today, -self::AGAIN_DAYS), DayOffRules::addDays($today, -1));
        if ($rows === null || !$this->save->same($on)) return $after;   // the next hour
        $rows = array_values(array_filter($rows, static function ($r) use ($after) { return (int) $r->id > $after && $r->settled_at !== null; }));
        foreach (array_slice($rows, 0, self::AGAIN_ROWS) as $r) {
            $this->settleOrWait((int) $r->id);
            $after = (int) $r->id;
        }
        return count($rows) > self::AGAIN_ROWS ? $after : 0;
    }

    /** The job: the days that are over and nobody settled (nobody came, or no Sign Out). @return int settled */
    public function settleDue(): int
    {
        $n = 0;
        $on = $this->save->connection();
        $rows = $this->store->unsettledBefore($this->site->today(), 500);
        if (!$this->save->same($on)) return 0;   // the site's time zone may not have been read: another day than today
        foreach ($rows as $r) if ($this->settleOrWait((int) $r->id)) $n++;
        return $n;
    }

    private function settleRequest(int $id): bool
    {
        $on = $this->save->connection();
        $now = $this->clock->now();
        $after = null;   // what it came to, once it is known
        $done = $this->save->run(function () use ($id, $now, &$after) {
            $this->save->about('day_off_request', $id);
            $r = $this->store->lock($id);   // first: two events of one day are settled one after the other, each reading the day after the other
            if (!$r || (string) $r->status !== DayOffRules::APPROVED) return 'none';
            $after = $this->settleLocked($r, $now);
            return $after !== null ? true : WholeSave::FAILED;
        }, function () use ($id, $now, &$after) {
            $r = $after !== null ? $this->store->lock($id) : null;
            return $r !== null && (string) $r->updated_at === $now && ($r->outcome !== null ? (string) $r->outcome : null) === $after['outcome'];
        }, $on);
        if ($done === 'none') return $this->save->same($on);
        if ($done !== true || $after === null) return false;
        $r = $after['row'];
        $outcome = $after['outcome'];
        $changed = $outcome !== $after['was'];
        if ($changed && in_array($outcome, [DayOffRules::SHORT, DayOffRules::OPEN], true)) $after['events'][] = [$outcome, $r, ['minutes' => $after['minutes']]];
        if ($changed && $outcome !== null) {
            $this->audit->record('day_off_settled', 'day_off_request', $id, sprintf('%s · %s · %d min · %s', $this->site->personName((int) $r->employee_id), (string) $r->work_date, $after['minutes'], $outcome));
        }
        foreach ($after['events'] as [$event, $row, $detail]) $this->site->notify($event, $row, $detail);
        return true;
    }

    /** The request and its earned day, inside the save. @return array{row:object,outcome:?string,was:?string,minutes:int,events:list<array{0:string,1:object,2:array<string,mixed>}>}|null null: not saved */
    private function settleLocked(object $r, string $now): ?array
    {
        $date = (string) $r->work_date;
        $p = $this->site->presence((int) $r->employee_id, $date);
        if ($p === null) return null;
        $today = $this->site->today();
        $minutes = DayOffRules::minutesInside($date, $p['in'], $p['out'], substr((string) $r->start_time, 0, 5), substr((string) $r->end_time, 0, 5), (string) $r->reward === DayOffRules::DAY);
        $outcome = DayOffRules::outcome((string) $r->reward, $minutes, (int) $r->min_minutes, $p['in'], $p['out'], $date < $today);
        $was = $r->outcome !== null ? (string) $r->outcome : null;
        $events = [];
        if ($outcome !== $was || (int) $r->worked_minutes !== $minutes || ($outcome !== null && $r->settled_at === null)) {
            $n = $this->store->claim((int) $r->id, [DayOffRules::APPROVED], ['worked_minutes' => $outcome === null ? null : $minutes, 'outcome' => $outcome, 'settled_at' => $outcome === null ? null : $now, 'updated_at' => $now]);
            if ($n === false) return null;
        }
        if ((string) $r->reward === DayOffRules::DAY && !$this->settleDay($r, $outcome === DayOffRules::DAY, $minutes, $today, $now, $events)) return null;
        return ['row' => $r, 'outcome' => $outcome, 'was' => $was, 'minutes' => $minutes, 'events' => $events];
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
        if ((int) $d->worked_minutes === $minutes) return true;   // these minutes were dealt with: HR may have said to leave the day as it is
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
