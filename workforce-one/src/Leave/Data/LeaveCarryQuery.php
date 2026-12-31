<?php
namespace WorkforceOne\Leave\Data;

if (!defined('ABSPATH')) exit;

/** The balances of a year beside those of the year before, for HR's page (3.31.233). */
interface LeaveCarryQuery
{
    /**
     * The balances of a year with those of the year before, of active employees and these types: the row, employee_name, type_name, and prev_entitlement,
     * prev_used, prev_pending. Without the ones HR kept. @param int[] $typeIds @return object[]
     */
    public function pairs(array $typeIds, int $year): array;
}
