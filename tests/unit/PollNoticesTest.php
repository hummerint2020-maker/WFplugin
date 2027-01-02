<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use WorkforceOne\Polls\PollNoticePorts;
use WorkforceOne\Polls\PollNotices;
use WorkforceOne\Tests\Fakes\MemoryPollStore;
use WorkforceOne\Tests\Fakes\MemoryWholeSave;

require_once __DIR__ . '/Fakes/MemoryPollStore.php';
require_once __DIR__ . '/Fakes/MemoryWholeSave.php';

/** Telling people that a poll is open (3.31.238, docs/tasks/polls-hardening.md §4). */
final class PollNoticesTest extends TestCase
{
    /** @var MemoryPollStore */ private $store;
    /** @var MemoryWholeSave */ private $save;
    /** @var object */ private $ports;
    /** @var PollNotices */ private $notices;

    protected function setUp(): void
    {
        $this->store = new MemoryPollStore();
        $this->save = new MemoryWholeSave();
        $this->ports = new class implements PollNoticePorts {
            public $now = '2027-01-02 12:00:00'; public $people = []; public $told = []; public $pushed = []; public $fail = []; public $deaf = []; public $mute = []; public $off = false; public $out = [];
            public function now(): string { return $this->now; }
            public function after(int $m): string { return gmdate('Y-m-d H:i:s', strtotime($this->now . ' UTC') + 60 * $m); }
            public function audience(int $d): array { $r = []; foreach ($this->people as $e => $x) if (!$d || $x[1] === $d) $r[] = [$e, $x[0]]; return $r; }
            public function here(array $ids): array { $r = []; foreach ($ids as $i) if (isset($this->people[$i])) $r[$i] = (object) ['wp_user_id' => $this->people[$i][0], 'department_id' => $this->people[$i][1]]; return $r; }
            public function begin(): void { $this->out[] = 'begin'; }
            public function tell(int $u, object $p) { if ($this->off) return false; if (in_array($u, $this->fail, true)) return null; $this->told[] = $u; return 'url' . $u; }
            public function kept(): void { $this->out[] = 'kept'; }
            public function dropped(): void { $this->out[] = 'dropped'; }
            public function push(object $p, array $urls): array { $this->pushed[] = $urls; return array_map(function ($u) { return in_array($u, $this->mute, true) ? null : !in_array($u, $this->deaf, true); }, array_combine(array_keys($urls), array_keys($urls))); }
        };
        foreach ([1, 2, 3] as $e) $this->ports->people[$e] = [10 + $e, $e === 3 ? 8 : 7];
        $this->notices = new PollNotices($this->store, $this->save, $this->ports);
    }

    private function states(): array { return array_column($this->store->people, 'state', 'employee_id'); }

    public function test_when_it_opens_and_once(): void
    {
        $id = $this->store->poll(['notify' => 1, 'starts_at' => '2027-01-02 13:00:00', 'audience_department_id' => 7]);
        $this->assertTrue($this->notices->fill());
        $this->assertSame([[], 0], [$this->store->people, $this->notices->tell()]);
        $this->ports->now = '2027-01-02 13:00:00';
        $this->assertTrue($this->notices->fill() && $this->notices->fill());
        $this->assertSame([1 => 'wait', 2 => 'wait'], $this->states());
        $this->assertSame([2, 0, [11, 12]], [$this->notices->tell(), $this->notices->tell(), $this->ports->told]);
        $this->assertSame([2, 0, [[11 => 'url11', 12 => 'url12']]], [$this->notices->push(), $this->notices->push(), $this->ports->pushed]);
        $this->assertSame([1 => 'sent', 2 => 'sent'], $this->states());
        $this->assertSame('2027-01-02 13:00:00', $this->store->polls[$id]['notified_at']);
    }

    public function test_batches(): void
    {
        for ($e = 4; $e <= 120; $e++) $this->ports->people[$e] = [10 + $e, 8];
        $this->store->poll(['notify' => 1]);
        $this->notices->fill();
        $this->assertSame([50, 50, 20, 0], [$this->notices->tell(), $this->notices->tell(), $this->notices->tell(), $this->notices->tell()]);
        $this->assertCount(120, array_unique($this->ports->told));
        $this->assertSame([50, 50, 20, 0], [$this->notices->push(), $this->notices->push(), $this->notices->push(), $this->notices->push()]);
    }

    public function test_who_is_passed_over(): void
    {
        $id = $this->store->poll(['notify' => 1, 'audience_department_id' => 7]);
        $this->ports->people[4] = [14, 7];
        $this->ports->people[5] = [15, 7];
        $this->notices->fill();
        unset($this->ports->people[1]);              // left
        $this->ports->people[2][1] = 8;              // moved
        $this->store->votes[] = ['poll' => $id, 'choice' => 1, 'employee' => 4, 'user' => 14, 'at' => ''];
        $this->notices->tell();
        $this->assertSame([[15], [1 => 'skipped', 2 => 'skipped', 4 => 'skipped', 5 => 'push']], [$this->ports->told, $this->states()]);
        $this->ports->people[5][1] = 8;              // moved between the notification and the push
        $this->notices->push();
        $this->assertSame([[], 'skipped'], [$this->ports->pushed, $this->states()[5]]);
    }

    public function test_switched_off(): void
    {
        $this->store->poll(['notify' => 1]);
        $this->ports->off = true;
        $this->notices->fill();
        $this->notices->tell();
        $this->assertSame([[], [1 => 'skipped', 2 => 'skipped', 3 => 'skipped']], [$this->ports->told, $this->states()]);
    }

    public function test_nobody_after_it_closed_and_the_rest_when_it_opens_again(): void
    {
        $id = $this->store->poll(['notify' => 1]);
        $this->notices->fill();
        $this->store->polls[$id]['status'] = 'closed';
        $this->assertSame(3, $this->notices->tell());
        $this->assertSame([[], ['stopped', 'stopped', 'stopped']], [$this->ports->told, array_values($this->states())]);
        $this->store->polls[$id]['status'] = 'active';
        $this->store->waitAgain($id, $this->ports->now);
        $this->notices->tell();
        $this->assertSame([11, 12, 13], $this->ports->told);
        $this->store->polls[$id]['ends_at'] = '2027-01-02 11:00:00';
        $this->notices->push();
        $this->assertSame([[], ['stopped', 'stopped', 'stopped']], [$this->ports->pushed, array_values($this->states())]);
    }

    public function test_a_notification_that_fails_is_tried_five_times(): void
    {
        $this->store->poll(['notify' => 1]);
        $this->ports->fail = [12];
        $this->notices->fill();
        foreach (['12:00:00', '12:05:00', '12:20:00', '13:20:00'] as $i => $at) {
            $this->ports->now = '2027-01-02 ' . $at;
            $this->assertSame($i ? 1 : 3, $this->notices->tell(), $at);
            $this->assertSame([0, 'wait'], [$this->notices->tell(), $this->states()[2]], $at);
        }
        $this->ports->now = '2027-01-02 17:20:00';
        $this->notices->tell();
        $this->assertSame('failed', $this->states()[2]);
        $this->assertSame([11, 13], $this->ports->told);
    }

    public function test_a_push_that_no_device_took_is_tried_again_and_one_that_stopped_midway_is_not(): void
    {
        $this->store->poll(['notify' => 1]);
        $this->notices->fill();
        $this->notices->tell();
        $this->ports->deaf = [12];
        $this->ports->mute = [13];   // sent, and no answer came: not sent again
        $this->notices->push();
        $this->assertSame([1 => 'sent', 2 => 'push', 3 => 'unsure'], $this->states());
        $this->assertSame(0, $this->notices->push());
        $this->ports->now = '2027-01-02 12:05:00';
        $this->ports->deaf = [];
        $this->notices->push();
        $this->assertSame(['sent', [12 => 'url12']], [$this->states()[2], end($this->ports->pushed)]);
        $i = array_keys($this->store->people)[0];
        $this->store->people[$i] = ['state' => 'pushing', 'next_at' => '2027-01-02 12:15:00'] + $this->store->people[$i];
        $this->ports->now = '2027-01-02 12:15:00';
        $this->assertSame([0, 'unsure'], [$this->notices->push(), $this->states()[1]]);
    }

    public function test_a_batch_that_was_not_saved_sends_nothing(): void
    {
        $this->store->poll(['notify' => 1]);
        $this->notices->fill();
        $this->store->refuse = ['markPerson'];
        $this->assertNull($this->notices->tell());
        $this->assertSame('dropped', end($this->ports->out));
        $this->assertSame(0, $this->notices->tell());   // the next poll's turn: this one waits for the next run
        $this->store->refuse = [];
        $next = new PollNotices($this->store, $this->save, $this->ports);
        $next->tell();
        $this->store->refuse = ['markPerson'];
        $this->assertNull($next->push());
        $this->assertSame([], $this->ports->pushed);
        $this->store->refuse = [];
        $this->store->broken = true;
        $this->assertSame([false, null], [$this->notices->fill(), $this->notices->tell()]);
    }

    public function test_a_poll_that_cannot_be_saved_does_not_keep_the_others_waiting(): void
    {
        $one = $this->store->poll(['notify' => 1]);
        $two = $this->store->poll(['notify' => 1]);
        $this->notices->fill();
        $this->store->refuse = ['markPerson'];
        $this->assertNull($this->notices->tell());
        $this->store->refuse = [];
        $this->assertSame([3, 0], [$this->notices->tell(), $this->notices->tell()]);
        $states = []; foreach ($this->store->people as $p) $states[$p['poll_id']][$p['state']] = true;
        $this->assertSame([$one => ['wait' => true], $two => ['push' => true]], $states);
    }
}
