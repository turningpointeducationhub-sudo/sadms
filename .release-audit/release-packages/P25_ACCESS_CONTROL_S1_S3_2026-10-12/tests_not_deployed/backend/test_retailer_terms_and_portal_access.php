<?php declare(strict_types=1);
/**
 * P25 (2026-10-12) — access-control regression tests for two findings of the business-rules guide:
 *   S1  A Sales Executive must not set a shop's credit limit, credit days, payment terms, price list or portal login
 *       through any API path (create or edit). Their legitimate edits keep working; the office's are unchanged.
 *   S3  Switching "Enable retailer portal login" off (or deleting the shop) ends the retailer's EXISTING session:
 *       the next request and the refresh exchange are refused, not only new sign-ins. Re-enabling does not revive it.
 *
 * Real HTTP through test_retailer_terms_and_portal_access_router.php (= public_html/index.php + src/routes.php), real
 * logins and JWTs, synthetic data only. Build the database once (structure only):
 *   mysql -uroot -e "CREATE DATABASE sadms_p25_access_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
 *   mysqldump -uroot --no-data <any SADMS test database> | mysql -uroot sadms_p25_access_test
 * Run: php test_retailer_terms_and_portal_access.php
 */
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

const PORT = 8991;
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

// ================================================================ S1
echo "-- S1: credit terms and portal access are office-only\n";
$r = http('PATCH', "/retailers/{$ids['R1']}", $tok['se1'], ['creditLimit' => 99999, 'creditDays' => 90]);
$row = shopRow('R1');
check('S1 executive PATCH creditLimit/creditDays -> 403, nothing stored', $r['s'] === 403 && (float) $row['credit_limit'] === 1000.0 && (int) $row['credit_days'] === 7,
    "HTTP {$r['s']}, limit {$row['credit_limit']}, days {$row['credit_days']}");
check('S1 refusal explains who may change it', str_contains((string) ($r['b']['error']['message'] ?? ''), 'Only the office'));
foreach (['creditLimit' => 1, 'creditDays' => 8, 'paymentTerms' => 'Net 60', 'allowDirectOrdering' => false] as $f => $v) {
    $r = http('PATCH', "/retailers/{$ids['R1']}", $tok['se1'], [$f => $v]);
    check("S1 executive PATCH $f alone -> 403", $r['s'] === 403, "HTTP {$r['s']}");
}
$priceList = Uuid::v4();
$r = http('PATCH', "/retailers/{$ids['R1']}", $tok['se1'], ['priceListId' => $priceList]);
check('S1 executive PATCH priceListId -> 403', $r['s'] === 403, "HTTP {$r['s']}");
$r = http('PATCH', "/retailers/{$ids['R1']}", $tok['se1'], ['shopName' => 'Renamed by se1', 'creditLimit' => 5000]);
check('S1 mixed PATCH is refused whole (no partial save of the name)', $r['s'] === 403 && shopRow('R1')['shop_name'] === 'Shop R1');
$row = shopRow('R1');
check('S1 after all refusals the stored terms are untouched', (float) $row['credit_limit'] === 1000.0 && (int) $row['credit_days'] === 7
    && $row['payment_terms'] === null && $row['price_list_id'] === null && (int) $row['allow_direct_ordering'] === 1);
$r = http('PATCH', "/retailers/{$ids['R1']}", $tok['se1'], ['creditLimit' => '1000.00', 'creditDays' => 7, 'allowDirectOrdering' => true, 'paymentTerms' => '']);
check('S1 echoing the unchanged values back is accepted', $r['s'] === 200, "HTTP {$r['s']}");
$r = http('PATCH', "/retailers/{$ids['R1']}", $tok['se1'], ['shopName' => 'Shop R1 edited', 'ownerName' => 'Owner', 'phone' => '9000000098', 'isActive' => true]);
check('S1 executive legitimate edit still works', $r['s'] === 200 && shopRow('R1')['shop_name'] === 'Shop R1 edited', "HTTP {$r['s']}");
$r = http('PATCH', "/retailers/{$ids['R2']}", $tok['se1'], ['shopName' => 'x']);
check("S1 executive still cannot edit another executive's shop (404)", $r['s'] === 404);
$r = http('PATCH', "/retailers/{$ids['R1']}", $tok['se1'], ['salesExecutiveId' => $ids['se2.se']]);
check('S1 existing rule kept: executive cannot reassign the shop', $r['s'] === 200 && shopRow('R1')['sales_executive_id'] === $ids['se1.se']);
$base = ['phone' => '9876500001', 'address' => ['addressLine1' => 'Lane 1', 'city' => 'Pune']];
$r = http('POST', '/retailers', $tok['se1'], ['shopName' => 'New by se1 (terms)', 'creditLimit' => 50000] + $base);
$made = (int) DB::scalar("SELECT COUNT(*) FROM retailers WHERE shop_name = 'New by se1 (terms)'");
check('S1 executive create carrying a credit limit -> 403 and no shop created', $r['s'] === 403 && $made === 0, "HTTP {$r['s']}, created $made");
$r = http('POST', '/retailers', $tok['se1'], ['shopName' => 'New by se1 (portal)', 'allowDirectOrdering' => true, 'email' => 'p@synthetic.test', 'portalPassword' => 'Synthetic-Pass-99'] + $base);
$users = (int) DB::scalar("SELECT COUNT(*) FROM users WHERE email = 'p@synthetic.test'");
check('S1 executive create with a portal login -> 403 and no login created', $r['s'] === 403 && $users === 0, "HTTP {$r['s']}, users $users");
$r = http('POST', '/retailers', $tok['se1'], ['shopName' => 'New by se1 (defaults)', 'creditLimit' => 0, 'creditDays' => 0, 'allowDirectOrdering' => false] + $base);
check('S1 executive create with default terms works and is assigned to them', $r['s'] === 201
    && DB::scalar("SELECT sales_executive_id FROM retailers WHERE shop_name = 'New by se1 (defaults)'") === $ids['se1.se'], "HTTP {$r['s']}");
$r = http('PATCH', "/retailers/{$ids['R1']}", $tok['admin'], ['creditLimit' => 25000, 'creditDays' => 15, 'paymentTerms' => 'Net 15']);
$row = shopRow('R1');
check('S1 Super Admin can still set the terms', $r['s'] === 200 && (float) $row['credit_limit'] === 25000.0 && (int) $row['credit_days'] === 15 && $row['payment_terms'] === 'Net 15');

// ================================================================ S3
echo "-- S3: portal switched off ends existing retailer sessions\n";
$s = login('ret1');
check('S3 precondition: retailer signed in and working', $s['code'] === 200 && http('GET', '/dashboard/my-orders', $s['access'])['s'] === 200);
$r = http('PATCH', "/retailers/{$ids['R1']}", $tok['admin'], ['allowDirectOrdering' => false]);
check('S3 admin switches the portal off', $r['s'] === 200);
$live = (int) DB::scalar('SELECT COUNT(*) FROM refresh_tokens WHERE user_id = :u AND revoked_at IS NULL', ['u' => $ids['ret1']]);
check('S3 every live session of that login is revoked', $live === 0, "live sessions $live");
$r = http('GET', '/dashboard/my-orders', $s['access']);
check('S3 existing access token refused on the next request (401)', $r['s'] === 401, "HTTP {$r['s']}");
check('S3 refused on other routes too (GET /orders)', http('GET', '/orders', $s['access'])['s'] === 401);
$r = http('POST', '/auth/refresh', null, ['refreshToken' => $s['refresh']]);
check('S3 refresh token refused (401)', $r['s'] === 401, "HTTP {$r['s']}");
$n = login('ret1');
check('S3 new sign-in refused with the existing message (403)', $n['code'] === 403 && str_contains($n['msg'], 'Online ordering is not enabled'), "HTTP {$n['code']} {$n['msg']}");
// flag changed outside the screen (no revocation): the per-request check alone must refuse
http('PATCH', "/retailers/{$ids['R1']}", $tok['admin'], ['allowDirectOrdering' => true]);
$s2 = login('ret1');
check('S3 re-enabling: old session stays dead, fresh sign-in works', http('GET', '/dashboard/my-orders', $s['access'])['s'] === 401
    && $s2['code'] === 200 && http('GET', '/dashboard/my-orders', $s2['access'])['s'] === 200);
DB::run('UPDATE retailers SET allow_direct_ordering = 0 WHERE id = :id', ['id' => $ids['R1']]);
check('S3 portal flag cleared directly in the database: next request refused anyway', http('GET', '/dashboard/my-orders', $s2['access'])['s'] === 401);
check('S3 ... and refresh refused anyway', http('POST', '/auth/refresh', null, ['refreshToken' => $s2['refresh']])['s'] === 401);
DB::run('UPDATE retailers SET allow_direct_ordering = 1 WHERE id = :id', ['id' => $ids['R1']]);
$s3 = login('ret1');
$r = http('DELETE', "/retailers/{$ids['R1']}", $tok['admin']);
check('S3 deleting the shop ends its session and refresh', $r['s'] === 204 && http('GET', '/dashboard/my-orders', $s3['access'])['s'] === 401
    && http('POST', '/auth/refresh', null, ['refreshToken' => $s3['refresh']])['s'] === 401, "delete HTTP {$r['s']}");
check('S3 executive, admin and driver sessions unaffected', http('GET', '/dashboard/summary', $tok['se1'])['s'] === 200
    && http('GET', '/orders', $tok['admin'])['s'] === 200 && http('GET', '/driver/vehicle-plans', $tok['drv1'])['s'] === 200);
check('S3 switching off a shop with no login is harmless', http('PATCH', "/retailers/{$ids['R3']}", $tok['admin'], ['allowDirectOrdering' => false])['s'] === 200);

echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
