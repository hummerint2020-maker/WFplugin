<?php
namespace WorkforceOne\Leave\Data;

if (!defined('ABSPATH')) exit;

/** SQL adapter for LeaveCarryQuery (3.31.233): reads only. */
final class WordPressLeaveCarryQuery implements LeaveCarryQuery
{
    /** @var \wpdb */
    private $db;
    /** @var string */
    private $employees;

    public function __construct(\wpdb $db, string $employees)
    {
        $this->db = $db;
        $this->employees = $employees;
    }

    public function pairs(array $typeIds, int $year): array
    {
        $ids = implode(',', array_map('intval', $typeIds));
        if ($ids === '') return [];
        $balances = $this->db->prefix . 'ews_leave_balances';
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $ids are whole numbers
        return (array) $this->db->get_results($this->db->prepare("SELECT b.*,e.name employee_name,t.name type_name,p.entitlement prev_entitlement,p.used prev_used,p.pending prev_pending FROM %i b
             JOIN %i p ON p.employee_id=b.employee_id AND p.leave_type_id=b.leave_type_id AND p.leave_year=b.leave_year-1
             JOIN %i e ON e.id=b.employee_id AND e.active=1
             JOIN %i t ON t.id=b.leave_type_id
             WHERE b.leave_year=%d AND b.carry_cap IS NULL AND b.carry_extra=0 AND b.leave_type_id IN ({$ids}) ORDER BY e.name ASC,t.name ASC",
            $balances, $balances, $this->employees, $this->db->prefix . 'ews_leave_types', $year));
    }
}
