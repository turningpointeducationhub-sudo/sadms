<?php declare(strict_types=1);
/**
 * SADMS business-rules guide — scenario verifier. LOCAL ONLY, FICTIONAL DATA ONLY.
 *
 *   php doc_scenarios.php <apiPort> <apiTree>     (writes ../evidence/scenarios.json and prints a summary)
 *
 * Runs ONE fictional starting order through every scenario branch of the guide, each branch on a freshly seeded
 * database, using the REAL HTTP API of the deployed code (P24 tree, served locally on 127.0.0.1:<apiPort>) against the
 * isolated Docker test database sadms_p24 on 127.0.0.1:3324. Nothing here can reach production: the base URL is
 * 127.0.0.1 and the database connection is the local container. Every money/stock figure in the guide's scenario
 * tables is copied from this script's output, not calculated by hand.
 *
 * Direct SQL is used only to (a) seed fictional master data, (b) seed a monthly target row (no screen creates target
 * rows — see the guide), (c) read figures for the snapshot columns, and (d) move an order's timestamp for the
 * "placed yesterday" branch. Every business action goes through the API.
 */
[, $port, $tree] = $argv + [null, '8972', null];
$base = "http://127.0.0.1:$port/api/v1";
putenv('APP_ENV=testing'); putenv('DB_HOST=127.0.0.1'); putenv('DB_PORT=3324'); putenv('DB_NAME=sadms_p24'); putenv('DB_USER=root'); putenv('DB_PASS=');
require $tree . '/src/autoload.php';

use App\Core\Database as DB;
use App\Domain\OrderFinancialPosition as OFP;
use App\Support\Uuid;

const PW = 'Example-Pass-123';
$ids = [];
$tokens = [];
$out = ['generatedAtUtc' => gmdate('Y-m-d H:i:s'), 'codeBaseline' => 'P24 tree (deployed: DashboardController 174bc0fa, index 77d24c99)', 'branches' => []];

// ---------------------------------------------------------------------------------------------------- seed
function seed(): void
{
    global $ids, $tokens;
    $tokens = [];
    DB::run('SET FOREIGN_KEY_CHECKS=0');
    foreach (DB::select('SELECT table_name AS t FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = "BASE TABLE"') as $r) {
        DB::run('DELETE FROM `' . $r['t'] . '`');
    }
    DB::run('SET FOREIGN_KEY_CHECKS=1');
    $u = static fn () => Uuid::v4();
    $ids = ['T' => $u()];
    DB::insert('tenants', ['id' => $ids['T'], 'name' => 'Example Distributors (fictional)', 'slug' => 'example-dist', 'state_code' => '27', 'is_active' => 1]);
    DB::insert('units', ['id' => $ids['PCS'] = $u(), 'tenant_id' => $ids['T'], 'code' => 'PCS', 'name' => 'Piece', 'decimal_places' => 0]);
    DB::insert('tax_rates', ['id' => $ids['GST5'] = $u(), 'tenant_id' => $ids['T'], 'name' => 'GST 5%', 'rate' => '5.00']);
    DB::insert('tax_rates', ['id' => $ids['GST18'] = $u(), 'tenant_id' => $ids['T'], 'name' => 'GST 18%', 'rate' => '18.00']);
    $product = static function (string $key, string $name, string $tax, string $price, string $weight, int $inclusive, string $stock) use ($u): void {
        global $ids;
        DB::insert('products', ['id' => $ids[$key] = $u(), 'tenant_id' => $ids['T'], 'sku' => 'EX-' . $key, 'name' => $name, 'hsn_code' => '0713',
            'unit_id' => $ids['PCS'], 'tax_rate_id' => $ids[$tax], 'mrp' => $price, 'distributor_price' => $price, 'retailer_price' => $price,
            'purchase_price' => $price, 'weight_kg' => $weight, 'min_order_qty' => '1.000', 'stock_qty' => $stock, 'is_tax_inclusive' => $inclusive, 'is_active' => 1]);
    };
    $product('DAL', 'Toor Dal 1 kg (example)', 'GST5', '120.00', '1.000', 0, '100.000');
    $product('BISC', 'Biscuit Family Pack (example)', 'GST18', '250.00', '0.800', 1, '50.000');
    $user = static function (string $key, string $role, string $name) use ($u): void {
        global $ids;
        DB::insert('users', ['id' => $ids[$key] = $u(), 'tenant_id' => $ids['T'], 'name' => $name, 'email' => "$key@example.test",
            'role' => $role, 'password_hash' => password_hash(PW, PASSWORD_BCRYPT), 'status' => 'ACTIVE', 'must_change_password' => 0]);
    };
    $user('admin', 'SUPER_ADMIN', 'Office Admin (example)');
    $user('asha', 'SALES_EXECUTIVE', 'Asha (example executive)');
    $user('ravi', 'SALES_EXECUTIVE', 'Ravi (example executive)');
    $user('driver', 'DRIVER', 'Deepak (example driver)');
    $user('shop', 'RETAILER', 'Shree Ganesh Kirana login (example)');
    DB::insert('sales_executives', ['id' => $ids['asha.se'] = $u(), 'tenant_id' => $ids['T'], 'user_id' => $ids['asha'], 'employee_code' => 'SE-ASHA', 'is_active' => 1]);
    DB::insert('sales_executives', ['id' => $ids['ravi.se'] = $u(), 'tenant_id' => $ids['T'], 'user_id' => $ids['ravi'], 'employee_code' => 'SE-RAVI', 'is_active' => 1]);
    DB::insert('drivers', ['id' => $ids['driver.d'] = $u(), 'tenant_id' => $ids['T'], 'user_id' => $ids['driver'], 'code' => 'DRV-1', 'name' => 'Deepak (example driver)', 'phone' => '9000000001', 'is_active' => 1]);
    DB::insert('vehicles', ['id' => $ids['VAN'] = $u(), 'tenant_id' => $ids['T'], 'code' => 'VAN-1', 'registration_number' => 'MH00EX0001', 'max_weight_kg' => '2000', 'is_active' => 1]);
    DB::insert('godowns', ['id' => $ids['GD'] = $u(), 'tenant_id' => $ids['T'], 'code' => 'G1', 'name' => 'Main Godown (example)', 'is_default' => 1, 'is_active' => 1]);
    foreach ([['SHOP', 'Shree Ganesh Kirana (example)', 'asha.se', 'shop'], ['SHOP2', 'Patil Stores (example)', 'ravi.se', null]] as [$k, $name, $se, $login]) {
        DB::insert('retailers', ['id' => $ids[$k] = $u(), 'tenant_id' => $ids['T'], 'code' => 'R-' . $k, 'shop_name' => $name, 'user_id' => $login ? $ids[$login] : null,
            'sales_executive_id' => $ids[$se], 'phone' => '9000000099', 'credit_limit' => '0.00', 'outstanding_amount' => '0.00', 'allow_direct_ordering' => $login ? 1 : 0, 'is_active' => 1]);
        DB::insert('retailer_addresses', ['id' => $u(), 'retailer_id' => $ids[$k], 'address_line1' => 'Market Road (example)', 'city' => 'Pune', 'state_code' => '27', 'pincode' => '411001', 'is_default' => 1]);
    }
    // Monthly REVENUE target for Asha (no screen creates target rows; bin/ensure-targets.php is the only writer).
    $ist = new DateTimeImmutable('now', new DateTimeZone('Asia/Kolkata'));
    DB::insert('targets', ['id' => $ids['TGT'] = $u(), 'tenant_id' => $ids['T'], 'sales_executive_id' => $ids['asha.se'], 'period' => 'MONTHLY', 'metric' => 'REVENUE',
        'period_start' => $ist->format('Y-m-01'), 'period_end' => $ist->format('Y-m-t'), 'target_value' => '100000', 'achieved_value' => '0', 'incentive_amount' => '0']);
    // Incentive scheme: Rs 1 per KG delivered (PER_KG, all products, monthly), created through the API.
    call('admin', 'POST', '/incentives/rules', ['name' => 'Rs 1 per KG delivered (example)', 'basis' => 'PER_KG', 'scope' => 'ALL', 'period' => 'MONTHLY',
        'metric' => 'WEIGHT_KG', 'ratePerUnit' => 1, 'isActive' => true], true);
}

// ---------------------------------------------------------------------------------------------------- HTTP
function call(string $who, string $method, string $path, ?array $body = null, bool $mustSucceed = false): array
{
    global $base;
    $h = ['Accept: application/json', 'Content-Type: application/json'];
    if ($who !== '') $h[] = 'Authorization: Bearer ' . token($who);
    $ch = curl_init($base . $path);
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $h,
        CURLOPT_POSTFIELDS => $body === null ? null : json_encode($body)]);
    $raw = (string) curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $j = json_decode($raw, true);
    $res = ['code' => $code, 'ok' => $code >= 200 && $code < 300, 'data' => $j['data'] ?? null, 'error' => $j['error']['message'] ?? null];
    if ($mustSucceed && !$res['ok']) {
        throw new RuntimeException("$who $method $path -> $code " . ($res['error'] ?? $raw));
    }
    return $res;
}
function token(string $who): string
{
    global $tokens, $base;
    if (!isset($tokens[$who])) {
        $ch = curl_init("$base/auth/login");
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_POSTFIELDS => json_encode(['identifier' => "$who@example.test", 'password' => PW])]);
        $j = json_decode((string) curl_exec($ch), true);
        $tokens[$who] = $j['data']['accessToken'] ?? throw new RuntimeException("login $who failed: " . json_encode($j));
    }
    return $tokens[$who];
}
function newKey(): string { return Uuid::v4(); }

// ---------------------------------------------------------------------------------------------------- business helpers
function placeOrder(string $who = 'asha', string $shop = 'SHOP'): string
{
    global $ids;
    return call($who, 'POST', '/orders', ['retailerId' => $ids[$shop], 'items' => [
        ['productId' => $ids['DAL'], 'quantity' => '10'], ['productId' => $ids['BISC'], 'quantity' => '4']]], true)['data']['id'];
}
function move(string $who, string $orderId, string $status, bool $must = true, ?string $remarks = null): array
{
    return call($who, 'POST', "/orders/$orderId/status", ['status' => $status, 'remarks' => $remarks ?? ('Example: ' . strtolower($status))], $must);
}
function items(string $orderId): array
{
    global $ids;
    $rows = DB::select('SELECT id, product_id, quantity FROM order_items WHERE order_id = :o', ['o' => $orderId]);
    $out = [];
    foreach ($rows as $r) $out[$r['product_id'] === $ids['DAL'] ? 'DAL' : 'BISC'] = $r;
    return $out;
}
/** Create, plan and dispatch a vehicle plan carrying the order(s). Returns plan id. */
function dispatchPlan(array $orderIds): string
{
    global $ids;
    $plan = call('admin', 'POST', '/vehicle-plans', ['planDate' => (new DateTimeImmutable('now', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d'),
        'vehicleId' => $ids['VAN'], 'driverId' => $ids['driver.d'], 'godownId' => $ids['GD'], 'orderIds' => $orderIds], true)['data'];
    call('admin', 'POST', "/vehicle-plans/{$plan['id']}/plan", [], true);
    call('admin', 'POST', "/vehicle-plans/{$plan['id']}/dispatch", [], true);
    return $plan['id'];
}
function arrive(string $planId): void
{
    $detail = call('driver', 'GET', "/driver/vehicle-plans/$planId", null, true)['data'];
    foreach ($detail['stops'] ?? [] as $stop) {
        call('driver', 'POST', "/driver/vehicle-plans/$planId/stops/{$stop['id']}/arrived", ['idempotencyKey' => newKey()]);
    }
}
/** Driver's Delivered screen: quote, then confirm. $accepted = [DAL=>qty, BISC=>qty]. Returns [result, quote]. */
function driverDelivery(string $planId, string $orderId, string $outcome, array $accepted, ?array $payment, ?string $reason = null, ?string $key = null): array
{
    $its = items($orderId);
    $eligible = [];
    foreach (call('driver', 'POST', "/driver/vehicle-plans/$planId/orders/$orderId/delivery-quote", ['outcome' => $outcome, 'items' => array_map(
        fn ($k) => ['orderItemId' => $its[$k]['id'], 'acceptedQty' => (string) ($accepted[$k] ?? 0), 'unacceptedQty' => '0'], array_keys($its)), 'reason' => $reason], true)['data']['lines'] ?? [] as $l) {
        $eligible[$l['orderItemId']] = (string) ($l['eligibleQty'] ?? $l['eligibleNow'] ?? 0);
    }
    $lines = [];
    foreach ($its as $k => $it) {
        $elig = $eligible[$it['id']] ?? (string) $it['quantity'];
        $acc = (string) ($outcome === 'FULL' ? $elig : ($accepted[$k] ?? 0));
        $lines[] = ['orderItemId' => $it['id'], 'acceptedQty' => $acc, 'unacceptedQty' => (string) max(0, (float) $elig - (float) $acc)];
    }
    $quote = call('driver', 'POST', "/driver/vehicle-plans/$planId/orders/$orderId/delivery-quote", ['outcome' => $outcome, 'items' => $lines, 'reason' => $reason], true)['data'];
    $payload = ['idempotencyKey' => $key ?? newKey(), 'outcome' => $outcome, 'items' => $lines, 'reason' => $reason,
        'notes' => $reason === 'OTHER' ? 'Example note' : null];
    if ($outcome !== 'CANCELLED') {
        $payload['reviewedCollectibleAmount'] = $quote['money']['collectibleNow'] ?? $quote['collectibleNow'] ?? 0;
        $payload['payment'] = $payment ?? ['method' => 'BALANCE', 'amount' => '0'];
        $payload['photoExceptionFlag'] = true; $payload['photoExceptionReason'] = 'Example: photo not taken in this test';
    }
    return [call('driver', 'POST', "/driver/vehicle-plans/$planId/orders/$orderId/complete-delivery", $payload), $quote, $payload];
}
function completePlan(string $planId): array
{
    return call('admin', 'POST', "/vehicle-plans/$planId/complete", ['acknowledged' => true, 'completionNotes' => 'Example: goods not accepted returned to godown'], true);
}
function eventItems(string $orderId): array
{
    return DB::select('SELECT dei.id, oi.product_id, dei.rejected_qty FROM delivery_event_items dei JOIN delivery_events de ON de.id = dei.delivery_event_id
                        JOIN order_items oi ON oi.id = dei.order_item_id WHERE de.order_id = :o AND dei.rejected_qty > 0', ['o' => $orderId]);
}
function pay(string $who, string $orderId, string $amount, string $method, ?string $ref = null, ?string $key = null): array
{
    return call($who, 'POST', "/orders/$orderId/payments", ['amount' => $amount, 'method' => $method,
        'paidOn' => (new DateTimeImmutable('now', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d'), 'reference' => $ref, 'idempotencyKey' => $key ?? newKey()]);
}

// ---------------------------------------------------------------------------------------------------- snapshot (the guide's table columns)
function snap(string $branch, string $actor, string $action, ?string $orderId, array $result = [], array $extra = []): void
{
    global $out, $ids;
    $row = ['actor' => $actor, 'action' => $action, 'result' => isset($result['code']) ? ($result['ok'] ? 'OK' : "REFUSED ({$result['code']}): {$result['error']}") : 'OK'] + $extra;
    $stock = [];
    foreach (['DAL', 'BISC'] as $p) {
        $avail = \App\Domain\Stock::availableFor($ids[$p], $ids['T']);
        $stock[$p] = (float) DB::scalar('SELECT stock_qty FROM products WHERE id = :id', ['id' => $ids[$p]]) . ' (free ' . (float) $avail . ')';
    }
    $row['stock'] = $stock;
    if ($orderId !== null) {
        $o = DB::selectOne('SELECT * FROM orders WHERE id = :id', ['id' => $orderId]);
        $row['orderNumber'] = $o['order_number'];
        $row['status'] = $o['status'];
        $q = [];
        foreach (items($orderId) as $k => $it) {
            $del = (float) DB::scalar('SELECT COALESCE(SUM(delivered_qty),0) FROM delivery_event_items WHERE order_item_id = :i', ['i' => $it['id']]);
            $rej = (float) DB::scalar('SELECT COALESCE(SUM(rejected_qty),0) FROM delivery_event_items WHERE order_item_id = :i', ['i' => $it['id']]);
            $cl = (float) DB::scalar('SELECT COALESCE(SUM(qty),0) FROM partial_delivery_closures WHERE order_item_id = :i AND reversed_at IS NULL', ['i' => $it['id']]);
            $q[$k] = sprintf('ordered %g, delivered %g, not accepted %g, closed %g, remaining %g', (float) $it['quantity'], $del, $rej, $cl, max(0, (float) $it['quantity'] - $del - $cl));
        }
        $row['quantities'] = $q;
        $p = OFP::collectibleExact($ids['T'], $o);
        $row['money'] = [
            'orderTotal' => $o['total_amount'], 'invoiced' => $p['invoiced'],
            'invoice' => DB::scalar('SELECT CONCAT(invoice_number, " = ", total_amount) FROM invoices WHERE order_id = :o', ['o' => $orderId]),
            'creditNotes' => (string) DB::scalar("SELECT COALESCE(SUM(total_amount),0) FROM credit_notes WHERE order_id = :o AND status = 'ISSUED'", ['o' => $orderId]),
            'netInvoice' => $p['netInvoice'], 'received' => $p['received'], 'refunded' => $p['refunded'], 'retained' => $p['retained'],
            'outstanding' => $p['outstanding'], 'refundDue' => $p['refundDue'],
            'pendingCheques' => \App\Domain\DeliveryCollectionService::pendingChequeTotal($ids['T'], $orderId),
            'paymentStatusStored' => $o['payment_status'], 'paymentStatusComputed' => OFP::settlementStatus($p),
        ];
    }
    $s = call('asha', 'GET', '/dashboard/summary')['data'] ?? [];
    $row['dashboardAsha'] = ['todayApproved' => $s['todayApproved'] ?? null, 'monthlySale' => $s['month']['sales'] ?? null, 'approvedBills' => $s['approvedPurchaseOrders']['count'] ?? null];
    $row['targetAchieved'] = (string) DB::scalar('SELECT achieved_value FROM targets WHERE id = :id', ['id' => $ids['TGT']]);
    $inc = call('admin', 'GET', '/incentives/calculate?salesExecutiveId=' . $ids['asha.se'])['data'] ?? [];
    $row['incentiveAsha'] = $inc['totals']['incentive'] ?? ($inc['executives'][0]['totalIncentive'] ?? 0);
    $row['retailerOutstandingColumn'] = (string) DB::scalar('SELECT outstanding_amount FROM retailers WHERE id = :id', ['id' => $ids['SHOP']]);
    $out['branches'][$branch][] = $row;
    printf("%-4s %-9s %-58s %-11s %s\n", $branch, $actor, mb_substr($action, 0, 58), $row['status'] ?? '-', $row['result']);
}

// ====================================================================================================== branches
$branches = [];

$branches['A'] = function (): void { // Happy path through the vehicle plan and the driver's Delivered screen
    seed();
    snap('A', 'System', 'Fictional masters seeded (stock: Dal 100, Biscuits 50)', null);
    $o = placeOrder(); snap('A', 'Asha', 'Places order: 10 x Toor Dal + 4 x Biscuits', $o);
    $r = move('admin', $o, 'APPROVED'); snap('A', 'Admin', 'Presses "Approved"', $o, $r);
    $r = move('admin', $o, 'PACKED'); snap('A', 'Admin', 'Presses "Packed"', $o, $r);
    $plan = dispatchPlan([$o]); snap('A', 'Admin', 'New Vehicle Plan -> Mark as Planned -> Dispatch Vehicle', $o);
    arrive($plan);
    [$r] = driverDelivery($plan, $o, 'FULL', [], ['method' => 'BALANCE', 'amount' => '0']); snap('A', 'Driver', 'Full Delivery, payment "Balance" (nothing collected)', $o, $r);
    $r = completePlan($plan); snap('A', 'Admin', 'Complete Plan', $o, $r);
};

$branches['B'] = function (): void { // Rejection before approval (API-only: no screen button)
    seed();
    $o = placeOrder(); snap('B', 'Asha', 'Places the same order', $o);
    $r = move('admin', $o, 'REJECTED', false, 'Example: retailer asked to hold'); snap('B', 'Admin', 'Rejects (status REJECTED via the API — no Reject button exists)', $o, $r);
    $r = move('admin', $o, 'APPROVED', false); snap('B', 'Admin', 'Tries to approve the rejected order', $o, $r);
};

$branches['C'] = function (): void { // Cancellation at each stage
    seed();
    $o1 = placeOrder(); $r = move('asha', $o1, 'CANCELLED', false); snap('C1', 'Asha', 'Cancels while Pending', $o1, $r);
    $o2 = placeOrder(); move('admin', $o2, 'APPROVED'); $r = move('asha', $o2, 'CANCELLED', false); snap('C2', 'Asha', 'Cancels while Approved', $o2, $r);
    $o3 = placeOrder(); move('admin', $o3, 'APPROVED'); move('admin', $o3, 'PACKED'); $r = move('shop', $o3, 'CANCELLED', false); snap('C3', 'Retailer', 'Cancels while Packed (own shop)', $o3, $r);
    $o4 = placeOrder(); move('admin', $o4, 'APPROVED'); move('admin', $o4, 'PACKED'); move('admin', $o4, 'DISPATCHED');
    snap('C4', 'Admin', 'Dispatches by the "Dispatched" button (invoice raised, stock deducted)', $o4);
    $r = move('asha', $o4, 'CANCELLED', false); snap('C4', 'Asha', 'Tries to cancel after dispatch', $o4, $r);
    $r = move('admin', $o4, 'CANCELLED', false); snap('C4', 'Admin', 'Cancels after dispatch (nothing delivered, no payment)', $o4, $r);
    $o5 = placeOrder(); move('admin', $o5, 'APPROVED'); $p = pay('asha', $o5, '500.00', 'CASH');
    snap('C5', 'Asha', 'Records Rs 500 cash advance on the approved order', $o5, $p);
    $r = move('admin', $o5, 'CANCELLED', false); snap('C5', 'Admin', 'Tries to cancel while a payment is held', $o5, $r);
    $r = call('admin', 'POST', '/payments/' . $p['data']['payment']['id'] . '/reverse', ['reason' => 'Example: advance returned in cash']);
    snap('C5', 'Admin', 'Reverse payment', $o5, $r);
    $r = move('admin', $o5, 'CANCELLED', false); snap('C5', 'Admin', 'Cancels after the reversal', $o5, $r);
    $o6 = placeOrder(); move('admin', $o6, 'APPROVED'); move('admin', $o6, 'PACKED');
    $plan = dispatchPlan([$o6]); arrive($plan); driverDelivery($plan, $o6, 'PARTIAL', ['DAL' => 6, 'BISC' => 4], null, 'CUSTOMER_REFUSED');
    $r = move('admin', $o6, 'CANCELLED', false); snap('C6', 'Admin', 'Tries to cancel after a partial delivery', $o6, $r);
    $o7 = placeOrder(); foreach (['APPROVED', 'PACKED', 'DISPATCHED', 'OUT_FOR_DELIVERY', 'DELIVERED'] as $st) move('admin', $o7, $st);
    $r = move('admin', $o7, 'CANCELLED', false); snap('C7', 'Admin', 'Tries to cancel a Delivered order', $o7, $r);
};

$branches['D'] = function (): void { // Partial delivery -> return restocked -> release -> re-plan -> redispatch -> remainder delivered
    seed();
    $o = placeOrder(); move('admin', $o, 'APPROVED'); move('admin', $o, 'PACKED');
    $plan = dispatchPlan([$o]); arrive($plan); snap('D', 'Admin', 'Approved, packed, dispatched on trip 1', $o);
    [$r] = driverDelivery($plan, $o, 'PARTIAL', ['DAL' => 6, 'BISC' => 4], ['method' => 'BALANCE', 'amount' => '0'], 'CUSTOMER_REFUSED');
    snap('D', 'Driver', 'Partial Delivery: 6 of 10 Dal + all 4 Biscuits; 4 Dal not accepted', $o, $r);
    $r = completePlan($plan); snap('D', 'Admin', 'Complete Plan (acknowledges the unresolved order, with a note)', $o, $r);
    $ei = eventItems($o)[0];
    $r = call('admin', 'POST', "/orders/$o/delivery-reconciliation/returns", ['reason' => 'Example: 4 Dal back in godown, good condition', 'idempotencyKey' => newKey(),
        'items' => [['deliveryEventItemId' => $ei['id'], 'returnQty' => '4', 'disposition' => 'RESTOCK']]]);
    snap('D', 'Admin', 'Receive Rejected Return: 4 Dal, RESTOCK', $o, $r);
    $r = call('admin', 'POST', "/vehicle-plans/$plan/orders/$o/release-for-replan", ['reason' => 'Example: redeliver tomorrow', 'idempotencyKey' => newKey()]);
    snap('D', 'Admin', 'Release Remaining for Re-planning', $o, $r);
    $plan2 = dispatchPlan([$o]); arrive($plan2); snap('D', 'Admin', 'New plan with the released order -> Dispatch Vehicle (trip 2)', $o);
    [$r] = driverDelivery($plan2, $o, 'FULL', [], ['method' => 'BALANCE', 'amount' => '0']);
    snap('D', 'Driver', 'Full Delivery of the remaining 4 Dal', $o, $r);
};

$branches['E'] = function (): void { // Partial delivery -> close remainder -> credit note -> write-off of the returned goods
    seed();
    $o = placeOrder(); move('admin', $o, 'APPROVED');
    $p = pay('asha', $o, '2260.00', 'UPI', 'UPI-EX-0001'); snap('E', 'Asha', 'Records full advance Rs 2,260 by UPI before dispatch', $o, $p);
    move('admin', $o, 'PACKED'); $plan = dispatchPlan([$o]); arrive($plan);
    [$r] = driverDelivery($plan, $o, 'PARTIAL', ['DAL' => 6, 'BISC' => 4], ['method' => 'BALANCE', 'amount' => '0'], 'GOODS_DAMAGED');
    snap('E', 'Driver', 'Partial Delivery: 4 Dal not accepted (damaged)', $o, $r);
    completePlan($plan);
    $its = items($o);
    $r = call('admin', 'POST', "/orders/$o/delivery-reconciliation/close-remaining", ['reason' => 'Example: customer will not take the 4 damaged packs', 'idempotencyKey' => newKey(),
        'items' => [['orderItemId' => $its['DAL']['id'], 'closeQty' => '4']]]);
    snap('E', 'Admin', 'Close Remaining Quantity: 4 Dal', $o, $r);
    $r = call('admin', 'POST', "/orders/$o/credit-notes", ['reason' => 'Example: 4 damaged Dal not supplied', 'idempotencyKey' => newKey(),
        'items' => [['orderItemId' => $its['DAL']['id'], 'quantity' => '4']]]);
    snap('E', 'Admin', 'Issue credit note for the 4 closed Dal (partial credit note)', $o, $r);
    $ei = eventItems($o)[0];
    $r = call('admin', 'POST', "/orders/$o/delivery-reconciliation/returns", ['reason' => 'Example: damaged packs destroyed', 'idempotencyKey' => newKey(),
        'items' => [['deliveryEventItemId' => $ei['id'], 'returnQty' => '4', 'disposition' => 'WRITTEN_OFF']]]);
    snap('E', 'Admin', 'Receive Rejected Return: 4 Dal, WRITTEN_OFF', $o, $r);
    $k1 = newKey();
    $r = call('admin', 'POST', "/orders/$o/refunds", ['amount' => '300.00', 'payoutDate' => date('Y-m-d'), 'method' => 'CASH', 'reference' => 'cv-101', 'idempotencyKey' => $k1]);
    snap('E', 'Admin', 'Record completed refund Rs 300 (cash voucher CV-101)', $o, $r);
    $r = call('admin', 'POST', "/orders/$o/refunds", ['amount' => '300.00', 'payoutDate' => date('Y-m-d'), 'method' => 'CASH', 'reference' => 'cv-101', 'idempotencyKey' => $k1]);
    snap('E', 'Admin', 'Same refund submitted again (retry, same key)', $o, $r);
    $r = call('admin', 'POST', "/orders/$o/refunds", ['amount' => '100.00', 'payoutDate' => date('Y-m-d'), 'method' => 'CASH', 'reference' => 'CV 101', 'idempotencyKey' => newKey()]);
    snap('E', 'Admin', 'Another refund with the same voucher written "CV 101"', $o, $r);
    $first = DB::selectOne('SELECT id FROM refunds WHERE order_id = :o AND reference = :r', ['o' => $o, 'r' => 'CV-101']);
    $r = call('admin', 'POST', "/orders/$o/refunds/{$first['id']}/correct", ['correctionReason' => 'Example: voucher amount was Rs 304, typed 300',
        'replacement' => ['amount' => '304.00', 'payoutDate' => date('Y-m-d'), 'method' => 'CASH', 'reference' => 'CV-101', 'idempotencyKey' => newKey()]]);
    snap('E', 'Admin', 'Correct: void Rs 300 record, replace with Rs 304 (same voucher)', $o, $r);
    $r = call('admin', 'POST', "/orders/$o/refunds", ['amount' => '200.00', 'payoutDate' => date('Y-m-d'), 'method' => 'BANK_TRANSFER', 'reference' => 'UTR-EX-555', 'idempotencyKey' => newKey()]);
    snap('E', 'Admin', 'Tries to record Rs 200 more by bank transfer', $o, $r);
    $r = call('admin', 'POST', "/orders/$o/refunds", ['amount' => '100.00', 'payoutDate' => date('Y-m-d'), 'method' => 'BANK_TRANSFER', 'reference' => 'UTR-EX-555', 'idempotencyKey' => newKey()]);
    snap('E', 'Admin', 'Records the remaining Rs 100 by bank transfer (UTR)', $o, $r);
    $r = call('admin', 'POST', '/payments/' . $p['data']['payment']['id'] . '/reverse', ['reason' => 'Example: UPI receipt found to be a duplicate entry']);
    snap('E', 'Admin', 'Reverse the original Rs 2,260 payment AFTER refunds', $o, $r);
};

$branches['F'] = function (): void { // Payments: advance, partial, full, overpayment, driver cash/UPI/cheque, pending-cheque safeguard
    seed();
    $o = placeOrder(); $r = pay('asha', $o, '100.00', 'CASH'); snap('F', 'Asha', 'Tries to record Rs 100 while the order is Pending', $o, $r);
    move('admin', $o, 'APPROVED');
    $r = pay('asha', $o, '500.00', 'CASH'); snap('F', 'Asha', 'Rs 500 cash advance (approved, not yet invoiced)', $o, $r);
    $r = pay('shop', $o, '100.00', 'CASH'); snap('F', 'Retailer', 'Retailer tries to record a payment', $o, $r);
    $r = pay('asha', $o, '2000.00', 'CASH'); snap('F', 'Asha', 'Tries Rs 2,000 more (would exceed the order total)', $o, $r);
    $k = newKey();
    $r = pay('asha', $o, '300.00', 'CHEQUE', null, $k); snap('F', 'Asha', 'Cheque without a cheque number', $o, $r);
    move('admin', $o, 'PACKED'); $plan = dispatchPlan([$o]); arrive($plan);
    [$r] = driverDelivery($plan, $o, 'FULL', [], ['method' => 'CHEQUE', 'amount' => '1000.00', 'reference' => '000123', 'chequeBank' => 'Example Bank', 'chequeDate' => date('Y-m-d')]);
    snap('F', 'Driver', 'Full Delivery; collects a Rs 1,000 cheque (pending)', $o, $r);
    $r = pay('asha', $o, '1000.00', 'UPI', 'UPI-EX-2'); snap('F', 'Asha', 'Tries to record Rs 1,000 while the cheque is pending', $o, $r);
    $kk = newKey();
    $r = pay('asha', $o, '760.00', 'UPI', 'UPI-EX-2', $kk); snap('F', 'Asha', 'Records the Rs 760 not covered by the cheque (UPI)', $o, $r);
    $r = pay('asha', $o, '760.00', 'UPI', 'UPI-EX-2', $kk); snap('F', 'Asha', 'Same payment submitted again (double tap, same key)', $o, $r);
    $c = DB::selectOne("SELECT id FROM delivery_collections WHERE order_id = :o AND status = 'CHEQUE_PENDING'", ['o' => $o]);
    $r = call('admin', 'POST', "/orders/$o/delivery-collections/{$c['id']}/clear", ['clearedOn' => date('Y-m-d')]);
    snap('F', 'Admin', 'Mark cleared (cheque becomes a payment)', $o, $r);
    // Bounce alternative on a second order
    $o2 = placeOrder(); move('admin', $o2, 'APPROVED'); move('admin', $o2, 'PACKED'); $plan2 = dispatchPlan([$o2]); arrive($plan2);
    [$r] = driverDelivery($plan2, $o2, 'FULL', [], ['method' => 'CHEQUE', 'amount' => '2260.00', 'reference' => '000999', 'chequeBank' => 'Example Bank', 'chequeDate' => date('Y-m-d')]);
    snap('F2', 'Driver', 'Full Delivery; collects a Rs 2,260 cheque', $o2, $r);
    $c2 = DB::selectOne("SELECT id FROM delivery_collections WHERE order_id = :o", ['o' => $o2]);
    $r = call('admin', 'POST', "/orders/$o2/delivery-collections/{$c2['id']}/bounce", ['reason' => 'Example: insufficient funds']);
    snap('F2', 'Admin', 'Mark bounced', $o2, $r);
    $o3 = placeOrder(); move('admin', $o3, 'APPROVED'); move('admin', $o3, 'PACKED'); $plan3 = dispatchPlan([$o3]); arrive($plan3);
    [$r] = driverDelivery($plan3, $o3, 'PARTIAL', ['DAL' => 10, 'BISC' => 2], ['method' => 'CASH', 'amount' => '2260.00'], 'CUSTOMER_REFUSED');
    snap('F3', 'Driver', 'Partial Delivery (2 Biscuits not accepted) but enters Rs 2,260 cash — more than is due', $o3, $r);
    [$r, $q] = driverDelivery($plan3, $o3, 'PARTIAL', ['DAL' => 10, 'BISC' => 2], ['method' => 'CASH', 'amount' => '1760.00'], 'CUSTOMER_REFUSED');
    snap('F3', 'Driver', 'Same delivery with the Rs 1,760 due now for the delivered goods, in cash', $o3, $r, ['note' => 'quote: collectible now ' . ($q['money']['collectibleNow'] ?? '?') . ', delivered value ' . ($q['money']['deliveredValueToDate'] ?? '?')]);
    $r = call('driver', 'POST', "/driver/vehicle-plans/$plan3/orders/$o3/delivery-quote", ['outcome' => 'FULL', 'items' => []]);
    snap('F3', 'Driver', 'Tries to deliver the 2 not-accepted Biscuits again on the same trip', $o3, $r);
};

$branches['G'] = function (): void { // Whole delivery cancelled at the door on the FIRST attempt — two ways out
    seed();
    $o = placeOrder(); move('admin', $o, 'APPROVED'); move('admin', $o, 'PACKED'); $plan = dispatchPlan([$o]); arrive($plan);
    [$r] = driverDelivery($plan, $o, 'CANCELLED', [], null, 'SHOP_CLOSED'); snap('G1', 'Driver', 'Cancel Delivery (shop closed) — the order itself is NOT cancelled', $o, $r);
    $r = completePlan($plan); snap('G1', 'Admin', 'Complete Plan', $o, $r);
    $its = items($o);
    $closeAll = ['reason' => 'Example: retailer no longer wants the goods', 'items' => [['orderItemId' => $its['DAL']['id'], 'closeQty' => '10'], ['orderItemId' => $its['BISC']['id'], 'closeQty' => '4']]];
    $r = call('admin', 'POST', "/orders/$o/delivery-reconciliation/close-remaining", $closeAll + ['idempotencyKey' => newKey()]); snap('G1', 'Admin', 'Close Remaining Quantity while the order is still Dispatched', $o, $r);
    $r = call('admin', 'POST', "/vehicle-plans/$plan/orders/$o/release-for-replan", ['reason' => 'Example', 'idempotencyKey' => newKey()]); snap('G1', 'Admin', 'Release Remaining for Re-planning while still Dispatched', $o, $r);
    $r = move('admin', $o, 'OUT_FOR_DELIVERY'); snap('G1', 'Admin', 'Way out 1: presses "Out for Delivery" on Order details', $o, $r);
    $r = call('admin', 'POST', "/orders/$o/delivery-reconciliation/close-remaining", $closeAll + ['idempotencyKey' => newKey()]); snap('G1', 'Admin', 'Close Remaining Quantity: everything', $o, $r);
    $r = call('admin', 'POST', "/orders/$o/credit-notes", ['reason' => 'Example: supply not made', 'idempotencyKey' => newKey(),
        'items' => [['orderItemId' => $its['DAL']['id'], 'quantity' => '10'], ['orderItemId' => $its['BISC']['id'], 'quantity' => '4']]]);
    snap('G1', 'Admin', 'Issue credit note for the whole order (full credit note)', $o, $r);
    $items = [];
    foreach (eventItems($o) as $ei) $items[] = ['deliveryEventItemId' => $ei['id'], 'returnQty' => (string) (float) $ei['rejected_qty'], 'disposition' => 'RESTOCK'];
    $r = call('admin', 'POST', "/orders/$o/delivery-reconciliation/returns", ['reason' => 'Example: all goods back in godown', 'idempotencyKey' => newKey(), 'items' => $items]);
    snap('G1', 'Admin', 'Receive Rejected Return: all goods, RESTOCK', $o, $r);
    // Way out 2 on a second, identical order: cancel the order before any return is recorded.
    $o2 = placeOrder(); move('admin', $o2, 'APPROVED'); move('admin', $o2, 'PACKED'); $plan2 = dispatchPlan([$o2]); arrive($plan2);
    [$r] = driverDelivery($plan2, $o2, 'CANCELLED', [], null, 'SHOP_CLOSED'); snap('G2', 'Driver', 'Cancel Delivery (shop closed)', $o2, $r);
    completePlan($plan2);
    $r = move('admin', $o2, 'CANCELLED', false, 'Example: retailer cancelled'); snap('G2', 'Admin', 'Way out 2: Cancel order (no return recorded yet)', $o2, $r,
        ['note' => 'invoice kept: ' . DB::scalar('SELECT invoice_number FROM invoices WHERE order_id = :o', ['o' => $o2])]);
    $items = [];
    foreach (eventItems($o2) as $ei) $items[] = ['deliveryEventItemId' => $ei['id'], 'returnQty' => (string) (float) $ei['rejected_qty'], 'disposition' => 'RESTOCK'];
    $r = call('admin', 'POST', "/orders/$o2/delivery-reconciliation/returns", ['reason' => 'Example', 'idempotencyKey' => newKey(), 'items' => $items]);
    snap('G2', 'Admin', 'Then also records Receive Rejected Return RESTOCK for the same goods', $o2, $r);
};

$branches['H'] = function (): void { // Duplicate submission and retry
    seed();
    $a = placeOrder(); $b = placeOrder();
    snap('H', 'Asha', 'Taps "Place order" twice (two identical submissions)', $b, [], ['note' => 'orders created: ' . DB::scalar('SELECT COUNT(*) FROM orders')]);
    move('admin', $a, 'APPROVED'); move('admin', $a, 'PACKED'); $plan = dispatchPlan([$a]); arrive($plan);
    $k = newKey();
    [$r1] = driverDelivery($plan, $a, 'FULL', [], ['method' => 'CASH', 'amount' => '2260.00'], null, $k);
    snap('H', 'Driver', 'Full Delivery with Rs 2,260 cash', $a, $r1);
    $its = items($a);
    $again = call('driver', 'POST', "/driver/vehicle-plans/$plan/orders/$a/complete-delivery", ['idempotencyKey' => $k, 'outcome' => 'FULL',
        'items' => [['orderItemId' => $its['BISC']['id'], 'acceptedQty' => '4', 'unacceptedQty' => '0'], ['orderItemId' => $its['DAL']['id'], 'acceptedQty' => '10', 'unacceptedQty' => '0']],
        'reviewedCollectibleAmount' => '2260.00', 'payment' => ['method' => 'CASH', 'amount' => '2260.00'], 'photoExceptionFlag' => true, 'photoExceptionReason' => 'Example: photo not taken in this test']);
    snap('H', 'Driver', 'Phone resends the same confirmation (same key)', $a, $again, ['note' => 'payments rows: ' . DB::scalar('SELECT COUNT(*) FROM payments WHERE order_id = :o', ['o' => $a])]);
};

$branches['I'] = function (): void { // Yesterday's order approved today; retailer reassignment; daily vs monthly ownership
    seed();
    $o = placeOrder();
    $y = (new DateTimeImmutable('today', new DateTimeZone('Asia/Kolkata')))->modify('-12 hours')->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    $sameMonth = (new DateTimeImmutable('now', new DateTimeZone('Asia/Kolkata')))->format('j') !== '1';
    DB::run('UPDATE orders SET order_date = :d, created_at = :c WHERE id = :id', ['d' => $y, 'c' => $y, 'id' => $o]);
    snap('I', 'Asha', 'Order placed yesterday at 12:00 IST (timestamp moved — fictional)', $o, [], ['note' => $sameMonth ? 'yesterday is in this month' : 'yesterday is LAST month']);
    $r = move('admin', $o, 'APPROVED'); snap('I', 'Admin', 'Approves it today', $o, $r);
    $t = placeOrder(); move('admin', $t, 'APPROVED'); snap('I', 'Asha', 'Places and gets approved a second order today', $t);
    $adm = placeOrder('admin'); move('admin', $adm, 'APPROVED'); snap('I', 'Admin', 'Admin places an order for Asha\'s shop and approves it', $adm);
    global $ids;
    $r = call('admin', 'PATCH', '/retailers/' . $ids['SHOP'], ['salesExecutiveId' => $ids['ravi.se']]);
    snap('I', 'Admin', 'Moves the shop to Ravi (retailer reassignment)', $t, $r, ['note' => 'order keeps executive: ' . DB::scalar('SELECT employee_code FROM sales_executives WHERE id = (SELECT sales_executive_id FROM orders WHERE id = :o)', ['o' => $t])]);
    $r = call('asha', 'POST', '/orders', ['retailerId' => $ids['SHOP'], 'items' => [['productId' => $ids['DAL'], 'quantity' => '1']]]);
    snap('I', 'Asha', 'Tries to order for the shop after it moved to Ravi', $t, $r);
};

$branches['J'] = function (): void { // Rate change on a pending order; price/GST master change after the invoice; CA export
    seed();
    global $ids;
    $o = placeOrder(); $its = items($o);
    $rq = call('asha', 'POST', "/orders/$o/rate-requests", ['orderItemId' => $its['DAL']['id'], 'requestedRate' => 110, 'reason' => 'Example: matching a competitor offer']);
    snap('J', 'Asha', 'Requests rate Rs 110 (was Rs 120) on the Dal line', $o, $rq);
    $r = move('admin', $o, 'APPROVED', false); snap('J', 'Admin', 'Tries to approve the order while the rate request is pending', $o, $r);
    $r = call('admin', 'PATCH', '/rate-requests/' . $rq['data']['request']['id'] . '/approve', []); snap('J', 'Admin', 'Approves the rate request', $o, $r);
    move('admin', $o, 'APPROVED'); move('admin', $o, 'PACKED'); move('admin', $o, 'DISPATCHED');
    snap('J', 'Admin', 'Approved, packed, dispatched (invoice raised)', $o);
    $r1 = call('admin', 'PATCH', '/products/' . $ids['DAL'], ['retailerPrice' => 130, 'mrp' => 130, 'distributorPrice' => 130, 'purchasePrice' => 100]);
    $r2 = call('admin', 'PATCH', '/masters/tax-rates/' . $ids['GST5'], ['rate' => 12]);
    snap('J', 'Admin', 'Changes Dal price to Rs 130 and GST 5% master to 12% AFTER the invoice', $o, $r1, ['note' => 'tax-rate edit: ' . ($r2['ok'] ? 'OK' : $r2['error']) . '; order line now: ' . json_encode(DB::selectOne('SELECT unit_price, tax_rate, line_total FROM order_items WHERE id = :i', ['i' => $its['DAL']['id']]))]);
    $o2 = placeOrder(); snap('J', 'Asha', 'A NEW order placed after the change', $o2, [], ['note' => 'new Dal line: ' . json_encode(DB::selectOne("SELECT unit_price, tax_rate, line_total FROM order_items WHERE order_id = :o AND product_id = :p", ['o' => $o2, 'p' => $ids['DAL']]))]);
    $today = (new DateTimeImmutable('now', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d');
    $pv = call('admin', 'GET', "/ca-export/sales/preview?from=$today&to=$today");
    snap('J', 'Admin', 'CA / Tally Export preview for today', $o, $pv, ['note' => json_encode(['invoices' => $pv['data']['summary'] ?? array_keys($pv['data'] ?? [])])]);
};

if (!empty($__SKIP_BRANCHES)) { return; }   // included as a library by doc_security_checks.php
foreach ($branches as $name => $fn) {
    try { $fn(); } catch (Throwable $e) { $out['branches'][$name][] = ['error' => $e->getMessage()]; echo "BRANCH $name ERROR: " . $e->getMessage() . "\n"; }
}
file_put_contents(__DIR__ . '/../evidence/scenarios.json', json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
echo "written evidence/scenarios.json\n";
