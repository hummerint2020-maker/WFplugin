<?php
namespace WorkforceOne\DayOffWork\Data;

if (!defined('ABSPATH')) exit;

/** The requests to work on a day off (ews_day_off_requests, 3.31.237). Rows are objects with the table's columns. */
interface DayOffRequestStore
{
    /** @param array<string,mixed> $row @return int its id, 0 on failure (see lastWasDuplicate) */
    public function insert(array $row): int;

    /** The last insert() failed because the person has a live request for that day. */
    public function lastWasDuplicate(): bool;

    public function find(int $id): ?object;

    /** The row, locked until the transaction ends (not on SQLite). */
    public function lock(int $id): ?object;

    /**
     * Changes the request only while it is in one of these states. @param string[] $from @param array<string,mixed> $set
     * @return int|false rows changed
     */
    public function claim(int $id, array $from, array $set);

    /** The approved request of a person on a day, or null. */
    public function approvedOn(int $employeeId, string $date): ?object;

    /** @param int[]|null $employeeIds null: everybody @return object[]|null the approved requests of these days; null on a database error */
    public function approvedBetween(?array $employeeIds, string $from, string $to): ?array;

    /** @param int[] $employeeIds @return object[] the live requests of these people and days */
    public function liveBetween(array $employeeIds, string $from, string $to): array;

    /** @return object[] a person's requests, newest first */
    public function ofEmployee(int $employeeId, int $limit): array;

    /** @return object[] what a manager asked others for, newest first */
    public function askedBy(int $userId, int $limit): array;

    /** @return object[] waiting for a level, oldest first */
    public function pending(int $limit): array;

    /** @return object[] those in these states, oldest day first. @param string[] $states */
    public function inState(array $states, int $limit): array;

    /** @return object[] asked, waiting or approved for this day or later, and not worked yet; the nearest day first */
    public function openFrom(string $date, int $limit): array;

    /** @return object[] not decided although the day is before this one */
    public function undecidedBefore(string $date, int $limit): array;

    /** @return object[] approved, the day before this one, not settled yet */
    public function unsettledBefore(string $date, int $limit): array;

    /** @return object[] approved, this day or later */
    public function approvedFrom(string $date, int $limit): array;

    /** @return object[] approved days of the last weeks that earned nothing (short, or no Sign Out), newest first. @param int[]|null $employeeIds null: everybody */
    public function notEarned(string $from, ?array $employeeIds, int $limit): array;

    /** @return array<string,int> state => requests, of those not over: asked, pending, and approved from this day on without an outcome */
    public function openCounts(string $today): array;
}
