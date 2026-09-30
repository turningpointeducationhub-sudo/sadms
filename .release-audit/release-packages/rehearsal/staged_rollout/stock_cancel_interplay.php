<?php declare(strict_types=1);
/** Partial delivery -> (optional) return RESTOCK -> admin CANCEL: what happens to stock, balance and status? Real-data restore, code tree chosen by SRC_ROOT. MODE=withreturn|noreturn */
putenv('DB_HOST=sadms-mariadb-rehearsal'); putenv('DB_PORT=3306'); putenv('DB_NAME=' . getenv('DB_NAME')); putenv('DB_USER=root'); putenv('DB_PASS=');
putenv('APP_ENV=testing'); putenv('JWT_SECRET=rehearsal-only-secret-32-characters-long');
$root = getenv('SRC_ROOT'); require $root . '/src/autoload.php';
use App\Core\{Auth, Config, Database}; use App\Domain\{DriverPortalService, OrderService, VehiclePlanService}; use App\Support\{Money, Uuid};
Config::load('/nonexistent.env'); $mode = getenv('MODE');
function actAs(string $uid): void { Auth::set(Database::selectOne('SELECT u.*, d.id AS driver_id FROM users u LEFT JOIN drivers d ON d.user_id=u.id AND d.deleted_at IS NULL WHERE u.id=:i', ['i' => $uid])); }
$admin = (string) Database::scalar("SELECT id FROM users WHERE role='SUPER_ADMIN' AND status='ACTIVE' AND deleted_at IS NULL ORDER BY created_at LIMIT 1");
$veh = Database::selectOne('SELECT id FROM vehicles WHERE deleted_at IS NULL AND is_active=1 ORDER BY code LIMIT 1'); $drv = Database::selectOne('SELECT id,user_id FROM drivers WHERE deleted_at IS NULL AND is_active=1 AND user_id IS NOT NULL ORDER BY code LIMIT 1');
$o = Database::selectOne("SELECT o.id, o.retailer_id FROM orders o WHERE o.status IN ('APPROVED','PACKED') AND o.deleted_at IS NULL AND NOT EXISTS (SELECT 1 FROM vehicle_plan_orders v WHERE v.order_id=o.id AND v.removed_at IS NULL)
  AND NOT EXISTS (SELECT 1 FROM order_items oi JOIN products p ON p.id=oi.product_id WHERE oi.order_id=o.id AND oi.quantity>p.stock_qty) AND (SELECT COUNT(*) FROM order_items x WHERE x.order_id=o.id)=1 ORDER BY o.order_number LIMIT 1");
$it = Database::selectOne('SELECT id, product_id, quantity FROM order_items WHERE order_id=:o', ['o' => $o['id']]);
$stock = fn () => (string) Database::scalar('SELECT stock_qty FROM products WHERE id=:p', ['p' => $it['product_id']]);
$bal = fn () => (string) Database::scalar('SELECT outstanding_amount FROM retailers WHERE id=:r', ['r' => $o['retailer_id']]);
$rows = []; $row = function (string $s, string $extra = '') use (&$rows, $stock, $bal) { $rows[] = sprintf('%-62s stock=%10s outstanding=%10s %s', $s, $stock(), $bal(), $extra); };
$q = (string) $it['quantity']; $del = Money::weight(Money::mul($q, '0.6')); $rej = Money::weight(Money::sub($q, $del));
actAs($admin); $row("start (order qty $q)");
$p = VehiclePlanService::create(['planDate' => date('Y-m-d'), 'vehicleId' => $veh['id'], 'driverId' => $drv['id'], 'driverName' => null, 'driverPhone' => null, 'primaryRouteId' => null, 'primaryAreaId' => null, 'notes' => null, 'orderIds' => [$o['id']]]);
VehiclePlanService::transitionToPlanned($p['id']); OrderService::transition($o['id'], 'PACKED', null); VehiclePlanService::dispatchPlan($p['id']); $row('dispatched (stock leaves)');
actAs($drv['user_id']); DriverPortalService::deliverOrder($p['id'], $o['id'], Uuid::v4(), ['items' => [['orderItemId' => $it['id'], 'deliveredQty' => $del, 'rejectedQty' => $rej, 'reason' => 'Shop refused']]]); $row("driver delivers $del, rejects $rej");
actAs($admin); VehiclePlanService::complete($p['id'], true, 'rehearsal');
if ($mode === 'withreturn') {
    require_once $root . '/src/Domain/DeliveryReturnService.php';
    $ev = Database::scalar('SELECT id FROM delivery_event_items WHERE order_item_id=:i ORDER BY created_at DESC LIMIT 1', ['i' => $it['id']]);
    \App\Domain\DeliveryReturnService::receiveReturn($o['id'], 'rejected goods came back', [['deliveryEventItemId' => $ev, 'returnQty' => $rej, 'disposition' => 'RESTOCK']], Uuid::v4()); $row("return RESTOCK $rej");
}
try { OrderService::transition($o['id'], 'CANCELLED', 'rehearsal cancel'); $row('admin CANCELS the order', 'status=' . Database::scalar('SELECT status FROM orders WHERE id=:o', ['o' => $o['id']])); }
catch (\Throwable $e) { $rows[] = 'admin CANCEL refused: ' . mb_substr($e->getMessage(), 0, 150) . ' | status=' . Database::scalar('SELECT status FROM orders WHERE id=:o', ['o' => $o['id']]); }
echo implode("\n", $rows), "\n";
