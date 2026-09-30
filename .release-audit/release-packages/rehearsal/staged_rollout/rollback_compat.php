<?php declare(strict_types=1);

/**
 * Rollback-compatibility rehearsal (real-data restore, never production).  PHASE=A|B|C (code tree differs per phase; DB is shared)
 *   A (P3 code):   create a DRAFT plan with 2 real approved orders  -> item snapshot rows are written (M1)
 *   B (BASELINE):  the OLD code operates on the rows P3 wrote: remove an order, cancel the plan, re-plan the same order, dispatch, deliver, complete
 *   C (P3 code):   roll forward again: read everything the old code touched; dispatch/deliver a further plan
 * Prints one line per step; exit code is not used — exceptions are recorded as findings.
 */
putenv('DB_HOST=sadms-mariadb-rehearsal'); putenv('DB_PORT=3306'); putenv('DB_NAME=' . getenv('DB_NAME')); putenv('DB_USER=root'); putenv('DB_PASS=');
putenv('APP_ENV=testing'); putenv('JWT_SECRET=rehearsal-only-secret-32-characters-long');
$root = getenv('SRC_ROOT'); require $root . '/src/autoload.php';
use App\Core\{Auth, Config, Database}; use App\Domain\{DriverPortalService, OrderService, VehiclePlanService}; use App\Support\{Money, Uuid};
Config::load('/nonexistent.env');
$STATE = '/tmp/rollout/rb_state.json'; $phase = getenv('PHASE'); $state = is_file($STATE) ? json_decode((string) file_get_contents($STATE), true) : [];
function actAs(string $uid): void { Auth::set(Database::selectOne('SELECT u.*, d.id AS driver_id FROM users u LEFT JOIN drivers d ON d.user_id=u.id AND d.deleted_at IS NULL WHERE u.id=:i', ['i' => $uid])); }
$admin = (string) Database::scalar("SELECT id FROM users WHERE role='SUPER_ADMIN' AND status='ACTIVE' AND deleted_at IS NULL ORDER BY created_at LIMIT 1");
$veh = Database::selectOne('SELECT id FROM vehicles WHERE deleted_at IS NULL AND is_active=1 ORDER BY code LIMIT 1'); $drv = Database::selectOne('SELECT id,user_id FROM drivers WHERE deleted_at IS NULL AND is_active=1 AND user_id IS NOT NULL ORDER BY code LIMIT 1');
$out = []; $step = function (string $n, callable $f) use (&$out) { try { $r = $f(); $out[] = "ok   $n" . ($r ? "  [$r]" : ''); } catch (\Throwable $e) { $out[] = "FAIL $n :: " . get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 150); } };
$snap = fn (string $plan) => Database::scalar("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='vehicle_plan_order_items'") ? (int) Database::scalar('SELECT COUNT(*) FROM vehicle_plan_order_items WHERE vehicle_plan_id=:p', ['p' => $plan]) : -1;
$pickOrders = fn (int $n) => Database::select("SELECT o.id FROM orders o WHERE o.status IN ('APPROVED','PACKED') AND o.deleted_at IS NULL AND NOT EXISTS (SELECT 1 FROM vehicle_plan_orders v WHERE v.order_id=o.id AND v.removed_at IS NULL)
  AND NOT EXISTS (SELECT 1 FROM order_items oi JOIN products p ON p.id=oi.product_id WHERE oi.order_id=o.id AND oi.quantity>p.stock_qty) AND (SELECT COUNT(*) FROM order_items x WHERE x.order_id=o.id) BETWEEN 1 AND 3
  AND NOT EXISTS (SELECT 1 FROM order_items a JOIN order_items b ON a.product_id=b.product_id AND a.id<>b.id WHERE a.order_id=o.id AND b.order_id=o.id) ORDER BY o.order_number DESC LIMIT $n");

if ($phase === 'A') {
    actAs($admin); $os = array_column($pickOrders(2), 'id'); $state['orders'] = $os;
    $step('A  create DRAFT plan X (2 real approved orders)', function () use (&$state, $os, $veh, $drv) { $p = VehiclePlanService::create(['planDate' => date('Y-m-d'), 'vehicleId' => $veh['id'], 'driverId' => $drv['id'], 'driverName' => null, 'driverPhone' => null, 'primaryRouteId' => null, 'primaryAreaId' => null, 'notes' => null, 'orderIds' => $os]); $state['X'] = $p['id']; return 'created'; });
    $out[] = 'info snapshot rows for X after P3 wrote them: ' . $snap($state['X'] ?? '');
}
if ($phase === 'B') {
    actAs($admin); [$o1, $o2] = $state['orders']; $X = $state['X'];
    $step('B  OLD code: read plan X detail (has snapshot rows it never wrote)', fn () => VehiclePlanService::detail($X)['status'] ?? '');
    $step('B  OLD code: remove order 1 from DRAFT plan X', fn () => VehiclePlanService::removeOrder($X, $o1));
    $step('B  OLD code: cancel plan X', fn () => VehiclePlanService::cancel($X, 'rehearsal rollback check')['status'] ?? '');
    $out[] = 'info snapshot rows still attached to cancelled X: ' . $snap($X) . ' (RESTRICT FKs; OLD code soft-clears memberships, never deletes them)';
    $Y = null;
    $step('B  OLD code: NEW plan Y with the same order 1 (re-plan of a previously snapshotted order)', function () use (&$Y, $o1, $veh, $drv, &$state) { $p = VehiclePlanService::create(['planDate' => date('Y-m-d'), 'vehicleId' => $veh['id'], 'driverId' => $drv['id'], 'driverName' => null, 'driverPhone' => null, 'primaryRouteId' => null, 'primaryAreaId' => null, 'notes' => null, 'orderIds' => [$o1]]); $Y = $p['id']; $state['Y'] = $Y; });
    $step('B  OLD code: plan -> pack -> dispatch Y', function () use (&$Y, $o1) { VehiclePlanService::transitionToPlanned($Y); OrderService::transition($o1, 'PACKED', null); VehiclePlanService::dispatchPlan($Y); });
    $step('B  OLD code: driver delivers order 1 in full, admin completes Y', function () use (&$Y, $o1, $drv, $admin) {
        actAs($drv['user_id']); $its = Database::select('SELECT id,quantity FROM order_items WHERE order_id=:o', ['o' => $o1]);
        DriverPortalService::deliverOrder($Y, $o1, Uuid::v4(), ['items' => array_map(fn ($i) => ['orderItemId' => $i['id'], 'deliveredQty' => (string) $i['quantity'], 'rejectedQty' => '0.000', 'reason' => null], $its)]);
        actAs($admin); VehiclePlanService::complete($Y, true, 'rehearsal'); });
}
if ($phase === 'C') {
    actAs($admin); $Y = $state['Y']; $X = $state['X']; [$o1, $o2] = $state['orders'];
    $step('C  P3 code: read cancelled plan X and completed plan Y', fn () => VehiclePlanService::detail($X)['status'] . '/' . VehiclePlanService::detail($Y)['status']);
    $step('C  P3 code: order 1 is DELIVERED with exactly one invoice, delivered qty == ordered', function () use ($o1) {
        $st = Database::scalar('SELECT status FROM orders WHERE id=:o', ['o' => $o1]); $inv = (int) Database::scalar('SELECT COUNT(*) FROM invoices WHERE order_id=:o', ['o' => $o1]);
        $d = Database::selectOne('SELECT COALESCE(SUM(d.delivered_qty),0) del, (SELECT SUM(quantity) FROM order_items WHERE order_id=:o) ord FROM delivery_event_items d JOIN order_items oi ON oi.id=d.order_item_id WHERE oi.order_id=:o2', ['o' => $o1, 'o2' => $o1]);
        if ($st !== 'DELIVERED' || $inv !== 1 || abs((float) $d['del'] - (float) $d['ord']) > 1e-6) { throw new \RuntimeException("status=$st invoices=$inv delivered={$d['del']} ordered={$d['ord']}"); } return "status=$st invoices=$inv delivered={$d['del']}"; });
    $step('C  P3 code: a further plan Z (order 2) can be created, dispatched and delivered on top of the rows the old code left', function () use ($o2, $veh, $drv, $admin) {
        $p = VehiclePlanService::create(['planDate' => date('Y-m-d'), 'vehicleId' => $veh['id'], 'driverId' => $drv['id'], 'driverName' => null, 'driverPhone' => null, 'primaryRouteId' => null, 'primaryAreaId' => null, 'notes' => null, 'orderIds' => [$o2]]);
        VehiclePlanService::transitionToPlanned($p['id']); OrderService::transition($o2, 'PACKED', null); VehiclePlanService::dispatchPlan($p['id']);
        actAs($drv['user_id']); $its = Database::select('SELECT id,quantity FROM order_items WHERE order_id=:o', ['o' => $o2]);
        DriverPortalService::deliverOrder($p['id'], $o2, Uuid::v4(), ['items' => array_map(fn ($i) => ['orderItemId' => $i['id'], 'deliveredQty' => (string) $i['quantity'], 'rejectedQty' => '0.000', 'reason' => null], $its)]);
        actAs($admin); VehiclePlanService::complete($p['id'], true, 'rehearsal'); return 'snapshot rows for Z: ' . Database::scalar('SELECT COUNT(*) FROM vehicle_plan_order_items WHERE vehicle_plan_id=:p', ['p' => $p['id']]); });
}
file_put_contents($STATE, json_encode($state));
echo implode("\n", $out), "\n";
