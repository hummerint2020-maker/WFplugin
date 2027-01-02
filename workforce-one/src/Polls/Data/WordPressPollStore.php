<?php
namespace WorkforceOne\Polls\Data;

if (!defined('ABSPATH')) exit;

/** SQL adapter for PollStore (3.31.238). */
final class WordPressPollStore implements PollStore
{
    /** @var \wpdb */
    private $db;
    /** @var callable stops the save: throws SaveBroken */
    private $stop;

    public function __construct(\wpdb $db, callable $stop)
    {
        $this->db = $db;
        $this->stop = $stop;
    }

    private function polls(): string { return $this->db->prefix . 'ews_polls'; }
    private function options(): string { return $this->db->prefix . 'ews_poll_options'; }
    private function votesTable(): string { return $this->db->prefix . 'ews_poll_votes'; }
    private function people(): string { return $this->db->prefix . 'ews_poll_notices'; }

    private function forUpdate(): string
    {
        return (defined('DB_ENGINE') && DB_ENGINE === 'sqlite') ? '' : ' FOR UPDATE';
    }

    /** @param list<mixed> $args @param list<int> $ids one placeholder each, after the others */
    private function in(string $sql, array $args, array $ids): string
    {
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- fixed text with one %d for each id
        return (string) $this->db->prepare(str_replace('{ids}', implode(',', array_fill(0, count($ids), '%d')), $sql), array_merge($args, $ids));
    }

    public function sure(): void
    {
        if ((string) $this->db->last_error !== '') ($this->stop)();
    }

    public function lock(int $id): ?object
    {
        $lock = $this->forUpdate();
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $lock is fixed text
        $r = $this->db->get_row($this->db->prepare("SELECT * FROM %i WHERE id=%d{$lock}", $this->polls(), $id));
        $this->sure();
        return is_object($r) ? $r : null;
    }

    public function choices(int $poll): array
    {
        $out = [];
        foreach ((array) $this->db->get_results($this->db->prepare('SELECT id,option_text FROM %i WHERE poll_id=%d ORDER BY sort_order ASC,id ASC', $this->options(), $poll)) as $r) $out[(int) $r->id] = (string) $r->option_text;
        $this->sure();
        return $out;
    }

    public function votes(int $poll): int
    {
        $n = (int) $this->db->get_var($this->db->prepare('SELECT COUNT(*) FROM %i WHERE poll_id=%d', $this->votesTable(), $poll));
        $this->sure();
        return $n;
    }

    public function choiceOf(int $poll, int $employee): int
    {
        $n = (int) $this->db->get_var($this->db->prepare('SELECT option_id FROM %i WHERE poll_id=%d AND employee_id=%d LIMIT 1', $this->votesTable(), $poll, $employee));
        $this->sure();
        return $n;
    }

    public function hasRev(int $poll, string $rev): bool
    {
        $lock = $this->forUpdate();
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $lock is fixed text
        return $poll > 0 && (string) $this->db->get_var($this->db->prepare("SELECT rev FROM %i WHERE id=%d{$lock}", $this->polls(), $poll)) === $rev;
    }

    public function hasVote(int $poll, int $employee, int $choice, string $at): bool
    {
        $lock = $this->forUpdate();
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $lock is fixed text
        return (bool) $this->db->get_var($this->db->prepare("SELECT id FROM %i WHERE poll_id=%d AND employee_id=%d AND option_id=%d AND voted_at=%s{$lock}", $this->votesTable(), $poll, $employee, $choice, $at));
    }

    public function wasTold(int $poll): bool
    {
        return (bool) $this->db->get_var($this->db->prepare('SELECT id FROM %i WHERE id=%d AND notified_at IS NOT NULL', $this->polls(), $poll));
    }

    public function made(): bool
    {
        $has = function (string $table, array $want): bool { return !array_diff($want, (array) $this->db->get_col($this->db->prepare('SHOW COLUMNS FROM %i', $table))); };
        return $has($this->polls(), ['rev', 'closed_at', 'notify', 'admin_results', 'min_votes', 'names_withheld', 'unseen']) && $has($this->people(), ['poll_id', 'employee_id', 'user_id', 'state', 'tries', 'next_at', 'push_url']);
    }

    public function addPoll(array $row): int
    {
        return $this->db->insert($this->polls(), $row) === false ? 0 : (int) $this->db->insert_id;
    }

    public function savePoll(int $id, array $set): bool
    {
        return $this->db->update($this->polls(), $set, ['id' => $id]) === 1;
    }

    public function addChoice(int $poll, string $text, int $place): bool
    {
        return $this->db->insert($this->options(), ['poll_id' => $poll, 'option_text' => $text, 'sort_order' => $place], ['%d', '%s', '%d']) !== false;
    }

    public function placeChoice(int $id, int $place): bool
    {
        return $this->db->update($this->options(), ['sort_order' => $place], ['id' => $id], ['%d'], ['%d']) !== false;
    }

    public function dropChoices(int $poll, array $ids): bool
    {
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared in in()
        return !$ids || $this->db->query($this->in('DELETE FROM %i WHERE poll_id=%d AND id IN ({ids})', [$this->options(), $poll], $ids)) === count($ids);
    }

    public function addVote(int $poll, int $choice, int $employee, int $user, string $at): bool
    {
        return $this->db->insert($this->votesTable(), ['poll_id' => $poll, 'option_id' => $choice, 'employee_id' => $employee, 'user_id' => $user, 'voted_at' => $at], ['%d', '%d', '%d', '%d', '%s']) !== false;
    }

    public function changeVote(int $poll, int $employee, int $choice, string $at): bool
    {
        return $this->db->update($this->votesTable(), ['option_id' => $choice, 'voted_at' => $at], ['poll_id' => $poll, 'employee_id' => $employee], ['%d', '%s'], ['%d', '%d']) === 1;
    }

    public function toTell(string $now): ?array
    {
        $ids = (array) $this->db->get_col($this->db->prepare("SELECT id FROM %i WHERE status='active' AND notify=1 AND notified_at IS NULL AND (starts_at IS NULL OR starts_at<=%s) AND (ends_at IS NULL OR ends_at>=%s) ORDER BY id LIMIT 20", $this->polls(), $now, $now));
        return (string) $this->db->last_error === '' ? array_values(array_map('intval', $ids)) : null;
    }

    public function anybody(int $poll): bool
    {
        $there = (bool) $this->db->get_var($this->db->prepare('SELECT id FROM %i WHERE poll_id=%d LIMIT 1', $this->people(), $poll));
        $this->sure();
        return $there;
    }

    public function addPeople(int $poll, array $people, string $now, string $state = 'wait'): bool
    {
        foreach (array_chunk($people, 500) as $part) {
            $args = [$this->people()];
            foreach ($part as [$employee, $user]) array_push($args, $poll, $employee, $user, $state, $now, $now);
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- fixed text, one group of placeholders for each person
            if ($this->db->query($this->db->prepare('INSERT IGNORE INTO %i (poll_id,employee_id,user_id,state,tries,next_at,updated_at) VALUES ' . implode(',', array_fill(0, count($part), '(%d,%d,%d,%s,0,%s,%s)')), $args)) === false) return false;
        }
        return true;
    }

    public function markTold(int $poll, string $now): bool
    {
        return $this->db->update($this->polls(), ['notified_at' => $now], ['id' => $poll], ['%s'], ['%d']) !== false;
    }

    public function nextPoll(string $state, string $now, array $but = []): ?int
    {
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared in in()
        $id = (int) $this->db->get_var($this->in('SELECT poll_id FROM %i WHERE state=%s AND next_at<=%s AND poll_id NOT IN ({ids}) ORDER BY next_at,id LIMIT 1', [$this->people(), $state, $now], $but ?: [0]));
        return (string) $this->db->last_error === '' ? $id : null;
    }

    public function due(int $poll, string $state, string $now, int $limit): array
    {
        $r = (array) $this->db->get_results($this->db->prepare('SELECT * FROM %i WHERE poll_id=%d AND state=%s AND next_at<=%s ORDER BY id LIMIT %d', $this->people(), $poll, $state, $now, $limit));
        $this->sure();
        return array_values($r);
    }

    public function votedAmong(int $poll, array $employees): array
    {
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared in in()
        $ids = $employees ? (array) $this->db->get_col($this->in('SELECT employee_id FROM %i WHERE poll_id=%d AND employee_id IN ({ids})', [$this->votesTable(), $poll], $employees)) : [];
        $this->sure();
        return array_fill_keys(array_map('intval', $ids), true);
    }

    public function markPerson(int $id, array $set): bool
    {
        return $this->db->update($this->people(), $set, ['id' => $id]) !== false;
    }

    public function stopPeople(int $poll, string $now): bool
    {
        return $this->db->query($this->db->prepare("UPDATE %i SET state='stopped',updated_at=%s WHERE poll_id=%d AND state IN ('wait','push')", $this->people(), $now, $poll)) !== false;
    }

    public function waitAgain(int $poll, string $now): bool
    {
        // Somebody stopped before their push has the notification already: only the push is left.
        return $this->db->query($this->db->prepare("UPDATE %i SET state=CASE WHEN push_url IS NULL THEN 'wait' ELSE 'push' END,tries=0,next_at=%s,updated_at=%s WHERE poll_id=%d AND state='stopped'", $this->people(), $now, $now, $poll)) !== false;
    }

    public function forgetWaiting(int $poll): bool
    {
        return $this->db->query($this->db->prepare("DELETE FROM %i WHERE poll_id=%d AND state IN ('wait','stopped','skipped','failed') AND push_url IS NULL", $this->people(), $poll)) !== false;
    }

    public function giveUpSending(string $now): void
    {
        $this->db->query($this->db->prepare("UPDATE %i SET state='unsure',updated_at=%s WHERE state='pushing' AND next_at<=%s", $this->people(), $now, $now));
    }

    public function nextDue(): ?string
    {
        $at = $this->db->get_var($this->db->prepare("SELECT MIN(next_at) FROM %i WHERE state IN ('wait','push')", $this->people()));
        return $at === null || $at === '' ? null : (string) $at;
    }

    public function nextStart(string $now): ?string
    {
        $at = $this->db->get_var($this->db->prepare("SELECT MIN(starts_at) FROM %i WHERE status='active' AND notify=1 AND notified_at IS NULL AND starts_at>%s", $this->polls(), $now));
        return $at === null || $at === '' ? null : (string) $at;
    }

    public function unsureNames(): ?array
    {
        $out = [];
        foreach ((array) $this->db->get_results($this->db->prepare('SELECT p.id,p.anonymous,(SELECT COUNT(*) FROM %i v WHERE v.poll_id=p.id) votes FROM %i p WHERE p.names_withheld IS NULL', $this->votesTable(), $this->polls())) as $r) $out[(int) $r->id] = (int) $r->votes > 0 ? ((int) $r->anonymous ? 'anonymous' : 'named') : '';
        return (string) $this->db->last_error === '' ? $out : null;
    }

    public function setWithheld(array $polls, bool $withheld): bool
    {
        foreach (array_chunk($polls, 500) as $ids) {
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared in in()
            if ($this->db->query($this->in('UPDATE %i SET names_withheld=%d WHERE names_withheld IS NULL AND id IN ({ids})', [$this->polls(), (int) $withheld], $ids)) === false) return false;
        }
        return true;
    }
}
