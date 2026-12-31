<?php
namespace WorkforceOne\Leave\Data;

if (!defined('ABSPATH')) exit;

/** SQL adapter for LeaveCarryStore (3.31.233). */
final class WordPressLeaveCarryStore implements LeaveCarryStore
{
    /** @var \wpdb */
    private $db;

    public function __construct(\wpdb $db)
    {
        $this->db = $db;
    }

    /** @return object|null|false */
    private function row(string $sql)
    {
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared by the methods below
        $r = $this->db->get_row($sql);
        if (is_object($r)) return $r;
        return $this->db->last_error === '' ? null : false;
    }

    private function forUpdate(): string
    {
        return (defined('DB_ENGINE') && DB_ENGINE === 'sqlite') ? '' : ' FOR UPDATE';
    }

    private function balances(): string
    {
        return $this->db->prefix . 'ews_leave_balances';
    }

    public function type(int $id)
    {
        return $this->row($this->db->prepare('SELECT * FROM %i WHERE id=%d', $this->db->prefix . 'ews_leave_types', $id));
    }

    public function find(int $employeeId, int $typeId, int $year)
    {
        return $this->row($this->db->prepare('SELECT * FROM %i WHERE employee_id=%d AND leave_type_id=%d AND leave_year=%d LIMIT 1', $this->balances(), $employeeId, $typeId, $year));
    }

    public function before(int $employeeId, int $typeId, int $year)
    {
        return $this->row($this->db->prepare('SELECT * FROM %i WHERE employee_id=%d AND leave_type_id=%d AND leave_year<%d ORDER BY leave_year DESC LIMIT 1', $this->balances(), $employeeId, $typeId, $year));
    }

    public function byId(int $id)
    {
        return $this->row($this->db->prepare('SELECT * FROM %i WHERE id=%d', $this->balances(), $id));
    }

    public function lock(int $id)
    {
        $lock = $this->forUpdate();
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $lock is fixed text
        return $this->row($this->db->prepare("SELECT * FROM %i WHERE id=%d{$lock}", $this->balances(), $id));
    }

    public function lockYear(int $employeeId, int $typeId, int $year)
    {
        $lock = $this->forUpdate();
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $lock is fixed text
        return $this->row($this->db->prepare("SELECT * FROM %i WHERE employee_id=%d AND leave_type_id=%d AND leave_year=%d LIMIT 1{$lock}", $this->balances(), $employeeId, $typeId, $year));
    }

    public function insert(int $employeeId, int $typeId, int $year, float $entitlement, float $carried, bool $kept): bool
    {
        return $this->db->query($this->db->prepare('INSERT IGNORE INTO %i (employee_id,leave_type_id,leave_year,entitlement,used,pending,carried,carry_kept) VALUES (%d,%d,%d,%f,0,0,%f,%d)',
            $this->balances(), $employeeId, $typeId, $year, $entitlement, $carried, $kept ? 1 : 0)) !== false;
    }

    public function write(int $id, float $entitlement, float $carried, bool $kept, string $at): bool
    {
        return $this->db->update($this->balances(), ['entitlement' => $entitlement, 'carried' => $carried, 'carry_kept' => $kept ? 1 : 0, 'updated_at' => $at], ['id' => $id], ['%f', '%f', '%d', '%s'], ['%d']) !== false;
    }

    public function moveCarried(int $id, float $days, string $at): bool
    {
        return $this->db->query($this->db->prepare('UPDATE %i SET carried=carried+%f,entitlement=GREATEST(0,entitlement+%f),updated_at=%s WHERE id=%d', $this->balances(), $days, $days, $at, $id)) !== false;
    }

    public function keep(int $id, string $at): bool
    {
        return $this->db->update($this->balances(), ['carry_kept' => 1, 'updated_at' => $at], ['id' => $id], ['%d', '%s'], ['%d']) !== false;
    }
}
