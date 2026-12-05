<?php
/**
 * Test only (tests/e2e_whatsapp.py): copied to the test site's mu-plugins and removed by the test; never part of the plugin.
 * A fake Unlimited Messaging API (api.unlimitedmessaging.app), from options the test sets:
 *  - ews_e2e_wa_log: every request ({method, url, headers, body});
 *  - ews_e2e_wa_accounts: the accounts GET /account lists (GET /account/{id} answers one of them, else 404);
 *  - ews_e2e_wa_in: the received messages (the test "is" the employee by adding to it);
 *  - ews_e2e_wa_out: what was sent (POST /message appends {id, direction OUT, interlocutor, content + the Free plan's watermark, status});
 *  - ews_e2e_wa_send_queue: answers for the next POSTs, in order ({status, body} or {error: true}); empty: 201 with a new id;
 *  - ews_e2e_wa_status: provider id => status for GET /message?direction=OUT (UNDELIVERABLE…).
 * GET /message applies direction, after (inclusive), interlocutor, isGroup, messagingAccountId, sort, page and limit, as the API does.
 * The pause between sends is 0 here, and WP-Cron is never spawned while this test runs (the test runs the minute job itself).
 */
add_filter('ews_whatsapp_gap', function () { return 0; });
add_filter('pre_http_request', function ($pre, $args, $url) {
    if (strpos((string) $url, 'wp-cron.php') !== false) return ['headers' => [], 'body' => '', 'response' => ['code' => 200, 'message' => ''], 'cookies' => [], 'filename' => null];
    if (strpos((string) $url, 'api.unlimitedmessaging.app') === false) return $pre;
    $reply = function ($code, $body) { return ['headers' => new WpOrg\Requests\Utility\CaseInsensitiveDictionary([]), 'body' => is_string($body) ? $body : wp_json_encode($body), 'response' => ['code' => (int) $code, 'message' => ''], 'cookies' => [], 'filename' => null]; };
    $method = strtoupper((string) ($args['method'] ?? 'GET'));
    $log = (array) get_option('ews_e2e_wa_log', []);
    $log[] = ['method' => $method, 'url' => (string) $url, 'headers' => (array) ($args['headers'] ?? []), 'body' => (string) ($args['body'] ?? '')];
    update_option('ews_e2e_wa_log', $log, false);
    $path = (string) parse_url((string) $url, PHP_URL_PATH);
    parse_str((string) parse_url((string) $url, PHP_URL_QUERY), $q);
    $accounts = (array) get_option('ews_e2e_wa_accounts', []);
    if ($method === 'GET' && $path === '/account') return $reply(200, $accounts);
    if ($method === 'GET' && strpos($path, '/account/') === 0) {
        foreach ($accounts as $a) if (($a['id'] ?? '') === rawurldecode(substr($path, 9))) return $reply(200, $a);
        return $reply(404, ['message' => 'not found']);
    }
    if ($method === 'POST' && $path === '/message') {
        $queue = (array) get_option('ews_e2e_wa_send_queue', []);
        $next = array_shift($queue);
        update_option('ews_e2e_wa_send_queue', $queue, false);
        if (is_array($next) && !empty($next['error']) && empty($next['send'])) return new WP_Error('http_request_failed', 'cURL error 28: timed out');
        if (is_array($next) && empty($next['send'])) return $reply($next['status'] ?? 500, $next['body'] ?? '');
        $b = json_decode((string) ($args['body'] ?? ''), true);
        $id = 'msg_' . substr(md5(uniqid('', true)), 0, 12);
        $out = (array) get_option('ews_e2e_wa_out', []);
        $out[] = ['id' => $id, 'direction' => 'OUT', 'fromMe' => true, 'sentViaUm' => true, 'channel' => 'WHATSAPP', 'isGroup' => false, 'messagingAccountId' => $b['accountId'] ?? '',
            'interlocutor' => $b['recipient'] ?? '', 'content' => ($b['text'] ?? '') . "\n\nSent with UnlimitedMessaging.app", 'status' => 'SENT', 'sentAt' => gmdate('Y-m-d\TH:i:s.000\Z'), 'attachments' => []];
        update_option('ews_e2e_wa_out', $out, false);
        if (is_array($next) && !empty($next['send'])) return new WP_Error('http_request_failed', 'cURL error 28: timed out');   // sent, but the answer was lost
        return $reply(201, ['id' => $id, 'status' => 'PENDING', 'recipient' => $b['recipient'] ?? '']);
    }
    if ($method === 'GET' && $path === '/message') {
        $dir = $q['direction'] ?? '';
        $all = $dir === 'OUT' ? (array) get_option('ews_e2e_wa_out', []) : (array) get_option('ews_e2e_wa_in', []);
        $status = (array) get_option('ews_e2e_wa_status', []);
        $after = isset($q['after']) ? strtotime((string) $q['after']) : 0;
        $rows = array_values(array_filter($all, function ($m) use ($q, $after) {
            if (isset($q['interlocutor']) && ($m['interlocutor'] ?? '') !== $q['interlocutor']) return false;
            if (($q['isGroup'] ?? '') === 'false' && !empty($m['isGroup'])) return false;
            if (!empty($q['messagingAccountId']) && ($m['messagingAccountId'] ?? '') !== $q['messagingAccountId']) return false;
            return strtotime((string) ($m['sentAt'] ?? '')) >= $after;
        }));
        foreach ($rows as &$r) if (isset($status[$r['id']])) $r['status'] = $status[$r['id']];
        unset($r);
        usort($rows, function ($a, $b) use ($q) { $c = strcmp((string) $a['sentAt'], (string) $b['sentAt']); return ($q['sort'] ?? 'desc') === 'asc' ? $c : -$c; });
        $limit = max(1, (int) ($q['limit'] ?? 20));
        $page = max(1, (int) ($q['page'] ?? 1));
        return $reply(200, ['data' => array_slice($rows, ($page - 1) * $limit, $limit), 'total' => count($rows), 'page' => $page, 'limit' => $limit, 'totalPages' => max(1, (int) ceil(count($rows) / $limit))]);
    }
    return $reply(404, ['message' => 'unknown test route']);
}, 10, 3);
