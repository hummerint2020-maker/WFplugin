<?php
namespace WorkforceOne\DayOffWork;

use WorkforceOne\DayOffWork\Data\DayOffRequestStore;
use WorkforceOne\Platform\AuditLog;
use WorkforceOne\Platform\Clock;
use WorkforceOne\Platform\WholeSave;

if (!defined('ABSPATH')) exit;

/**
 * Requests to work on a day off (3.31.237, docs/tasks/work-on-day-off.md): the employee asks, or the manager asks and the employee agrees;
 * the approvals engine decides; an approved one opens Sign In for that person on that day.
 *
 * Lock order, the same in every path: the engine's rows first, then the request. Every save goes through WholeSave, with the engine inside it:
 * the request and its approval are saved together or not at all, also when the connection is lost on the way. $on is the connection from before
 * the first read (the caller's, when it read something too): on another one a read may have failed, or the lock is gone, so nothing is saved and
 * the answer is "save". Everyone is told after COMMIT. A request can only be made for today or later and closes at the end of its day, so a
 * decision never changes a payroll month that is closed. No SQL here, no WordPress.
 */
final class DayOffRequestService
{
    /** @var DayOffRequestStore */
    private $store;
    /** @var DayOffPorts */
    private $site;
    /** @var WholeSave */
    private $save;
    /** @var AuditLog */
    private $audit;
    /** @var Clock */
    private $clock;

    /** People one ask can go to. */
    public const MAX_PEOPLE = 100;

    public function __construct(DayOffRequestStore $store, DayOffPorts $site, WholeSave $save, AuditLog $audit, Clock $clock)
    {
        $this->store = $store;
        $this->site = $site;
        $this->save = $save;
        $this->audit = $audit;
        $this->clock = $clock;
    }

    /** An answer worked out from what was read since $on: when the connection was lost on the way, what was read is not an answer. */
    private function told(?object $on, string $code): string
    {
        return $code !== WholeSave::FAILED && !$this->save->same($on) ? WholeSave::FAILED : $code;
    }

    /** What run() answered, as a code: '' when it was saved. @param true|mixed $done */
    private static function code($done): string
    {
        return $done === true ? '' : (is_string($done) && $done !== '' ? $done : WholeSave::FAILED);
    }

    /** For WholeSave when the answer of COMMIT was lost: whether the request is as this save leaves it. Waits for the row. @param array<string,string> $is */
    private function kept(int $id, array $is): bool
    {
        $r = $id ? $this->store->lock($id) : null;
        foreach ($is as $k => $v) if (!$r || (string) $r->$k !== $v) return false;
        return $r !== null;
    }

    /** One change of a request that is a save by itself. @param string[] $from @param array<string,mixed> $set with updated_at @return string '' | done | save */
    private function claimed(int $id, array $from, array $set, ?object $on): string
    {
        return self::code($this->save->run(function () use ($id, $from, $set) {
            $this->save->about('day_off_request', $id);
            $n = $this->store->claim($id, $from, $set);
            return $n === 1 ? true : ($n === false ? WholeSave::FAILED : 'done');
        }, function () use ($id, $set) { return $this->kept($id, ['status' => (string) $set['status'], 'updated_at' => (string) $set['updated_at']]); }, $on));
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
     * @return array{id:int,error:string,approved:bool} error: '' | access | employee | a DayOffRules refusal | approval | busy | save; approved: no level asks
     * for a request this short, so it is approved already
     */
    public function ask(?object $employee, int $userId, array $input, ?object $on = null): array
    {
        $on = $on ?? $this->save->connection();
        $stop = function (string $code) use ($on): array { return ['id' => 0, 'error' => $this->told($on, $code), 'approved' => false]; };
        if (!$this->site->enabled()) return $stop('access');
        if (!$employee || !(int) $employee->id) return $stop('employee');
        $eid = (int) $employee->id;
        $in = self::input($input);
        $no = $this->refusal($eid, $in);
        if ($no !== '') return $stop($no);
        if (!$this->site->workflowReady()) return $stop('approval');
        if (!$this->site->markUsed()) return $stop('save');   // without it nothing would look for this request: no Sign In, no day earned
        $r = $this->site->withEmployeeLock($eid, function () use ($eid, $userId, $in, $on) {
            // Asked again under the lock a leave request is saved under: one of the two waits and sees the other.
            $no = $this->refusal($eid, $in);
            return $no !== '' ? ['id' => 0, 'error' => $no, 'approved' => false] : $this->insert($this->row($eid, $userId, $in, 'employee', DayOffRules::PENDING), $in, $on);
        }, ['id' => 0, 'error' => 'busy', 'approved' => false]);
        if ($r['error'] !== '') return $stop($r['error']);
        $row = $this->store->find($r['id']);
        $this->audit->record('day_off_request', 'day_off_request', $r['id'], sprintf('%s · %s %s–%s · %s · "%s"', $this->site->personName($eid), $in['date'], $in['start'], $in['end'], $in['type'], mb_substr($in['reason'], 0, 300)) . ($r['approved'] ? ' (approved: no level asks for it)' : ''));
        if ($row) $this->site->notify($r['approved'] ? 'approved' : 'pending', $row);
        return $r;
    }

    /** A new request, with its approval when it waits for one already. @param array<string,mixed> $row @param array<string,string> $in @return array{id:int,error:string,approved:bool} error: '' | live | approval | save */
    private function insert(array $row, array $in, ?object $on): array
    {
        $id = 0;
        $status = (string) $row['status'];
        $error = self::code($this->save->run(function () use ($row, $in, &$id, &$status) {
            $id = $this->store->insert($row);
            if (!$id) return $this->store->lastWasDuplicate() ? 'live' : WholeSave::FAILED;
            $this->save->about('day_off_request', $id);
            if ($row['status'] !== DayOffRules::PENDING) return true;
            $ar = $this->start($id, (int) $row['employee_id'], $in);
            if ($ar === '') return 'approval';
            if (self::waits($ar)) return true;
            $status = DayOffRules::APPROVED;
            return $this->approvedBy(null, $id, (string) $row['requested_at']);
        }, function () use (&$id, &$status, $row) { return $this->kept($id, ['status' => $status, 'employee_id' => (string) $row['employee_id'], 'requested_at' => (string) $row['requested_at']]); }, $on));
        return ['id' => $error === '' ? $id : 0, 'error' => $error, 'approved' => $error === '' && $status === DayOffRules::APPROVED];
    }

    /** A waiting request becomes approved without a decision of its own, in its caller's save. @param int|null $by the manager who asked, or nobody when no level asked @return true|string */
    private function approvedBy(?int $by, int $id, string $now)
    {
        return $this->store->claim($id, [DayOffRules::PENDING], ['status' => DayOffRules::APPROVED, 'decided_by' => $by, 'decided_at' => $now, 'updated_at' => $now]) === 1 ? true : WholeSave::FAILED;
    }

    /**
     * The engine starts inside the caller's transaction. @param array<string,string> $in start, end
     * @return string what it says: waiting for a level, or APPROVED when every level is only for longer requests ("only if above N hours"); '' = it did not start
     */
    private function start(int $id, int $employeeId, array $in): string
    {
        if (!$this->site->startApproval($id, $employeeId, round(DayOffRules::minutes(substr($in['start'], 0, 5), substr($in['end'], 0, 5)) / 60, 2))) return '';
        $ar = $this->site->findApproval($id);
        $status = $ar ? (string) $ar->status : '';
        return self::waits($status) || $status === 'APPROVED' ? $status : '';
    }

    /**
     * The manager asks people of their team; each gets a request of their own, waiting for their answer.
     * @param int[] $employeeIds @param array<string,mixed> $input
     * @return array{sent:int[],refused:array<int,string>,error:string} error: '' | access | nobody | too_many, or what is wrong with the times, the type or the reason
     */
    public function askPeople(int $userId, array $employeeIds, array $input, ?object $on = null): array
    {
        $on = $on ?? $this->save->connection();
        $out = ['sent' => [], 'refused' => [], 'error' => ''];
        $c = $this->site->settings();
        if (!$this->site->enabled() || empty($c['manager_asks'])) return ['error' => $this->told($on, 'access')] + $out;
        $ids = array_values(array_unique(array_filter(array_map('intval', $employeeIds))));
        if (!$ids) return ['error' => 'nobody'] + $out;
        if (count($ids) > self::MAX_PEOPLE) return ['error' => 'too_many'] + $out;
        $in = self::input($input);
        if (!$this->site->workflowReady()) return ['error' => $this->told($on, 'approval')] + $out;
        foreach ($ids as $eid) {
            $no = $this->told($on, $this->site->inScope($eid) ? $this->refusal($eid, $in) : 'scope');
            // Wrong for everybody: said once, and nobody is asked.
            if (in_array($no, ['date', 'past', 'far', 'time', 'over', 'hours', 'type', 'reason'], true)) return ['error' => $no] + $out;
            if ($no !== '') { $out['refused'][$eid] = $no; continue; }
            if (!$this->site->markUsed()) return ['error' => 'save'] + $out;
            $r = $this->site->withEmployeeLock($eid, function () use ($eid, $userId, $in, $on) {
                $no = $this->refusal($eid, $in);
                return $no !== '' ? ['id' => 0, 'error' => $no, 'approved' => false] : $this->insert($this->row($eid, $userId, $in, 'manager', DayOffRules::ASKED), $in, $on);
            }, ['id' => 0, 'error' => 'busy', 'approved' => false]);
            if ($r['error'] !== '') { $out['refused'][$eid] = $this->told($on, $r['error']); continue; }
            $id = $r['id'];
            $out['sent'][] = $id;
            $row = $this->store->find($id);
            $this->audit->record('day_off_asked', 'day_off_request', $id, sprintf('%s was asked · %s %s–%s · %s · "%s"', $this->site->personName($eid), $in['date'], $in['start'], $in['end'], $in['type'], mb_substr($in['reason'], 0, 300)));
            if ($row) $this->site->notify('asked', $row);
        }
        if (!$out['sent'] && in_array(WholeSave::FAILED, $out['refused'], true)) $out['error'] = WholeSave::FAILED;
        return $out;
    }

    /**
     * The employee agrees or says no to the manager. Agreeing starts the approval; the levels that wait for the manager who asked count as
     * decided by them, and a level of somebody else (HR) still decides.
     * @return string '' (answered) | approved (and already decided) | access | done | a DayOffRules refusal | approval | busy | save
     */
    public function answer(int $id, int $employeeId, bool $agree, ?object $on = null): string
    {
        $on = $on ?? $this->save->connection();
        $r = $this->store->find($id);
        if (!$r || (int) $r->employee_id !== $employeeId) return $this->told($on, 'access');
        if ((string) $r->status !== DayOffRules::ASKED) return $this->told($on, 'done');
        $now = $this->clock->now();
        if (!$agree) {
            $no = $this->claimed($id, [DayOffRules::ASKED], ['status' => DayOffRules::DECLINED, 'answered_at' => $now, 'updated_at' => $now, 'open_key' => null], $on);
            if ($no !== '') return $this->told($on, $no);
            $this->audit->record('day_off_declined', 'day_off_request', $id, sprintf('%s · %s · declined', $this->site->personName($employeeId), (string) $r->work_date));
            $this->site->notify('declined', $r);
            return '';
        }
        if (!$this->site->enabled()) return $this->told($on, 'access');
        $no = $this->stillPossible($r);
        if ($no !== '') return $this->told($on, $no);
        if (!$this->site->workflowReady()) return $this->told($on, 'approval');
        if (!$this->site->markUsed()) return WholeSave::FAILED;   // as ask()
        $done = '';
        $error = $this->site->withEmployeeLock($employeeId, function () use ($r, $id, $employeeId, $now, $on, &$done) {
            $no = $this->stillPossible($r);
            if ($no !== '') return $no;
            return self::code($this->save->run(function () use ($r, $id, $employeeId, $now, &$done) { return $this->agree($r, $id, $employeeId, $now, $done); },
                function () use ($id, $now, &$done) { return $this->kept($id, ['status' => $done !== '' ? DayOffRules::APPROVED : DayOffRules::PENDING, 'answered_at' => $now]); }, $on));
        }, 'busy');
        if ($error !== '') return $this->told($on, (string) $error);
        $fresh = $this->store->find($id) ?: $r;
        $this->audit->record('day_off_agreed', 'day_off_request', $id, sprintf('%s · %s · agreed', $this->site->personName($employeeId), (string) $r->work_date) . ($done !== '' ? (($fresh->decided_by ?? null) ? ' (approved: the manager who asked decides it)' : ' (approved: no level asks for it)') : ''));
        $this->site->notify('agreed', $fresh, ['approved' => $done !== '']);
        $this->site->notify($done !== '' ? 'approved' : 'pending', $fresh);
        return $done;
    }

    /** The answer "yes" inside its save: the approval starts, and the levels of the manager who asked are decided. @param string $done 'approved' when that was all @return true|string */
    private function agree(object $r, int $id, int $employeeId, string $now, string &$done)
    {
        $n = $this->store->claim($id, [DayOffRules::ASKED], ['status' => DayOffRules::PENDING, 'answered_at' => $now, 'updated_at' => $now]);
        if ($n !== 1) return $n === false ? WholeSave::FAILED : 'done';
        $this->save->about('day_off_request', $id);
        $started = $this->start($id, $employeeId, ['start' => (string) $r->start_time, 'end' => (string) $r->end_time]);
        if ($started === '') return 'approval';
        if (!self::waits($started)) { $done = 'approved'; return $this->approvedBy(null, $id, $now); }
        $asker = (int) $r->requested_by;
        for ($i = 0; $i < 8; $i++) {
            $ar = $this->site->findApproval($id);
            if (!$ar) return 'approval';
            if (!self::waits((string) $ar->status)) {
                if ((string) $ar->status !== 'APPROVED') return 'approval';
                $done = 'approved';
                return $this->approvedBy($asker ?: null, $id, $now);
            }
            if (!$asker || $this->site->approver((int) $ar->id) !== $asker) break;
            if ($this->site->actFor((int) $ar->id, $asker, '') !== '') return 'approval';
        }
        return true;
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
    public function decide(int $id, string $decision, string $note, $posted, bool $override, ?object $on = null): string
    {
        $on = $on ?? $this->save->connection();
        $r = $this->decideOn($id, $decision, $note, $posted, $override, $on);
        return in_array($r, ['advanced', 'approved', 'rejected'], true) ? $r : $this->told($on, $r);
    }

    /** @param int|null $posted */
    private function decideOn(int $id, string $decision, string $note, $posted, bool $override, ?object $on): string
    {
        if (!$this->site->enabled() || !in_array($decision, ['approve', 'reject'], true)) return 'access';
        $r = $this->store->find($id);
        if (!$r || (string) $r->status !== DayOffRules::PENDING) return 'done';
        $ar = $this->site->findApproval($id);
        if (!$ar) return 'access';
        if ($this->site->levelMoved(self::waits((string) $ar->status) ? (int) $ar->id : 0, $posted)) return 'moved';
        if (!$this->site->canAct((int) $ar->id, $override)) return 'access';
        if ($decision === 'reject') return $this->decideLocked($r, (int) $ar->id, $decision, $note, $posted, $override, $on);
        if (!$this->site->markUsed()) return WholeSave::FAILED;   // approved without it, nothing would open Sign In for it
        // Approved under the lock a leave request is saved under, so a leave asked for at the same moment is seen.
        return (string) $this->site->withEmployeeLock((int) $r->employee_id, function () use ($r, $ar, $decision, $note, $posted, $override, $on) {
            $no = $this->stillPossible($r);
            return $no !== '' ? $no : $this->decideLocked($r, (int) $ar->id, $decision, $note, $posted, $override, $on);
        }, 'save');
    }

    /** @param int|null $posted */
    private function decideLocked(object $r, int $approvalId, string $decision, string $note, $posted, bool $override, ?object $on): string
    {
        $id = (int) $r->id;
        $actor = $this->site->actorId();
        $note = trim(mb_substr($note, 0, 500));
        $now = $this->clock->now();
        $status = '';
        // What the engine leaves => what the request becomes, in the same save: one is never there without the other.
        $become = static function (string $status): string { return self::waits($status) ? DayOffRules::PENDING : ($status === 'APPROVED' ? DayOffRules::APPROVED : DayOffRules::REJECTED); };
        $no = self::code($this->save->run(function () use ($id, $approvalId, $decision, $note, $posted, $override, $actor, $now, $become, &$status) {
            $this->save->about('day_off_request', $id);
            $acted = $this->site->act($approvalId, $decision, $note, $posted, $override);   // locks the engine's rows first
            if ($acted !== '') return $acted;
            $fresh = $this->site->findApproval($id);
            $status = $fresh ? (string) $fresh->status : '';
            if (!self::waits($status) && !in_array($status, ['APPROVED', 'REJECTED'], true)) return 'approval';
            $to = $become($status);
            $set = ['status' => $to, 'updated_at' => $now] + ($to === DayOffRules::PENDING ? [] : ['decided_by' => $actor ?: null, 'decided_at' => $now, 'decision_note' => $note]) + ($to === DayOffRules::REJECTED ? ['open_key' => null] : []);
            $n = $this->store->claim($id, [DayOffRules::PENDING], $set);
            if ($n === false) return WholeSave::FAILED;
            return $n === 1 || $to === DayOffRules::PENDING ? true : 'done';
        }, function () use ($id, $now, $become, &$status) {
            if (!$this->kept($id, ['status' => $become($status), 'updated_at' => $now])) return false;
            $ar = $this->site->findApproval($id);
            return $ar && (string) $ar->status === $status;
        }, $on));
        if ($no !== '') return $no;
        $who = $this->site->personName((int) $r->employee_id) . ' · ' . (string) $r->work_date;
        if (self::waits($status)) {
            $this->audit->record('day_off_level', 'day_off_request', $id, $who . ' · a level approved; it moves to the next one');
            $this->site->notify('pending', $r);
            return 'advanced';
        }
        $yes = $status === 'APPROVED';
        $this->audit->record($yes ? 'day_off_approved' : 'day_off_rejected', 'day_off_request', $id, $who . ($yes ? ' · approved' : ' · rejected') . ($note !== '' ? ': ' . $note : ''));
        $this->site->notify($yes ? 'approved' : 'rejected', $this->store->find($id) ?: $r, ['note' => $note]);
        return $yes ? 'approved' : 'rejected';
    }

    /* ------------------------------------------------------------------ taking it back */

    /** The one who asked takes a waiting request back: the employee their own, the manager one they asked. @return string '' | done | save */
    public function withdraw(int $id, int $employeeId, int $userId, ?object $on = null): string
    {
        $on = $on ?? $this->save->connection();
        $r = $this->store->find($id);
        if (!$r || !in_array((string) $r->status, DayOffRules::WAITING, true)) return $this->told($on, 'done');
        $manager = (string) $r->source === 'manager';
        // A request the manager asked for and the employee agreed to can be taken back by either of them.
        $own = $manager ? ((int) $r->requested_by === $userId && $userId > 0) || ((int) $r->employee_id === $employeeId && (string) $r->status === DayOffRules::PENDING) : (int) $r->employee_id === $employeeId;
        if (!$own) return 'done';
        $res = $this->close($r, DayOffRules::WITHDRAWN, '', false, $userId, $on);
        if ($res !== '') return $this->told($on, $res);
        $this->audit->record('day_off_withdrawn', 'day_off_request', $id, $this->site->personName((int) $r->employee_id) . ' · ' . (string) $r->work_date . ' · withdrawn');
        if ($manager) $this->site->notify('cancelled', $r, ['by' => (int) $r->requested_by === $userId ? 'manager' : 'employee', 'note' => '']);
        return '';
    }

    /**
     * An approved day is called off before it starts: by the employee, or by a manager. Refused once there is a Sign In.
     * @return string '' | done | started | save
     */
    public function cancel(int $id, string $by, string $note, ?object $on = null): string
    {
        $on = $on ?? $this->save->connection();
        $r = $this->store->find($id);
        if (!$r || (string) $r->status !== DayOffRules::APPROVED || $r->outcome !== null || (string) $r->work_date < $this->site->today()) return $this->told($on, 'done');
        $p = $this->site->presence((int) $r->employee_id, (string) $r->work_date);
        if ($p === null) return 'save';
        if ($p['in'] || $p['out']) return 'started';
        $note = trim(mb_substr($note, 0, 500));
        $now = $this->clock->now();
        $no = $this->claimed($id, [DayOffRules::APPROVED], ['status' => DayOffRules::CANCELLED, 'decision_note' => $note, 'decided_by' => $this->site->actorId() ?: null, 'updated_at' => $now, 'open_key' => null], $on);
        if ($no !== '') return $this->told($on, $no);
        $this->audit->record('day_off_cancelled', 'day_off_request', $id, $this->site->personName((int) $r->employee_id) . ' · ' . (string) $r->work_date . ' · called off by the ' . $by . ($note !== '' ? ': ' . $note : ''));
        $this->site->notify('cancelled', $r, ['by' => $by, 'note' => $note]);
        return '';
    }

    /**
     * A live request leaves it: the engine's levels first, then the request. @return string '' | done | save
     */
    private function close(object $r, string $status, string $note, bool $closed, int $by, ?object $on): string
    {
        $id = (int) $r->id;
        $now = $this->clock->now();
        return self::code($this->save->run(function () use ($r, $id, $status, $note, $closed, $by, $now) {
            $this->save->about('day_off_request', $id);
            if ((string) $r->status === DayOffRules::PENDING) {
                $c = $this->site->closeApproval($id, $closed);
                if ($c !== true) return $c === false ? WholeSave::FAILED : 'done';
            }
            $n = $this->store->claim($id, [(string) $r->status], ['status' => $status, 'decision_note' => $note, 'decided_by' => $by ?: null, 'updated_at' => $now, 'open_key' => null]);
            return $n === 1 ? true : ($n === false ? WholeSave::FAILED : 'done');
        }, function () use ($id, $status, $now) { return $this->kept($id, ['status' => $status, 'updated_at' => $now]); }, $on));
    }

    /* ------------------------------------------------------------------ what the system closes */

    /** One that could not be saved is taken up again by the job. @param string $why day_over | not_day_off | leave | inactive | off @param object|null $on from before $why was worked out */
    private function closeBySystem(object $r, string $why, ?object $on): bool
    {
        if ($this->close($r, DayOffRules::CLOSED, $why, true, 0, $on) !== '') return false;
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
        $on = $this->save->connection();
        $today = $this->site->today();
        $over = $this->store->undecidedBefore($today, 500);
        if (!$this->save->same($on)) return 0;   // the site's time zone may not have been read: another day than today
        foreach ($over as $r) if ($this->closeBySystem($r, 'day_over', $this->save->connection())) $n++;
        $by = [];
        foreach ($this->store->openFrom($today, 5000) as $r) $by[(string) $r->work_date][] = $r;
        foreach ($by as $date => $rows) {
            $on = $this->save->connection();   // facts that could not be read would say that nobody works here any more
            $facts = $this->site->dayFacts(array_map(static function ($r) { return (int) $r->employee_id; }, $rows), $date);
            if (!$this->save->same($on)) return $n;   // and what was lost is remembered for the other dates too: the next hour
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
                if ($why !== '' && $this->closeUnlessStarted($r, $why, $on)) $n++;
            }
        }
        return $n;
    }

    /** A leave was approved: the live requests of its days close. Runs after the leave is saved. @return int closed */
    public function closeForLeave(int $employeeId, string $from, string $to): int
    {
        $n = 0;
        $on = $this->save->connection();
        $live = $this->store->liveBetween([$employeeId], max($from, $this->site->today()), $to);
        if (!$this->save->same($on)) return 0;   // the job closes them
        foreach ($live as $r) if ($this->closeUnlessStarted($r, 'leave', $this->save->connection())) $n++;
        return $n;
    }

    /** The feature was switched off: everything not worked yet closes. Runs while it is off. @return int closed */
    public function closeAll(): int
    {
        $n = 0;
        foreach ($this->store->inState(DayOffRules::WAITING, 5000) as $r) if ($this->closeBySystem($r, 'off', $this->save->connection())) $n++;
        $on = $this->save->connection();
        $approved = $this->store->approvedFrom($this->site->today(), 5000);
        if (!$this->save->same($on)) return $n;
        foreach ($approved as $r) if ($r->outcome === null && $this->closeUnlessStarted($r, 'off', $this->save->connection())) $n++;
        return $n;
    }

    /** Today's approved day is closed under the lock a Sign In is recorded with, so the two never pass each other; when it is held, the job comes back. */
    private function closeUnlessStarted(object $r, string $why, ?object $on): bool
    {
        $close = function () use ($r, $why, $on): bool { return !$this->started($r) && $this->closeBySystem($r, $why, $on); };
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
