<?php
namespace WorkforceOne\Polls\Data;

if (!defined('ABSPATH')) exit;

/** SQL adapter for PollQuery (3.31.238). SELECT only. */
final class WordPressPollQuery implements PollQuery
{
    /** PollRules::state() in SQL: %s is the time now, twice. */
    private const STATE = "CASE WHEN p.status='archived' THEN 'archived' WHEN p.status='closed' THEN 'closed' WHEN p.status<>'active' THEN 'hidden' WHEN p.starts_at>%s THEN 'scheduled' WHEN p.ends_at<%s THEN 'closed' ELSE 'open' END";

    /** @var \wpdb */
    private $db;

    public function __construct(\wpdb $db)
    {
        $this->db = $db;
    }

    private function t(string $name): string { return $this->db->prefix . 'ews_' . $name; }

    /** @param list<mixed> $args @param list<int> $ids @return list<object> */
    private function rows(string $sql, array $args, array $ids = []): array
    {
        $sql = str_replace('{ids}', implode(',', array_fill(0, max(1, count($ids)), '%d')), $sql);
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- fixed text of this class with one %d for each id
        return array_values((array) $this->db->get_results($this->db->prepare($sql, array_merge($args, $ids))));
    }

    public function counts(string $now): array
    {
        $out = ['open' => 0, 'scheduled' => 0, 'hidden' => 0, 'closed' => 0, 'archived' => 0];
        foreach ($this->rows('SELECT ' . self::STATE . ' state,COUNT(*) n FROM %i p GROUP BY state', [$now, $now, $this->t('polls')]) as $r) $out[(string) $r->state] = (int) $r->n;
        return $out;
    }

    public function page(string $state, string $now, int $limit, int $offset): array
    {
        $order = "CASE x.state WHEN 'open' THEN 1 WHEN 'scheduled' THEN 2 WHEN 'hidden' THEN 3 WHEN 'closed' THEN 4 ELSE 5 END";
        return $this->rows('SELECT x.* FROM (SELECT p.*,' . self::STATE . " state FROM %i p) x WHERE (%s='' OR x.state=%s) ORDER BY {$order},x.id DESC LIMIT %d OFFSET %d", [$now, $now, $this->t('polls'), $state, $state, $limit, $offset]);
    }

    public function one(int $id): ?object
    {
        return $this->rows('SELECT * FROM %i WHERE id=%d', [$this->t('polls'), $id])[0] ?? null;
    }

    public function forEmployee(int $employee, int $department, string $now, bool $upToDate): array
    {
        $seen = $upToDate ? 'AND p.unseen=0' : '';   // a column of 3.31.238
        $sql = "SELECT p.*,(SELECT COUNT(*) FROM %i v WHERE v.poll_id=p.id AND v.employee_id=%d) answered,CASE WHEN p.status='active' AND (p.ends_at IS NULL OR p.ends_at>=%s) THEN 1 ELSE 0 END open_now
            FROM %i p WHERE p.status IN ('active','closed','archived') {$seen} AND (p.status<>'active' OR p.starts_at IS NULL OR p.starts_at<=%s) AND (p.audience_department_id IS NULL OR p.audience_department_id=%d)
            ORDER BY open_now DESC,p.id DESC LIMIT %d";
        $args = [$this->t('poll_votes'), $employee, $now, $this->t('polls'), $now, $department];
        $rows = $this->rows($sql, array_merge($args, [self::FIRST]));
        if (count($rows) === self::FIRST && (int) end($rows)->open_now) $rows = $this->rows($sql, array_merge($args, [100000]));   // more than 60 open at once
        return $rows;
    }

    public function past(int $employee, int $department, string $now, int $limit, int $offset): array
    {
        return $this->rows("SELECT p.*,(SELECT COUNT(*) FROM %i v WHERE v.poll_id=p.id AND v.employee_id=%d) answered,0 open_now FROM %i p
            WHERE (p.status IN ('closed','archived') OR (p.status='active' AND p.ends_at<%s AND (p.starts_at IS NULL OR p.starts_at<=%s))) AND p.unseen=0 AND (p.audience_department_id IS NULL OR p.audience_department_id=%d)
            ORDER BY p.id DESC LIMIT %d OFFSET %d", [$this->t('poll_votes'), $employee, $this->t('polls'), $now, $now, $department, $limit, $offset]);
    }

    public function choices(array $polls): array
    {
        $out = array_fill_keys($polls, []);
        foreach ($polls ? $this->rows('SELECT id,poll_id,option_text FROM %i WHERE poll_id IN ({ids}) ORDER BY poll_id,sort_order ASC,id ASC', [$this->t('poll_options')], $polls) : [] as $r) $out[(int) $r->poll_id][] = $r;
        return $out;
    }

    public function tallies(array $polls): array
    {
        $out = array_fill_keys($polls, []);
        foreach ($polls ? $this->rows('SELECT poll_id,option_id,COUNT(*) n FROM %i WHERE poll_id IN ({ids}) GROUP BY poll_id,option_id', [$this->t('poll_votes')], $polls) : [] as $r) $out[(int) $r->poll_id][(int) $r->option_id] = (int) $r->n;
        return $out;
    }

    public function mine(array $polls, int $employee): array
    {
        $out = [];
        foreach ($polls ? $this->rows('SELECT poll_id,option_id FROM %i WHERE employee_id=%d AND poll_id IN ({ids})', [$this->t('poll_votes'), $employee], $polls) : [] as $r) $out[(int) $r->poll_id] = (int) $r->option_id;
        return $out;
    }

    public function votedNow(array $polls): array
    {
        $out = array_fill_keys($polls, 0);
        foreach ($polls ? $this->rows('SELECT v.poll_id,COUNT(*) n FROM %i v INNER JOIN %i p ON p.id=v.poll_id INNER JOIN %i e ON e.id=v.employee_id AND e.active=1
            WHERE (p.audience_department_id IS NULL OR p.audience_department_id=0 OR e.department_id=p.audience_department_id) AND v.poll_id IN ({ids}) GROUP BY v.poll_id', [$this->t('poll_votes'), $this->t('polls'), $this->t('employees')], $polls) : [] as $r) $out[(int) $r->poll_id] = (int) $r->n;
        return $out;
    }

    public function audiences(): array
    {
        $out = [0 => 0];
        foreach ($this->rows('SELECT COALESCE(department_id,0) d,COUNT(*) n FROM %i WHERE active=1 GROUP BY d', [$this->t('employees')]) as $r) {
            if ((int) $r->d) $out[(int) $r->d] = (int) $r->n;
            $out[0] += (int) $r->n;
        }
        return $out;
    }

    public function told(array $polls): array
    {
        $out = [];
        foreach ($polls ? $this->rows('SELECT poll_id,state,COUNT(*) n FROM %i WHERE poll_id IN ({ids}) GROUP BY poll_id,state', [$this->t('poll_notices')], $polls) : [] as $r) $out[(int) $r->poll_id][(string) $r->state] = (int) $r->n;
        return $out;
    }

    public function voters(int $poll): array
    {
        return $this->rows('SELECT v.option_id,o.option_text,e.name,e.domain_name,v.voted_at FROM %i v LEFT JOIN %i e ON e.id=v.employee_id LEFT JOIN %i o ON o.id=v.option_id AND o.poll_id=v.poll_id WHERE v.poll_id=%d ORDER BY e.name ASC,v.id ASC',
            [$this->t('poll_votes'), $this->t('employees'), $this->t('poll_options'), $poll]);
    }

    public function trail(): ?array
    {
        $out = [];
        foreach ($this->rows("SELECT entity_id,MIN(CASE WHEN action='poll_saved' AND details LIKE %s THEN id END) made,MIN(CASE WHEN action='poll_vote' THEN id END) voted,MAX(CASE WHEN action='poll_saved' AND details LIKE %s THEN id END) saved
            FROM %i WHERE entity='poll' GROUP BY entity_id", ['Created%', 'Updated%', $this->t('audit_log')]) as $r) $out[(int) $r->entity_id] = [(int) $r->made, (int) $r->voted, (int) $r->saved];
        return (string) $this->db->last_error === '' ? $out : null;
    }

    public function hiddenVotes(string $a, bool $known): array
    {
        $rows = "{$a}.entity='poll' AND {$a}.action IN ('poll_vote','poll_vote_changed')";
        return $known ? ["NOT ({$rows} AND NOT EXISTS (SELECT 1 FROM %i pq WHERE pq.id={$a}.entity_id AND pq.anonymous=0 AND pq.names_withheld=0))", [$this->t('polls')]] : ["NOT ({$rows})", []];
    }
}
