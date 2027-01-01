<?php
namespace WorkforceOne\Payroll\Data;

use WorkforceOne\Payroll\AdjustmentStore;

if (!defined('ABSPATH')) exit;

final class WordPressAdjustmentStore implements AdjustmentStore
{
    /** @var \wpdb */
    private $db;

    public function __construct(\wpdb $db)
    {
        $this->db = $db;
    }

    public function closedAfter(string $month): ?array
    {
        return $this->column($this->db->prepare('SELECT month FROM %i WHERE month>%s ORDER BY month', $this->db->prefix . 'ews_payroll_runs', $month));
    }

    public function reasons(int $employeeId, string $begins): ?array
    {
        return $this->column($this->db->prepare('SELECT reason FROM %i WHERE employee_id=%d AND reason LIKE %s', $this->adjustments(), $employeeId, $this->db->esc_like($begins) . '%'));
    }

    public function add(int $employeeId, string $month, string $kind, float $amount, string $reason, int $by, string $at): bool
    {
        return $this->db->insert($this->adjustments(), ['employee_id' => $employeeId, 'month' => $month, 'kind' => $kind, 'amount' => $amount, 'reason' => $reason, 'created_by' => $by, 'created_at' => $at],
            ['%d', '%s', '%s', '%f', '%s', '%d', '%s']) === 1;
    }

    private function adjustments(): string
    {
        return $this->db->prefix . 'ews_pay_adjustments';
    }

    /** @return list<string>|null */
    private function column(string $sql): ?array
    {
        $rows = (array) $this->db->get_col($sql);
        return $this->db->last_error === '' ? array_values(array_map('strval', $rows)) : null;
    }
}
