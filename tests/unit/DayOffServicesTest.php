<?php
use PHPUnit\Framework\TestCase;
use WorkforceOne\DayOffWork\DayOffPorts;
use WorkforceOne\DayOffWork\DayOffRequestService;
use WorkforceOne\DayOffWork\DayOffSettleService;
use WorkforceOne\DayOffWork\SubstituteDayService;
use WorkforceOne\Platform\AuditLog;
use WorkforceOne\Platform\Clock;
use WorkforceOne\Platform\WholeSave;
use WorkforceOne\Tests\Fakes\MemoryDayOffRequestStore;
use WorkforceOne\Tests\Fakes\MemorySubstituteDayStore;

require_once __DIR__ . '/Fakes/MemoryDayOffStores.php';

/**
 * Work on a day off (3.31.237, docs/tasks/work-on-day-off.md): asking, agreeing, deciding, calling off, closing, what a worked day comes to,
 * and the earned days' life, on in-memory stores. The transaction fake puts both stores back.
 */
final class DayOffServicesTest extends TestCase
{
    /** @var MemoryDayOffRequestStore */
    public $req;
    /** @var MemorySubstituteDayStore */
    public $days;
    public $on = true;
    public $cfg = ['reward' => 'day', 'min_hours' => 4.0, 'expire_days' => 60, 'holidays' => 1, 'manager_asks' => 1];
    public $now = '2027-01-01 10:00:00';
    /** @var array<string,mixed> what differs in the day's facts */
    public $facts = [];
    /** @var array<string,array{in:?string,out:?string}|null> */
    public $came = [];
    /** @var array<int,object> request id => the engine's request */
    public $ar = [];
    public $levels = 1;
    public $approver = 50;             // the user the first level waits for
    public $actError = '';
    public $startFails = false;
    public $allSkipped = false;        // every level has "only if above N hours", and the request is shorter: the engine approves at once
    /** @var string[] */
    public $told = [];
    public $actor = 50;
    public $used = 0;
    public $locks = 0;
    public $commitFails = false;
    public $loseFactsOf = '';
    public $unmarked = false;          // "a request was made once" could not be saved
    public $lost = '';                 // save()
    public $same = true;
    public $saves = 0;
    /** @var string[] */
    public $about = [];
    public $signingIn = false;          // somebody holds the lock a Sign In is recorded with

    protected function setUp(): void
    {
        $this->req = new MemoryDayOffRequestStore();
        $this->days = new MemorySubstituteDayStore();
    }

    /** The stores are put back when the work is not kept. lost: 'work' = the connection is lost before COMMIT; 'answer' = COMMIT was done and its answer lost. */
    private function save(): WholeSave
    {
        return new class($this) implements WholeSave {
            private $t;
            public function __construct($t) { $this->t = $t; }
            private static function copy(array $r): array { return array_map(static function ($o) { return clone $o; }, $r); }
            public function run(callable $work, ?callable $kept = null, ?object $on = null)
            {
                $this->t->saves++;
                $snap = [self::copy($this->t->req->rows), self::copy($this->t->days->rows), self::copy($this->t->ar)];
                $r = $work();
                $lost = $this->t->lost;
                if ($r === true && $lost === 'answer') { $this->t->same = false; return $kept !== null && $kept() ? true : self::FAILED; }
                if ($lost === 'work') { $this->t->same = false; $r = self::FAILED; }
                if ($r === true && $this->t->commitFails) $r = self::FAILED;
                if ($r !== true) [$this->t->req->rows, $this->t->days->rows, $this->t->ar] = $snap;
                return $r;
            }
            public function one(callable $write, ?callable $kept = null, ?object $on = null) { $r = $write(); return $r === false ? self::FAILED : $r; }
            public function about(string $entity, int $id): void { $this->t->about[] = $entity . '#' . $id; }
            public function connection(): ?object { $this->t->same = true; return null; }
            public function same(?object $on): bool { return $this->t->same; }
            public function lost(): bool { return !$this->t->same; }
            public function uncertain(): bool { return false; }
        };
    }

    private function clock(): Clock { return new class($this) implements Clock { private $t; public function __construct($t) { $this->t = $t; } public function now(): string { return $this->t->now; } }; }
    private function audit(): AuditLog { return new class implements AuditLog { public function record(string $a, string $e, int $id, string $d): void {} }; }

    private function ports(): DayOffPorts
    {
        return new class($this) implements DayOffPorts {
            private $t;
            public function __construct($t) { $this->t = $t; }
            public function enabled(): bool { return $this->t->on; }
            public function settings(): array { return $this->t->cfg; }
            public function today(): string { return substr($this->t->now, 0, 10); }
            public function time(): string { return substr($this->t->now, 11, 5); }
            public function person(int $e): ?object { return (object) ['id' => $e, 'wp_user_id' => $e * 10]; }
            public function dayFacts(array $ids, string $date): array { if ($date === $this->t->loseFactsOf) $this->t->same = false; $o = []; foreach ($ids as $i) $o[$i] = ($this->t->facts[$i] ?? []) + ['attendance' => true, 'from' => '', 'until' => '', 'working_day' => false, 'holiday' => false, 'rest_type' => false, 'leave' => '', 'overtime' => false, 'night_until' => '']; return array_filter($o, static function ($f) { return empty($f['gone']); }); }
            public function typeAllowed(string $type): bool { return $type === 'Office'; }
            public function inScope(int $e): bool { return $e !== 9; }
            public function withEmployeeLock(int $e, callable $fn, $busy) { $this->t->locks++; return $fn(); }
            public function withAttendanceLock(int $e, callable $fn, $busy) { if ($this->t->signingIn) return $busy; $this->t->locks++; return $fn(); }
            public function presence(int $e, string $d): ?array { return array_key_exists("$e|$d", $this->t->came) ? $this->t->came["$e|$d"] : ['in' => null, 'out' => null]; }
            public function markUsed(): bool { if ($this->t->unmarked) return false; $this->t->used++; return true; }
            public function workflowReady(): bool { return true; }
            public function startApproval(int $id, int $e, float $h): bool { if ($this->t->startFails) return false; $this->t->ar[$id] = (object) ['id' => 100 + $id, 'status' => $this->t->allSkipped ? 'APPROVED' : 'WAITING_FOR_LEVEL_1', 'hours' => $h]; return true; }
            public function findApproval(int $id): ?object { return isset($this->t->ar[$id]) ? clone $this->t->ar[$id] : null; }
            public function approver(int $a): int { return substr($this->t->ar[$a - 100]->status, -1) === '1' ? $this->t->approver : 77; }
            public function levelMoved(int $a, $posted): bool { return $posted !== null && (int) $posted === 999; }
            public function canAct(int $a, bool $o): bool { return $o || $this->t->actor === $this->approver($a); }
            private function move(int $a, string $d): string
            {
                if ($this->t->actError !== '') return $this->t->actError;
                $x = $this->t->ar[$a - 100];
                $n = (int) substr($x->status, -1);
                $x->status = $d === 'reject' ? 'REJECTED' : ($n >= $this->t->levels ? 'APPROVED' : 'WAITING_FOR_LEVEL_' . ($n + 1));
                return '';
            }
            public function act(int $a, string $d, string $n, $p, bool $o): string { return $this->move($a, $d); }
            public function actFor(int $a, int $u, string $n): string { return $this->move($a, 'approve'); }
            public function closeApproval(int $id, bool $c) { if (!isset($this->t->ar[$id])) return true; if (strpos($this->t->ar[$id]->status, 'WAITING') !== 0) return 'done'; $this->t->ar[$id]->status = $c ? 'CLOSED' : 'WITHDRAWN'; return true; }
            public function notify(string $e, object $r, array $d = []): void { $this->t->told[] = $e . (isset($d['why']) ? ':' . $d['why'] : ''); }
            public function personName(int $e): string { return 'P' . $e; }
            public function actorId(): int { return $this->t->actor; }
        };
    }

    private function requests(): DayOffRequestService { return new DayOffRequestService($this->req, $this->ports(), $this->save(), $this->audit(), $this->clock()); }
    private function settle(): DayOffSettleService { return new DayOffSettleService($this->req, $this->days, $this->ports(), $this->save(), $this->audit(), $this->clock()); }
    private function subs(): SubstituteDayService { return new SubstituteDayService($this->days, $this->ports(), $this->save(), $this->audit(), $this->clock()); }

    private const IN = ['date' => '2027-01-08', 'start' => '09:00', 'end' => '15:00', 'type' => 'Office', 'reason' => 'Stock'];

    private function ask(array $over = [], int $e = 7): array { return $this->requests()->ask((object) ['id' => $e], $e * 10, $over + self::IN); }

    private function approved(string $date = '2027-01-08', array $over = []): int
    {
        $r = $this->ask(['date' => $date] + $over);
        $this->assertSame('', $r['error']);
        $this->assertSame('approved', $this->requests()->decide($r['id'], 'approve', '', null, false));
        return $r['id'];
    }

    private function worked(string $date, ?string $in, ?string $out): bool
    {
        $this->came["7|$date"] = ['in' => $in ? "$date $in" : null, 'out' => $out ? "$date $out" : null];
        $this->now = "$date 20:00:00";
        return $this->settle()->settle(7, $date);
    }

    /* ---- asking */

    public function test_asked_keeps_what_was_promised_and_starts_the_engine(): void
    {
        $r = $this->ask();
        $row = $this->req->rows[$r['id']];
        $this->assertSame(['pending', 'employee', 'day', 240, 60, '7|2027-01-08'], [$row->status, $row->source, $row->reward, $row->min_minutes, $row->expire_days, $row->open_key]);
        $this->assertSame(6.0, $this->ar[$r['id']]->hours);
        $this->assertSame([['pending'], 1], [$this->told, $this->used]);
        $this->assertSame('live', $this->ask()['error']);
        $this->cfg['reward'] = 'money';
        $m = $this->ask(['date' => '2027-01-09', 'end' => '10:00']);
        $this->assertSame([0, 0, 'money'], [$this->req->rows[$m['id']]->min_minutes, $this->req->rows[$m['id']]->expire_days, $this->req->rows[$m['id']]->reward]);
    }

    public function test_no_level_asks_for_it_so_it_is_approved_at_once(): void
    {
        $this->allSkipped = true;
        $r = $this->ask();
        $this->assertSame(['', true], [$r['error'], $r['approved']]);
        $row = $this->req->rows[$r['id']];
        $this->assertSame(['approved', null, $this->now, '7|2027-01-08'], [$row->status, $row->decided_by, $row->decided_at, $row->open_key]);
        $this->assertSame(['approved'], $this->told, 'nobody is told that it waits for them');
        $this->assertTrue($this->worked('2027-01-08', '09:00:00', '15:00:00'));
        $this->assertCount(1, $this->days->rows);

        $this->setUp();
        $this->now = '2027-01-01 10:00:00';
        $this->requests()->askPeople(50, [7], ['date' => '2027-01-15'] + self::IN);
        $this->assertSame('approved', $this->requests()->answer(1, 7, true));
        $this->assertSame(['approved', null], [$this->req->rows[1]->status, $this->req->rows[1]->decided_by], 'no level, so nobody decided it');
    }

    public function test_approved_at_once_and_the_connection_is_lost(): void
    {
        $this->allSkipped = true;
        $this->lost = 'work';
        $this->assertSame(['save', []], [$this->ask()['error'], $this->req->rows]);
        $this->assertSame([], $this->told);
        $this->lost = 'answer';
        $r = $this->ask();
        $this->assertSame(['', 'approved'], [$r['error'], $this->req->rows[$r['id']]->status]);
    }

    public function test_refused_and_nothing_is_written(): void
    {
        $this->assertSame('type', $this->ask(['type' => 'Vacation'])['error']);
        $this->assertSame('employee', $this->requests()->ask(null, 5, self::IN)['error']);
        $this->on = false;
        $this->assertSame('access', $this->ask()['error']);
        $this->on = true;
        $this->startFails = true;
        $this->assertSame('approval', $this->ask()['error']);
        $this->startFails = false;
        $this->commitFails = true;
        $this->assertSame('save', $this->ask()['error']);
        $this->assertSame([], $this->req->rows);
        $this->assertSame([], $this->told);
    }

    public function test_not_accepted_before_the_site_knows_that_it_is_used(): void
    {
        $this->unmarked = true;
        $this->assertSame('save', $this->ask()['error']);
        $this->assertSame(['error' => 'save', 'sent' => [], 'refused' => []], $this->requests()->askPeople(50, [7], self::IN));
        $this->assertSame([[], [], 0], [$this->req->rows, $this->told, $this->saves]);
    }

    /* ---- the connection is lost on the way (WholeSave) */

    /** @return array<string,array{0:string}> */
    public static function ways(): array
    {
        $out = [];
        foreach (['ask', 'ask people', 'agree', 'decline', 'advance', 'approve', 'reject', 'withdraw', 'cancel', 'settle', 'extend', 'remove', 'checked', 'expire', 'remind'] as $w) $out[$w] = [$w];
        return $out;
    }

    /** The state before, and the act. */
    private function way(string $w): callable
    {
        $q = $this->requests();
        if ($w === 'ask') return function () { return $this->ask()['error']; };
        if ($w === 'ask people') return function () use ($q) { $r = $q->askPeople(50, [7], self::IN); return $r['error'] ?: ($r['refused'][7] ?? ''); };
        if (in_array($w, ['agree', 'decline'], true)) { $q->askPeople(50, [7], self::IN); return function () use ($q, $w) { return $q->answer(1, 7, $w === 'agree'); }; }
        if (in_array($w, ['advance', 'approve', 'reject', 'withdraw'], true)) {
            if ($w === 'advance') $this->levels = 2;
            $this->ask();
            return function () use ($q, $w) { return $w === 'withdraw' ? $q->withdraw(1, 7, 70) : $q->decide(1, $w === 'reject' ? 'reject' : 'approve', 'why', null, false); };
        }
        if ($w === 'cancel') { $this->approved(); return function () use ($q) { return $q->cancel(1, 'employee', ''); }; }
        if ($w === 'settle') { $this->approved(); $this->came['7|2027-01-08'] = ['in' => '2027-01-08 09:00:00', 'out' => '2027-01-08 15:00:00']; $this->now = '2027-01-08 20:00:00'; return function () { return $this->settle()->settle(7, '2027-01-08') ? '' : 'save'; }; }
        $this->have([$w === 'expire' ? '2026-12-20' : '2027-01-10']);
        $this->days->rows[1]->worked_date = '2026-10-01';
        if ($w === 'checked') $this->days->rows[1]->to_check = 'late';
        $s = $this->subs();
        return function () use ($w, $s) {
            switch ($w) {
                case 'extend': return $s->extend(1, '2027-02-01', 'x');
                case 'remove': return $s->remove(1, 'x');
                case 'checked': return $s->checked(1);
                case 'expire': return $s->expireDue() ? '' : 'save';
                default: return $s->remindDue() ? '' : 'save';
            }
        };
    }

    /** @dataProvider ways */
    #[\PHPUnit\Framework\Attributes\DataProvider('ways')]
    public function test_lost_on_the_way_nothing_is_kept_and_nobody_is_told(string $w): void
    {
        $act = $this->way($w);
        $before = serialize([$this->req->rows, $this->days->rows, $this->ar, $this->told]);
        $this->lost = 'work';
        $this->about = [];
        $this->assertSame('save', $act());
        $this->lost = '';
        $this->assertSame($before, serialize([$this->req->rows, $this->days->rows, $this->ar, $this->told]));
        $this->assertNotSame([], $this->about, 'a save nobody can be sure of is written down with its number');
        $this->assertNotSame('save', $act(), 'and it can be done again');
    }

    /** @dataProvider ways */
    #[\PHPUnit\Framework\Attributes\DataProvider('ways')]
    public function test_only_the_answer_lost_it_is_looked_for_and_found(string $w): void
    {
        $act = $this->way($w);
        $told = count($this->told);
        $this->lost = 'answer';
        $this->assertNotSame('save', $act());
        $this->assertGreaterThan($told, count($this->told) + (in_array($w, ['checked', 'withdraw'], true) ? 1 : 0), 'and who it concerns is told');
    }

    public function test_a_refusal_read_on_a_lost_connection_is_not_an_answer(): void
    {
        $q = $this->requests();
        $on = new \stdClass();   // from before the caller's reads
        $this->same = false;
        $this->assertSame('save', $q->decide(5, 'approve', '', null, false, $on));
        $this->assertSame('save', $q->cancel(5, 'employee', '', $on));
        $this->assertSame('save', $q->withdraw(5, 7, 70, $on));
        $this->assertSame('save', $q->answer(5, 7, true, $on));
        $this->assertSame('save', $q->ask(null, 5, self::IN, $on)['error']);
        $this->assertSame('save', $this->subs()->extend(5, '2027-02-01', 'x', $on));
    }

    /** Times changed while nothing could be written: the job finds the day again, and writes only when it differs. */
    public function test_the_job_looks_at_the_last_weeks_again(): void
    {
        $id = $this->approved();
        $this->worked('2027-01-08', '09:00:00', '15:00:00');
        $this->came['7|2027-01-08'] = ['in' => '2027-01-08 09:00:00', 'out' => '2027-01-08 10:00:00'];
        $this->now = '2027-01-10 04:05:00';
        $this->assertSame(0, $this->settle()->settleAgain($id), 'after it: looked at already');
        $this->assertSame('day', $this->req->rows[$id]->outcome);
        $this->same = false;
        $this->assertSame(0, $this->settle()->settleAgain(0), 'no more: the next day');
        $this->assertSame(['short', 'removed'], [$this->req->rows[$id]->outcome, $this->days->rows[1]->state]);
        $stamp = $this->req->rows[$id]->updated_at;
        $this->now = '2027-01-11 04:05:00';
        $this->settle()->settleAgain(0);
        $this->assertSame($stamp, $this->req->rows[$id]->updated_at);
        $this->came['7|2027-01-08']['out'] = '2027-01-08 15:00:00';
        $this->now = '2027-03-10 04:05:00';
        $this->settle()->settleAgain(0);
        $this->assertSame('short', $this->req->rows[$id]->outcome, 'too long ago');
    }

    public function test_the_second_look_is_300_days_at_a_time(): void
    {
        for ($i = 1; $i <= 301; $i++) $this->req->insert(['employee_id' => $i, 'work_date' => '2027-01-08', 'start_time' => '09:00', 'end_time' => '15:00', 'reward' => 'money', 'min_minutes' => 0, 'expire_days' => 0, 'status' => 'approved', 'source' => 'employee', 'requested_by' => 1, 'decision_note' => '', 'open_key' => "$i|x"]);
        foreach ($this->req->rows as $r) { $r->settled_at = 'x'; $r->outcome = 'no_show'; $r->worked_minutes = 0; }
        $this->now = '2027-01-10 04:05:00';
        $this->assertSame(300, $this->settle()->settleAgain(0));
        $this->assertSame(0, $this->settle()->settleAgain(300));
    }

    /** HR left a day as it is: the job does not ask again, nor take it back when its leave ends. */
    public function test_what_hr_accepted_stays(): void
    {
        $id = $this->approved();
        $this->worked('2027-01-08', '09:00:00', '15:00:00');
        $s = $this->subs();
        $s->holdForLeave(1, 7, ['2027-01-20']);
        $this->worked('2027-01-08', '09:00:00', '10:00:00');
        $this->assertSame(['held', 'hours'], [$this->days->rows[1]->state, $this->days->rows[1]->to_check]);
        $this->assertSame('', $s->checked(1));
        $told = $this->told;
        $this->now = '2027-01-10 04:05:00';
        $this->settle()->settleAgain(0);
        $this->assertSame('', $this->days->rows[1]->to_check);
        $s->giveBack(1);
        $this->settle()->settleAgain(0);
        $this->assertSame(['free', $told], [$this->days->rows[1]->state, $this->told]);
        $this->assertSame('', $s->extend(1, '2027-04-01', 'They came twice'));
        $this->settle()->settleAgain(0);
        $this->assertSame('free', $this->days->rows[1]->state);
        $this->worked('2027-01-08', '09:00:00', '09:30:00');
        $this->assertSame(['removed', 'short'], [$this->days->rows[1]->state, $this->req->rows[$id]->outcome], 'the times changed once more');
    }

    /** What one date could not read (the working days) is remembered for the next one: nothing more is closed in that hour. */
    public function test_the_job_stops_when_a_date_could_not_be_read(): void
    {
        $this->approved('2027-01-08');
        $this->approved('2027-01-09');
        $this->loseFactsOf = '2027-01-08';
        $this->facts[7] = ['working_day' => true];
        $this->assertSame(0, $this->requests()->closeStale());
        $this->assertSame(['approved', 'approved'], array_column($this->req->rows, 'status'));
        $this->loseFactsOf = '';
        $this->assertSame(2, $this->requests()->closeStale());
    }

    public function test_not_approved_before_the_site_knows_that_it_is_used(): void
    {
        $id = $this->ask()['id'];
        $this->unmarked = true;
        $this->assertSame('save', $this->requests()->decide($id, 'approve', '', null, false));
        $this->assertSame('rejected', $this->requests()->decide($id, 'reject', 'x', null, false));
    }

    /* ---- deciding */

    public function test_two_levels_then_approved_once(): void
    {
        $this->levels = 2;
        $id = $this->ask()['id'];
        $this->assertSame('advanced', $this->requests()->decide($id, 'approve', '', null, false));
        $this->assertSame('access', $this->requests()->decide($id, 'approve', '', null, false), 'the second level is somebody else\'s');
        $this->assertSame('moved', $this->requests()->decide($id, 'approve', '', 999, true));
        $this->assertSame('approved', $this->requests()->decide($id, 'approve', '', null, true));
        $this->assertSame('done', $this->requests()->decide($id, 'reject', 'x', null, true));
        $this->assertSame('approved', $this->req->rows[$id]->status);
    }

    public function test_rejected_frees_the_day(): void
    {
        $id = $this->ask()['id'];
        $this->assertSame('rejected', $this->requests()->decide($id, 'reject', 'Not needed', null, false));
        $this->assertSame(['rejected', null, 'Not needed'], [$this->req->rows[$id]->status, $this->req->rows[$id]->open_key, $this->req->rows[$id]->decision_note]);
        $this->assertSame('', $this->ask()['error']);
    }

    public function test_the_day_changed_before_the_decision(): void
    {
        $id = $this->ask()['id'];
        foreach ([[['working_day' => true], 'working_day'], [['leave' => 'pending'], 'leave'], [['overtime' => true], 'overtime']] as [$f, $no]) {
            $this->facts[7] = $f;
            $this->assertSame($no, $this->requests()->decide($id, 'approve', '', null, false));
        }
        $this->assertSame('pending', $this->req->rows[$id]->status);
        $this->assertSame('rejected', $this->requests()->decide($id, 'reject', 'x', null, false), 'it can still be rejected');
        $this->facts = [];
        $id = $this->ask()['id'];
        $this->now = '2027-01-08 15:00:00';
        $this->assertSame('over', $this->requests()->decide($id, 'approve', '', null, false));
    }

    public function test_an_engine_error_or_a_lost_commit_leaves_it_waiting(): void
    {
        $id = $this->ask()['id'];
        $this->actError = 'note';
        $this->assertSame('note', $this->requests()->decide($id, 'reject', '', null, false));
        $this->actError = '';
        $this->commitFails = true;
        $this->assertSame('save', $this->requests()->decide($id, 'approve', '', null, false));
        $this->assertSame(['pending', 'WAITING_FOR_LEVEL_1'], [$this->req->rows[$id]->status, $this->ar[$id]->status]);
    }

    /* ---- the manager asks */

    public function test_the_manager_asks_people(): void
    {
        $this->facts[8] = ['leave' => 'approved'];
        $r = $this->requests()->askPeople(50, [7, 7, 8, 9], self::IN);
        $this->assertSame([[1], [8 => 'leave', 9 => 'scope'], ''], [$r['sent'], $r['refused'], $r['error']]);
        $this->assertSame(['asked', 'manager', 50], [$this->req->rows[1]->status, $this->req->rows[1]->source, $this->req->rows[1]->requested_by]);
        $this->assertSame([], $this->ar, 'the approval starts with the answer');
        $this->assertSame('reason', $this->requests()->askPeople(50, [6], ['reason' => ''] + self::IN)['error']);
        $this->assertSame('nobody', $this->requests()->askPeople(50, [], self::IN)['error']);
        $this->assertSame('too_many', $this->requests()->askPeople(50, range(100, 400), self::IN)['error']);
        $this->cfg['manager_asks'] = 0;
        $this->assertSame('access', $this->requests()->askPeople(50, [6], self::IN)['error']);
    }

    public function test_agreed_counts_the_asking_managers_level(): void
    {
        $this->requests()->askPeople(50, [7], self::IN);
        $this->assertSame('access', $this->requests()->answer(1, 8, true));
        $this->assertSame('approved', $this->requests()->answer(1, 7, true));
        $this->assertSame(['approved', 50], [$this->req->rows[1]->status, $this->req->rows[1]->decided_by]);
        $this->assertSame('done', $this->requests()->answer(1, 7, false));
    }

    public function test_agreed_waits_for_a_level_of_somebody_else(): void
    {
        $this->levels = 2;
        $this->requests()->askPeople(50, [7], self::IN);
        $this->assertSame('', $this->requests()->answer(1, 7, true));
        $this->assertSame(['pending', 'WAITING_FOR_LEVEL_2'], [$this->req->rows[1]->status, $this->ar[1]->status]);
        $this->approver = 60;
        $this->levels = 1;
        $this->requests()->askPeople(50, [7], ['date' => '2027-01-09'] + self::IN);
        $this->assertSame('', $this->requests()->answer(2, 7, true), 'the manager who asked is not the approver: it is still decided');
        $this->assertSame('pending', $this->req->rows[2]->status);
    }

    public function test_declined_and_agreed_too_late(): void
    {
        $this->requests()->askPeople(50, [7], self::IN);
        $this->assertSame('', $this->requests()->answer(1, 7, false));
        $this->assertSame(['declined', null], [$this->req->rows[1]->status, $this->req->rows[1]->open_key]);
        $this->requests()->askPeople(50, [7], self::IN);
        $this->facts[7] = ['leave' => 'pending'];
        $this->assertSame('leave', $this->requests()->answer(2, 7, true));
        $this->facts = [];
        $this->now = '2027-01-08 15:00:00';
        $this->assertSame('over', $this->requests()->answer(2, 7, true));
        $this->assertSame('asked', $this->req->rows[2]->status);
    }

    /* ---- taken back, called off, closed */

    public function test_who_can_take_it_back(): void
    {
        $id = $this->ask()['id'];
        $this->assertSame('done', $this->requests()->withdraw($id, 8, 80));
        $this->assertSame('', $this->requests()->withdraw($id, 7, 70));
        $this->assertSame(['withdrawn', 'WITHDRAWN'], [$this->req->rows[$id]->status, $this->ar[$id]->status]);
        $this->requests()->askPeople(50, [7], self::IN);
        $this->assertSame('done', $this->requests()->withdraw(2, 7, 70), 'the employee answers it, and does not withdraw it');
        $this->assertSame('', $this->requests()->withdraw(2, 0, 50));
    }

    public function test_called_off_until_the_sign_in(): void
    {
        $id = $this->approved();
        $this->assertSame('done', $this->requests()->withdraw($id, 7, 70));
        $this->now = '2027-01-08 09:30:00';
        $this->came['7|2027-01-08'] = null;
        $this->assertSame('save', $this->requests()->cancel($id, 'employee', ''), 'the day could not be read');
        $this->came['7|2027-01-08'] = ['in' => '2027-01-08 09:05:00', 'out' => null];
        $this->assertSame('started', $this->requests()->cancel($id, 'employee', ''));
        unset($this->came['7|2027-01-08']);
        $this->assertSame('', $this->requests()->cancel($id, 'manager', 'Closed'));
        $this->assertSame(['cancelled', null], [$this->req->rows[$id]->status, $this->req->rows[$id]->open_key]);
        $this->assertSame('done', $this->requests()->cancel($id, 'manager', ''));
    }

    public function test_the_job_closes_what_cannot_happen(): void
    {
        $a = $this->ask()['id'];
        $this->requests()->askPeople(50, [8], self::IN);
        $b = $this->approved('2027-01-15');
        $this->assertSame(0, $this->requests()->closeStale());
        $this->now = '2027-01-08 23:50:00';
        $this->assertSame(0, $this->requests()->closeStale(), 'its own day is not over');
        $this->now = '2027-01-09 00:05:00';
        $this->assertSame(2, $this->requests()->closeStale());
        $this->assertSame(['closed', 'closed', 'approved'], [$this->req->rows[$a]->status, $this->req->rows[2]->status, $this->req->rows[$b]->status]);
        $this->facts[7] = ['leave' => 'pending'];
        $this->assertSame(0, $this->requests()->closeStale(), 'a leave that waits closes nothing');
        foreach ([[['working_day' => true], 'not_day_off'], [['leave' => 'approved'], 'leave'], [['until' => '2027-01-10'], 'inactive'], [['gone' => true], 'inactive']] as [$f, $why]) {
            $this->facts = [];
            $row = $this->req->rows[$b];
            $row->status = 'approved';
            $this->facts[7] = $f;
            $this->assertSame(1, $this->requests()->closeStale());
            $this->assertSame($why, $row->decision_note);
        }
    }

    public function test_a_day_already_started_is_not_closed(): void
    {
        $id = $this->approved();
        $this->now = '2027-01-08 10:00:00';
        $this->came['7|2027-01-08'] = ['in' => '2027-01-08 09:00:00', 'out' => null];
        $this->facts[7] = ['working_day' => true];
        $this->assertSame(0, $this->requests()->closeStale());
        $this->assertSame(0, $this->requests()->closeForLeave(7, '2027-01-07', '2027-01-09'));
        $this->assertSame(0, $this->requests()->closeAll());
        $this->assertSame('approved', $this->req->rows[$id]->status);
    }

    public function test_todays_day_is_closed_only_under_the_sign_in_lock(): void
    {
        $id = $this->approved();
        $this->now = '2027-01-08 09:00:00';
        $this->facts[7] = ['working_day' => true];
        $this->signingIn = true;
        $this->assertSame(0, $this->requests()->closeStale());
        $this->assertSame('approved', $this->req->rows[$id]->status);
        $this->signingIn = false;
        $this->assertSame(1, $this->requests()->closeStale());
    }

    public function test_leave_and_switching_off_close_the_live_ones(): void
    {
        $a = $this->approved();
        $b = $this->ask(['date' => '2027-01-09'])['id'];
        $c = $this->ask(['date' => '2027-01-15'])['id'];
        $this->assertSame(2, $this->requests()->closeForLeave(7, '2027-01-08', '2027-01-09'));
        $this->assertSame(['closed', 'closed', 'pending'], [$this->req->rows[$a]->status, $this->req->rows[$b]->status, $this->req->rows[$c]->status]);
        $this->on = false;
        $this->assertSame(1, $this->requests()->closeAll());
        $this->assertSame('CLOSED', $this->ar[$c]->status);
    }

    /* ---- what the day came to */

    public function test_a_worked_day_earns_one_day(): void
    {
        $id = $this->approved();
        $this->assertTrue($this->worked('2027-01-08', '09:00:00', null));
        $this->assertNull($this->req->rows[$id]->outcome);
        $this->assertTrue($this->worked('2027-01-08', '08:50:00', '13:00:00'));
        $this->assertSame(['day', 240], [$this->req->rows[$id]->outcome, $this->req->rows[$id]->worked_minutes]);
        $this->assertSame(['free', '2027-03-09', 240], [$this->days->rows[1]->state, $this->days->rows[1]->expires_on, $this->days->rows[1]->worked_minutes]);
        $n = count($this->told);
        $this->worked('2027-01-08', '08:50:00', '13:00:00');
        $this->assertSame([1, $n], [count($this->days->rows), count($this->told)], 'again: nothing new, nobody told twice');
        $this->worked('2027-01-08', '08:50:00', '14:00:00');
        $this->assertSame([300, 'free'], [$this->days->rows[1]->worked_minutes, $this->days->rows[1]->state]);
    }

    public function test_lower_then_higher_while_free(): void
    {
        $this->approved();
        $this->worked('2027-01-08', '09:00:00', '14:00:00');
        $this->worked('2027-01-08', '09:00:00', '12:59:00');
        $this->assertSame(['removed', 'lost'], [$this->days->rows[1]->state, $this->told[count($this->told) - 2] === 'lost' ? 'lost' : end($this->told)]);
        $this->worked('2027-01-08', '09:00:00', '13:00:00');
        $this->assertSame(['free', 'earned'], [$this->days->rows[1]->state, end($this->told)]);
        $this->assertCount(1, $this->days->rows);
    }

    /** @dataProvider promised */
    public function test_lower_when_it_is_promised_or_taken_goes_to_hr(string $state): void
    {
        $this->approved();
        $this->worked('2027-01-08', '09:00:00', '14:00:00');
        $this->days->rows[1]->state = $state;
        $this->worked('2027-01-08', '09:00:00', '10:00:00');
        $this->assertSame([$state, 'hours'], [$this->days->rows[1]->state, $this->days->rows[1]->to_check]);
        $n = count($this->told);
        $this->worked('2027-01-08', '09:00:00', '10:00:00');
        $this->assertCount($n, $this->told, 'HR is told once');
        $this->worked('2027-01-08', '09:00:00', '14:00:00');
        $this->assertSame([$state, ''], [$this->days->rows[1]->state, $this->days->rows[1]->to_check]);
    }

    public static function promised(): array { return ['held' => ['held'], 'used' => ['used']]; }

    public function test_one_hr_took_away_stays_away(): void
    {
        $this->approved();
        $this->worked('2027-01-08', '09:00:00', '14:00:00');
        $this->assertSame('', $this->subs()->remove(1, 'Mistake'));
        $this->worked('2027-01-08', '09:00:00', '14:30:00');
        $this->assertSame('removed', $this->days->rows[1]->state);
    }

    public function test_settled_long_after_its_last_day(): void
    {
        $this->approved();
        $this->came['7|2027-01-08'] = ['in' => '2027-01-08 09:00:00', 'out' => '2027-01-08 14:00:00'];
        $this->now = '2027-04-01 10:00:00';
        $this->settle()->settle(7, '2027-01-08');
        $this->assertSame(['expired', 'late', 'check:late'], [$this->days->rows[1]->state, $this->days->rows[1]->to_check, end($this->told)]);
    }

    public function test_money_writes_no_day(): void
    {
        $this->cfg['reward'] = 'money';
        $id = $this->approved('2027-01-08', ['end' => '10:00']);
        $this->worked('2027-01-08', '09:00:00', '10:00:00');
        $this->assertSame(['paid', []], [$this->req->rows[$id]->outcome, $this->days->rows]);
    }

    public function test_the_job_settles_days_that_are_over(): void
    {
        $a = $this->approved('2027-01-08');
        $b = $this->approved('2027-01-09');
        $c = $this->approved('2027-01-10');
        $this->came['7|2027-01-09'] = ['in' => '2027-01-09 09:00:00', 'out' => null];
        $this->came['7|2027-01-10'] = null;
        $this->now = '2027-01-10 08:00:00';
        $this->assertSame(2, $this->settle()->settleDue());
        $this->assertSame(['no_show', 'open'], [$this->req->rows[$a]->outcome, $this->req->rows[$b]->outcome]);
        $this->assertSame(0, $this->settle()->settleDue());
        $this->now = '2027-01-11 08:00:00';
        $this->assertSame(0, $this->settle()->settleDue(), 'a day that could not be read is tried again');
        $this->assertNull($this->req->rows[$c]->settled_at);
    }

    public function test_a_failed_write_keeps_both_as_they_were(): void
    {
        $id = $this->approved();
        $this->days->fail = true;
        $this->assertFalse($this->worked('2027-01-08', '09:00:00', '14:00:00'));
        $this->assertSame([null, []], [$this->req->rows[$id]->outcome, $this->days->rows]);
        $this->days->fail = false;
        $this->assertSame(0, $this->settle()->settleDue());
        $this->now = '2027-01-09 01:00:00';
        $this->assertSame(1, $this->settle()->settleDue());
        $this->assertSame('day', $this->req->rows[$id]->outcome);
    }

    /* ---- the earned days */

    /** @param string[] $ends */
    private function have(array $ends): void
    {
        foreach ($ends as $i => $to) $this->days->insert(['employee_id' => 7, 'request_id' => 500 + $i, 'worked_date' => '2026-12-04', 'worked_minutes' => 300, 'earned_at' => '', 'expires_on' => $to, 'state' => 'free', 'to_check' => '', 'updated_at' => '']);
    }

    private function states(): array { return array_map(static function ($r) { return $r->state; }, array_values($this->days->rows)); }

    public function test_a_leave_holds_uses_and_gives_back(): void
    {
        $this->have(['2027-02-10', '2027-01-20', '2027-01-25']);
        $s = $this->subs();
        $this->assertSame('none', $s->holdForLeave(1, 7, ['2027-01-11', '2027-01-12', '2027-01-13', '2027-01-14']));
        $this->assertSame('none', $s->holdForLeave(1, 8, ['2027-01-11']));
        $this->assertSame('none', $s->holdForLeave(1, 7, []));
        $this->assertSame(['free', 'free', 'free'], $this->states());
        $this->assertSame('', $s->holdForLeave(1, 7, ['2027-01-12', '2027-01-11']));
        $this->assertSame(['free', 'held', 'held'], $this->states());
        $this->assertSame('2027-01-11', $this->days->rows[2]->leave_date);
        $this->assertTrue($s->useForLeave(1));
        $this->assertSame(['free', 'used', 'used'], $this->states());
        $this->assertTrue($s->giveBack(1, '2027-01-12'), 'back a day early: only that day');
        $this->assertSame(['free', 'used', 'free'], $this->states());
        $this->assertSame([null, '2027-01-25'], [$this->days->rows[3]->leave_request_id, $this->days->rows[3]->expires_on]);
        $this->assertTrue($s->giveBack(1));
        $this->assertSame(['free', 'free', 'free'], $this->states());
    }

    public function test_given_back_after_its_last_day(): void
    {
        $this->have(['2027-01-05']);
        $this->subs()->holdForLeave(1, 7, ['2027-01-05']);
        $this->now = '2027-01-06 10:00:00';
        $this->assertSame(0, $this->subs()->expireDue(), 'held: it does not expire');
        $this->assertTrue($this->subs()->giveBack(1));
        $this->assertSame(['expired', 'late'], [$this->days->rows[1]->state, $this->days->rows[1]->to_check]);
        $this->assertSame('reason', $this->subs()->extend(1, '2027-02-01', ' '));
        $this->assertSame('date', $this->subs()->extend(1, '2027-01-05', 'x'));
        $this->assertSame('', $this->subs()->extend(1, '2027-02-01', 'Cancelled by us'));
        $this->assertSame(['free', '2027-02-01', ''], [$this->days->rows[1]->state, $this->days->rows[1]->expires_on, $this->days->rows[1]->to_check]);
    }

    /** Its hours fell under the minimum while a leave had it: refusing the leave gives nobody a day they did not earn, unless HR said to leave it. */
    public function test_one_not_earned_any_more_does_not_come_back(): void
    {
        $this->have(['2027-02-10', '2027-02-11']);
        $s = $this->subs();
        $s->holdForLeave(1, 7, ['2027-01-11', '2027-01-12']);
        $this->days->rows[1]->to_check = 'hours';
        $this->days->rows[2]->to_check = 'hours';
        $this->assertSame('', $s->checked(2));
        $this->assertTrue($s->giveBack(1));
        $this->assertSame(['removed', 'free'], $this->states());
        $this->assertSame('', $this->days->rows[1]->to_check);
    }

    public function test_only_the_days_that_became_holidays_go_back(): void
    {
        $this->have(['2027-02-10', '2027-02-11', '2027-02-12']);
        $s = $this->subs();
        $s->holdForLeave(1, 7, ['2027-01-11', '2027-01-12', '2027-01-13']);
        $s->useForLeave(1);
        $this->assertTrue($s->giveBackOn(1, ['2027-01-12']));
        $this->assertSame(['used', 'free', 'used'], $this->states());
    }

    /** A correction that could not be saved is not lost: the job takes it up again, though the day was settled before. */
    public function test_a_second_settling_that_fails_is_tried_again(): void
    {
        $id = $this->approved();
        $this->came['7|2027-01-08'] = ['in' => '2027-01-08 09:00:00', 'out' => null];
        $this->now = '2027-01-09 01:00:00';
        $this->settle()->settleDue();
        $this->assertSame('open', $this->req->rows[$id]->outcome);
        $this->came['7|2027-01-08']['out'] = '2027-01-08 15:00:00';
        $this->days->fail = true;
        $this->assertFalse($this->settle()->settle(7, '2027-01-08'));
        $this->assertNull($this->req->rows[$id]->settled_at);
        $this->days->fail = false;
        $this->assertSame(1, $this->settle()->settleDue());
        $this->assertSame(['day', 'free'], [$this->req->rows[$id]->outcome, $this->days->rows[1]->state]);
    }

    /** Asked for exactly the minimum: Sign In opens a little before, and the seconds take nothing away. */
    public function test_exactly_the_minimum_can_be_worked(): void
    {
        $id = $this->approved('2027-01-08', ['start' => '12:00', 'end' => '16:00']);
        $this->worked('2027-01-08', '12:00:41', '16:00:03');
        $this->assertSame(['day', 240], [$this->req->rows[$id]->outcome, $this->req->rows[$id]->worked_minutes]);
    }

    public function test_reminded_once_then_expired(): void
    {
        $this->have(['2027-01-15', '2027-01-16']);
        $this->assertSame(1, $this->subs()->remindDue());
        $this->assertSame(0, $this->subs()->remindDue());
        $this->now = '2027-01-15 23:00:00';
        $this->assertSame(0, $this->subs()->expireDue(), 'its last day is still good');
        $this->now = '2027-01-16 00:10:00';
        $this->assertSame(1, $this->subs()->expireDue());
        $this->assertSame(['ending', 'expired'], $this->told);
        $this->assertSame(['free' => 1, 'first' => '2027-01-16'], $this->subs()->count(7));
        $this->assertSame(['free' => 0, 'first' => ''], $this->subs()->count(8));
    }

    public function test_hr_cannot_touch_one_in_a_leave(): void
    {
        $this->have(['2027-02-10']);
        $this->subs()->holdForLeave(1, 7, ['2027-01-11']);
        $this->assertSame('done', $this->subs()->remove(1, 'x'));
        $this->assertSame('done', $this->subs()->extend(1, '2027-03-01', 'x'));
        $this->assertSame('done', $this->subs()->checked(1));
        $this->days->rows[1]->to_check = 'hours';
        $this->assertSame('', $this->subs()->checked(1));
        $this->days->fail = true;
        $this->assertSame('save', $this->subs()->holdForLeave(2, 7, ['2027-01-12']));
        $this->assertFalse($this->subs()->useForLeave(1));
        $this->assertFalse($this->subs()->giveBack(1));
    }
}
