<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use WorkforceOne\Platform\AuditLog;
use WorkforceOne\Platform\SaveBroken;
use WorkforceOne\Polls\Data\PollQuery;
use WorkforceOne\Polls\PollPorts;
use WorkforceOne\Polls\PollService;
use WorkforceOne\Tests\Fakes\MemoryPollStore;
use WorkforceOne\Tests\Fakes\MemoryWholeSave;

require_once __DIR__ . '/Fakes/MemoryPollStore.php';
require_once __DIR__ . '/Fakes/MemoryWholeSave.php';

/** Saving a poll, its moves, votes and files (3.31.238, docs/tasks/polls-hardening.md). On a real database, with two people at once and lost connections: tests/e2e_polls_hardening.py, tests/e2e_polls_atomic.py. */
final class PollServiceTest extends TestCase
{
    /** @var MemoryPollStore */ private $store;
    /** @var MemoryWholeSave */ private $save;
    /** @var object */ private $ports;
    /** @var PollService */ private $polls;

    protected function setUp(): void
    {
        $this->store = new MemoryPollStore();
        $this->save = new MemoryWholeSave();
        $this->ports = new class implements PollPorts, AuditLog {
            public $log = []; public $now = '2027-01-02 12:00:00'; public $ready = true; public $people = [11 => [1, 'Emp One', 7], 12 => [2, 'Ola Ops', 7], 13 => [3, 'Sam Sales', 8]]; public $departments = [7, 8];
            public function now(): string { return $this->now; }
            public function actorId(): int { return 1; }
            public function schemaReady(): bool { return $this->ready; }
            public function employee(int $u): ?object { return isset($this->people[$u]) ? (object) array_combine(['id', 'name', 'department_id'], $this->people[$u]) : null; }
            public function departmentActive(int $id): bool { return in_array($id, $this->departments, true); }
            public function audience(int $d): array { $r = []; foreach ($this->people as $u => $x) if (!$d || $x[2] === $d) $r[] = [$x[0], $u]; return $r; }
            public function record(string $a, string $e, int $id, string $d): void { $this->log[] = [$a, $id, $d]; }
        };
        $store = $this->store;
        $query = $this->createMock(PollQuery::class);
        $query->method('voters')->willReturnCallback(static function (int $poll) use ($store) {
            $names = [1 => 'Emp One', 2 => 'Ola Ops'];
            return array_values(array_map(static function ($v) use ($names) { return (object) ['option_id' => $v['choice'], 'name' => $names[$v['employee']] ?? null, 'domain_name' => 'd' . $v['employee'], 'voted_at' => $v['at']]; },
                array_filter($store->votes, static function ($v) use ($poll) { return $v['poll'] === $poll; })));
        });
        $this->polls = new PollService($this->store, $query, $this->save, $this->ports, $this->ports);
    }

    /** @param array<string,mixed> $over @return array<string,mixed> */
    private function form(array $over = []): array
    {
        return $over + ['question' => 'Q?', 'description' => '', 'choices' => ['A', 'B'], 'starts_at' => null, 'ends_at' => null, 'department' => 0, 'results_visibility' => 'after_vote', 'allow_change' => false,
            'show_homepage' => true, 'anonymous' => true, 'admin_results' => 'always', 'min_votes' => 0, 'notify' => false, 'publish' => true];
    }

    private function choice(int $poll, string $text): int { return (int) array_search($text, $this->store->choices($poll), true); }

    public function test_a_new_poll(): void
    {
        $r = $this->polls->save(0, $this->form(['department' => 7, 'notify' => true]), null);
        $p = $this->store->polls[$r['id']];
        $this->assertSame(['', 'active', 7, 1, 0, 1], [$r['error'], $p['status'], $p['audience_department_id'], $p['notify'], $p['names_withheld'], $p['created_by']]);
        $this->assertSame(['A', 'B'], array_values($this->store->choices($r['id'])));
        $this->assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $p['rev']);
        $this->assertSame([['poll_saved', $r['id'], 'Created employee poll: Q?']], $this->ports->log);
        $this->assertSame(['poll', $r['id']], $this->save->about);
        $this->assertSame('inactive', $this->store->polls[$this->polls->save(0, $this->form(['publish' => false]), null)['id']]['status']);
    }

    public function test_a_refused_write_is_never_an_answer_of_done(): void
    {
        foreach (['addPoll', 'addChoice'] as $w) {
            $this->store->refuse = [$w];
            $this->assertSame('save', $this->polls->save(0, $this->form(), null)['error'], $w);
            $this->assertSame('rollback', end($this->save->log), $w);
        }
        $this->store->refuse = [];
        $id = $this->store->poll([], ['A', 'B', 'C']);
        foreach (['savePoll', 'addChoice', 'dropChoices'] as $w) {
            $this->store->refuse = [$w];
            $this->assertSame('save', $this->polls->save($id, $this->form(['choices' => ['A', 'X', 'C']]), 'r0')['error'], $w);
            $this->assertSame('rollback', end($this->save->log), $w);
            $this->store->polls[$id]['rev'] = 'r0';
        }
        $this->store->refuse = ['addVote'];
        $this->assertSame('save', $this->polls->vote($id, 11, $this->choice($id, 'A')));
        $this->store->refuse = ['stopPeople'];
        $this->assertSame('save', $this->polls->move($id, 'close', 'r0'));
        $this->assertSame([], $this->ports->log);
    }

    public function test_a_read_that_failed_stops_the_save(): void
    {
        $id = $this->store->poll();
        $this->store->broken = true;
        $this->expectException(SaveBroken::class);   // WholeSave::run() takes everything back and answers "save"
        $this->polls->vote($id, 11, $this->choice($id, 'A'));
    }

    public function test_choices_keep_their_ids_and_the_form_its_moment(): void
    {
        $id = $this->store->poll([], ['A', 'B', 'C']);
        $before = $this->store->choices($id);
        $this->assertSame('', $this->polls->save($id, $this->form(['choices' => ['C', 'A', 'New']]), 'r0')['error']);
        $now = $this->store->choices($id);
        $this->assertSame(['C', 'A', 'New'], array_values($now));
        foreach (['A', 'C'] as $t) $this->assertSame(array_search($t, $before, true), array_search($t, $now, true));
        foreach (['r0', null, ''] as $old) $this->assertSame('changed', $this->polls->save($id, $this->form(['choices' => ['C', 'A', 'New'], 'question' => 'Other?']), $old)['error']);
        $this->assertSame('gone', $this->polls->save(999, $this->form(), 'r0')['error']);
    }

    public function test_after_a_vote_only_the_rest_can_change(): void
    {
        $id = $this->store->poll(['audience_department_id' => 7, 'min_votes' => 5]);
        $this->assertSame('', $this->polls->vote($id, 11, $this->choice($id, 'B')));
        $same = ['department' => 7, 'min_votes' => 5];
        foreach (['content_locked' => ['question' => 'Other?'], 'choices_locked' => ['choices' => ['A', 'C']], 'mode_locked' => ['anonymous' => false, 'min_votes' => 0], 'start_locked' => ['starts_at' => '2027-02-01 00:00:00'], 'privacy_locked' => ['min_votes' => 0]] as $code => $change) {
            $this->assertSame($code, $this->polls->save($id, $this->form($change + $same), 'r0')['error']);
        }
        $this->assertSame('content_locked', $this->polls->save($id, $this->form(['department' => 0] + $same), 'r0')['error']);
        $r = $this->polls->save($id, $this->form(['ends_at' => '2027-03-01 00:00:00', 'results_visibility' => 'admins', 'min_votes' => 6] + $same), 'r0');
        $this->assertSame(['', '2027-03-01 00:00:00', 'admins', 6, 1, 7], [$r['error'], $this->store->polls[$id]['ends_at'], $this->store->polls[$id]['results_visibility'], $this->store->polls[$id]['min_votes'], $this->store->polls[$id]['anonymous'], $this->store->polls[$id]['audience_department_id']]);
    }

    public function test_what_a_form_does_not_send_stays(): void
    {
        $id = $this->store->poll(['description' => 'Words', 'audience_department_id' => 8]);
        $this->assertSame('', $this->polls->save($id, $this->form(['question' => null, 'description' => null, 'choices' => null, 'department' => null]), 'r0')['error']);
        $this->assertSame(['Q?', 'Words', 8, ['A', 'B']], [$this->store->polls[$id]['question'], $this->store->polls[$id]['description'], $this->store->polls[$id]['audience_department_id'], array_values($this->store->choices($id))]);
    }

    public function test_a_poll_closed_by_its_date_is_opened_only_by_reopen(): void
    {
        $id = $this->store->poll(['ends_at' => '2027-01-01 10:00:00']);
        $this->assertSame('reopen_end', $this->polls->move($id, 'reopen', 'r0'));
        $this->assertSame('', $this->polls->save($id, $this->form(['ends_at' => '2027-02-01 00:00:00']), 'r0')['error']);
        $p = $this->store->polls[$id];
        $this->assertSame(['closed', '2027-01-01 10:00:00', '2027-02-01 00:00:00'], [$p['status'], $p['closed_at'], $p['ends_at']]);
        $this->assertSame('closed', $this->polls->vote($id, 11, $this->choice($id, 'A')));
        $this->assertSame('', $this->polls->move($id, 'reopen', $p['rev']));
        $this->assertSame('', $this->polls->vote($id, 11, $this->choice($id, 'A')));
    }

    public function test_moves(): void
    {
        $id = $this->store->poll();
        $this->store->votes[] = ['poll' => $id, 'choice' => 1, 'employee' => 1, 'user' => 11, 'at' => 'x'];
        $go = function (string $what) use ($id) { return $this->polls->move($id, $what, $this->store->polls[$id]['rev']); };
        $this->assertSame(['move', 'move', 'move'], [$go('restore'), $go('reopen'), $go('publish')]);
        $this->assertSame(['', 'archived', 0], [$go('archive'), $this->store->polls[$id]['status'], $this->store->polls[$id]['show_homepage']]);
        $this->assertSame('changed', $this->polls->move($id, 'hide', 'r0'));
        $this->assertSame(['move', 'move', 'move'], [$go('hide'), $go('publish'), $go('reopen')]);
        $this->assertSame('move', $this->polls->homepage($id, true, $this->store->polls[$id]['rev']));
        $this->assertSame(['', 'closed'], [$go('restore'), $this->store->polls[$id]['status']]);
        $this->assertSame(['', 'inactive', '', 'closed'], [$go('hide'), $this->store->polls[$id]['status'], $go('publish'), $this->store->polls[$id]['status']]);   // hiding does not forget that it was closed
        $this->assertSame(['', 'active', null], [$go('reopen'), $this->store->polls[$id]['status'], $this->store->polls[$id]['closed_at']]);
        $this->assertCount(1, $this->store->votes);
        $this->assertSame(['poll_archived', 'poll_restored', 'poll_hidden', 'poll_published', 'poll_reopened'], array_column($this->ports->log, 0));
    }

    public function test_voting(): void
    {
        $id = $this->store->poll(['audience_department_id' => 7, 'anonymous' => 0]);
        [$a, $b] = [$this->choice($id, 'A'), $this->choice($id, 'B')];
        $this->assertSame(['not_for_you', 'not_for_you', 'choice', 'closed'], [$this->polls->vote($id, 13, $a), $this->polls->vote($id, 99, $a), $this->polls->vote($id, 11, 12345), $this->polls->vote(999, 11, $a)]);
        $this->assertSame(['', 'already'], [$this->polls->vote($id, 11, $a), $this->polls->vote($id, 11, $b)]);
        $this->store->polls[$id]['allow_change'] = 1;
        $this->assertSame(['', '', $b], [$this->polls->vote($id, 11, $a), $this->polls->vote($id, 11, $b), $this->store->choiceOf($id, 1)]);
        $this->assertSame(['poll_vote', 'poll_vote_changed'], array_column($this->ports->log, 0));
        // Moved to another department, with the form still open.
        $this->ports->people[11][2] = 8;
        $this->assertSame('not_for_you', $this->polls->vote($id, 11, $a));
        $this->assertSame(1, $this->store->votes($id));
    }

    public function test_the_log_does_not_name_who_votes_in_an_anonymous_poll(): void
    {
        $id = $this->store->poll();
        $old = $this->store->poll(['anonymous' => 0, 'names_withheld' => 1]);
        $this->assertSame(['', ''], [$this->polls->vote($id, 11, $this->choice($id, 'A')), $this->polls->vote($old, 11, $this->choice($old, 'A'))]);
        $this->assertSame([], $this->ports->log);
        // Nor a COMMIT nobody can be sure of: what is being saved is not said.
        $this->assertNull($this->save->about);
        // And no file of it ever has names, also when an older version lets somebody untick Anonymous.
        $this->store->polls[$id]['anonymous'] = 0;
        $this->assertSame([1, null], [$this->store->polls[$id]['names_withheld'], $this->polls->file($id)['people']]);
    }

    public function test_a_file(): void
    {
        $id = $this->store->poll(['anonymous' => 0]);
        [$a, $b] = [$this->choice($id, 'A'), $this->choice($id, 'B')];
        foreach ([[1, $a], [2, $b], [9, $b], [8, 777]] as [$e, $c]) $this->store->votes[] = ['poll' => $id, 'choice' => $c, 'employee' => $e, 'user' => 0, 'at' => '2027-01-01 00:00:00'];
        $f = $this->polls->file($id);
        $this->assertSame([['A', 1, 25], ['B', 2, 50], ['(a choice that is no longer there)', 1, 25]], $f['rows']);
        $this->assertSame(['Emp One', 'Ola Ops', '(no longer in the list of employees)', '(no longer in the list of employees)'], array_column($f['people'], 0));
        $this->assertSame('(a choice that is no longer there)', $f['people'][3][2]);
        $this->store->polls[$id]['names_withheld'] = 1;
        $this->assertNull($this->polls->file($id)['people']);
        $this->store->polls[$id]['names_withheld'] = null;
        $this->assertNull($this->polls->file($id)['people']);
        $this->store->polls[$id] = ['anonymous' => 1, 'min_votes' => 5] + $this->store->polls[$id];
        $this->assertSame('held', $this->polls->file($id)['error']);
        $this->store->polls[$id] = ['min_votes' => 0, 'admin_results' => 'after_close'] + $this->store->polls[$id];
        $this->assertSame('held', $this->polls->file($id)['error']);
        $this->store->polls[$id]['status'] = 'closed';
        $f = $this->polls->file($id);
        $this->assertSame(['', null, 4], [$f['error'], $f['people'], array_sum(array_column($f['rows'], 1))]);
    }

    public function test_an_audience_that_changes_is_told_anew_and_nobody_twice(): void
    {
        $id = $this->store->poll(['notify' => 1, 'notified_at' => '2027-01-01 00:00:00']);
        $this->store->people = [91 => ['id' => 91, 'poll_id' => $id, 'employee_id' => 1, 'user_id' => 11, 'state' => 'sent', 'tries' => 0, 'next_at' => '', 'push_url' => null], 92 => ['id' => 92, 'poll_id' => $id, 'employee_id' => 2, 'user_id' => 12, 'state' => 'wait', 'tries' => 0, 'next_at' => '', 'push_url' => null]];
        $this->assertSame('', $this->polls->save($id, $this->form(['department' => 7]), 'r0')['error']);
        $this->assertSame([null, [91]], [$this->store->polls[$id]['notified_at'], array_keys($this->store->people)]);
        // Announced by a version that wrote down nobody: the people it was for then have heard, and the others are told.
        $id = $this->store->poll(['notified_at' => '2026-12-01 00:00:00', 'audience_department_id' => 7]);
        $this->assertSame('', $this->polls->save($id, $this->form(['department' => 0]), 'r0')['error']);
        $this->assertSame([null, 1], [$this->store->polls[$id]['notified_at'], $this->store->polls[$id]['notify']]);
        $this->assertSame([1 => 'sent', 2 => 'sent'], array_column(array_filter($this->store->people, static function ($p) use ($id) { return $p['poll_id'] === $id; }), 'state', 'employee_id'));
    }

    public function test_nothing_is_written_while_the_database_is_older_than_the_code(): void
    {
        $this->ports->ready = false;
        $id = $this->store->poll();
        $this->assertSame(['update', 'update', 'update'], [$this->polls->save(0, $this->form(), null)['error'], $this->polls->move($id, 'close', 'r0'), $this->polls->vote($id, 11, 1)]);
        $this->assertSame([], $this->save->log);
    }
}
