<?php
namespace WorkforceOne\Leave\Data;

if (!defined('ABSPATH')) exit;

/**
 * The leave balances as the carried days need them (3.31.234). A read answers false when it could not be done, null when there is no such row. The locking
 * reads hold the row until the transaction ends and see what was saved last (on SQLite: plain reads).
 */
interface LeaveCarryStore
{
    /** @return object|null|false the leave type */
    public function type(int $id);

    /** @return object|null|false the balance of a year */
    public function find(int $employeeId, int $typeId, int $year);

    /** @return object|null|false the newest balance before a year */
    public function before(int $employeeId, int $typeId, int $year);

    /** @return object|null|false */
    public function byId(int $id);

    /** @return object|null|false */
    public function lock(int $id);

    /** @return object|null|false */
    public function lockYear(int $employeeId, int $typeId, int $year);

    /** A new year's balance; nothing when somebody else has just made it. @param array{cap:?float,extra:float} $choice CarryRules::choice() @return bool false: not saved */
    public function insert(int $employeeId, int $typeId, int $year, float $entitlement, float $carried, array $choice): bool;

    /** What HR wrote. @param array{cap:?float,extra:float}|null $choice null: HR's choice stays as it is */
    public function write(int $id, float $entitlement, float $carried, ?array $choice, string $at): bool;

    /** The carried days, and the total with them, moved by $days (either way). */
    public function moveCarried(int $id, float $days, string $at): bool;

    /** @param array{cap:?float,extra:float} $choice */
    public function keep(int $id, array $choice, string $at): bool;
}
