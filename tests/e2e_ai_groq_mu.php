<?php
/**
 * Test only (tests/e2e_ai_groq.py): copied to the test site's mu-plugins and removed by the test; never part of the plugin.
 * Answers every request to Groq's API, in order, from the queue in the option ews_e2e_groq_queue (each {status, body} or
 * {error: true}; an empty queue answers 500), and logs every request in ews_e2e_groq_log ({url, headers, body}). Requests to
 * Google's Gemini API are only logged (ews_e2e_gemini_log) and answered 500, so a test sees any that should not happen.
 */
add_filter('pre_http_request', function ($pre, $args, $url) {
    $reply = function ($code, $body) { return ['headers' => new WpOrg\Requests\Utility\CaseInsensitiveDictionary([]), 'body' => (string) $body, 'response' => ['code' => (int) $code, 'message' => ''], 'cookies' => [], 'filename' => null]; };
    if (strpos((string) $url, 'generativelanguage.googleapis.com') !== false) {
        $log = (array) get_option('ews_e2e_gemini_log', []);
        $log[] = ['url' => (string) $url];
        update_option('ews_e2e_gemini_log', $log, false);
        return $reply(500, '{"error":{"code":500,"message":"not in this test"}}');
    }
    if (strpos((string) $url, 'api.groq.com') === false) return $pre;
    $log = (array) get_option('ews_e2e_groq_log', []);
    $log[] = ['url' => (string) $url, 'headers' => (array) ($args['headers'] ?? []), 'body' => (string) ($args['body'] ?? '')];
    update_option('ews_e2e_groq_log', $log, false);
    $queue = (array) get_option('ews_e2e_groq_queue', []);
    $next = array_shift($queue);
    update_option('ews_e2e_groq_queue', $queue, false);
    if (!is_array($next)) return $reply(500, '{"error":{"message":"empty test queue"}}');
    if (!empty($next['error'])) return new WP_Error('http_request_failed', 'cURL error 28: timed out');
    return $reply($next['status'] ?? 200, $next['body'] ?? '');
}, 10, 3);
