<?php
namespace WorkforceOne\Schedule\Data;

if (!defined('ABSPATH')) exit;

use WorkforceOne\Schedule\PlannerPrefs;

/** SQL adapter for the schedule planner's people (3.31.168). Each save upserts only its own columns. */
final class WordPressPlannerPeopleStore implements PlannerPeopleStore
{
    /** @var \wpdb */
    private $db;
    /** @var string */
    private $table;
    /** @var bool|null */
    private $exists = null;

    public function __construct(\wpdb $db)
    {
        $this->db = $db;
        $this->table = $db->prefix . 'ews_planner_people';
    }

    public function exists(): bool
    {
        if ($this->exists === null) $this->exists = (string) $this->db->get_var($this->db->prepare('SHOW TABLES LIKE %s', $this->table)) === $this->table;
        return $this->exists;
    }

    public function all(): array
    {
        if (!$this->exists()) return [];
        $out = [];
        foreach ((array) $this->db->get_results("SELECT employee_id,office_days,prefs FROM {$this->table}") as $r) {
            $out[(int) $r->employee_id] = ['office_days' => $r->office_days === null ? null : (int) $r->office_days, 'prefs' => (string) $r->prefs];
        }
        return $out;
    }

    public function one(int $employeeId): ?array
    {
        if (!$this->exists()) return null;
        $r = $this->db->get_row($this->db->prepare("SELECT office_days,prefs FROM {$this->table} WHERE employee_id=%d", $employeeId));
        return $r ? ['office_days' => $r->office_days === null ? null : (int) $r->office_days, 'prefs' => (string) $r->prefs] : null;
    }

    public function savePrefs(int $employeeId, string $prefs, int $by, string $at): bool
    {
        $this->ensureSchema();
        return $this->db->query($this->db->prepare(
            "INSERT INTO {$this->table} (employee_id,prefs,prefs_by,prefs_at) VALUES (%d,%s,%d,%s) ON DUPLICATE KEY UPDATE prefs=VALUES(prefs),prefs_by=VALUES(prefs_by),prefs_at=VALUES(prefs_at)",
            $employeeId, $prefs, $by, $at)) !== false;
    }

    public function saveOfficeDays(int $employeeId, ?int $days, int $by, string $at): bool
    {
        $this->ensureSchema();
        if ($days === null) {
            return $this->db->query($this->db->prepare(
                "INSERT INTO {$this->table} (employee_id,prefs,office_days,days_by,days_at) VALUES (%d,%s,NULL,%d,%s) ON DUPLICATE KEY UPDATE office_days=NULL,days_by=VALUES(days_by),days_at=VALUES(days_at)",
                $employeeId, PlannerPrefs::NONE, $by, $at)) !== false;
        }
        return $this->db->query($this->db->prepare(
            "INSERT INTO {$this->table} (employee_id,prefs,office_days,days_by,days_at) VALUES (%d,%s,%d,%d,%s) ON DUPLICATE KEY UPDATE office_days=VALUES(office_days),days_by=VALUES(days_by),days_at=VALUES(days_at)",
            $employeeId, PlannerPrefs::NONE, $days, $by, $at)) !== false;
    }

    public function ensureSchema(): void
    {
        if ($this->exists()) return;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $charset = $this->db->get_charset_collate();
        dbDelta("CREATE TABLE {$this->table} (
employee_id BIGINT UNSIGNED NOT NULL,
office_days TINYINT UNSIGNED NULL,
prefs CHAR(7) NOT NULL DEFAULT '-------',
prefs_by BIGINT UNSIGNED NULL,
prefs_at DATETIME NULL,
days_by BIGINT UNSIGNED NULL,
days_at DATETIME NULL,
PRIMARY KEY  (employee_id)
) $charset;");
        $this->exists = null;
    }
}
