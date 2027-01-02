<?php
namespace WorkforceOne\Polls;

if (!defined('ABSPATH')) exit;

/**
 * Employee polls: a poll's state and the moves between states, who may vote, when results are shown, and the checks on a save (3.31.238, docs/tasks/polls-hardening.md).
 * Pure: times are passed as 'Y-m-d H:i:s' strings in site time.
 */
final class PollRules
{
    public const VISIBILITY = [
        'after_vote' => 'After the employee votes',
        'after_close' => 'When the poll closes',
        'admins' => 'Admins only',
    ];

    public const STATES = ['hidden' => 'Draft / Hidden', 'archived' => 'Archived', 'scheduled' => 'Scheduled', 'open' => 'Open', 'closed' => 'Closed'];

    /** When administrators see the results of an anonymous poll. */
    public const ADMIN_RESULTS = ['always' => 'While people vote', 'after_close' => 'Only after the poll closes'];

    /** The moves, and the states each starts from. There is no toggle: a move always says where it goes. */
    public const MOVES = [
        'publish' => ['hidden'],
        'hide' => ['scheduled', 'open', 'closed'],
        'close' => ['open'],
        'archive' => ['hidden', 'scheduled', 'open', 'closed'],
        'restore' => ['archived'],
        'reopen' => ['closed'],
    ];

    public const QUESTION_MAX = 500;
    public const DESCRIPTION_MAX = 1000;
    public const CHOICE_MAX = 255;
    public const CHOICES_MAX = 30;
    /** The smallest and the largest "at least N votes"; 0 = off. */
    public const VOTES_MIN = 3;
    public const VOTES_MAX = 1000;

    public const ERRORS = [
        'question' => 'A poll needs a question and at least two choices.',
        'dates' => 'The end must be after the start.',
        'choices_locked' => 'Choices cannot be changed after employees have voted. You can still change when it ends, who sees the results and the Dashboard.',
        'closed' => 'This poll is closed.',
        'not_for_you' => 'This poll is not for your department.',
        'choice' => 'Please choose one of the poll\'s choices.',
        'already' => 'You have already voted in this poll.',
        'content_locked' => 'Employees have voted, so the question, the description and who it is for cannot be changed.',
        'mode_locked' => 'Employees have voted, so Anonymous cannot be switched on or off.',
        'start_locked' => 'Employees have voted, so the start cannot be moved to a later time.',
        'privacy_locked' => 'Employees have voted, so these privacy options can only become stricter.',
        'date' => 'A date could not be read. Use a real day and a time, or leave it empty.',
        'ended' => 'The end must be still to come. To end a poll now, use Close now.',
        'question_long' => 'The question can have up to 500 characters.',
        'description_long' => 'The description can have up to 1,000 characters.',
        'choice_long' => 'A choice can have up to 255 characters.',
        'choices_many' => 'A poll can have up to 30 choices.',
        'choices_same' => 'Two choices are the same.',
        'department' => 'Choose an active department, or Everyone.',
        'min_votes' => 'The smallest number of votes is between 3 and 1,000, or empty.',
        'gone' => 'This poll is no longer there.',
        'changed' => 'Nothing was changed: somebody changed this poll after you opened the page. Look at it as it is now and try again.',
        'move' => 'Nothing was changed: the poll is not in a state for that any more.',
        'reopen_end' => 'The poll has passed its end. Give it a later end first (Edit), then reopen it.',
        'reopen_start' => 'The poll has not reached its start. Change the start first (Edit), or reopen it then.',
        'held' => 'The results of this poll are not shown yet, so there is no file of them.',
        'save' => 'Nothing was saved. Please try again.',
        'update' => 'The database update of Workforce One has not finished, so polls cannot be changed yet.',
    ];

    /** hidden (a draft, or hidden by hand), archived, scheduled (before its start), open, or closed (by hand, or after its end). */
    public static function state(string $status, ?string $startsAt, ?string $endsAt, string $now): string
    {
        if ($status === 'archived') return 'archived';
        if ($status === 'closed') return 'closed';
        if ($status !== 'active') return 'hidden';
        if ($startsAt && $startsAt > $now) return 'scheduled';
        if ($endsAt && $endsAt < $now) return 'closed';
        return 'open';
    }

    /** state() of a poll's row. */
    public static function of(object $poll, string $now): string
    {
        return self::state((string) $poll->status, ((string) ($poll->starts_at ?? '')) ?: null, ((string) ($poll->ends_at ?? '')) ?: null, $now);
    }

    /**
     * One move of a poll, as it is now.
     * @return array{error:string,set:array<string,mixed>} an ERRORS code, or the columns to write
     */
    public static function move(string $what, object $poll, string $now, bool $voted): array
    {
        $no = static function (string $code): array { return ['error' => $code, 'set' => []]; };
        $state = self::of($poll, $now);
        if (!in_array($state, self::MOVES[$what] ?? [], true)) return $no('move');
        $closed = ((string) ($poll->closed_at ?? '')) ?: null;
        $ended = $closed ?? ((string) ($poll->ends_at ?? '') ?: $now);   // a poll closed by its date is written down as closed, so nothing but Reopen opens it
        switch ($what) {
            case 'publish': $set = ['status' => $closed ? 'closed' : 'active', 'unseen' => 0]; break;
            case 'hide': $set = ['status' => 'inactive'] + ($state === 'closed' ? ['closed_at' => $ended] : []); break;
            case 'close': $set = ['status' => 'closed', 'closed_at' => $now]; break;
            case 'archive':
                $set = ['status' => 'archived', 'show_homepage' => 0] + ($state === 'closed' ? ['closed_at' => $ended] : []);
                // Nobody ever saw it: archiving does not show it to them.
                if (!$voted && !$closed && in_array($state, ['hidden', 'scheduled'], true)) $set['unseen'] = 1;
                break;
            case 'restore': $set = ['status' => 'closed', 'closed_at' => $closed ?? $now]; break;
            default:
                if ((string) ($poll->starts_at ?? '') !== '' && (string) $poll->starts_at > $now) return $no('reopen_start');
                if ((string) ($poll->ends_at ?? '') !== '' && (string) $poll->ends_at <= $now) return $no('reopen_end');
                $set = ['status' => 'active', 'closed_at' => null, 'unseen' => 0];
        }
        return ['error' => '', 'set' => $set];
    }

    /** The poll is for this employee: everyone, or their department. */
    public static function inAudience(?int $audienceDepartment, ?int $employeeDepartment): bool
    {
        return !$audienceDepartment || $audienceDepartment === (int) $employeeDepartment;
    }

    /** '' when the employee may vote (or change their vote) now, else an ERRORS code. */
    public static function voteError(string $state, bool $inAudience, bool $hasVoted, bool $allowChange): string
    {
        if ($state !== 'open') return 'closed';
        if (!$inAudience) return 'not_for_you';
        if ($hasVoted && !$allowChange) return 'already';
        return '';
    }

    /** Whether an employee sees the results now (admins always do). */
    public static function resultsVisible(string $visibility, string $state, bool $hasVoted): bool
    {
        $over = in_array($state, ['closed', 'archived'], true);
        if ($visibility === 'admins') return false;
        if ($visibility === 'after_close') return $over;
        return $hasVoted || $over;
    }

    /**
     * Why the results are kept back from everybody, administrators too (anonymous polls only): '' = they are not, open = until it closes, few = too few votes.
     */
    public static function held(object $poll, string $state, int $votes): string
    {
        if (!(int) ($poll->anonymous ?? 1)) return '';
        $over = in_array($state, ['closed', 'archived'], true) || ($state === 'hidden' && (string) ($poll->closed_at ?? '') !== '');
        if (($poll->admin_results ?? 'always') === 'after_close' && !$over) return 'open';
        return $votes < (int) ($poll->min_votes ?? 0) ? 'few' : '';
    }

    /** Whether names may stand beside votes in the file: a named poll that was never anonymous, as far as is known. */
    public static function named(object $poll): bool
    {
        return !(int) ($poll->anonymous ?? 1) && ($poll->names_withheld ?? null) !== null && !(int) $poll->names_withheld;
    }

    /**
     * Was a named poll with votes from before 3.31.238 named when its first vote came? Only when the Audit Log still has the row of its creation and of that vote,
     * and no save after it. The numbers of those rows, 0 = not there.
     */
    public static function namedAllAlong(int $created, int $firstVote, int $lastSave): bool
    {
        return $created > 0 && $firstVote > $created && $lastSave < $firstVote;
    }

    /** A date and time as a form sends it, as it is saved: null = left empty, false = not a real day and time. @return string|null|false */
    public static function date(string $value)
    {
        $value = trim($value);
        if ($value === '') return null;
        if (!preg_match('/^(\d{4})-(\d\d)-(\d\d)[T ](\d\d):(\d\d)(?::(\d\d))?$/', $value, $m)) return false;
        if (!checkdate((int) $m[2], (int) $m[3], (int) $m[1]) || (int) $m[1] < 2000 || (int) $m[1] > 2100 || (int) $m[4] > 23 || (int) $m[5] > 59 || (int) ($m[6] ?? 0) > 59) return false;
        return "$m[1]-$m[2]-$m[3] $m[4]:$m[5]:" . ($m[6] ?? '00');
    }

    /** "At least N votes" as typed: 0 = off, -1 = not a number it can be. */
    public static function minVotes(string $typed): int
    {
        $typed = trim($typed);
        if ($typed === '' || $typed === '0') return 0;
        $n = preg_match('/^\d{1,5}$/', $typed) ? (int) $typed : -1;
        return $n >= self::VOTES_MIN && $n <= self::VOTES_MAX ? $n : -1;
    }

    /** Two texts a person would call the same. */
    private static function plain(string $text): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $text)));
    }

    /**
     * The checks on what is saved. What did not change on a poll that is there is not checked again.
     * @param array{question:?string,description:?string,choices:?list<string>,starts_at:string|null|false,ends_at:string|null|false,department:?int,department_ok:bool,anonymous:bool,admin_results:string,min_votes:int} $in null = not sent
     * @param object|null $old the saved poll @param list<string> $had its choices @param bool $voted somebody voted in it
     */
    public static function check(array $in, ?object $old, array $had, bool $voted, string $now): string
    {
        $question = $in['question'] ?? (string) ($old->question ?? '');
        $choices = $in['choices'] ?? $had;
        $starts = $in['starts_at'] === false ? null : $in['starts_at'];
        $ends = $in['ends_at'] === false ? null : $in['ends_at'];
        $error = self::saveError($question, $choices, $starts, $ends, $voted ? $had : null);
        if ($error !== '') return $error;
        if ($in['starts_at'] === false || $in['ends_at'] === false) return 'date';
        if ($in['min_votes'] < 0) return 'min_votes';
        $same = static function (string $a, string $b): bool { return trim(str_replace("\r\n", "\n", $a)) === trim(str_replace("\r\n", "\n", $b)); };
        $new = ['question' => !$old || !$same($question, (string) $old->question), 'description' => $in['description'] !== null && (!$old || !$same($in['description'], (string) $old->description)),
            'department' => $in['department'] !== null && (!$old || $in['department'] !== (int) $old->audience_department_id),
            'start' => !$old || $starts !== (((string) $old->starts_at) ?: null), 'end' => !$old || $ends !== (((string) $old->ends_at) ?: null)];
        if ($voted && $old) {
            if ($new['question'] || $new['description'] || $new['department']) return 'content_locked';
            if ($in['anonymous'] !== (bool) (int) $old->anonymous) return 'mode_locked';
            if ($new['start'] && $starts !== null && $starts > $now) return 'start_locked';
            if ((int) $old->anonymous && (($old->admin_results ?? 'always') === 'after_close' && $in['admin_results'] !== 'after_close' || $in['min_votes'] < (int) ($old->min_votes ?? 0))) return 'privacy_locked';
        }
        if ($new['question'] && mb_strlen($question) > self::QUESTION_MAX) return 'question_long';
        if ($new['description'] && mb_strlen((string) $in['description']) > self::DESCRIPTION_MAX) return 'description_long';
        if (!$old || array_values($had) !== array_values($choices)) {
            if (count($choices) > self::CHOICES_MAX) return 'choices_many';
            foreach ($choices as $c) if (mb_strlen($c) > self::CHOICE_MAX) return 'choice_long';
            if (count(array_unique(array_map([self::class, 'plain'], $choices))) !== count($choices)) return 'choices_same';
        }
        if ($new['department'] && !$in['department_ok']) return 'department';
        if (($new['start'] || $new['end']) && $starts !== null && $ends !== null && $ends <= $starts) return 'dates';
        if ($new['end'] && $ends !== null && $ends <= $now) return 'ended';
        return '';
    }

    /**
     * Which saved choices stay when a poll nobody voted in gets others: the ones whose text stays keep their id.
     * @param array<int,string> $had id => text @param list<string> $want
     * @return array{keep:array<int,int>,add:array<int,string>,drop:list<int>} keep: id => place, add: place => text
     */
    public static function choiceChanges(array $had, array $want): array
    {
        $keep = $add = [];
        foreach (array_values($want) as $place => $text) {
            $id = array_search($text, $had, true);
            if ($id === false) { $add[$place] = $text; continue; }
            $keep[(int) $id] = $place;
            unset($had[$id]);
        }
        return ['keep' => $keep, 'add' => $add, 'drop' => array_map('intval', array_keys($had))];
    }

    /**
     * Checks on a save. @param string[] $choices non-empty choice texts; $lockedChoices the saved ones
     * when employees have already voted (null otherwise).
     */
    public static function saveError(string $question, array $choices, ?string $startsAt, ?string $endsAt, ?array $lockedChoices): string
    {
        if ($question === '' || count($choices) < 2) return 'question';
        if ($startsAt && $endsAt && $endsAt < $startsAt) return 'dates';
        if ($lockedChoices !== null && array_values($lockedChoices) !== array_values($choices)) return 'choices_locked';
        return '';
    }

    /**
     * Votes per choice as whole percentages that add up to 100 (largest remainder).
     * @param array<int|string,int> $votes choice => votes
     * @return array<int|string,int>
     */
    public static function percentages(array $votes): array
    {
        $total = array_sum($votes);
        if ($total <= 0) return array_map(static function () { return 0; }, $votes);
        $out = []; $rest = [];
        foreach ($votes as $k => $n) { $exact = $n * 100 / $total; $out[$k] = (int) floor($exact); $rest[$k] = $exact - $out[$k]; }
        arsort($rest);
        foreach (array_slice(array_keys($rest), 0, 100 - array_sum($out)) as $k) $out[$k]++;
        return $out;
    }

    /** Share of the audience that voted, in whole percent (null without an audience). */
    public static function participation(int $voters, int $audience): ?int
    {
        return $audience > 0 ? (int) round(min($voters, $audience) * 100 / $audience) : null;
    }

    /** "Closes in 3 days" / "Closes in 5 hours" / "Closes today" for an open poll with an end. */
    public static function closesLabel(?string $endsAt, string $now): string
    {
        if (!$endsAt) return '';
        $secs = strtotime($endsAt) - strtotime($now);
        if ($secs <= 0) return '';
        if ($secs >= 2 * 86400) return 'Closes in ' . (int) floor($secs / 86400) . ' days';
        if ($secs >= 86400) return 'Closes tomorrow';
        if ($secs >= 2 * 3600) return 'Closes in ' . (int) floor($secs / 3600) . ' hours';
        return 'Closes soon';
    }
}
