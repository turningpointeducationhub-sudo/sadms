<?php declare(strict_types=1);

/**
 * 2026-09-25 refund register — real-HTTP role/tenant enforcement and
 * concurrent-recording races, over the real Router, matching every other
 * financial-write suite's own established real-HTTP-concurrency
 * discipline (test_credit_note_issue.php checks 87-89,
 * test_order_cancel_guard_concurrency.php, etc.).
 *
 * Run: php test_refund_router.php
 */

require __DIR__ . '/test_vehicle_plan_release_bootstrap.php';
require __DIR__ . '/src/Domain/CreditNoteService.php';
require_once __DIR__ . '/src/Support/CompanyLogo.php';
require_once __DIR__ . '/src/Domain/DocumentSellerSnapshot.php';
require_once __DIR__ . '/src/Domain/OrderFinancialPosition.php';
require __DIR__ . '/src/Domain/RefundService.php';
require_once __DIR__ . '/src/Domain/PaymentService.php';
require_once __DIR__ . '/src/Domain/DeliveryCollectionService.php'; // P21b: PaymentService::create() reserves pending driver cheques.

use App\Core\Database;
use App\Domain\CreditNoteService;
use App\Domain\PaymentService;
use App\Domain\RefundService;
use App\Support\Uuid;

// Reset once, up front -- see test_refund_service.php's own identical
// comment for why (unique suffixes handle isolation WITHIN a run; this
// handles safe re-runnability across runs).
drcSeedBase();

$pass = 0;
$fail = 0;

function check(string $label, callable $fn): void
{
    global $pass, $fail;

    try {
        $fn();
        echo "PASS: $label\n";
        $pass++;
    } catch (\Throwable $e) {
        echo 'FAIL: ' . $label . ' -- ' . $e->getMessage() . "\n";
        $fail++;
    }
}

function assertSame(mixed $expected, mixed $actual, string $context = ''): void
{
    if ($expected !== $actual) {
        throw new \RuntimeException("$context: expected " . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

function assertTrue(bool $condition, string $message): void
{
    if (!$condition) {
        throw new \RuntimeException($message);
    }
}

const RFR_PORT = 8131;
const RFR_BASE = 'http://127.0.0.1:' . RFR_PORT;

function rfrOrderFixture(string $suffix): array
{
    drcSetAdmin();
    $f = drcSeedOrderWithItems($suffix, [['productName' => "Rfr$suffix", 'quantity' => '10.000', 'unitPrice' => '100.00']]);
    $itemId = $f['itemIds']["Rfr$suffix"];
    drcDispatch($f['orderId'], $suffix);
    PaymentService::create($f['orderId'], [
        'amount' => '800.00', 'method' => 'CASH', 'paidOn' => date('Y-m-d'),
        'reference' => null, 'notes' => null, 'idempotencyKey' => Uuid::v4(),
    ]);
    drcSeedClosure($f['orderId'], $itemId, '4.000');
    CreditNoteService::issue($f['orderId'], 'Permanent shortfall', [['orderItemId' => $itemId, 'quantity' => '4']], Uuid::v4());
    // due = 200 at this point.

    return ['orderId' => $f['orderId'], 'retailerId' => $f['retailerId']];
}

function rfrStartServer(): mixed
{
    $process = proc_open(
        sprintf('exec php -S 127.0.0.1:%d %s', RFR_PORT, escapeshellarg(__DIR__ . '/test_refund_race_router.php')),
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes, __DIR__
    );
    if (!is_resource($process)) {
        throw new \RuntimeException('Could not start php -S server');
    }
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);

    $ready = false;
    for ($i = 0; $i < 50; $i++) {
        $ch = curl_init(RFR_BASE . '/orders/x/refunds');
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT_MS => 300, CURLOPT_CUSTOMREQUEST => 'POST',
            CURLOPT_HTTPHEADER => ['X-Test-Role: SUPER_ADMIN', 'X-Test-Tenant: ' . D6A_TENANT_A], CURLOPT_POSTFIELDS => '{}']);
        $r = curl_exec($ch);
        if ($r !== false) {
            $ready = true;
            break;
        }
        usleep(100_000);
    }
    if (!$ready) {
        proc_terminate($process);
        throw new \RuntimeException('Server did not become ready');
    }

    return $process;
}

function rfrHttp(string $method, string $path, string $role, array $body = [], string $tenant = D6A_TENANT_A): array
{
    $ch = curl_init(RFR_BASE . $path);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-Test-Role: ' . $role, 'X-Test-Tenant: ' . $tenant, 'X-Test-User: ' . D6A_ADMIN_ID],
        CURLOPT_POSTFIELDS => json_encode($body, JSON_THROW_ON_ERROR),
        CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10,
    ]);
    $raw = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);

    return ['status' => $status, 'body' => $raw === '' || $raw === false ? [] : (json_decode($raw, true) ?? [])];
}

function rfrHandle(string $orderId, string $amount, string $idempotencyKey, ?string $reference = null): \CurlHandle
{
    $ch = curl_init(RFR_BASE . '/orders/' . $orderId . '/refunds');
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => 'POST',
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-Test-Role: SUPER_ADMIN', 'X-Test-Tenant: ' . D6A_TENANT_A, 'X-Test-User: ' . D6A_ADMIN_ID],
        CURLOPT_POSTFIELDS => json_encode([
            'amount' => $amount, 'payoutDate' => date('Y-m-d'), 'method' => 'CASH',
            'reference' => $reference ?? 'CV-' . substr($idempotencyKey, 0, 8), 'notes' => null, 'idempotencyKey' => $idempotencyKey,
        ], JSON_THROW_ON_ERROR),
        CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10,
    ]);

    return $ch;
}

function rfrRaceExec(\CurlHandle $h1, \CurlHandle $h2): array
{
    $mh = curl_multi_init();
    curl_multi_add_handle($mh, $h1);
    curl_multi_add_handle($mh, $h2);
    $active = null;
    do {
        $status = curl_multi_exec($mh, $active);
        if ($active) {
            curl_multi_select($mh);
        }
    } while ($active && $status === CURLM_OK);
    $s1 = curl_getinfo($h1, CURLINFO_HTTP_CODE);
    $s2 = curl_getinfo($h2, CURLINFO_HTTP_CODE);
    $b1 = curl_multi_getcontent($h1);
    $b2 = curl_multi_getcontent($h2);
    curl_multi_remove_handle($mh, $h1);
    curl_multi_remove_handle($mh, $h2);
    curl_multi_close($mh);

    return [$s1, $s2, $b1, $b2];
}

// =====================================================================
// Role / tenant enforcement over real HTTP
// =====================================================================

check('R1. Unauthenticated request to record a refund is rejected', function () {
    $f = rfrOrderFixture('rr1');
    $process = rfrStartServer();
    try {
        $ch = curl_init(RFR_BASE . '/orders/' . $f['orderId'] . '/refunds');
        curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => 'POST', CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_POSTFIELDS => json_encode(['amount' => '50.00', 'payoutDate' => date('Y-m-d'), 'method' => 'CASH', 'idempotencyKey' => Uuid::v4()])]);
        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        assertSame(403, $status, 'no role at all must be rejected: ' . $raw);
    } finally {
        proc_terminate($process);
        proc_close($process);
    }
});

check('R2. Wrong role (DRIVER) is rejected recording a refund', function () {
    $f = rfrOrderFixture('rr2');
    $process = rfrStartServer();
    try {
        $resp = rfrHttp('POST', '/orders/' . $f['orderId'] . '/refunds', 'DRIVER', [
            'amount' => '50.00', 'payoutDate' => date('Y-m-d'), 'method' => 'CASH', 'idempotencyKey' => Uuid::v4(),
        ]);
        assertSame(403, $resp['status']);
    } finally {
        proc_terminate($process);
        proc_close($process);
    }
});

check('R3. Wrong role (SALES_EXECUTIVE) is rejected recording a refund', function () {
    $f = rfrOrderFixture('rr3');
    $process = rfrStartServer();
    try {
        $resp = rfrHttp('POST', '/orders/' . $f['orderId'] . '/refunds', 'SALES_EXECUTIVE', [
            'amount' => '50.00', 'payoutDate' => date('Y-m-d'), 'method' => 'CASH', 'idempotencyKey' => Uuid::v4(),
        ]);
        assertSame(403, $resp['status']);
    } finally {
        proc_terminate($process);
        proc_close($process);
    }
});

check('R4. Cross-tenant: a Tenant B SUPER_ADMIN cannot record a refund on a Tenant A order', function () {
    $f = rfrOrderFixture('rr4');
    $process = rfrStartServer();
    try {
        $resp = rfrHttp('POST', '/orders/' . $f['orderId'] . '/refunds', 'SUPER_ADMIN', [
            'amount' => '50.00', 'payoutDate' => date('Y-m-d'), 'method' => 'CASH', 'reference' => 'CV-R4', 'idempotencyKey' => Uuid::v4(),
        ], D6A_TENANT_B);
        assertSame(404, $resp['status'], 'cross-tenant order lookup must 404, not leak existence via 403/422');

        $count = (int) Database::scalar('SELECT COUNT(*) FROM refunds WHERE order_id = :o', ['o' => $f['orderId']]);
        assertSame(0, $count, 'zero refunds written from the cross-tenant attempt');
    } finally {
        proc_terminate($process);
        proc_close($process);
    }
});

check('R5. The correct-tenant SUPER_ADMIN succeeds on the same order', function () {
    $f = rfrOrderFixture('rr5');
    $process = rfrStartServer();
    try {
        $resp = rfrHttp('POST', '/orders/' . $f['orderId'] . '/refunds', 'SUPER_ADMIN', [
            'amount' => '50.00', 'payoutDate' => date('Y-m-d'), 'method' => 'CASH', 'reference' => 'CV-R5', 'idempotencyKey' => Uuid::v4(),
        ]);
        assertSame(201, $resp['status'], (string) json_encode($resp['body']));
    } finally {
        proc_terminate($process);
        proc_close($process);
    }
});

// =====================================================================
// MANDATORY — real HTTP concurrency
// =====================================================================

check('R6. MANDATORY — real HTTP concurrency, different keys: due 200, two simultaneous 200 requests -> exactly one succeeds, no over-record', function () {
    $f = rfrOrderFixture('rr6');
    $process = rfrStartServer();
    try {
        $h1 = rfrHandle($f['orderId'], '200.00', Uuid::v4());
        $h2 = rfrHandle($f['orderId'], '200.00', Uuid::v4());
        [$s1, $s2, $b1, $b2] = rfrRaceExec($h1, $h2);

        $statuses = [$s1, $s2];
        sort($statuses);
        // The loser is correctly refused either as 409 ("exceeds what's due",
        // if it recalculates before the due amount hits zero) or 422 ("no
        // refund is due at all", if the winner has already consumed the
        // entire due amount by the time the loser recalculates inside the
        // lock) -- both are the fresh-recalculation-inside-the-lock working
        // exactly as intended, not a single fixed status this race
        // guarantees. What matters, checked below, is that exactly one
        // refund row is ever written.
        assertSame(201, $statuses[0], "exactly one request succeeds: got $s1/$s2 -- $b1 / $b2");
        assertTrue(in_array($statuses[1], [409, 422], true), "the other is refused as 409 or 422, never a second 201: got $s1/$s2 -- $b1 / $b2");

        $count = (int) Database::scalar('SELECT COUNT(*) FROM refunds WHERE order_id = :o AND corrected_at IS NULL', ['o' => $f['orderId']]);
        assertSame(1, $count, 'exactly one refund row, never two -- no over-record from the race');

        $pos = CreditNoteService::eligibilityForOrder($f['orderId'])['financialPosition'];
        assertSame(0.0, $pos['refundDueAmount'], 'due is fully and exactly consumed by the one winning request, not double-counted');
    } finally {
        proc_terminate($process);
        proc_close($process);
    }
});

check('R7. MANDATORY — real HTTP concurrency, SAME idempotency key: both requests return the identical row, never two', function () {
    $f = rfrOrderFixture('rr7');
    $process = rfrStartServer();
    try {
        $key = Uuid::v4();
        $h1 = rfrHandle($f['orderId'], '100.00', $key, 'CV-R7');
        $h2 = rfrHandle($f['orderId'], '100.00', $key, 'CV-R7');
        [$s1, $s2, $b1, $b2] = rfrRaceExec($h1, $h2);

        assertSame(201, $s1, "first: $b1");
        assertSame(201, $s2, "idempotent replay also returns 201 (the created response, from a fresh lookup, not an error): $b2");

        $j1 = json_decode($b1, true);
        $j2 = json_decode($b2, true);
        assertSame($j1['data']['refund']['id'], $j2['data']['refund']['id'], 'both concurrent identical-key requests resolve to the SAME row');

        $count = (int) Database::scalar('SELECT COUNT(*) FROM refunds WHERE order_id = :o', ['o' => $f['orderId']]);
        assertSame(1, $count, 'exactly one row from two identical-key concurrent requests');
    } finally {
        proc_terminate($process);
        proc_close($process);
    }
});

check('R8. Correction endpoint: wrong role 403, other tenant 404, wrong order URL 404 — nothing changes; the right caller succeeds', function () {
    $f = rfrOrderFixture('rf8');
    $other = rfrOrderFixture('rf8b');
    $refund = RefundService::recordCompletedRefund($f['orderId'], [
        'amount' => '50.00', 'payoutDate' => date('Y-m-d'), 'method' => 'CASH', 'reference' => 'CV-R8', 'notes' => null,
        'creditNoteId' => null, 'idempotencyKey' => Uuid::v4(),
    ]);
    $path = '/orders/' . $f['orderId'] . '/refunds/' . $refund['id'] . '/correct';
    $process = rfrStartServer();
    try {
        assertSame(403, rfrHttp('POST', $path, 'SALES_EXECUTIVE', ['correctionReason' => 'x'])['status'], 'wrong role');
        assertSame(404, rfrHttp('POST', $path, 'SUPER_ADMIN', ['correctionReason' => 'x'], D6A_TENANT_B)['status'], 'other tenant');
        $wrongOrder = '/orders/' . $other['orderId'] . '/refunds/' . $refund['id'] . '/correct';
        assertSame(404, rfrHttp('POST', $wrongOrder, 'SUPER_ADMIN', ['correctionReason' => 'x'])['status'], 'wrong order URL');
        assertTrue(Database::scalar('SELECT corrected_at FROM refunds WHERE id = :id', ['id' => $refund['id']]) === null, 'still uncorrected after refused attempts');

        $ok = rfrHttp('POST', $path, 'SUPER_ADMIN', ['correctionReason' => 'Entered twice by mistake']);
        assertSame(200, $ok['status'], 'right caller');
        assertSame('corrected', $ok['body']['data']['corrected']['status'] ?? null, 'response shape');
    } finally {
        proc_terminate($process);
    }
});

check('R9. MANDATORY — payment limit under real HTTP concurrency: net invoice 600, paid 500, two simultaneous ₹100 payments -> exactly one accepted', function () {
    drcSetAdmin();
    $f = drcSeedOrderWithItems('rr9', [['productName' => 'Rfrrr9', 'quantity' => '10.000', 'unitPrice' => '100.00']]);
    $itemId = $f['itemIds']['Rfrrr9'];
    drcDispatch($f['orderId'], 'rr9');
    PaymentService::create($f['orderId'], ['amount' => '500.00', 'method' => 'CASH', 'paidOn' => date('Y-m-d'), 'reference' => null, 'notes' => null, 'idempotencyKey' => Uuid::v4()]);
    drcSeedClosure($f['orderId'], $itemId, '4.000');
    CreditNoteService::issue($f['orderId'], 'Shortfall', [['orderItemId' => $itemId, 'quantity' => '4']], Uuid::v4());
    $payment = function (string $key) use ($f): \CurlHandle {
        $ch = curl_init(RFR_BASE . '/orders/' . $f['orderId'] . '/payments');
        curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => 'POST', CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-Test-Role: SUPER_ADMIN', 'X-Test-Tenant: ' . D6A_TENANT_A, 'X-Test-User: ' . D6A_ADMIN_ID],
            CURLOPT_POSTFIELDS => json_encode(['amount' => '100.00', 'method' => 'CASH', 'paidOn' => date('Y-m-d'), 'idempotencyKey' => $key])]);

        return $ch;
    };
    $process = rfrStartServer();
    try {
        [$s1, $s2, $b1, $b2] = rfrRaceExec($payment(Uuid::v4()), $payment(Uuid::v4()));
        $statuses = [$s1, $s2];
        sort($statuses);
        assertSame([201, 409], $statuses, "exactly one accepted: $b1 | $b2");
        assertSame('600.00', (string) Database::scalar('SELECT COALESCE(SUM(amount),0) FROM payments WHERE order_id = :o AND reversed_at IS NULL', ['o' => $f['orderId']]), 'never beyond the 600 collectible');
    } finally {
        proc_terminate($process);
        proc_close($process);
    }
});

check('R10. MANDATORY — the same payout posted simultaneously to two DIFFERENT orders (two different locks) is counted once — database constraint', function () {
    $a = rfrOrderFixture('rrxa');
    $b = rfrOrderFixture('rrxb');
    $process = rfrStartServer();
    try {
        [$s1, $s2, $b1, $b2] = rfrRaceExec(
            rfrHandle($a['orderId'], '100.00', Uuid::v4(), 'CV-R10-SAME'),
            rfrHandle($b['orderId'], '100.00', Uuid::v4(), 'CV-R10-SAME')
        );
        $statuses = [$s1, $s2];
        sort($statuses);
        assertSame([201, 409], $statuses, "exactly one counted: $b1 | $b2");
        assertSame(1, (int) Database::scalar("SELECT COUNT(*) FROM refunds WHERE reference = 'CV-R10-SAME' AND corrected_at IS NULL"), 'one row');
    } finally {
        proc_terminate($process);
        proc_close($process);
    }
});

check('R11. Every status reader over real HTTP agrees — order detail, Orders list, payments card, Payment Summary row, its status filter and counts — for REFUND_DUE, PAID and CREDITED', function () {
    $due = rfrOrderFixture('rs1'); // paid 800, credit note 400 → REFUND_DUE
    $paid = rfrOrderFixture('rs2');
    RefundService::recordCompletedRefund($paid['orderId'], ['amount' => '200.00', 'payoutDate' => date('Y-m-d'), 'method' => 'CASH',
        'reference' => 'CV-RS2', 'notes' => null, 'creditNoteId' => null, 'idempotencyKey' => Uuid::v4()]); // → PAID
    drcSetAdmin();
    $cr = drcSeedOrderWithItems('rs3', [['productName' => 'Rfrrs3', 'quantity' => '10.000', 'unitPrice' => '100.00']]);
    drcDispatch($cr['orderId'], 'rs3');
    drcSeedClosure($cr['orderId'], $cr['itemIds']['Rfrrs3'], '10.000');
    CreditNoteService::issue($cr['orderId'], 'Entire order refused', [['orderItemId' => $cr['itemIds']['Rfrrs3'], 'quantity' => '10']], Uuid::v4()); // → CREDITED

    $expect = [$due['orderId'] => ['REFUND_DUE', 0.0], $paid['orderId'] => ['PAID', 0.0], $cr['orderId'] => ['CREDITED', 0.0]];
    $process = rfrStartServer();
    try {
        foreach ($expect as $orderId => [$status, $balance]) {
            $detail = rfrHttp('GET', "/orders/$orderId", 'SUPER_ADMIN');
            assertSame($status, $detail['body']['data']['paymentStatus'] ?? null, "detail $orderId");
            assertSame($balance, (float) ($detail['body']['data']['balance'] ?? -1), "detail balance $orderId");
            $card = rfrHttp('GET', "/orders/$orderId/payments", 'SUPER_ADMIN');
            assertSame($status, $card['body']['data']['paymentStatus'] ?? null, "payments card $orderId");
            $number = (string) Database::scalar('SELECT order_number FROM orders WHERE id = :o', ['o' => $orderId]);
            $list = rfrHttp('GET', '/orders?search=' . rawurlencode($number), 'SUPER_ADMIN');
            $row = array_values(array_filter($list['body']['data'] ?? [], fn ($r) => ($r['id'] ?? '') === $orderId))[0] ?? null;
            assertSame($status, $row['paymentStatus'] ?? null, "Orders list $orderId");
            $report = rfrHttp('GET', '/reports/payment-summary?perPage=100&search=' . rawurlencode($number), 'SUPER_ADMIN');
            $rrow = array_values(array_filter($report['body']['data']['rows'] ?? [], fn ($r) => ($r['orderId'] ?? '') === $orderId))[0] ?? null;
            assertSame($status, $rrow['paymentStatus'] ?? null, "Payment Summary row $orderId");
            $filtered = rfrHttp('GET', '/reports/payment-summary?perPage=100&paymentStatus=' . $status . '&search=' . rawurlencode($number), 'SUPER_ADMIN');
            assertTrue(in_array($orderId, array_column($filtered['body']['data']['rows'] ?? [], 'orderId'), true), "filter $status finds $orderId");
            foreach (['UNPAID', 'PARTIAL', 'PAID', 'REFUND_DUE', 'CREDITED'] as $other) {
                if ($other === $status) { continue; }
                $miss = rfrHttp('GET', '/reports/payment-summary?perPage=100&paymentStatus=' . $other . '&search=' . rawurlencode($number), 'SUPER_ADMIN');
                assertTrue(!in_array($orderId, array_column($miss['body']['data']['rows'] ?? [], 'orderId'), true), "filter $other excludes $orderId");
            }
        }
        $all = rfrHttp('GET', '/reports/payment-summary?perPage=1', 'SUPER_ADMIN')['body']['data']['summary'] ?? [];
        foreach (['paidCount' => 'PAID', 'partialCount' => 'PARTIAL', 'unpaidCount' => 'UNPAID', 'refundDueCount' => 'REFUND_DUE', 'creditedCount' => 'CREDITED'] as $key => $st) {
            assertTrue(array_key_exists($key, $all), "summary has $key");
        }
    } finally {
        proc_terminate($process);
        proc_close($process);
    }
});

echo "\n$pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
