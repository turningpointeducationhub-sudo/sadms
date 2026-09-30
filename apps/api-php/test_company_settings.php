<?php declare(strict_types=1);

/**
 * Company Settings test harness — real CompanyController over real HTTP
 * (php -S) against the isolated sadms_company_test database.
 * Run: php test_company_settings.php   (run test suites SEQUENTIALLY)
 */

require __DIR__ . '/test_company_bootstrap.php';

use App\Core\Database;

$pass = 0;
$fail = 0;
function check(string $label, callable $fn): void
{
    global $pass, $fail;
    try { $fn(); echo "PASS: $label\n"; $pass++; }
    catch (\Throwable $e) { echo "FAIL: $label -- " . $e->getMessage() . "\n"; $fail++; }
}
function same(mixed $expected, mixed $actual, string $ctx): void
{
    if ($expected !== $actual) { throw new \RuntimeException("$ctx: expected " . var_export($expected, true) . ', got ' . var_export($actual, true)); }
}
function truthy(bool $c, string $m): void { if (!$c) { throw new \RuntimeException($m); } }

const PORT = 8097;
const BASE = 'http://127.0.0.1:' . PORT;
$proc = proc_open(sprintf('exec php -S 127.0.0.1:%d %s', PORT, escapeshellarg(__DIR__ . '/test_company_settings_router.php')), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, __DIR__);
stream_set_blocking($pipes[1], false); stream_set_blocking($pipes[2], false);
$ready = false;
for ($i = 0; $i < 50 && !$ready; $i++) {
    $ch = curl_init(BASE . '/company'); curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT_MS => 200]);
    $ready = curl_exec($ch) !== false; if (!$ready) { usleep(100_000); }
}
if (!$ready) { fwrite(STDERR, "server not ready\n"); exit(1); }
register_shutdown_function(function () use ($proc): void { proc_terminate($proc); proc_close($proc); });

/** @return array{status:int,body:array} */
function http(string $method, string $path, ?array $body = null, ?string $role = 'SUPER_ADMIN', string $tenant = CO_TENANT_A): array
{
    $h = ['Content-Type: application/json'];
    if ($role !== null) { $h[] = "X-Test-Role: $role"; $h[] = "X-Test-Tenant: $tenant"; $h[] = 'X-Test-User: ' . ($tenant === CO_TENANT_B ? CO_ADMIN_B : CO_ADMIN_A); }
    $ch = curl_init(BASE . $path);
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $h, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5]);
    if ($body !== null) { curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body)); }
    $raw = curl_exec($ch);
    return ['status' => (int) curl_getinfo($ch, CURLINFO_HTTP_CODE), 'body' => $raw ? (json_decode($raw, true) ?? []) : []];
}
function errField(array $r, string $field): string { return implode(' ', $r['body']['error']['details'][$field] ?? []); }
function tenantRow(string $id = CO_TENANT_A): array { return Database::selectOne('SELECT * FROM tenants WHERE id = :id', ['id' => $id]); }
function auditCount(): int { return (int) Database::scalar("SELECT COUNT(*) FROM audit_logs WHERE entity_type = 'company'"); }

$GSTIN27 = coGstin('27ABCDE1234F1Z');
$GSTIN29 = coGstin('29ABCDE1234F1Z');
$LOGO = '/uploads/2026/09/0f8fad5b-d9cb-469f-a165-70867728950e.png';

// ---- access control ----
coSeed();
check('1. unauthenticated GET -> 401', fn () => same(401, http('GET', '/company', null, null)['status'], 'status'));
check('2. SALES_EXECUTIVE / DRIVER / RETAILER cannot read -> 403', function () {
    foreach (['SALES_EXECUTIVE', 'DRIVER', 'RETAILER'] as $role) { same(403, http('GET', '/company', null, $role)['status'], "GET $role"); }
});
check('3. SALES_EXECUTIVE / DRIVER / RETAILER cannot write -> 403, nothing changed', function () {
    foreach (['SALES_EXECUTIVE', 'DRIVER', 'RETAILER'] as $role) { same(403, http('PATCH', '/company', ['city' => 'X'], $role)['status'], "PATCH $role"); }
    same(null, tenantRow()['city'], 'city untouched');
});

// ---- read ----
check('4. GET returns the caller\'s own company and reports what documents still lack (no defaults invented)', function () {
    $r = http('GET', '/company'); same(200, $r['status'], 'status');
    $d = $r['body']['data'];
    same('Tenant A Trading', $d['name'], 'name'); same('27', $d['stateCode'], 'state'); same(null, $d['gstin'], 'gstin stays null');
    same(false, $d['documentReadiness']['ready'], 'not ready'); same(['gstin', 'addressLine1', 'city', 'pincode'], $d['documentReadiness']['missing'], 'missing list');
    // Document history (2026-09-22) -- replaces the old always-true `reprintsUseCurrentDetails`. This tenant has
    // issued no invoices/credit notes at all, so DocumentSellerSnapshot::gapCounts() has nothing to report:
    // zero gaps, already "protected" (there is nothing an already-issued document could lose).
    same(true, $d['historicalDocumentsProtected'], 'no documents yet -> nothing unprotected');
    same(['invoices' => 0, 'creditNotes' => 0], $d['pendingLegacySnapshots'], 'no documents yet -> zero gaps');
});
check('5. tenant isolation: tenant B reads only its own row', function () {
    $d = http('GET', '/company', null, 'SUPER_ADMIN', CO_TENANT_B)['body']['data']; same('Tenant B Traders', $d['name'], 'B name'); same('29', $d['stateCode'], 'B state');
});

// ---- write: happy path + audit ----
check('6. valid full update persists, becomes document-ready, and writes ONE audit row with from/to', function () use ($GSTIN27, $LOGO) {
    coSeed();
    $r = http('PATCH', '/company', ['legalName' => 'Tenant A Trading Pvt Ltd', 'gstin' => strtolower($GSTIN27), 'pan' => 'ABCDE1234F', 'addressLine1' => '12 Market Road', 'addressLine2' => '  Near Bus Stand ', 'city' => 'Pune', 'pincode' => '411001', 'phone' => '+91 98765 43210', 'email' => 'accounts@example.com', 'logoUrl' => $LOGO]);
    same(200, $r['status'], 'status ' . json_encode($r['body']));
    $t = tenantRow(); same($GSTIN27, $t['gstin'], 'gstin upper-cased'); same('Near Bus Stand', $t['address_line2'], 'trimmed'); same($LOGO, $t['logo_url'], 'logo');
    same(true, $r['body']['data']['documentReadiness']['ready'], 'ready');
    same(1, auditCount(), 'one audit row');
    $c = json_decode((string) Database::scalar("SELECT `changes` FROM audit_logs WHERE entity_type='company'"), true);
    same(null, $c['changed']['gstin']['from'], 'audit from'); same($GSTIN27, $c['changed']['gstin']['to'], 'audit to');
});
check('7. no-op update (same values) writes no audit row', function () use ($GSTIN27) {
    $before = auditCount(); $r = http('PATCH', '/company', ['gstin' => $GSTIN27, 'city' => 'Pune']); same(200, $r['status'], 'status'); same($before, auditCount(), 'no new audit');
});
check('8. blanking an optional field stores NULL (never the empty string)', function () {
    $r = http('PATCH', '/company', ['addressLine2' => '   ']); same(200, $r['status'], 'status'); same(null, tenantRow()['address_line2'], 'null');
});
check('9. unknown fields are ignored (slug / is_active cannot be changed through this endpoint)', function () {
    $r = http('PATCH', '/company', ['city' => 'Pune', 'slug' => 'hacked', 'isActive' => false, 'id' => 'x']); same(200, $r['status'], 'status');
    $t = tenantRow(); same('tenant-a', $t['slug'], 'slug'); same(1, (int) $t['is_active'], 'active'); same(CO_TENANT_A, $t['id'], 'id');
});
check('10. updating tenant A never touches tenant B', function () { same('Tenant B Traders', tenantRow(CO_TENANT_B)['name'], 'B name'); same(null, tenantRow(CO_TENANT_B)['gstin'], 'B gstin'); });

// ---- validation ----
check('11. empty body -> 422', function () { same(422, http('PATCH', '/company', [])['status'], 'status'); });
check('12. GSTIN with a wrong check digit -> 422 and nothing saved', function () use ($GSTIN27) {
    coSeed(); $bad = substr($GSTIN27, 0, 14) . (substr($GSTIN27, 14) === '0' ? '1' : '0');
    $r = http('PATCH', '/company', ['gstin' => $bad]); same(422, $r['status'], 'status'); truthy(str_contains(errField($r, 'gstin'), 'not valid'), errField($r, 'gstin')); same(null, tenantRow()['gstin'], 'not saved');
});
check('13. GSTIN whose state digits differ from the company state -> 422', function () use ($GSTIN29) {
    $r = http('PATCH', '/company', ['gstin' => $GSTIN29]); same(422, $r['status'], 'status'); truthy(str_contains(errField($r, 'gstin'), 'must match the state code'), errField($r, 'gstin'));
});
check('14. PAN not matching GSTIN characters 3-12 -> 422; malformed PAN -> 422', function () use ($GSTIN27) {
    same(422, http('PATCH', '/company', ['gstin' => $GSTIN27, 'pan' => 'ZZZZZ9999Z'])['status'], 'mismatch');
    same(422, http('PATCH', '/company', ['pan' => '12345'])['status'], 'malformed');
});
check('15. invalid state code / pincode / phone / email -> 422', function () {
    same(422, http('PATCH', '/company', ['stateCode' => '00', 'confirmStateCodeChange' => true])['status'], 'state 00');
    same(422, http('PATCH', '/company', ['pincode' => '12345'])['status'], 'pincode');
    same(422, http('PATCH', '/company', ['phone' => 'abc'])['status'], 'phone');
    same(422, http('PATCH', '/company', ['email' => 'not-an-email'])['status'], 'email');
});
check('16. blank name is rejected; optional legal name may be cleared', function () {
    same(422, http('PATCH', '/company', ['name' => '  '])['status'], 'name'); same(200, http('PATCH', '/company', ['legalName' => ''])['status'], 'legalName cleared');
});
check('17. logo must be an uploader-produced /uploads path; external URLs and traversal are rejected; null clears', function () use ($LOGO) {
    foreach (['https://evil.example/x.png', '/uploads/../../etc/passwd', '/uploads/2026/09/not-a-uuid.png', 'javascript:alert(1)'] as $bad) { same(422, http('PATCH', '/company', ['logoUrl' => $bad])['status'], $bad); }
    same(200, http('PATCH', '/company', ['logoUrl' => $LOGO])['status'], 'ok'); same(200, http('PATCH', '/company', ['logoUrl' => null])['status'], 'clear'); same(null, tenantRow()['logo_url'], 'cleared');
});

// ---- the tax-affecting state change ----
check('18. changing the state code requires explicit confirmation (it flips CGST/SGST vs IGST on NEW orders)', function () {
    coSeed(); $r = http('PATCH', '/company', ['stateCode' => '29']); same(422, $r['status'], 'status'); truthy(str_contains(errField($r, 'stateCode'), 'confirmStateCodeChange'), errField($r, 'stateCode')); same('27', tenantRow()['state_code'], 'unchanged');
    $r2 = http('PATCH', '/company', ['stateCode' => '29', 'confirmStateCodeChange' => true]); same(200, $r2['status'], 'confirmed'); same('29', tenantRow()['state_code'], 'changed');
});
check('19. a confirmed state change is still refused while the stored GSTIN belongs to the old state', function () use ($GSTIN27) {
    coSeed(); same(200, http('PATCH', '/company', ['gstin' => $GSTIN27])['status'], 'set gstin');
    $r = http('PATCH', '/company', ['stateCode' => '29', 'confirmStateCodeChange' => true]); same(422, $r['status'], 'status'); same('27', tenantRow()['state_code'], 'unchanged');
});
check('20. saving company details does not touch the users table', function () {
    foreach (['users'] as $t) { same(2, (int) Database::scalar("SELECT COUNT(*) FROM `$t`"), "$t untouched"); }
});

echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
