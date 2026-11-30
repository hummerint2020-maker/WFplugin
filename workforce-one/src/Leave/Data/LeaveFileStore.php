<?php
namespace WorkforceOne\Leave\Data;

if (!defined('ABSPATH')) exit;

/**
 * The files attached to leave requests (3.31.174, docs/tasks/leave-attachments.md §1.2). A deleted file keeps its row (deleted_at,
 * deleted_why), so a request can say its file was deleted. The table is made only when the feature is first turned on; before
 * that every read is empty.
 */
interface LeaveFileStore
{
    public function exists(): bool;

    public function ensureSchema(): bool;

    /** One file (deleted ones too), or null. */
    public function get(int $id): ?object;

    /** Every file of these requests, deleted ones too, oldest first. @param array<int,int> $leaveIds @return array<int,list<object>> by request id */
    public function forLeaves(array $leaveIds): array;

    /** How many files a request has (not deleted). */
    public function countLive(int $leaveId): int;

    /** @param array<int,int> $leaveIds @return array<int,int> request id => files (not deleted); requests with none are left out */
    public function countsLive(array $leaveIds): array;

    /** @param array<string,mixed> $row @return int the new id, 0 on failure */
    public function insert(array $row): int;

    /** Marks one file deleted (once). */
    public function markDeleted(int $id, string $why, int $by, string $at): bool;

    /**
     * The leave requests that have (or had) files, newest first, for the HR page (owner 2026-11-30): $employeeId 0 = everyone,
     * $month 'Y-m' or '' (leaves touching that month). Each row: the request with its type's name.
     * @return array{rows:list<object>,total:int}
     */
    public function leavesWithFiles(int $employeeId, string $month, int $limit, int $offset): array;

    /**
     * Files whose request is no longer waiting and whose leave ended before $cutoff (Y-m-d), oldest first.
     * @return list<object>
     */
    public function due(string $cutoff, int $limit): array;
}
