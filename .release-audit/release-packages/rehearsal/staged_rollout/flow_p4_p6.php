<?php declare(strict_types=1);
/** (P4/P5/P6 sequence)  Partial delivery -> (optional) return RESTOCK -> admin CANCEL: what happens to stock, balance and status? Real-data restore, code tree chosen by SRC_ROOT. MODE=withreturn|noreturn */
putenv('DB_HOST=sadms-mariadb-rehearsal'); putenv('DB_PORT=3306'); putenv('DB_NAME=' . getenv('DB_NAME')); putenv('DB_USER=root'); putenv('DB_PASS=');
putenv('APP_ENV=testing'); putenv('JWT_SECRET=rehearsal-only-secret-32-characters-long');
$root = getenv('SRC_ROOT'); require $root . '/src/autoload.php';
use App\Core\{Auth, Config, Database}; use App\Domain\{DriverPortalService, OrderService, VehiclePlanService}; use App\Support\{Money, Uuid};
Config::load('/nonexistent.env'); $mode = getenv('MODE');
function actAs(string $uid): void { Auth::set(Database::selectOne('SELECT u.*, d.id AS driver_id FROM users u LEFT JOIN drivers d ON d.user_id=u.id AND d.deleted_at IS NULL WHERE u.id=:i', ['i' => $uid])); }
$admin = (string) Database::scalar("SELECT id FROM users WHERE role='SUPER_ADMIN' AND status='ACTIVE' AND deleted_at IS NULL ORDER BY created_at LIMIT 1");
$veh = Database::selectOne('SELECT id FROM vehicles WHERE deleted_at IS NULL AND is_active=1 ORDER BY code LIMIT 1'); $drv = Database::selectOne('SELECT id,user_id FROM drivers WHERE deleted_at IS NULL AND is_active=1 AND user_id IS NOT NULL ORDER BY code LIMIT 1');
$ords = Database::select("SELECT o.id, o.retailer_id FROM orders o WHERE o.status IN ('APPROVED','PACKED') AND o.deleted_at IS NULL AND NOT EXISTS (SELECT 1 FROM vehicle_plan_orders v WHERE v.order_id=o.id AND v.removed_at IS NULL)
  AND NOT EXISTS (SELECT 1 FROM order_items oi JOIN products p ON p.id=oi.product_id WHERE oi.order_id=o.id AND oi.quantity>p.stock_qty) AND (SELECT COUNT(*) FROM order_items x WHERE x.order_id=o.id)=1 ORDER BY o.order_number LIMIT 2");
$o = $ords[0]; $o2 = $ords[1];
$it = Database::selectOne('SELECT id, product_id, quantity FROM order_items WHERE order_id=:o', ['o' => $o['id']]);
$stock = fn () => (string) Database::scalar('SELECT stock_qty FROM products WHERE id=:p', ['p' => $it['product_id']]);
$bal = fn () => (string) Database::scalar('SELECT outstanding_amount FROM retailers WHERE id=:r', ['r' => $o['retailer_id']]);

$it = Database::selectOne('SELECT id, product_id, quantity FROM order_items WHERE order_id=:o', ['o' => $o['id']]);
$stock = fn () => (string) Database::scalar('SELECT stock_qty FROM products WHERE id=:p', ['p' => $it['product_id']]);
$bal = fn () => (string) Database::scalar('SELECT outstanding_amount FROM retailers WHERE id=:r', ['r' => $o['retailer_id']]);
$st = fn (string $id) => (string) Database::scalar('SELECT status FROM orders WHERE id=:o', ['o' => $id]);
$out = []; $row = function (string $s, string $extra = '') use (&$out, $stock, $bal) { $out[] = sprintf('%-58s stock=%9s outstanding=%9s %s', $s, $stock(), $bal(), $extra); };
$try = function (string $label, callable $f) use (&$out) { try { $r = $f(); $out[] = "OK   $label"; return $r; } catch (\Throwable $e) { $out[] = "FAIL $label :: " . mb_substr(get_class($e) . ' ' . $e->getMessage(), 0, 170); return null; } };
$q = (string) $it['quantity']; $del = Money::weight(Money::mul($q, '0.6')); $rej = Money::weight(Money::sub($q, $del));
$dispatch = function (array $ord, $it, string $del, string $rej) use ($veh, $drv, $admin) {
    actAs($admin);
    $p = VehiclePlanService::create(['planDate' => date('Y-m-d'), 'vehicleId' => $veh['id'], 'driverId' => $drv['id'], 'driverName' => null, 'driverPhone' => null, 'primaryRouteId' => null, 'primaryAreaId' => null, 'notes' => null, 'orderIds' => [$ord['id']]]);
    VehiclePlanService::transitionToPlanned($p['id']); OrderService::transition($ord['id'], 'PACKED', null); VehiclePlanService::dispatchPlan($p['id']);
    actAs($drv['user_id']); DriverPortalService::deliverOrder($p['id'], $ord['id'], Uuid::v4(), ['items' => [['orderItemId' => $it['id'], 'deliveredQty' => $del, 'rejectedQty' => $rej, 'reason' => 'Shop refused']]]);
    actAs($admin); VehiclePlanService::complete($p['id'], true, 'rehearsal'); return $p;
};
require_once $root . '/src/Domain/DeliveryReturnService.php';
actAs($admin); $row("start (order A qty $q)");

// ---------------- P5 then P6 on order A ----------------
$pA = $dispatch($o, $it, $del, $rej); $row("A: plan1 dispatched, delivered $del rejected $rej, plan completed", 'status=' . $st($o['id']));
$ev = Database::scalar('SELECT id FROM delivery_event_items WHERE order_item_id=:i ORDER BY created_at DESC LIMIT 1', ['i' => $it['id']]);
$try('P5 receive return RESTOCK ' . $rej, fn () => \App\Domain\DeliveryReturnService::receiveReturn($o['id'], 'came back', [['deliveryEventItemId' => $ev, 'returnQty' => $rej, 'disposition' => 'RESTOCK']], Uuid::v4())); $row('  after return');
$try('P6 release order A from plan1 for re-plan', fn () => VehiclePlanService::releaseForReplan($pA['id'], $o['id'], 'replan rehearsal', Uuid::v4())); $row('  after release', 'status=' . $st($o['id']));
$pB = $try('P6 create plan2 with order A', function () use ($o, $veh, $drv) { return VehiclePlanService::create(['planDate' => date('Y-m-d'), 'vehicleId' => $veh['id'], 'driverId' => $drv['id'], 'driverName' => null, 'driverPhone' => null, 'primaryRouteId' => null, 'primaryAreaId' => null, 'notes' => null, 'orderIds' => [$o['id']]]); });
if ($pB) {
    $try('P6 plan2 -> PLANNED', fn () => VehiclePlanService::transitionToPlanned($pB['id']));
    $try('P6 order A -> PACKED (if needed)', function () use ($o, $st) { if ($st($o['id']) !== 'PACKED') { OrderService::transition($o['id'], 'PACKED', null); } });
    $try('P6 dispatch plan2 (re-dispatch of returned stock)', fn () => VehiclePlanService::dispatchPlan($pB['id'])); $row('  after re-dispatch', 'status=' . $st($o['id']));
    $try('P6 driver delivers remaining ' . $rej, function () use ($pB, $o, $it, $rej, $drv) { actAs($drv['user_id']); DriverPortalService::deliverOrder($pB['id'], $o['id'], Uuid::v4(), ['items' => [['orderItemId' => $it['id'], 'deliveredQty' => $rej, 'rejectedQty' => '0.000', 'reason' => null]]]); }); $row('  after final delivery', 'status=' . $st($o['id']));
    $try('plan2 complete', function () use ($pB, $admin) { actAs($admin); VehiclePlanService::complete($pB['id'], true, 'rehearsal'); }); $row('  end of A', 'status=' . $st($o['id']));
}
$out[] = 'A stock movements: ' . json_encode(Database::select('SELECT type, quantity, remarks FROM stock_movements WHERE order_id=:o ORDER BY created_at', ['o' => $o['id']]));
$out[] = 'A invoices=' . Database::scalar('SELECT COUNT(*) FROM invoices WHERE order_id=:o', ['o' => $o['id']]);

// ---------------- P4 on order B ----------------
$it2 = Database::selectOne('SELECT id, product_id, quantity FROM order_items WHERE order_id=:o', ['o' => $o2['id']]);
$q2 = (string) $it2['quantity']; $d2 = Money::weight(Money::mul($q2, '0.6')); $r2 = Money::weight(Money::sub($q2, $d2));
$s0 = (string) Database::scalar('SELECT stock_qty FROM products WHERE id=:p', ['p' => $it2['product_id']]);
$pC = $dispatch($o2, $it2, $d2, $r2); $s1 = (string) Database::scalar('SELECT stock_qty FROM products WHERE id=:p', ['p' => $it2['product_id']]);
$out[] = "B: qty $q2 delivered $d2 rejected $r2; stock $s0 -> $s1; status=" . $st($o2['id']);
$try('P4 close remaining on order B', fn () => \App\Domain\DeliveryReconciliationService::closeRemaining($o2['id'], 'rehearsal close', [['orderItemId' => $it2['id'], 'closeQty' => $r2]], Uuid::v4()));
$out[] = 'B after closure: status=' . $st($o2['id']) . ' stock=' . Database::scalar('SELECT stock_qty FROM products WHERE id=:p', ['p' => $it2['product_id']]) . ' closures=' . Database::scalar('SELECT COUNT(*) FROM partial_delivery_closures WHERE order_id=:o', ['o' => $o2['id']]);
$try('cancel order B AFTER closure', fn () => OrderService::transition($o2['id'], 'CANCELLED', 'rehearsal')); $out[] = 'B after cancel attempt: status=' . $st($o2['id']) . ' stock=' . Database::scalar('SELECT stock_qty FROM products WHERE id=:p', ['p' => $it2['product_id']]);
echo implode("\n", $out), "\n";
