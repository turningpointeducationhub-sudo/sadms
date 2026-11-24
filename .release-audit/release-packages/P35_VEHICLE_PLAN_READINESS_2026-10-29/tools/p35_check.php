<?php declare(strict_types=1);
/**
 * P35 READ-ONLY server-side check (PHP CLI, READ ONLY transaction, plain reads only — no FOR UPDATE, so it never takes a
 * lock on live orders, and never writes). Tools 1, 3 and 5.
 *   php p35_check.php <app root> isolation [<code root>]     -> I1–I3: SADMS's connections run at READ COMMITTED (below)
 *   php p35_check.php <app root> tenants                    -> "<tenant id>\t<name>" per company
 *   php p35_check.php <app root> check <tenant id> [<code root>]
 *        -> exactly 7 PASS lines, comparing P35's shared eligibility rule (VehiclePlanService::assignmentCandidateSql,
 *           used by both the New Vehicle Plan list and the save) with independent SQL written here:
 *           1 ready list = PACKED orders with no active plan, this company only (same ids);
 *           2 nothing else is a normal candidate (no Approved / Dispatched / Out for Delivery / Delivered / Cancelled /
 *             deleted / already-assigned order), and older Packed orders are included (no plan-date filter);
 *           3 re-plan list = Out for Delivery, released from a completed trip, no active plan (same ids);
 *           4 the India business day: the order-date range for today is 18:30 UTC → 18:30 UTC;
 *           5 the per-company switch reads this company's own settings row (default off without a row);
 *           6 no order holds two active plan memberships in this company;
 *           7 nothing written (orders, vehicle_plan_orders, settings, audit_logs counts unchanged).
 *        <code root> (tool 1, before install): a staging copy of the PACKAGE's changed files (vendor/ linked), loaded
 *        before the autoloader could find the installed ones. Without it (tools 3 and 5) the INSTALLED files are used.
 */
$root = $argv[1] ?? exit("usage\n");
$mode = $argv[2] ?? '';
if ($mode === 'check' && isset($argv[4])) {
    // The package's versions must be the ones PHP sees: load them before anything can autoload the installed copies.
    require "$root/src/autoload.php";
    require_once $argv[4] . '/src/Domain/OrderService.php';
    require_once $argv[4] . '/src/Domain/VehiclePlanService.php';
} else {
    require "$root/src/autoload.php";
}
use App\Core\Database;
use App\Domain\OrderService;
use App\Domain\VehiclePlanService;
use App\Support\Clock;

/*
 * isolation [<code root>] — the transaction isolation SADMS's own database connections actually get must be READ
 * COMMITTED (production's level; P28b/P28c concurrency rules and the 1020-free dispatch path depend on it). Opened
 * through the application's own Database class, so the live .env, user, DSN and PDO options are exactly the website's,
 * and whatever the server applies at connect (global default, init_connect for this user) is included. Reads only.
 *   I1 session isolation of the application connection = READ-COMMITTED
 *   I2 a transaction opened as the application opens one (PDO beginTransaction + a plain read) runs at READ COMMITTED
 *      according to the server (information_schema.INNODB_TRX; INFO when this user may not see it — needs PROCESS)
 *   I3 no application-level override: the code that will run (src/ of <code root>, else the live one, and
 *      public_html/index.php) has no statement that sets the isolation level or a connect-time init command
 */
if ($mode === 'isolation') {
    $want = 'READ-COMMITTED';
    $rc = 0;
    $line = static function (?bool $pass, string $label) use (&$rc): void {
        echo $pass === null ? 'INFO' : ($pass ? 'PASS' : 'FAIL'), "  $label\n";
        if ($pass === false) { $rc = 1; }
    };
    $pdo = Database::connection();
    $sess = (string) Database::scalar('SELECT @@SESSION.transaction_isolation');
    $user = (string) Database::scalar('SELECT CURRENT_USER()');
    $line($sess === $want, "I1 application connection (SADMS Database class, live .env, user $user): session isolation $sess (required $want)");
    $pdo->beginTransaction();
    try {
        Database::scalar('SELECT COUNT(*) FROM settings');
        $trx = Database::scalar('SELECT trx_isolation_level FROM information_schema.INNODB_TRX WHERE trx_mysql_thread_id = CONNECTION_ID()');
    } catch (\PDOException $e) {
        $trx = false;
    } finally {
        $pdo->rollBack();
    }
    if ($trx === null || $trx === false) {
        $line(null, 'I2 the server\'s record of an application transaction is not visible to this user (INNODB_TRX needs PROCESS); I1 + I3 decide');
    } else {
        $line((string) $trx === str_replace('-', ' ', $want), "I2 a transaction opened as the application opens one runs at $trx (required " . str_replace('-', ' ', $want) . ')');
    }
    $codeRoot = $argv[3] ?? $root;
    $files = iterator_to_array(new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$codeRoot/src", FilesystemIterator::SKIP_DOTS)));
    $files[] = new SplFileInfo("$root/public_html/index.php");
    $hits = [];
    foreach ($files as $f) {
        if ($f->getExtension() !== 'php') { continue; }
        $code = php_strip_whitespace($f->getPathname());   // code only, not comments
        if (preg_match('/TRANSACTION\s+ISOLATION|tx_isolation|transaction_isolation|MYSQL_ATTR_INIT_COMMAND|init_command/i', $code)) {
            $hits[] = substr($f->getPathname(), strlen($codeRoot) + 1);
        }
    }
    $line($hits === [], 'I3 no application-level isolation override in the code that will run (' . count($files) . ' files' . ($hits === [] ? '' : '; found in: ' . implode(', ', $hits)) . ')');
    echo 'INFO  server: global isolation ' . Database::scalar('SELECT @@GLOBAL.transaction_isolation')
        . ', init_connect ' . (trim((string) Database::scalar('SELECT @@GLOBAL.init_connect')) === '' ? 'empty' : 'set (its effect is included in I1)') . "\n";
    exit($rc);
}

Database::run('SET SESSION TRANSACTION READ ONLY');
Database::connection()->beginTransaction();
$done = static function (int $code): never { Database::connection()->rollBack(); exit($code); };

if ($mode === 'tenants') {
    foreach (Database::select('SELECT id, name FROM tenants ORDER BY name') as $t) { echo $t['id'], "\t", $t['name'], "\n"; }
    $done(0);
}
if ($mode !== 'check' || !isset($argv[3])) { fwrite(STDERR, "usage\n"); $done(2); }
$t = $argv[3];
$name = (string) Database::scalar('SELECT name FROM tenants WHERE id = :t', ['t' => $t]);
$rc = 0;
$ok = static function (bool $pass, string $label) use (&$rc, $name): void { echo ($pass ? 'PASS' : 'FAIL'), "  [$name] $label\n"; if (!$pass) { $rc = 1; } };
$counts = static fn (): array => Database::selectOne('SELECT (SELECT COUNT(*) FROM orders) o, (SELECT COUNT(*) FROM vehicle_plan_orders) v,
    (SELECT COUNT(*) FROM settings) s, (SELECT COUNT(*) FROM audit_logs) a');
$before = $counts();
$ids = static fn (string $sql, array $p): array => array_column(Database::select($sql, $p), 'id');

// 1 / 2 — ready list
$rule = $ids('SELECT o.id FROM orders o WHERE o.tenant_id = :t AND o.deleted_at IS NULL AND ' . VehiclePlanService::assignmentCandidateSql('o', 'ready') . ' ORDER BY o.id', ['t' => $t]);
$indep = $ids("SELECT o.id FROM orders o WHERE o.tenant_id = :t AND o.deleted_at IS NULL AND o.status = 'PACKED'
                 AND o.id NOT IN (SELECT x.order_id FROM vehicle_plan_orders x WHERE x.tenant_id = :t2 AND x.active_order_id IS NOT NULL)
               ORDER BY o.id", ['t' => $t, 't2' => $t]);
$ok($rule === $indep, sprintf('1 ready list = Packed orders with no active plan, this company only (%d = %d)', count($rule), count($indep)));
$bad = $rule === [] ? 0 : (int) Database::scalar('SELECT COUNT(*) FROM orders o WHERE o.id IN (' . implode(',', array_fill(0, count($rule), '?')) . ")
          AND (o.status <> 'PACKED' OR o.deleted_at IS NOT NULL OR o.tenant_id <> ? OR EXISTS (SELECT 1 FROM vehicle_plan_orders x WHERE x.order_id = o.id AND x.active_order_id = o.id))",
    array_merge($rule, [$t]));
[$todayStart] = Clock::businessDayRangeUtc(Clock::businessDate());
$older = $rule === [] ? 0 : (int) Database::scalar('SELECT COUNT(*) FROM orders o WHERE o.id IN (' . implode(',', array_fill(0, count($rule), '?')) . ') AND o.order_date < ?', array_merge($rule, [$todayStart]));
$ok($bad === 0, "2 no other status, deleted, other-company or already-assigned order is a normal candidate ($bad); older Packed orders included ($older booked before today)");

// 3 — re-plan list
$rule = $ids('SELECT o.id FROM orders o WHERE o.tenant_id = :t AND o.deleted_at IS NULL AND ' . VehiclePlanService::assignmentCandidateSql('o', 'replan') . ' ORDER BY o.id', ['t' => $t]);
$indep = $ids("SELECT o.id FROM orders o WHERE o.tenant_id = :t AND o.deleted_at IS NULL AND o.status = 'OUT_FOR_DELIVERY'
                 AND o.id NOT IN (SELECT x.order_id FROM vehicle_plan_orders x WHERE x.tenant_id = :t2 AND x.active_order_id IS NOT NULL)
                 AND o.id IN (SELECT y.order_id FROM vehicle_plan_orders y WHERE y.tenant_id = :t3 AND y.released_for_replan_at IS NOT NULL)
               ORDER BY o.id", ['t' => $t, 't2' => $t, 't3' => $t]);
$ok($rule === $indep, sprintf('3 re-plan list = released Out for Delivery orders with no active plan (%d = %d)', count($rule), count($indep)));

// 4 — India business day
$d = Clock::businessDate();
[$a, $b] = Clock::businessDayRangeUtc($d);
$wantA = (new DateTimeImmutable("$d 00:00:00", new DateTimeZone('Asia/Kolkata')))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
$ok($a === $wantA && substr($a, 11) === '18:30:00' && strtotime($b) - strtotime($a) === 86400, "4 order-date range for India day $d = $a .. $b UTC");

// 5 — per-company switch
$val = Database::scalar("SELECT value FROM settings WHERE tenant_id = :t AND `key` = 'vehicle_planning.required'", ['t' => $t]);
$ok(OrderService::vehiclePlanRequired($t) === ($val === '1'), '5 switch "dispatch only through a vehicle plan" = this company\'s own row (' . ($val === null || $val === false ? 'no row: off' : "value $val") . ')');

// 6 — one active membership per order
$dup = (int) Database::scalar('SELECT COUNT(*) FROM (SELECT order_id FROM vehicle_plan_orders WHERE tenant_id = :t AND active_order_id IS NOT NULL GROUP BY order_id HAVING COUNT(*) > 1) d', ['t' => $t]);
$ok($dup === 0, "6 no order is actively on two plans ($dup)");

// 7 — nothing written
$ok($counts() == $before, '7 nothing written (orders, vehicle_plan_orders, settings, audit_logs unchanged)');
$done($rc);
