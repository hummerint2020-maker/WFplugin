<?php
/**
 * Test only (tests/e2e_schedule_planner.py): copied to the test site's mu-plugins and removed by the test; never part of the plugin.
 * Answers every request to Google's Gemini API from the option ews_e2e_gemini ({status, body, retry} or {error: true}) and keeps
 * what was sent in ews_e2e_gemini_sent ({url, headers, body}). Nothing leaves the test site.
 */
add_filter('pre_http_request', function ($pre, $args, $url) {
    if (strpos((string) $url, 'generativelanguage.googleapis.com') === false) return $pre;
    update_option('ews_e2e_gemini_sent', ['url' => (string) $url, 'headers' => (array) ($args['headers'] ?? []), 'body' => (string) ($args['body'] ?? '')], false);
    $s = (array) get_option('ews_e2e_gemini', []);
    if (!empty($s['error'])) return new WP_Error('http_request_failed', 'cURL error 28: timed out');
    return ['headers' => new WpOrg\Requests\Utility\CaseInsensitiveDictionary(!empty($s['retry']) ? ['retry-after' => (string) $s['retry']] : []),
        'body' => (string) ($s['body'] ?? ''), 'response' => ['code' => (int) ($s['status'] ?? 200), 'message' => 'OK'], 'cookies' => [], 'filename' => null];
}, 10, 3);
