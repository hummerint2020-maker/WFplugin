<?php
/**
 * Test only (tests/e2e_polls_hardening.py), never part of the plugin: what a request asks for with its own headers, "nth|milliseconds|regex" on the SQL.
 * X-Polls-Pause: waits before that statement (two people at the same moment). X-Polls-Refuse: the database refuses it. X-Polls-Cut: the connection is closed just
 * before it. X-Polls-Count: the number of queries at the end of the page. X-Polls-Nonce: answers the signed-in person's own nonce of that name.
 */
if (!defined('ABSPATH')) exit;
$GLOBALS['wfo_polls_ask'] = [];   // read now: later WordPress adds slashes to $_SERVER
foreach (['PAUSE', 'REFUSE', 'CUT'] as $k) if (!empty($_SERVER['HTTP_X_POLLS_' . $k])) $GLOBALS['wfo_polls_ask'][$k] = explode('|', (string) $_SERVER['HTTP_X_POLLS_' . $k], 3);
if ($GLOBALS['wfo_polls_ask']) add_filter('query', function ($sql) {
    global $wpdb;
    static $seen = [];
    foreach ($GLOBALS['wfo_polls_ask'] as $k => [$nth, $ms, $re]) {
        if (!preg_match('~' . $re . '~is', (string) $sql)) continue;
        $seen[$k] = ($seen[$k] ?? 0) + 1;
        if ($seen[$k] !== (int) $nth) continue;
        if ($k === 'PAUSE') usleep((int) $ms * 1000);
        if ($k === 'REFUSE') $sql = 'SELECT wfo_refused_by_the_test FROM';
        if ($k === 'CUT') {
            $side = new mysqli(DB_HOST, DB_USER, DB_PASSWORD, DB_NAME);
            $side->query('KILL ' . (int) mysqli_thread_id($wpdb->__get('dbh')));
            usleep(300000);
        }
    }
    return $sql;
}, 10);
if (!empty($_SERVER['HTTP_X_POLLS_COUNT'])) add_action('shutdown', function () { global $wpdb; echo '<!--POLLSQ=' . (int) $wpdb->num_queries . '-->'; }, 0);
if (!empty($_SERVER['HTTP_X_POLLS_NONCE'])) add_action('init', function () { echo 'NONCE=' . wp_create_nonce((string) wp_unslash($_SERVER['HTTP_X_POLLS_NONCE'])); exit; }, 999);
