<?php
/**
 * The load test's company (tests/load/run.py, owner 2026-12-08): N employees (default 500) with their WordPress accounts, 10
 * departments, managers over teams of about 25, today's schedule (Office for everyone, Sign In open from an hour ago), and a year
 * of history: a schedule row and Sign In / Sign Out for every working day, five approved leaves each, and 40 notifications each.
 * Test only: wipes Workforce One data. Run with: N=500 wp eval-file tests/load/seed.php
 */
global $wpdb; $p = $wpdb->prefix;
$N = max(10, (int) (getenv('N') ?: 500));
$started = microtime(true);
update_option('timezone_string', 'UTC'); update_option('gmt_offset', 0);
foreach (['ews_employees','ews_schedule','ews_time_logs','ews_leave_requests','ews_leave_balances','ews_notifications','ews_employee_relationships','ews_departments',
          'ews_approval_requests','ews_approval_steps','ews_break_sessions','ews_company_calendar','ews_audit_log'] as $t) $wpdb->query("DELETE FROM {$p}$t");
$wpdb->query("DELETE u, m FROM {$wpdb->users} u LEFT JOIN {$wpdb->usermeta} m ON m.user_id=u.ID WHERE u.user_login LIKE 'load%'");

// Accounts: one password hash for all (hashing 500 times would take minutes), inserted in blocks.
$hash = wp_hash_password('loadpass');
$now = current_time('mysql', true);
for ($i = 1; $i <= $N; $i += 250) {
    $rows = [];
    for ($j = $i; $j < min($N + 1, $i + 250); $j++) { $l = sprintf('load%04d', $j); $rows[] = $wpdb->prepare('(%s,%s,%s,%s,%s,%s)', $l, $hash, $l, $l . '@example.com', $now, 'Load ' . $j); }
    $wpdb->query("INSERT INTO {$wpdb->users} (user_login,user_pass,user_nicename,user_email,user_registered,display_name) VALUES " . implode(',', $rows));
}
$uids = $wpdb->get_results("SELECT ID,user_login FROM {$wpdb->users} WHERE user_login LIKE 'load%' ORDER BY user_login", OBJECT_K);
$meta = [];
foreach ($uids as $u) { $meta[] = $wpdb->prepare('(%d,%s,%s)', $u->ID, $p . 'capabilities', serialize(['subscriber' => true])); $meta[] = $wpdb->prepare('(%d,%s,%s)', $u->ID, $p . 'user_level', '0'); }
foreach (array_chunk($meta, 500) as $c) $wpdb->query("INSERT INTO {$wpdb->usermeta} (user_id,meta_key,meta_value) VALUES " . implode(',', $c));

// Departments, employees, managers.
$depts = [];
for ($d = 1; $d <= 10; $d++) { $wpdb->insert($p . 'ews_departments', ['name' => 'Department ' . $d, 'code' => 'ld' . $d, 'active' => 1]); $depts[] = (int) $wpdb->insert_id; }
$first = ['Ahmed','Mona','Sara','Karim','Omar','Hana','Yousef','Laila','Mahmoud','Nour','Tarek','Dina','Hossam','Rana','Ali','Salma'];
$last = ['Adel','Nagi','Fouad','Magdy','Khaled','Samir','Hassan','Ibrahim','Mostafa','Saleh'];
$rows = [];
$k = 0;
foreach ($uids as $u) {
    $n = $first[$k % 16] . ' ' . $last[intdiv($k, 16) % 10] . ' ' . ($k + 1);
    $rows[] = $wpdb->prepare('(%s,%s,%s,%d,1,1,%d)', $n, $u->user_login, $u->user_login . '@example.com', $u->ID, $depts[$k % 10]);
    $k++;
}
foreach (array_chunk($rows, 250) as $c) $wpdb->query("INSERT INTO {$p}ews_employees (name,domain_name,email,wp_user_id,active,attendance_enabled,department_id) VALUES " . implode(',', $c));
$emps = array_map('intval', $wpdb->get_col("SELECT id FROM {$p}ews_employees ORDER BY id"));
$rel = [];
foreach ($emps as $i => $e) { $mgr = $emps[intdiv($i, 25) * 25]; if ($mgr !== $e) $rel[] = $wpdb->prepare("(%d,'supervisor',%d,1)", $e, $mgr); }
foreach (array_chunk($rel, 500) as $c) $wpdb->query("INSERT INTO {$p}ews_employee_relationships (employee_id,relationship_type,related_employee_id,active) VALUES " . implode(',', $c));

// Today: Office for everyone, Sign In open from an hour ago (no location, face or QR checks: the rush measures the app itself).
$h = (int) current_time('G');
update_option('ews_working_hours', ['start' => sprintf('%02d:00', max(0, $h - 1)), 'end' => '23:59'], false);
update_option('ews_working_days', [0, 1, 2, 3, 4, 5, 6], false);
foreach (['ews_feature_face_signin' => 0, 'ews_presence_qr_signin' => 0, 'ews_feature_breaks' => 0, 'ews_grace_period' => 10] as $o => $v) update_option($o, $v, false);
$wpdb->query("DELETE FROM {$p}ews_locations");
$wpdb->insert($p . 'ews_locations', ['name' => 'Cairo HQ', 'latitude' => 30.0444, 'longitude' => 31.2357, 'radius' => 200, 'enforcement' => 0, 'is_default' => 1, 'active' => 1]);

// A year of history: schedule and Sign In / Sign Out on working days (Sunday–Thursday), in blocks of 2,000 rows.
$today = current_time('Y-m-d');
$sched = []; $logs = [];
$flush = function () use (&$sched, &$logs, $wpdb, $p) {
    if ($sched) $wpdb->query("INSERT INTO {$p}ews_schedule (employee_id,work_date,status) VALUES " . implode(',', $sched));
    if ($logs) $wpdb->query("INSERT INTO {$p}ews_time_logs (employee_id,user_id,work_date,event_type,event_at,scheduled_status,location_status) VALUES " . implode(',', $logs));
    $sched = []; $logs = [];
};
$uidOf = $wpdb->get_results("SELECT id,wp_user_id FROM {$p}ews_employees", OBJECT_K);
foreach ($emps as $e) {
    $u = (int) $uidOf[$e]->wp_user_id;
    $sched[] = $wpdb->prepare("(%d,%s,'Office')", $e, $today);
    for ($back = 1; $back <= 365; $back++) {
        $t = strtotime($today . ' 12:00:00 UTC') - $back * 86400;
        $dow = (int) gmdate('w', $t);
        if ($dow === 5 || $dow === 6) continue;
        $d = gmdate('Y-m-d', $t);
        $sched[] = $wpdb->prepare("(%d,%s,'Office')", $e, $d);
        $in = sprintf('%s %02d:%02d:00', $d, 8 + ($e + $back) % 2, ($e * 7 + $back) % 60);
        $logs[] = $wpdb->prepare("(%d,%d,%s,'sign_in',%s,'Office','not_checked')", $e, $u, $d, $in);
        $logs[] = $wpdb->prepare("(%d,%d,%s,'sign_out',%s,'Office','not_checked')", $e, $u, $d, sprintf('%s 17:%02d:00', $d, ($e + $back) % 60));
        if (count($logs) >= 2000) $flush();
    }
}
$flush();

// Leave: five approved leaves each in the past year, the balance they used, and 40 read notifications each.
$type = (int) $wpdb->get_var("SELECT id FROM {$p}ews_leave_types WHERE name='Annual Leave'");
$lr = []; $bal = []; $notes = [];
$year = (int) current_time('Y');
foreach ($emps as $i => $e) {
    $bal[] = $wpdb->prepare('(%d,%d,%d,21,5,0)', $e, $type, $year);
    for ($l = 1; $l <= 5; $l++) {
        $s = gmdate('Y-m-d', strtotime($today) - (($i * 3 + $l * 61) % 330 + 20) * 86400);
        $lr[] = $wpdb->prepare("(%d,%d,%s,%s,1,'Approved',%s,%d,%s)", $e, $type, $s, $s, 'Load history', (int) $uidOf[$e]->wp_user_id, $s . ' 09:00:00');
    }
    $u = (int) $uidOf[$e]->wp_user_id;
    for ($n = 1; $n <= 40; $n++) $notes[] = $wpdb->prepare("(%d,'Schedule Updated','Your schedule was updated.','schedule','schedule',0,1,%s)", $u, gmdate('Y-m-d H:i:s', time() - $n * 86400 * 7));
}
foreach (array_chunk($bal, 500) as $c) $wpdb->query("INSERT INTO {$p}ews_leave_balances (employee_id,leave_type_id,leave_year,entitlement,used,pending) VALUES " . implode(',', $c));
foreach (array_chunk($lr, 500) as $c) $wpdb->query("INSERT INTO {$p}ews_leave_requests (employee_id,leave_type_id,start_date,end_date,requested_days,status,reason,requested_by,requested_at) VALUES " . implode(',', $c));
foreach (array_chunk($notes, 1000) as $c) $wpdb->query("INSERT INTO {$p}ews_notifications (user_id,title,message,type,entity,entity_id,is_read,created_at) VALUES " . implode(',', $c));

// The app page.
if (!get_page_by_path('app')) wp_insert_post(['post_title' => 'App', 'post_name' => 'app', 'post_content' => '[employee_app]', 'post_status' => 'publish', 'post_type' => 'page']);
wp_cache_flush();
$count = function ($t) use ($wpdb, $p) { return (int) $wpdb->get_var("SELECT COUNT(*) FROM {$p}$t"); };
echo wp_json_encode(['employees' => count($emps), 'time_logs' => $count('ews_time_logs'), 'schedule' => $count('ews_schedule'), 'leave_requests' => $count('ews_leave_requests'),
    'notifications' => $count('ews_notifications'), 'seconds' => round(microtime(true) - $started, 1)]) . "\n";
