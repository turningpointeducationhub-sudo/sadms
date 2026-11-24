<?php declare(strict_types=1);
/**
 * P37 — multi-salesperson + specific-date order filters, invoice numbers and single-vehicle downloads in Vehicle Plans.
 * Real HTTP (test_vehicle_plan_p37_router.php) against the synthetic database sadms_p37_vp_test only (structure of the
 * production schema + migrations through 2026_10_23; no production data). php test_vehicle_plan_p37.php (TEST_DB_PORT, default 3306).
 */
putenv('APP_ENV=testing');
putenv('DB_HOST=127.0.0.1');
putenv('DB_PORT=' . (getenv('TEST_DB_PORT') ?: '3306'));
putenv('DB_NAME=sadms_p37_vp_test');
putenv('DB_USER=root');
putenv('DB_PASS=');
putenv('JWT_SECRET=test-only-secret-p37-vehicle-plan-filters-000000');
putenv('TEST_DB_PORT=' . getenv('DB_PORT'));
putenv('PHP_CLI_SERVER_WORKERS=4');
require __DIR__ . '/src/autoload.php';
require_once __DIR__ . '/vendor/autoload.php';

use App\Core\Database as DB;
use App\Support\Clock;
use App\Support\Uuid;

const PORT = 8957;
const PW = 'Synthetic-Pass-1';
$pass = 0; $fail = 0;
function check(string $label, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    if ($ok) { $pass++; echo "PASS: $label\n"; } else { $fail++; echo "FAIL: $label" . ($detail !== '' ? "  [$detail]" : '') . "\n"; }
}

$srv = proc_open(sprintf('exec php -S 127.0.0.1:%d %s', PORT, escapeshellarg(__DIR__ . '/test_vehicle_plan_p37_router.php')),
    [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, __DIR__);
for ($i = 0; $i < 50 && @fsockopen('127.0.0.1', PORT) === false; $i++) { usleep(100000); }
// With PHP_CLI_SERVER_WORKERS the server forks worker processes; stop them first, or they outlive the run and keep the port.
register_shutdown_function(function () use ($srv): void {
    if (!is_resource($srv)) { return; }
    $pid = (int) (proc_get_status($srv)['pid'] ?? 0);
    if ($pid > 0) { exec('pkill -TERM -P ' . $pid . ' 2>/dev/null'); }
    proc_terminate($srv); proc_close($srv);
});

function http(string $m, string $path, ?string $tok = null, ?array $body = null): array
{
    $ch = curl_init('http://127.0.0.1:' . PORT . '/api/v1' . $path);
    $h = ['Content-Type: application/json'];
    if ($tok) { $h[] = "Authorization: Bearer $tok"; }
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $m, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $h, CURLOPT_TIMEOUT => 60]);
    if ($body !== null) { curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body)); }
    $raw = (string) curl_exec($ch);
    return ['s' => (int) curl_getinfo($ch, CURLINFO_HTTP_CODE), 'b' => json_decode($raw, true), 'raw' => $raw];
}
/** Sends every request at the same moment (curl_multi -> separate PHP workers -> separate DB connections). */
function together(array $reqs): array
{
    $mh = curl_multi_init(); $hs = [];
    foreach ($reqs as $i => [$m, $path, $tok, $body]) {
        $ch = curl_init('http://127.0.0.1:' . PORT . '/api/v1' . $path);
        curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $m, CURLOPT_RETURNTRANSFER => true, CURLOPT_POSTFIELDS => json_encode($body),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: Bearer ' . $tok], CURLOPT_TIMEOUT => 60]);
        curl_multi_add_handle($mh, $ch); $hs[$i] = $ch;
    }
    do { curl_multi_exec($mh, $run); curl_multi_select($mh); } while ($run > 0);
    $out = [];
    foreach ($hs as $i => $ch) { $raw = curl_multi_getcontent($ch); $out[$i] = ['s' => (int) curl_getinfo($ch, CURLINFO_HTTP_CODE), 'b' => json_decode((string) $raw, true), 'raw' => $raw]; }
    return $out;
}
function data(array $r) { return $r['b']['data'] ?? null; }
function must(array $r, string $what): array { if ($r['s'] >= 300) { fwrite(STDOUT, "setup '$what' failed: {$r['s']} {$r['raw']}\n"); exit(1); } return $r; }
function msg(array $r): string { return (string) ($r['b']['error']['message'] ?? '') . ' ' . json_encode($r['b']['error']['details'] ?? []); }

$ids = []; $tok = [];
function seed(): void
{
    global $ids, $tok;
    DB::run('SET FOREIGN_KEY_CHECKS=0');
    foreach (DB::select('SELECT table_name AS t FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = "BASE TABLE"') as $r) {
        DB::run('DELETE FROM `' . $r['t'] . '`');
    }
    DB::run('SET FOREIGN_KEY_CHECKS=1');
    DB::run('INSERT INTO trip_reconciliation_control (id) VALUES (1)');
    $u = static fn () => Uuid::v4();
    $ids = [];
    foreach (['T' => '', 'T2' => '2'] as $t => $sfx) {
        DB::insert('tenants', ['id' => $ids[$t] = $u(), 'name' => "Synthetic $t", 'slug' => 'p35' . $sfx . '-' . substr($u(), 0, 6), 'state_code' => '27', 'is_active' => 1]);
        DB::insert('units', ['id' => $ids["KG$sfx"] = $u(), 'tenant_id' => $ids[$t], 'code' => 'KG', 'name' => 'Kilogram', 'decimal_places' => 3]);
        DB::insert('tax_rates', ['id' => $ids["TAX$sfx"] = $u(), 'tenant_id' => $ids[$t], 'name' => 'GST 0', 'rate' => '0.00']);
        DB::insert('products', ['id' => $ids["RICE$sfx"] = $u(), 'tenant_id' => $ids[$t], 'sku' => 'S-RICE', 'name' => 'Synthetic RICE', 'unit_id' => $ids["KG$sfx"],
            'tax_rate_id' => $ids["TAX$sfx"], 'mrp' => '100.00', 'distributor_price' => '100.00', 'retailer_price' => '100.00', 'purchase_price' => '90.00',
            'weight_kg' => '1.000', 'min_order_qty' => '1.000', 'stock_qty' => '100000.000', 'is_active' => 1]);
        foreach (['admin' => 'SUPER_ADMIN', 'admin_b' => 'SUPER_ADMIN', 'se1' => 'SALES_EXECUTIVE', 'drv1' => 'DRIVER'] as $k => $role) {
            DB::insert('users', ['id' => $ids["$k$sfx"] = $u(), 'tenant_id' => $ids[$t], 'name' => "Synthetic $k$sfx", 'email' => "$k$sfx@p35.test", 'role' => $role,
                'password_hash' => password_hash(PW, PASSWORD_BCRYPT), 'status' => 'ACTIVE', 'must_change_password' => 0]);
        }
        DB::insert('sales_executives', ['id' => $ids["se$sfx.se"] = $u(), 'tenant_id' => $ids[$t], 'user_id' => $ids["se1$sfx"], 'employee_code' => "SE$sfx", 'is_active' => 1]);
        DB::insert('drivers', ['id' => $ids["drv$sfx.d"] = $u(), 'tenant_id' => $ids[$t], 'user_id' => $ids["drv1$sfx"], 'code' => "D1$sfx", 'name' => "Synthetic Driver$sfx", 'phone' => '900000000' . ($sfx === '' ? '1' : '2'), 'is_active' => 1]);
        foreach (['V', 'V_B'] as $v) {
            DB::insert('vehicles', ['id' => $ids["$v$sfx"] = $u(), 'tenant_id' => $ids[$t], 'code' => "$v$sfx", 'registration_number' => 'MH00Q' . random_int(1000, 9999), 'max_weight_kg' => '50000', 'is_active' => 1]);
        }
        DB::insert('godowns', ['id' => $ids["G$sfx"] = $u(), 'tenant_id' => $ids[$t], 'code' => "G1$sfx", 'name' => "Synthetic Godown$sfx", 'is_default' => 1, 'is_active' => 1]);
        DB::insert('areas', ['id' => $ids["AREA$sfx"] = $u(), 'tenant_id' => $ids[$t], 'code' => "A1$sfx", 'name' => "Area North$sfx", 'is_active' => 1]);
        DB::insert('routes', ['id' => $ids["ROUTE$sfx"] = $u(), 'tenant_id' => $ids[$t], 'area_id' => $ids["AREA$sfx"], 'code' => "B1$sfx", 'name' => "Beat One$sfx", 'is_active' => 1]);
        foreach (['R1', 'R2', 'R3'] as $r) {
            DB::insert('retailers', ['id' => $ids["$r$sfx"] = $u(), 'tenant_id' => $ids[$t], 'code' => "$r$sfx", 'shop_name' => "Shop $r$sfx", 'sales_executive_id' => $ids["se$sfx.se"],
                'route_id' => $r === 'R1' ? $ids["ROUTE$sfx"] : null,
                'phone' => '90000000' . random_int(10, 99), 'credit_limit' => '0.00', 'outstanding_amount' => '0.00', 'allow_direct_ordering' => 0, 'is_active' => 1]);
            DB::insert('retailer_addresses', ['id' => $u(), 'retailer_id' => $ids["$r$sfx"], 'address_line1' => 'Road', 'city' => 'Pune', 'state_code' => '27', 'pincode' => '411001', 'is_default' => 1]);
        }
    }
    $tok = [];
    foreach (['admin', 'admin_b', 'se1', 'admin2', 'se12'] as $k) {
        $tok[$k] = data(must(http('POST', '/auth/login', null, ['identifier' => "$k@p35.test", 'password' => PW]), "login $k"))['accessToken'];
    }
}
function status(string $o): string { return (string) DB::scalar('SELECT status FROM orders WHERE id = :o', ['o' => $o]); }
function move(string $o, string $s, string $who = 'admin'): array { global $tok; return http('POST', "/orders/$o/status", $tok[$who], ['status' => $s, 'remarks' => 'Synthetic']); }
/** An order booked by the salesperson, then moved to $to (APPROVED or PACKED through the real endpoint). */
function order(string $retailer, string $to = 'PACKED', string $sfx = '', float $qty = 1): string
{
    global $ids, $tok;
    $o = data(must(http('POST', '/orders', $tok["se1$sfx"] ?? $tok['se1'], ['retailerId' => $ids["$retailer$sfx"], 'items' => [['productId' => $ids["RICE$sfx"], 'quantity' => (string) $qty]]]), 'order'))['id'];
    if ($to === 'PENDING') { return $o; }
    must(move($o, 'APPROVED', $sfx === '' ? 'admin' : 'admin2'), 'approve');
    if ($to === 'PACKED') { must(move($o, 'PACKED', $sfx === '' ? 'admin' : 'admin2'), 'pack'); }
    return $o;
}
/** Synthetic fixture only: the order's booking moment (UTC) and/or a later status set directly (listing cases). */
function fixture(string $o, ?string $orderDateUtc = null, ?string $statusTo = null): void
{
    if ($orderDateUtc !== null) { DB::run('UPDATE orders SET order_date = :d WHERE id = :o', ['d' => $orderDateUtc, 'o' => $o]); }
    if ($statusTo !== null) { DB::run('UPDATE orders SET status = :s WHERE id = :o', ['s' => $statusTo, 'o' => $o]); }
}
function istToday(string $modify = ''): string { return Clock::businessDate('Y-m-d', $modify); }
function eligible(array $q = [], string $who = 'admin'): array { global $tok; return http('GET', '/vehicle-plans/eligible-orders?' . http_build_query($q), $tok[$who]); }
function eligibleIds(array $q = []): array { $r = eligible($q + ['all' => 1]); return array_column(data($r) ?? [], 'orderId'); }
function createReq(array $orderIds, array $extra = [], string $who = 'admin'): array
{
    global $ids, $tok;
    return ['POST', '/vehicle-plans', $tok[$who], $extra + ['planDate' => istToday(), 'vehicleId' => $ids['V'], 'driverId' => $ids['drv.d'], 'godownId' => $ids['G'], 'orderIds' => $orderIds]];
}
function create(array $orderIds, array $extra = [], string $who = 'admin'): array { [$m, $p, $t, $b] = createReq($orderIds, $extra, $who); return http($m, $p, $t, $b); }
function sales(string $o): int { return (int) DB::scalar("SELECT COUNT(*) FROM stock_movements WHERE order_id = :o AND type = 'SALE'", ['o' => $o]); }
function invoices(string $o): int { return (int) DB::scalar('SELECT COUNT(*) FROM invoices WHERE order_id = :o', ['o' => $o]); }
function history(string $o, string $to): int { return (int) DB::scalar('SELECT COUNT(*) FROM order_status_history WHERE order_id = :o AND to_status = :s', ['o' => $o, 's' => $to]); }
function activePlanOf(string $o): ?string { $v = DB::scalar('SELECT vehicle_plan_id FROM vehicle_plan_orders WHERE order_id = :o AND active_order_id = :o2', ['o' => $o, 'o2' => $o]); return $v === null || $v === false ? null : (string) $v; }
function planCount(): int { return (int) DB::scalar('SELECT COUNT(*) FROM vehicle_plans'); }
function fp(): string
{
    $out = [];
    foreach (['products' => 'id, stock_qty', 'stock_movements' => 'id', 'orders' => 'id, status, dispatched_at', 'invoices' => 'id', 'vehicle_plans' => 'id, status',
        'vehicle_plan_orders' => 'id, removed_at, active_order_id', 'order_status_history' => 'id', 'notifications' => 'id'] as $t => $cols) {
        $out[$t] = DB::select("SELECT $cols FROM `$t` ORDER BY id");
    }
    return md5((string) json_encode($out));
}


// ---------------------------------------------------------------------------------------------------------------------
// P37 helpers
/** Raw GET (status, Content-Disposition, body) for downloads. */
function rawGet(string $path, ?string $tok): array
{
    $ch = curl_init('http://127.0.0.1:' . PORT . '/api/v1' . $path);
    $hdr = [];
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 120, CURLOPT_HTTPHEADER => $tok ? ["Authorization: Bearer $tok"] : [],
        CURLOPT_HEADERFUNCTION => static function ($c, $line) use (&$hdr) { $hdr[] = trim($line); return strlen($line); }]);
    $body = (string) curl_exec($ch);
    $cd = '';
    foreach ($hdr as $h) { if (stripos($h, 'content-disposition:') === 0) { $cd = $h; } }
    return ['s' => (int) curl_getinfo($ch, CURLINFO_HTTP_CODE), 'cd' => $cd, 'body' => $body];
}
function sheets(string $body): array
{
    $f = tempnam(sys_get_temp_dir(), 'p37x') . '.xlsx';
    file_put_contents($f, $body);
    $wb = \PhpOffice\PhpSpreadsheet\IOFactory::load($f);
    $out = [];
    foreach ($wb->getAllSheets() as $s) { $out[$s->getTitle()] = $s->toArray(null, true, false, false); }
    @unlink($f);
    return $out;
}
function flat(array $rows): string { return json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); }
function rowsWith(array $rows, string $needle): array { return array_values(array_filter($rows, static fn ($r) => str_contains(json_encode($r, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $needle))); }
/** UTC booking moment for an India wall-clock time. */
function istToUtc(string $ist): string { return (new DateTimeImmutable($ist, new DateTimeZone('Asia/Kolkata')))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'); }
function addSe(string $name, string $code, array $flags = []): string
{
    global $ids;
    $u = Uuid::v4(); $se = Uuid::v4();
    DB::insert('users', ['id' => $u, 'tenant_id' => $ids['T'], 'name' => $name, 'email' => strtolower($code) . '@p37.test', 'role' => 'SALES_EXECUTIVE',
        'password_hash' => password_hash(PW, PASSWORD_BCRYPT), 'status' => 'ACTIVE', 'must_change_password' => 0]);
    DB::insert('sales_executives', ['id' => $se, 'tenant_id' => $ids['T'], 'user_id' => $u, 'employee_code' => $code, 'is_active' => $flags['inactive'] ?? false ? 0 : 1,
        'deleted_at' => ($flags['deleted'] ?? false) ? '2026-10-01 00:00:00.000' : null]);
    return $se;
}
function ordFor(string $se, string $istWhen, string $retailer = 'R1', string $to = 'PACKED'): string
{
    $o = order($retailer, $to);
    DB::run('UPDATE orders SET sales_executive_id = :s, order_date = :d WHERE id = :o', ['s' => $se, 'd' => istToUtc($istWhen), 'o' => $o]);
    return $o;
}
function idsOf(array $q): array { $r = eligible($q + ['all' => 1]); $x = array_column(data($r) ?? [], 'orderId'); sort($x); return $x; }
function sorted(array $a): array { sort($a); return $a; }
function csv(array $a): string { return implode(',', $a); }

seed();
$seA = addSe('Ravi Patil', 'SEA');
$seB = addSe('Ravi Patil', 'SEB');            // same display name, different salesperson
$seC = addSe('Meena Shah', 'SEC');
$seX = addSe('Inactive Isha', 'SEX', ['inactive' => true]);
$seD = addSe('Deleted Dev', 'SED', ['deleted' => true]);
$se0 = $ids['se.se'];
DB::insert('units', ['id' => $ids['NOS'] = Uuid::v4(), 'tenant_id' => $ids['T'], 'code' => 'NOS', 'name' => 'Numbers', 'decimal_places' => 0]);
DB::insert('products', ['id' => $ids['SOAP'] = Uuid::v4(), 'tenant_id' => $ids['T'], 'sku' => 'S-SOAP', 'name' => 'Synthetic SOAP', 'unit_id' => $ids['NOS'], 'tax_rate_id' => $ids['TAX'],
    'mrp' => '50.00', 'distributor_price' => '50.00', 'retailer_price' => '50.00', 'purchase_price' => '40.00', 'weight_kg' => '0.100', 'min_order_qty' => '1.000', 'stock_qty' => '100000.000', 'is_active' => 1]);

echo "-- 1. Salesperson multi-select (ids, OR; inactive/deleted history kept; duplicate names kept apart)\n";
$o1 = ordFor($seA, '2026-11-03 10:00');
$o2 = ordFor($seA, '2026-11-04 00:10');     // India 4 Nov (UTC 3 Nov 18:40)
$o3 = ordFor($seB, '2026-11-05 23:50');     // India 5 Nov 23:50 (UTC 5 Nov 18:20)
$o4 = ordFor($seB, '2026-11-07 12:00', 'R2');
$o5 = ordFor($seC, '2026-11-03 10:00', 'R2');
$o6 = ordFor($seC, '2026-11-05 09:00', 'R3');
$o7 = ordFor($seX, '2026-11-03 11:00');
$o8 = ordFor($seD, '2026-11-05 11:00');
$o9 = ordFor($se0, '2026-11-06 11:00', 'R3');
$o10 = ordFor($seA, '2026-11-01 18:29');    // India 1 Nov, inside the 3/5 Nov pick? no
$everyone = sorted([$o1, $o2, $o3, $o4, $o5, $o6, $o7, $o8, $o9, $o10]);
check('1a no salesperson selected = all, including inactive and deleted salespersons\' packed orders', idsOf([]) === $everyone, count(idsOf([])) . '/10');
check('1b one salesperson (new ids param)', idsOf(['salesExecutiveIds' => $seA]) === sorted([$o1, $o2, $o10]));
check('1c legacy single salesExecutiveId still works', idsOf(['salesExecutiveId' => $seC]) === sorted([$o5, $o6]));
check('1d several salespersons = orders of ANY (OR)', idsOf(['salesExecutiveIds' => csv([$seA, $seC])]) === sorted([$o1, $o2, $o10, $o5, $o6]));
check('1e two salespersons with the SAME name stay separate (by id, not by name)', idsOf(['salesExecutiveIds' => $seB]) === sorted([$o3, $o4]) && idsOf(['salesExecutiveIds' => $seA]) === sorted([$o1, $o2, $o10]));
check('1f an inactive and a deleted salesperson can still be selected for their historical orders', idsOf(['salesExecutiveIds' => csv([$seX, $seD])]) === sorted([$o7, $o8]));
check('1g an unknown id matches nothing and never widens the result', idsOf(['salesExecutiveIds' => Uuid::v4()]) === []);
check('1h another company\'s salesperson id matches nothing here', idsOf(['salesExecutiveIds' => $ids['se2.se']]) === []);
check('1i duplicate ids in the list are harmless', idsOf(['salesExecutiveIds' => csv([$seA, $seA, $seC])]) === sorted([$o1, $o2, $o10, $o5, $o6]));
$r = eligible(['salesExecutiveIds' => implode(',', array_map(static fn () => Uuid::v4(), range(1, 201)))]);
check('1j more than 200 ids is refused (422)', $r['s'] === 422, (string) $r['s']);
$r = http('GET', '/vehicle-plans/eligible-salespersons', $tok['admin']);
$list = data($r) ?? [];
$byId = array_column($list, null, 'id');
check('1k picker list: both same-name salespersons, inactive/deleted ones with candidates flagged, none from another company',
    $r['s'] === 200 && isset($byId[$seA], $byId[$seB]) && ($byId[$seX]['inactive'] ?? false) === true && ($byId[$seD]['inactive'] ?? false) === true && ($byId[$seA]['inactive'] ?? true) === false && !isset($byId[$ids['se2.se']]), $r['s'] . ' ' . $r['raw']);
$r = http('GET', '/vehicle-plans/eligible-salespersons', $tok['se1']);
check('1l picker list is SUPER_ADMIN only', $r['s'] === 403, (string) $r['s']);
$r = http('GET', '/vehicle-plans/eligible-salespersons', $tok['admin2']);
check('1m the other company sees only its own salespersons', $r['s'] === 200 && array_column(data($r), 'id') === [$ids['se2.se']], $r['raw']);

echo "-- 2. Order dates: range, specific dates (OR), explicit mode, India boundaries, de-duplication\n";
check('2a range 3..5 Nov (existing behaviour, India days)', idsOf(['orderDateFrom' => '2026-11-03', 'orderDateTo' => '2026-11-05']) === sorted([$o1, $o2, $o3, $o5, $o6, $o7, $o8]));
check('2b one specific date', idsOf(['dateMode' => 'specific', 'orderDates' => '2026-11-03']) === sorted([$o1, $o5, $o7]));
check('2c non-consecutive dates 3, 5, 7 Nov = ANY of them (4 and 6 Nov excluded)', idsOf(['dateMode' => 'specific', 'orderDates' => '2026-11-03,2026-11-05,2026-11-07']) === sorted([$o1, $o5, $o7, $o3, $o6, $o8, $o4]));
check('2d the 00:10 India booking belongs to 4 Nov (UTC 3 Nov) and the 23:50 one to 5 Nov', !in_array($o2, idsOf(['dateMode' => 'specific', 'orderDates' => '2026-11-03']), true)
    && in_array($o2, idsOf(['dateMode' => 'specific', 'orderDates' => '2026-11-04']), true) && in_array($o3, idsOf(['dateMode' => 'specific', 'orderDates' => '2026-11-05']), true)
    && !in_array($o3, idsOf(['dateMode' => 'specific', 'orderDates' => '2026-11-06']), true));
check('2e the 18:29 UTC booking on 1 Nov is India 1 Nov 23:59 (not 2 Nov)', idsOf(['dateMode' => 'specific', 'orderDates' => '2026-11-01']) === [$o10] && idsOf(['dateMode' => 'specific', 'orderDates' => '2026-11-02']) === []);
check('2f duplicate dates are removed (same result, same total)', idsOf(['dateMode' => 'specific', 'orderDates' => '2026-11-03,2026-11-03, 2026-11-03']) === sorted([$o1, $o5, $o7]));
check('2g specific mode with no dates picked = no date restriction (like All Dates)', idsOf(['dateMode' => 'specific']) === $everyone);
check('2h All Dates (range mode, no dates)', idsOf([]) === $everyone && idsOf(['dateMode' => 'range']) === $everyone);
$r = eligible(['dateMode' => 'specific', 'orderDates' => '2026-11-03', 'orderDateFrom' => '2026-11-01']);
check('2i specific dates together with a range are refused, never silently combined (422)', $r['s'] === 422 && str_contains(msg($r), 'cannot be combined'), msg($r));
$r = eligible(['orderDates' => '2026-11-03']);
check('2j dates without dateMode=specific are refused (422), not ignored', $r['s'] === 422, (string) $r['s']);
check('2k a bad date and a bad mode are refused', eligible(['dateMode' => 'specific', 'orderDates' => '2026-13-45'])['s'] === 422 && eligible(['dateMode' => 'nope'])['s'] === 422);
check('2l more than 62 dates refused', eligible(['dateMode' => 'specific', 'orderDates' => implode(',', array_map(static fn ($i) => date('Y-m-d', strtotime("2026-01-01 +$i day")), range(0, 62)))])['s'] === 422);
check('2m range end before start still refused', eligible(['orderDateFrom' => '2026-11-05', 'orderDateTo' => '2026-11-03'])['s'] === 422);
$todayO = ordFor($se0, istToday() . ' 10:00', 'R3');
$yestO = ordFor($se0, istToday('-1 day') . ' 10:00', 'R3');
$tI = idsOf(['orderDateFrom' => istToday(), 'orderDateTo' => istToday()]); $yI = idsOf(['orderDateFrom' => istToday('-1 day'), 'orderDateTo' => istToday('-1 day')]);
check('2n Today / Yesterday (range of one day) unchanged', in_array($todayO, $tI, true) && !in_array($yestO, $tI, true) && in_array($yestO, $yI, true) && !in_array($todayO, $yI, true));
$r1 = create([$todayO], ['planDate' => '2026-12-25']);
check('2o the plan date is independent of order dates (plan on 25 Dec saved; order-date filter unaffected)', $r1['s'] === 201 && !in_array($todayO, idsOf(['orderDateFrom' => istToday(), 'orderDateTo' => istToday()]), true) && in_array($o1, idsOf(['dateMode' => 'specific', 'orderDates' => '2026-11-03']), true));
$planToday = data($r1)['id'];
must(http('DELETE', "/vehicle-plans/$planToday/orders/$todayO", $tok['admin']), 'free');   // release it again (draft plan)

echo "-- 3. Combined: salespersons OR, dates OR, AND the other filters; counts, pages, select-all\n";
$q = ['salesExecutiveIds' => csv([$seA, $seB]), 'dateMode' => 'specific', 'orderDates' => '2026-11-03,2026-11-05'];
check('3a A or B, dated 3 or 5 Nov', idsOf($q) === sorted([$o1, $o3]));
check('3b ...AND route filter (R1 retailer has the route)', idsOf($q + ['routeId' => $ids['ROUTE']]) === sorted([$o1, $o3]) && idsOf($q + ['retailerId' => $ids['R2']]) === []);
check('3c ...AND search', idsOf($q + ['search' => 'Shop R1']) === sorted([$o1, $o3]) && idsOf($q + ['search' => 'Shop R3']) === []);
check('3d A or B or C with dates 3,5,7 and area', idsOf(['salesExecutiveIds' => csv([$seA, $seB, $seC]), 'dateMode' => 'specific', 'orderDates' => '2026-11-03,2026-11-05,2026-11-07', 'areaId' => $ids['AREA']]) === sorted([$o1, $o3]));
$pg1 = eligible(['salesExecutiveIds' => csv([$seA, $seB, $seC]), 'dateMode' => 'specific', 'orderDates' => '2026-11-03,2026-11-05,2026-11-07', 'perPage' => 2, 'page' => 1]);
$pg3 = eligible(['salesExecutiveIds' => csv([$seA, $seB, $seC]), 'dateMode' => 'specific', 'orderDates' => '2026-11-03,2026-11-05,2026-11-07', 'perPage' => 2, 'page' => 3]);
$allm = idsOf(['salesExecutiveIds' => csv([$seA, $seB, $seC]), 'dateMode' => 'specific', 'orderDates' => '2026-11-03,2026-11-05,2026-11-07']);
check('3e totals and pages agree with select-all across pages (5 orders: 3 pages of 2)', ($pg1['b']['meta']['total'] ?? 0) === count($allm) && count($allm) === 5 && ($pg1['b']['meta']['totalPages'] ?? 0) === 3 && count(data($pg3)) === 1, json_encode($pg1['b']['meta'] ?? null));
$r = create($allm, ['planDate' => '2026-12-01']);
check('3f select-all ids (5) save as one plan (server re-validates each)', $r['s'] === 201 && (int) DB::scalar('SELECT COUNT(*) FROM vehicle_plan_orders WHERE vehicle_plan_id = :p', ['p' => data($r)['id']]) === 5, msg($r));
check('3g those 5 orders no longer listed under the same filters (duplicate-assignment protection)', idsOf(['salesExecutiveIds' => csv([$seA, $seB, $seC]), 'dateMode' => 'specific', 'orderDates' => '2026-11-03,2026-11-05,2026-11-07']) === []);
$r = create([$o1]);
check('3h saving an already-planned order is still refused with the conflict list (409, as before)', $r['s'] === 409 && in_array($o1, $r['b']['error']['details']['conflictOrderIds'] ?? [], true), $r['s'] . ' ' . msg($r));
check('3i another company\'s admin cannot list these orders', data(eligible(['dateMode' => 'specific', 'orderDates' => '2026-11-03,2026-11-05'], 'admin2')) === []);
$rMan = eligible(['salesExecutiveIds' => "x' OR '1'='1", 'dateMode' => 'specific', 'orderDates' => "2026-11-03') OR 1=1 --"]);
check('3j manipulated parameters: injection attempt refused (422), never widens', $rMan['s'] === 422);
check('3k injection in salesperson id only matches nothing', idsOf(['salesExecutiveIds' => "x' OR '1'='1"]) === []);

echo "-- 4. Re-plan mode with the same filters\n";
foreach ([['A', $seA, '2026-11-03 09:00'], ['B', $seB, '2026-11-05 09:00'], ['C', $seC, '2026-11-07 09:00']] as [$tag, $se, $when]) {
    $o = ordFor($se, $when, 'R3');
    fixture($o, null, 'OUT_FOR_DELIVERY');
    $planR = $tag === 'A' ? ($planRel ??= data(must(create([ordFor($se0, '2026-10-01 09:00')], ['planDate' => '2026-11-10']), 'plan rel'))['id']) : $planRel;
    DB::insert('vehicle_plan_orders', ['id' => Uuid::v4(), 'tenant_id' => $ids['T'], 'vehicle_plan_id' => $planR, 'order_id' => $o, 'sequence_no' => 10 + ord($tag),
        'retailer_id' => $ids['R3'], 'retailer_name' => 'Shop R3', 'retailer_code' => 'R3', 'removed_at' => null, 'active_order_id' => null,
        'released_for_replan_at' => '2026-11-06 01:00:00.000', 'released_by_user_id' => $ids['admin'], 'release_reason' => 'synthetic', 'release_idempotency_key' => Uuid::v4(), 'release_request_fingerprint' => str_repeat('a', 64)]);
    ${'rp' . $tag} = $o;
}
check('4a re-plan list honours multi salespersons and specific dates', idsOf(['mode' => 'replan', 'salesExecutiveIds' => csv([$seA, $seC]), 'dateMode' => 'specific', 'orderDates' => '2026-11-03,2026-11-07']) === sorted([$rpA, $rpC]));
check('4b re-plan mode with no filters lists the three released orders, never a normal packed one', idsOf(['mode' => 'replan']) === sorted([$rpA, $rpB, $rpC]));
check('4c normal mode never lists the released re-plan orders', array_intersect([$rpA, $rpB, $rpC], idsOf([])) === []);

echo "-- 5. Vehicle Plan Summary: invoices, vehicles, downloads\n";
$P = istToday();
// a mixed-unit order (KG + NOS) booked by the salesperson
$mixed = data(must(http('POST', '/orders', $tok['se1'], ['retailerId' => $ids['R2'], 'items' => [['productId' => $ids['RICE'], 'quantity' => '4'], ['productId' => $ids['SOAP'], 'quantity' => '6']]]), 'mixed'))['id'];
must(move($mixed, 'APPROVED'), 'a'); must(move($mixed, 'PACKED'), 'p');
$pa = order('R1'); $pb = order('R2'); $pc = order('R3'); $pd = order('R1');
$invBefore = (int) DB::scalar('SELECT COUNT(*) FROM invoices');
$plan1 = data(must(create([$pa, $mixed], ['planDate' => $P]), 'plan1'))['id'];
$plan2 = data(must(create([$pc], ['planDate' => $P, 'driverId' => null, 'driverName' => 'Free Text Driver', 'driverPhone' => '9876543210']), 'plan2'))['id'];
$plan3 = data(must(create([$pd], ['planDate' => $P, 'vehicleId' => $ids['V_B']]), 'plan3'))['id'];
check('5a saving plans creates no invoice (dispatch owns invoices)', (int) DB::scalar('SELECT COUNT(*) FROM invoices') === $invBefore && invoices($pa) === 0 && invoices($pc) === 0);
must(http('POST', "/vehicle-plans/$plan1/plan", $tok['admin'], []), 'plan1 planned');
$r = http('POST', "/vehicle-plans/$plan1/dispatch", $tok['admin'], ['idempotencyKey' => Uuid::v4()]);
check('5b dispatching plan 1 raises one invoice per order', $r['s'] === 200 && invoices($pa) === 1 && invoices($mixed) === 1 && invoices($pc) === 0, $r['s'] . ' ' . msg($r));
$invPa = (string) DB::scalar('SELECT invoice_number FROM invoices WHERE order_id = :o', ['o' => $pa]);
$invMixed = (string) DB::scalar('SELECT invoice_number FROM invoices WHERE order_id = :o', ['o' => $mixed]);
$invTotalPa = (string) DB::scalar('SELECT total_amount FROM invoices WHERE order_id = :o', ['o' => $pa]);
// the same dispatched order also rides a second trip (re-plan / split): insert the second membership on plan 2 (synthetic fixture)
DB::insert('vehicle_plan_orders', ['id' => Uuid::v4(), 'tenant_id' => $ids['T'], 'vehicle_plan_id' => $plan2, 'order_id' => $pa, 'sequence_no' => 5, 'retailer_id' => $ids['R1'],
    'retailer_name' => 'Shop R1', 'retailer_code' => 'R1', 'removed_at' => null, 'active_order_id' => null,
    'released_for_replan_at' => '2026-11-06 01:00:00.000', 'released_by_user_id' => $ids['admin'], 'release_reason' => 'synthetic', 'release_idempotency_key' => Uuid::v4(), 'release_request_fingerprint' => str_repeat('b', 64)]);
$fpBefore = fp();
$q = ['from' => $P, 'to' => $P];
$det = http('GET', '/reports/vehicle-plan-summary/order-details?' . http_build_query($q), $tok['admin']);
$d = data($det);
$rowsAll = [];
foreach ($d['plans'] as $pl) { foreach ($pl['rows'] as $row) { $rowsAll[] = $row + ['plan' => $pl['planNumber']]; } }
$byOrder = [];
foreach ($rowsAll as $row) { $byOrder[$row['orderId']][] = $row; }
check('5c Client Report: dispatched order shows its real invoice; undispatched Packed orders show none', ($byOrder[$pa][0]['invoiceNumbers'] ?? null) === [$invPa] && ($byOrder[$pc][0]['invoiceNumbers'] ?? null) === [] && ($byOrder[$pd][0]['invoiceNumbers'] ?? null) === []);
check('5d the order on two trips keeps its ORIGINAL single invoice on both rows (no second invoice)', count($byOrder[$pa] ?? []) === 2 && ($byOrder[$pa][1]['invoiceNumbers'] ?? null) === [$invPa] && invoices($pa) === 1);
$itemRows = array_values(array_filter($d['items'], static fn ($i) => true));
$expectItems = (int) DB::scalar('SELECT COUNT(*) FROM vehicle_plan_orders vpo JOIN order_items oi ON oi.order_id = vpo.order_id JOIN vehicle_plans vpp ON vpp.id = vpo.vehicle_plan_id WHERE vpo.removed_at IS NULL AND vpo.tenant_id = :t AND vpp.plan_date = :pd', ['t' => $ids['T'], 'pd' => $P]);
check('5e Detailed Items carry invoiceNumbers per row and the invoice lookup duplicates no item rows', count($itemRows) === $expectItems && count(array_filter($itemRows, static fn ($i) => array_key_exists('invoiceNumbers', $i))) === $expectItems, count($itemRows) . " vs $expectItems");
$mixedItems = array_values(array_filter($itemRows, static fn ($i) => $i['orderNumber'] === DB::scalar('SELECT order_number FROM orders WHERE id = :o', ['o' => $mixed])));
check('5f every item row of the mixed order shows the order number AND the invoice (order-level, not an aggregate)', count($mixedItems) === 2 && array_unique(array_map(static fn ($i) => json_encode($i['invoiceNumbers']), $mixedItems)) === [json_encode([$invMixed])]);
$unitsSeen = array_values(array_unique(array_column($itemRows, 'unit')));
sort($unitsSeen);
check('5g mixed units stay separate', $unitsSeen === ['KG', 'NOS'], json_encode($unitsSeen));

$vehReg = (string) DB::scalar('SELECT registration_number FROM vehicles WHERE id = :v', ['v' => $ids['V']]);
$vehRegB = (string) DB::scalar('SELECT registration_number FROM vehicles WHERE id = :v', ['v' => $ids['V_B']]);
$num = static fn (string $planId) => (string) DB::scalar('SELECT plan_number FROM vehicle_plans WHERE id = :p', ['p' => $planId]);
$dl = rawGet('/reports/vehicle-plan-summary/vehicle-export.xlsx?' . http_build_query($q + ['vehicleId' => $ids['V']]), $tok['admin']);
check('5h vehicle download: 200 xlsx, filename names the vehicle and the period', $dl['s'] === 200 && str_contains($dl['cd'], 'vehicle-plan-summary_' . $vehReg . '_' . $P . '.xlsx') && substr($dl['body'], 0, 2) === 'PK', $dl['s'] . ' ' . $dl['cd']);
$wb = sheets($dl['body']);
$vs = flat($wb['Vehicle Summary'] ?? []);
check('5i it holds company, vehicle, Plan/Trip Date, both of the vehicle\'s plans, each plan\'s own driver, and none of the other vehicle\'s', str_contains($vs, 'Synthetic T') && str_contains($vs, $vehReg) && str_contains($vs, 'Plan/Trip Date')
    && str_contains($vs, $num($plan1)) && str_contains($vs, $num($plan2)) && !str_contains($vs, $num($plan3)) && str_contains($vs, 'Synthetic Driver') && str_contains($vs, 'Free Text Driver') && !str_contains($vs, $vehRegB));
check('5j order numbers and real invoice numbers appear; undispatched order shows "Not generated"', str_contains($vs, (string) DB::scalar('SELECT order_number FROM orders WHERE id = :o', ['o' => $pa])) && str_contains($vs, $invPa) && str_contains($vs, $invMixed)
    && count(rowsWith($wb['Vehicle Summary'], 'Not generated')) >= 1 && !str_contains($vs, DB::scalar('SELECT order_number FROM orders WHERE id = :o', ['o' => $pc]) . '","INV'));
$totRows = rowsWith($wb['Vehicle Summary'], 'Trip quantity by unit');
check('5k vehicle total keeps units apart (KG and NOS never one number) and counts the repeated order per trip', count($totRows) === 1 && str_contains(flat($totRows), ' KG') && str_contains(flat($totRows), ' NOS')
    && str_contains(flat($wb['Vehicle Summary']), 'Order rows across trips') && str_contains(flat(rowsWith($wb['Vehicle Summary'], 'Unique orders')), '3'), flat($totRows));
$ui = (float) array_values(array_filter(rowsWith($wb['Vehicle Summary'], 'Unique-invoice total'), static fn ($x) => true))[0][5];
$uo = (float) rowsWith($wb['Vehicle Summary'], 'Unique-order bill total')[0][5];
$expInv = (float) DB::scalar('SELECT SUM(total_amount) FROM invoices WHERE order_id IN (:a, :b)', ['a' => $pa, 'b' => $mixed]);
$expOrd = (float) DB::scalar('SELECT SUM(total_amount) FROM orders WHERE id IN (:a, :b, :c)', ['a' => $pa, 'b' => $mixed, 'c' => $pc]);
check('5l unique-invoice total counts the repeated invoice once; unique-order total each order once', abs($ui - $expInv) < 0.005 && abs($uo - $expOrd) < 0.005, "$ui/$expInv $uo/$expOrd");
check('5m plan subtotals exist for each plan', count(rowsWith($wb['Vehicle Summary'], 'Plan subtotal')) === 2);
check('5n second sheet "Order Details" (existing client-report layout) is included with INVOICE NO.', isset($wb['Order Details']) && str_contains(flat($wb['Order Details']), 'INVOICE NO.') && str_contains(flat($wb['Order Details']), $invPa));
// narrowing
$dlP = rawGet('/reports/vehicle-plan-summary/vehicle-export.xlsx?' . http_build_query($q + ['vehicleId' => $ids['V'], 'planId' => $plan1]), $tok['admin']);
$vsP = flat(sheets($dlP['body'])['Vehicle Summary'] ?? []);
check('5o narrowing to one plan: only that plan, filename carries the plan number', $dlP['s'] === 200 && str_contains($vsP, $num($plan1)) && !str_contains($vsP, $num($plan2)) && str_contains($dlP['cd'], str_replace('/', '-', $num($plan1))), $dlP['cd']);
$dlB = rawGet('/reports/vehicle-plan-summary/vehicle-export.xlsx?' . http_build_query($q + ['vehicleId' => $ids['V_B']]), $tok['admin']);
$vsB = flat(sheets($dlB['body'])['Vehicle Summary'] ?? []);
check('5p the other vehicle\'s file holds only its own plan and orders', str_contains($vsB, $num($plan3)) && !str_contains($vsB, $num($plan1)) && !str_contains($vsB, $invPa) && str_contains($vsB, $vehRegB));
check('5q a plan of another vehicle supplied as planId yields an empty file, never that plan', str_contains(flat(sheets(rawGet('/reports/vehicle-plan-summary/vehicle-export.xlsx?' . http_build_query($q + ['vehicleId' => $ids['V_B'], 'planId' => $plan1]), $tok['admin'])['body'])['Vehicle Summary']), 'No vehicle plans found') );
$dlE = rawGet('/reports/vehicle-plan-summary/vehicle-export.xlsx?' . http_build_query(['from' => '2020-01-01', 'to' => '2020-01-02', 'vehicleId' => $ids['V']]), $tok['admin']);
check('5r empty selection: a clear message in the file, not an error', $dlE['s'] === 200 && str_contains(flat(sheets($dlE['body'])['Vehicle Summary']), 'No vehicle plans found'));
check('5s a range file names both ends', str_contains(rawGet('/reports/vehicle-plan-summary/vehicle-export.xlsx?' . http_build_query(['from' => '2026-11-01', 'to' => '2026-11-30', 'vehicleId' => $ids['V']]), $tok['admin'])['cd'], '_2026-11-01_to_2026-11-30.xlsx'));
check('5t vehicleId is required (422)', rawGet('/reports/vehicle-plan-summary/vehicle-export.xlsx?' . http_build_query($q), $tok['admin'])['s'] === 422);
check('5u another company\'s vehicle is 404 (never exported)', rawGet('/reports/vehicle-plan-summary/vehicle-export.xlsx?' . http_build_query($q + ['vehicleId' => $ids['V2']]), $tok['admin'])['s'] === 404);
check('5v the other company\'s admin gets nothing of this company even with this vehicle id', rawGet('/reports/vehicle-plan-summary/vehicle-export.xlsx?' . http_build_query($q + ['vehicleId' => $ids['V']]), $tok['admin2'])['s'] === 404);
check('5w non-admins (salesperson, driver, no token) cannot download', rawGet('/reports/vehicle-plan-summary/vehicle-export.xlsx?' . http_build_query($q + ['vehicleId' => $ids['V']]), $tok['se1'])['s'] === 403
    && rawGet('/reports/vehicle-plan-summary/vehicle-export.xlsx?' . http_build_query($q + ['vehicleId' => $ids['V']]), null)['s'] === 401);
check('5x malformed vehicleId / planId refused (422), never a SQL fragment', rawGet('/reports/vehicle-plan-summary/vehicle-export.xlsx?' . http_build_query($q + ['vehicleId' => "x' OR 1=1"]), $tok['admin'])['s'] === 422
    && rawGet('/reports/vehicle-plan-summary/vehicle-export.xlsx?' . http_build_query($q + ['vehicleId' => $ids['V'], 'planId' => '1 OR 1=1']), $tok['admin'])['s'] === 422);
$sum = data(http('GET', '/reports/vehicle-plan-summary?' . http_build_query($q), $tok['admin']));
check('5y the summary rows carry vehicleId (for per-vehicle download buttons) and group counts are unchanged', count($sum['rows']) === 3 && count(array_unique(array_column($sum['rows'], 'vehicleId'))) === 2 && $sum['totals']['plans'] === 3);
$one = data(http('GET', '/reports/vehicle-plan-summary?' . http_build_query($q + ['vehicleId' => $ids['V_B']]), $tok['admin']));
check('5z filtering the summary by vehicle and by plan', count($one['rows']) === 1 && count(data(http('GET', '/reports/vehicle-plan-summary?' . http_build_query($q + ['planId' => $plan2]), $tok['admin']))['rows']) === 1);
// existing exports unchanged in shape + now say "Not generated"
$old = rawGet('/reports/vehicle-plan-summary/export.xlsx?' . http_build_query($q), $tok['admin']);
$oldS = sheets($old['body']);
check('6a the main export still has its two sheets and now shows invoices / "Not generated" in the same column', array_keys($oldS) === ['Vehicle Plan Summary', 'Order Details'] && str_contains(flat($oldS['Order Details']), $invPa) && str_contains(flat($oldS['Order Details']), 'Not generated'));
$cr = rawGet('/reports/vehicle-plan-summary/client-report.xlsx?' . http_build_query($q), $tok['admin']);
check('6b the client report export still opens and carries the invoice', $cr['s'] === 200 && str_contains(flat(sheets($cr['body'])), $invPa));
check('6c every report/download above was read-only (stock, orders, invoices, plans, history unchanged)', fp() === $fpBefore);
check('6d saving never produced an invoice for an undispatched Packed order', invoices($pc) === 0 && invoices($pd) === 0);
check('6e credit notes untouched / separate (none created)', (int) DB::scalar('SELECT COUNT(*) FROM credit_notes') === 0);


echo "-- 7. The exported workbook itself: exact figures, all plans, many orders, no invoice counted twice\n";
$vsRows = $wb['Vehicle Summary'];
$sub = rowsWith($vsRows, 'Plan subtotal');
$subUnits = array_map(static fn ($r) => (string) $r[5], $sub);
$expUnits = [];
foreach (DB::select("SELECT oi.unit_code u, SUM(oi.quantity) q FROM vehicle_plan_orders vpo JOIN vehicle_plans vp ON vp.id = vpo.vehicle_plan_id JOIN order_items oi ON oi.order_id = vpo.order_id
    WHERE vp.vehicle_id = :v AND vp.plan_date = :d AND vpo.removed_at IS NULL GROUP BY oi.unit_code ORDER BY oi.unit_code", ['v' => $ids['V'], 'd' => $P]) as $r) { $expUnits[$r['u']] = (float) $r['q']; }
$vt = (string) rowsWith($vsRows, 'Trip quantity by unit')[0][5];
preg_match_all('/([0-9.]+) ([A-Z]+)/', $vt, $mm, PREG_SET_ORDER);
$gotUnits = []; foreach ($mm as $m) { $gotUnits[$m[2]] = (float) $m[1]; }
ksort($expUnits); ksort($gotUnits);
check('7a vehicle total per unit equals the database sum of the trips\' quantities (KG and NOS separate)', $gotUnits === $expUnits && count($gotUnits) === 2, json_encode([$gotUnits, $expUnits]));
check('7b each plan subtotal is that plan\'s own unit-wise quantity ("5 KG; 6 NOS" and "2 KG")', in_array('5 KG; 6 NOS', $subUnits, true) && in_array('2 KG', $subUnits, true) && count($subUnits) === 2, json_encode($subUnits));
$tripInvoiceSum = 0.0; $orderRows = 0; $planHeads = count(rowsWith($vsRows, 'Plan VP/'));
foreach ($vsRows as $r) { if (is_string($r[1] ?? null) && str_starts_with($r[1], 'SO/')) { $orderRows++; if (is_numeric($r[8])) { $tripInvoiceSum += (float) $r[8]; } } }
check('7c the invoice on two trips shows on both rows (per-trip view) but the vehicle\'s unique-invoice total counts it once', $orderRows === 4 && $tripInvoiceSum > $ui + 0.004 && abs($tripInvoiceSum - $ui - (float) $invTotalPa) < 0.005 && abs($ui - $expInv) < 0.005, "rows $orderRows trip-sum $tripInvoiceSum unique $ui pa $invTotalPa");
check('7d every order row has a real invoice or exactly "Not generated" (no blank, no invented number)', count(array_filter($vsRows, static fn ($r) => is_string($r[1] ?? null) && str_starts_with($r[1], 'SO/') && !preg_match('/^(INV\/\d{4}-\d{2}\/\d+|Not generated)( †)?$/', (string) $r[2]))) === 0);
// many orders on one vehicle across several plans: nothing paged or truncated
DB::insert('vehicles', ['id' => $ids['V_L'] = Uuid::v4(), 'tenant_id' => $ids['T'], 'code' => 'V_L', 'registration_number' => 'MH00L1234', 'max_weight_kg' => '50000', 'is_active' => 1]);
$many = []; for ($i = 0; $i < 30; $i++) { $many[] = order($i % 3 === 0 ? 'R1' : ($i % 3 === 1 ? 'R2' : 'R3')); }
$lp = [];
foreach ([[0, 8], [8, 8], [16, 7], [23, 7]] as $k => [$off, $len]) { $lp[] = data(must(create(array_slice($many, $off, $len), ['planDate' => '2026-12-1' . $k, 'vehicleId' => $ids['V_L']]), 'large plan ' . $k))['id']; }
$bigQ = ['from' => '2026-12-10', 'to' => '2026-12-13', 'vehicleId' => $ids['V_L']];
$big = rawGet('/reports/vehicle-plan-summary/vehicle-export.xlsx?' . http_build_query($bigQ), $tok['admin']);
$bs = sheets($big['body']); $bv = $bs['Vehicle Summary'];
$nums = []; foreach ($bv as $r) { if (is_string($r[1] ?? null) && str_starts_with($r[1], 'SO/')) { $nums[$r[1]] = true; } }
$expNums = array_column(DB::select('SELECT order_number FROM orders WHERE id IN (' . implode(',', array_map(static fn ($x) => "'$x'", $many)) . ')'), 'order_number');
sort($expNums); $gotNums = array_keys($nums); sort($gotNums);
check('7e 30 orders over 4 plans of one vehicle: every order is in the file (no page/limit truncation), 4 plan blocks, 4 subtotals', $gotNums === $expNums && count(rowsWith($bv, 'Plan subtotal')) === 4 && count(rowsWith($bv, 'Plan VP/')) >= 4, count($gotNums) . ' orders');
check('7f vehicle totals for the 30: 30 unique orders, 30 order rows, 30 KG, Order Details sheet has 30 rows', str_contains(flat(rowsWith($bv, 'Unique orders')), '30') && str_contains(flat(rowsWith($bv, 'Order rows across trips')), '30')
    && str_contains(flat(rowsWith($bv, 'Trip quantity by unit')), '30 KG') && count(array_filter($bs['Order Details'], static fn ($r) => is_numeric($r[0] ?? null))) === 30);
$onePlan = rawGet('/reports/vehicle-plan-summary/vehicle-export.xlsx?' . http_build_query($bigQ + ['planId' => $lp[2]]), $tok['admin']);
check('7g narrowing the 30-order vehicle to its third plan gives exactly that plan\'s 7 orders', count(array_filter(sheets($onePlan['body'])['Vehicle Summary'], static fn ($r) => is_string($r[1] ?? null) && str_starts_with($r[1], 'SO/'))) === 7);
$sumJson = data(http('GET', '/reports/vehicle-plan-summary?' . http_build_query($bigQ), $tok['admin']));
check('7h the on-screen summary (not paged) agrees: 4 plans, 30 orders', $sumJson['totals']['plans'] === 4 && $sumJson['totals']['orders'] === 30);

echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
