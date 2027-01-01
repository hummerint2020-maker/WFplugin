<?php
namespace WorkforceOne\DailyWorkers\Data;

if (!defined('ABSPATH')) exit;

final class WordPressPayoutStore implements PayoutStore
{
    /** @var \wpdb */
    private $db;

    public function __construct(\wpdb $db)
    {
        $this->db = $db;
    }

    public function valid(int $site, string $from): array
    {
        $out = [];
        foreach ((array) $this->db->get_results($this->db->prepare('SELECT id,period_start,period_end FROM %i WHERE location_id=%d AND cancel_slot=0 AND period_end>=%s ORDER BY period_start,id', $this->payouts(), $site, $from)) as $r) {
            $out[] = ['id' => (int) $r->id, 'start' => (string) $r->period_start, 'end' => (string) $r->period_end];
        }
        return $out;
    }

    public function payout(int $id, bool $wait = false): ?object
    {
        return $wait
            ? $this->db->get_row($this->db->prepare('SELECT * FROM %i WHERE id=%d FOR UPDATE', $this->payouts(), $id))
            : $this->db->get_row($this->db->prepare('SELECT * FROM %i WHERE id=%d', $this->payouts(), $id));
    }

    public function covering(int $site, string $date): ?object
    {
        return $this->db->get_row($this->db->prepare('SELECT * FROM %i WHERE location_id=%d AND cancel_slot=0 AND period_start<=%s AND period_end>=%s ORDER BY id LIMIT 1', $this->payouts(), $site, $date, $date));
    }

    public function latest(int $site, int $most): array
    {
        return (array) $this->db->get_results($this->db->prepare('SELECT * FROM %i WHERE location_id=%d ORDER BY id DESC LIMIT %d', $this->payouts(), $site, $most));
    }

    public function cancelled(int $site, string $start, string $end): array
    {
        return (array) $this->db->get_results($this->db->prepare('SELECT * FROM %i WHERE location_id=%d AND cancel_slot<>0 AND period_start<=%s AND period_end>=%s ORDER BY id DESC LIMIT 20', $this->payouts(), $site, $end, $start));
    }

    public function lines(int $payout): array
    {
        return (array) $this->db->get_results($this->db->prepare('SELECT l.*,w.name,w.trade FROM %i l LEFT JOIN %i w ON w.id=l.worker_id WHERE l.payout_id=%d ORDER BY w.name,l.id', $this->db->prefix . 'ews_dw_lines', $this->workers(), $payout));
    }

    public function paidDays(int $payout): array
    {
        return (array) $this->db->get_results($this->db->prepare('SELECT id,worker_id,mark,daily_rate FROM %i WHERE payout_id=%d', $this->days(), $payout), ARRAY_A);
    }

    public function openDays(int $site, string $start, string $end): array
    {
        return (array) $this->db->get_results($this->db->prepare('SELECT d.id,d.worker_id,d.mark,d.extra_hours,d.amount,d.daily_rate,w.name,w.trade FROM %i d JOIN %i w ON w.id=d.worker_id WHERE d.location_id=%d AND d.work_date BETWEEN %s AND %s AND d.payout_id IS NULL ORDER BY w.name,d.worker_id',
            $this->days(), $this->workers(), $site, $start, $end), ARRAY_A);
    }

    public function owedDates(int $site, string $before, int $most): array
    {
        return array_values(array_map('strval', (array) $this->db->get_col($this->db->prepare('SELECT DISTINCT work_date FROM %i WHERE location_id=%d AND payout_id IS NULL AND amount>0 AND work_date<%s ORDER BY work_date DESC LIMIT %d', $this->days(), $site, $before, $most))));
    }

    public function hasSheet(int $site, string $date): bool
    {
        return (bool) $this->db->get_var($this->db->prepare('SELECT id FROM %i WHERE location_id=%d AND work_date=%s', $this->sheetsTable(), $site, $date));
    }

    public function sheets(int $site, string $start, string $end): array
    {
        return array_values(array_map('strval', (array) $this->db->get_col($this->db->prepare('SELECT work_date FROM %i WHERE location_id=%d AND work_date BETWEEN %s AND %s', $this->sheetsTable(), $site, $start, $end))));
    }

    public function moves(int $site, string $until): array
    {
        $out = [];
        foreach ((array) $this->db->get_results($this->db->prepare("SELECT m.id,m.worker_id,m.location_id,m.from_date FROM %i m JOIN %i w ON w.id=m.worker_id AND w.status='active' WHERE m.from_date<=%s AND m.worker_id IN (SELECT worker_id FROM %i WHERE location_id=%d AND from_date<=%s)",
            $this->movesTable(), $this->workers(), $until, $this->movesTable(), $site, $until)) as $r) {
            $out[] = ['id' => (int) $r->id, 'worker' => (int) $r->worker_id, 'site' => (int) $r->location_id, 'from' => (string) $r->from_date];
        }
        return $out;
    }

    public function records(int $site, string $start, string $end): array
    {
        $out = [];
        foreach ((array) $this->db->get_results($this->db->prepare('SELECT worker_id,work_date,location_id FROM %i WHERE work_date BETWEEN %s AND %s AND (location_id=%d OR worker_id IN (SELECT worker_id FROM %i WHERE location_id=%d))',
            $this->days(), $start, $end, $site, $this->movesTable(), $site)) as $r) {
            $out[] = ['worker' => (int) $r->worker_id, 'date' => (string) $r->work_date, 'site' => (int) $r->location_id];
        }
        return $out;
    }

    public function waiting(int $site, string $start, string $end): array
    {
        $out = [];
        foreach ((array) $this->db->get_results($this->db->prepare("SELECT c.id,d.work_date,d.worker_id FROM %i c JOIN %i d ON d.id=c.day_id WHERE c.status='pending' AND d.location_id=%d AND d.work_date BETWEEN %s AND %s AND d.payout_id IS NULL ORDER BY d.work_date,c.id",
            $this->db->prefix . 'ews_dw_changes', $this->days(), $site, $start, $end)) as $r) {
            $out[] = ['id' => (int) $r->id, 'date' => (string) $r->work_date, 'worker' => (int) $r->worker_id];
        }
        return $out;
    }

    public function names(array $workers): array
    {
        $out = [];
        foreach ($this->in('SELECT id,name FROM %i WHERE id IN (', ') ORDER BY name,id', $this->workers(), $workers) as $r) $out[(int) $r->id] = (string) $r->name;
        return $out;
    }

    public function advancesGiven(array $workers): array
    {
        $out = [];
        foreach ($this->in('SELECT worker_id,given_on d,SUM(amount) a FROM %i WHERE worker_id IN (', ') GROUP BY worker_id,given_on', $this->advances(), $workers) as $r) $out[(int) $r->worker_id][] = ['on' => (string) $r->d, 'amount' => (float) $r->a];
        return $out;
    }

    public function advancesTaken(array $workers): array
    {
        $out = [];
        // A line without its payout (damage of an old version) still took the advance, as it always counted.
        foreach ($this->in("SELECT l.worker_id,COALESCE(p.period_end,'1970-01-01') d,SUM(l.advance) a FROM {$this->db->prefix}ews_dw_lines l LEFT JOIN %i p ON p.id=l.payout_id WHERE (p.id IS NULL OR p.cancel_slot=0) AND l.advance<>0 AND l.worker_id IN (", ') GROUP BY l.worker_id,d', $this->payouts(), $workers) as $r) {
            $out[(int) $r->worker_id][] = ['on' => (string) $r->d, 'amount' => (float) $r->a];
        }
        return $out;
    }

    public function addPayout(array $row): int
    {
        return $this->db->insert($this->payouts(), $row) === 1 ? (int) $this->db->insert_id : 0;
    }

    public function addLine(array $row): bool
    {
        return $this->db->insert($this->db->prefix . 'ews_dw_lines', $row) === 1;
    }

    public function addAdvance(array $row): bool
    {
        return $this->db->insert($this->advances(), $row) === 1;
    }

    public function payDays(array $days, int $payout): int
    {
        if (!$days) return 0;
        // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- one placeholder per IN value; the values go to prepare()
        return (int) $this->db->query($this->db->prepare('UPDATE %i SET payout_id=%d WHERE payout_id IS NULL AND id IN (' . implode(',', array_fill(0, count($days), '%d')) . ')', array_merge([$this->days(), $payout], $days)));
    }

    public function openPaidDays(int $payout)
    {
        $n = $this->db->query($this->db->prepare('UPDATE %i SET payout_id=NULL WHERE payout_id=%d', $this->days(), $payout));
        return $n === false ? false : (int) $n;
    }

    public function cancel(int $payout, int $by, string $at, string $reason): bool
    {
        return $this->db->query($this->db->prepare('UPDATE %i SET cancel_slot=id,cancelled_by=%d,cancelled_at=%s,cancel_reason=%s WHERE id=%d AND cancel_slot=0', $this->payouts(), $by, $at, $reason, $payout)) === 1;
    }

    public function setPhoto(int $payout, string $was, string $key, string $before): bool
    {
        return $this->db->query($this->db->prepare("UPDATE %i SET photo_key=%s,photos_before=%s WHERE id=%d AND cancel_slot=0 AND COALESCE(photo_key,'')=%s", $this->payouts(), $key, $before, $payout, $was)) === 1;
    }

    public function savedWithPhoto(string $key): bool
    {
        return (bool) $this->db->get_var($this->db->prepare('SELECT id FROM %i WHERE photo_key=%s FOR UPDATE', $this->payouts(), $key));
    }

    /** @param list<int> $ids @return array<int,object> */
    private function in(string $before, string $after, string $table, array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if (!$ids) return [];
        // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- fixed text of this class; one placeholder per IN value, the values go to prepare()
        return (array) $this->db->get_results($this->db->prepare($before . implode(',', array_fill(0, count($ids), '%d')) . $after, array_merge([$table], $ids)));
    }

    private function payouts(): string
    {
        return $this->db->prefix . 'ews_dw_payouts';
    }

    private function days(): string
    {
        return $this->db->prefix . 'ews_dw_days';
    }

    private function workers(): string
    {
        return $this->db->prefix . 'ews_dw_workers';
    }

    private function advances(): string
    {
        return $this->db->prefix . 'ews_dw_advances';
    }

    private function movesTable(): string
    {
        return $this->db->prefix . 'ews_dw_moves';
    }

    private function sheetsTable(): string
    {
        return $this->db->prefix . 'ews_dw_sheets';
    }
}
