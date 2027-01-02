<?php
/**
 * The lab of "a poll is saved whole or not at all" (#148, docs/tasks/polls-hardening.md). Run by tests/e2e_polls_atomic.py, never part of the plugin:
 *   wp eval-file tests/polls_atomic_lab.php [only-these-scenarios (a regex)]
 * The engine (every fault at every statement): tests/atomic_lab.php. Each scenario is what a person presses, with its form or link.
 */
require_once __DIR__ . '/atomic_lab.php';
global $wpdb;
$only = $args[0] ?? '';
$p = $wpdb->prefix;
$wpdb->suppress_errors(true);
$TABLES = ['polls', 'poll_options', 'poll_votes', 'poll_notices', 'notifications'];
$SAVED = $wpdb->get_results("SELECT option_name,option_value,autoload FROM {$wpdb->options} WHERE option_name LIKE 'ews\\_%' OR option_name='cron'", ARRAY_A);
$whole = new Lab(array_merge($TABLES, ['employees', 'departments', 'audit_log']));
$KEEP = $whole->rows();
remove_filter('query', [$whole, 'watch'], 10);
$L = new Lab($TABLES, '', '/poll_error=save\b|^.?save.?$/');

/** What must be true of the polls, whatever happened. */
$RULES = function (mysqli $db) use ($p) {
    $n = function ($q) use ($db) { $r = $db->query($q); return $r ? (int) $r->fetch_row()[0] : 0; };
    $bad = [];
    if ($n("SELECT COUNT(*) FROM {$p}ews_poll_votes v LEFT JOIN {$p}ews_poll_options o ON o.id=v.option_id AND o.poll_id=v.poll_id LEFT JOIN {$p}ews_polls q ON q.id=v.poll_id WHERE o.id IS NULL OR q.id IS NULL")) $bad[] = 'a vote without its choice or its poll';
    if ($n("SELECT COUNT(*) FROM {$p}ews_polls q WHERE (SELECT COUNT(*) FROM {$p}ews_poll_options o WHERE o.poll_id=q.id)<2")) $bad[] = 'a poll with fewer than two choices';
    if ($n("SELECT COUNT(*) FROM (SELECT user_id FROM {$p}ews_notifications WHERE entity='poll' GROUP BY user_id,entity_id HAVING COUNT(*)>1) x")) $bad[] = 'somebody told twice';
    return $bad;
};

$fatal = true;
register_shutdown_function(function () use (&$fatal) { if ($fatal) echo "LAB STOPPED\n"; });
try {
    foreach (array_merge($TABLES, ['employees', 'departments']) as $t) $wpdb->query("DELETE FROM {$p}ews_$t");
    $U = ['admin' => 1];
    $E = [];
    foreach (['polllab1', 'polllab2', 'polllab3'] as $i => $l) {
        $U[$l] = (int) (username_exists($l) ?: wp_create_user($l, $l . 'pass', "$l@example.com"));
        $wpdb->insert($p . 'ews_employees', ['name' => "Poll lab $i", 'domain_name' => $l, 'email' => "$l@example.com", 'wp_user_id' => $U[$l], 'active' => 1, 'attendance_enabled' => 1]);
        $E[] = (int) $wpdb->insert_id;
    }
    $make = function (string $q, array $over = [], array $votes = []) use ($wpdb, $p, $E, $U) {
        $wpdb->insert($p . 'ews_polls', $over + ['question' => $q, 'description' => '', 'status' => 'active', 'show_homepage' => 1, 'results_visibility' => 'after_vote', 'allow_change' => 1, 'anonymous' => 0, 'created_by' => 1, 'created_at' => '2026-01-01 00:00:00']);
        $id = (int) $wpdb->insert_id;
        $o = [];
        foreach (['A', 'B', 'C'] as $k => $t) { $wpdb->insert($p . 'ews_poll_options', ['poll_id' => $id, 'option_text' => $t, 'sort_order' => $k]); $o[] = (int) $wpdb->insert_id; }
        foreach ($votes as $who => $choice) $wpdb->insert($p . 'ews_poll_votes', ['poll_id' => $id, 'option_id' => $o[$choice], 'employee_id' => $E[$who], 'user_id' => $U['polllab' . ($who + 1)], 'voted_at' => '2026-01-02 00:00:00']);
        return [$id, $o];
    };
    $make('Another poll', [], [0 => 1, 1 => 2]);
    $L->base = $L->rows();
    $L->only = $only;
    $L->users = array_values($U);
    $L->settings = true;
    $L->rules = $RULES;
    $L->refs = ['poll_id' => 'polls', 'option_id' => 'poll_options'];
    $L->random = ['rev', 'push_url'];

    $send = function (string $who, string $fn, string $nonce, array $fields) use ($L, $U) {
        return function () use ($L, $U, $who, $fn, $nonce, $fields) {
            if (!method_exists($L->o, $fn)) return 'there is no ' . $fn;
            wp_set_current_user($U[$who]);
            $_POST = $_GET = $_REQUEST = $fields + ['ews_poll_nonce' => wp_create_nonce($nonce)];
            try { return $L->o->$fn(); } finally { $_POST = $_GET = $_REQUEST = []; }
        };
    };
    $rev = function (int $id) use ($wpdb, $p) { return (string) ($wpdb->get_row("SELECT * FROM {$p}ews_polls WHERE id=$id")->rev ?? ''); };
    $fields = ['question' => 'Lab?', 'description' => 'Words', 'options' => ['One', 'Two', 'Three'], 'starts_at' => '', 'ends_at' => '', 'audience_department_id' => '0', 'results_visibility' => 'after_vote', 'allow_change' => '1', 'active' => '1', 'show_homepage' => '1', 'admin_results' => 'always', 'min_votes' => '0'];
    $just = function ($act) { return function () use ($act) { return $act; }; };

    $L->scenario('a new poll', null, $just($send('admin', 'poll_save', 'ews_poll_save', ['poll_id' => '0'] + $fields)), true);
    $edit = function (array $votes, array $change) use ($make, $send, $rev, $fields) {
        return [function () use ($make, $votes) { return $make('Lab?', ['description' => 'Words'], $votes)[0]; },
            function ($id) use ($send, $rev, $change, $fields) { return $send('admin', 'poll_save', 'ews_poll_save', $change + ['poll_id' => (string) $id, 'rev' => $rev($id), 'options' => ['A', 'B', 'C']] + $fields); }];
    };
    [$a, $b] = $edit([], ['options' => ['A', 'New', 'Newer', 'C']]);
    $L->scenario('other choices', $a, $b, true);
    [$a, $b] = $edit([0 => 1], ['ends_at' => '2031-01-01T10:00']);
    $L->scenario('another end, with votes', $a, $b, true);
    $voting = function (array $votes) use ($make, $send) {
        return [function () use ($make, $votes) { return $make('Lab?', [], $votes); }, function ($x) use ($send) { return $send('polllab1', 'poll_vote', 'ews_poll_vote_' . $x[0], ['poll_id' => (string) $x[0], 'option_id' => (string) $x[1][2]]); }];
    };
    [$a, $b] = $voting([1 => 0]);
    $L->scenario('a vote', $a, $b, true);
    [$a, $b] = $voting([0 => 0, 1 => 0]);
    $L->scenario('a changed vote', $a, $b, true);
    foreach (['publish' => ['status' => 'inactive'], 'hide' => [], 'close' => [], 'archive' => [], 'restore' => ['status' => 'archived'], 'reopen' => ['status' => 'active', 'ends_at' => '2031-01-01 00:00:00'], 'homepage' => []] as $what => $over) {
        $L->scenario("$what a poll", function () use ($make, $over, $what, $send, $rev, $wpdb, $p) {
            $id = $make('Lab?', $over, [0 => 1, 1 => 0])[0];
            if ($what === 'reopen') $wpdb->update($p . 'ews_polls', ['status' => 'closed'], ['id' => $id]);
            return $id;
        }, function ($id) use ($send, $what, $rev) {
            return $send('admin', 'poll_' . $what, 'ews_poll_' . $what . '_' . $id, ['poll_id' => (string) $id, 'rev' => $rev($id), 'to' => '0']);
        }, true);
    }
    // The audience is written down; one batch tells them.
    $L->scenario('tell a batch', function () use ($make, $L) {
        $id = $make('Lab?', method_exists($L->o, 'polls_tick') ? ['notify' => 1] : [])[0];
        if (method_exists($L->o, 'polls_tick')) $L->call('poll_notices')->fill();
        return $id;
    }, $just(function () use ($L) {
        if (!method_exists($L->o, 'polls_tick')) return 'there is no polls_tick';
        $r = $L->call('poll_notices')->tell();
        return $r === null ? 'save' : 'told ' . (int) $r;
    }), false);
    // Who is told is written down. (A batch of pushes is two saves, marked before it is sent: tests/e2e_polls_hardening.py.)
    $L->scenario('write down who is told', function () use ($make, $L) {
        return $make('Lab?', method_exists($L->o, 'polls_tick') ? ['notify' => 1] : [])[0];
    }, $just(function () use ($L) {
        if (!method_exists($L->o, 'polls_tick')) return 'there is no polls_tick';
        return $L->call('poll_notices')->fill() ? 'done' : 'save';
    }), false);
    $fatal = false;
} catch (Throwable $e) {
    echo 'LAB ERROR ', $e->getMessage(), ' ', $e->getFile(), ':', $e->getLine(), "\n", $e->getTraceAsString(), "\n";
} finally {
    $whole->restore($KEEP);
    $side = $whole->side;
    $side->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE 'ews\\_%' OR option_name='cron'");
    foreach ($SAVED as $r) $side->query("INSERT INTO {$wpdb->options} (option_name,option_value,autoload) VALUES ('" . implode("','", array_map([$side, 'real_escape_string'], $r)) . "')");
    wp_cache_flush();
    require_once ABSPATH . 'wp-admin/includes/user.php';
    foreach (['polllab1', 'polllab2', 'polllab3'] as $l) if ($u = username_exists($l)) wp_delete_user($u);
}
echo "LAB DONE\n";
flush();
posix_kill(getmypid(), SIGKILL);   // the jobs that hundreds of tries left for the end of the request are not wanted
