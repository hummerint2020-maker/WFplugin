<?php
namespace WorkforceOne\DayOffWork\Data;

use WorkforceOne\DayOffWork\DayOffRules;

if (!defined('ABSPATH')) exit;

/** SQL adapter of DayOffRequestStore (3.31.237). The table follows the prefix of the container. */
final class WordPressDayOffRequestStore implements DayOffRequestStore
{
    /** @var \wpdb */
    private $db;
    /** @var string */
    private $t;
    /** @var bool */
    private $duplicate = false;

    public function __construct(\wpdb $db)
    {
        $this->db = $db;
        $this->t = $db->prefix . 'ews_day_off_requests';
    }

    private function lockSql(): string
    {
        return (defined('DB_ENGINE') && DB_ENGINE === 'sqlite') ? '' : ' FOR UPDATE';
    }

    /** @param string[]|int[] $values */
    private static function marks(array $values, string $mark): string
    {
        return implode(',', array_fill(0, count($values), $mark));
    }

    public function insert(array $row): int
    {
        $this->duplicate = false;
        $quiet = $this->db->suppress_errors(true);
        $ok = $this->db->insert($this->t, $row);
        $this->db->suppress_errors($quiet);
        if ($ok === false) {
            $this->duplicate = stripos((string) $this->db->last_error, 'Duplicate') !== false || stripos((string) $this->db->last_error, 'UNIQUE') !== false;
            return 0;
        }
        return (int) $this->db->insert_id;
    }

    public function lastWasDuplicate(): bool
    {
        return $this->duplicate;
    }

    public function find(int $id): ?object
    {
        $r = $this->db->get_row($this->db->prepare('SELECT * FROM %i WHERE id=%d', $this->t, $id));
        return is_object($r) ? $r : null;
    }

    public function lock(int $id): ?object
    {
        $r = $this->db->get_row($this->db->prepare('SELECT * FROM %i WHERE id=%d LIMIT 1' . $this->lockSql(), $this->t, $id));
        return is_object($r) ? $r : null;
    }

    public function claim(int $id, array $from, array $set)
    {
        $cols = [];
        $values = [$this->t];
        foreach ($set as $k => $v) {
            if ($v === null) { $cols[] = "{$k}=NULL"; continue; }
            $cols[] = $k . '=' . (is_int($v) ? '%d' : '%s');
            $values[] = $v;
        }
        $values[] = $id;
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders -- the columns are the service's own names; every value goes to prepare()
        $n = $this->db->query($this->db->prepare('UPDATE %i SET ' . implode(',', $cols) . ' WHERE id=%d AND status IN (' . self::marks($from, '%s') . ')', array_merge($values, $from)));
        return $n === false ? false : (int) $n;
    }

    /** @param list<mixed> $values @return object[] */
    private function rows(string $where, array $values): array
    {
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders -- $where is this class's own text; every value goes to prepare()
        return (array) $this->db->get_results($this->db->prepare('SELECT * FROM %i WHERE ' . $where, array_merge([$this->t], $values)));
    }

    public function approvedOn(int $employeeId, string $date): ?object
    {
        $r = $this->rows("employee_id=%d AND work_date=%s AND status='approved' ORDER BY id DESC LIMIT 1", [$employeeId, $date]);
        return $r[0] ?? null;
    }

    public function approvedBetween(?array $employeeIds, string $from, string $to): ?array
    {
        if ($employeeIds === []) return [];
        $this->db->last_error = '';
        $r = $this->rows("status='approved' AND work_date BETWEEN %s AND %s" . ($employeeIds === null ? '' : ' AND employee_id IN (' . self::marks($employeeIds, '%d') . ')') . ' ORDER BY id', array_merge([$from, $to], array_map('intval', (array) $employeeIds)));
        return $this->db->last_error !== '' ? null : $r;
    }

    public function liveBetween(array $employeeIds, string $from, string $to): array
    {
        if (!$employeeIds) return [];
        return $this->rows('work_date BETWEEN %s AND %s AND status IN (' . self::marks(DayOffRules::LIVE, '%s') . ') AND employee_id IN (' . self::marks($employeeIds, '%d') . ') ORDER BY work_date,id',
            array_merge([$from, $to], DayOffRules::LIVE, array_map('intval', $employeeIds)));
    }

    public function ofEmployee(int $employeeId, int $limit): array
    {
        return $this->rows('employee_id=%d ORDER BY id DESC LIMIT %d', [$employeeId, $limit]);
    }

    public function askedBy(int $userId, int $limit): array
    {
        return $this->rows("requested_by=%d AND source='manager' ORDER BY id DESC LIMIT %d", [$userId, $limit]);
    }

    public function pending(int $limit): array
    {
        return $this->rows("status='pending' ORDER BY requested_at,id LIMIT %d", [$limit]);
    }

    public function inState(array $states, int $limit): array
    {
        return $this->rows('status IN (' . self::marks($states, '%s') . ') ORDER BY work_date,id LIMIT %d', array_merge($states, [$limit]));
    }

    public function openFrom(string $date, int $limit): array
    {
        return $this->rows('status IN (' . self::marks(DayOffRules::LIVE, '%s') . ') AND work_date>=%s AND outcome IS NULL ORDER BY work_date,id LIMIT %d', array_merge(DayOffRules::LIVE, [$date, $limit]));
    }

    public function undecidedBefore(string $date, int $limit): array
    {
        return $this->rows('status IN (' . self::marks(DayOffRules::WAITING, '%s') . ') AND work_date<%s ORDER BY work_date,id LIMIT %d', array_merge(DayOffRules::WAITING, [$date, $limit]));
    }

    public function unsettledBefore(string $date, int $limit): array
    {
        return $this->rows("status='approved' AND work_date<%s AND settled_at IS NULL ORDER BY work_date,id LIMIT %d", [$date, $limit]);
    }

    public function approvedFrom(string $date, int $limit): array
    {
        return $this->rows("status='approved' AND work_date>=%s ORDER BY work_date,id LIMIT %d", [$date, $limit]);
    }

    public function notEarned(string $from, ?array $employeeIds, int $limit): array
    {
        if ($employeeIds === []) return [];
        return $this->rows("status='approved' AND work_date>=%s AND outcome IN ('short','open')" . ($employeeIds === null ? '' : ' AND employee_id IN (' . self::marks($employeeIds, '%d') . ')') . ' ORDER BY work_date DESC,id DESC LIMIT %d',
            array_merge([$from], $employeeIds === null ? [] : array_map('intval', $employeeIds), [$limit]));
    }

    public function openCounts(string $today): array
    {
        $out = ['asked' => 0, 'pending' => 0, 'approved' => 0];
        foreach ((array) $this->db->get_results($this->db->prepare("SELECT status,COUNT(*) n FROM %i WHERE status IN ('asked','pending') OR (status='approved' AND work_date>=%s AND outcome IS NULL) GROUP BY status", $this->t, $today)) as $r) $out[(string) $r->status] = (int) $r->n;
        return $out;
    }
}
