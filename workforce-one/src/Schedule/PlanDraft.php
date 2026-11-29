<?php
namespace WorkforceOne\Schedule;

if (!defined('ABSPATH')) exit;

/**
 * The schedule planner's draft (3.31.170): what the administrator sees before Apply. Kept per administrator and week
 * (includes/trait-schedule-planner.php); nothing in it is in the schedule until Apply.
 *
 * Shape: {v, week, dates, attempt, rev, created_at, cells: eid => date => {status, src: plan|manual|ai}, overs, batches}
 * A batch is one Gemini answer: {id, at, text, changes: [{eid, date, from, to, warn}]}; the last 5 are kept, for Undo.
 *
 * Pure: no WordPress calls.
 */
final class PlanDraft
{
    public const BATCHES = 5;

    /**
     * @param string[] $dates @param array{cells:array<int,array<string,string>>,overs:list<array<string,mixed>>} $plan
     * @return array<string,mixed>
     */
    public static function fromPlan(string $week, array $dates, int $attempt, array $plan, int $actor, string $at): array
    {
        $cells = [];
        foreach ($plan['cells'] as $eid => $days) foreach ($days as $d => $st) $cells[(int) $eid][(string) $d] = ['status' => (string) $st, 'src' => 'plan'];
        return ['v' => 1, 'week' => $week, 'dates' => array_values($dates), 'attempt' => $attempt, 'rev' => 1, 'created_at' => $at, 'created_by' => $actor,
            'cells' => $cells, 'overs' => array_values($plan['overs']), 'batches' => []];
    }

    /** @param array<string,mixed> $draft @return array<int,array<string,string>> eid => date => status */
    public static function statuses(array $draft): array
    {
        $out = [];
        foreach ((array) ($draft['cells'] ?? []) as $eid => $days) foreach ((array) $days as $d => $c) $out[(int) $eid][(string) $d] = (string) $c['status'];
        return $out;
    }

    /** @param array<string,mixed> $draft */
    public static function has(array $draft, int $eid, string $date): bool
    {
        return isset($draft['cells'][$eid][$date]);
    }

    /** The administrator's own change ('' takes the day out of the draft). @param array<string,mixed> $draft @return array<string,mixed> */
    public static function setCell(array $draft, int $eid, string $date, string $status, string $src = 'manual'): array
    {
        if ($status === '') {
            unset($draft['cells'][$eid][$date]);
            if (empty($draft['cells'][$eid])) unset($draft['cells'][$eid]);
        } else {
            $draft['cells'][$eid][$date] = ['status' => $status, 'src' => $src];
        }
        $draft['overs'] = array_values(array_filter((array) ($draft['overs'] ?? []), function ($o) use ($eid, $date) { return !((int) $o['eid'] === $eid && (string) $o['date'] === $date); }));
        $draft['rev'] = (int) ($draft['rev'] ?? 0) + 1;
        return $draft;
    }

    /**
     * Gemini's changes, applied in order (each {eid, date, from, to, warn}).
     * @param array<string,mixed> $draft @param list<array<string,mixed>> $changes @return array<string,mixed>
     */
    public static function addBatch(array $draft, string $id, string $at, string $text, array $changes, string $answer = ''): array
    {
        foreach ($changes as $c) $draft['cells'][(int) $c['eid']][(string) $c['date']] = ['status' => (string) $c['to'], 'src' => 'ai'];
        $draft['batches'][] = ['id' => $id, 'at' => $at, 'text' => $text, 'changes' => array_values($changes), 'answer' => $answer];
        $draft['batches'] = array_slice($draft['batches'], -self::BATCHES);
        $draft['rev'] = (int) ($draft['rev'] ?? 0) + 1;
        return $draft;
    }

    /** "Clear the conversation" (owner, 2026-11-29): the questions and answers go; the days Gemini changed stay in the draft. @param array<string,mixed> $draft @return array<string,mixed> */
    public static function clearBatches(array $draft): array
    {
        $draft['batches'] = [];
        $draft['rev'] = (int) ($draft['rev'] ?? 0) + 1;
        return $draft;
    }

    /**
     * Gemini's changes that still apply: a day is changed only while it is what Gemini was shown (its "from"); a day changed by hand
     * meanwhile stays as the administrator set it (3.31.171), also when it was set back to the same value (its source changed).
     * @param array<string,mixed> $draft @param list<array<string,mixed>> $changes
     * @return array{changes:list<array<string,mixed>>,skipped:int}
     */
    public static function stillAsShown(array $draft, array $changes): array
    {
        $keep = [];
        foreach ($changes as $c) {
            $cell = $draft['cells'][(int) $c['eid']][(string) $c['date']] ?? null;
            if ($cell !== null && (string) $cell['status'] === (string) $c['from'] && (!isset($c['from_src']) || (string) $cell['src'] === (string) $c['from_src'])) {
                $c['from_src'] = (string) $cell['src'];
                $keep[] = $c;
            }
        }
        return ['changes' => $keep, 'skipped' => count($changes) - count($keep)];
    }

    /**
     * Undo one Gemini answer: each day still at what Gemini set goes back; a day changed by hand since stays.
     * @param array<string,mixed> $draft @return array{draft:array<string,mixed>,undone:int,skipped:int,found:bool}
     */
    public static function undoBatch(array $draft, string $id): array
    {
        $found = false; $undone = 0; $skipped = 0;
        foreach ((array) ($draft['batches'] ?? []) as $i => $b) {
            if ((string) $b['id'] !== $id) continue;
            $found = true;
            foreach (array_reverse($b['changes']) as $c) {
                $eid = (int) $c['eid']; $d = (string) $c['date'];
                if (isset($draft['cells'][$eid][$d]) && $draft['cells'][$eid][$d]['status'] === (string) $c['to']) {
                    $draft['cells'][$eid][$d] = ['status' => (string) $c['from'], 'src' => (string) ($c['from_src'] ?? 'plan')];
                    $undone++;
                } else $skipped++;
            }
            unset($draft['batches'][$i]);
            $draft['batches'] = array_values($draft['batches']);
            $draft['rev'] = (int) ($draft['rev'] ?? 0) + 1;
            break;
        }
        return ['draft' => $draft, 'undone' => $undone, 'skipped' => $skipped, 'found' => $found];
    }

    /**
     * Refresh: the days that are no longer free (saved since, a pending leave, a holiday, someone no longer planned) leave the draft.
     * @param array<string,mixed> $draft @param array<int,array<string,string>> $fixed @param array<int,array<string,bool>> $blocked
     * @param array<string,string> $holidays @param int[] $people who may still be planned
     * @return array{draft:array<string,mixed>,dropped:int}
     */
    public static function dropTaken(array $draft, array $fixed, array $blocked, array $holidays, array $people): array
    {
        $keep = array_flip(array_map('intval', $people));
        $dropped = 0;
        foreach ((array) ($draft['cells'] ?? []) as $eid => $days) {
            foreach ((array) $days as $d => $c) {
                if (!isset($keep[(int) $eid]) || isset($fixed[$eid][$d]) || !empty($blocked[$eid][$d]) || isset($holidays[$d])) {
                    unset($draft['cells'][$eid][$d]);
                    $dropped++;
                }
            }
            if (empty($draft['cells'][$eid])) unset($draft['cells'][$eid]);
        }
        if ($dropped) $draft['rev'] = (int) ($draft['rev'] ?? 0) + 1;
        return ['draft' => $draft, 'dropped' => $dropped];
    }

    /** How many days came from each source. @param array<string,mixed> $draft @return array{plan:int,manual:int,ai:int} */
    public static function sources(array $draft): array
    {
        $out = ['plan' => 0, 'manual' => 0, 'ai' => 0];
        foreach ((array) ($draft['cells'] ?? []) as $days) foreach ((array) $days as $c) $out[$c['src']] = ($out[$c['src']] ?? 0) + 1;
        return $out;
    }
}
