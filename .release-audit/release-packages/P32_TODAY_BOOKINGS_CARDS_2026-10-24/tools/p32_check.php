<?php declare(strict_types=1);
/**
 * P32 READ-ONLY server-side check (PHP CLI, READ ONLY transaction, never writes). Used by tools 1 (info only), 3 and 5.
 *   php p32_check.php <app root> tenants                  -> "<tenant id>\t<name>" per company
 *   php p32_check.php <app root> info                     -> INFO: how orders of the last 30 IST days were created
 *   php p32_check.php <app root> gate [<acknowledged n>]  -> STOP GATE: every order (any date, not deleted) whose source and
 *                                                            creator role disagree — P32 would leave it out of the cards and
 *                                                            the list. Exit 0 only if there are none, or exactly the number
 *                                                            the owner acknowledged after reviewing the listed orders.
 *   php p32_check.php <app root> dashboard <tenant id>    -> runs the INSTALLED DashboardController::summary() as a Super Admin
 *   php p32_check.php <app root> list <tenant id> <date>  -> runs the INSTALLED OrderController::index(?bookedOn&bookedBy)
 * dashboard/list compare the installed code's answer with an independent SQL statement of the P32 rule (it does not use the
 * installed constant): orders of the company, not deleted, order_date within the IST day, source = SALES_EXECUTIVE and
 * created by a SALES_EXECUTIVE user; count + SUM(total_amount). Exit 0 only if everything matches.
 */
$root = $argv[1] ?? exit("usage\n");
require "$root/src/autoload.php";
use App\Core\Auth; use App\Core\Database; use App\Core\Request;
use App\Http\Controllers\DashboardController; use App\Http\Controllers\OrderController;
Database::run('SET SESSION TRANSACTION READ ONLY');
Database::connection()->beginTransaction();
$mode = $argv[2] ?? '';
$IST = new DateTimeZone('Asia/Kolkata');
$range = static function (string $date) use ($IST): array {
    $s = (new DateTimeImmutable("$date 00:00:00", $IST))->setTimezone(new DateTimeZone('UTC'));
    return [$s->format('Y-m-d H:i:s'), $s->modify('+1 day')->format('Y-m-d H:i:s')];
};
$truth = static function (string $tenant, string $date) use ($range): array {
    [$a, $b] = $range($date);
    $r = Database::selectOne("SELECT COUNT(*) AS n, COALESCE(SUM(o.total_amount),0) AS v
        FROM orders o JOIN retailers r ON r.id = o.retailer_id JOIN users u ON u.id = o.placed_by_user_id
        WHERE o.tenant_id = :t AND o.deleted_at IS NULL AND o.order_date >= :a AND o.order_date < :b
          AND o.source = 'SALES_EXECUTIVE' AND u.role = 'SALES_EXECUTIVE' AND u.tenant_id = o.tenant_id", ['t' => $tenant, 'a' => $a, 'b' => $b]);
    return [(int) $r['n'], (string) $r['v']];
};
$money = static fn ($x): string => number_format((float) $x, 2, '.', '');

if ($mode === 'tenants') {
    foreach (Database::select('SELECT id, name FROM tenants ORDER BY name') as $t) { echo $t['id'], "\t", $t['name'], "\n"; }
    Database::connection()->rollBack(); exit(0);
}
if ($mode === 'info') {
    $today = (new DateTimeImmutable('now', $IST))->format('Y-m-d');
    [$a] = $range((new DateTimeImmutable("$today -29 days", $IST))->format('Y-m-d')); [, $b] = $range($today);
    foreach (Database::select("SELECT t.name, o.source, COALESCE(u.role, '(no user)') AS role, COUNT(*) AS n
        FROM orders o JOIN tenants t ON t.id = o.tenant_id LEFT JOIN users u ON u.id = o.placed_by_user_id
        WHERE o.deleted_at IS NULL AND o.order_date >= :a AND o.order_date < :b GROUP BY t.name, o.source, role ORDER BY t.name, o.source, role", ['a' => $a, 'b' => $b]) as $r) {
        $note = ($r['source'] === 'SALES_EXECUTIVE') === ($r['role'] === 'SALES_EXECUTIVE') ? '' : '  <- source and creator role disagree: NOT a salesperson booking under P32';
        printf("INFO  last 30 IST days, company '%s': source %-16s created by %-16s %6d orders%s\n", $r['name'], $r['source'], $r['role'], $r['n'], $note);
    }
    foreach (Database::select("SELECT t.name, SUM(u.deleted_at IS NOT NULL OR u.status <> 'ACTIVE') AS gone, COUNT(*) AS n FROM orders o JOIN tenants t ON t.id = o.tenant_id
        JOIN users u ON u.id = o.placed_by_user_id WHERE o.deleted_at IS NULL AND o.source = 'SALES_EXECUTIVE' AND u.role = 'SALES_EXECUTIVE' GROUP BY t.name") as $r) {
        printf("INFO  company '%s': %d salesperson bookings in total, %d of them by a salesperson now suspended or deleted (still counted)\n", $r['name'], $r['n'], $r['gone']);
    }
    Database::connection()->rollBack(); exit(0);
}
if ($mode === 'gate') {
    // A: marked SALES_EXECUTIVE but not created by a sales-executive user of the same company (e.g. the column default on a
    //    row written outside OrderService::create()); B: created by a sales-executive user but marked ADMIN/RETAILER_DIRECT.
    $sql = "FROM orders o JOIN tenants t ON t.id = o.tenant_id LEFT JOIN users u ON u.id = o.placed_by_user_id
        WHERE o.deleted_at IS NULL AND (
              (o.source = 'SALES_EXECUTIVE' AND NOT (u.role <=> 'SALES_EXECUTIVE' AND u.tenant_id <=> o.tenant_id))
           OR (o.source <> 'SALES_EXECUTIVE' AND u.role <=> 'SALES_EXECUTIVE'))";
    $n = (int) Database::scalar("SELECT COUNT(*) $sql");
    foreach (Database::select("SELECT t.name, o.order_number, o.order_date, o.status, o.source, COALESCE(u.role, '(no user)') AS role,
            u.tenant_id <=> o.tenant_id AS same_company $sql ORDER BY o.order_date DESC LIMIT 25") as $r) {
        $ist = (new DateTimeImmutable($r['order_date'], new DateTimeZone('UTC')))->setTimezone($IST)->format('Y-m-d H:i');
        printf("REVIEW  %s · %s · booked %s IST · %s · source %s · created by %s%s\n", $r['name'], $r['order_number'], $ist, $r['status'],
            $r['source'], $r['role'], $r['same_company'] ? '' : ' (another company!)');
    }
    $ack = $argv[3] ?? '';
    Database::connection()->rollBack();
    if ($n === 0) { echo "PASS  every order's source agrees with its creator's role (0 orders P32 would treat differently from their source)\n"; exit(0); }
    if ($ack !== '' && (string) $n === $ack) { echo "PASS  $n order(s) whose source and creator role disagree — reviewed and acknowledged by the owner (P32_MISMATCH_ACKNOWLEDGED=$n); P32 leaves them out of salesperson bookings\n"; exit(0); }
    echo "FAIL  $n order(s) whose source and creator role disagree" . ($n > 25 ? ' (25 most recent listed above)' : ' (listed above)')
        . " — P32 would leave them out of the cards and the list. STOP for the owner's review; after review re-run with P32_MISMATCH_ACKNOWLEDGED=$n"
        . ($ack !== '' ? " (given: $ack)" : '') . "\n";
    exit(1);
}
$tenant = $argv[3] ?? exit("tenant required\n");
$name = (string) Database::scalar('SELECT name FROM tenants WHERE id = ?', [$tenant]);
Auth::set(['id' => 'p32-code-check', 'tenant_id' => $tenant, 'role' => 'SUPER_ADMIN']);
if ($mode === 'list') {
    $date = $argv[4] ?? exit("date required\n");
    $_GET = ['bookedOn' => $date, 'bookedBy' => 'SALES_EXECUTIVE', 'perPage' => '100', 'page' => '1'];
}
// Both controllers end with Response::json() (exit): the answer is read in a shutdown function.
ob_start();
register_shutdown_function(static function () use ($mode, $tenant, $name, $truth, $money, &$date): void {
    $j = json_decode((string) ob_get_clean(), true);
    $bad = 0; $p = function (string $l, bool $ok) use (&$bad): void { echo ($ok ? 'PASS  ' : 'FAIL  ') . $l . "\n"; $bad += $ok ? 0 : 1; };
    if ($mode === 'dashboard') {
        $tb = $j['data']['todayBookings'] ?? null;
        $p("company '$name': installed dashboard returns todayBookings for a Super Admin", is_array($tb));
        if (is_array($tb)) {
            [$n, $v] = $truth($tenant, (string) $tb['date']);
            $p(sprintf("company '%s': Today's Bookings %s = SQL %d; Today's Booking Amount %s = SQL %s (IST day %s)", $name, $tb['orders'], $n, $money($tb['value']), $money($v), $tb['date']),
                $tb['orders'] === $n && $money($tb['value']) === $money($v));
            $p("company '$name': existing summary keys present (today, month, lifetime, orderStatus, approvedPurchaseOrders, …)",
                array_diff(['today', 'month', 'lifetime', 'orderStatus', 'approvedPurchaseOrders', 'retailers', 'products', 'salesExecutives', 'momChange', 'previousMonth'], array_keys($j['data'])) === []);
        }
    } else {
        $m = $j['meta'] ?? []; [$n, $v] = $truth($tenant, $date);
        $p(sprintf("company '%s': Orders list ?bookedOn=%s&bookedBy=SALES_EXECUTIVE meta.total %s = SQL %d; meta.totalAmount %s = SQL %s", $name, $date, $m['total'] ?? '-', $n, $money($m['totalAmount'] ?? -1), $money($v)),
            ($m['total'] ?? null) === $n && $money($m['totalAmount'] ?? -1) === $money($v));
        $rows = $j['data'] ?? [];
        $p("company '$name': every listed row is a salesperson booking (" . count($rows) . ' rows on page 1)', array_filter($rows, fn ($r) => ($r['source'] ?? '') !== 'SALES_EXECUTIVE') === []);
    }
    Database::connection()->rollBack();
    exit($bad > 0 ? 1 : 0);
});
if ($mode === 'dashboard') { (new DashboardController())->summary(new Request()); }
if ($mode === 'list') { (new OrderController())->index(new Request()); }
exit(3);
