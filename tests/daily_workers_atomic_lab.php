<?php
/**
 * The lab of "the daily workers' money is saved whole or not at all" (3.31.236, docs/tasks/daily-worker-payouts.md). Run by tests/e2e_daily_workers_atomic.py,
 * never part of the plugin:  wp eval-file tests/daily_workers_atomic_lab.php [only-these-scenarios (a regex)]
 * The engine (every fault at every statement): tests/atomic_lab.php. After every try the rules of money below are asked on another connection.
 */
require_once __DIR__ . '/atomic_lab.php';
global $wpdb;
$only = $args[0] ?? '';
$p = $wpdb->prefix;
$wpdb->suppress_errors(true);
$TABLES = ['dw_workers', 'dw_sites', 'dw_foremen', 'dw_moves', 'dw_days', 'dw_sheets', 'dw_advances', 'dw_payouts', 'dw_lines', 'dw_changes'];
$FOLDER = 'workforce-one-daily-workers';
$SAVED = $wpdb->get_results("SELECT option_name,option_value,autoload FROM {$wpdb->options} WHERE option_name LIKE 'ews\\_%'", ARRAY_A);
$LAB = [$FOLDER, '/^\'(?:save|unread|busy)\'$|"error":"(?:save|unread|busy)"|dw_error=(?:save|unread|busy)\b/'];
update_option('ews_feature_daily_workers', 1);
$first = new Lab([], ...$LAB);
$first->call('ensure_dw_schema');
remove_filter('query', [$first, 'watch'], 10);
$L = new Lab($TABLES, ...$LAB);
$whole = new Lab(array_merge($TABLES, ['locations', 'notifications', 'audit_log']));
$KEEP = $whole->rows();
remove_filter('query', [$whole, 'watch'], 10);

/** What must be true of the daily workers' money, whatever happened. */
$RULES = function (mysqli $db) use ($p) {
    $all = function ($q) use ($db) { return $db->query($q)->fetch_all(MYSQLI_ASSOC); };
    $bad = $sum = $live = $owed = $worth = [];
    $pay = array_column($all("SELECT * FROM {$p}ews_dw_payouts"), null, 'id');
    foreach ($all("SELECT * FROM {$p}ews_dw_lines") as $l) {
        if (!isset($pay[$l['payout_id']])) { $bad[] = 'a line of no payout'; continue; }
        $sum[$l['payout_id']] = ($sum[$l['payout_id']] ?? 0) + (float) $l['net'];
        if (abs((float) $l['amount'] - (float) $l['advance'] - (float) $l['net']) > 0.01) $bad[] = 'a net that is not the amount less the advance';
        if (!(int) $pay[$l['payout_id']]['cancel_slot']) {
            $owed[$l['worker_id']] = ($owed[$l['worker_id']] ?? 0) - (float) $l['advance'];
            $worth[$l['payout_id'] . '/' . $l['worker_id']] = -(float) $l['amount'];
        }
    }
    foreach ($pay as $id => $x) {
        if (abs(($sum[$id] ?? 0) - (float) $x['net']) > 0.01) $bad[] = 'a payout that is not the sum of its lines';
        $k = $x['location_id'] . '/' . $x['period_start'] . '/' . $x['cancel_slot'];
        if (isset($live[$k])) $bad[] = 'a period paid twice';
        $live[$k] = 1;
        if ((int) $x['cancel_slot'] && !$x['cancel_reason']) $bad[] = 'cancelled without a reason';
    }
    foreach ($all("SELECT * FROM {$p}ews_dw_days WHERE payout_id IS NOT NULL") as $d) {
        if (!isset($pay[$d['payout_id']]) || (int) $pay[$d['payout_id']]['cancel_slot']) { $bad[] = 'a day locked by no payout, or by a cancelled one'; continue; }
        $worth[$d['payout_id'] . '/' . $d['worker_id']] = ($worth[$d['payout_id'] . '/' . $d['worker_id']] ?? 0) + (float) $d['amount'];
    }
    foreach ($worth as $x) if (abs($x) > 0.01) $bad[] = 'a worker paid other than their locked days';
    foreach ($all("SELECT * FROM {$p}ews_dw_advances") as $a) {
        $owed[$a['worker_id']] = ($owed[$a['worker_id']] ?? 0) + (float) $a['amount'];
        if ($a['from_payout'] && empty($pay[$a['from_payout']]['cancel_slot'])) $bad[] = 'money handed over with a payout that is not cancelled';
    }
    foreach ($owed as $x) if ($x < -0.01) $bad[] = 'more advances taken than given';
    $days = array_column($all("SELECT * FROM {$p}ews_dw_days"), null, 'id');
    $sheets = array_column($all("SELECT * FROM {$p}ews_dw_sheets"), null, 'id');
    foreach ($days as $d) if ($d['sheet_id'] && !isset($sheets[$d['sheet_id']])) $bad[] = 'a day of no sheet';
    foreach ($all("SELECT * FROM {$p}ews_dw_changes ORDER BY id") as $c) {
        if (!isset($days[$c['day_id']])) { $bad[] = 'a change of no day'; continue; }
        if ($c['status'] === 'approved' && $days[$c['day_id']]['mark'] !== $c['new_mark']) $bad[] = 'an approved change that is not on the day';
        if ($c['status'] === 'pending' && $days[$c['day_id']]['mark'] !== $c['old_mark']) $bad[] = 'the day of a waiting change moved';
    }
    return array_values(array_unique($bad));
};

$fatal = true;
register_shutdown_function(function () use (&$fatal) { if ($fatal) echo "LAB STOPPED\n"; });
try {
    foreach ($TABLES as $t) $wpdb->query("DELETE FROM {$p}ews_$t");
    update_option('ews_feature_daily_workers', 1);
    update_option('ews_dw_settings', ['mode' => 'foreman', 'period' => 'weekly', 'week_start' => 6, 'hourly_rate' => 50, 'photo' => 0, 'trades' => ['Helper', 'Carpenter'], 'subcontractors' => [], 'self_decide' => 1, 'max_rates' => ['Helper' => 400], 'max_rate_other' => 0, 'rest_days' => [5]], false);
    $user = function ($l, $cap) { $u = (int) (username_exists($l) ?: wp_create_user($l, $l . 'pass', "$l@example.com")); (new WP_User($u))->add_cap($cap); return $u; };
    $U = ['fm' => $user('dwlab1', 'ews_dw_foreman'), 'cash' => $user('dwlab2', 'ews_dw_cashier'), 'hr' => $user('dwlab3', 'ews_manage_daily_workers')];
    $wpdb->insert($p . 'ews_locations', ['name' => 'Lab site', 'latitude' => 30.03, 'longitude' => 31.47, 'radius' => 150, 'active' => 1]);
    $A = (int) $wpdb->insert_id;
    $wpdb->insert($p . 'ews_locations', ['name' => 'Lab site 2', 'latitude' => 30.04, 'longitude' => 31.48, 'radius' => 150, 'active' => 1]);
    $B = (int) $wpdb->insert_id;
    $today = current_time('Y-m-d');
    $D = function ($n) use ($today) { return gmdate('Y-m-d', strtotime("$today $n day")); };
    foreach ([$A, $B] as $s) {
        $wpdb->insert($p . 'ews_dw_sites', ['location_id' => $s, 'active' => 1, 'mode' => '', 'period' => '', 'start_date' => $D(-40), 'created_at' => $today . ' 00:00:00']);
        foreach (['fm', 'cash'] as $k) $wpdb->insert($p . 'ews_dw_foremen', ['location_id' => $s, 'user_id' => $U[$k]]);
    }
    $W = [];
    foreach ([300, 350, 380] as $i => $rate) {
        $wpdb->insert($p . 'ews_dw_workers', ['name' => "Lab worker $i", 'trade' => 'Helper', 'daily_rate' => $rate, 'status' => 'active', 'created_by' => 1, 'created_at' => $D(-40) . ' 08:00:00', 'updated_at' => $D(-40) . ' 08:00:00']);
        $W[] = (int) $wpdb->insert_id;
        $wpdb->insert($p . 'ews_dw_moves', ['worker_id' => $W[$i], 'location_id' => $A, 'from_date' => $D(-40), 'by_user' => 1, 'created_at' => $D(-40) . ' 08:00:00']);
    }
    // A week that is over: two days with sheets, an advance; the rest of its days have none (so paying asks).
    [$start, $end] = WorkforceOne\DailyWorkers\PayRules::period($D(-8), 'weekly', 6);
    $day2 = gmdate('Y-m-d', strtotime("$start +1 day"));
    foreach ([$start, $day2] as $d) {
        $wpdb->insert($p . 'ews_dw_sheets', ['location_id' => $A, 'work_date' => $d, 'by_user' => $U['fm'], 'integrity_status' => 'ok', 'saved_at' => $d . ' 09:00:00']);
        $sh = (int) $wpdb->insert_id;
        foreach ([300, 350, 380] as $i => $rate) $wpdb->insert($p . 'ews_dw_days', ['worker_id' => $W[$i], 'location_id' => $A, 'work_date' => $d, 'mark' => 'in', 'extra_hours' => 0, 'daily_rate' => $rate, 'hourly_rate' => 50, 'amount' => $rate, 'source' => 'foreman', 'sheet_id' => $sh, 'by_user' => $U['fm'], 'created_at' => $d . ' 09:00:00', 'updated_at' => $d . ' 09:00:00']);
    }
    $wpdb->insert($p . 'ews_dw_advances', ['worker_id' => $W[0], 'location_id' => $A, 'amount' => 200, 'given_on' => $start, 'by_user' => $U['cash'], 'created_at' => $start . ' 10:00:00']);
    $L->base = $L->rows();
    $L->only = $only;
    $L->users = array_values($U);
    $L->strict = true;
    $L->settings = true;
    $L->rules = $RULES;
    $L->refs = ['payout_id' => 'dw_payouts', 'cancel_slot' => 'dw_payouts', 'from_payout' => 'dw_payouts', 'worker_id' => 'dw_workers', 'sheet_id' => 'dw_sheets', 'day_id' => 'dw_days'];
    $do = function ($who, $fn, ...$a) use ($L, $U) { return function () use ($L, $U, $who, $fn, $a) { wp_set_current_user($U[$who]); return $L->call($fn, ...$a); }; };
    $just = function ($act) { return function () use ($act) { return $act; }; };
    $pos = function () { return ['lat' => 30.0301, 'lng' => 31.4701, 'accuracy' => 10.0, 'ts' => time() * 1000]; };
    $max = function ($t) use ($wpdb, $p) { return (int) $wpdb->get_var("SELECT MAX(id) FROM {$p}ews_dw_$t"); };
    $photo = function (array &$keys) use ($L, $FOLDER) {
        $key = wp_generate_password(32, false) . '.png';
        $path = $L->call('private_files_path', $FOLDER, $key);
        wp_mkdir_p(dirname($path));
        file_put_contents($path, 'x');
        $keys[] = $key;
        return $key;
    };

    /* ------------------------------------------------------------------ days */
    $L->scenario('a day sheet', null, $just(function () use ($L, $U, $A, $W, $pos) { wp_set_current_user($U['fm']); $r = $L->call('dw_save_sheet', $A, [$W[0] => 'in', $W[1] => 'half', $W[2] => 'out'], [$W[0] => '2'], $pos(), null); return isset($r['id']) ? 'saved' : $r; }), true);
    $self = function () use ($wpdb, $p, $A) { $wpdb->update($p . 'ews_dw_sites', ['mode' => 'self'], ['location_id' => $A]); };
    $L->scenario('a worker signs in', $self, $just(function () use ($L, $W, $pos) { $w = null; $L->aside(function () use ($L, $W, &$w) { $w = $L->call('dw_worker', $W[0]); }); return $L->call('dw_self_record', $w, $pos()); }), true);
    $first_day = (int) $wpdb->get_var("SELECT MIN(id) FROM {$p}ews_dw_days");
    $ask = $do('fm', 'dw_request_change', $first_day, 'half', '0', 'left early');
    $L->scenario('ask for a change', null, $just(function () use ($ask) { $r = $ask(); return isset($r['id']) ? 'asked' : $r; }), true);
    $waiting = function () use ($ask, $max) { $ask(); return $max('changes'); };
    foreach (['approve', 'reject'] as $x) $L->scenario("$x a change", $waiting, function ($id) use ($do, $x) { return $do('hr', 'dw_decide_change', $id, $x, 'because'); }, true);
    $L->scenario('HR sets a day without a sheet', null, $just($do('hr', 'dw_admin_set_day', $A, gmdate('Y-m-d', strtotime("$start +2 day")), [$W[0] => 'in', $W[1] => 'half'], [], 'forgotten')), true);
    $L->scenario('HR changes a saved day', null, $just($do('hr', 'dw_admin_set_day', $A, $start, [$W[0] => 'half'], [], 'wrong')), true);
    $L->scenario('an advance', null, $just($do('cash', 'dw_add_advance', $W[1], $A, '120', 'x')), true);

    /* ------------------------------------------------------------------ paying and cancelling */
    $pay = function () use ($L, $U, $A, $start, $photo) {
        return function (&$keys) use ($L, $U, $A, $start, $photo) {
            wp_set_current_user($U['cash']);
            $seal = ''; $key = '';
            $L->aside(function () use ($L, $A, $start, &$seal, &$key, &$keys, $photo) { $seal = $L->call('dw_payout', $A, $start)['seal']; $key = $photo($keys); });
            $site = $L->call('dw_site', $A);
            if (!$site) { $L->call('dw_drop_photo', $key, 'unread'); return ['error' => 'unread']; }   // dw_mark_paid() asks this before there is a photo
            $r = $L->call('services')->dailyPayouts()->pay($L->call('dw_pay_site', $site), $start, $key, $seal, true);
            if (isset($r['error'])) $L->call('dw_drop_photo', $key, $r['error']);
            return isset($r['id']) ? 'paid' : $r;
        };
    };
    $L->scenario('pay a week', null, $pay, true, 1);
    $paid = function () use ($L, $pay, $max) { $keys = []; $pay()($keys); foreach ($keys as $k) @unlink($L->call('private_files_path', 'workforce-one-daily-workers', $k)); return $max('payouts'); };
    $cancel = function ($handed, $who = []) use ($do) { return function ($id) use ($do, $handed, $who) { return $do('hr', 'dw_cancel_payout', $id, 'a day was missing', $handed, $who); }; };
    $L->scenario('cancel, nobody had the money', $paid, $cancel('none'), true);
    $L->scenario('cancel, everybody had it', $paid, $cancel('all'), true);
    $L->scenario('cancel, one had it', $paid, $cancel('some', [$W[1]]), true);
    $L->scenario('pay again after cancelling', function () use ($paid, $cancel) { $cancel('all')($paid())(); }, $pay, true, 1);
    $L->scenario('cancel again', function () use ($paid, $cancel) { $cancel('all')($paid())(); return $paid(); }, $cancel('all'), true);
    $L->scenario('replace the photo', $paid, function ($id) use ($L, $U, $photo) {
        return function (&$keys) use ($L, $U, $photo, $id) {
            wp_set_current_user($U['hr']);
            $key = '';
            $L->aside(function () use (&$key, &$keys, $photo) { $key = $photo($keys); });
            $e = $L->call('services')->dailyPayouts()->replacePhoto($id, 'Lab site', $key, 'another site');
            if ($e !== '') $L->call('dw_drop_photo', $key, $e);
            return $e;
        };
    }, true, 1);

    /* ------------------------------------------------------------------ workers and rules */
    $new = ['name' => 'Lab new', 'mobile' => '', 'trade' => 'Helper', 'daily_rate' => '390', 'hourly_rate' => '', 'subcontractor' => '', 'notes' => '', 'rating' => '0', 'status' => 'active', 'nid' => '', 'nid_kind' => 'eg', 'pin' => ''];
    $L->scenario('add a worker on site', null, $just(function () use ($do, $A, $new) { $r = $do('fm', 'dw_quick_add', $A, $new)(); return isset($r['id']) ? 'added' : $r; }), true);
    $L->scenario('change a rate above the maximum', null, $just($do('hr', 'dw_save_worker', ['name' => 'Lab worker 0', 'daily_rate' => '450'] + $new, $W[0], true, ['sure' => true, 'site' => $B])), true);
    $L->scenario('move a worker', null, $just($do('hr', 'dw_move', $W[0], $B, $today)), true);
    $L->scenario('delete a worker', function () use ($wpdb, $p, $W) { $wpdb->delete($p . 'ews_dw_advances', ['worker_id' => $W[0]]); $wpdb->query("UPDATE {$p}ews_dw_days SET mark='out',amount=0 WHERE worker_id={$W[0]}"); }, $just($do('hr', 'dw_delete_worker', $W[0])), true);
    $L->options = ['ews_dw_settings'];
    $L->base = $L->rows();
    $L->scenario('the settings', null, $just(function () use ($L, $U, $A, $B) {
        wp_set_current_user($U['hr']);
        $_POST = $_REQUEST = ['_wpnonce' => wp_create_nonce('ews_dw_settings'), 'dw_mode' => 'both', 'dw_period' => 'weekly', 'dw_hourly_rate' => '60', 'dw_week_start' => '6', 'dw_trade' => ['Helper', 'Carpenter'], 'dw_max' => ['420', ''], 'dw_max_other' => '500', 'dw_rest_shown' => '1', 'dw_rest_days' => ['5', '6'], 'dw_subcontractors' => '',
            'sites' => [$A => ['on' => '1', 'project' => 'New name', 'foremen' => [$U['fm']]], $B => ['project' => '']]];
        try { return $L->o->dw_settings_save(); } finally { $_POST = $_REQUEST = []; }
    }), false);
    $L->options = [];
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
    foreach (['dwlab1', 'dwlab2', 'dwlab3'] as $l) if ($u = username_exists($l)) wp_delete_user($u);
}
echo "LAB DONE\n";
flush();
posix_kill(getmypid(), SIGKILL);   // the jobs that thousands of tries left for the end of the request are not wanted
