<?php
/**
 * Test only (tests/load/run.py): where a request's time goes. Active only for a request with the X-Load-Profile header (a name):
 * the time of each phase of WordPress, and every query grouped by its shape and by the plugin function that ran it, written to
 * wp-content/load-profile/<name>.json at the end of the request.
 */
/** Writes the profile of what ran since $marks['start'] (also called by the load test for a job run with wp eval). */
function ews_load_profile_write($name, array $m) {
    global $wpdb;
    $end = microtime(true); $t0 = $m['start'];
    $marks = []; foreach ($m as $k => $t) $marks[$k] = round(($t - $t0) * 1000, 1); $marks['end'] = round(($end - $t0) * 1000, 1);
    $shape = []; $caller = []; $db = 0.0;
    foreach ((array) $wpdb->queries as $q) {
        [$sql, $secs, $stack] = [$q[0], (float) $q[1], (string) $q[2]];
        $db += $secs;
        $k = substr(preg_replace(['/\s+/', "/'[^']*'/", '/\b\d+\b/'], [' ', '?', 'N'], $sql), 0, 160);
        $shape[$k] = ['n' => ($shape[$k]['n'] ?? 0) + 1, 'ms' => ($shape[$k]['ms'] ?? 0) + $secs * 1000];
        $frames = array_map('trim', explode(',', $stack));
        $ours = array_values(array_filter($frames, function ($f) { return strpos($f, 'EWS_Manager') !== false || strpos($f, 'WorkforceOne') !== false; }));
        $c = $ours ? implode(' > ', array_slice($ours, -3)) : implode(' > ', array_slice($frames, -2));
        $caller[$c] = ['n' => ($caller[$c]['n'] ?? 0) + 1, 'ms' => ($caller[$c]['ms'] ?? 0) + $secs * 1000];
    }
    $top = function ($a, $by = 'n') { uasort($a, function ($x, $y) use ($by) { return $y[$by] <=> $x[$by]; }); return array_map(function ($v) { return ['n' => $v['n'], 'ms' => round($v['ms'], 1)]; }, array_slice($a, 0, 12, true)); };
    $slow = []; foreach ((array) $wpdb->queries as $q) $slow[] = ['ms' => round($q[1] * 1000, 1), 'sql' => substr(preg_replace('/\s+/', ' ', $q[0]), 0, 300), 'by' => substr((string) $q[2], -200)];
    usort($slow, function ($x, $y) { return $y['ms'] <=> $x['ms']; });
    $dir = WP_CONTENT_DIR . '/load-profile'; if (!is_dir($dir)) @mkdir($dir);
    @file_put_contents($dir . '/' . preg_replace('/[^a-z0-9_-]/i', '', $name) . '.json', wp_json_encode([
        'uri' => $_SERVER['REQUEST_URI'] ?? $name, 'total_ms' => $marks['end'], 'queries' => count((array) $wpdb->queries), 'db_ms' => round($db * 1000, 1),
        'memory_mb' => round(memory_get_peak_usage() / 1048576, 1), 'marks_ms' => $marks, 'by_shape' => $top($shape), 'by_caller' => $top($caller), 'by_caller_ms' => $top($caller, 'ms'), 'slowest' => array_slice($slow, 0, 8)], JSON_PRETTY_PRINT));
}
if (empty($_SERVER['HTTP_X_LOAD_PROFILE'])) return;
if (!defined('SAVEQUERIES')) define('SAVEQUERIES', true);
$GLOBALS['ews_load_marks'] = ['start' => $_SERVER['REQUEST_TIME_FLOAT'] ?? microtime(true)];
foreach (['muplugins_loaded', 'plugins_loaded', 'setup_theme', 'init', 'wp_loaded', 'admin_init', 'admin_post_ews31_time_event', 'template_redirect', 'wp_redirect_status'] as $h)
    add_action($h, function ($x = null) use ($h) { if (!isset($GLOBALS['ews_load_marks'][$h])) $GLOBALS['ews_load_marks'][$h] = microtime(true); return $x; }, -1000);
add_filter('wp_redirect', function ($to) { $GLOBALS['ews_load_marks']['redirect'] = microtime(true); return $to; }, -1000);
register_shutdown_function(function () { ews_load_profile_write($_SERVER['HTTP_X_LOAD_PROFILE'], $GLOBALS['ews_load_marks']); });
