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
$st = fn (string $id) => (string) Database::scalar('SELECT status FROM orders WHERE id=:o', ['o' => $id]);
$try = function (string $label, callable $f) { try { $f(); echo "OK   $label\n"; } catch (\Throwable $e) { echo "FAIL $label :: " . mb_substr(get_class($e) . ' ' . $e->getMessage(), 0, 200) . "\n"; } };
$phase = getenv('PHASE'); $q = (string) $it['quantity']; $del = Money::weight(Money::mul($q, '0.6')); $rej = Money::weight(Money::sub($q, $del));
if (is_file($root . '/src/Domain/DeliveryReturnService.php')) { require_once $root . '/src/Domain/DeliveryReturnService.php'; }
if ($phase === '1') {   // P5 + P6 code
    actAs($admin);
    $p = VehiclePlanService::create(['planDate' => date('Y-m-d'), 'vehicleId' => $veh['id'], 'driverId' => $drv['id'], 'driverName' => null, 'driverPhone' => null, 'primaryRouteId' => null, 'primaryAreaId' => null, 'notes' => null, 'orderIds' => [$o['id']]]);
    VehiclePlanService::transitionToPlanned($p['id']); OrderService::transition($o['id'], 'PACKED', null); VehiclePlanService::dispatchPlan($p['id']);
    actAs($drv['user_id']); DriverPortalService::deliverOrder($p['id'], $o['id'], Uuid::v4(), ['items' => [['orderItemId' => $it['id'], 'deliveredQty' => $del, 'rejectedQty' => $rej, 'reason' => 'x']]]);
    actAs($admin); VehiclePlanService::complete($p['id'], true, 'r');
    $ev = Database::scalar('SELECT id FROM delivery_event_items WHERE order_item_id=:i ORDER BY created_at DESC LIMIT 1', ['i' => $it['id']]);
    \App\Domain\DeliveryReturnService::receiveReturn($o['id'], 'back', [['deliveryEventItemId' => $ev, 'returnQty' => $rej, 'disposition' => 'RESTOCK']], Uuid::v4());
    VehiclePlanService::releaseForReplan($p['id'], $o['id'], 'replan', Uuid::v4());
    $p2 = VehiclePlanService::create(['planDate' => date('Y-m-d'), 'vehicleId' => $veh['id'], 'driverId' => $drv['id'], 'driverName' => null, 'driverPhone' => null, 'primaryRouteId' => null, 'primaryAreaId' => null, 'notes' => null, 'orderIds' => [$o['id']]]);
    VehiclePlanService::transitionToPlanned($p2['id']);
    echo "phase1 (P6 code): ordered $q, delivered $del, returned+restocked $rej, plan2 PLANNED for remaining $rej; stock=" . $stock() . " status=" . $st($o['id']) . "\n";
    file_put_contents('/tmp/rollout/plan2_id', $p2['id'] . "\n" . $o['id'] . "\n" . $it['id'] . "\n" . $rej);
} else {                // BASELINE code
    [$p2id, $oid, $iid, $remaining] = explode("\n", file_get_contents('/tmp/rollout/plan2_id'));
    $it = Database::selectOne('SELECT id, product_id, quantity FROM order_items WHERE id=:i', ['i' => $iid]);
    echo "phase2 (BASELINE code) order status=" . $st($oid) . " stock before=" . $stock() . "\n"; actAs($admin);
    $try('baseline reads plan2', fn () => VehiclePlanService::detail($p2id));
    $try('baseline dispatch plan2', function () use ($p2id) { actAs((string) Database::scalar("SELECT id FROM users WHERE role='SUPER_ADMIN' AND status='ACTIVE' AND deleted_at IS NULL ORDER BY created_at LIMIT 1")); VehiclePlanService::dispatchPlan($p2id); });
    echo "  after baseline dispatch: stock=" . $stock() . "  (true physical expectation: 12 units leave => 12 less than before)\n";
    $try("baseline driver delivers remaining $remaining", function () use ($p2id, $oid, $iid, $remaining, $drv) { actAs($drv['user_id']); DriverPortalService::deliverOrder($p2id, $oid, Uuid::v4(), ['items' => [['orderItemId' => $iid, 'deliveredQty' => $remaining, 'rejectedQty' => '0.000', 'reason' => null]]]); });
    $try('baseline completes plan2', function () use ($p2id) { actAs((string) Database::scalar("SELECT id FROM users WHERE role='SUPER_ADMIN' AND status='ACTIVE' AND deleted_at IS NULL ORDER BY created_at LIMIT 1")); VehiclePlanService::complete($p2id, true, 'r'); });
    echo "  end: stock=" . $stock() . " status=" . $st($oid) . " delivered=" . Database::scalar('SELECT COALESCE(SUM(delivered_qty),0) FROM delivery_event_items WHERE order_item_id=:i', ['i' => $iid]) . " outstanding=" . Database::scalar('SELECT outstanding_amount FROM retailers WHERE id=(SELECT retailer_id FROM orders WHERE id=:o)', ['o' => $oid]) . "\n";
}
