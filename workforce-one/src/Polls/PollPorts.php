<?php
namespace WorkforceOne\Polls;

if (!defined('ABSPATH')) exit;

/** What PollService reaches in the plugin (3.31.238). Called inside a save: each reads the database as it is then, nothing remembered. */
interface PollPorts
{
    public function now(): string;
    public function actorId(): int;
    /** Whether the plugin's tables are up to date. */
    public function schemaReady(): bool;
    /** The active employee of a WordPress user: id, name, department_id. */
    public function employee(int $userId): ?object;
    public function departmentActive(int $id): bool;
    /** Who a poll is for now and can be told. @return list<array{0:int,1:int}> employee, user */
    public function audience(int $department): array;
}
