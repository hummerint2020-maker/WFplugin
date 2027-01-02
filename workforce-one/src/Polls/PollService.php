<?php
namespace WorkforceOne\Polls;

use WorkforceOne\Platform\AuditLog;
use WorkforceOne\Platform\SaveBroken;
use WorkforceOne\Platform\WholeSave;
use WorkforceOne\Polls\Data\PollQuery;
use WorkforceOne\Polls\Data\PollStore;

if (!defined('ABSPATH')) exit;

/**
 * Saving a poll, its moves, a vote and the file of its results (3.31.238, docs/tasks/polls-hardening.md §3). Who may do it is asked by the caller.
 *
 * Each runs in one WholeSave and begins with the poll's row, held until the end: whatever else writes the same poll waits. Everything that decides is read after that.
 * An answer is '' or a PollRules::ERRORS code. $on is WholeSave::connection() from before the first read of the request.
 */
final class PollService
{
    /** @var PollStore */
    private $store;
    /** @var PollQuery */
    private $query;
    /** @var WholeSave */
    private $save;
    /** @var PollPorts */
    private $ports;
    /** @var AuditLog */
    private $audit;

    public function __construct(PollStore $store, PollQuery $query, WholeSave $save, PollPorts $ports, AuditLog $audit)
    {
        $this->store = $store;
        $this->query = $query;
        $this->save = $save;
        $this->ports = $ports;
        $this->audit = $audit;
    }

    /**
     * A new poll ($id 0) or another text, time or setting of one that is there.
     * @param array<string,mixed> $in PollRules::check(), and results_visibility, allow_change, show_homepage, notify; publish (a new one only)
     * @param string|null $rev the one the form was made from; null = it had none
     * @return array{error:string,id:int}
     */
    public function save(int $id, array $in, ?string $rev, ?object $on = null): array
    {
        $made = $id;
        $mine = self::rev();
        $error = $this->run($on, function () use ($id, $in, $rev, $mine, &$made) {
            $this->save->about('poll', $id);
            $old = $id ? $this->store->lock($id) : null;
            if ($id && !$old) return 'gone';
            $had = $id ? $this->store->choices($id) : [];
            $voted = $id && $this->store->votes($id) > 0;
            $now = $this->ports->now();
            // What the form did not send stays as it is.
            $in['question'] = $in['question'] ?? (string) ($old->question ?? '');
            $in['description'] = $in['description'] ?? (string) ($old->description ?? '');
            $in['choices'] = $in['choices'] ?? array_values($had);
            $in['department'] = $in['department'] ?? (int) ($old->audience_department_id ?? 0);
            $in['department_ok'] = !(int) $in['department'] || $this->ports->departmentActive((int) $in['department']);
            $this->store->sure();
            $error = PollRules::check($in, $old, array_values($had), $voted, $now);
            if ($error !== '') return $error;
            if ($old && ($rev === null || $rev !== (string) ($old->rev ?? ''))) return 'changed';
            $row = ['show_homepage' => $old && (string) $old->status === 'archived' ? 0 : (int) $in['show_homepage'], 'starts_at' => $in['starts_at'], 'ends_at' => $in['ends_at'], 'results_visibility' => $in['results_visibility'],
                'allow_change' => (int) $in['allow_change'], 'admin_results' => $in['anonymous'] ? $in['admin_results'] : 'always', 'min_votes' => $in['anonymous'] ? $in['min_votes'] : 0, 'updated_at' => $now, 'rev' => $mine];
            if (!$voted) $row += ['question' => $in['question'], 'description' => $in['description'], 'audience_department_id' => (int) $in['department'] ?: null, 'anonymous' => (int) $in['anonymous']];
            if (!$old) {
                $made = $this->store->addPoll($row + ['status' => $in['publish'] ? 'active' : 'inactive', 'notify' => (int) $in['notify'], 'names_withheld' => 0, 'created_by' => $this->ports->actorId(), 'created_at' => $now]);
                if (!$made) return WholeSave::FAILED;
                $this->save->about('poll', $made);
            } else {
                $state = PollRules::of($old, $now);
                // Closed by its date: written down, so that a later end does not open it by itself.
                if ($state === 'closed' && (string) $old->status === 'active') $row += ['status' => 'closed', 'closed_at' => ((string) ($old->closed_at ?? '')) ?: (string) $old->ends_at];
                $told = (string) ($old->notified_at ?? '') !== '';
                $again = !$voted && $told && ((int) $in['department'] !== (int) $old->audience_department_id || ($in['starts_at'] !== null && $in['starts_at'] > $now && $in['starts_at'] !== (string) $old->starts_at));
                if ($again) {   // other people, or later: told when it opens (who heard already does not hear twice)
                    // Told by a version before 3.31.238, which wrote down nobody: the people it was for then have heard.
                    if (!$this->store->anybody($made)) {
                        $heard = $this->ports->audience((int) $old->audience_department_id);
                        $this->store->sure();
                        if (!$this->store->addPeople($made, $heard, $now, 'sent')) return WholeSave::FAILED;
                    }
                    if (!$this->store->forgetWaiting($made)) return WholeSave::FAILED;
                    $row['notified_at'] = null;
                    $row['notify'] = 1;
                } elseif (!$told) {
                    $row['notify'] = (int) $in['notify'];
                }
                if (!$this->store->savePoll($made, $row)) return WholeSave::FAILED;
            }
            if (!$voted && !$this->choices($made, $had, $in['choices'])) return WholeSave::FAILED;
            $this->audit->record('poll_saved', 'poll', $made, ($old ? 'Updated' : 'Created') . ' employee poll: ' . ($voted ? (string) $old->question : (string) $in['question']));
            return true;
        }, function () use (&$made, $mine) { return $this->store->hasRev($made, $mine); });
        return ['error' => $error, 'id' => $made];
    }

    /** @param array<int,string> $had @param list<string> $want */
    private function choices(int $poll, array $had, array $want): bool
    {
        $c = PollRules::choiceChanges($had, $want);
        $was = array_flip(array_keys($had));
        foreach ($c['keep'] as $id => $place) if ($was[$id] !== $place && !$this->store->placeChoice($id, $place)) return false;
        foreach ($c['add'] as $place => $text) if (!$this->store->addChoice($poll, $text, $place)) return false;
        return $this->store->dropChoices($poll, $c['drop']);
    }

    /** One of PollRules::MOVES. */
    public function move(int $id, string $what, ?string $rev, ?object $on = null): string
    {
        $mine = self::rev();
        return $this->run($on, function () use ($id, $what, $rev, $mine) {
            $this->save->about('poll', $id);
            $poll = $this->store->lock($id);
            if (!$poll) return 'gone';
            if ($rev === null || $rev !== (string) ($poll->rev ?? '')) return 'changed';
            $now = $this->ports->now();
            $move = PollRules::move($what, $poll, $now, $this->store->votes($id) > 0);
            if ($move['error'] !== '') return $move['error'];
            if (!$this->store->savePoll($id, $move['set'] + ['updated_at' => $now, 'rev' => $mine])) return WholeSave::FAILED;
            $opens = ($move['set']['status'] ?? '') === 'active';
            if (!($opens ? $this->store->waitAgain($id, $now) : $this->store->stopPeople($id, $now))) return WholeSave::FAILED;
            $this->audit->record(['publish' => 'poll_published', 'hide' => 'poll_hidden', 'close' => 'poll_closed', 'archive' => 'poll_archived', 'restore' => 'poll_restored', 'reopen' => 'poll_reopened'][$what], 'poll', $id, (string) $poll->question);
            return true;
        }, function () use ($id, $mine) { return $this->store->hasRev($id, $mine); });
    }

    /** On the employees' Dashboard, or not. */
    public function homepage(int $id, bool $show, ?string $rev, ?object $on = null): string
    {
        $mine = self::rev();
        return $this->run($on, function () use ($id, $show, $rev, $mine) {
            $this->save->about('poll', $id);
            $poll = $this->store->lock($id);
            if (!$poll) return 'gone';
            if ($rev === null || $rev !== (string) ($poll->rev ?? '')) return 'changed';
            if ((string) $poll->status === 'archived') return 'move';
            return $this->store->savePoll($id, ['show_homepage' => $show ? 1 : 0, 'updated_at' => $this->ports->now(), 'rev' => $mine]) ? true : WholeSave::FAILED;
        }, function () use ($id, $mine) { return $this->store->hasRev($id, $mine); });
    }

    /** A vote, or another choice where that is allowed. */
    public function vote(int $id, int $user, int $choice, ?object $on = null): string
    {
        $who = 0;
        $at = '';
        return $this->run($on, function () use ($id, $user, $choice, &$who, &$at) {
            $poll = $this->store->lock($id);
            if (!$poll) return 'closed';
            // A COMMIT nobody can be sure of is written in the log with its number and who pressed: of an anonymous poll that would say who voted in it.
            if (PollRules::named($poll)) $this->save->about('poll', $id);
            $e = $this->ports->employee($user);   // who they are now: active, and in which department
            $this->store->sure();
            if (!$e) return 'not_for_you';
            $who = (int) $e->id;
            $at = $this->ports->now();
            $mine = $this->store->choiceOf($id, $who);
            $error = PollRules::voteError(PollRules::of($poll, $at), PollRules::inAudience(((int) $poll->audience_department_id) ?: null, (int) $e->department_id), $mine > 0, (bool) (int) $poll->allow_change);
            if ($error !== '') return $error;
            if (!array_key_exists($choice, $this->store->choices($id))) return 'choice';
            if ($mine !== $choice) {
                if (!($mine ? $this->store->changeVote($id, $who, $choice, $at) : $this->store->addVote($id, $choice, $who, $user, $at))) return WholeSave::FAILED;
                // Somebody voted in it while it was anonymous: no file of it ever has names, whatever happens to that setting.
                if ((int) $poll->anonymous && (int) ($poll->names_withheld ?? 0) !== 1 && !$this->store->savePoll($id, ['names_withheld' => 1])) return WholeSave::FAILED;
                // Who voted in an anonymous poll is not written in the log, not even without what they chose.
                if (PollRules::named($poll)) $this->audit->record($mine ? 'poll_vote_changed' : 'poll_vote', 'poll', $id, $e->name . ($mine ? ' changed their vote in employee poll #' : ' voted in employee poll #') . $id);
            }
            return true;
        }, function () use ($id, $choice, &$who, &$at) { return $who > 0 && $this->store->hasVote($id, $who, $choice, $at); });
    }

    /**
     * What the file of a poll holds, all of it of one moment: the totals are counted from the votes that are listed.
     * @return array{error:string,poll:?object,rows:list<array{0:string,1:int,2:int}>,people:list<array{0:string,1:string,2:string,3:string}>|null} people: null = no names, with why in $poll
     */
    public function file(int $id, ?object $on = null): array
    {
        $out = ['error' => '', 'poll' => null, 'rows' => [], 'people' => null];
        $out['error'] = $this->run($on, function () use ($id, &$out) {
            $this->save->about('poll', $id);
            $poll = $this->store->lock($id);
            if (!$poll) return 'gone';
            $choices = $this->store->choices($id);
            $votes = $this->query->voters($id);
            $this->store->sure();
            if (PollRules::held($poll, PollRules::of($poll, $this->ports->now()), count($votes)) !== '') return 'held';
            $n = array_fill_keys(array_keys($choices), 0);
            $lost = 0;
            foreach ($votes as $v) {
                if (isset($n[(int) $v->option_id])) $n[(int) $v->option_id]++;
                else $lost++;
            }
            if ($lost) {   // versions before 3.31.238 could lose the choice of a vote
                $choices[0] = '(a choice that is no longer there)';
                $n[0] = $lost;
            }
            $share = PollRules::percentages($n);
            $out['poll'] = $poll;
            $out['rows'] = [];
            foreach ($choices as $k => $text) $out['rows'][] = [$text, $n[$k], $share[$k]];
            $named = PollRules::named($poll);
            if ($named) {
                $out['people'] = [];
                foreach ($votes as $v) $out['people'][] = [$v->name === null ? '(no longer in the list of employees)' : (string) $v->name, (string) $v->domain_name, isset($choices[(int) $v->option_id]) ? $choices[(int) $v->option_id] : $choices[0], (string) $v->voted_at];
            }
            $this->audit->record('poll_export', 'poll', $id, $named ? 'counts and voters' : 'counts');
            return true;
        });
        return $out;
    }

    private static function rev(): string
    {
        return bin2hex(random_bytes(8));
    }

    /** @return string '' = done, or an ERRORS code */
    private function run(?object $on, callable $work, ?callable $kept = null): string
    {
        if (!$this->ports->schemaReady()) return $this->save->same($on) ? 'update' : WholeSave::FAILED;
        $r = $this->save->run($work, $kept, $on);
        return $r === true ? '' : (is_string($r) && $r !== '' ? $r : WholeSave::FAILED);
    }
}
