<?php
/**
 * The lab of "work on a day off is saved whole or not at all" (3.31.237, docs/tasks/work-on-day-off.md §13). Run by tests/e2e_day_off_work_atomic.py, never part of
 * the plugin:  wp eval-file tests/day_off_work_atomic_lab.php [only-these-scenarios (a regex)]
 * The engine (every fault at every statement): tests/atomic_lab.php. After every try the rules below are asked on another connection: a request and its approval say
 * the same, no approval is left hanging, no day is lost or earned twice, and no request is there before the site knows that it looks for them.
 */
require_once __DIR__ . '/atomic_lab.php';
global $wpdb;
$only = $args[0] ?? '';
$p = $wpdb->prefix;
$wpdb->suppress_errors(true);
$TABLES = ['day_off_requests', 'substitute_days', 'approval_requests', 'approval_steps', 'leave_requests', 'leave_balances', 'leave_schedule_snapshots', 'schedule'];
$EXTRA = ['employees', 'employee_relationships', 'leave_types', 'approval_workflows', 'approval_workflow_steps', 'company_calendar', 'notifications', 'audit_log', 'time_logs', 'overtime_requests'];
$SAVED = $wpdb->get_results("SELECT option_name,option_value,autoload FROM {$wpdb->options} WHERE option_name LIKE 'ews\\_%'", ARRAY_A);
$FORM = '/(?:dow|sub|leave)_error=save\b|^\'save\'$|"code":"save"/';
$L = new Lab($TABLES, '', $FORM);
$whole = new Lab(array_merge($TABLES, $EXTRA));
$KEEP = $whole->rows();
remove_filter('query', [$whole, 'watch'], 10);

/** What must be true of the requests and the days, whatever happened. */
$RULES = function (mysqli $db) use ($p, $wpdb) {
    $all = function ($q) use ($db) { return $db->query($q)->fetch_all(MYSQLI_ASSOC); };
    $bad = [];
    $flag = array_column($all("SELECT option_name,option_value FROM {$wpdb->options} WHERE option_name='ews_day_off_work_ever' AND autoload NOT IN ('no','off','auto-off')"), 'option_value', 'option_name');
    $engine = [];
    foreach ($all("SELECT * FROM {$p}ews_approval_requests WHERE entity_type='day_off_request'") as $a) {
        if (isset($engine[$a['entity_id']])) $bad[] = 'two approvals of one request';
        $engine[$a['entity_id']] = $a['status'];
    }
    $requests = array_column($all("SELECT * FROM {$p}ews_day_off_requests"), null, 'id');
    $open = [];
    foreach ($requests as $id => $r) {
        $e = $engine[$id] ?? '';
        $waits = strpos($e, 'WAITING') === 0;
        $want = ['asked' => $e === '', 'pending' => $waits, 'approved' => $e === 'APPROVED', 'rejected' => $e === 'REJECTED'][$r['status']] ?? !$waits;
        if (!$want) $bad[] = "a request that is {$r['status']} while its approval is " . ($e ?: 'not there');
        if (($r['open_key'] !== null) !== in_array($r['status'], ['asked', 'pending', 'approved'], true)) $bad[] = 'a day that cannot be asked for again, or can be asked for twice';
        if (!$flag) $bad[] = 'a request that nothing on the site looks for';
        $open[] = $r['open_key'];
    }
    foreach ($engine as $id => $e) if (!isset($requests[$id])) $bad[] = 'an approval of no request';
    $leaves = array_column($all("SELECT * FROM {$p}ews_leave_requests"), null, 'id');
    $of = $kept = [];
    foreach ($all("SELECT * FROM {$p}ews_substitute_days") as $d) {
        $r = $requests[$d['request_id']] ?? null;
        $of[$d['request_id']] = ($of[$d['request_id']] ?? 0) + 1;
        if (!$r) $bad[] = 'a substitute day of no request';
        elseif (($r['outcome'] === 'day') !== ($d['state'] !== 'removed') && $d['to_check'] !== 'hours' && !(int) $d['changed_by'] && $d['worked_minutes'] !== $r['worked_minutes']) $bad[] = "a request that came to '{$r['outcome']}' with a day that is {$d['state']}";
        $l = $d['leave_request_id'] ? ($leaves[$d['leave_request_id']] ?? null) : null;
        $now = $l ? $l['status'] : '';
        if (!(['held' => $now === 'Pending', 'used' => $now === 'Approved'][$d['state']] ?? $now === '')) $bad[] = "a day that is {$d['state']} with a leave that is " . ($now ?: 'not there');
        if ($l) $kept[$l['id']] = ($kept[$l['id']] ?? 0) + 1;
    }
    foreach ($of as $n) if ($n > 1) $bad[] = 'two substitute days for one day worked';
    foreach ($requests as $id => $r) if ($r['outcome'] === 'day' && empty($of[$id])) $bad[] = 'a day that earned its substitute day and has none';
    foreach ($leaves as $id => $l) if (in_array($l['status'], ['Pending', 'Approved'], true) && ($kept[$id] ?? 0) !== (int) $l['requested_days']) $bad[] = 'a leave without its substitute days';
    return array_values(array_unique($bad));
};

$fatal = true;
register_shutdown_function(function () use (&$fatal) { if ($fatal) echo "LAB STOPPED\n"; });
try {
    foreach ($TABLES as $t) $wpdb->query("DELETE FROM {$p}ews_$t");
    foreach (['time_logs', 'overtime_requests'] as $t) $wpdb->query("DELETE FROM {$p}ews_$t");
    foreach (['ews_feature_leave_return', 'ews_feature_leave_limits', 'ews_feature_leave_files', 'ews_feature_leave_holidays', 'ews_feature_office_minimum', 'ews_feature_week_lock', 'ews_feature_substitutes', 'ews_feature_schedule_change'] as $x) delete_option($x);
    delete_option('ews_feature_my_approvals'); add_option('ews_feature_my_approvals', 1, '', false); update_option('ews_feature_my_requests_leave', 1);
    $user = function ($l) { return (int) (username_exists($l) ?: wp_create_user($l, $l . 'pass', "$l@example.com")); };
    $U = ['emp' => $user('dowlab0'), 'm1' => $user('dowlab1'), 'm2' => $user('dowlab2'), 'admin' => 1];
    $E = [];
    foreach (['emp', 'm1', 'm2'] as $i => $k) {
        $wpdb->query("DELETE FROM {$p}ews_employees WHERE domain_name='dowlab$i'");
        $wpdb->insert($p . 'ews_employees', ['name' => "Lab $i", 'domain_name' => "dowlab$i", 'email' => "dowlab$i@example.com", 'wp_user_id' => $U[$k], 'active' => 1, 'attendance_enabled' => 1, 'department_id' => 0]);
        $E[$k] = (int) $wpdb->insert_id;
    }
    $wpdb->insert($p . 'ews_employee_relationships', ['employee_id' => $E['emp'], 'relationship_type' => 'supervisor', 'related_employee_id' => $E['m1'], 'active' => 1]);
    // One working day a week, five days from now: every other day is a day off.
    $today = current_time('Y-m-d');
    $D = function ($n) use ($today) { return gmdate('Y-m-d', strtotime("$today $n day")); };
    $wpdb->query($wpdb->prepare("DELETE FROM {$p}ews_company_calendar WHERE event_date BETWEEN %s AND %s", $D(-5), $D(30)));
    update_option('ews_working_days', [(int) gmdate('w', strtotime($D(5)))], false);
    update_option('ews_working_hours', ['start' => '09:00', 'normal_until' => '10:00', 'end' => '17:00'], false);
    $L->call('substitute_leave_type_make');
    $TYPE = (int) $wpdb->get_var("SELECT id FROM {$p}ews_leave_types WHERE system_key='substitute_day'");
    update_option('ews_day_off_work', ['reward' => 'day', 'min_hours' => 4, 'expire_days' => 60, 'holidays' => 1, 'manager_asks' => 1], true);
    update_option('ews_feature_day_off_work', 1, true);
    update_option('ews_day_off_work_ever', 1, true);
    $wf = (int) $wpdb->get_var("SELECT id FROM {$p}ews_approval_workflows WHERE workflow_key='day_off_work'");
    $leaveWf = (int) $wpdb->get_var("SELECT id FROM {$p}ews_approval_workflows WHERE workflow_key='vacation'");
    $levels = function ($n, $wf) use ($wpdb, $p, $U) {
        $wpdb->query("DELETE FROM {$p}ews_approval_workflow_steps WHERE workflow_id=$wf");
        $wpdb->update($p . 'ews_approval_workflows', ['approval_mode' => $n ? 'LEVEL_' . $n : 'NONE', 'active' => $n ? 1 : 0], ['id' => $wf]);
        for ($i = 1; $i <= $n; $i++) $wpdb->insert($p . 'ews_approval_workflow_steps', ['workflow_id' => $wf, 'step_order' => $i, 'step_type' => 'APPROVAL', 'resolver_type' => 'SPECIFIC_USER', 'resolver_value' => (string) $U['m' . $i], 'required' => 1, 'active' => 1]);
    };
    foreach (['ews_approval_self_rule' => 'admins', 'ews_approval_reject_note' => 1] as $o => $v) { $a = (array) get_option($o, []); $a['day_off_work'] = $v; update_option($o, $a, false); }
    $levels(1, $wf);
    $levels(1, $leaveWf);
    $wpdb->insert($p . 'ews_leave_balances', ['employee_id' => $E['emp'], 'leave_type_id' => $TYPE, 'leave_year' => (int) substr($D(5), 0, 4), 'entitlement' => 0, 'used' => 0, 'pending' => 0]);
    $L->base = $L->rows();
    $L->only = $only;
    $L->users = array_values($U);
    $L->strict = true;
    $L->rules = $RULES;
    $L->refs = ['leave_request_id' => 'leave_requests', 'approval_request_id' => 'approval_requests', 'balance_id' => 'leave_balances', 'request_id' => 'day_off_requests'];

    $as = function ($k) use ($U) { wp_set_current_user($U[$k]); };
    $quiet = function (callable $f) use ($L) { try { return $f(); } catch (LabStop $e) { $L->stopped(); return $e->getMessage(); } };
    $max = function ($t) use ($wpdb, $p) { return (int) $wpdb->get_var("SELECT MAX(id) FROM {$p}ews_$t"); };
    /** A form posted by somebody, as the page sends it. */
    $post = function (string $handler, string $nonce, array $fields, $who) use ($L, $as) {
        return function () use ($L, $as, $handler, $nonce, $fields, $who) {
            $as($who);
            $_POST = $_REQUEST = $fields + ['_wpnonce' => wp_create_nonce($nonce)];
            try { return $L->o->$handler(); } finally { $_POST = $_REQUEST = []; }
        };
    };
    $just = function ($act) { return function () use ($act) { return $act; }; };
    $day = ['dow_date' => $D(2), 'dow_start' => '09:00', 'dow_end' => '15:00', 'dow_type' => 'Office', 'reason' => 'Stock count'];
    $ask = $post('day_off_ask', 'ews_day_off_ask', $day, 'emp');
    $askPeople = $post('day_off_ask_people', 'ews_day_off_ask_people', $day + ['dow_people' => [$E['emp']]], 'm1');
    $waiting = function () use ($quiet, $ask, $max) { $quiet($ask); return $max('day_off_requests'); };
    $asked = function () use ($quiet, $askPeople, $max) { $quiet($askPeople); return $max('day_off_requests'); };
    $decide = function ($who, $what) use ($post) { return function ($id) use ($post, $who, $what) { return $post('day_off_decide', 'ews_day_off_decide', ['request_id' => $id, 'decision' => $what, 'approval_note' => 'because', 'note' => 'because'], $who); }; };
    $answer = function ($what) use ($post) { return function ($id) use ($post, $what) { return $post('day_off_answer', 'ews_day_off_answer_' . $id, ['request_id' => $id, 'decision' => $what], 'emp'); }; };
    $cancel = function ($who) use ($post) { return function ($id) use ($post, $who) { return $post('day_off_cancel', 'ews_day_off_cancel_' . $id, ['request_id' => $id], $who); }; };
    $approved = function () use ($waiting, $decide, $quiet) { $id = $waiting(); $quiet($decide('m1', 'approve')($id)); return $id; };

    /* ------------------------------------------------------------------ the leave type */
    $L->tables[] = $p . 'ews_leave_types';
    $L->rules = null;
    $L->notSaved = '/^false$/';
    $types = $L->rows();
    $L->base = $types;
    $L->scenario('the leave type is made, once', function () use ($wpdb, $p) { $wpdb->query("DELETE FROM {$p}ews_leave_types WHERE system_key='substitute_day'"); }, $just(function () use ($L) { return $L->call('substitute_leave_type_make'); }), true);
    $L->restore($types);
    array_pop($L->tables);
    unset($types[$p . 'ews_leave_types']);
    $L->base = $types;
    $L->rules = $RULES;
    $L->notSaved = $FORM;

    /* ------------------------------------------------------------------ the request */
    $L->scenario('the employee asks', null, $just($ask), true);
    $L->scenario('a manager asks', null, $just($askPeople), true);
    $L->scenario('the employee agrees: the manager who asked has decided', $asked, $answer('agree'), true);
    $L->scenario('the employee says no', $asked, $answer('decline'), true);
    $L->scenario('approve', $waiting, $decide('m1', 'approve'), true);
    $L->scenario('reject', $waiting, $decide('m1', 'reject'), true);
    $hub = function ($what) use ($L, $as) { return function ($id) use ($L, $as, $what) { return function () use ($L, $as, $id, $what) { $as('admin'); return $L->call('dow_hub_decide', $id, $what); }; }; };
    $L->notSaved = '/^\'error\'$/';
    $L->scenario('Requests page: approve', $waiting, $hub('approve'), true);
    $L->notSaved = $FORM;
    $L->scenario('the employee withdraws', $waiting, function ($id) use ($L, $as, $E) { return function () use ($L, $as, $E, $id) { $as('emp'); return $L->call('dow_withdraw', $id, $E['emp']); }; }, true);
    $L->scenario('the manager takes the question back', $asked, $cancel('m1'), true);
    $L->scenario('approved, called off by the employee', $approved, $cancel('emp'), true);
    $L->scenario('approved, called off by the manager', $approved, $cancel('m1'), true);
    $levels(2, $wf);
    $L->scenario('two levels: the employee asks', null, $just($ask), true);
    $L->scenario('two levels: approve the first', $waiting, $decide('m1', 'approve'), true);
    $L->scenario('two levels: approve the last', function () use ($approved) { return $approved(); }, $decide('m2', 'approve'), true);
    $L->scenario('two levels: the employee agrees, the second still decides', $asked, $answer('agree'), true);
    // No level asks for a request this short: it is approved in the save that makes it.
    $wpdb->query("UPDATE {$p}ews_approval_workflow_steps SET min_amount=8 WHERE workflow_id=$wf");
    $L->scenario('no level asks for it: the employee asks', null, $just($ask), true);
    $L->scenario('no level asks for it: the employee agrees', $asked, $answer('agree'), true);
    $levels(1, $wf);
    // The very first request of a site: the two rules, the workflow and "used once" are saved before it, and it is never there without them.
    $L->ends = 2;
    $L->scenario('the first request of a site', null, $just(function () use ($L, $ask, $wf, $p, $wpdb) {
        $L->aside(function () use ($L, $wf, $p, $wpdb) {
            $L->side->query("DELETE FROM {$wpdb->options} WHERE option_name IN ('ews_day_off_work_ever','ews_approval_self_rule','ews_approval_reject_note')");
            $L->side->query("DELETE FROM {$p}ews_approval_workflow_steps WHERE workflow_id=$wf");
            $L->side->query("UPDATE {$p}ews_approval_workflows SET approval_mode='NONE',active=0 WHERE id=$wf");
            wp_cache_flush();
            wp_load_alloptions();
            cache_users($L->users);

        });
        return $ask();
    }), true);
    $L->ends = 1;
    update_option('ews_day_off_work_ever', 1, true);
    $levels(1, $wf);

    /* ------------------------------------------------------------------ what the day comes to */
    // The approved day is moved to yesterday (a request cannot be made for it), with these times.
    $came = function ($in, $out) use ($wpdb, $p, $E, $D) {
        $wpdb->query("DELETE FROM {$p}ews_time_logs WHERE employee_id={$E['emp']}");
        foreach (['sign_in' => $in, 'sign_out' => $out] as $k => $t) if ($t) $wpdb->insert($p . 'ews_time_logs', ['employee_id' => $E['emp'], 'work_date' => $D(-1), 'event_type' => $k, 'event_at' => $D(-1) . " $t:00"]);
    };
    $worked = function ($in = '09:00', $out = '15:00') use ($approved, $came, $wpdb, $p, $D, $E) {
        $id = $approved();
        $wpdb->update($p . 'ews_day_off_requests', ['work_date' => $D(-1), 'open_key' => $E['emp'] . '|' . $D(-1)], ['id' => $id]);
        $came($in, $out);
        return $id;
    };
    $settle = function () use ($L, $E, $D) { return function () use ($L, $E, $D) { return $L->call('services')->dayOffSettle()->settle($E['emp'], $D(-1)); }; };
    $earned = function () use ($worked, $settle, $max) { $worked(); $settle()(); return $max('substitute_days'); };
    $L->notSaved = '/^false$/';
    $L->scenario('a substitute day is earned', $worked, $settle, true);
    $L->scenario('corrected under the minimum: it is taken back', function () use ($earned, $came) { $earned(); $came('09:00', '11:00'); }, $settle, true);
    $L->scenario('corrected again: it comes back', function () use ($earned, $came, $settle) { $earned(); $came('09:00', '11:00'); $settle()(); $came('09:00', '14:00'); }, $settle, true);
    $L->notSaved = '/^0$/';
    $job = function ($service, $fn, ...$a) use ($L) { return function () use ($L, $service, $fn, $a) { return function () use ($L, $service, $fn, $a) { return $L->call('services')->$service()->$fn(...$a); }; }; };
    $L->notSaved = '/^1$/';   // still to look at, the next hour
    $L->scenario('the job: a correction that never reached the day', function () use ($earned, $came) { $earned(); $came('09:00', '11:00'); }, function () use ($L) { return function () use ($L) { return $L->call('services')->dayOffSettle()->settleAgain(1); }; }, true);
    $L->notSaved = '/^0$/';
    $L->scenario('the job: a day nobody settled', $worked, $job('dayOffSettle', 'settleDue'), true);

    /* ------------------------------------------------------------------ what the system closes */
    $L->scenario('the job: nobody decided by the end of the day', function () use ($waiting, $wpdb, $p, $D) { $wpdb->update($p . 'ews_day_off_requests', ['work_date' => $D(-1)], ['id' => $waiting()]); }, $job('dayOffRequests', 'closeStale'), true);
    $L->scenario('the job: a working day now', function () use ($approved, $wpdb, $p, $D) { $wpdb->update($p . 'ews_day_off_requests', ['work_date' => $D(5)], ['id' => $approved()]); }, $job('dayOffRequests', 'closeStale'), true);
    $L->scenario('a leave was approved over it', $approved, $job('dayOffRequests', 'closeForLeave', $E['emp'], $D(1), $D(3)), true);
    $L->scenario('the feature is switched off', $waiting, $job('dayOffRequests', 'closeAll'), true);

    /* ------------------------------------------------------------------ the earned days */
    $set = function (array $x) use ($earned, $wpdb, $p) { return function () use ($earned, $wpdb, $p, $x) { $id = $earned(); $wpdb->update($p . 'ews_substitute_days', $x, ['id' => $id]); return $id; }; };
    $L->scenario('the job: a day expires', $set(['expires_on' => $D(-1)]), $job('substituteDays', 'expireDue'), true);
    $L->scenario('the job: the reminder', $set(['expires_on' => $D(10)]), $job('substituteDays', 'remindDue'), true);
    $L->notSaved = $FORM;
    $change = function ($what) use ($post, $D) { return function ($id) use ($post, $what, $D) { return $post('substitute_day_change', 'ews_substitute_day_change_' . $id, ['id' => $id, 'what' => $what, 'until' => $D(90), 'reason' => 'because'], 'admin'); }; };
    $L->scenario('HR gives more time', $earned, $change('extend'), true);
    $L->scenario('HR takes one off', $earned, $change('remove'), true);
    $L->scenario('HR leaves a day of too few hours as it is', $set(['to_check' => 'hours']), $change('checked'), true);
    $L->scenario('HR looked at it', $set(['to_check' => 'late']), $change('checked'), true);

    /* ------------------------------------------------------------------ a leave from them */
    $L->strict = false;   // what these forms read before the save is as it was (3.31.227)
    $leave = function () use ($L, $as, $TYPE, $D) {
        $as('emp');
        $_POST = $_REQUEST = ['_wpnonce' => wp_create_nonce('ews_vacation_request_create'), 'ews_return' => 'requests', 'leave_type_id' => $TYPE, 'start_date' => $D(5), 'end_date' => $D(5), 'reason' => 'x'];
        try { return $L->o->leave_request_create(); } finally { $_POST = $_REQUEST = []; }
    };
    $held = function () use ($earned, $quiet, $leave, $max) { $earned(); $quiet($leave); return $max('leave_requests'); };
    $leaveDecide = function ($what) use ($L, $as) { return function ($id) use ($L, $as, $what) { return function () use ($L, $as, $id, $what) { $as('m1'); $r = $L->o->leave_decide($id, $what, 'because', null); return ['code' => $r['code'], 'outcome' => $r['outcome']]; }; }; };
    $L->scenario('a leave keeps the day', $earned, function () use ($leave) { return $leave; }, true);
    $L->scenario('the leave is approved: taken', $held, $leaveDecide('approve'));
    $L->scenario('the leave is rejected: free again', $held, $leaveDecide('reject'));
    $L->scenario('the leave is withdrawn: free again', $held, function ($id) use ($L, $as, $E) { return function () use ($L, $as, $id, $E) { $as('emp'); return $L->call('leave_withdraw', $id, $E['emp']); }; });
    $levels(0, $leaveWf);
    $taken = function () use ($held, $L, $as, $quiet) { $id = $held(); $quiet(function () use ($L, $as, $id) { $as('admin'); return $L->o->leave_decide($id, 'approve', '', null); }); return $id; };
    $cancelled = function () use ($taken, $post, $quiet) { $id = $taken(); $quiet($post('leave_cancel_request', 'ews_leave_cancel', ['request_id' => $id], 'emp')); return $id; };
    $L->scenario('an approved leave is cancelled: free again', $cancelled, function ($id) use ($L, $as) { return function () use ($L, $as, $id) { $as('admin'); $r = $L->o->leave_cancel_decide($id, 'approve', 'because', null, null); return ['code' => $r['code'] ?? '', 'outcome' => $r['outcome'] ?? '']; }; });
    $fatal = false;
} catch (Throwable $e) {
    echo 'LAB ERROR ', $e->getMessage(), ' ', $e->getFile(), ':', $e->getLine(), "\n", $e->getTraceAsString(), "\n";
} finally {
    $whole->restore($KEEP);
    $side = $whole->side;
    $side->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE 'ews\\_%'");
    foreach ($SAVED as $r) $side->query("INSERT INTO {$wpdb->options} (option_name,option_value,autoload) VALUES ('" . implode("','", array_map([$side, 'real_escape_string'], $r)) . "')");
    wp_cache_flush();
    require_once ABSPATH . 'wp-admin/includes/user.php';
    foreach (['dowlab0', 'dowlab1', 'dowlab2'] as $l) if ($u = username_exists($l)) wp_delete_user($u);
}
echo "LAB DONE\n";
flush();
posix_kill(getmypid(), SIGKILL);   // the jobs that thousands of tries left for the end of the request are not wanted
