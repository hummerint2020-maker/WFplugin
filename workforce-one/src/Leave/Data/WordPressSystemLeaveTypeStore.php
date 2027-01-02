<?php
namespace WorkforceOne\Leave\Data;

if (!defined('ABSPATH')) exit;

/** SQL adapter for SystemLeaveTypeStore (3.31.237): ews_leave_types only. */
final class WordPressSystemLeaveTypeStore implements SystemLeaveTypeStore
{
    /** @var \wpdb */
    private $db;
    /** @var string */
    private $t;

    public function __construct(\wpdb $db)
    {
        $this->db = $db;
        $this->t = $db->prefix . 'ews_leave_types';
    }

    public function find(string $key): ?object
    {
        $r = $this->db->get_row($this->db->prepare('SELECT * FROM %i WHERE system_key=%s ORDER BY id LIMIT 1', $this->t, $key));
        return is_object($r) ? $r : null;
    }

    public function ensure(string $key, string $name, string $other): array
    {
        $this->db->last_error = '';
        $row = $this->find($key);
        if ($this->db->last_error !== '') return ['ok' => false, 'id' => 0, 'name' => ''];
        if ($row) {
            $ok = (int) $row->active || $this->db->update($this->t, ['active' => 1], ['id' => (int) $row->id], ['%d'], ['%d']) !== false;
            return ['ok' => $ok, 'id' => 0, 'name' => ''];
        }
        if ($this->db->get_var($this->db->prepare('SELECT id FROM %i WHERE name=%s LIMIT 1', $this->t, $name))) $name = $other;
        $ok = $this->db->insert($this->t, ['name' => $name, 'annual_entitlement' => 0, 'deduct_balance' => 0, 'active' => 1, 'paid_percent' => 100, 'kind' => 'planned', 'after_days' => 0, 'carry_mode' => 'none', 'carry_max' => 0, 'system_key' => $key],
            ['%s', '%f', '%d', '%d', '%d', '%s', '%d', '%s', '%f', '%s']);
        return $ok ? ['ok' => true, 'id' => (int) $this->db->insert_id, 'name' => $name] : ['ok' => false, 'id' => 0, 'name' => ''];
    }
}
