<?php
namespace WorkforceOne\Schedule\Data;

if (!defined('ABSPATH')) exit;

/**
 * The schedule planner's people (3.31.170): each employee's own number of office days (set by an administrator) and the days
 * they prefer (set in the app). One row per employee that has either; the table exists once the planner was turned on.
 */
interface PlannerPeopleStore
{
    /** @return array<int,array{office_days:int|null,prefs:string}> employee id => row; [] when the table is missing */
    public function all(): array;

    /** @return array{office_days:int|null,prefs:string}|null */
    public function one(int $employeeId): ?array;

    /** Only the preferences change. */
    public function savePrefs(int $employeeId, string $prefs, int $by, string $at): bool;

    /** Only the number changes (null = the company's). */
    public function saveOfficeDays(int $employeeId, ?int $days, int $by, string $at): bool;

    public function ensureSchema(): void;

    public function exists(): bool;
}
