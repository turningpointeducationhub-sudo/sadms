<?php declare(strict_types=1);
// LOCAL CHECK ONLY (fictional data): direct API status requests the screen no longer offers.
const B = 'http://127.0.0.1:8998/api/v1';
function http(string $m, string $p, ?string $t = null, ?array $body = null): array {
    $ch = curl_init(B . $p); $h = ['Content-Type: application/json']; if ($t) { $h[] = "Authorization: Bearer $t"; }
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $m, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $h, CURLOPT_TIMEOUT => 60]);
    if ($body !== null) { curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body)); }
    $raw = (string) curl_exec($ch); return ['s' => (int) curl_getinfo($ch, CURLINFO_HTTP_CODE), 'b' => json_decode($raw, true)];
}
$db = new PDO('mysql:host=127.0.0.1;port=3325;dbname=sadms_p28b_rbcheck', 'root', '');
$q = fn ($s, $p = []) => (function () use ($db, $s, $p) { $x = $db->prepare($s); $x->execute($p); return $x->fetchColumn(); })();
$fp = fn () => md5(implode('|', [$q('SELECT GROUP_CONCAT(CONCAT(id,status,COALESCE(delivered_at,"")) ORDER BY id) FROM orders'), $q('SELECT COUNT(*) FROM order_status_history'),
    $q('SELECT COUNT(*) FROM stock_movements'), $q('SELECT GROUP_CONCAT(stock_qty ORDER BY id) FROM products'), $q('SELECT GROUP_CONCAT(outstanding_amount ORDER BY id) FROM retailers'),
    $q('SELECT COALESCE(GROUP_CONCAT(achieved_value ORDER BY id), "") FROM targets'), $q('SELECT COUNT(*) FROM audit_logs')]));
$t = http('POST', '/auth/login', null, ['identifier' => 'admin@demo.test', 'password' => 'Preview-Pass-1'])['b']['data']['accessToken'];
$o = fn ($shop) => $q('SELECT o.id FROM orders o JOIN retailers r ON r.id = o.retailer_id WHERE r.shop_name = :s', ['s' => "Shop $shop"]);
foreach ([['Gamma', 'OUT_FOR_DELIVERY', 'received back (expected return), trip completed'], ['Zeta', 'DELIVERED', 'closed after receipt'],
          ['Eta', 'DELIVERED', 'released for re-planning, waiting for the next trip'], ['Epsilon', 'OUT_FOR_DELIVERY', 'pre-go-live trip, never attempted']] as [$shop, $to, $what]) {
    $id = $o($shop); $st = $q('SELECT status FROM orders WHERE id = :i', ['i' => $id]); $before = $fp();
    $outBefore = $q('SELECT outstanding_amount FROM retailers WHERE shop_name = :s', ['s' => "Shop $shop"]);
    $r = http('POST', "/orders/$id/status", $t, ['status' => $to, 'remarks' => 'direct API request (old tab)']);
    printf("%-8s %-17s -> %-16s HTTP %d  %s | records %s | retailer outstanding %s -> %s\n", $shop, "($st)", $to, $r['s'],
        substr((string) ($r['b']['error']['message'] ?? 'accepted'), 0, 70), $before === $fp() ? 'unchanged' : 'CHANGED', $outBefore,
        $q('SELECT outstanding_amount FROM retailers WHERE shop_name = :s', ['s' => "Shop $shop"]));
}
