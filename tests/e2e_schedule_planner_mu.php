<?php
/**
 * Test only (tests/e2e_schedule_planner.py): copied to the test site's mu-plugins and removed by the test; never part of the plugin.
 * Answers every request to Google's Gemini API from the option ews_e2e_gemini ({status, body, retry} or {error: true}) and keeps
 * what was sent in ews_e2e_gemini_sent ({url, headers, body}). Nothing leaves the test site.
 */
add_filter('pre_http_request', function ($pre, $args, $url) {
    if (strpos((string) $url, 'generativelanguage.googleapis.com') === false) return $pre;
    $s = (array) get_option('ews_e2e_gemini', []);
    $reply = function ($code, $body) { return ['headers' => new WpOrg\Requests\Utility\CaseInsensitiveDictionary([]), 'body' => $body, 'response' => ['code' => $code, 'message' => ''], 'cookies' => [], 'filename' => null]; };
    // The list of models (asked when the model in use is not available) and a model that is not.
    if (strpos((string) $url, '/models?') !== false) { update_option('ews_e2e_gemini_listed', 1, false); return $reply(200, (string) ($s['models'] ?? '{"models":[]}')); }
    if (!empty($s['quota']) && strpos((string) $url, '/models/' . $s['quota'] . ':') !== false) return $reply(429, '{"error":{"code":429,"message":"You exceeded your current quota.","status":"RESOURCE_EXHAUSTED"}}');
    if (!empty($s['busy']) && strpos((string) $url, '/models/' . $s['busy'] . ':') !== false) return $reply(503, '{"error":{"code":503,"message":"This model is currently experiencing high demand.","status":"UNAVAILABLE"}}');
    if (!empty($s['missing']) && strpos((string) $url, '/models/' . $s['missing'] . ':') !== false) return $reply(404, '{"error":{"code":404,"message":"models/' . $s['missing'] . ' is not found for API version v1beta","status":"NOT_FOUND"}}');
    // A day changed by hand on the page while Gemini thinks (3.31.171): the draft is changed here, before the answer comes back.
    if (!empty($s['edit_during'])) {
        [$key, $eid, $date, $status] = $s['edit_during'];
        $d = get_transient($key);
        // '__replan__': "Plan again" while Gemini thinks (a new draft: another attempt, revision 1).
        if (is_array($d) && $status === '__replan__') { $d['attempt']++; $d['rev'] = 1; $d['batches'] = []; set_transient($key, $d, HOUR_IN_SECONDS); }
        elseif (is_array($d)) { $d['cells'][(int) $eid][$date] = ['status' => $status, 'src' => 'manual']; $d['rev']++; set_transient($key, $d, HOUR_IN_SECONDS); }
    }
    update_option('ews_e2e_gemini_sent', ['url' => (string) $url, 'headers' => (array) ($args['headers'] ?? []), 'body' => (string) ($args['body'] ?? '')], false);
    if (!empty($s['error'])) return new WP_Error('http_request_failed', 'cURL error 28: timed out');
    return ['headers' => new WpOrg\Requests\Utility\CaseInsensitiveDictionary(!empty($s['retry']) ? ['retry-after' => (string) $s['retry']] : []),
        'body' => (string) ($s['body'] ?? ''), 'response' => ['code' => (int) ($s['status'] ?? 200), 'message' => 'OK'], 'cookies' => [], 'filename' => null];
}, 10, 3);
