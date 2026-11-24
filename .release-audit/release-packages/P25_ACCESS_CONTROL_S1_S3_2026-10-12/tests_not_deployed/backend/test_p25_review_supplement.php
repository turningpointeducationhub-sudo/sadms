<?php declare(strict_types=1);
/** P25 review supplement (2026-10-12, not deployed): disable -> re-enable must not revive the OLD refresh or access token, tried BEFORE any fresh sign-in; a fresh authorised sign-in (and its refresh) then works. Run with run_p25_review_supplement.sh <api-php tree> <log>. */
putenv('APP_ENV=testing');
putenv('DB_HOST=127.0.0.1');
putenv('DB_PORT=3306');
putenv('DB_NAME=sadms_p25_access_test');
putenv('DB_USER=root');
putenv('DB_PASS=');
putenv('JWT_SECRET=test-only-secret-p25-access-control-0000000');
require __DIR__ . '/src/autoload.php';

use App\Core\Database as DB;
use App\Support\Uuid;

const PORT = 8994;
const PW = 'Synthetic-Pass-1';
$pass = 0; $fail = 0;
function check(string $label, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    if ($ok) { $pass++; echo "PASS: $label\n"; } else { $fail++; echo "FAIL: $label" . ($detail !== '' ? "  [$detail]" : '') . "\n"; }
}

// ---------------------------------------------------------------- fixture
DB::run('SET FOREIGN_KEY_CHECKS=0');
foreach (DB::select('SELECT table_name AS t FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = "BASE TABLE"') as $r) {
    DB::run('DELETE FROM `' . $r['t'] . '`');
}
DB::run('SET FOREIGN_KEY_CHECKS=1');
$ids = ['T' => Uuid::v4()];
DB::insert('tenants', ['id' => $ids['T'], 'name' => 'Synthetic T', 'slug' => 'p25-' . substr($ids['T'], 0, 6), 'state_code' => '27', 'is_active' => 1]);
foreach (['admin' => 'SUPER_ADMIN', 'se1' => 'SALES_EXECUTIVE', 'se2' => 'SALES_EXECUTIVE', 'drv1' => 'DRIVER', 'ret1' => 'RETAILER'] as $k => $role) {
    DB::insert('users', ['id' => $ids[$k] = Uuid::v4(), 'tenant_id' => $ids['T'], 'name' => "Synthetic $k", 'email' => "$k@synthetic.test", 'role' => $role,
        'password_hash' => password_hash(PW, PASSWORD_BCRYPT), 'status' => 'ACTIVE', 'must_change_password' => 0]);
}
foreach (['se1', 'se2'] as $k) {
    DB::insert('sales_executives', ['id' => $ids["$k.se"] = Uuid::v4(), 'tenant_id' => $ids['T'], 'user_id' => $ids[$k], 'employee_code' => strtoupper($k), 'is_active' => 1]);
}
DB::insert('drivers', ['id' => Uuid::v4(), 'tenant_id' => $ids['T'], 'user_id' => $ids['drv1'], 'code' => 'D1', 'name' => 'Driver', 'phone' => '9000000001', 'is_active' => 1]);
foreach ([['R1', 'se1', 'ret1'], ['R2', 'se2', null], ['R3', 'se1', null]] as [$k, $se, $login]) {
    DB::insert('retailers', ['id' => $ids[$k] = Uuid::v4(), 'tenant_id' => $ids['T'], 'code' => $k, 'shop_name' => "Shop $k", 'user_id' => $login ? $ids[$login] : null,
        'sales_executive_id' => $ids["$se.se"], 'phone' => '9000000099', 'credit_limit' => '1000.00', 'credit_days' => 7, 'outstanding_amount' => '0.00',
        'allow_direct_ordering' => $login ? 1 : 0, 'is_active' => 1]);
}

// ---------------------------------------------------------------- HTTP
$srv = proc_open(sprintf('exec php -S 127.0.0.1:%d %s', PORT, escapeshellarg(__DIR__ . '/test_retailer_terms_and_portal_access_router.php')),
    [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, __DIR__);
for ($i = 0; $i < 50 && @fsockopen('127.0.0.1', PORT) === false; $i++) { usleep(100000); }
register_shutdown_function(function () use ($srv): void { if (is_resource($srv)) { proc_terminate($srv); proc_close($srv); } });

function http(string $m, string $path, ?string $tok = null, ?array $body = null): array
{
    $ch = curl_init('http://127.0.0.1:' . PORT . '/api/v1' . $path);
    $h = ['Content-Type: application/json'];
    if ($tok) { $h[] = "Authorization: Bearer $tok"; }
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $m, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $h, CURLOPT_TIMEOUT => 60]);
    if ($body !== null) { curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body)); }
    $raw = (string) curl_exec($ch);
    return ['s' => (int) curl_getinfo($ch, CURLINFO_HTTP_CODE), 'b' => json_decode($raw, true)];
}
function login(string $k): array
{
    $r = http('POST', '/auth/login', null, ['identifier' => "$k@synthetic.test", 'password' => PW]);
    return ['code' => $r['s'], 'access' => $r['b']['data']['accessToken'] ?? null, 'refresh' => $r['b']['data']['refreshToken'] ?? null,
        'msg' => $r['b']['error']['message'] ?? ''];
}
$tok = [];
foreach (['admin', 'se1', 'drv1'] as $k) { $tok[$k] = login($k)['access'] ?? exit("login failed for $k\n"); }
function shopRow(string $k): array
{
    global $ids;
    return DB::selectOne('SELECT shop_name, credit_limit, credit_days, payment_terms, price_list_id, allow_direct_ordering, sales_executive_id FROM retailers WHERE id = :id',
        ['id' => $ids[$k]]);
}

// ================================================================ review supplement
$s = login('ret1');
check('P25R precondition: retailer signed in and working', $s['code'] === 200 && http('GET', '/dashboard/my-orders', $s['access'])['s'] === 200);
check('P25R portal switched off (200)', http('PATCH', "/retailers/{$ids['R1']}", $tok['admin'], ['allowDirectOrdering' => false])['s'] === 200);
check('P25R portal switched back on (200)', http('PATCH', "/retailers/{$ids['R1']}", $tok['admin'], ['allowDirectOrdering' => true])['s'] === 200);
// No fresh sign-in yet: nothing but the re-enable itself can have touched the old session.
check('P25R after re-enable, OLD access token still refused (401)', http('GET', '/dashboard/my-orders', $s['access'])['s'] === 401);
$r = http('POST', '/auth/refresh', null, ['refreshToken' => $s['refresh']]);
check('P25R after re-enable, OLD refresh token still refused (401), no new access minted', $r['s'] === 401 && !isset($r['b']['data']['accessToken']), "HTTP {$r['s']}");
$n = login('ret1');
check('P25R fresh authorised sign-in works (200) and its token is accepted', $n['code'] === 200 && http('GET', '/dashboard/my-orders', $n['access'])['s'] === 200, "HTTP {$n['code']}");
$r = http('POST', '/auth/refresh', null, ['refreshToken' => $n['refresh']]);
check('P25R the fresh session\'s refresh works (200)', $r['s'] === 200 && isset($r['b']['data']['accessToken']), "HTTP {$r['s']}");
check('P25R the old refresh token is still refused after the fresh sign-in (401)', http('POST', '/auth/refresh', null, ['refreshToken' => $s['refresh']])['s'] === 401);
echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
