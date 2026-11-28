<?php
namespace WorkforceOne\Schedule;

if (!defined('ABSPATH')) exit;

use WorkforceOne\Platform\AuditLog;
use WorkforceOne\Platform\Clock;
use WorkforceOne\Platform\Transaction;
use WorkforceOne\Schedule\Data\ScheduleDayStore;

/**
 * Apply the schedule planner's draft (3.31.170): all of it or nothing.
 *
 * Each day is inserted as the Attendance grid inserts an empty day (ScheduleDayService::saveIfUnchanged): the UNIQUE
 * employee_date key settles a day someone else set meanwhile, and that is a conflict: everything is rolled back and nobody is told.
 * After the commit: one message per person with their week (owner, decision 9), one Audit Log row per day in the grid's format,
 * and one summary row.
 */
final class PlanApplyService
{
    /** @var ScheduleDayStore */
    private $store;
    /** @var ScheduleNotifier */
    private $notifier;
    /** @var AuditLog */
    private $audit;
    /** @var Clock */
    private $clock;
    /** @var Transaction */
    private $tx;

    public function __construct(ScheduleDayStore $store, ScheduleNotifier $notifier, AuditLog $audit, Clock $clock, Transaction $tx)
    {
        $this->store = $store;
        $this->notifier = $notifier;
        $this->audit = $audit;
        $this->clock = $clock;
        $this->tx = $tx;
    }

    /**
     * @param array<int,array<string,string>> $cells employee => date => status
     * @param string $summary the summary row's text (week, sources, open warnings)
     * @param array<int,int> $users employee => WordPress user, read once for everyone (review 5)
     * @return array{ok:bool,conflicts:list<array{eid:int,date:string,status:string}>,error:bool,inserted:int}
     */
    public function apply(array $cells, int $actor, string $summary, array $users = []): array
    {
        $at = $this->clock->now();
        $inserted = [];
        $conflicts = [];
        $error = false;
        $began = $this->tx->begin();
        foreach ($cells as $eid => $days) {
            foreach ($days as $date => $status) {
                $eid = (int) $eid; $date = (string) $date; $status = (string) $status;
                // No read first (review 5): the caller checked every day is empty, and the UNIQUE employee_date key refuses one set since.
                $id = $this->store->insert(['employee_id' => $eid, 'work_date' => $date, 'status' => $status, 'note' => '', 'updated_by' => $actor, 'updated_at' => $at]);
                if ($id === 0) {
                    $winner = $this->store->findStatusNote($eid, $date);
                    // Inside the transaction a row committed after it began may not be visible: a duplicate key is a conflict all the same.
                    if ($winner || stripos($this->store->lastError(), 'Duplicate') !== false) $conflicts[] = ['eid' => $eid, 'date' => $date, 'status' => $winner ? (string) $winner->status : ''];
                    else { $error = true; $this->audit->record('schedule_insert_failed', 'schedule', 0, $this->store->lastError() ?: 'Database insert failed.'); }
                    continue;
                }
                $inserted[] = ['id' => $id, 'eid' => $eid, 'date' => $date, 'status' => $status];
            }
            if ($error) break;
        }
        if ($conflicts || $error) {
            if ($began) $this->tx->rollback();
            // A table that ignores transactions keeps what was inserted: take back exactly those rows.
            foreach ($inserted as $r) {
                $now = $this->store->findStatusNote($r['eid'], $r['date']);
                if ($now && (int) $now->id === (int) $r['id']) $this->store->deleteDay($r['eid'], $r['date']);
            }
            return ['ok' => false, 'conflicts' => $conflicts, 'error' => $error, 'inserted' => 0];
        }
        if ($began && !$this->tx->commit()) {
            $this->tx->rollback();
            $this->audit->record('schedule_insert_failed', 'schedule', 0, 'Schedule planner: the commit failed.');
            return ['ok' => false, 'conflicts' => [], 'error' => true, 'inserted' => 0];
        }
        $byPerson = [];
        foreach ($inserted as $r) {
            $this->audit->record('attendance_grid', 'schedule', (int) $r['id'], $r['date'] . ' | Old: Not Set | New: ' . $r['status']);
            $byPerson[$r['eid']][$r['date']] = $r['status'];
        }
        foreach ($byPerson as $eid => $days) {
            if (!empty($users[$eid])) { ksort($days); $this->notifier->weekPlanned((int) $users[$eid], $days); }
        }
        $this->audit->record('schedule_planner_applied', 'schedule', 0, $summary);
        return ['ok' => true, 'conflicts' => [], 'error' => false, 'inserted' => count($inserted)];
    }
}
