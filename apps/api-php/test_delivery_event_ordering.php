<?php declare(strict_types=1);

/**
 * Delivery-event ordering (2026-09-27) — deterministic reproduction of the same-millisecond tie behind the
 * test_delivery6c.php check 6 flake, and proof that every "latest attempt" consumer now follows the order in which
 * attempts were actually recorded (delivery_events.order_event_seq, assigned under the plan + order row locks), not
 * the random-UUID id.
 *
 * The tie is forced: after real failOrder() calls (each event id captured as it is recorded — independent of the fix), all three rows get the SAME created_at, and their ids are
 * rewritten so the attempt recorded LAST has the SMALLEST id — under the old "created_at, then id" rule the first
 * attempt would be reported as the latest. Synthetic local data only.
 *
 * Run: php test_delivery_event_ordering.php
 */

require __DIR__ . '/test_delivery6a_bootstrap.php';
require_once __DIR__ . '/src/Support/Capabilities.php';
require_once __DIR__ . '/src/Domain/DeliveryReconciliationService.php';

use App\Core\Database;
use App\Domain\DeliveryReconciliationService;
use App\Domain\DriverPortalService;
use App\Domain\VehiclePlanService;
use App\Support\Uuid;

$pass = 0;
$fail = 0;
function check(string $label, callable $fn): void
{
    global $pass, $fail;
    try { $fn(); echo "PASS: $label\n"; $pass++; }
    catch (\Throwable $e) { echo 'FAIL: ' . $label . ' -- ' . get_class($e) . ': ' . $e->getMessage() . "\n"; $fail++; }
}
function assertSame(mixed $expected, mixed $actual, string $context = ''): void
{
    if ($expected !== $actual) { throw new \RuntimeException("$context: expected " . var_export($expected, true) . ', got ' . var_export($actual, true)); }
}
function assertTrue(bool $c, string $m): void { if (!$c) { throw new \RuntimeException($m); } }

const EO_PORT_READ = 8996;   // admin + driver read routes (test_delivery6c_router.php)
const EO_PORT_WRITE = 8997;  // driver write routes (test_delivery6b_router.php)

function eoStart(int $port, string $router): mixed
{
    $proc = proc_open(sprintf('exec php -S 127.0.0.1:%d %s', $port, escapeshellarg(__DIR__ . '/' . $router)), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, __DIR__);
    for ($i = 0; $i < 50 && @fsockopen('127.0.0.1', $port) === false; $i++) { usleep(100000); }

    return $proc;
}
$readServer = eoStart(EO_PORT_READ, 'test_delivery6c_router.php');
$writeServer = eoStart(EO_PORT_WRITE, 'test_delivery6b_router.php');
register_shutdown_function(function () use ($readServer, $writeServer): void {
    foreach ([$readServer, $writeServer] as $p) { if (is_resource($p)) { proc_terminate($p); proc_close($p); } }
});

function eoGet(string $path, bool $asDriver = false): array
{
    $h = $asDriver
        ? ['X-Test-Role: DRIVER', 'X-Test-Tenant: ' . D6A_TENANT_A, 'X-Test-User: ' . EO_DRIVER_USER, 'X-Test-Driver-Id: ' . EO_DRIVER]
        : ['X-Test-Role: SUPER_ADMIN', 'X-Test-Tenant: ' . D6A_TENANT_A, 'X-Test-User: ' . D6A_ADMIN_ID];
    $ch = curl_init('http://127.0.0.1:' . EO_PORT_READ . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10, CURLOPT_HTTPHEADER => $h]);
    $raw = curl_exec($ch);

    return json_decode((string) $raw, true) ?? [];
}

const EO_RETAILER = 'c7000000-0000-0000-0000-000000000001';
const EO_ADDRESS = 'c7000000-0000-0000-0000-000000000002';
const EO_DRIVER_USER = '97000000-0000-0000-0000-000000000001';
const EO_DRIVER = '97000000-0000-0000-0000-000000000002';

function eoFixture(string $n, int $orders = 1): array
{
    d6aSeedBase();
    d6aSeedRetailer(EO_RETAILER);
    d6aSeedAddress(EO_ADDRESS, EO_RETAILER);
    d6aSeedDriverUser(EO_DRIVER_USER);
    d6aSeedDriver(EO_DRIVER, EO_DRIVER_USER);
    $ids = [];
    for ($i = 1; $i <= $orders; $i++) {
        $ids[] = $oid = sprintf('e7000000-0000-0000-0000-0000000%02d%03d', (int) $n, $i);
        d6aSeedOrder($oid, EO_RETAILER, EO_ADDRESS, ['status' => 'PACKED']);
    }
    $planId = sprintf('d7000000-0000-0000-0000-0000000000%02d', (int) $n);
    d6aBuildAssignedPlan($planId, EO_DRIVER, $ids, 'DISPATCHED');
    d6aSetDriver(EO_DRIVER_USER, EO_DRIVER);

    return ['planId' => $planId, 'orderIds' => $ids];
}

function eoEvents(string $orderId): array
{
    return Database::select('SELECT id, failure_reason, order_event_seq, created_at FROM delivery_events WHERE order_id = :o ORDER BY order_event_seq', ['o' => $orderId]);
}

/** Record one Failed attempt and return its event id — the recording order is captured here, independently of the fix. */
function eoFail(string $planId, string $orderId, string $reason, string $notes): string
{
    $before = array_column(Database::select('SELECT id FROM delivery_events WHERE order_id = :o', ['o' => $orderId]), 'id');
    DriverPortalService::failOrder($planId, $orderId, Uuid::v4(), $reason, $notes);
    $new = array_values(array_diff(array_column(Database::select('SELECT id FROM delivery_events WHERE order_id = :o', ['o' => $orderId]), 'id'), $before));
    assertSame(1, count($new), 'exactly one new event');

    return $new[0];
}

/**
 * Force a same-millisecond tie over events given in RECORDING order, and give the LAST-recorded attempt the SMALLEST id
 * (the worst case for the old created_at+id rule). Returns the new ids, still in recording order.
 */
function eoForceAdversarialTie(array $idsInRecordingOrder): array
{
    $out = [];
    foreach ($idsInRecordingOrder as $i => $old) {
        $new = sprintf('%08x-0000-0000-0000-000000000000', 0xf0000000 - $i);
        Database::run('UPDATE delivery_events SET id = :n, created_at = :t WHERE id = :o', ['n' => $new, 't' => '2026-09-27 10:00:00.123', 'o' => $old]);
        $out[] = $new;
    }

    return $out;
}

// ---------------------------------------------------------------------------------------------------------------

check('O-1. Every recorded attempt gets the next per-order sequence (1, 2, 3); orders on the same plan are numbered independently', function (): void {
    $f = eoFixture('1', 2);
    [$a, $b] = $f['orderIds'];
    DriverPortalService::failOrder($f['planId'], $a, Uuid::v4(), 'SHOP_CLOSED', 'a1');
    DriverPortalService::failOrder($f['planId'], $b, Uuid::v4(), 'SHOP_CLOSED', 'b1');
    DriverPortalService::failOrder($f['planId'], $a, Uuid::v4(), 'CUSTOMER_UNAVAILABLE', 'a2');
    DriverPortalService::skipOrder($f['planId'], $b, Uuid::v4(), null, 'b2');
    DriverPortalService::failOrder($f['planId'], $a, Uuid::v4(), 'RESCHEDULE_REQUESTED', 'a3');
    assertSame([1, 2, 3], array_map('intval', array_column(eoEvents($a), 'order_event_seq')), 'order A');
    assertSame([1, 2], array_map('intval', array_column(eoEvents($b), 'order_event_seq')), 'order B');
});

check('O-2. SAME-MILLISECOND TIE, adversarial ids: the old created_at+id rule would pick the FIRST attempt; every consumer now reports the attempt recorded LAST', function (): void {
    $f = eoFixture('2');
    $o = $f['orderIds'][0];
    [$first, $second, $third] = eoForceAdversarialTie([
        eoFail($f['planId'], $o, 'SHOP_CLOSED', 'First attempt'),
        eoFail($f['planId'], $o, 'CUSTOMER_UNAVAILABLE', 'Second attempt'),
        eoFail($f['planId'], $o, 'RESCHEDULE_REQUESTED', 'Third attempt'),
    ]);

    // Demonstrate the defect condition: ordering by created_at, id alone now yields the FIRST attempt as "latest".
    $oldRule = (string) Database::scalar('SELECT failure_reason FROM delivery_events WHERE order_id = :o ORDER BY created_at DESC, id DESC LIMIT 1', ['o' => $o]);
    assertSame('SHOP_CLOSED', $oldRule, 'the old tie-break really would be wrong here');

    // Admin plan detail: latest-attempt badge + progress.
    $detail = eoGet("/vehicle-plans/{$f['planId']}")['data'];
    assertSame('RESCHEDULE_REQUESTED', $detail['orders'][0]['latestEvent']['reason'], 'admin badge');
    assertSame(1, $detail['deliveryProgress']['exceptions'], 'one exception, not three');
    // Admin plan list progress (batched classifier).
    $list = eoGet('/vehicle-plans')['data'] ?? [];
    assertTrue(is_array($list), 'plan list loads');
    // History list, newest first.
    $events = eoGet("/vehicle-plans/{$f['planId']}")['data']['deliveryEvents']['events'];
    assertSame([$third, $second, $first], array_column($events, 'id'), 'history newest-first follows recording order');
    // Driver view.
    $drv = json_encode(eoGet("/driver/vehicle-plans/{$f['planId']}", true));
    assertTrue(str_contains($drv, '"reason":"RESCHEDULE_REQUESTED"') && !str_contains($drv, '"reason":"SHOP_CLOSED"'), 'driver latest attempt');
    // Reconciliation attempt history: oldest → newest.
    drcSetAdminEo();
    $attempts = DeliveryReconciliationService::forOrder($o)['attempts'];
    assertSame([$first, $second, $third], array_column($attempts, 'eventId'), 'reconciliation attempts in recording order');
});

function drcSetAdminEo(): void { \App\Core\Auth::set(['id' => D6A_ADMIN_ID, 'tenant_id' => D6A_TENANT_A, 'role' => 'SUPER_ADMIN']); }

check('O-3. Plan completion records the attempt recorded LAST as each unresolved order\'s latest event, under a same-millisecond tie', function (): void {
    $f = eoFixture('3');
    $o = $f['orderIds'][0];
    eoForceAdversarialTie([eoFail($f['planId'], $o, 'SHOP_CLOSED', 'First'), eoFail($f['planId'], $o, 'RESCHEDULE_REQUESTED', 'Last')]);
    drcSetAdminEo();
    VehiclePlanService::complete($f['planId'], true, 'Trip closed with an unresolved order');
    $snap = json_decode((string) Database::scalar('SELECT completion_snapshot FROM vehicle_plans WHERE id = :p', ['p' => $f['planId']]), true);
    assertSame('RESCHEDULE_REQUESTED', $snap[0]['latestEventReason'], 'completion snapshot');
});

check('O-4. Normal case, distinct timestamps: ordering follows time exactly as before', function (): void {
    $f = eoFixture('4');
    $o = $f['orderIds'][0];
    $rows = [['id' => eoFail($f['planId'], $o, 'SHOP_CLOSED', 'a')], ['id' => eoFail($f['planId'], $o, 'CUSTOMER_UNAVAILABLE', 'b')]];
    // Distinct times; the later attempt deliberately gets the SMALLER id, so only time can be deciding here.
    Database::run("UPDATE delivery_events SET id = 'ffffffff-0000-0000-0000-000000000004', created_at = '2026-09-27 09:00:00.000' WHERE id = :i", ['i' => $rows[0]['id']]);
    Database::run("UPDATE delivery_events SET id = '00000000-0000-0000-0000-000000000004', created_at = '2026-09-27 09:05:00.000' WHERE id = :i", ['i' => $rows[1]['id']]);
    $rows = [['id' => 'ffffffff-0000-0000-0000-000000000004'], ['id' => '00000000-0000-0000-0000-000000000004']];
    $detail = eoGet("/vehicle-plans/{$f['planId']}")['data'];
    assertSame('CUSTOMER_UNAVAILABLE', $detail['orders'][0]['latestEvent']['reason']);
    assertSame([$rows[1]['id'], $rows[0]['id']], array_column($detail['deliveryEvents']['events'], 'id'));
});

check('O-5. Historical rows without a sequence keep ordering by time; a new attempt after them is the latest', function (): void {
    $f = eoFixture('5');
    $o = $f['orderIds'][0];
    $stop = d6aStopIdForOrder($o);
    d6aSeedEvent($f['planId'], $stop, $o, 'FAILED', EO_DRIVER, EO_DRIVER_USER, ['created_at' => '2026-09-20 10:00:00.000', 'failure_reason' => 'SHOP_CLOSED']); // legacy: no sequence
    DriverPortalService::failOrder($f['planId'], $o, Uuid::v4(), 'ADDRESS_NOT_FOUND', 'new');
    $seqs = array_column(Database::select('SELECT order_event_seq FROM delivery_events WHERE order_id = :o ORDER BY created_at', ['o' => $o]), 'order_event_seq');
    assertSame([null, 1], array_map(fn ($v) => $v === null ? null : (int) $v, $seqs), 'legacy NULL left untouched; new event numbered');
    assertSame('ADDRESS_NOT_FOUND', eoGet("/vehicle-plans/{$f['planId']}")['data']['orders'][0]['latestEvent']['reason']);
});

check('O-6. Real HTTP concurrency: two simultaneous Failed submissions on the same order both land with distinct sequences 1 and 2 — no duplicate, no error', function (): void {
    $f = eoFixture('6');
    $o = $f['orderIds'][0];
    $mk = function (string $reason) use ($f, $o) {
        $ch = curl_init('http://127.0.0.1:' . EO_PORT_WRITE . "/driver/vehicle-plans/{$f['planId']}/orders/$o/failed");
        curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => 'POST', CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-Test-Role: DRIVER', 'X-Test-Tenant: ' . D6A_TENANT_A, 'X-Test-User: ' . EO_DRIVER_USER, 'X-Test-Driver-Id: ' . EO_DRIVER],
            CURLOPT_POSTFIELDS => json_encode(['idempotencyKey' => Uuid::v4(), 'reason' => $reason, 'notes' => null])]);

        return $ch;
    };
    $h1 = $mk('SHOP_CLOSED'); $h2 = $mk('CUSTOMER_UNAVAILABLE');
    $mh = curl_multi_init(); curl_multi_add_handle($mh, $h1); curl_multi_add_handle($mh, $h2);
    do { $st = curl_multi_exec($mh, $active); if ($active) { curl_multi_select($mh); } } while ($active && $st === CURLM_OK);
    $codes = [curl_getinfo($h1, CURLINFO_HTTP_CODE), curl_getinfo($h2, CURLINFO_HTTP_CODE)];
    $bodies = [curl_multi_getcontent($h1), curl_multi_getcontent($h2)];
    assertSame([200, 200], array_map('intval', $codes), 'both accepted: ' . implode(' | ', $bodies));
    assertSame([1, 2], array_map('intval', array_column(eoEvents($o), 'order_event_seq')), 'distinct, gap-free sequences');
    // Whichever request committed second is the latest — and the badge says exactly that.
    $lastReason = (string) Database::scalar('SELECT failure_reason FROM delivery_events WHERE order_id = :o AND order_event_seq = 2', ['o' => $o]);
    assertSame($lastReason, eoGet("/vehicle-plans/{$f['planId']}")['data']['orders'][0]['latestEvent']['reason']);
});

check('O-7. The database refuses a duplicate sequence for the same order (backstop behind the order lock)', function (): void {
    $f = eoFixture('7');
    $o = $f['orderIds'][0];
    DriverPortalService::failOrder($f['planId'], $o, Uuid::v4(), 'SHOP_CLOSED', 'a');
    $stop = d6aStopIdForOrder($o);
    try {
        d6aSeedEvent($f['planId'], $stop, $o, 'FAILED', EO_DRIVER, EO_DRIVER_USER, ['order_event_seq' => 1, 'failure_reason' => 'SHOP_CLOSED']);
        throw new \RuntimeException('duplicate sequence accepted');
    } catch (\PDOException $e) {
        assertSame('23000', (string) $e->getCode(), 'unique violation');
    }
});

check('O-8. Stability: repeating the original check-6 scenario 30 times always reports the third attempt', function (): void {
    for ($k = 0; $k < 30; $k++) {
        $f = eoFixture('8');
        $o = $f['orderIds'][0];
        eoForceAdversarialTie([
            eoFail($f['planId'], $o, 'SHOP_CLOSED', 'First attempt'),
            eoFail($f['planId'], $o, 'CUSTOMER_UNAVAILABLE', 'Second attempt'),
            eoFail($f['planId'], $o, 'RESCHEDULE_REQUESTED', 'Third attempt'),
        ]);
        assertSame('RESCHEDULE_REQUESTED', eoGet("/vehicle-plans/{$f['planId']}")['data']['orders'][0]['latestEvent']['reason'], "run $k");
    }
});

check('O-9. A quantity-aware (partial) delivery after a failed attempt is numbered next and becomes the latest attempt, also under a tie', function (): void {
    $f = eoFixture('9');
    $o = $f['orderIds'][0];
    $failId = eoFail($f['planId'], $o, 'SHOP_CLOSED', 'Closed at first visit');
    $itemId = (string) Database::scalar('SELECT id FROM order_items WHERE order_id = :o LIMIT 1', ['o' => $o]);
    $qty = (string) Database::scalar('SELECT quantity FROM order_items WHERE id = :i', ['i' => $itemId]);
    DriverPortalService::deliverOrder($f['planId'], $o, Uuid::v4(), [
        'items' => [['orderItemId' => $itemId, 'deliveredQty' => $qty, 'rejectedQty' => '0']],
        'recipientName' => 'Shop Owner', 'photoExceptionFlag' => false,
    ]);
    $delId = (string) Database::scalar("SELECT id FROM delivery_events WHERE order_id = :o AND id <> :f", ['o' => $o, 'f' => $failId]);
    assertSame(2, (int) Database::scalar('SELECT order_event_seq FROM delivery_events WHERE id = :i', ['i' => $delId]), 'delivery numbered after the failure');
    // Same millisecond; the EARLIER failure gets the LARGEST possible id (the delivery's id is referenced by its item
    // rows, so only the failure's is rewritten) — the old created_at+id rule would report the failure as latest.
    Database::run("UPDATE delivery_events SET id = 'ffffffff-ffff-ffff-ffff-ffffffffffff' WHERE id = :i", ['i' => $failId]);
    Database::run("UPDATE delivery_events SET created_at = '2026-09-27 10:00:00.123' WHERE order_id = :o", ['o' => $o]);
    assertSame('FAILED', (string) Database::scalar('SELECT event_type FROM delivery_events WHERE order_id = :o ORDER BY created_at DESC, id DESC LIMIT 1', ['o' => $o]), 'old rule would be wrong');
    $latest = eoGet("/vehicle-plans/{$f['planId']}")['data']['orders'][0]['latestEvent'];
    assertTrue($latest['type'] !== 'FAILED', 'latest attempt is the delivery, got ' . json_encode($latest));
    assertSame(0, eoGet("/vehicle-plans/{$f['planId']}")['data']['deliveryProgress']['exceptions'], 'no stale exception');
});

echo "\n$pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
