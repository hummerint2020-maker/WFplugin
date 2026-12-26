<?php
/**
 * Test only (tests/e2e_office_days.py): copied to the test site's mu-plugins and removed by the test; never part of the plugin.
 * The option ews_e2e_od: fail = the reads whose SQL contains this text cannot be made; max = the largest run; nonce = answer the current
 * session's nonce of this action; busy = the save's lock is taken; lost = the connection is lost before the query with this text (what was written is
 * undone and the query runs on its own, as when wpdb connects again).
 */
if (defined('WP_CLI') && WP_CLI) return;
$ews_od = get_option('ews_e2e_od');
if (!is_array($ews_od)) return;
if (!empty($ews_od['fail'])) add_filter('query', function ($q) use ($ews_od) { return strpos($q, $ews_od['fail']) !== false ? "SELECT '" . preg_replace('/[^a-z_]/', '', $ews_od['fail']) . "' FROM ews_e2e_no_such_table" : $q; });
if (!empty($ews_od['busy'])) add_filter('query', function ($q) { return strpos($q, 'GET_LOCK(') !== false && strpos($q, 'office_days_save') !== false ? 'SELECT 0' : $q; });
if (!empty($ews_od['lost'])) add_filter('query', function ($q) use ($ews_od) {
    if (strpos($q, $ews_od['lost']) !== false) mysqli_query($GLOBALS['wpdb']->dbh, 'ROLLBACK'); // phpcs:ignore
    return $q;
});
if (!empty($ews_od['max'])) add_filter('ews_office_days_max', function () use ($ews_od) { return (int) $ews_od['max']; });
if (!empty($ews_od['nonce'])) add_action('template_redirect', function () use ($ews_od) { die('nonce:' . wp_create_nonce($ews_od['nonce'])); }, 0); // phpcs:ignore
