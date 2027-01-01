<?php
namespace WorkforceOne\Attendance;

use WorkforceOne\Attendance\Data\BreakStore;
use WorkforceOne\Attendance\Data\TimeLogStore;
use WorkforceOne\Platform\AuditLog;
use WorkforceOne\Platform\OwnRecord;
use WorkforceOne\Platform\People;
use WorkforceOne\Schedule\ScheduleDayService;

if (!defined('ABSPATH')) exit;

/**
 * The Sign In / Out report's manual records (3.31.138; docs/tasks/attendance-auto-manual.md): add, edit and Reset Day. The steps and their order are those
 * of the old trait; the validation is ManualRecordRules'. Quirks AT-h, AT-i, AT-u, AT-v, AT-w, AT-z are moved as they are: no lock and no check after the
 * insert, an edit may rewrite any row, a Reset deletes the day's rows (correction rows too) and breaks in two statements.
 * For a day of a closed payroll month (3.31.235) the caller gives $around: the same write, in one transaction with the difference in pay.
 */
final class ManualRecordService
{
    /** @var TimeLogStore */
    private $logs;
    /** @var BreakStore */
    private $breaks;
    /** @var ScheduleDayService */
    private $days;
    /** @var People */
    private $people;
    /** @var AttendanceSite */
    private $site;
    /** @var ManualRecordSite */
    private $manual;
    /** @var AuditLog */
    private $audit;

    public function __construct(TimeLogStore $logs, BreakStore $breaks, ScheduleDayService $days, People $people, AttendanceSite $site, ManualRecordSite $manual, AuditLog $audit)
    {
        $this->logs = $logs;
        $this->breaks = $breaks;
        $this->days = $days;
        $this->people = $people;
        $this->site = $site;
        $this->manual = $manual;
        $this->audit = $audit;
    }

    /**
     * @param int $id the record to edit, 0 to add
     * @param bool $dateValid the work date is a real date
     * @param callable|null $around gets the write (true = written) after the checks passed; answers true, or why it was not saved ('ask': HR is asked first)
     * @return array{error:?string,id:int} error is the ?time_error= code, or null when the record was saved
     */
    public function save(int $id, int $employeeId, string $workDate, string $type, ?string $eventAt, bool $dateValid, ?float $lat, ?float $lng, ?float $acc, string $label, int $actorId, ?callable $around = null): array
    {
        $existing = $id ? $this->logs->idEmployee($id) : null;
        if ($id && !$existing) return ['error' => 'not_found', 'id' => $id];
        // Both the record's employee and the chosen one must be in the manager's department (3.31.90), and neither themselves (3.31.232).
        $no = $existing ? $this->manual->refusal((int) $existing->employee_id) : '';
        if ($no === '' && $employeeId) $no = $this->manual->refusal($employeeId);
        if ($no !== '') return ['error' => $no, 'id' => $id];
        // A new record needs an active employee; an existing record may belong to an archived one.
        $emp = $employeeId ? ($id ? $this->site->employee($employeeId) : $this->people->activeEmployee($employeeId)) : null;
        $facts = ['type' => $type, 'date_valid' => $dateValid, 'work_date' => $workDate, 'event_at' => $eventAt, 'employee_found' => (bool) $emp];
        // A shift that ends after midnight: its Sign Out may be on the next calendar day (3.31.92).
        if ($emp) {
            $h = $this->manual->workingHours((int) $emp->id, $dateValid ? $workDate : '');
            $facts['overnight'] = isset($h['start'], $h['end']) && (string) $h['end'] <= (string) $h['start'];
        }
        if (!ManualRecordRules::check($facts)) {
            $others = $this->logs->othersOn($employeeId, $workDate, $id);
            $facts['others'] = array_map(function ($o) { return ['type' => $o->event_type, 'at' => $o->event_at]; }, $others);
        }
        if ($error = ManualRecordRules::check($facts)) return ['error' => $error, 'id' => $id];

        [$siteLat, $siteLng, $radius] = $this->manual->workSite($employeeId);
        [$locationStatus, $distance] = LocationAssessment::geofence($lat, $lng, $siteLat, $siteLng, $radius);
        $sch = $this->days->day($employeeId, $workDate);
        $name = $emp->name . OwnRecord::mark((int) $emp->wp_user_id, $actorId);   // only a WordPress administrator gets here with their own
        $data = ['employee_id' => $employeeId, 'work_date' => $workDate, 'event_type' => $type, 'event_at' => $eventAt, 'scheduled_status' => $sch ? $sch->status : 'Not Scheduled', 'latitude' => $lat, 'longitude' => $lng, 'accuracy' => $acc, 'location_status' => $locationStatus, 'distance_meters' => $distance];
        if ($id) {
            $write = function () use ($id, $data) { return $this->logs->update($id, $data); };
            $action = 'time_manual_edit';
            $detail = 'Admin edited ' . $label . ' for ' . $name . ' on ' . $workDate . $this->movedFromOwn((int) $existing->employee_id, $employeeId, $actorId);
        } else {
            $data['user_id'] = $emp->wp_user_id ? (int) $emp->wp_user_id : $actorId;
            $data['source'] = 'admin';
            $write = function () use (&$id, $data) {
                $ok = $this->logs->insert($data) > 0;
                $id = $this->logs->lastInsertId();   // after a failed insert this is the previous insert's id (AT-h)
                return $ok;
            };
            $action = 'time_manual_add';
            $detail = 'Admin added ' . $label . ' for ' . $name . ' on ' . $workDate;
        }
        $why = '';
        $ok = $this->written($write, $around, $why);
        if ($ok === 'ask') return ['error' => 'ask', 'id' => $id];
        if ($ok !== true) {
            $this->audit->record($action . '_failed', 'time_log', $id, $why ?: 'Database error');
            return ['error' => 'save', 'id' => $id];
        }
        $this->audit->record($action, 'time_log', $id, $detail);
        return ['error' => null, 'id' => $id];
    }

    /** The write, alone or inside $around; $why is the database's own reason, kept before a ROLLBACK clears it. @return mixed true = saved */
    private function written(callable $write, ?callable $around, string &$why)
    {
        $one = function () use ($write, &$why) {
            $ok = $write() === true;
            if (!$ok) $why = $this->logs->lastError();
            return $ok;
        };
        return $around ? $around($one) : $one();
    }

    /** An administrator gave a record of their own to somebody else. */
    private function movedFromOwn(int $from, int $to, int $actorId): string
    {
        $was = $from !== $to ? $this->site->employee($from) : null;
        return $was && OwnRecord::is((int) $was->wp_user_id, $actorId) ? ' / moved from' . OwnRecord::MARK : '';
    }

    /**
     * Reset Day: deletes the employee's rows and breaks on a day, and the cron events of those breaks.
     * @param string $mark what the Audit Log adds when it is an administrator's own day (OwnRecord)
     * @param callable|null $around as in save()
     * @return array{0:int,1:int,2:string} the time-log rows and the break rows deleted; '' or, with $around only, why nothing was
     */
    public function reset(int $employeeId, string $date, string $mark = '', ?callable $around = null): array
    {
        if ($around) return $this->resetAround($employeeId, $date, $mark, $around);
        $deleted = (int) $this->logs->deleteDay($employeeId, $date);
        // Breaks belong to the attendance day too: clear them (and their pending reminders).
        $this->site->ensureBreakTable();
        foreach ($this->breaks->idsOn($employeeId, $date) as $breakId) $this->site->clearBreakEvents((int) $breakId);
        $breakDeleted = (int) $this->breaks->deleteDay($employeeId, $date);
        $this->wasReset($employeeId, $date, $deleted, $breakDeleted, $mark);
        return [$deleted, $breakDeleted, ''];
    }

    /** The same in the caller's transaction: what may make a table comes before it, the reminders go after it, and a refused DELETE is a failure. @return array{0:int,1:int,2:string} */
    private function resetAround(int $employeeId, string $date, string $mark, callable $around): array
    {
        $this->site->ensureBreakTable();
        $ids = [];
        $n = [0, 0];
        $why = '';
        $ok = $this->written(function () use ($employeeId, $date, &$ids, &$n) {
            $ids = $this->breaks->idsOn($employeeId, $date);
            $logs = $this->logs->deleteDay($employeeId, $date);
            $breaks = $logs === null ? null : $this->breaks->deleteDay($employeeId, $date);
            $n = [(int) $logs, (int) $breaks];
            return $breaks !== null;
        }, $around, $why);
        if ($ok === 'ask') return [0, 0, 'ask'];
        if ($ok !== true) {
            $this->audit->record('time_reset_failed', 'time_log', $employeeId, $why ?: 'Database error');
            return [0, 0, 'save'];
        }
        foreach ($ids as $breakId) $this->site->clearBreakEvents((int) $breakId);
        $this->wasReset($employeeId, $date, $n[0], $n[1], $mark);
        return [$n[0], $n[1], ''];
    }

    private function wasReset(int $employeeId, string $date, int $logs, int $breaks, string $mark): void
    {
        $this->audit->record('time_reset', 'time_log', $employeeId, 'Reset attendance and break records for ' . $date . ' (time_logs=' . $logs . ', breaks=' . $breaks . ')' . $mark);
    }
}
