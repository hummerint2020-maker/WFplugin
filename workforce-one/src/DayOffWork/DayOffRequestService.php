<?php
namespace WorkforceOne\DayOffWork;

use WorkforceOne\DayOffWork\Data\DayOffRequestStore;
use WorkforceOne\Platform\AuditLog;
use WorkforceOne\Platform\Clock;
use WorkforceOne\Platform\Transaction;

if (!defined('ABSPATH')) exit;

/**
 * Requests to work on a day off (3.31.237, docs/tasks/work-on-day-off.md): the employee asks, or the manager asks and the employee agrees;
 * the approvals engine decides; an approved one opens Sign In for that person on that day.
 *
 * Lock order, the same in every path: the engine's rows first, then the request. Only the methods here begin a transaction; the engine is
 * called inside it. Everyone is told after COMMIT. A request can only be made for today or later and closes at the end of its day, so a
 * decision never changes a payroll month that is closed. No SQL here, no WordPress.
 */
final class DayOffRequestService
{
    /** @var DayOffRequestStore */
    private $store;
    /** @var DayOffPorts */
    private $site;
    /** @var Transaction */
    private $tx;
    /** @var AuditLog */
    private $audit;
    /** @var Clock */
    private $clock;

    /** People one ask can go to. */
    public const MAX_PEOPLE = 100;

    public function __construct(DayOffRequestStore $store, DayOffPorts $site, Transaction $tx, AuditLog $audit, Clock $clock)
    {
        $this->store = $store;
        $this->site = $site;
        $this->tx = $tx;
        $this->audit = $audit;
        $this->clock = $clock;
    }

    /* ------------------------------------------------------------------ asking */

    /**
     * Why this person cannot be asked for (or ask for) this day, by person; '' when they can. The list of people the manager picks from.
     * @param int[] $employeeIds @return array<int,string>
     */
    public function dayRefusals(array $employeeIds, string $date): array
    {
        $out = [];
        $live = [];
        foreach ($this->store->liveBetween($employeeIds, $date, $date) as $r) $live[(int) $r->employee_id] = true;
        $c = $this->site->settings();
        $facts = $this->site->dayFacts($employeeIds, $date);
        foreach ($employeeIds as $id) {
            $f = ($facts[(int) $id] ?? []) + ['date' => $date, 'today' => $this->site->today(), 'holidays' => (bool) $c['holidays'], 'live' => isset($live[(int) $id])];
            $out[(int) $id] = DayOffRules::isDate($date) ? DayOffRules::dayRefusal($f) : 'date';
        }
        return $out;
    }

    /**
     * The refusal of a whole request, '' when it can be made.
     * @param array{date:string,start:string,end:string,type:string,reason:string} $in
     */
    private function refusal(int $employeeId, array $in): string
    {
        $c = $this->site->settings();
        $date = (string) $in['date'];
        if (!DayOffRules::isDate($date)) return 'date';
        $facts = $this->site->dayFacts([$employeeId], $date)[$employeeId] ?? [];
        return DayOffRules::refusal(['type' => $this->site->typeAllowed((string) $in['type'])] + $facts + $in + ['today' => $this->site->today(), 'now' => $this->site->time(), 'holidays' => (bool) $c['holidays'],
            'live' => (bool) $this->store->liveBetween([$employeeId], $date, $date),
            'reward' => $c['reward'], 'min_minutes' => DayOffSettings::minMinutes($c)]);
    }

    /** @param array<string,mixed> $in @return array{date:string,start:string,end:string,type:string,reason:string} */
    private static function input(array $in): array
    {
        $s = static function (string $k) use ($in): string { return trim((string) ($in[$k] ?? '')); };
        return ['date' => $s('date'), 'start' => $s('start'), 'end' => $s('end'), 'type' => $s('type'), 'reason' => mb_substr($s('reason'), 0, 2000)];
    }

    /** @param array<string,string> $in @return array<string,mixed> */
    private function row(int $employeeId, int $userId, array $in, string $source, string $status): array
    {
        $c = $this->site->settings();
        return ['employee_id' => $employeeId, 'work_date' => $in['date'], 'start_time' => $in['start'], 'end_time' => $in['end'], 'schedule_type' => $in['type'], 'reason' => $in['reason'],
            'source' => $source, 'requested_by' => $userId, 'status' => $status, 'reward' => $c['reward'], 'min_minutes' => $c['reward'] === DayOffRules::DAY ? DayOffSettings::minMinutes($c) : 0,
            'expire_days' => $c['reward'] === DayOffRules::DAY ? (int) $c['expire_days'] : 0, 'decision_note' => '', 'requested_at' => $this->clock->now(), 'open_key' => DayOffRules::openKey($employeeId, $in['date'])];
    }

    /**
     * The employee asks for themselves. @param array<string,mixed> $input date, start, end, type, reason
     * @return array{id:int,error:string} error: '' | access | employee | a DayOffRules refusal | approval | busy | save
     */
    public function ask(?object $employee, int $userId, array $input): array
    {
        if (!$this->site->enabled()) return ['id' => 0, 'error' => 'access'];
        if (!$employee || !(int) $employee->id) return ['id' => 0, 'error' => 'employee'];
        $eid = (int) $employee->id;
        $in = self::input($input);
        $no = $this->refusal($eid, $in);
        if ($no !== '') return ['id' => 0, 'error' => $no];
        if (!$this->site->workflowReady()) return ['id' => 0, 'error' => 'approval'];
        $this->site->markUsed();
        $r = $this->site->withEmployeeLock($eid, function () use ($eid, $userId, $in) {
            // Asked again under the lock a leave request is saved under: one of the two waits and sees the other.
            $no = $this->refusal($eid, $in);
            if ($no !== '') return ['id' => 0, 'error' => $no];
            if (!$this->tx->begin()) return ['id' => 0, 'error' => 'save'];
            $id = $this->store->insert($this->row($eid, $userId, $in, 'employee', DayOffRules::PENDING));
            if (!$id) {
                $dup = $this->store->lastWasDuplicate();
                $this->tx->rollback();
                return ['id' => 0, 'error' => $dup ? 'live' : 'save'];
            }
            if (!$this->start($id, $eid, $in)) { $this->tx->rollback(); return ['id' => 0, 'error' => 'approval']; }
            if (!$this->tx->commit()) { $this->tx->rollback(); return ['id' => 0, 'error' => 'save']; }
            return ['id' => $id, 'error' => ''];
        }, ['id' => 0, 'error' => 'busy']);
        if ($r['error'] !== '') return $r;
        $row = $this->store->find($r['id']);
        $this->audit->record('day_off_request', 'day_off_request', $r['id'], sprintf('%s · %s %s–%s · %s · "%s"', $this->site->personName($eid), $in['date'], $in['start'], $in['end'], $in['type'], mb_substr($in['reason'], 0, 300)));
        if ($row) $this->site->notify('pending', $row);
        return $r;
    }

    /** The engine starts inside the caller's transaction, and waits for a level. @param array<string,string> $in start, end */
    private function start(int $id, int $employeeId, array $in): bool
    {
        if (!$this->site->startApproval($id, $employeeId, round(DayOffRules::minutes(substr($in['start'], 0, 5), substr($in['end'], 0, 5)) / 60, 2))) return false;
        $ar = $this->site->findApproval($id);
        return $ar && self::waits((string) $ar->status);
    }

    /**
     * The manager asks people of their team; each gets a request of their own, waiting for their answer.
     * @param int[] $employeeIds @param array<string,mixed> $input
     * @return array{sent:int[],refused:array<int,string>,error:string} error: '' | access | nobody | too_many, or what is wrong with the times, the type or the reason
     */
    public function askPeople(int $userId, array $employeeIds, array $input): array
    {
        $out = ['sent' => [], 'refused' => [], 'error' => ''];
        $c = $this->site->settings();
        if (!$this->site->enabled() || empty($c['manager_asks'])) return ['error' => 'access'] + $out;
        $ids = array_values(array_unique(array_filter(array_map('intval', $employeeIds))));
        if (!$ids) return ['error' => 'nobody'] + $out;
        if (count($ids) > self::MAX_PEOPLE) return ['error' => 'too_many'] + $out;
        $in = self::input($input);
        if (!$this->site->workflowReady()) return ['error' => 'approval'] + $out;
        foreach ($ids as $eid) {
            $no = $this->site->inScope($eid) ? $this->refusal($eid, $in) : 'scope';
            // Wrong for everybody: said once, and nobody is asked.
            if (in_array($no, ['date', 'past', 'far', 'time', 'over', 'hours', 'type', 'reason'], true)) return ['error' => $no] + $out;
            if ($no !== '') { $out['refused'][$eid] = $no; continue; }
            $this->site->markUsed();
            $id = $this->site->withEmployeeLock($eid, function () use ($eid, $userId, $in) {
                $no = $this->refusal($eid, $in);
                if ($no !== '') return $no;
                $id = $this->store->insert($this->row($eid, $userId, $in, 'manager', DayOffRules::ASKED));
                return $id ?: ($this->store->lastWasDuplicate() ? 'live' : 'save');
            }, 'busy');
            if (!is_int($id)) { $out['refused'][$eid] = (string) $id; continue; }
            $out['sent'][] = $id;
            $row = $this->store->find($id);
            $this->audit->record('day_off_asked', 'day_off_request', $id, sprintf('%s was asked · %s %s–%s · %s · "%s"', $this->site->personName($eid), $in['date'], $in['start'], $in['end'], $in['type'], mb_substr($in['reason'], 0, 300)));
            if ($row) $this->site->notify('asked', $row);
        }
        return $out;
    }

    /**
     * The employee agrees or says no to the manager. Agreeing starts the approval; the levels that wait for the manager who asked count as
     * decided by them, and a level of somebody else (HR) still decides.
     * @return string '' (answered) | approved (and already decided) | access | done | a DayOffRules refusal | approval | busy | save
     */
    public function answer(int $id, int $employeeId, bool $agree): string
    {
        $r = $this->store->find($id);
        if (!$r || (int) $r->employee_id !== $employeeId) return 'access';
        if ((string) $r->status !== DayOffRules::ASKED) return 'done';
        $now = $this->clock->now();
        if (!$agree) {
            $n = $this->store->claim($id, [DayOffRules::ASKED], ['status' => DayOffRules::DECLINED, 'answered_at' => $now, 'updated_at' => $now, 'open_key' => null]);
            if ($n !== 1) return $n === false ? 'save' : 'done';
            $this->audit->record('day_off_declined', 'day_off_request', $id, sprintf('%s · %s · declined', $this->site->personName($employeeId), (string) $r->work_date));
            $this->site->notify('declined', $r);
            return '';
        }
        if (!$this->site->enabled()) return 'access';
        $no = $this->stillPossible($r);
        if ($no !== '') return $no;
        if (!$this->site->workflowReady()) return 'approval';
        $done = '';
        $error = $this->site->withEmployeeLock($employeeId, function () use ($r, $id, $employeeId, $now, &$done) {
            $no = $this->stillPossible($r);
            if ($no !== '') return $no;
            if (!$this->tx->begin()) return 'save';
            $fail = function (string $code): string { $this->tx->rollback(); return $code; };
            $n = $this->store->claim($id, [DayOffRules::ASKED], ['status' => DayOffRules::PENDING, 'answered_at' => $now, 'updated_at' => $now]);
            if ($n !== 1) return $fail($n === false ? 'save' : 'done');
            if (!$this->start($id, $employeeId, ['start' => (string) $r->start_time, 'end' => (string) $r->end_time])) return $fail('approval');
            $asker = (int) $r->requested_by;
            for ($i = 0; $i < 8; $i++) {
                $ar = $this->site->findApproval($id);
                if (!$ar) return $fail('approval');
                if (!self::waits((string) $ar->status)) {
                    if ((string) $ar->status !== 'APPROVED') return $fail('approval');
                    $n = $this->store->claim($id, [DayOffRules::PENDING], ['status' => DayOffRules::APPROVED, 'decided_by' => $asker ?: null, 'decided_at' => $now]);
                    if ($n !== 1) return $fail('save');
                    $done = 'approved';
                    break;
                }
                if (!$asker || $this->site->approver((int) $ar->id) !== $asker) break;
                if ($this->site->actFor((int) $ar->id, $asker, '') !== '') return $fail('approval');
            }
            if (!$this->tx->commit()) return $fail('save');
            return '';
        }, 'busy');
        if ($error !== '') return (string) $error;
        $this->audit->record('day_off_agreed', 'day_off_request', $id, sprintf('%s · %s · agreed', $this->site->personName($employeeId), (string) $r->work_date) . ($done !== '' ? ' (approved: the manager who asked decides it)' : ''));
        $fresh = $this->store->find($id) ?: $r;
        $this->site->notify('agreed', $fresh, ['approved' => $done !== '']);
        $this->site->notify($done !== '' ? 'approved' : 'pending', $fresh);
        return $done;
    }

    /** A waiting request looked at again before it is agreed to or approved: the day may have changed since it was asked. */
    private function stillPossible(object $r): string
    {
        $date = (string) $r->work_date;
        $facts = $this->site->dayFacts([(int) $r->employee_id], $date)[(int) $r->employee_id] ?? [];
        $no = DayOffRules::dayRefusal($facts + ['date' => $date, 'today' => $this->site->today(), 'holidays' => true, 'live' => false]);
        if ($no !== '') return $no;
        if ($date === $this->site->today() && substr((string) $r->end_time, 0, 5) <= $this->site->time()) return 'over';
        return $this->site->typeAllowed((string) $r->schedule_type) ? '' : 'type';
    }

    /* ------------------------------------------------------------------ deciding */

    /**
     * A level's decision (My approvals; the Requests Hub with the administrators' override).
     * @param int|null $posted the level the page showed
     * @return string advanced | approved | rejected | access | done | moved | note | approval | save | a DayOffRules refusal (the day changed since: it can be rejected)
     */
    public function decide(int $id, string $decision, string $note, $posted, bool $override): string
    {
        if (!$this->site->enabled() || !in_array($decision, ['approve', 'reject'], true)) return 'access';
        $r = $this->store->find($id);
        if (!$r || (string) $r->status !== DayOffRules::PENDING) return 'done';
        $ar = $this->site->findApproval($id);
        if (!$ar) return 'access';
        if ($this->site->levelMoved(self::waits((string) $ar->status) ? (int) $ar->id : 0, $posted)) return 'moved';
        if (!$this->site->canAct((int) $ar->id, $override)) return 'access';
        if ($decision === 'reject') return $this->decideLocked($r, (int) $ar->id, $decision, $note, $posted, $override);
        // Approved under the lock a leave request is saved under, so a leave asked for at the same moment is seen.
        return (string) $this->site->withEmployeeLock((int) $r->employee_id, function () use ($r, $ar, $decision, $note, $posted, $override) {
            $no = $this->stillPossible($r);
            return $no !== '' ? $no : $this->decideLocked($r, (int) $ar->id, $decision, $note, $posted, $override);
        }, 'save');
    }

    /** @param int|null $posted */
    private function decideLocked(object $r, int $approvalId, string $decision, string $note, $posted, bool $override): string
    {
        $id = (int) $r->id;
        $actor = $this->site->actorId();
        $note = trim(mb_substr($note, 0, 500));
        if (!$this->tx->begin()) return 'save';
        $fail = function (string $code): string { $this->tx->rollback(); return $code; };
        $acted = $this->site->act($approvalId, $decision, $note, $posted, $override);   // locks the engine's rows first
        if ($acted !== '') return $fail($acted);
        $fresh = $this->site->findApproval($id);
        $status = $fresh ? (string) $fresh->status : '';
        $who = $this->site->personName((int) $r->employee_id) . ' · ' . (string) $r->work_date;
        if (self::waits($status)) {
            if (!$this->tx->commit()) return $fail('save');
            $this->audit->record('day_off_level', 'day_off_request', $id, $who . ' · a level approved; it moves to the next one');
            $this->site->notify('pending', $r);
            return 'advanced';
        }
        if (!in_array($status, ['APPROVED', 'REJECTED'], true)) return $fail('approval');
        $now = $this->clock->now();
        $yes = $status === 'APPROVED';
        $n = $this->store->claim($id, [DayOffRules::PENDING], ['status' => $yes ? DayOffRules::APPROVED : DayOffRules::REJECTED, 'decided_by' => $actor ?: null, 'decided_at' => $now, 'decision_note' => $note, 'updated_at' => $now]
            + ($yes ? [] : ['open_key' => null]));
        if ($n !== 1) return $fail($n === false ? 'save' : 'done');
        if (!$this->tx->commit()) return $fail('save');
        $this->audit->record($yes ? 'day_off_approved' : 'day_off_rejected', 'day_off_request', $id, $who . ($yes ? ' · approved' : ' · rejected') . ($note !== '' ? ': ' . $note : ''));
        $this->site->notify($yes ? 'approved' : 'rejected', $this->store->find($id) ?: $r, ['note' => $note]);
        return $yes ? 'approved' : 'rejected';
    }

    /* ------------------------------------------------------------------ taking it back */

    /** The one who asked takes a waiting request back: the employee their own, the manager one they asked. @return string '' | done | save */
    public function withdraw(int $id, int $employeeId, int $userId): string
    {
        $r = $this->store->find($id);
        if (!$r || !in_array((string) $r->status, DayOffRules::WAITING, true)) return 'done';
        $manager = (string) $r->source === 'manager';
        // A request the manager asked for and the employee agreed to can be taken back by either of them.
        $own = $manager ? ((int) $r->requested_by === $userId && $userId > 0) || ((int) $r->employee_id === $employeeId && (string) $r->status === DayOffRules::PENDING) : (int) $r->employee_id === $employeeId;
        if (!$own) return 'done';
        $res = $this->close($r, DayOffRules::WITHDRAWN, '', false, $userId);
        if ($res !== '') return $res;
        $this->audit->record('day_off_withdrawn', 'day_off_request', $id, $this->site->personName((int) $r->employee_id) . ' · ' . (string) $r->work_date . ' · withdrawn');
        if ($manager) $this->site->notify('cancelled', $r, ['by' => (int) $r->requested_by === $userId ? 'manager' : 'employee', 'note' => '']);
        return '';
    }

    /**
     * An approved day is called off before it starts: by the employee, or by a manager. Refused once there is a Sign In.
     * @return string '' | done | started | save
     */
    public function cancel(int $id, string $by, string $note): string
    {
        $r = $this->store->find($id);
        if (!$r || (string) $r->status !== DayOffRules::APPROVED || $r->outcome !== null || (string) $r->work_date < $this->site->today()) return 'done';
        $p = $this->site->presence((int) $r->employee_id, (string) $r->work_date);
        if ($p === null) return 'save';
        if ($p['in'] || $p['out']) return 'started';
        $note = trim(mb_substr($note, 0, 500));
        $now = $this->clock->now();
        $n = $this->store->claim($id, [DayOffRules::APPROVED], ['status' => DayOffRules::CANCELLED, 'decision_note' => $note, 'decided_by' => $this->site->actorId() ?: null, 'updated_at' => $now, 'open_key' => null]);
        if ($n !== 1) return $n === false ? 'save' : 'done';
        $this->audit->record('day_off_cancelled', 'day_off_request', $id, $this->site->personName((int) $r->employee_id) . ' · ' . (string) $r->work_date . ' · called off by the ' . $by . ($note !== '' ? ': ' . $note : ''));
        $this->site->notify('cancelled', $r, ['by' => $by, 'note' => $note]);
        return '';
    }

    /**
     * A live request leaves it: the engine's levels first, then the request. @return string '' | done | save
     */
    private function close(object $r, string $status, string $note, bool $closed, int $by): string
    {
        $id = (int) $r->id;
        if (!$this->tx->begin()) return 'save';
        if ((string) $r->status === DayOffRules::PENDING) {
            $c = $this->site->closeApproval($id, $closed);
            if ($c !== true) { $this->tx->rollback(); return $c === false ? 'save' : 'done'; }
        }
        $now = $this->clock->now();
        $n = $this->store->claim($id, [(string) $r->status], ['status' => $status, 'decision_note' => $note, 'decided_by' => $by ?: null, 'updated_at' => $now, 'open_key' => null]);
        if ($n !== 1) { $this->tx->rollback(); return $n === false ? 'save' : 'done'; }
        if (!$this->tx->commit()) { $this->tx->rollback(); return 'save'; }
        return '';
    }

    /* ------------------------------------------------------------------ what the system closes */

    /** @param string $why day_over | not_day_off | leave | inactive | off */
    private function closeBySystem(object $r, string $why): bool
    {
        if ($this->close($r, DayOffRules::CLOSED, $why, true, 0) !== '') return false;
        $this->audit->record('day_off_closed', 'day_off_request', (int) $r->id, $this->site->personName((int) $r->employee_id) . ' · ' . (string) $r->work_date . ' · closed automatically (' . $why . ')');
        $this->site->notify('closed', $r, ['why' => $why, 'was' => (string) $r->status]);
        return true;
    }

    /**
     * The job: the requests nobody decided by the end of their day, and the live ones whose day is no longer a day off, became a leave, or
     * whose employee left. Only while the feature is on; switching it off closes them all (closeAll). @return int closed
     */
    public function closeStale(): int
    {
        $n = 0;
        $today = $this->site->today();
        foreach ($this->store->undecidedBefore($today, 500) as $r) if ($this->closeBySystem($r, 'day_over')) $n++;
        $by = [];
        foreach ($this->store->openFrom($today, 5000) as $r) $by[(string) $r->work_date][] = $r;
        foreach ($by as $date => $rows) {
            $facts = $this->site->dayFacts(array_map(static function ($r) { return (int) $r->employee_id; }, $rows), $date);
            foreach ($rows as $r) {
                $f = $facts[(int) $r->employee_id] ?? null;
                $why = '';
                if ($f === null) $why = 'inactive';
                else {
                    // A leave still waiting closes nothing: when it is approved, closeForLeave() does.
                    $no = DayOffRules::dayRefusal(['leave' => ($f['leave'] ?? '') === 'approved'] + $f + ['date' => $date, 'today' => $today, 'holidays' => true, 'live' => false]);
                    if ($no === 'employment' || $no === 'attendance') $why = 'inactive';
                    elseif ($no === 'leave') $why = 'leave';
                    elseif ($no === 'working_day' || $no === 'rest_type') $why = 'not_day_off';
                }
                if ($why !== '' && $this->closeUnlessStarted($r, $why)) $n++;
            }
        }
        return $n;
    }

    /** A leave was approved: the live requests of its days close. Runs after the leave is saved. @return int closed */
    public function closeForLeave(int $employeeId, string $from, string $to): int
    {
        $n = 0;
        foreach ($this->store->liveBetween([$employeeId], max($from, $this->site->today()), $to) as $r) if ($this->closeUnlessStarted($r, 'leave')) $n++;
        return $n;
    }

    /** The feature was switched off: everything not worked yet closes. Runs while it is off. @return int closed */
    public function closeAll(): int
    {
        $n = 0;
        foreach ($this->store->inState(DayOffRules::WAITING, 5000) as $r) if ($this->closeBySystem($r, 'off')) $n++;
        foreach ($this->store->approvedFrom($this->site->today(), 5000) as $r) if ($r->outcome === null && $this->closeUnlessStarted($r, 'off')) $n++;
        return $n;
    }

    /** Today's approved day is closed under the lock a Sign In is recorded with, so the two never pass each other; when it is held, the job comes back. */
    private function closeUnlessStarted(object $r, string $why): bool
    {
        $close = function () use ($r, $why): bool { return !$this->started($r) && $this->closeBySystem($r, $why); };
        if ((string) $r->status !== DayOffRules::APPROVED || (string) $r->work_date !== $this->site->today()) return $close();
        return (bool) $this->site->withAttendanceLock((int) $r->employee_id, $close, false);
    }

    /** An approved day with a Sign In already: left as it is. */
    private function started(object $r): bool
    {
        if ((string) $r->status !== DayOffRules::APPROVED) return false;
        if ((string) $r->work_date > $this->site->today()) return false;
        $p = $this->site->presence((int) $r->employee_id, (string) $r->work_date);
        return $p === null || $p['in'] || $p['out'];
    }

    /** @return array{asked:int,pending:int,approved:int} what switching off would close */
    public function openCounts(): array
    {
        $c = $this->store->openCounts($this->site->today());
        return ['asked' => (int) ($c['asked'] ?? 0), 'pending' => (int) ($c['pending'] ?? 0), 'approved' => (int) ($c['approved'] ?? 0)];
    }

    /** The engine's request still waits for a level (WAITING_FOR_LEVEL_n, or any open state). */
    private static function waits(string $status): bool
    {
        return $status !== '' && !in_array($status, ['APPROVED', 'REJECTED', 'CANCELLED'], true);
    }
}
