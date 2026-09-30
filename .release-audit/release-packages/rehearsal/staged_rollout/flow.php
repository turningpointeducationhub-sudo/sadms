<?php declare(strict_types=1);

/**
 * Differential rollout scenario. Runs the SAME business scenario against a chosen code tree and a chosen database (a restore of a real
 * production backup — never production) and writes a NORMALISED business-state snapshot so two runs can be compared.
 *   SRC_ROOT=/tmp/rollout/tree_base DB_NAME=base_a OUT=/tmp/rollout/out_base.json php flow.php
 * Uses only entry points that exist in production's baseline code, so it runs on the baseline tree as well as on the packaged trees.
 * Scenarios: F1 = the real in-flight production trip (partial delivery, then complete the plan);
 *            F2 = a brand-new plan from real approved orders: plan -> dispatch -> driver delivers (one full, one partial) -> complete.
 */

putenv('DB_HOST=' . (getenv('DB_HOST') ?: 'sadms-mariadb-rehearsal')); putenv('DB_PORT=3306'); putenv('DB_NAME=' . getenv('DB_NAME'));
putenv('DB_USER=root'); putenv('DB_PASS='); putenv('APP_ENV=testing'); putenv('JWT_SECRET=rehearsal-only-secret-32-characters-long');
$root = getenv('SRC_ROOT'); require $root . '/src/autoload.php';

use App\Core\Auth; use App\Core\Config; use App\Core\Database; use App\Support\Money; use App\Support\Uuid;
use App\Domain\DriverPortalService; use App\Domain\VehiclePlanService;
Config::load('/nonexistent.env');

function actAs(string $userId): void
{
    $u = Database::selectOne('SELECT u.*, d.id AS driver_id FROM users u LEFT JOIN drivers d ON d.user_id = u.id AND d.deleted_at IS NULL WHERE u.id = :i', ['i' => $userId]);
    Auth::set($u);
}
$admin = (string) Database::scalar("SELECT id FROM users WHERE role='SUPER_ADMIN' AND status='ACTIVE' AND deleted_at IS NULL ORDER BY created_at LIMIT 1");
$log = [];
$step = function (string $name, callable $fn) use (&$log) { try { $fn(); $log[] = "$name: ok"; } catch (\Throwable $e) { $log[] = "$name: EXCEPTION " . get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 160); } };

// ---------- F1: real in-flight trip ----------
$f1 = Database::selectOne("SELECT vp.id plan_id, vpo.order_id, d.user_id driver_user FROM vehicle_plans vp
    JOIN vehicle_plan_orders vpo ON vpo.vehicle_plan_id = vp.id AND vpo.removed_at IS NULL
    JOIN orders o ON o.id = vpo.order_id AND o.status = 'OUT_FOR_DELIVERY' AND o.deleted_at IS NULL
    JOIN drivers d ON d.id = vp.driver_id
   WHERE vp.status = 'DISPATCHED' ORDER BY vp.created_at DESC LIMIT 1");
$tracked = ['orders' => [], 'plans' => []];
if ($f1) {
    $items = Database::select('SELECT id, quantity FROM order_items WHERE order_id = :o ORDER BY id', ['o' => $f1['order_id']]);
    $payload = []; foreach ($items as $i => $it) {
        $q = (string) $it['quantity']; $del = $i === 0 ? Money::weight(Money::mul($q, '0.6')) : $q;
        $payload[] = ['orderItemId' => $it['id'], 'deliveredQty' => $del, 'rejectedQty' => Money::weight(Money::sub($q, $del)), 'reason' => $i === 0 ? 'Shop refused part of the load' : null];
    }
    $step('F1 driver delivers (item1 60%/40% rejected, rest full)', function () use ($f1, $payload) { actAs($f1['driver_user']); DriverPortalService::deliverOrder($f1['plan_id'], $f1['order_id'], Uuid::v4(), ['items' => $payload]); });
    $step('F1 admin completes the plan', function () use ($f1, $admin) { actAs($admin); VehiclePlanService::complete($f1['plan_id'], true, 'rehearsal'); });
    $tracked['orders'][] = $f1['order_id']; $tracked['plans'][] = $f1['plan_id'];
} else { $log[] = 'F1: no in-flight OUT_FOR_DELIVERY trip found'; }

// ---------- F2: new plan from real approved orders ----------
$orders = Database::select("SELECT o.id, o.retailer_id FROM orders o WHERE o.status = 'APPROVED' AND o.deleted_at IS NULL
    AND NOT EXISTS (SELECT 1 FROM vehicle_plan_orders v WHERE v.order_id = o.id AND v.removed_at IS NULL)
    AND NOT EXISTS (SELECT 1 FROM order_items oi JOIN products p ON p.id = oi.product_id WHERE oi.order_id = o.id AND oi.quantity > p.stock_qty)
    AND (SELECT COUNT(*) FROM order_items x WHERE x.order_id = o.id) BETWEEN 1 AND 4
    AND NOT EXISTS (SELECT 1 FROM order_items a JOIN order_items b ON a.product_id = b.product_id AND a.id <> b.id WHERE a.order_id = o.id AND b.order_id = o.id)
  ORDER BY o.order_number LIMIT 2");
$veh = Database::selectOne('SELECT id FROM vehicles WHERE deleted_at IS NULL AND is_active = 1 ORDER BY code LIMIT 1');
$drv = Database::selectOne('SELECT id, user_id FROM drivers WHERE deleted_at IS NULL AND is_active = 1 AND user_id IS NOT NULL ORDER BY code LIMIT 1');
if (count($orders) === 2 && $veh && $drv) {
    $planId = null;
    $step('F2 create plan (2 real approved orders)', function () use (&$planId, $orders, $veh, $drv, $admin) { actAs($admin);
        $plan = VehiclePlanService::create(['planDate' => date('Y-m-d'), 'vehicleId' => $veh['id'], 'driverId' => $drv['id'], 'driverName' => null, 'driverPhone' => null, 'primaryRouteId' => null, 'primaryAreaId' => null, 'notes' => null, 'orderIds' => array_column($orders, 'id')]);
        $planId = $plan['id']; });
    $step('F2 plan -> PLANNED', function () use (&$planId) { VehiclePlanService::transitionToPlanned($planId); });
    $step('F2 admin packs both orders', function () use ($orders, $admin) { actAs($admin); foreach ($orders as $o) { \App\Domain\OrderService::transition($o['id'], 'PACKED', null); } });
    $step('F2 dispatch (stock leaves, invoices raised)', function () use (&$planId) { VehiclePlanService::dispatchPlan($planId); });
    foreach ($orders as $n => $o) {
        $step("F2 driver delivers order " . ($n + 1) . ($n === 0 ? ' in full' : ' partially (item1 50%)'), function () use ($o, $n, $drv, &$planId) {
            actAs($drv['user_id']); $its = Database::select('SELECT id, quantity FROM order_items WHERE order_id = :o ORDER BY id', ['o' => $o['id']]); $pl = [];
            foreach ($its as $i => $it) { $q = (string) $it['quantity']; $del = ($n === 1 && $i === 0) ? Money::weight(Money::mul($q, '0.5')) : $q; $pl[] = ['orderItemId' => $it['id'], 'deliveredQty' => $del, 'rejectedQty' => Money::weight(Money::sub($q, $del)), 'reason' => ($n === 1 && $i === 0) ? 'Shop refused part' : null]; }
            DriverPortalService::deliverOrder($planId, $o['id'], Uuid::v4(), ['items' => $pl]); });
    }
    $step('F2 admin completes the plan', function () use (&$planId, $admin) { actAs($admin); VehiclePlanService::complete($planId, true, 'rehearsal'); });
    foreach ($orders as $o) { $tracked['orders'][] = $o['id']; } if ($planId) { $tracked['plans'][] = $planId; }
} else { $log[] = 'F2: preconditions not met (orders=' . count($orders) . ')'; }

// ---------- normalised snapshot (labels, not ids; no timestamps) ----------
$snap = ['log' => $log, 'orders' => [], 'plans' => []];
foreach ($tracked['orders'] as $oid) {
    $o = Database::selectOne('SELECT order_number, status, total_amount, paid_amount, payment_status FROM orders WHERE id = :i', ['i' => $oid]);
    $its = Database::select('SELECT oi.sku, oi.quantity, COALESCE((SELECT SUM(delivered_qty) FROM delivery_event_items d WHERE d.order_item_id = oi.id),0) delivered, COALESCE((SELECT SUM(rejected_qty) FROM delivery_event_items d WHERE d.order_item_id = oi.id),0) rejected,
        (SELECT stock_qty FROM products p WHERE p.id = oi.product_id) stock_after, (SELECT COALESCE(SUM(m.quantity),0) FROM stock_movements m WHERE m.order_id = :o AND m.product_id = oi.product_id) movement_qty FROM order_items oi WHERE oi.order_id = :o2 ORDER BY oi.sku', ['o' => $oid, 'o2' => $oid]);
    $inv = Database::selectOne('SELECT COUNT(*) n, ROUND(SUM(total_amount),2) total FROM invoices WHERE order_id = :i', ['i' => $oid]);
    $ret = Database::selectOne('SELECT r.code, r.outstanding_amount FROM retailers r JOIN orders o ON o.retailer_id = r.id WHERE o.id = :i', ['i' => $oid]);
    $snap['orders'][$o['order_number']] = ['order' => $o, 'items' => $its, 'invoice' => $inv, 'retailerOutstanding' => $ret['outstanding_amount'],
        'events' => Database::select("SELECT event_type, COUNT(*) n FROM delivery_events WHERE order_id = :i GROUP BY event_type ORDER BY event_type", ['i' => $oid])];
}
foreach ($tracked['plans'] as $pid) { $snap['plans'][] = Database::selectOne('SELECT status, (SELECT COUNT(*) FROM vehicle_plan_orders WHERE vehicle_plan_id = vehicle_plans.id AND removed_at IS NULL) memberships FROM vehicle_plans WHERE id = :i', ['i' => $pid]); }
$hasItemsTable = (int) Database::scalar("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'vehicle_plan_order_items'") > 0;
$snap['snapshotRowsForTrackedPlans'] = $hasItemsTable ? (int) Database::scalar('SELECT COUNT(*) FROM vehicle_plan_order_items WHERE vehicle_plan_id IN (' . implode(',', array_map(fn ($p) => "'$p'", $tracked['plans']) ?: ["'x'"]) . ')') : null;
file_put_contents(getenv('OUT'), json_encode($snap, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
echo implode("\n", $log), "\n";
