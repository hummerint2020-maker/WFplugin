<?php
namespace WorkforceOne\Polls\Data;

use WorkforceOne\Platform\SaveBroken;

if (!defined('ABSPATH')) exit;

/**
 * The polls' own tables (3.31.238, docs/tasks/polls-hardening.md): polls, choices, votes, and who is still to be told.
 *
 * The reads named here are part of a save: one that failed, for whatever reason, throws SaveBroken, which WholeSave::run() answers with "not saved". So none of
 * them is ever taken for "nobody voted" or "no such poll". The has…() ones are asked after a COMMIT without an answer, and do not throw.
 */
interface PollStore
{
    /** The poll's row, held until the save ends: every write of a poll begins with it. @throws SaveBroken */
    public function lock(int $id): ?object;
    /** @return array<int,string> id => text, in their order @throws SaveBroken */
    public function choices(int $poll): array;
    /** @throws SaveBroken */
    public function votes(int $poll): int;
    /** The choice this employee voted for, 0 = none. @throws SaveBroken */
    public function choiceOf(int $poll, int $employee): int;
    /** Throws when the last read, of anybody, failed. @throws SaveBroken */
    public function sure(): void;
    public function hasRev(int $poll, string $rev): bool;
    public function hasVote(int $poll, int $employee, int $choice, string $at): bool;
    public function wasTold(int $poll): bool;
    /** Whether what 3.31.238 added to the tables is there. */
    public function made(): bool;

    /** @param array<string,mixed> $row @return int its id, 0 = refused */
    public function addPoll(array $row): int;
    /** @param array<string,mixed> $set with a new rev */
    public function savePoll(int $id, array $set): bool;
    public function addChoice(int $poll, string $text, int $place): bool;
    public function placeChoice(int $id, int $place): bool;
    /** @param list<int> $ids */
    public function dropChoices(int $poll, array $ids): bool;
    public function addVote(int $poll, int $choice, int $employee, int $user, string $at): bool;
    public function changeVote(int $poll, int $employee, int $choice, string $at): bool;

    /** Open polls whose people are still to be written down. @return list<int>|null null: not read */
    public function toTell(string $now): ?array;
    /** Whether somebody of this poll is written down. @throws SaveBroken */
    public function anybody(int $poll): bool;
    /** @param list<array{0:int,1:int}> $people employee, user; the ones already there stay as they are */
    public function addPeople(int $poll, array $people, string $now, string $state = 'wait'): bool;
    public function markTold(int $poll, string $now): bool;
    /** The next poll with somebody due: in state wait (to tell) or push (to send to their phone). @param list<int> $but not these @return int|null 0 = none, null: not read */
    public function nextPoll(string $state, string $now, array $but = []): ?int;
    /** @return list<object> of one poll, the first of them @throws SaveBroken */
    public function due(int $poll, string $state, string $now, int $limit): array;
    /** Of these employees, those who voted. @param list<int> $employees @return array<int,true> @throws SaveBroken */
    public function votedAmong(int $poll, array $employees): array;
    /** @param array<string,mixed> $set */
    public function markPerson(int $id, array $set): bool;
    /** Nobody who waits is told any more. */
    public function stopPeople(int $poll, string $now): bool;
    /** It is open again: who was stopped waits again, where they were. */
    public function waitAgain(int $poll, string $now): bool;
    /** Another audience, or a later start: who was not told yet is forgotten. */
    public function forgetWaiting(int $poll): bool;
    /** Pushes that were being sent when a request stopped: nobody knows, and they are not sent again. */
    public function giveUpSending(string $now): void;
    /** When somebody is due next, null = nobody. */
    public function nextDue(): ?string;
    /** When the next poll with a notification to send begins, null = none. */
    public function nextStart(string $now): ?string;

    /** Polls whose names were not looked at since the update. @return array<int,string>|null id => named | anonymous (somebody voted in it) | '' (nobody did); null: not read */
    public function unsureNames(): ?array;
    /** @param list<int> $polls */
    public function setWithheld(array $polls, bool $withheld): bool;
}
