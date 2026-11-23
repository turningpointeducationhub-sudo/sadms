<?php declare(strict_types=1);
// LOCAL CHECK ONLY: P28a code (as after a code-only rollback) reading/writing a DB that holds P28b records.
$ids = json_decode(file_get_contents('/Users/hiteshkulkarni/Downloads/sfa-oms/.release-audit/work/P28b_trip_returns_receipts/preview_local/preview_ids.json'), true);
const B = 'http://127.0.0.1:8997/api/v1';
function http(string $m, string $p, ?string $t = null, ?array $body = null): array {
    $ch = curl_init(B . $p); $h = ['Content-Type: application/json']; if ($t) { $h[] = "Authorization: Bearer $t"; }
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $m, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $h, CURLOPT_TIMEOUT => 60]);
    if ($body !== null) { curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body)); }
    $raw = (string) curl_exec($ch);
    return ['s' => (int) curl_getinfo($ch, CURLINFO_HTTP_CODE), 'b' => json_decode($raw, true), 'raw' => $raw];
}
$db = new PDO('mysql:host=127.0.0.1;port=3325;dbname=sadms_p28b_rbcheck', 'root', '');
$stock = fn () => $db->query("SELECT GROUP_CONCAT(CONCAT(sku,'=',stock_qty) ORDER BY sku) FROM products")->fetchColumn();
$t = http('POST', '/auth/login', null, ['identifier' => $ids['admin'], 'password' => $ids['password']])['b']['data']['accessToken'];
$trip = http('GET', "/vehicle-plans/{$ids['plan']}/stock-reconciliation", $t);
echo "trip view: {$trip['s']}\n";
foreach ($trip['b']['data']['products'] ?? [] as $p) {
    printf("  %-22s planned %s delivered %s notAcc %s notAttempted %s restocked %s writtenOff %s pending %s\n", $p['productName'], $p['plannedQty'], $p['deliveredQty'], $p['notAcceptedQty'], $p['notAttemptedQty'], $p['restockedQty'], $p['writtenOffQty'], $p['pendingReturnQty']);
}
echo 'trip returns listed: ' . count($trip['b']['data']['returns'] ?? []) . "\n";
$x = http('GET', "/vehicle-plans/{$ids['plan']}/stock-reconciliation/report.xlsx", $t); echo "excel: {$x['s']}\n";
foreach (['orderBeta' => 'Beta', 'orderGamma' => 'Gamma'] as $k => $n) {
    $r = http('GET', "/orders/{$ids[$k]}/delivery-reconciliation", $t);
    echo "order $n reconciliation: {$r['s']}";
    $d = $r['b']['data'] ?? [];
    foreach ($d['items'] ?? [] as $i) { echo " | " . ($i['productName'] ?? '?') . ' pendingReturn=' . ($i['pendingReturnQty'] ?? '?'); }
    echo ' | history rows ' . count($d['returnHistory'] ?? []) . "\n";
}
// Over-receipt probe: Beta sugar has 1 KG still pending under P28b (5 - 3 restocked - 1 damaged). Try to receive 2.
$ei = $db->query("SELECT dei.id FROM delivery_event_items dei JOIN delivery_events de ON de.id = dei.delivery_event_id JOIN order_items oi ON oi.id = dei.order_item_id JOIN products p ON p.id = oi.product_id WHERE de.order_id = '{$ids['orderBeta']}' AND p.sku = 'F-SUGAR'")->fetchColumn();
$before = $stock();
$r = http('POST', "/orders/{$ids['orderBeta']}/delivery-reconciliation/returns", $t, ['reason' => 'rb check', 'idempotencyKey' => bin2hex(random_bytes(16)),
    'items' => [['deliveryEventItemId' => $ei, 'returnQty' => '2', 'disposition' => 'RESTOCK']]]);
echo "receive 2 KG sugar (only 1 left): {$r['s']} " . substr($r['raw'], 0, 160) . "\n";
$r = http('POST', "/orders/{$ids['orderBeta']}/delivery-reconciliation/returns", $t, ['reason' => 'rb check', 'idempotencyKey' => bin2hex(random_bytes(16)),
    'items' => [['deliveryEventItemId' => $ei, 'returnQty' => '1', 'disposition' => 'RESTOCK']]]);
echo "receive 1 KG sugar: {$r['s']} " . substr($r['raw'], 0, 100) . "\n";
echo "stock before $before\nstock after  " . $stock() . "\n";
// Cancel Gamma (never attempted, received under P28b): P26 guard should still refuse (it has return records).
$before = $stock();
$r = http('POST', "/orders/{$ids['orderGamma']}/status", $t, ['status' => 'CANCELLED', 'remarks' => 'rb check']);
echo "cancel Gamma: {$r['s']} " . substr($r['raw'], 0, 220) . "\nstock " . ($stock() === $before ? 'unchanged' : 'CHANGED ' . $stock()) . "\n";
