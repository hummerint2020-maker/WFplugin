<?php
namespace WorkforceOne\Polls;

use WorkforceOne\Platform\WholeSave;
use WorkforceOne\Polls\Data\PollStore;

if (!defined('ABSPATH')) exit;

/**
 * Telling people that a poll is open (3.31.238, docs/tasks/polls-hardening.md §4): when it opens, in batches, each person once, and nobody after it closed.
 *
 * The caller holds the lock that allows one run at a time. Each step is one WholeSave that begins with the poll's row, so it never crosses a move of the poll.
 * A person's row goes wait → push → pushing → sent; skipped (left, moved, voted), stopped (the poll closed), failed (five tries), unsure (stopped while sending).
 */
final class PollNotices
{
    public const BATCH = 50;
    public const TRIES = 5;
    /** Minutes before the second try, the third, … */
    private const AGAIN = [5, 15, 60, 240];

    /** @var PollStore */
    private $store;
    /** @var WholeSave */
    private $save;
    /** @var PollNoticePorts */
    private $ports;
    /** @var array<int,true> polls that could not be saved in this request: the others go on without them */
    private $failed = [];

    public function __construct(PollStore $store, WholeSave $save, PollNoticePorts $ports)
    {
        $this->store = $store;
        $this->save = $save;
        $this->ports = $ports;
    }

    /** Writes down who is told of each poll that is open now and was not announced. @return bool false: one of them could not be saved, and nothing of it is kept */
    public function fill(): bool
    {
        $on = $this->save->connection();   // before the first read: the clock, a setting
        $polls = $this->store->toTell($this->ports->now());
        if ($polls === null) return false;
        $all = true;
        foreach ($polls as $id) {
            $done = $this->save->run(function () use ($id) {
                $this->save->about('poll', $id);
                $poll = $this->store->lock($id);
                $now = $this->ports->now();
                if (!$poll || !(int) $poll->notify || (string) ($poll->notified_at ?? '') !== '' || PollRules::of($poll, $now) !== 'open') return true;
                $people = $this->ports->audience((int) $poll->audience_department_id);
                $this->store->sure();
                return $this->store->addPeople($id, $people, $now) && $this->store->markTold($id, $now) ? true : WholeSave::FAILED;
            }, function () use ($id) { return $this->store->wasTold($id); }, $on);
            if ($done !== true) $on = $this->save->connection();   // the next poll begins anew
            if ($done !== true) $all = false;
        }
        return $all;
    }

    /** One batch of one poll ($only: this one). @return int|null people looked at, 0 = nobody is due; null: the database failed and nothing of it is kept */
    public function tell(int $only = 0): ?int
    {
        $on = $this->save->connection();
        $id = $only ?: $this->store->nextPoll('wait', $this->ports->now(), array_keys($this->failed));
        if (!$id) return $id;
        $seen = 0;
        $this->ports->begin();
        $done = $this->save->run(function () use ($id, &$seen) {
            $this->save->about('poll', $id);
            $poll = $this->store->lock($id);
            $now = $this->ports->now();
            $rows = $this->store->due($id, 'wait', $now, self::BATCH);
            $seen = count($rows);
            if (!$rows) return true;
            if (!$poll || PollRules::of($poll, $now) !== 'open') return $this->store->stopPeople($id, $now) ? true : WholeSave::FAILED;
            $ids = array_map(static function ($r) { return (int) $r->employee_id; }, $rows);
            $here = $this->ports->here($ids);
            $this->store->sure();
            $voted = $this->store->votedAmong($id, $ids);
            foreach ($rows as $r) {
                $e = $here[(int) $r->employee_id] ?? null;
                $set = ['state' => 'skipped'];
                if ($e && (int) $e->wp_user_id && !isset($voted[(int) $r->employee_id]) && PollRules::inAudience(((int) $poll->audience_department_id) ?: null, (int) $e->department_id)) {
                    $url = $this->ports->tell((int) $e->wp_user_id, $poll);
                    if ($url === null) $set = $this->again((int) $r->tries + 1, 'wait');
                    elseif ($url !== false) $set = $url === '' ? ['state' => 'sent'] : ['state' => 'push', 'tries' => 0, 'next_at' => $now, 'push_url' => $url];
                    $set['user_id'] = (int) $e->wp_user_id;
                }
                if (!$this->store->markPerson((int) $r->id, $set + ['updated_at' => $now])) return WholeSave::FAILED;
            }
            return true;
        }, null, $on);
        if ($done !== true) {
            $this->ports->dropped();
            $this->failed[$id] = true;
            return null;
        }
        $this->ports->kept();
        return $seen;
    }

    /** One batch of pushes to phones. Marked before they are sent: if this stops on the way nobody knows, and they are not sent twice. @return int|null as tell() */
    public function push(): ?int
    {
        $on = $this->save->connection();
        $now = $this->ports->now();
        $this->store->giveUpSending($now);
        $id = $this->store->nextPoll('push', $now, array_keys($this->failed));
        if (!$id) return $id;
        $poll = null;
        $rows = $send = [];
        $done = $this->save->run(function () use ($id, &$poll, &$rows, &$send) {
            $this->save->about('poll', $id);
            $poll = $this->store->lock($id);
            $now = $this->ports->now();
            $rows = $this->store->due($id, 'push', $now, self::BATCH);
            if (!$rows) return true;
            if (!$poll || PollRules::of($poll, $now) !== 'open') return $this->store->stopPeople($id, $now) ? true : WholeSave::FAILED;
            $here = $this->ports->here(array_map(static function ($r) { return (int) $r->employee_id; }, $rows));
            $this->store->sure();
            foreach ($rows as $r) {
                $e = $here[(int) $r->employee_id] ?? null;
                $ok = $e && (int) $e->wp_user_id === (int) $r->user_id && PollRules::inAudience(((int) $poll->audience_department_id) ?: null, (int) $e->department_id);
                if (!$this->store->markPerson((int) $r->id, ($ok ? ['state' => 'pushing', 'tries' => (int) $r->tries + 1, 'next_at' => $this->ports->after(10)] : ['state' => 'skipped']) + ['updated_at' => $now])) return WholeSave::FAILED;
                if ($ok) $send[(int) $r->user_id] = $r;
            }
            return true;
        }, null, $on);
        if ($done !== true) {
            $this->failed[$id] = true;
            return null;
        }
        if (!$send) return count($rows);
        $took = $this->ports->push($poll, array_map(static function ($r) { return (string) $r->push_url; }, $send));
        $saved = $this->save->run(function () use ($id, $send, $took) {
            $this->save->about('poll', $id);
            $now = $this->ports->now();
            foreach ($send as $user => $r) if (!$this->store->markPerson((int) $r->id, self::after($took, $user, $this->again((int) $r->tries + 1, 'push')) + ['updated_at' => $now])) return WholeSave::FAILED;
            return true;
        });
        return $saved === true ? count($rows) : null;   // not saved: they stay "pushing" and are given up later, never sent again
    }

    /** @param array<int,bool|null> $took @param array<string,mixed> $again @return array<string,mixed> */
    private static function after(array $took, int $user, array $again): array
    {
        $it = array_key_exists($user, $took) ? $took[$user] : true;
        return $it === false ? $again : ['state' => $it === null ? 'unsure' : 'sent'];
    }

    /** @return array<string,mixed> after the try number $tries failed */
    private function again(int $tries, string $state): array
    {
        return $tries >= self::TRIES ? ['state' => 'failed', 'tries' => $tries] : ['state' => $state, 'tries' => $tries, 'next_at' => $this->ports->after(self::AGAIN[$tries - 1])];
    }
}
