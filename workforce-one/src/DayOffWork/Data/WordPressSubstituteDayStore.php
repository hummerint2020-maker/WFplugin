<?php
namespace WorkforceOne\DayOffWork\Data;

if (!defined('ABSPATH')) exit;

/** SQL adapter of SubstituteDayStore (3.31.237). The table follows the prefix of the container. */
final class WordPressSubstituteDayStore implements SubstituteDayStore
{
    /** @var \wpdb */
    private $db;
    /** @var string */
    private $t;

    public function __construct(\wpdb $db)
    {
        $this->db = $db;
        $this->t = $db->prefix . 'ews_substitute_days';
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
        return $this->db->insert($this->t, $row) === false ? 0 : (int) $this->db->insert_id;
    }

    /** @param list<mixed> $values @return object[] */
    private function rows(string $where, array $values): array
    {
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders -- $where is this class's own text; every value goes to prepare()
        return (array) $this->db->get_results($this->db->prepare('SELECT * FROM %i WHERE ' . $where, array_merge([$this->t], $values)));
    }

    /** rows(), or null when they could not be read. @param list<mixed> $values @return object[]|null */
    private function rowsOrNull(string $where, array $values): ?array
    {
        $this->db->last_error = '';
        $r = $this->rows($where, $values);
        return $this->db->last_error !== '' ? null : $r;
    }

    public function find(int $id): ?object
    {
        return $this->rows('id=%d', [$id])[0] ?? null;
    }

    public function lock(int $id): ?object
    {
        return $this->rows('id=%d' . $this->lockSql(), [$id])[0] ?? null;
    }

    public function lockByRequest(int $requestId): ?object
    {
        // By id, and only one that is there: a lock on a row that is not would hold up (or deadlock) everybody else's first Sign Out of a holiday.
        $d = $this->rows('request_id=%d', [$requestId])[0] ?? null;
        return $d ? $this->lock((int) $d->id) : null;
    }

    public function lockFree(int $employeeId): ?array
    {
        return $this->rowsOrNull("employee_id=%d AND state='free' ORDER BY expires_on,id" . $this->lockSql(), [$employeeId]);
    }

    public function lockOfLeave(int $leaveId): ?array
    {
        return $this->rowsOrNull("leave_request_id=%d AND state IN ('held','used') ORDER BY leave_date,id" . $this->lockSql(), [$leaveId]);
    }

    public function change(int $id, array $from, array $set)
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
        $n = $this->db->query($this->db->prepare('UPDATE %i SET ' . implode(',', $cols) . ' WHERE id=%d AND state IN (' . self::marks($from, '%s') . ')', array_merge($values, $from)));
        return $n === false ? false : (int) $n;
    }

    public function expire(int $id, string $today, string $now)
    {
        $n = $this->db->query($this->db->prepare("UPDATE %i SET state='expired',updated_at=%s WHERE id=%d AND state='free' AND expires_on<%s", $this->t, $now, $id, $today));
        return $n === false ? false : (int) $n;
    }

    public function ofEmployee(int $employeeId, int $limit): array
    {
        return $this->rows('employee_id=%d ORDER BY worked_date DESC,id DESC LIMIT %d', [$employeeId, $limit]);
    }

    public function free(array $employeeIds, string $today): array
    {
        if (!$employeeIds) return [];
        $out = [];
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders -- one placeholder per IN value; the values go to prepare()
        foreach ((array) $this->db->get_results($this->db->prepare("SELECT employee_id,COUNT(*) n,MIN(expires_on) first FROM %i WHERE state='free' AND expires_on>=%s AND employee_id IN (" . self::marks($employeeIds, '%d') . ') GROUP BY employee_id', array_merge([$this->t, $today], array_map('intval', $employeeIds)))) as $r)
            $out[(int) $r->employee_id] = ['free' => (int) $r->n, 'first' => (string) $r->first];
        return $out;
    }

    public function overdue(string $today, int $limit): array
    {
        return $this->rows("state='free' AND expires_on<%s ORDER BY expires_on,id LIMIT %d", [$today, $limit]);
    }

    public function toRemind(string $from, string $to, int $limit): array
    {
        return $this->rows("state='free' AND expires_on BETWEEN %s AND %s AND reminded_at IS NULL ORDER BY expires_on,id LIMIT %d", [$from, $to, $limit]);
    }

    /** @param int[]|null $ids @return array{0:string,1:int[]} */
    private static function people(?array $ids): array
    {
        if ($ids === null) return ['1=1', []];
        if (!$ids) return ['1=0', []];
        return ['employee_id IN (' . self::marks($ids, '%d') . ')', array_map('intval', $ids)];
    }

    public function totals(string $today, string $soon, ?array $employeeIds): array
    {
        [$who, $ids] = self::people($employeeIds);
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders -- one placeholder per IN value; the values go to prepare()
        $r = $this->db->get_row($this->db->prepare("SELECT SUM(state='free' AND expires_on>=%s) free,SUM(state='free' AND expires_on BETWEEN %s AND %s) ending,SUM(to_check<>'') chk FROM %i WHERE {$who}", array_merge([$today, $today, $soon, $this->t], $ids)));
        return ['free' => (int) ($r->free ?? 0), 'ending' => (int) ($r->ending ?? 0), 'check' => (int) ($r->chk ?? 0)];
    }

    public function page(?array $employeeIds, string $state, string $today, string $soon, int $limit, int $offset): array
    {
        [$who, $values] = self::people($employeeIds);
        if ($state === 'check') $who .= " AND to_check<>''";
        elseif ($state === 'ending') { $who .= " AND state='free' AND expires_on BETWEEN %s AND %s"; array_push($values, $today, $soon); }
        elseif ($state !== '') { $who .= ' AND state=%s'; $values[] = $state; }
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders -- $who is this class's own text; every value goes to prepare()
        $total = (int) $this->db->get_var($this->db->prepare('SELECT COUNT(*) FROM %i WHERE ' . $who, array_merge([$this->t], $values)));
        // What needs someone first, then what can still be taken (nearest end first), then the rest (newest first).
        $rows = $this->rows($who . " ORDER BY (to_check<>'') DESC,FIELD(state,'free','held','used','expired','removed'),CASE WHEN state='free' THEN expires_on END,worked_date DESC,id DESC LIMIT %d OFFSET %d", array_merge($values, [$limit, $offset]));
        return ['rows' => $rows, 'total' => $total];
    }
}
