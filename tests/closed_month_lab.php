<?php
/**
 * The lab of "a change approved after its payroll month was closed is saved with its difference in pay, or not at all" (3.31.235, docs/tasks/leave-closed-month.md
 * §9 and §15). Run by tests/e2e_closed_month_atomic.py, never part of the plugin:  wp eval-file tests/closed_month_lab.php [only-these-scenarios (a regex)]
 * The engine (every fault at every statement): tests/atomic_lab.php. After every try, asked on another connection: a change whose month is closed is there if and
 * only if its adjustment is.
 */
require_once __DIR__ . '/atomic_lab.php';
global $wpdb;
$only = $args[0] ?? '';
$p = $wpdb->prefix;
$wpdb->suppress_errors(true);
$TABLES = ['pay_adjustments', 'payroll_runs', 'payslips', 'leave_requests', 'leave_balances', 'leave_schedule_snapshots', 'overtime_requests', 'early_leave_requests', 'time_logs', 'break_sessions', 'schedule', 'approval_requests', 'approval_steps'];
$EXTRA = ['employees', 'pay_rates', 'notifications', 'audit_log', 'approval_workflows', 'approval_workflow_steps', 'leave_types', 'attendance_corrections', 'company_calendar'];
$SAVED = $wpdb->get_results("SELECT option_name,option_value,autoload FROM {$wpdb->options} WHERE option_name LIKE 'ews\\_%'", ARRAY_A);
$LAB = ['', '/_error=(?:save|payroll_busy)$|request_notice=(?:error|payroll_busy)$|time_error=save$|_error=[^&]*(?:Could|could)/'];
$first = new Lab($TABLES, ...$LAB);
foreach (['ensure_payroll_schema', 'ensure_leave_schema', 'ensure_overtime_schema', 'ensure_corrections_schema', 'ensure_break_schema'] as $f) if (method_exists('EWS_Manager_V31_1', $f)) $first->call($f);
remove_filter('query', [$first, 'watch'], 10);
$L = new Lab($TABLES, ...$LAB);
$whole = new Lab(array_merge($TABLES, $EXTRA));
$KEEP = $whole->rows();
remove_filter('query', [$whole, 'watch'], 10);

$fatal = true;
register_shutdown_function(function () use (&$fatal) { if ($fatal) echo "LAB STOPPED\n"; });
try {
    foreach (['ews_payroll_day_divisor', 'ews_payroll_day_base', 'ews_payroll_absence_days', 'ews_payroll_max_deduction_days', 'ews_payroll_late_mode', 'ews_feature_breaks', 'ews_feature_substitutes', 'ews_feature_whatsapp', 'ews_feature_leave_return', 'ews_feature_leave_limits', 'ews_shifts', 'ews_feature_advances'] as $x) delete_option($x);
    delete_option('ews_feature_overtime'); update_option('ews_feature_overtime', 1); update_option('ews_payroll_overtime_rate', 1.5, false); update_option('ews_working_days', [0, 1, 2, 3, 4], false);
    update_option('ews_working_hours', ['start' => '08:00', 'normal_until' => '10:00', 'end' => '16:00'], false);
    foreach (array_merge($TABLES, ['notifications', 'pay_rates', 'approval_workflow_steps', 'attendance_corrections', 'company_calendar']) as $t) $wpdb->query("DELETE FROM {$p}ews_$t");
    $wpdb->query("UPDATE {$p}ews_approval_workflows SET approval_mode='NONE',active=0");
    $wpdb->query("UPDATE {$p}ews_employees SET active=0,last_working_day=NULL WHERE 1=1");
    $uid = (int) (username_exists('cmlab') ?: wp_create_user('cmlab', 'cmlabpass', 'cmlab@example.com'));
    $wpdb->query("DELETE FROM {$p}ews_employees WHERE domain_name IN ('cmlab','cmlab2')");
    $E = [];
    foreach (['cmlab' => $uid, 'cmlab2' => 0] as $n => $u) {
        $wpdb->insert($p . 'ews_employees', ['name' => $n, 'domain_name' => $n, 'email' => "$n@example.com", 'wp_user_id' => $u, 'active' => 1, 'attendance_enabled' => 1, 'hire_date' => '2020-01-01']);
        $E[] = $e = (int) $wpdb->insert_id;
        $wpdb->insert($p . 'ews_pay_rates', ['employee_id' => $e, 'effective_from' => '2020-01-01', 'basic' => 9000, 'allowances' => '[]', 'note' => '', 'created_by' => 1, 'created_at' => '2020-01-01 00:00:00']);
    }
    $now = strtotime(current_time('Y-m') . '-01');
    $M = gmdate('Y-m', strtotime('-1 month', $now));
    $work = [];
    for ($d = strtotime($M . '-01'); $d < $now; $d += 86400) if ((int) gmdate('w', $d) <= 4) $work[] = gmdate('Y-m-d', $d);
    // The first two days were not worked; the third to half past seven in the evening; the fourth left at two.
    foreach ($E as $e) foreach ($work as $i => $day) {
        $wpdb->insert($p . 'ews_schedule', ['employee_id' => $e, 'work_date' => $day, 'status' => 'Office']);
        if ($i > 1) foreach (['sign_in' => '08:00:00', 'sign_out' => $i === 2 ? '19:30:00' : ($i === 3 ? '14:00:00' : '16:00:00')] as $ev => $h) $wpdb->insert($p . 'ews_time_logs', ['employee_id' => $e, 'user_id' => 0, 'work_date' => $day, 'event_type' => $ev, 'event_at' => "$day $h", 'scheduled_status' => 'Office', 'location_status' => 'office']);
    }
    $wpdb->insert($p . 'ews_payroll_runs', ['month' => $M, 'employees' => 0, 'total_net' => 0, 'currency' => 'EGP', 'closed_by' => 1]);
    $type = $wpdb->get_row("SELECT * FROM {$p}ews_leave_types WHERE name='Annual Leave'");
    $wpdb->update($p . 'ews_leave_types', ['paid_percent' => 100, 'deduct_balance' => 1, 'active' => 1], ['id' => $type->id]);
    $L->aside(function () use ($L, $E, $type, $M) { $L->call('ensure_leave_balance', $E[0], (int) $type->id, (int) substr($M, 0, 4)); });

    $post = function (string $handler, string $nonce, array $fields) use ($L) {
        return function () use ($L, $handler, $nonce, $fields) {
            return function () use ($L, $handler, $nonce, $fields) {
                wp_set_current_user(1);
                $_POST = $_REQUEST = $fields + ['_wpnonce' => wp_create_nonce($nonce)];
                try { return $L->o->$handler(); } finally { $_POST = $_REQUEST = []; }
            };
        };
    };
    $to = gmdate('Y-m', $now);
    $L->base = $L->rows();
    $L->only = $only;
    $L->users = [1, $uid];
    $L->refs = ['leave_request_id' => 'leave_requests', 'approval_request_id' => 'approval_requests', 'balance_id' => 'leave_balances'];
    // The days nobody worked have a leave or a record, if and only if there is an adjustment.
    $L->rules = function (mysqli $db) use ($p, $M, $to) {
        $n = function ($q) use ($db) { return (int) $db->query($q)->fetch_row()[0]; };
        $bad = [];
        $rows = $n("SELECT COUNT(*) FROM {$p}ews_pay_adjustments");
        if ($rows !== $n("SELECT COUNT(*) FROM {$p}ews_pay_adjustments WHERE month='$to' AND reason LIKE '%(closed month $M)'")) $bad[] = 'an adjustment with other words or in another month';
        if ($rows !== $n("SELECT COUNT(DISTINCT employee_id,reason) FROM {$p}ews_pay_adjustments")) $bad[] = 'the same difference twice';
        return $bad;
    };

    // Each of these changes the pay of the closed month: without an adjustment the scenario shows nothing.
    $try = function (string $name, ...$a) use ($L, $p) {
        $n = count($L->report);
        $L->scenario($name, ...$a);
        if (count($L->report) > $n && !$L->after[$p . 'ews_pay_adjustments']) echo "LAB ERROR no difference was carried: $name\n";
    };
    $now_s = current_time('mysql');
    $leave = function ($cancel = false) use ($wpdb, $p, $E, $type, $work, $uid, $now_s, $L) {
        return function () use ($wpdb, $p, $E, $type, $work, $uid, $now_s, $L, $cancel) {
            $b = (int) $wpdb->get_var("SELECT id FROM {$p}ews_leave_balances LIMIT 1");
            $wpdb->insert($p . 'ews_leave_requests', ['employee_id' => $E[0], 'leave_type_id' => $type->id, 'balance_id' => $b, 'start_date' => $work[0], 'end_date' => $work[1], 'requested_days' => 2, 'reason' => 'x', 'status' => 'Pending', 'requested_by' => $uid, 'requested_at' => $now_s]);
            $id = (int) $wpdb->insert_id;
            $wpdb->query("UPDATE {$p}ews_leave_balances SET pending=pending+2 WHERE id=$b");
            if ($cancel) {   // approved while the month was open, its cancellation waiting
                $run = $wpdb->get_row("SELECT * FROM {$p}ews_payroll_runs", ARRAY_A);
                $wpdb->query("DELETE FROM {$p}ews_payroll_runs");
                wp_set_current_user(1);
                $L->call('leave_admin_decide', $id, false, 'approve');
                $wpdb->insert($p . 'ews_payroll_runs', $run);
                $wpdb->update($p . 'ews_leave_requests', ['cancellation_status' => 'Pending'], ['id' => $id]);
            }
            return $id;
        };
    };
    $with = function (string $handler, string $nonce, string $field, array $fields) use ($post) { return function ($id) use ($post, $handler, $nonce, $field, $fields) { return $post($handler, strpos($nonce, '%') === false ? $nonce : sprintf($nonce, $id), [$field => $id] + $fields)(); }; };
    $yes = $M . '>' . $to;

    $try('a leave, from the app', $leave(), $with('leave_request_respond', 'ews_vacation_respond', 'request_id', ['decision' => 'approve']));
    $try('a leave, from the Hub', $leave(), $with('admin_requests_decision', 'ews_admin_request_decision_leave_%d', 'request_id', ['request_type' => 'leave', 'decision' => 'approve']));
    $try('a cancellation, from the Hub', $leave(true), $with('admin_requests_decision', 'ews_admin_request_decision_leave_cancellation_%d', 'request_id', ['request_type' => 'leave_cancellation', 'decision' => 'approve']));
    $try('HR records a leave', null, $post('admin_admin_leave_record', 'ews_admin_leave_record', ['employee_id' => $E[0], 'leave_type_id' => $type->id, 'start_date' => $work[0], 'end_date' => $work[1], 'reason' => 'x', 'closed_yes' => $yes]), true);

    $row = function (string $table, array $r) use ($wpdb, $p, $E, $uid, $now_s) { return function () use ($wpdb, $p, $E, $uid, $now_s, $table, $r) { $wpdb->insert($p . 'ews_' . $table, $r + ['employee_id' => $E[0], 'reason' => 'x', 'status' => 'Pending', 'requested_by' => $uid, 'requested_at' => $now_s]); return (int) $wpdb->insert_id; }; };
    $over = $row('overtime_requests', ['overtime_date' => $work[2], 'start_time' => '16:00', 'end_time' => '19:00', 'requested_minutes' => 180]);
    $early = $row('early_leave_requests', ['work_date' => $work[3], 'leave_minutes' => 120]);
    $try('overtime, from its page', $over, $with('overtime_request_respond', 'ews_overtime_respond', 'request_id', ['decision' => 'approve']));
    $try('overtime, from the Hub', $over, $with('admin_requests_decision', 'ews_admin_request_decision_overtime_%d', 'request_id', ['request_type' => 'overtime', 'decision' => 'approve']));
    $try('an early leave, from its page', $early, $with('early_leave_respond', 'ews_early_leave_respond', 'request_id', ['decision' => 'approve']));
    $try('an early leave, from the Hub', $early, $with('admin_requests_decision', 'ews_admin_request_decision_early_leave_%d', 'request_id', ['request_type' => 'early_leave', 'decision' => 'approve']));

    $entry = function ($kind, $day, $at, $e = 0, $id = 0) use ($post, $E, $yes) { return $post('admin_time_save', 'ews31_time_save', ['employee_id' => $E[$e], 'work_date' => $day, 'event_type' => $kind, 'event_at' => $day . 'T' . $at, 'closed_yes' => $yes] + ($id ? ['time_id' => $id] : [])); };
    $try('a Sign In added', null, $entry('sign_in', $work[0], '08:00'));
    $log = (int) $wpdb->get_var("SELECT id FROM {$p}ews_time_logs WHERE employee_id={$E[0]} AND work_date='{$work[4]}' AND event_type='sign_in'");
    $try('a Sign In changed', null, $entry('sign_in', $work[4], '12:00', 0, $log));
    $other = function () use ($wpdb, $p, $E, $work) { $wpdb->query("DELETE FROM {$p}ews_time_logs WHERE employee_id={$E[1]} AND work_date='{$work[4]}' AND event_type='sign_in'"); };
    $try('a Sign In given to somebody else', $other, $entry('sign_in', $work[4], '08:00', 1, $log));
    $break = function () use ($wpdb, $p, $E, $work, $uid) { $wpdb->insert($p . 'ews_break_sessions', ['employee_id' => $E[0], 'work_date' => $work[5], 'user_id' => $uid, 'start_at' => $work[5] . ' 12:00:00', 'end_at' => $work[5] . ' 12:30:00', 'status' => 'Completed']) or print "LAB ERROR no break: {$wpdb->last_error}\n"; };
    $try('a day reset', $break, $post('admin_time_reset', 'ews31_time_reset', ['employee_id' => $E[0], 'work_date' => $work[5], 'closed_yes' => $yes]));

    // Two levels: the last one.
    $L->restore($L->base);
    $second = (int) (username_exists('cmlab3') ?: wp_create_user('cmlab3', 'cmlab3pass', 'cmlab3@example.com'));
    (new WP_User($second))->set_role('administrator');
    foreach (['vacation', 'overtime'] as $k) {
        $w = (int) $wpdb->get_var("SELECT id FROM {$p}ews_approval_workflows WHERE workflow_key='$k'");
        $wpdb->update($p . 'ews_approval_workflows', ['approval_mode' => 'LEVEL_2', 'active' => 1], ['id' => $w]);
        foreach ([1 => $second, 2 => 1] as $i => $who) $wpdb->insert($p . 'ews_approval_workflow_steps', ['workflow_id' => $w, 'step_order' => $i, 'step_type' => 'APPROVAL', 'resolver_type' => 'SPECIFIC_USER', 'resolver_value' => (string) $who, 'required' => 1, 'active' => 1]);
    }
    $at2 = function (callable $make, string $flow, string $entity) use ($L, $E, $second) {
        return function () use ($L, $E, $second, $make, $flow, $entity) {
            $id = $make();
            $r = $L->call('approval_start', $flow, $entity, $id, $E[0]);
            if (is_wp_error($r)) throw new RuntimeException($r->get_error_message());
            wp_set_current_user($second);
            $L->call('approval_act', (int) $L->call('approval_find_request', $flow, $entity, $id)->id, 'approve');
            return $id;
        };
    };
    $try('a leave, the last of 2 levels', $at2($leave(), 'vacation', 'leave'), $with('leave_request_respond', 'ews_vacation_respond', 'request_id', ['decision' => 'approve']));
    $try('overtime, the last of 2 levels', $at2($over, 'overtime', 'overtime_request'), $with('overtime_request_respond', 'ews_overtime_respond', 'request_id', ['decision' => 'approve']));
    $try('overtime, the last of 2 levels, from the Hub', $at2($over, 'overtime', 'overtime_request'), $with('admin_requests_decision', 'ews_admin_request_decision_overtime_%d', 'request_id', ['request_type' => 'overtime', 'decision' => 'approve']));
    $fatal = false;
} catch (Throwable $e) {
    $fatal = false;
    echo 'LAB ERROR ', $e->getMessage(), ' ', $e->getFile(), ':', $e->getLine(), "\n", $e->getTraceAsString(), "\n";
} finally {
    $whole->restore($KEEP);
    $side = $whole->side;
    $side->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE 'ews\\_%'");
    foreach ($SAVED as $r) $side->query("INSERT INTO {$wpdb->options} (option_name,option_value,autoload) VALUES ('" . implode("','", array_map([$side, 'real_escape_string'], $r)) . "')");
    wp_cache_flush();
    require_once ABSPATH . 'wp-admin/includes/user.php';
    foreach (['cmlab', 'cmlab3'] as $l) if ($u = username_exists($l)) wp_delete_user($u);
}
echo "LAB DONE\n";
flush();
posix_kill(getmypid(), SIGKILL);   // the jobs that thousands of tries left for the end of the request are not wanted
