<?php
namespace WorkforceOne\Payroll;

if (!defined('ABSPATH')) exit;

/** What ClosedMonthCarry reaches in the plugin (3.31.235): the clock, the payroll lock and an employee's pay. */
interface ClosedMonthPorts
{
    /** The month it is now, 'Y-m'. */
    public function thisMonth(): string;
    public function now(): string;
    public function actorId(): int;
    public function name(int $employeeId): string;
    /** @return list<string>|null the closed months ('Y-m') between two days; null = could not be read, so nobody knows */
    public function closedMonths(string $from, string $to): ?array;
    /** @return float|null|false the pay before the advance of a closed month, worked out now; null = no pay that month; false = could not be read */
    public function pay(int $employeeId, string $month);
    /** Whether an open month pays them: somebody who left before it is not in it. @return bool|null null = could not be read */
    public function paidIn(int $employeeId, string $month): ?bool;
    /** Whether the closed month has a payslip of theirs. @return bool|null null = could not be read */
    public function hasPayslip(int $employeeId, string $month): ?bool;
    /** Whether the plugin's tables are up to date: making one would end an open transaction. */
    public function schemaReady(): bool;
    /** Runs $fn under the lock of closing a month. @return mixed what it returned, or $busy when somebody else has it for longer than $wait seconds */
    public function lock(callable $fn, string $busy, int $wait);
}
