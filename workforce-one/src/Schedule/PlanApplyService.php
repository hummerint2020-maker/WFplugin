<?php
namespace WorkforceOne\Schedule;

if (!defined('ABSPATH')) exit;

use WorkforceOne\Platform\AuditLog;
use WorkforceOne\Platform\Clock;
use WorkforceOne\Platform\People;
use WorkforceOne\Platform\Transaction;
use WorkforceOne\Schedule\Data\ScheduleDayStore;

/**
 * Apply the schedule planner's draft (3.31.168): all of it or nothing.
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
    /** @var People */
    private $people;
    /** @var ScheduleNotifier */
    private $notifier;
    /** @var AuditLog */
    private $audit;
    /** @var Clock */
    private $clock;
    /** @var Transaction */
    private $tx;

    public function __construct(ScheduleDayStore $store, People $people, ScheduleNotifier $notifier, AuditLog $audit, Clock $clock, Transaction $tx)
    {
        $this->store = $store;
        $this->people = $people;
        $this->notifier = $notifier;
        $this->audit = $audit;
        $this->clock = $clock;
        $this->tx = $tx;
    }

    /**
     * @param array<int,array<string,string>> $cells employee => date => status
     * @param string $summary the summary row's text (week, sources, open warnings)
     * @return array{ok:bool,conflicts:list<array{eid:int,date:string,status:string}>,error:bool,inserted:int}
     */
    public function apply(array $cells, int $actor, string $summary): array
    {
        $at = $this->clock->now();
        $inserted = [];
        $conflicts = [];
        $error = false;
        $began = $this->tx->begin();
        foreach ($cells as $eid => $days) {
            foreach ($days as $date => $status) {
                $eid = (int) $eid; $date = (string) $date; $status = (string) $status;
                $row = $this->store->findStatusNote($eid, $date);
                if ($row) { $conflicts[] = ['eid' => $eid, 'date' => $date, 'status' => (string) $row->status]; continue; }
                $id = $this->store->insert(['employee_id' => $eid, 'work_date' => $date, 'status' => $status, 'note' => '', 'updated_by' => $actor, 'updated_at' => $at]);
                if ($id === 0) {
                    $winner = $this->store->findStatusNote($eid, $date);
                    if ($winner) $conflicts[] = ['eid' => $eid, 'date' => $date, 'status' => (string) $winner->status];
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
            $emp = $this->people->activeBrief((int) $eid);
            if ($emp && $emp->wp_user_id) { ksort($days); $this->notifier->weekPlanned((int) $emp->wp_user_id, $days); }
        }
        $this->audit->record('schedule_planner_applied', 'schedule', 0, $summary);
        return ['ok' => true, 'conflicts' => [], 'error' => false, 'inserted' => count($inserted)];
    }
}
