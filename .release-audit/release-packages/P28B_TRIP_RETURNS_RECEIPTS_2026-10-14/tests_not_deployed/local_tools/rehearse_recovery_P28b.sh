#!/usr/bin/env bash
# P28b RECOVERY DRILL — simulated server only (sadms-php82-pdf:p22final sharing sadms-p28b-db's network; database
# sadms_p28b_drill = copy of the fictional P28b preview database, which holds real P28b records: expected returns,
# trip receipts, damaged-held goods, a pre-go-live trip). Never run on a real server.
#   /pkg = P28b package, /pkga = P28a package, /tree = P28b api-php (src + public_html/index.php), /prodvendor = vendor
# Proves: in recovery mode the P28b code keeps every record visible and correctly labelled, the cancellation guard and
# the duplicate-receipt protections hold, nothing already recorded changes; the rollback tools refuse; resume works.
set -u
export HOME=/home/sim APP_ROOT=/home/sim/domains/sadms.shop SIM_SKIP_SSL=1
mkdir -p "$APP_ROOT/public_html"
cp -a /tree/src "$APP_ROOT/src"; cp -a /prodvendor "$APP_ROOT/vendor"; cp -p /tree/public_html/index.php "$APP_ROOT/public_html/index.php"
printf 'APP_ENV=production\nDB_HOST=127.0.0.1\nDB_PORT=3306\nDB_NAME=sadms_p28b_drill\nDB_USER=root\nDB_PASS=\nJWT_SECRET=local-preview-only-p28b-000000000000000\n' > "$APP_ROOT/.env"
cp -a /pkg /home/sim/P28B; cp -a /pkga /home/sim/P28A; cd /home/sim/P28B
step() { echo; echo "===== $*"; }
(cd "$APP_ROOT/public_html" && PHP_CLI_SERVER_WORKERS=2 exec php -S 127.0.0.1:8300 index.php >/dev/null 2>&1) & API=$!; sleep 1
trap 'kill $API 2>/dev/null' EXIT
api() { php /tmp/drill.php "$@"; }
cat > /tmp/drill.php <<'PHP'
<?php
// One drill action against the API (fictional data). Prints one line per fact.
$base = 'http://127.0.0.1:8300/api/v1';
$db = new PDO('mysql:host=127.0.0.1;port=3306;dbname=sadms_p28b_drill', 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$q = fn (string $sql, array $p = []) => (function () use ($db, $sql, $p) { $s = $db->prepare($sql); $s->execute($p); return $s->fetchColumn(); })();
$http = function (string $m, string $path, ?string $tok = null, ?array $body = null) use ($base): array {
    $ch = curl_init($base . $path); $h = ['Content-Type: application/json']; if ($tok) { $h[] = "Authorization: Bearer $tok"; }
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $m, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $h, CURLOPT_TIMEOUT => 60]);
    if ($body !== null) { curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body)); }
    $raw = (string) curl_exec($ch); return ['s' => (int) curl_getinfo($ch, CURLINFO_HTTP_CODE), 'b' => json_decode($raw, true)];
};
$tok = $http('POST', '/auth/login', null, ['identifier' => 'admin@demo.test', 'password' => 'Preview-Pass-1'])['b']['data']['accessToken'];
$plan = $q("SELECT id FROM vehicle_plans WHERE trip_returns_recorded_at IS NOT NULL LIMIT 1");
$order = fn (string $shop) => $q('SELECT o.id FROM orders o JOIN retailers r ON r.id = o.retailer_id WHERE r.shop_name = :s', ['s' => "Shop $shop"]);
$fp = fn () => implode(' ', [
    'returns=' . $q('SELECT COUNT(*) FROM delivery_rejection_returns'), 'movements=' . $q('SELECT COUNT(*) FROM stock_movements'),
    'stock=' . $q("SELECT GROUP_CONCAT(CONCAT(sku, ':', stock_qty) ORDER BY sku) FROM products"),
    'expectations=' . $q('SELECT COUNT(*) FROM trip_return_expectations'), 'history=' . $q('SELECT COUNT(*) FROM order_status_history')]);
$riceLine = $q("SELECT dei.id FROM delivery_event_items dei JOIN delivery_events de ON de.id = dei.delivery_event_id JOIN order_items oi ON oi.id = dei.order_item_id
                JOIN products p ON p.id = oi.product_id WHERE de.order_id = :o AND p.sku = 'F-RICE' AND dei.rejected_qty > 0", ['o' => $order('Alpha')]);
$key = 'drill-receipt-key-0001';
$receipt = fn (string $k) => $http('POST', "/vehicle-plans/$plan/stock-reconciliation/receipts", $tok, ['idempotencyKey' => $k, 'receivingGodownId' => $q('SELECT id FROM godowns LIMIT 1'),
    'note' => 'Drill: 1 KG counted', 'lines' => [['sourceType' => 'ATTEMPT_LINE', 'sourceId' => $riceLine, 'saleableQty' => '1', 'damagedQty' => '0']]]);
switch ($argv[1]) {
    case 'fingerprint': echo 'state: ' . $fp() . "\n"; break;
    case 'writes':
        $r1 = $receipt('drill-' . bin2hex(random_bytes(6)));
        $r2 = $http('POST', '/orders/' . $order('Alpha') . '/delivery-reconciliation/returns', $tok, ['reason' => 'Drill', 'idempotencyKey' => 'drill-' . bin2hex(random_bytes(6)),
            'items' => [['deliveryEventItemId' => $riceLine, 'returnQty' => '1', 'disposition' => 'RESTOCK']]]);
        echo "trip receipt: {$r1['s']} | order-level receipt: {$r2['s']} | " . substr((string) ($r1['b']['error']['message'] ?? 'recorded'), 0, 90) . "\n"; break;
    case 'reads':
        $t = $http('GET', "/vehicle-plans/$plan/stock-reconciliation", $tok); $d = $t['b']['data'];
        $dam = count(array_filter($d['returns'], fn ($x) => $x['disposition'] === 'DAMAGED_RECEIVED'));
        $exp = array_sum(array_map(fn ($p) => (float) ($p['expectedNotAttemptedQty'] ?? 0), $d['products']));
        printf("trip view: %d, receiptsAllowed=%s, pause message=%s, damaged-held records shown=%d, expected-back recorded total=%s, returns listed=%d\n",
            $t['s'], var_export($d['receiptsAllowed'], true), $d['receiptsPausedMessage'] ? 'yes' : 'no', $dam, $exp, count($d['returns']));
        foreach (['Gamma', 'Beta'] as $shop) {
            $r = $http('GET', '/orders/' . $order($shop) . '/delivery-reconciliation', $tok); $rd = $r['b']['data'];
            printf("order %s card: %d, expected returns=%d, history rows=%d (damaged labelled DAMAGED_RECEIVED: %d), pause message=%s\n", $shop, $r['s'], count($rd['expectedReturns'] ?? []),
                count($rd['returnHistory']), count(array_filter($rd['returnHistory'], fn ($x) => $x['disposition'] === 'DAMAGED_RECEIVED')), $rd['receiptsPausedMessage'] ? 'yes' : 'no');
        }
        echo 'excel: ' . $http('GET', "/vehicle-plans/$plan/stock-reconciliation/report.xlsx", $tok)['s'] . "\n"; break;
    case 'guard':
        $g = $http('POST', '/orders/' . $order('Gamma') . '/status', $tok, ['status' => 'CANCELLED', 'remarks' => 'Drill: try to cancel', 'physicalReturnConfirmed' => true]);
        echo "cancel Gamma (P28b trip, client sends the confirmation): {$g['s']} " . substr((string) ($g['b']['error']['message'] ?? ''), 0, 80) . "\n"; break;
    case 'release':
        $r = $http('POST', "/vehicle-plans/$plan/orders/" . $order('Gamma') . '/release-for-replan', $tok, ['reason' => 'Drill', 'idempotencyKey' => 'drill-' . bin2hex(random_bytes(6))]);
        echo "release Gamma (known by its expected return): {$r['s']} " . substr((string) ($r['b']['error']['message'] ?? 'released'), 0, 80) . "\n"; break;
    case 'legacy':
        $o = $order('Epsilon');
        $show = $http('GET', "/orders/$o", $tok)['b']['data'];
        $g = $show['cancellation'];
        echo $g === null ? "Epsilon: status {$show['status']}, no cancellation offered\n" : "Epsilon guard: {$g['mode']} — " . substr($g['message'], 0, 110) . "\n";
        if (($argv[2] ?? '') === 'cancel') {
            $r = $http('POST', "/orders/$o/status", $tok, ['status' => 'CANCELLED', 'remarks' => 'Drill: shop closed; counted 3 KG at Main Godown', 'physicalReturnConfirmed' => true]);
            echo "cancel Epsilon: {$r['s']} " . substr((string) ($r['b']['error']['message'] ?? 'cancelled'), 0, 90) . "\n";
            echo 'audit entries: ' . $q("SELECT COUNT(*) FROM audit_logs WHERE entity_id = :o AND action = 'order_cancelled_legacy_physical_return_confirmed'", ['o' => $o])
                . ', RETURN movements for the order: ' . $q("SELECT COUNT(*) FROM stock_movements WHERE order_id = :o AND type = 'RETURN'", ['o' => $o]) . "\n";
        }
        break;
    case 'resume-receipt':
        $a = $receipt($key); $b = $receipt($key);
        echo "receipt after resume: {$a['s']}, same key again: {$b['s']} (replay), RICE stock " . $q("SELECT stock_qty FROM products WHERE sku = 'F-RICE'") . "\n"; break;
}
PHP
step "starting state (fictional preview data with P28b records)"; api fingerprint; bash tools/7_reconciliation_mode.sh status
step "1 pause receipts"; bash tools/7_reconciliation_mode.sh pause-receipts "drill: receipts look wrong, checking" | head -1
api writes; api fingerprint
step "2 reads while paused"; api reads
step "3 cancellation guard while paused"; api guard; api fingerprint
step "4 pause all (also Complete Plan, Close/Release by expected return, legacy cancellation)"
bash tools/7_reconciliation_mode.sh legacy-exception enable "drill: owner approval reference (fictional)" | head -1
bash tools/7_reconciliation_mode.sh pause-all "drill: before deciding on a rollback" | head -1
api release; api legacy cancel; api fingerprint
step "5 rollback tools refuse while P28b records exist"
bash tools/9_rollback.sh /nonexistent; echo "P28b 9_rollback exit $?"
(cd /home/sim/P28A && bash tools/9_rollback.sh /nonexistent); echo "P28a 9_rollback exit $?"
bash tools/9b_rollback_m12.sh; echo "P28b 9b_rollback_m12 exit $?"
api fingerprint
step "6 resume and fix forward: the refused receipt records once, a retry replays"
bash tools/7_reconciliation_mode.sh resume "drill: fix deployed, resuming" | head -1
api resume-receipt; api fingerprint
step "7 legacy exception (enabled for the drill only): counted confirmation + reason, audited, stock once"
api legacy cancel; api legacy cancel
bash tools/7_reconciliation_mode.sh legacy-exception disable "drill: back to the default" | head -1
step "8 control log"; bash tools/7_reconciliation_mode.sh status
echo; echo "DRILL COMPLETE"
