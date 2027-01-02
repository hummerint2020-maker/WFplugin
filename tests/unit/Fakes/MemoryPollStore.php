<?php
namespace WorkforceOne\Tests\Fakes;

use WorkforceOne\Platform\SaveBroken;
use WorkforceOne\Polls\Data\PollStore;

/** The polls' tables in memory. $refuse: the writes the database does not take, by name; $broken: the next read fails. */
final class MemoryPollStore implements PollStore
{
    /** @var array<int,array<string,mixed>> */ public $polls = [];
    /** @var array<int,array{poll:int,text:string,place:int}> */ public $options = [];
    /** @var array<int,array{poll:int,choice:int,employee:int,user:int,at:string}> */ public $votes = [];
    /** @var array<int,array<string,mixed>> */ public $people = [];
    /** @var list<string> */ public $refuse = [];
    /** @var bool */ public $broken = false;
    /** @var list<string> what was asked, in order */ public $asked = [];
    /** @var int */ private $next = 0;

    /** @param array<string,mixed> $row @param list<string> $choices @return int */
    public function poll(array $row = [], array $choices = ['A', 'B']): int
    {
        $id = ++$this->next;
        $this->polls[$id] = $row + ['id' => $id, 'question' => 'Q?', 'description' => '', 'status' => 'active', 'show_homepage' => 1, 'starts_at' => null, 'ends_at' => null, 'audience_department_id' => null, 'results_visibility' => 'after_vote',
            'allow_change' => 0, 'anonymous' => 1, 'notified_at' => null, 'rev' => 'r0', 'closed_at' => null, 'notify' => 0, 'admin_results' => 'always', 'min_votes' => 0, 'names_withheld' => 0, 'unseen' => 0];
        foreach ($choices as $i => $c) $this->options[++$this->next] = ['poll' => $id, 'text' => $c, 'place' => $i];
        return $id;
    }

    private function no(string $what): bool { $this->asked[] = $what; return in_array($what, $this->refuse, true); }

    public function sure(): void { if ($this->broken) throw new SaveBroken(false, false); }
    public function lock(int $id): ?object { $this->asked[] = 'lock'; $this->sure(); return isset($this->polls[$id]) ? (object) $this->polls[$id] : null; }

    public function choices(int $poll): array
    {
        $r = array_filter($this->options, static function ($o) use ($poll) { return $o['poll'] === $poll; });
        uasort($r, static function ($a, $b) { return $a['place'] <=> $b['place']; });
        return array_map(static function ($o) { return $o['text']; }, $r);
    }

    public function votes(int $poll): int { return count(array_filter($this->votes, static function ($v) use ($poll) { return $v['poll'] === $poll; })); }
    public function choiceOf(int $poll, int $employee): int { foreach ($this->votes as $v) if ($v['poll'] === $poll && $v['employee'] === $employee) return $v['choice']; return 0; }
    public function hasRev(int $poll, string $rev): bool { return ($this->polls[$poll]['rev'] ?? null) === $rev; }
    public function hasVote(int $poll, int $employee, int $choice, string $at): bool { return $this->choiceOf($poll, $employee) === $choice; }
    public function wasTold(int $poll): bool { return !empty($this->polls[$poll]['notified_at']); }

    public function addPoll(array $row): int { return $this->no('addPoll') ? 0 : $this->poll($row, []); }
    public function savePoll(int $id, array $set): bool { if ($this->no('savePoll')) return false; $this->polls[$id] = $set + $this->polls[$id]; return true; }
    public function addChoice(int $poll, string $text, int $place): bool { if ($this->no('addChoice')) return false; $this->options[++$this->next] = ['poll' => $poll, 'text' => $text, 'place' => $place]; return true; }
    public function placeChoice(int $id, int $place): bool { if ($this->no('placeChoice')) return false; $this->options[$id]['place'] = $place; return true; }
    public function dropChoices(int $poll, array $ids): bool { if ($ids && $this->no('dropChoices')) return false; foreach ($ids as $i) unset($this->options[$i]); return true; }
    public function addVote(int $poll, int $choice, int $employee, int $user, string $at): bool { if ($this->no('addVote')) return false; $this->votes[] = compact('poll', 'choice', 'employee', 'user', 'at'); return true; }

    public function changeVote(int $poll, int $employee, int $choice, string $at): bool
    {
        if ($this->no('changeVote')) return false;
        foreach ($this->votes as $i => $v) if ($v['poll'] === $poll && $v['employee'] === $employee) $this->votes[$i] = compact('choice', 'at') + $v;
        return true;
    }

    public function toTell(string $now): ?array
    {
        return $this->broken ? null : array_keys(array_filter($this->polls, static function ($p) use ($now) { return $p['status'] === 'active' && $p['notify'] && !$p['notified_at'] && (!$p['starts_at'] || $p['starts_at'] <= $now) && (!$p['ends_at'] || $p['ends_at'] >= $now); }));
    }

    public function anybody(int $poll): bool { return in_array($poll, array_column($this->people, 'poll_id'), true); }
    public function made(): bool { return true; }

    public function addPeople(int $poll, array $people, string $now, string $state = 'wait'): bool
    {
        if ($this->no('addPeople')) return false;
        foreach ($people as [$employee, $user]) {
            foreach ($this->people as $p) if ($p['poll_id'] === $poll && $p['employee_id'] === $employee) continue 2;
            $this->people[++$this->next] = ['id' => $this->next, 'poll_id' => $poll, 'employee_id' => $employee, 'user_id' => $user, 'state' => $state, 'tries' => 0, 'next_at' => $now, 'push_url' => null];
        }
        return true;
    }

    public function markTold(int $poll, string $now): bool { $this->polls[$poll]['notified_at'] = $now; return true; }
    public function nextPoll(string $state, string $now, array $but = []): ?int { if ($this->broken) return null; foreach ($this->people as $p) if ($p['state'] === $state && !in_array($p['poll_id'], $but, true) && $p['next_at'] <= $now) return $p['poll_id']; return 0; }

    public function due(int $poll, string $state, string $now, int $limit): array
    {
        $r = array_filter($this->people, static function ($p) use ($poll, $state, $now) { return $p['poll_id'] === $poll && $p['state'] === $state && $p['next_at'] <= $now; });
        return array_map(static function ($p) { return (object) $p; }, array_slice(array_values($r), 0, $limit));
    }

    public function votedAmong(int $poll, array $employees): array { $out = []; foreach ($this->votes as $v) if ($v['poll'] === $poll && in_array($v['employee'], $employees, true)) $out[$v['employee']] = true; return $out; }
    public function markPerson(int $id, array $set): bool { if ($this->no('markPerson')) return false; $this->people[$id] = $set + $this->people[$id]; return true; }

    /** @param list<string> $from @param callable $to */
    private function all(int $poll, array $from, callable $to): bool { foreach ($this->people as $i => $p) if ($p['poll_id'] === $poll && in_array($p['state'], $from, true)) $this->people[$i] = $to($p) + $p; return true; }
    public function stopPeople(int $poll, string $now): bool { return !$this->no('stopPeople') && $this->all($poll, ['wait', 'push'], static function () { return ['state' => 'stopped']; }); }
    public function waitAgain(int $poll, string $now): bool { return !$this->no('waitAgain') && $this->all($poll, ['stopped'], static function ($p) use ($now) { return ['state' => $p['push_url'] === null ? 'wait' : 'push', 'tries' => 0, 'next_at' => $now]; }); }
    public function forgetWaiting(int $poll): bool { if ($this->no('forgetWaiting')) return false; $this->people = array_filter($this->people, static function ($p) use ($poll) { return $p['poll_id'] !== $poll || $p['push_url'] !== null || !in_array($p['state'], ['wait', 'stopped', 'skipped', 'failed'], true); }); return true; }
    public function giveUpSending(string $now): void { foreach ($this->people as $i => $p) if ($p['state'] === 'pushing' && $p['next_at'] <= $now) $this->people[$i]['state'] = 'unsure'; }
    public function nextDue(): ?string { return null; }
    public function nextStart(string $now): ?string { return null; }
    public function unsureNames(): ?array { return []; }
    public function setWithheld(array $polls, bool $withheld): bool { return true; }
}
