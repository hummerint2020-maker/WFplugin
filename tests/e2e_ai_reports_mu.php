<?php
/**
 * Test only (tests/e2e_ai_reports.py): copied to the test site's mu-plugins and removed by the test; never part of the plugin.
 * Answers every request to Google's Gemini API, in order, from the queue in the option ews_e2e_ai_queue (each {status, body} or
 * {error: true}; an empty queue answers 500), and logs every request in ews_e2e_ai_log ({url, headers, body}). The list of
 * models is answered from ews_e2e_ai_models (empty by default). Nothing leaves the test site.
 */
add_filter('pre_http_request', function ($pre, $args, $url) {
    if (strpos((string) $url, 'generativelanguage.googleapis.com') === false) return $pre;
    $log = (array) get_option('ews_e2e_ai_log', []);
    $log[] = ['url' => (string) $url, 'headers' => (array) ($args['headers'] ?? []), 'body' => (string) ($args['body'] ?? '')];
    update_option('ews_e2e_ai_log', $log, false);
    $reply = function ($code, $body) { return ['headers' => new WpOrg\Requests\Utility\CaseInsensitiveDictionary([]), 'body' => (string) $body, 'response' => ['code' => (int) $code, 'message' => ''], 'cookies' => [], 'filename' => null]; };
    if (strpos((string) $url, '/models?') !== false) return $reply(200, (string) get_option('ews_e2e_ai_models', '{"models":[]}'));
    $queue = (array) get_option('ews_e2e_ai_queue', []);
    $next = array_shift($queue);
    update_option('ews_e2e_ai_queue', $queue, false);
    if (!is_array($next)) return $reply(500, '{"error":{"code":500,"message":"empty test queue"}}');
    if (!empty($next['error'])) return new WP_Error('http_request_failed', 'cURL error 28: timed out');
    return $reply($next['status'] ?? 200, $next['body'] ?? '');
}, 10, 3);
