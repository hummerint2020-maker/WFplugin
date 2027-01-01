<?php
namespace WorkforceOne\DayOffWork;

use WorkforceOne\DayOffWork\Data\SubstituteDayStore;
use WorkforceOne\Platform\AuditLog;
use WorkforceOne\Platform\Clock;
use WorkforceOne\Platform\WholeSave;

if (!defined('ABSPATH')) exit;

/**
 * The earned substitute days (3.31.237, docs/tasks/work-on-day-off.md §5.5): a leave of the "Substitute day" type holds one for each of its
 * working days when it is asked for, uses them when it is approved and gives them back when it ends or gets shorter; the job expires them;
 * HR gives one more time or takes one away.
 *
 * holdForLeave(), useForLeave() and giveBack() run inside the leave's own transaction and never begin one: the leave and its days are
 * saved together or not at all (the leave's save goes through WholeSave). What the job and HR change is a save of its own, through it too.
 */
final class SubstituteDayService
{
    /** ews_leave_types.system_key of the type these days are taken through. */
    public const TYPE_KEY = 'substitute_day';

    /** An employee is reminded this many days before the last day. */
    public const REMIND_DAYS = 14;

    /** @var SubstituteDayStore */
    private $store;
    /** @var DayOffPorts */
    private $site;
    /** @var WholeSave */
    private $save;
    /** @var AuditLog */
    private $audit;
    /** @var Clock */
    private $clock;

    public function __construct(SubstituteDayStore $store, DayOffPorts $site, WholeSave $save, AuditLog $audit, Clock $clock)
    {
        $this->store = $store;
        $this->site = $site;
        $this->save = $save;
        $this->audit = $audit;
        $this->clock = $clock;
    }

    /* ------------------------------------------------------------------ a leave (in its transaction) */

    /**
     * One day kept for each working day of the leave, the nearest end first. @param string[] $days
     * @return string '' | none (they do not cover the leave) | save
     */
    public function holdForLeave(int $leaveId, int $employeeId, array $days): string
    {
        $rows = $this->store->lockFree($employeeId);
        if ($rows === null) return 'save';
        $pick = $days ? DayOffRules::pick($rows, $days) : null;
        if ($pick === null) return 'none';
        foreach ($pick as $day => $id) {
            if ($this->store->change($id, [SubstituteDayStore::FREE], ['state' => SubstituteDayStore::HELD, 'leave_request_id' => $leaveId, 'leave_date' => $day, 'updated_at' => $this->clock->now()]) !== 1) return 'save';
        }
        return '';
    }

    /** The leave was approved: its days are taken. */
    public function useForLeave(int $leaveId): bool
    {
        $rows = $this->store->lockOfLeave($leaveId);
        if ($rows === null) return false;
        foreach ($rows as $d) {
            if ((string) $d->state !== SubstituteDayStore::HELD) continue;
            if ($this->store->change((int) $d->id, [SubstituteDayStore::HELD], ['state' => SubstituteDayStore::USED, 'updated_at' => $this->clock->now()]) !== 1) return false;
        }
        return true;
    }

    /**
     * The days of a leave that is not one any more (all of them), or ends earlier (those from $from on), go back with the last day they had; one
     * whose last day has passed meanwhile is expired, and HR sees it in "to check" and can give it more time.
     * One whose hours fell under the minimum while the leave had it, and HR did not say to leave it, was not earned: it does not come back.
     * @param string $from '' = all of them
     */
    public function giveBack(int $leaveId, string $from = ''): bool
    {
        return $this->back($leaveId, static function (string $day) use ($from): bool { return $from === '' || $day >= $from; });
    }

    /** The days of these dates alone go back: they became company holidays. @param string[] $dates */
    public function giveBackOn(int $leaveId, array $dates): bool
    {
        return $this->back($leaveId, static function (string $day) use ($dates): bool { return in_array($day, $dates, true); });
    }

    private function back(int $leaveId, callable $which): bool
    {
        $rows = $this->store->lockOfLeave($leaveId);
        if ($rows === null) return false;
        $today = $this->site->today();
        foreach ($rows as $d) {
            if (!$which((string) $d->leave_date)) continue;
            $set = ['leave_request_id' => null, 'leave_date' => null, 'updated_at' => $this->clock->now()];
            if ((string) $d->to_check === 'hours') $set += ['state' => SubstituteDayStore::REMOVED, 'to_check' => '', 'changed_by' => 0, 'change_reason' => 'hours'];
            elseif ((string) $d->expires_on < $today) $set += ['state' => SubstituteDayStore::EXPIRED, 'to_check' => 'late'];
            else $set += ['state' => SubstituteDayStore::FREE];
            if ($this->store->change((int) $d->id, [(string) $d->state], $set) !== 1) return false;
        }
        return true;
    }

    /* ------------------------------------------------------------------ reads */

    /** @param int[] $employeeIds @return array<int,array{free:int,first:string}> only those who have one */
    public function counts(array $employeeIds): array
    {
        return $this->store->free($employeeIds, $this->site->today());
    }

    /** @return array{free:int,first:string} */
    public function count(int $employeeId): array
    {
        return $this->counts([$employeeId])[$employeeId] ?? ['free' => 0, 'first' => ''];
    }

    /** @return object[] */
    public function ofEmployee(int $employeeId, int $limit = 60): array
    {
        return $this->store->ofEmployee($employeeId, $limit);
    }

    private function soon(): string
    {
        return DayOffRules::addDays($this->site->today(), self::REMIND_DAYS);
    }

    /** @param int[]|null $employeeIds @return array{free:int,ending:int,check:int} */
    public function totals(?array $employeeIds): array
    {
        return $this->store->totals($this->site->today(), $this->soon(), $employeeIds);
    }

    /** @param int[]|null $employeeIds @return array{rows:object[],total:int} */
    public function page(?array $employeeIds, string $state, int $limit, int $offset): array
    {
        return $this->store->page($employeeIds, $state, $this->site->today(), $this->soon(), $limit, $offset);
    }

    /* ------------------------------------------------------------------ one change of one day, a save by itself */

    /** @param callable $change returns the rows changed, or false @param array<string,?string> $is how this change leaves the day @return string '' | done | save */
    private function saved(int $id, callable $change, array $is, ?object $on): string
    {
        $done = $this->save->run(function () use ($id, $change) {
            $this->save->about('substitute_day', $id);
            $n = $change();
            return $n === 1 ? true : ($n === false ? WholeSave::FAILED : 'done');
        }, function () use ($id, $is) {
            $d = $this->store->lock($id);
            foreach ($is as $k => $v) if (!$d || (string) $d->$k !== (string) $v) return false;
            return $d !== null;
        }, $on);
        return $done === true ? '' : $this->told($on, (string) $done);
    }

    /** An answer worked out from what was read since $on: when the connection was lost on the way, what was read is not an answer. */
    private function told(?object $on, string $code): string
    {
        return $code !== WholeSave::FAILED && !$this->save->same($on) ? WholeSave::FAILED : $code;
    }

    /* ------------------------------------------------------------------ the job */

    /** Free days whose last day has passed. One held for a leave does not expire. @return int expired */
    public function expireDue(): int
    {
        $n = 0;
        $on = $this->save->connection();
        $today = $this->site->today();
        $rows = $this->store->overdue($today, 1000);
        if (!$this->save->same($on)) return 0;   // the site's time zone may not have been read: another day than today
        foreach ($rows as $d) {
            $now = $this->clock->now();
            if ($this->saved((int) $d->id, function () use ($d, $today, $now) { return $this->store->expire((int) $d->id, $today, $now); }, ['state' => SubstituteDayStore::EXPIRED, 'updated_at' => $now], null) !== '') continue;
            $n++;
            $this->audit->record('substitute_day_expired', 'employee', (int) $d->employee_id, $this->site->personName((int) $d->employee_id) . ' · worked ' . (string) $d->worked_date . ' · its last day was ' . (string) $d->expires_on);
            $this->site->notify('expired', $d);
        }
        return $n;
    }

    /** Two weeks before the last day, once. @return int reminded */
    public function remindDue(): int
    {
        $n = 0;
        $on = $this->save->connection();
        $rows = $this->store->toRemind($this->site->today(), $this->soon(), 1000);
        if (!$this->save->same($on)) return 0;
        foreach ($rows as $d) {
            $now = $this->clock->now();
            if ($this->saved((int) $d->id, function () use ($d, $now) { return $this->store->change((int) $d->id, [SubstituteDayStore::FREE], ['reminded_at' => $now]); }, ['reminded_at' => $now], null) !== '') continue;
            $n++;
            // Given fewer days than that from the start, they were told the last day when they earned it.
            if (DayOffRules::addDays((string) $d->worked_date, self::REMIND_DAYS) < (string) $d->expires_on) $this->site->notify('ending', $d);
        }
        return $n;
    }

    /* ------------------------------------------------------------------ HR */

    /** A new last day, for a free or an expired one. @return string '' | reason | date | done | save */
    public function extend(int $id, string $until, string $reason, ?object $on = null): string
    {
        $on = $on ?? $this->save->connection();
        $reason = trim(mb_substr($reason, 0, 500));
        if ($reason === '') return 'reason';
        $d = $this->store->find($id);
        if (!$d || !in_array((string) $d->state, [SubstituteDayStore::FREE, SubstituteDayStore::EXPIRED], true)) return $this->told($on, 'done');
        $today = $this->site->today();
        if (!DayOffRules::isDate($until) || $until < $today || $until <= (string) $d->expires_on || $until > DayOffRules::addDays($today, 2 * DayOffSettings::EXPIRE_DAYS[1])) return 'date';
        $set = ['state' => SubstituteDayStore::FREE, 'expires_on' => $until, 'to_check' => '', 'reminded_at' => null, 'changed_by' => $this->site->actorId(), 'change_reason' => $reason, 'updated_at' => $this->clock->now()];
        $no = $this->saved($id, function () use ($id, $d, $set) { return $this->store->change($id, [(string) $d->state], $set); }, $set, $on);
        if ($no !== '') return $no;
        $this->audit->record('substitute_day_extended', 'employee', (int) $d->employee_id, sprintf('%s · worked %s · last day %s → %s · %s', $this->site->personName((int) $d->employee_id), (string) $d->worked_date, (string) $d->expires_on, $until, $reason));
        $d->expires_on = $until;
        $this->site->notify('extended', $d, ['note' => $reason]);
        return '';
    }

    /** A free day taken away. One held or taken by a leave goes back through the leave first. @return string '' | reason | done | save */
    public function remove(int $id, string $reason, ?object $on = null): string
    {
        $on = $on ?? $this->save->connection();
        $reason = trim(mb_substr($reason, 0, 500));
        if ($reason === '') return 'reason';
        $d = $this->store->find($id);
        if (!$d || !in_array((string) $d->state, [SubstituteDayStore::FREE, SubstituteDayStore::EXPIRED], true)) return $this->told($on, 'done');
        $set = ['state' => SubstituteDayStore::REMOVED, 'to_check' => '', 'changed_by' => max(1, $this->site->actorId()), 'change_reason' => $reason, 'updated_at' => $this->clock->now()];
        $no = $this->saved($id, function () use ($id, $d, $set) { return $this->store->change($id, [(string) $d->state], $set); }, $set, $on);
        if ($no !== '') return $no;
        $this->audit->record('substitute_day_removed', 'employee', (int) $d->employee_id, sprintf('%s · worked %s · last day %s · removed: %s', $this->site->personName((int) $d->employee_id), (string) $d->worked_date, (string) $d->expires_on, $reason));
        if ((string) $d->state === SubstituteDayStore::FREE) $this->site->notify('removed', $d, ['note' => $reason]);
        return '';
    }

    /** HR looked at a day marked "to check" and leaves it as it is. @return string '' | done | save */
    public function checked(int $id, ?object $on = null): string
    {
        $on = $on ?? $this->save->connection();
        $d = $this->store->find($id);
        if (!$d || (string) $d->to_check === '') return $this->told($on, 'done');
        $set = ['to_check' => '', 'updated_at' => $this->clock->now()];
        $no = $this->saved($id, function () use ($id, $d, $set) { return $this->store->change($id, [(string) $d->state], $set); }, $set, $on);
        if ($no !== '') return $no;
        $this->audit->record('substitute_day_checked', 'employee', (int) $d->employee_id, sprintf('%s · worked %s · looked at, left as it is', $this->site->personName((int) $d->employee_id), (string) $d->worked_date));
        return '';
    }
}
