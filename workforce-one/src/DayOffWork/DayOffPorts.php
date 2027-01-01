<?php
namespace WorkforceOne\DayOffWork;

if (!defined('ABSPATH')) exit;

/**
 * What "Work on a day off" reaches in the rest of the plugin (3.31.237, docs/tasks/work-on-day-off.md §5): working days and holidays, the
 * schedule, leave, overtime, attendance, People, the approvals engine and the notifications. Built once, in includes/trait-services.php
 * (day_off_ports()). All words and links stay there: the services pass codes and values.
 */
interface DayOffPorts
{
    /** The switch is on. */
    public function enabled(): bool;

    /** @return array{reward:string,min_hours:float,expire_days:int,holidays:int,manager_asks:int} DayOffSettings::config() */
    public function settings(): array;

    /** Today, site time (Y-m-d). */
    public function today(): string;

    /** Now, site time (H:i). */
    public function time(): string;

    /** The person (id, name, wp_user_id), active, or null. */
    public function person(int $employeeId): ?object;

    /**
     * The facts of a day DayOffRules::refusal() asks about, but the request's own (times, reason, type, a live request).
     * @param int[] $employeeIds @return array<int,array<string,mixed>> employee id => facts
     */
    public function dayFacts(array $employeeIds, string $date): array;

    /** The schedule type exists, is active and needs a Sign In. */
    public function typeAllowed(string $type): bool;

    /** The signed-in manager may ask this person (active, in their department, not themselves). */
    public function inScope(int $employeeId): bool;

    /** $fn under the employee's lock of leave requests; $busy when it could not be taken. @param mixed $busy @return mixed */
    public function withEmployeeLock(int $employeeId, callable $fn, $busy);

    /** Runs $fn under the lock a Sign In of this person is recorded with. @param mixed $busy @return mixed what $fn returned, or $busy */
    public function withAttendanceLock(int $employeeId, callable $fn, $busy);

    /** First Sign In and last Sign Out of the day, as Payroll reads them. @return array{in:?string,out:?string}|null null on a database error */
    public function presence(int $employeeId, string $date): ?array;

    /** A request was made once: the day's readers look from now on (also while the feature is off). Before the first request is saved. @return bool whether it is really in the database */
    public function markUsed(): bool;

    /** The workflow is set (the first request sets it to one level, the line manager). Its own transaction: called before ours. */
    public function workflowReady(): bool;

    /** The approval starts, waiting for its first level (inside the caller's transaction). */
    public function startApproval(int $requestId, int $employeeId, float $hours): bool;

    public function findApproval(int $requestId): ?object;

    /** The user the open level waits for, 0 when none. */
    public function approver(int $approvalRequestId): int;

    /** @param int|null $posted the level the page showed */
    public function levelMoved(int $approvalRequestId, $posted): bool;

    public function canAct(int $approvalRequestId, bool $override): bool;

    /** @param int|null $posted @return string '' or the engine's error code (note, moved, approval…) */
    public function act(int $approvalRequestId, string $decision, string $note, $posted, bool $override): string;

    /** The level of the manager who asked, decided by their asking. @return string '' or an error code */
    public function actFor(int $approvalRequestId, int $userId, string $note): string;

    /** The open levels closed (withdrawn, or closed by the system when $closed). @return mixed true, false (database error) or 'moved' */
    public function closeApproval(int $requestId, bool $closed);

    /**
     * After COMMIT: who the event concerns is told. @param string $event asked | pending | agreed | declined | approved | rejected |
     * cancelled | closed | earned | short | open | lost | check | ending | expired | extended | removed
     * @param object $row the request, or the substitute day @param array<string,mixed> $detail
     */
    public function notify(string $event, object $row, array $detail = []): void;

    /** The person's name for the Audit Log. */
    public function personName(int $employeeId): string;

    /** The user doing it (0 for a job). */
    public function actorId(): int;
}
