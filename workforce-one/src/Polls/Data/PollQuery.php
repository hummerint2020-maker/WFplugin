<?php
namespace WorkforceOne\Polls\Data;

if (!defined('ABSPATH')) exit;

/** What the polls' pages and files read (3.31.238): a fixed number of queries for a page, whatever is on it. Times are site times. */
interface PollQuery
{
    /** forEmployee(): every open poll, and past ones up to this many rows in all. */
    public const FIRST = 60;

    /** @return array<string,int> state => how many polls */
    public function counts(string $now): array;
    /** wp-admin: open, scheduled, hidden, closed, archived, the newest first in each. $state '' = all. @return list<object> */
    public function page(string $state, string $now, int $limit, int $offset): array;
    public function one(int $id): ?object;
    /** The polls an employee can see, with answered (their votes) and open_now: every open one first, then the past ones, the newest first. @return list<object> */
    public function forEmployee(int $employee, int $department, string $now, bool $upToDate): array;
    /** Only the past ones. @return list<object> */
    public function past(int $employee, int $department, string $now, int $limit, int $offset): array;
    /** @param list<int> $polls @return array<int,list<object>> poll => its choices: id, option_text */
    public function choices(array $polls): array;
    /** @param list<int> $polls @return array<int,array<int,int>> poll => choice => votes (a choice that is not there any more too) */
    public function tallies(array $polls): array;
    /** @param list<int> $polls @return array<int,int> poll => the employee's choice */
    public function mine(array $polls, int $employee): array;
    /** Votes of the people a poll is for now: active, and of its department. @param list<int> $polls @return array<int,int> */
    public function votedNow(array $polls): array;
    /** Active employees: 0 => all, department => its own. @return array<int,int> */
    public function audiences(): array;
    /** @param list<int> $polls @return array<int,array<string,int>> poll => state of the notification => people */
    public function told(array $polls): array;
    /** Every vote of a poll with who and what, by name; an employee or a choice that is gone is null. @return list<object> option_id, option_text, name, domain_name, voted_at */
    public function voters(int $poll): array;
    /** The Audit Log's rows about each poll: the numbers of its creation, its first vote and its last save. @return array<int,array{0:int,1:int,2:int}>|null null: not read */
    public function trail(): ?array;
    /**
     * For the Audit Log page: leaves out the rows that say who voted in an anonymous poll, or in one that may have been anonymous then. $known false: not known of any.
     * @param string $a the alias of the log's table @return array{0:string,1:list<string>} a condition and its arguments
     */
    public function hiddenVotes(string $a, bool $known): array;
}
