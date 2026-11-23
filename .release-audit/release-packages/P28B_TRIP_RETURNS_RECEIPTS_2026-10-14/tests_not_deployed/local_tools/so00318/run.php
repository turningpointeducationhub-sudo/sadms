<?php declare(strict_types=1);
// LOCAL ONLY, fictional data: rehearse the candidate corrections for a never-attempted order on a completed pre-P28b trip
// (stand-in for SO/2026-27/00318) with the code production runs today. Usage: php run.php <port> <db> cancel|close
[$_, $port, $dbName, $mode] = $argv;
$B = "http://127.0.0.1:$port/api/v1";
$http = function (string $m, string $p, ?string $t = null, ?array $body = null) use ($B): array {
    $ch = curl_init($B . $p); $h = ['Content-Type: application/json']; if ($t) { $h[] = "Authorization: Bearer $t"; }
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $m, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $h, CURLOPT_TIMEOUT => 60]);
    if ($body !== null) { curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body)); }
    $raw = (string) curl_exec($ch); return ['s' => (int) curl_getinfo($ch, CURLINFO_HTTP_CODE), 'b' => json_decode($raw, true), 'raw' => $raw];
};
$db = new PDO("mysql:host=127.0.0.1;port=3324;dbname=$dbName", 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$q = fn ($s, $p = []) => (function () use ($db, $s, $p) { $x = $db->prepare($s); $x->execute($p); return $x->fetchAll(PDO::FETCH_ASSOC); })();
$one = function (string $s, array $p = []) use ($db) { $x = $db->prepare($s); $x->execute($p); $v = $x->fetchColumn(); return $v === false ? null : $v; };
$t = $http('POST', '/auth/login', null, ['identifier' => 'admin@demo.test', 'password' => 'Preview-Pass-1'])['b']['data']['accessToken'];
$num = 'SO/2026-27/00003';
$oid = $one('SELECT id FROM orders WHERE order_number = :n', ['n' => $num]); $rid = $one('SELECT retailer_id FROM orders WHERE id = :o', ['o' => $oid]);
$inv = $q('SELECT id, invoice_number, total_amount FROM invoices WHERE order_id = :o', ['o' => $oid])[0];
$today = (new DateTimeImmutable($inv_date = (string) $one('SELECT invoice_date FROM invoices WHERE id = :i', ['i' => $inv['id']]), new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('Asia/Kolkata'))->format('Y-m-d'); // the invoice's India business date
$state = function (string $label) use ($q, $one, $oid, $rid, $inv, $http, $t, $today): void {
    $pay = $http('GET', "/orders/$oid/payments", $t)['b']['data'] ?? [];
    $prev = $http('GET', "/ca-export/sales/preview?from=$today&to=$today", $t)['b']['data'] ?? [];
    $inc = in_array($inv['invoice_number'], array_column(array_column($prev['invoices'] ?? $prev['included'] ?? [], null), 'invoiceNumber'), true) || str_contains(json_encode($prev['included'] ?? $prev['invoices'] ?? []), $inv['invoice_number']);
    $exc = str_contains(json_encode($prev['excluded'] ?? []), $inv['invoice_number']);
    printf("%-7s status %-17s | stock %s | order movements %s | invoice %s ₹%s (rows %d) | payment summary: total %s received %s balance %s %s | retailer outstanding %s | credit notes %s | closures %s | CA preview: %s\n",
        $label, $one('SELECT status FROM orders WHERE id = :o', ['o' => $oid]),
        implode(', ', array_map(fn ($r) => "{$r['sku']} {$r['stock_qty']}", $q("SELECT sku, stock_qty FROM products WHERE id IN (SELECT product_id FROM order_items WHERE order_id = :o) ORDER BY sku", ['o' => $oid]))),
        implode(', ', array_map(fn ($r) => "{$r['type']} {$r['quantity']}", $q('SELECT type, quantity FROM stock_movements WHERE order_id = :o ORDER BY created_at, type', ['o' => $oid]))),
        $inv['invoice_number'], $inv['total_amount'], $one('SELECT COUNT(*) FROM invoices WHERE order_id = :o', ['o' => $oid]),
        $pay['orderTotal'] ?? '?', $pay['received'] ?? '?', $pay['balance'] ?? '?', $pay['paymentStatus'] ?? '',
        $one('SELECT outstanding_amount FROM retailers WHERE id = :r', ['r' => $rid]),
        implode(', ', array_map(fn ($r) => "{$r['credit_note_number']} {$r['status']} ₹{$r['total_amount']}", $q('SELECT credit_note_number, status, total_amount FROM credit_notes WHERE order_id = :o', ['o' => $oid]))) ?: 'none',
        $one('SELECT COALESCE(SUM(qty), 0) FROM partial_delivery_closures WHERE order_id = :o AND reversed_at IS NULL', ['o' => $oid]),
        $inc ? 'INCLUDED' : ($exc ? 'EXCLUDED (listed as cancelled)' : 'not listed'));
};
// an existing CA batch that already contains the invoice (stands for batch 6)
$g = $http('POST', '/ca-export/sales/batches', $t, ['from' => $today, 'to' => $today, 'excludeBlocked' => true, 'acknowledgeOverlap' => true]);
echo "setup: CA batch generated for $today: HTTP {$g['s']} " . substr((string) ($g['b']['error']['message'] ?? ''), 0, 90) . "; batch has {$inv['invoice_number']}: " . ($one('SELECT COUNT(*) FROM ca_export_batch_invoices WHERE invoice_id = :i', ['i' => $inv['id']]) ? 'yes' : 'no') . "\n";
$state('BEFORE');
$hist0 = (int) $one('SELECT COUNT(*) FROM order_status_history WHERE order_id = :o', ['o' => $oid]);
if ($mode === 'cancel') {
    $r = $http('POST', "/orders/$oid/status", $t, ['status' => 'CANCELLED', 'remarks' => 'Test order — fictional rehearsal of the correction']);
    echo "Cancel (office, existing action): HTTP {$r['s']}\n";
    $state('AFTER');
    $r2 = $http('POST', "/orders/$oid/status", $t, ['status' => 'CANCELLED', 'remarks' => 'second try']);
    echo "second Cancel: HTTP {$r2['s']} — " . substr((string) ($r2['b']['error']['message'] ?? ''), 0, 80) . "\n";
    $items = array_map(fn ($r) => ['orderItemId' => $r['id'], 'quantity' => $r['quantity']], $q('SELECT id, quantity FROM order_items WHERE order_id = :o', ['o' => $oid]));
    $cn = $http('POST', "/orders/$oid/credit-notes", $t, ['reason' => 'test order', 'idempotencyKey' => 'corr-cn-after-cancel', 'items' => $items]);
    echo "credit note after Cancel: HTTP {$cn['s']} — " . substr((string) ($cn['b']['error']['message'] ?? 'issued'), 0, 110) . "\n";
    $pm = $http('POST', "/orders/$oid/payments", $t, ['amount' => 1, 'method' => 'CASH', 'idempotencyKey' => 'corr-pay-after-cancel']);
    echo "payment after Cancel: HTTP {$pm['s']} — " . substr((string) ($pm['b']['error']['message'] ?? 'recorded'), 0, 110) . "\n";
    $num = (string) $one('SELECT order_number FROM orders WHERE id = :o', ['o' => $oid]);
    foreach (['default (active statuses)' => '', 'payment status = Unpaid' => '&paymentStatus=UNPAID', 'status = Cancelled (explicit)' => '&status=CANCELLED'] as $lbl => $qs) {
        $rep = $http('GET', "/reports/payment-summary?from=2026-10-01&to=2026-10-31$qs", $t);
        echo "payment report, $lbl: HTTP {$rep['s']}, order listed: " . (str_contains($rep['raw'], $num) ? 'YES' : 'no') . "\n";
    }
    echo 'cached orders.payment_status after Cancel: ' . $one('SELECT payment_status FROM orders WHERE id = :o', ['o' => $oid]) . "\n";
} else {
    $r = $http('POST', "/orders/$oid/status", $t, ['status' => 'OUT_FOR_DELIVERY', 'remarks' => 'Test order — fictional rehearsal']);
    echo "Out for Delivery (manual, needed by production code before closing): HTTP {$r['s']}\n";
    $items = array_map(fn ($r) => ['orderItemId' => $r['id'], 'closeQty' => $r['quantity']], $q('SELECT id, quantity FROM order_items WHERE order_id = :o', ['o' => $oid]));
    $key = 'corr-close-0001';
    $r = $http('POST', "/orders/$oid/delivery-reconciliation/close-remaining", $t, ['reason' => 'Test order — fictional rehearsal', 'idempotencyKey' => $key, 'items' => $items]);
    echo "Close Remaining Quantity (all lines): HTTP {$r['s']}\n";
    $ck = 'corr-cn-0001';
    $cn = $http('POST', "/orders/$oid/credit-notes", $t, ['reason' => 'Test order — fictional rehearsal', 'idempotencyKey' => $ck,
        'items' => array_map(fn ($r) => ['orderItemId' => $r['orderItemId'], 'quantity' => $r['closeQty']], $items)]);
    echo "Issue credit note (closed quantity): HTTP {$cn['s']} " . substr((string) ($cn['b']['error']['message'] ?? ''), 0, 120) . "\n";
    $state('AFTER');
    echo 'retry close with the same key: HTTP ' . $http('POST', "/orders/$oid/delivery-reconciliation/close-remaining", $t, ['reason' => 'Test order — fictional rehearsal', 'idempotencyKey' => $key, 'items' => $items])['s']
        . ' | new close request: HTTP ' . $http('POST', "/orders/$oid/delivery-reconciliation/close-remaining", $t, ['reason' => 'again', 'idempotencyKey' => 'corr-close-0002', 'items' => $items])['s']
        . ' | second credit note: HTTP ' . $http('POST', "/orders/$oid/credit-notes", $t, ['reason' => 'again', 'idempotencyKey' => 'corr-cn-0002', 'items' => array_map(fn ($r) => ['orderItemId' => $r['orderItemId'], 'quantity' => $r['closeQty']], $items)])['s'] . "\n";
    $state('RETRIES');
}
echo 'status history rows added: ' . ((int) $one('SELECT COUNT(*) FROM order_status_history WHERE order_id = :o', ['o' => $oid]) - $hist0) . ', nothing deleted: invoice rows ' . $one('SELECT COUNT(*) FROM invoices WHERE order_id = :o', ['o' => $oid]) . "\n";
