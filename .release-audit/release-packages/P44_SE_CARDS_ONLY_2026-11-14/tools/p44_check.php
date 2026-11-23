<?php declare(strict_types=1);
/**
 * P44 READ-ONLY server-side check (PHP CLI, READ ONLY session, never writes). Tools 1, 2, 3, 5.
 *   php p44_check.php <app root> tenants                       -> "<tenant id>\t<name>" per company
 *   php p44_check.php <app root> info                          -> INFO: salesperson bookings today per company
 *   php p44_check.php <app root> summary <tenant> <user> <role>-> the INSTALLED DashboardController::summary() run as that user;
 *                                                                 prints its todayBookings as JSON (used by `check`)
 *   php p44_check.php <app root> check <tenant>                -> exactly 6 PASS lines per company, run against the INSTALLED code:
 *        1 the installed controller answers for the company's admin AND for a salesperson (todayBookings present for both)
 *        2 every salesperson of the company: card = an independent per-order recount (count and SUM(total_amount), today IST)
 *        3 the salespeople's figures add up to the Admin card (one rule, split by booker) — today
 *        4 the same split on the most recent IST day (last 60) that has salesperson bookings (rule SQL + Clock range of the installed code)
 *        5 another company's salesperson, set into this company's session, gets 0 / 0.00 (the server decides company and user)
 *        6 nothing written (orders, order_items, invoices, payments, stock movements, users unchanged)
 */
$root = $argv[1] ?? exit("usage\n");
$mode = $argv[2] ?? '';
require "$root/src/autoload.php";
use App\Core\Auth;
use App\Core\Database;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\OrderController;
use App\Support\Clock;

Database::run('SET SESSION TRANSACTION READ ONLY');
Database::connection()->beginTransaction();
$done = static function (int $code): never { Database::connection()->rollBack(); exit($code); };

if ($mode === 'tenants') {
    foreach (Database::select('SELECT id, name FROM tenants ORDER BY name') as $t) { echo $t['id'], "\t", $t['name'], "\n"; }
    $done(0);
}
$today = (new DateTimeImmutable('now', new DateTimeZone(Clock::BUSINESS_TZ)))->format('Y-m-d');
$figures = static function (string $tenant, string $day, ?string $user): array {
    [$s, $e] = Clock::businessDayRangeUtc($day);
    $rows = Database::select('SELECT o.id, o.total_amount FROM orders o WHERE o.tenant_id = :t AND o.deleted_at IS NULL AND o.order_date >= :s AND o.order_date < :e AND '
        . OrderController::SALESPERSON_BOOKING_SQL . ($user === null ? '' : ' AND o.placed_by_user_id = :u') . ' ORDER BY o.id',
        ['t' => $tenant, 's' => $s, 'e' => $e] + ($user === null ? [] : ['u' => $user]));
    $sum = '0.00'; $seen = [];
    foreach ($rows as $r) { $seen[$r['id']] = true; $sum = bcadd($sum, (string) $r['total_amount'], 2); }
    return ['orders' => count($seen), 'value' => $sum];
};
if ($mode === 'info') {
    foreach (Database::select('SELECT id, name FROM tenants ORDER BY name') as $t) {
        $f = $figures($t['id'], $today, null);
        $n = (int) Database::scalar("SELECT COUNT(*) FROM users WHERE tenant_id = :t AND role = 'SALES_EXECUTIVE'", ['t' => $t['id']]);
        printf("INFO  company '%s': %d salesperson login(s); salesperson bookings today (%s IST): %d, %s\n", $t['name'], $n, $today, $f['orders'], $f['value']);
        // The cards use orders.order_date. created_at is set by the same INSERT default; nothing in src/ rewrites either column.
        // This read-only line reports whether any stored order has the two apart (the cards would follow order_date).
        $d = Database::selectOne('SELECT COUNT(*) n, COALESCE(SUM(order_date <> created_at), 0) apart FROM orders WHERE tenant_id = :t', ['t' => $t['id']]);
        printf("INFO  company '%s': %d order(s) in total, %d with order_date different from created_at (cards use order_date)\n", $t['name'], $d['n'], $d['apart']);
    }
    $done(0);
}
if ($mode === 'summary') {
    Auth::set(['id' => $argv[4], 'tenant_id' => $argv[3], 'role' => $argv[5]]);
    (new DashboardController())->summary(new App\Core\Request());   // prints the JSON envelope and exits
    exit(1);
}
if ($mode !== 'check') { fwrite(STDERR, "unknown mode\n"); $done(2); }

$tenant = $argv[3] ?? '';
$ok = static function (string $label, bool $pass, string $detail = '') use ($tenant): bool {
    echo ($pass ? 'PASS' : 'FAIL'), "  [$tenant] $label", ($pass || $detail === '' ? '' : " -- $detail"), "\n";
    return $pass;
};
$run = static function (string $user, string $role) use ($root, $tenant): ?array {
    $out = []; $rc = 1;
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' ' . escapeshellarg($root) . ' summary ' . escapeshellarg($tenant) . ' ' . escapeshellarg($user) . ' ' . escapeshellarg($role) . ' 2>/dev/null', $out, $rc);
    $j = json_decode(implode("\n", $out), true);
    return $rc === 0 && is_array($j) ? ($j['data']['todayBookings'] ?? null) : null;
};
$counts = static fn (): array => Database::selectOne('SELECT (SELECT COUNT(*) FROM orders) o, (SELECT COUNT(*) FROM order_items) oi, (SELECT COUNT(*) FROM invoices) i,
    (SELECT COUNT(*) FROM payments) p, (SELECT COUNT(*) FROM stock_movements) sm, (SELECT COUNT(*) FROM users) u');
$c0 = $counts();
$admin = Database::selectOne("SELECT id FROM users WHERE tenant_id = :t AND role = 'SUPER_ADMIN' AND deleted_at IS NULL ORDER BY created_at LIMIT 1", ['t' => $tenant]);
$ses = Database::select("SELECT id FROM users WHERE tenant_id = :t AND role = 'SALES_EXECUTIVE' ORDER BY created_at", ['t' => $tenant]);
$same = static fn (?array $card, array $f): bool => $card !== null && (int) $card['orders'] === $f['orders'] && bccomp((string) $card['value'], $f['value'], 2) === 0;

$adminCard = $admin ? $run($admin['id'], 'SUPER_ADMIN') : null;
$seCard = $ses ? $run($ses[0]['id'], 'SALES_EXECUTIVE') : null;
$ok('the installed controller answers for the admin and for a salesperson (todayBookings present: ' . ($admin ? 'admin yes' : 'no admin') . ', ' . ($ses ? count($ses) . ' salesperson login(s)' : 'no salesperson login') . ')',
    ($admin === null || $adminCard !== null) && ($ses === [] || $seCard !== null), json_encode([$adminCard, $seCard]));

$bad = [];
foreach ($ses as $u) { $card = $run($u['id'], 'SALES_EXECUTIVE'); $f = $figures($tenant, $today, $u['id']); if (!$same($card, $f)) { $bad[] = substr($u['id'], 0, 8) . ' card ' . json_encode($card) . ' vs ' . json_encode($f); } }
$ok('every salesperson login: card = independent recount of their own bookings today (' . count($ses) . ' checked)', $bad === [], implode('; ', $bad));

$sumN = 0; $sumV = '0.00';
foreach ($ses as $u) { $f = $figures($tenant, $today, $u['id']); $sumN += $f['orders']; $sumV = bcadd($sumV, $f['value'], 2); }
$ok("salespeople's figures add up to the " . ($admin ? 'Admin card' : 'company recount (no admin login in this company)') . " today (sum $sumN, $sumV)",
    $same($admin ? $adminCard : ['orders' => $figures($tenant, $today, null)['orders'], 'value' => $figures($tenant, $today, null)['value']], ['orders' => $sumN, 'value' => $sumV]), json_encode($adminCard));

$days = Database::select('SELECT DISTINCT DATE(CONVERT_TZ(o.order_date, \'+00:00\', \'+05:30\')) d FROM orders o WHERE o.tenant_id = :t AND o.deleted_at IS NULL AND o.order_date >= UTC_TIMESTAMP() - INTERVAL 60 DAY AND '
    . OrderController::SALESPERSON_BOOKING_SQL . ' ORDER BY d DESC LIMIT 1', ['t' => $tenant]);
if ($days === []) { $ok('split by booker on the latest day with bookings: no salesperson booking in the last 60 days (nothing to compare)', true); }
else {
    $d = (string) $days[0]['d']; $all = $figures($tenant, $d, null); $n = 0; $v = '0.00';
    foreach ($ses as $u) { $f = $figures($tenant, $d, $u['id']); $n += $f['orders']; $v = bcadd($v, $f['value'], 2); }
    $ok("split by booker on $d: salespeople $n / $v = company $all[orders] / $all[value]", $n === $all['orders'] && bccomp($v, $all['value'], 2) === 0);
}

$other = Database::selectOne("SELECT id FROM users WHERE tenant_id <> :t AND role = 'SALES_EXECUTIVE' ORDER BY created_at LIMIT 1", ['t' => $tenant]);
if ($other === null) { $ok('foreign salesperson in this company\'s session: n/a (single company)', true); }
else { $c = $run($other['id'], 'SALES_EXECUTIVE'); $ok('another company\'s salesperson in this company\'s session gets 0 / 0.00', $c !== null && (int) $c['orders'] === 0 && (float) $c['value'] === 0.0, json_encode($c)); }

$c1 = $counts();
$ok('nothing written (orders, order_items, invoices, payments, stock movements, users unchanged)', $c0 === $c1, json_encode([$c0, $c1]));
$done(0);
