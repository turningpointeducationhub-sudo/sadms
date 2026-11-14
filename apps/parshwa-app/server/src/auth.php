<?php
declare(strict_types=1);

const CUSTOMER_TOKEN_DAYS = 60;
const ADMIN_TOKEN_HOURS = 12;
const OTP_TTL_MINUTES = 10;
const OTP_MAX_PER_HOUR = 5;
const OTP_MAX_PER_IP_PER_HOUR = 30;
const OTP_MAX_ATTEMPTS = 5;
const ADMIN_MAX_FAILS = 5;
const ADMIN_LOCK_MINUTES = 15;

function token_hash(string $token): string
{
    return hash('sha256', $token);
}

function issue_token(string $kind, int $subjectId, int $seconds): string
{
    $token = bin2hex(random_bytes(32));
    insert('tokens', [
        'token_hash' => token_hash($token),
        'kind' => $kind,
        'subject_id' => $subjectId,
        'expires_at' => date('Y-m-d H:i:s', time() + $seconds),
        'created_at' => now(),
    ]);
    // Opportunistic clean-up of expired tokens.
    if (random_int(1, 50) === 1) {
        q('DELETE FROM tokens WHERE expires_at < ?', [now()]);
    }
    return $token;
}

function bearer_token(): ?string
{
    $h = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
    if (preg_match('/^Bearer\s+([a-f0-9]{64})$/i', trim($h), $m)) {
        return strtolower($m[1]);
    }
    // Some shared hosts drop the Authorization header; the apps also send this one.
    $alt = $_SERVER['HTTP_X_AUTH_TOKEN'] ?? '';
    return preg_match('/^[a-f0-9]{64}$/i', $alt) ? strtolower($alt) : null;
}

function token_row(string $kind): ?array
{
    $t = bearer_token();
    if (!$t) {
        return null;
    }
    return one('SELECT * FROM tokens WHERE token_hash = ? AND kind = ? AND expires_at > ?', [token_hash($t), $kind, now()]);
}

function require_customer(): array
{
    $tok = token_row('customer');
    $c = $tok ? one('SELECT * FROM customers WHERE id = ?', [$tok['subject_id']]) : null;
    if (!$c) {
        fail(401, 'unauthenticated', 'Please log in again.');
    }
    if ((int) $c['blocked']) {
        fail(403, 'blocked', 'This account has been blocked. Please contact us.');
    }
    return $c;
}

/** Logged-in staff member. $roles: who may use this; default owner and manager. */
function require_admin(?array $roles = null): array
{
    $tok = token_row('admin');
    $a = $tok ? one('SELECT * FROM admins WHERE id = ?', [$tok['subject_id']]) : null;
    if (!$a || (int) ($a['active'] ?? 1) !== 1) {
        fail(401, 'unauthenticated', 'Please log in again.');
    }
    $a['role'] = $a['role'] ?? 'owner';
    $GLOBALS['PTC_ADMIN'] = $a;
    if (!in_array($a['role'], $roles ?? ['owner', 'manager'], true)) {
        fail(403, 'forbidden', 'Your login does not have access to this.');
    }
    return $a;
}

function logout_current(): void
{
    $t = bearer_token();
    if ($t) {
        q('DELETE FROM tokens WHERE token_hash = ?', [token_hash($t)]);
    }
}

function customer_out(array $c): array
{
    return ['id' => (int) $c['id'], 'phone' => $c['phone'], 'name' => $c['name'] ?? ''];
}

// ---------------------------------------------------------------- customer OTP login

function normalise_phone($raw): string
{
    $digits = preg_replace('/\D/', '', (string) $raw);
    if (strlen($digits) === 12 && str_starts_with($digits, '91')) {
        $digits = substr($digits, 2);
    }
    if (!preg_match('/^[6-9]\d{9}$/', $digits)) {
        fail(422, 'invalid', 'Enter a valid 10-digit mobile number.', ['field' => 'phone']);
    }
    return $digits;
}

function otp_hash(string $phone, string $code): string
{
    return hash_hmac('sha256', $phone . ':' . $code, (string) cfg('secret'));
}

function otp_request(string $phone): array
{
    $review = review_login_code($phone);
    if ($review !== null) {
        // The store reviewers' test number: fixed code, nothing is sent.
        q('UPDATE otp_codes SET used = 1 WHERE phone = ? AND used = 0', [$phone]);
        insert('otp_codes', ['phone' => $phone, 'code_hash' => otp_hash($phone, $review), 'ip' => client_ip(),
            'expires_at' => date('Y-m-d H:i:s', time() + OTP_TTL_MINUTES * 60), 'created_at' => now()]);
        return ['sent' => true, 'length' => 6];
    }
    $hourAgo = date('Y-m-d H:i:s', time() - 3600);
    if ((int) scalar('SELECT COUNT(*) FROM otp_codes WHERE phone = ? AND created_at > ?', [$phone, $hourAgo]) >= OTP_MAX_PER_HOUR) {
        fail(429, 'too_many', 'Too many codes requested. Please try again in an hour.');
    }
    if ((int) scalar('SELECT COUNT(*) FROM otp_codes WHERE ip = ? AND created_at > ?', [client_ip(), $hourAgo]) >= OTP_MAX_PER_IP_PER_HOUR) {
        fail(429, 'too_many', 'Too many codes requested. Please try again later.');
    }
    $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    q('UPDATE otp_codes SET used = 1 WHERE phone = ? AND used = 0', [$phone]);
    insert('otp_codes', [
        'phone' => $phone,
        'code_hash' => otp_hash($phone, $code),
        'ip' => client_ip(),
        'expires_at' => date('Y-m-d H:i:s', time() + OTP_TTL_MINUTES * 60),
        'created_at' => now(),
    ]);
    $mode = cfg('otp.mode', 'log');
    $result = ['sent' => true, 'length' => 6];
    if ($mode === 'dev') {
        $result['dev_code'] = $code;
    } elseif ($mode === 'sms') {
        otp_send_sms($phone, $code);
    } else {
        $dir = dirname(__DIR__) . '/data';
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        file_put_contents($dir . '/otp.log', now() . " $phone $code\n", FILE_APPEND | LOCK_EX);
    }
    return $result;
}

function otp_send_sms(string $phone, string $code): void
{
    $url = (string) cfg('otp.sms_url', '');
    if ($url === '') {
        fail(500, 'sms_not_configured', 'SMS sending is not set up yet.');
    }
    $url = strtr($url, ['{phone}' => rawurlencode($phone), '{code}' => rawurlencode($code)]);
    $ctx = stream_context_create(['http' => ['timeout' => 10, 'ignore_errors' => true]]);
    $resp = @file_get_contents($url, false, $ctx);
    $status = 0;
    foreach ($http_response_header ?? [] as $h) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $h, $m)) {
            $status = (int) $m[1];
        }
    }
    if ($resp === false || $status < 200 || $status >= 300) {
        error_log("OTP SMS failed for $phone: HTTP $status");
        fail(502, 'sms_failed', 'Could not send the code. Please try again.');
    }
}

function otp_verify(string $phone, string $code): array
{
    $row = one('SELECT * FROM otp_codes WHERE phone = ? AND used = 0 AND expires_at > ? ORDER BY id DESC LIMIT 1', [$phone, now()]);
    if (!$row) {
        fail(422, 'otp_expired', 'This code has expired. Please request a new one.');
    }
    if ((int) $row['attempts'] >= OTP_MAX_ATTEMPTS) {
        q('UPDATE otp_codes SET used = 1 WHERE id = ?', [$row['id']]);
        fail(422, 'otp_expired', 'Too many wrong attempts. Please request a new code.');
    }
    if (!hash_equals($row['code_hash'], otp_hash($phone, $code))) {
        q('UPDATE otp_codes SET attempts = attempts + 1 WHERE id = ?', [$row['id']]);
        fail(422, 'otp_wrong', 'That code is not correct.');
    }
    q('UPDATE otp_codes SET used = 1 WHERE id = ?', [$row['id']]);

    $c = one('SELECT * FROM customers WHERE phone = ?', [$phone]);
    if (!$c) {
        $id = insert('customers', ['phone' => $phone, 'created_at' => now(), 'last_login_at' => now()]);
        $c = one('SELECT * FROM customers WHERE id = ?', [$id]);
    } else {
        q('UPDATE customers SET last_login_at = ? WHERE id = ?', [now(), $c['id']]);
    }
    if ((int) $c['blocked']) {
        fail(403, 'blocked', 'This account has been blocked. Please contact us.');
    }
    return ['token' => issue_token('customer', (int) $c['id'], CUSTOMER_TOKEN_DAYS * 86400), 'customer' => customer_out($c)];
}

// ---------------------------------------------------------------- admin login

function admin_login(string $username, string $password): array
{
    $a = one('SELECT * FROM admins WHERE username = ?', [$username]);
    if ($a && $a['locked_until'] && $a['locked_until'] > now()) {
        fail(429, 'locked', 'Too many failed attempts. Try again in ' . ADMIN_LOCK_MINUTES . ' minutes.');
    }
    if (!$a || !password_verify($password, $a['password_hash']) || (int) ($a['active'] ?? 1) !== 1) {
        if ($a) {
            $fails = (int) $a['failed_attempts'] + 1;
            $lock = $fails >= ADMIN_MAX_FAILS ? date('Y-m-d H:i:s', time() + ADMIN_LOCK_MINUTES * 60) : null;
            q('UPDATE admins SET failed_attempts = ?, locked_until = ? WHERE id = ?', [$lock ? 0 : $fails, $lock, $a['id']]);
        } else {
            // Same work as a real check, so response time does not reveal which usernames exist.
            password_verify($password, '$2y$10$XRH3vw3FreIzHHn2c5hXkulUyqbjvlIyhJXuZ2s8lJHV.NmU4WWsy');
        }
        fail(401, 'bad_login', 'Wrong username or password.');
    }
    q('UPDATE admins SET failed_attempts = 0, locked_until = NULL WHERE id = ?', [$a['id']]);
    if (password_needs_rehash($a['password_hash'], PASSWORD_DEFAULT)) {
        q('UPDATE admins SET password_hash = ? WHERE id = ?', [password_hash($password, PASSWORD_DEFAULT), $a['id']]);
    }
    return [
        'token' => issue_token('admin', (int) $a['id'], ADMIN_TOKEN_HOURS * 3600),
        'admin' => admin_out($a),
    ];
}

function admin_create(string $username, string $name, string $password): int
{
    if (!preg_match('/^[a-zA-Z0-9_.-]{3,60}$/', $username)) {
        throw new InvalidArgumentException('Username must be 3-60 letters, numbers, dots, dashes or underscores.');
    }
    if (strlen($password) < 8) {
        throw new InvalidArgumentException('Password must be at least 8 characters.');
    }
    return insert('admins', [
        'username' => $username,
        'name' => $name,
        'password_hash' => password_hash($password, PASSWORD_DEFAULT),
        'created_at' => now(),
    ]);
}
