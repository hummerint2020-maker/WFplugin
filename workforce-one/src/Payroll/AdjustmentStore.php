<?php
namespace WorkforceOne\Payroll;

if (!defined('ABSPATH')) exit;

/** The bonuses and deductions of a month, as ClosedMonthCarry needs them (3.31.235). */
interface AdjustmentStore
{
    /** @return list<string>|null the closed months after $month, in order; null = could not be read */
    public function closedAfter(string $month): ?array;

    /** @return list<string>|null the reasons of an employee's adjustments that begin like this, of any month; null = could not be read */
    public function reasons(int $employeeId, string $begins): ?array;

    public function add(int $employeeId, string $month, string $kind, float $amount, string $reason, int $by, string $at): bool;
}
