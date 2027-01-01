<?php
namespace WorkforceOne\DayOffWork;

use WorkforceOne\DayOffWork\Data\SubstituteDayStore;
use WorkforceOne\Platform\AuditLog;
use WorkforceOne\Platform\Clock;

if (!defined('ABSPATH')) exit;

/**
 * The earned substitute days (3.31.237, docs/tasks/work-on-day-off.md §5.5): a leave of the "Substitute day" type holds one for each of its
 * working days when it is asked for, uses them when it is approved and gives them back when it ends or gets shorter; the job expires them;
 * HR gives one more time or takes one away.
 *
 * holdForLeave(), useForLeave() and giveBack() run inside the leave's own transaction and never begin one: the leave and its days are
 * saved together or not at all.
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
    /** @var AuditLog */
    private $audit;
    /** @var Clock */
    private $clock;

    public function __construct(SubstituteDayStore $store, DayOffPorts $site, AuditLog $audit, Clock $clock)
    {
        $this->store = $store;
        $this->site = $site;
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

    /* ------------------------------------------------------------------ the job */

    /** Free days whose last day has passed. One held for a leave does not expire. @return int expired */
    public function expireDue(): int
    {
        $n = 0;
        foreach ($this->store->overdue($this->site->today(), 1000) as $d) {
            if ($this->store->expire((int) $d->id, $this->site->today(), $this->clock->now()) !== 1) continue;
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
        foreach ($this->store->toRemind($this->site->today(), $this->soon(), 1000) as $d) {
            if ($this->store->change((int) $d->id, [SubstituteDayStore::FREE], ['reminded_at' => $this->clock->now()]) !== 1) continue;
            $n++;
            // Given fewer days than that from the start, they were told the last day when they earned it.
            if (DayOffRules::addDays((string) $d->worked_date, self::REMIND_DAYS) < (string) $d->expires_on) $this->site->notify('ending', $d);
        }
        return $n;
    }

    /* ------------------------------------------------------------------ HR */

    /** A new last day, for a free or an expired one. @return string '' | reason | date | done | save */
    public function extend(int $id, string $until, string $reason): string
    {
        $reason = trim(mb_substr($reason, 0, 500));
        if ($reason === '') return 'reason';
        $d = $this->store->find($id);
        if (!$d || !in_array((string) $d->state, [SubstituteDayStore::FREE, SubstituteDayStore::EXPIRED], true)) return 'done';
        $today = $this->site->today();
        if (!DayOffRules::isDate($until) || $until < $today || $until <= (string) $d->expires_on || $until > DayOffRules::addDays($today, 2 * DayOffSettings::EXPIRE_DAYS[1])) return 'date';
        $n = $this->store->change($id, [(string) $d->state], ['state' => SubstituteDayStore::FREE, 'expires_on' => $until, 'to_check' => '', 'reminded_at' => null, 'changed_by' => $this->site->actorId(), 'change_reason' => $reason, 'updated_at' => $this->clock->now()]);
        if ($n !== 1) return $n === false ? 'save' : 'done';
        $this->audit->record('substitute_day_extended', 'employee', (int) $d->employee_id, sprintf('%s · worked %s · last day %s → %s · %s', $this->site->personName((int) $d->employee_id), (string) $d->worked_date, (string) $d->expires_on, $until, $reason));
        $d->expires_on = $until;
        $this->site->notify('extended', $d, ['note' => $reason]);
        return '';
    }

    /** A free day taken away. One held or taken by a leave goes back through the leave first. @return string '' | reason | done | save */
    public function remove(int $id, string $reason): string
    {
        $reason = trim(mb_substr($reason, 0, 500));
        if ($reason === '') return 'reason';
        $d = $this->store->find($id);
        if (!$d || !in_array((string) $d->state, [SubstituteDayStore::FREE, SubstituteDayStore::EXPIRED], true)) return 'done';
        $n = $this->store->change($id, [(string) $d->state], ['state' => SubstituteDayStore::REMOVED, 'to_check' => '', 'changed_by' => max(1, $this->site->actorId()), 'change_reason' => $reason, 'updated_at' => $this->clock->now()]);
        if ($n !== 1) return $n === false ? 'save' : 'done';
        $this->audit->record('substitute_day_removed', 'employee', (int) $d->employee_id, sprintf('%s · worked %s · last day %s · removed: %s', $this->site->personName((int) $d->employee_id), (string) $d->worked_date, (string) $d->expires_on, $reason));
        if ((string) $d->state === SubstituteDayStore::FREE) $this->site->notify('removed', $d, ['note' => $reason]);
        return '';
    }

    /** HR looked at a day marked "to check" and leaves it as it is. @return string '' | done | save */
    public function checked(int $id): string
    {
        $d = $this->store->find($id);
        if (!$d || (string) $d->to_check === '') return 'done';
        $n = $this->store->change($id, [(string) $d->state], ['to_check' => '', 'updated_at' => $this->clock->now()]);
        if ($n !== 1) return $n === false ? 'save' : 'done';
        $this->audit->record('substitute_day_checked', 'employee', (int) $d->employee_id, sprintf('%s · worked %s · looked at, left as it is', $this->site->personName((int) $d->employee_id), (string) $d->worked_date));
        return '';
    }
}
