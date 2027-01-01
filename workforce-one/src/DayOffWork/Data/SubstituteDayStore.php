<?php
namespace WorkforceOne\DayOffWork\Data;

if (!defined('ABSPATH')) exit;

/** The earned substitute days (ews_substitute_days, 3.31.237): one row a day, the only truth about them. */
interface SubstituteDayStore
{
    public const FREE = 'free';
    public const HELD = 'held';        // by a leave still waiting
    public const USED = 'used';        // by an approved leave
    public const EXPIRED = 'expired';
    public const REMOVED = 'removed';

    /** @param array<string,mixed> $row @return int its id, 0 on failure */
    public function insert(array $row): int;

    public function find(int $id): ?object;

    /** The row, locked until the transaction ends (not on SQLite). */
    public function lock(int $id): ?object;

    /** The day a request earned, locked until the transaction ends; null when there is none. */
    public function lockByRequest(int $requestId): ?object;

    /** @return object[]|null a person's free days, nearest end first, locked; null on a database error */
    public function lockFree(int $employeeId): ?array;

    /** @return object[]|null the days a leave holds or used, locked; null on a database error */
    public function lockOfLeave(int $leaveId): ?array;

    /** Changes the day only while it is in one of these states. @param string[] $from @param array<string,mixed> $set @return int|false rows changed */
    public function change(int $id, array $from, array $set);

    /** A free day whose last day is before $today becomes expired; not one HR gave more time meanwhile. @return int|false rows changed */
    public function expire(int $id, string $today, string $now);

    /** @return object[] a person's days, newest worked first */
    public function ofEmployee(int $employeeId, int $limit): array;

    /** @param int[] $employeeIds @return array<int,array{free:int,first:string}> the days that can be taken on this day or later, and the nearest end */
    public function free(array $employeeIds, string $today): array;

    /** @return object[] free days whose last day is before this one */
    public function overdue(string $today, int $limit): array;

    /** @return object[] free days that end between the two and nobody was reminded of */
    public function toRemind(string $from, string $to, int $limit): array;

    /** @param int[]|null $employeeIds null: everybody @return array{free:int,ending:int,check:int} ending: free, until $soon */
    public function totals(string $today, string $soon, ?array $employeeIds): array;

    /**
     * HR's list, nearest end first. @param int[]|null $employeeIds null: everybody @param string $state '' every state but removed | a state | ending | check
     * @return array{rows:object[],total:int}
     */
    public function page(?array $employeeIds, string $state, string $today, string $soon, int $limit, int $offset): array;
}
