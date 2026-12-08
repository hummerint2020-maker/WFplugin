<?php
/**
 * Test only (tests/load/run.py): copied to mu-plugins for the load test and removed after it. A fake Unlimited Messaging API that
 * answers at once and keeps nothing (the e2e fake logs every request in an option, which would itself be the bottleneck here).
 * WP-Cron is never spawned: the load test runs the background jobs itself.
 */
add_filter('ews_whatsapp_gap', function () { return 0; });
add_filter('pre_http_request', function ($pre, $args, $url) {
    $reply = function ($code, $body) { return ['headers' => new WpOrg\Requests\Utility\CaseInsensitiveDictionary([]), 'body' => wp_json_encode($body), 'response' => ['code' => $code, 'message' => ''], 'cookies' => [], 'filename' => null]; };
    if (strpos((string) $url, 'wp-cron.php') !== false) return $reply(200, '');
    if (strpos((string) $url, 'api.unlimitedmessaging.app') === false) return $pre;
    $method = strtoupper((string) ($args['method'] ?? 'GET'));
    $path = (string) parse_url((string) $url, PHP_URL_PATH);
    $acc = ['id' => 'acc_1', 'channel' => 'WHATSAPP_BAILYES', 'status' => 'ACTIVE', 'phone' => '201009998887', 'name' => 'Load', 'sendIntervalSeconds' => 5, 'syncExternalMessages' => true];
    if ($method === 'GET' && $path === '/account') return $reply(200, [$acc]);
    if ($method === 'GET' && strpos($path, '/account/') === 0) return $reply(200, $acc);
    if ($method === 'POST' && $path === '/message') return $reply(201, ['id' => 'msg_' . bin2hex(random_bytes(6)), 'status' => 'PENDING']);
    if ($method === 'GET' && $path === '/message') return $reply(200, ['data' => [], 'total' => 0, 'page' => 1, 'limit' => 100, 'totalPages' => 1]);
    return $reply(404, ['message' => 'not found']);
}, 10, 3);
