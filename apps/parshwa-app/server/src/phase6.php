<?php
// Phase 6: what the app stores need. Account deletion, a reviewer login, push notifications (Firebase), app access (CORS).

declare(strict_types=1);

// ================================================================ app access (CORS)

/** The phone apps load the shop from their own origin and call this API across origins. */
function cors_headers(): bool
{
    $origin = (string) ($_SERVER['HTTP_ORIGIN'] ?? '');
    if ($origin === '') {
        return false;
    }
    $allowed = array_merge(['capacitor://localhost', 'https://localhost', 'http://localhost', 'ionic://localhost'], (array) cfg('cors_origins', []));
    if (!in_array($origin, $allowed, true)) {
        return false;
    }
    header('Access-Control-Allow-Origin: ' . $origin);
    header('Vary: Origin');
    header('Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Auth-Token');
    header('Access-Control-Max-Age: 86400');
    return true;
}

// ================================================================ reviewer login

/** Apple and Google reviewers cannot receive our SMS: one test number with a fixed code (Settings, owner only). */
function review_login_code(string $phone): ?string
{
    $s = settings();
    $p = (string) ($s['review_phone'] ?? '');
    $c = (string) ($s['review_code'] ?? '');
    return ($p !== '' && $c !== '' && hash_equals($p, $phone)) ? $c : null;
}

// ================================================================ account deletion

function customer_delete(array $c, array $b): array
{
    if (strtoupper(trim((string) ($b['confirm'] ?? ''))) !== 'DELETE') {
        fail(422, 'invalid', 'Type DELETE to confirm.', ['field' => 'confirm']);
    }
    $open = (int) scalar("SELECT COUNT(*) FROM orders WHERE customer_id = ? AND status IN ('placed','confirmed','packed','out_for_delivery')", [$c['id']]);
    if ($open) {
        fail(409, 'open_orders', 'You have an order on the way. Please wait until it is delivered, or cancel it, then delete your account.');
    }
    $rets = (int) scalar("SELECT COUNT(*) FROM returns WHERE customer_id = ? AND status IN ('requested','approved','picked_up')", [$c['id']]);
    if ($rets) {
        fail(409, 'open_returns', 'You have a return in progress. Please wait until it is completed, then delete your account.');
    }
    tx(function () use ($c) {
        // Profile data goes. Order records stay as GST law requires (see the privacy policy).
        q("UPDATE addresses SET deleted = 1, line = '', label = 'Deleted', lat = NULL, lng = NULL, pincode = '' WHERE customer_id = ?", [$c['id']]);
        q('DELETE FROM push_tokens WHERE customer_id = ?', [$c['id']]);
        q("DELETE FROM tokens WHERE kind = 'customer' AND subject_id = ?", [$c['id']]);
        q('DELETE FROM otp_codes WHERE phone = ?', [$c['phone']]);
        q("UPDATE customers SET phone = ?, name = NULL, note = '', blocked = 1, deleted_at = ? WHERE id = ?", ['x' . $c['id'], now(), $c['id']]);
    });
    log_activity('customer.deleted', 'customer', (int) $c['id'], 'Customer #' . $c['id'] . ' deleted their account');
    return ['ok' => true];
}

// ================================================================ push notifications

function push_save_token(array $c, array $b): array
{
    $token = trim((string) ($b['token'] ?? ''));
    $platform = (string) ($b['platform'] ?? '');
    if ($token === '' || strlen($token) > 400 || !preg_match('/^[\w:.\-\/+=]+$/', $token)) {
        fail(422, 'invalid', 'Bad device token.', ['field' => 'token']);
    }
    if (!in_array($platform, ['android', 'ios', 'web'], true)) {
        $platform = 'android';
    }
    $row = one('SELECT id FROM push_tokens WHERE token = ?', [$token]);
    if ($row) {
        q('UPDATE push_tokens SET customer_id = ?, platform = ?, last_seen = ? WHERE id = ?', [$c['id'], $platform, now(), $row['id']]);
    } else {
        insert('push_tokens', ['customer_id' => $c['id'], 'token' => $token, 'platform' => $platform, 'created_at' => now(), 'last_seen' => now()]);
    }
    return ['ok' => true];
}

const PUSH_ORDER_TEXT = [
    'confirmed' => ['Order confirmed ✅', '%s is confirmed. We will pack it soon.'],
    'packed' => ['Packed 📦', '%s is packed and ready to go.'],
    'out_for_delivery' => ['On the way 🛵', '%s is out for delivery.'],
    'delivered' => ['Delivered 🎉', '%s has been delivered. Enjoy! Tap to rate your items.'],
    'cancelled' => ['Order cancelled', '%s was cancelled.'],
];

/** Messages wait until the API reply has been sent, so a slow Firebase never slows the shop. */
function push_queue(int $customerId, string $title, string $body, array $data = []): void
{
    if (!cfg('fcm.service_account')) {
        return;
    }
    static $registered = false;
    $GLOBALS['PTC_PUSH_QUEUE'][] = [$customerId, $title, $body, $data];
    if (!$registered) {
        $registered = true;
        register_shutdown_function('push_flush');
    }
}

function push_order_status(array $o, string $to, string $actor): void
{
    if (!isset(PUSH_ORDER_TEXT[$to]) || ($to === 'cancelled' && $actor === 'customer')) {
        return;
    }
    [$title, $body] = PUSH_ORDER_TEXT[$to];
    push_queue((int) $o['customer_id'], $title, sprintf($body, $o['number']), ['order_id' => (string) $o['id'], 'url' => '#/order/' . $o['id']]);
}

function push_return_status(array $r): void
{
    $text = [
        'approved' => ['Return approved', $r['partner_id'] ? 'We will pick up the items for %s soon.' : 'Please bring the items for %s to the shop.'],
        'completed' => ['Return completed', 'Return %s is complete.' . ((int) $r['refund_paise'] > 0 && $r['refund_method'] !== 'none' ? ' Refund: ₹' . rupees((int) $r['refund_paise']) . '.' : '')],
        'rejected' => ['Return not accepted', 'Return %s: ' . $r['reject_reason']],
    ][$r['status']] ?? null;
    if ($text) {
        push_queue((int) $r['customer_id'], $text[0], sprintf($text[1], $r['number']), ['order_id' => (string) $r['order_id'], 'url' => '#/order/' . $r['order_id']]);
    }
}

function push_flush(): void
{
    $queue = $GLOBALS['PTC_PUSH_QUEUE'] ?? [];
    $GLOBALS['PTC_PUSH_QUEUE'] = [];
    if (!$queue) {
        return;
    }
    // Send the reply to the browser first, then talk to Firebase.
    if (function_exists('fastcgi_finish_request')) {
        @fastcgi_finish_request();
    } elseif (function_exists('litespeed_finish_request')) {
        @litespeed_finish_request();
    }
    try {
        foreach ($queue as [$cid, $title, $body, $data]) {
            foreach (all('SELECT id, token FROM push_tokens WHERE customer_id = ?', [$cid]) as $t) {
                $res = fcm_send($t['token'], $title, $body, $data);
                if ($res === 'gone') {
                    q('DELETE FROM push_tokens WHERE id = ?', [$t['id']]);
                }
            }
        }
    } catch (Throwable $e) {
        error_log('[parshwa-api] push: ' . $e->getMessage());
    }
}

/** Firebase service account (JSON file outside the website folder, path in config.php). */
function fcm_account(): ?array
{
    static $acc = false;
    if ($acc !== false) {
        return $acc;
    }
    $path = (string) cfg('fcm.service_account', '');
    $j = $path !== '' && is_readable($path) ? json_decode((string) file_get_contents($path), true) : null;
    $acc = is_array($j) && !empty($j['client_email']) && !empty($j['private_key']) && !empty($j['project_id']) ? $j : null;
    if ($path !== '' && !$acc) {
        error_log('[parshwa-api] push: Firebase service account file missing or invalid');
    }
    return $acc;
}

function b64url(string $s): string
{
    return rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
}

/** OAuth access token for Firebase, kept for 50 minutes. */
function fcm_access_token(): ?string
{
    $acc = fcm_account();
    if (!$acc) {
        return null;
    }
    $cache = rtrim((string) cfg('fcm.cache_dir', dirname(__DIR__) . '/data'), '/') . '/fcm-token.json';
    $c = is_readable($cache) ? json_decode((string) file_get_contents($cache), true) : null;
    if (is_array($c) && ($c['exp'] ?? 0) > time() + 60 && ($c['for'] ?? '') === $acc['client_email']) {
        return $c['token'];
    }
    $now = time();
    $jwt = b64url(json_encode(['alg' => 'RS256', 'typ' => 'JWT'])) . '.' . b64url(json_encode([
        'iss' => $acc['client_email'], 'scope' => 'https://www.googleapis.com/auth/firebase.messaging',
        'aud' => $acc['token_uri'] ?? 'https://oauth2.googleapis.com/token', 'iat' => $now, 'exp' => $now + 3600,
    ]));
    if (!openssl_sign($jwt, $sig, $acc['private_key'], OPENSSL_ALGO_SHA256)) {
        error_log('[parshwa-api] push: could not sign with the Firebase key');
        return null;
    }
    [$status, $resp] = http_post($acc['token_uri'] ?? 'https://oauth2.googleapis.com/token', http_build_query([
        'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer', 'assertion' => $jwt . '.' . b64url($sig),
    ]), ['Content-Type: application/x-www-form-urlencoded']);
    $j = json_decode((string) $resp, true);
    if ($status !== 200 || empty($j['access_token'])) {
        error_log("[parshwa-api] push: Google token request failed (HTTP $status)");
        return null;
    }
    $dir = dirname($cache);
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    @file_put_contents($cache, json_encode(['token' => $j['access_token'], 'exp' => $now + min(3000, (int) ($j['expires_in'] ?? 3000)), 'for' => $acc['client_email']]), LOCK_EX);
    @chmod($cache, 0600);
    return $j['access_token'];
}

/** Returns 'sent', 'gone' (token no longer valid) or 'failed'. */
function fcm_send(string $token, string $title, string $body, array $data): string
{
    $acc = fcm_account();
    $access = $acc ? fcm_access_token() : null;
    if (!$access) {
        return 'failed';
    }
    $msg = ['message' => [
        'token' => $token,
        'notification' => ['title' => $title, 'body' => $body],
        'data' => array_map('strval', $data),
        'android' => ['priority' => 'high', 'notification' => ['sound' => 'default', 'channel_id' => 'orders']],
        'apns' => ['payload' => ['aps' => ['sound' => 'default']]],
    ]];
    $url = str_replace('{project}', rawurlencode($acc['project_id']), (string) cfg('fcm.send_url', 'https://fcm.googleapis.com/v1/projects/{project}/messages:send'));
    [$status, $resp] = http_post($url,
        json_encode($msg, JSON_UNESCAPED_UNICODE), ['Content-Type: application/json', 'Authorization: Bearer ' . $access]);
    if ($status === 200) {
        return 'sent';
    }
    if ($status === 404 || str_contains((string) $resp, 'UNREGISTERED') || ($status === 400 && str_contains((string) $resp, 'registration token'))) {
        return 'gone';
    }
    error_log("[parshwa-api] push: Firebase send failed (HTTP $status)");
    return 'failed';
}

function http_post(string $url, string $body, array $headers): array
{
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10, CURLOPT_CONNECTTIMEOUT => 5]);
        $resp = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        return [$status, $resp === false ? '' : $resp];
    }
    $ctx = stream_context_create(['http' => ['method' => 'POST', 'header' => implode("\r\n", $headers), 'content' => $body, 'timeout' => 10, 'ignore_errors' => true]]);
    $resp = @file_get_contents($url, false, $ctx);
    $status = 0;
    foreach ($http_response_header ?? [] as $h) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $h, $m)) {
            $status = (int) $m[1];
        }
    }
    return [$status, $resp === false ? '' : $resp];
}

function phase6_routes(): array
{
    return [
        ['POST', '/me/delete', fn() => customer_delete(require_customer(), body())],
        ['POST', '/me/push-token', fn() => push_save_token(require_customer(), body())],
        ['DELETE', '/me/push-token', function () {
            $c = require_customer();
            q('DELETE FROM push_tokens WHERE customer_id = ? AND token = ?', [$c['id'], (string) (body()['token'] ?? '')]);
            return ['ok' => true];
        }],
        ['GET', '/admin/push-status', function () {
            require_admin(['owner']);
            return [
                'configured' => fcm_account() !== null,
                'devices' => (int) scalar('SELECT COUNT(*) FROM push_tokens'),
                'customers' => (int) scalar('SELECT COUNT(DISTINCT customer_id) FROM push_tokens'),
            ];
        }],
    ];
}
