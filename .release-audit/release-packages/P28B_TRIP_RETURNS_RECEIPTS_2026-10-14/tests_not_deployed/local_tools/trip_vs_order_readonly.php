<?php declare(strict_types=1);
// READ-ONLY comparison (owner request 2026-10-15): for a genuine delivered order on a vehicle trip, the deployed code's
// trip view (TripStockReconciliationService::forPlan) against its order card (DeliveryReconciliationService::forOrder).
// Runs the application's own read models in one READ ONLY transaction (any write would fail), rolled back at the end.
// Prints order/trip numbers, product SKUs and quantities only — no retailer, customer, driver or recipient data.
// Usage: php trip_vs_order_readonly.php <app root>
$root = $argv[1];
require $root . '/src/autoload.php';
use App\Core\Auth; use App\Core\Database;
$db = Database::connection();
$db->exec('SET SESSION max_statement_time = 30'); $db->exec('SET SESSION TRANSACTION READ ONLY'); $db->beginTransaction();
$cands = Database::select("SELECT de.order_id, de.vehicle_plan_id, o.order_number, o.status, vp.plan_number, vp.status AS plan_status, de.delivery_outcome, o.tenant_id
    FROM delivery_events de JOIN orders o ON o.id = de.order_id JOIN vehicle_plans vp ON vp.id = de.vehicle_plan_id
   WHERE de.event_type = 'DELIVERED' AND o.status NOT IN ('CANCELLED','REJECTED') AND o.deleted_at IS NULL
   ORDER BY (de.delivery_outcome = 'PARTIAL') DESC, de.created_at DESC");
echo "delivered attempts on vehicle trips (order / trip / outcome / order status):\n";
foreach ($cands as $c) { echo "   {$c['order_number']} / {$c['plan_number']} ({$c['plan_status']}) / {$c['delivery_outcome']} / {$c['status']}\n"; }
if ($cands === []) { echo "NONE\n"; exit(0); }
$checked = 0; $mismatch = 0; $seen = [];
foreach ($cands as $c) {
    if (isset($seen[$c['order_id']]) || $checked >= 3) { continue; } $seen[$c['order_id']] = true; $checked++;
    $admin = Database::scalar("SELECT id FROM users WHERE tenant_id = :t AND role = 'SUPER_ADMIN' AND status = 'ACTIVE' LIMIT 1", ['t' => $c['tenant_id']]);
    Auth::set(['id' => $admin, 'tenant_id' => $c['tenant_id'], 'role' => 'SUPER_ADMIN']);
    $memberships = (int) Database::scalar('SELECT COUNT(*) FROM vehicle_plan_orders WHERE order_id = :o AND removed_at IS NULL', ['o' => $c['order_id']]);
    $trip = \App\Domain\TripStockReconciliationService::forPlan($c['vehicle_plan_id']);
    $card = \App\Domain\DeliveryReconciliationService::forOrder($c['order_id']);
    $tripOrder = array_values(array_filter($trip['orders'], fn ($o) => $o['orderId'] === $c['order_id']))[0] ?? null;
    echo "\n== {$c['order_number']} on {$c['plan_number']} — trips this order was on: $memberships\n";
    printf("   %-34s %-5s | %-28s | %-28s | %s\n", 'line (SKU)', 'unit', 'trip view: deliv / not acc', 'order card: deliv / rejected', 'pending return trip | card');
    foreach ($tripOrder['lines'] ?? [] as $l) {
        $item = array_values(array_filter($card['items'], fn ($i) => $i['orderItemId'] === $l['orderItemId']))[0] ?? null;
        $same = $item !== null && abs($l['deliveredQty'] - $item['cumulativeDeliveredQty']) < 1e-9 && abs($l['notAcceptedQty'] - $item['cumulativeRejectedQty']) < 1e-9
            && abs($l['pendingReturnQty'] - $item['unresolvedPendingReturnQty']) < 1e-9;
        if (!$same && $memberships === 1) { $mismatch++; }
        printf("   %-34s %-5s | %12s / %-13s | %12s / %-13s | %s | %s  %s\n", mb_substr($l['sku'], 0, 34), $l['unit'], $l['deliveredQty'], $l['notAcceptedQty'],
            $item['cumulativeDeliveredQty'] ?? '?', $item['cumulativeRejectedQty'] ?? '?', $l['pendingReturnQty'], $item['unresolvedPendingReturnQty'] ?? '?',
            $same ? 'MATCH' : ($memberships === 1 ? 'MISMATCH' : '(order on several trips: card is cumulative)'));
    }
}
$db->rollBack();
echo "\norders compared: $checked; mismatches on single-trip orders: $mismatch\n";
