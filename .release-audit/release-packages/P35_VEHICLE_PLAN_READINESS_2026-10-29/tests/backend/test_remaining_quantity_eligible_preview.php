<?php declare(strict_types=1);

/**
 * Vehicle Planning Phase 7E2B — additive-only remaining-quantity/weight
 * preview on GET /vehicle-plans/eligible-orders. Real HTTP, same
 * test_vehicle_plan_router.php/test_vehicle_plan_bootstrap.php this
 * endpoint's own pre-existing suite (test_vehicle_plan_controller.php)
 * already uses — that suite is run UNMODIFIED as the regression proof this
 * turn's change didn't alter eligibility/filtering/pagination; this file
 * adds ONLY new assertions for the two new additive fields, on its own
 * `php -S` port so it can run standalone or alongside that suite.
 *
 * Run: php test_remaining_quantity_eligible_preview.php
 */

require __DIR__ . '/test_vehicle_plan_bootstrap.php';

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
        echo "FAIL: $label -- " . $e->getMessage() . "\n";
        $fail++;
    }
}

function assertSame(mixed $expected, mixed $actual, string $context): void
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

// ---- server lifecycle (own port, distinct from test_vehicle_plan_controller.php's 8098) ----

const RQ_PORT = 8099;
const RQ_BASE = 'http://127.0.0.1:' . RQ_PORT;

$process = proc_open(
    sprintf('exec php -S 127.0.0.1:%d %s', RQ_PORT, escapeshellarg(__DIR__ . '/test_vehicle_plan_router.php')),
    [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
    $pipes,
    __DIR__
);

if (!is_resource($process)) {
    fwrite(STDERR, "Could not start php -S server\n");
    exit(1);
}

stream_set_blocking($pipes[1], false);
stream_set_blocking($pipes[2], false);

$ready = false;
for ($i = 0; $i < 50; $i++) {
    $ch = curl_init(RQ_BASE . '/vehicle-plans');
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT_MS => 200,
        CURLOPT_HTTPHEADER => ['X-Test-Role: SUPER_ADMIN', 'X-Test-Tenant: ' . VP_TENANT_A]]);
    $r = curl_exec($ch);
    if ($r !== false) {
        $ready = true;
        break;
    }
    usleep(100_000);
}

if (!$ready) {
    fwrite(STDERR, "Server did not become ready\n");
    proc_terminate($process);
    exit(1);
}

register_shutdown_function(function () use ($process): void {
    proc_terminate($process);
    proc_close($process);
});

/** @return array{status:int,body:array} */
function rqHttp(string $method, string $path, ?array $body = null, ?string $role = 'SUPER_ADMIN', ?string $tenant = VP_TENANT_A): array
{
    $headers = ['Content-Type: application/json'];
    if ($role !== null) {
        $headers[] = "X-Test-Role: $role";
    }
    if ($tenant !== null) {
        $headers[] = "X-Test-Tenant: $tenant";
    }
    $headers[] = 'X-Test-User: ' . VP_ADMIN_ID;

    $ch = curl_init(RQ_BASE . $path);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 5,
    ]);
    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
    }

    $raw = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);

    return ['status' => $status, 'body' => $raw === '' || $raw === false ? [] : (json_decode($raw, true) ?? [])];
}

function rqRow(array $res, string $orderId): array
{
    foreach ($res['body']['data'] as $row) {
        if ($row['orderId'] === $orderId) {
            return $row;
        }
    }
    throw new \RuntimeException("order $orderId not found in eligible-orders response");
}

const RQ_ORDER_1 = 'e0000000-0000-0000-0000-00000000f001';
const RQ_ORDER_2 = 'e0000000-0000-0000-0000-00000000f002';
const RQ_ORDER_OFD = 'e0000000-0000-0000-0000-00000000f003';

// ---------------------------------------------------------------------
// N/O: eligible APPROVED/PACKED orders — existing totals unchanged,
// remaining fields equal them exactly.
// ---------------------------------------------------------------------

check('N. eligible order (PACKED since P35): existing totals unchanged, remaining fields == existing totals', function () {
    vpSeedBase();
    vpSeedOrder(RQ_ORDER_1, ['status' => 'PACKED', 'total_quantity' => '10.000', 'total_weight_kg' => '50.000']);

    $res = rqHttp('GET', '/vehicle-plans/eligible-orders');
    assertSame(200, $res['status'], 'status');
    $row = rqRow($res, RQ_ORDER_1);

    // json_decode collapses a whole-number JSON float (e.g. 10.0) to a PHP
    // int — cast explicitly rather than assume the wire type, exactly as
    // row-to-row comparisons elsewhere in this file already do implicitly.
    assertSame(10.0, (float) $row['totalQuantity'], 'totalQuantity untouched');
    assertSame(50.0, (float) $row['totalWeightKg'], 'totalWeightKg untouched');
    assertSame(10.0, (float) $row['remainingQuantity'], 'remainingQuantity == totalQuantity for a never-dispatched order');
    assertSame(50.0, (float) $row['remainingWeightKg'], 'remainingWeightKg == totalWeightKg for a never-dispatched order');
});

check('O. eligible PACKED order: same', function () {
    vpSeedBase();
    vpSeedOrder(RQ_ORDER_2, ['status' => 'PACKED', 'total_quantity' => '10.000', 'total_weight_kg' => '50.000']);

    $res = rqHttp('GET', '/vehicle-plans/eligible-orders');
    $row = rqRow($res, RQ_ORDER_2);

    assertSame($row['totalQuantity'], $row['remainingQuantity'], 'PACKED: remainingQuantity == totalQuantity');
    assertSame($row['totalWeightKg'], $row['remainingWeightKg'], 'PACKED: remainingWeightKg == totalWeightKg');
});

// ---------------------------------------------------------------------
// P: OUT_FOR_DELIVERY still excluded (regression — 7E2B must not widen
// eligibility; that is explicitly reserved for a future phase).
// ---------------------------------------------------------------------

check('P. OUT_FOR_DELIVERY order still excluded from eligible-orders', function () {
    vpSeedBase();
    vpSeedOrder(RQ_ORDER_OFD, ['status' => 'OUT_FOR_DELIVERY']);

    $res = rqHttp('GET', '/vehicle-plans/eligible-orders');
    $ids = array_column($res['body']['data'], 'orderId');

    assertTrue(!in_array(RQ_ORDER_OFD, $ids, true), 'OUT_FOR_DELIVERY order must not appear in eligible-orders');
});

// Vehicle Planning Phase 7E3 cleanup — this test's own source-grep target
// was renamed from ELIGIBLE_STATUSES to FIRST_TIME_STATUSES by Phase 7E3D
// (VehiclePlanController.php: "FIRST_TIME eligibility only... Deliberately
// never widened to include OUT_FOR_DELIVERY; see the REPLAN branch in
// eligibleOrders() below instead"), when re-planning introduced a SECOND,
// separate eligibility branch (status = OUT_FOR_DELIVERY + release-history
// checks) alongside the original APPROVED/PACKED one. The stale name here
// was simply never updated at the time — a genuinely intentional Phase
// 7E3D rename, confirmed by reading the controller's own current source
// (still exactly ['APPROVED', 'PACKED'], now under its new name, with the
// REPLAN branch handling OUT_FOR_DELIVERY separately), not a product bug.
// P35 — first-time eligibility narrowed from APPROVED/PACKED to PACKED only, and moved to the one shared rule
// (VehiclePlanService::assignmentCandidateSql) used by both the list and the save; the controller no longer has its own list.
check('P2. eligibility status is exactly PACKED, from the shared rule (source-verified, not just this fixture)', function () {
    $service = file_get_contents(__DIR__ . '/src/Domain/VehiclePlanService.php');
    if (!preg_match("/public const READY_FOR_ASSIGNMENT_STATUS = 'PACKED';/", $service)) {
        throw new \RuntimeException('READY_FOR_ASSIGNMENT_STATUS changed from its P35-audited value');
    }
    $controller = file_get_contents(__DIR__ . '/src/Http/Controllers/VehiclePlanController.php');
    assertTrue(str_contains($controller, 'VehiclePlanService::assignmentCandidateSql('), 'eligible list uses the shared rule');
    assertTrue(!str_contains($controller, 'FIRST_TIME_STATUSES'), 'no separate controller status list');
});

// ---------------------------------------------------------------------
// Q: delivered/closure history does not accidentally broaden eligibility.
// (No write endpoint exists for delivery/closure history on a still-
// APPROVED/PACKED order in production — this proves the read side alone,
// even if such rows existed, could never flip an order's eligibility,
// since eligibility is driven purely by orders.status/vehicle_plan_orders,
// never by RemainingQuantityService.)
// ---------------------------------------------------------------------

check('Q. eligibility is driven by orders.status only — RemainingQuantityService never widens or narrows it', function () {
    $source = file_get_contents(__DIR__ . '/src/Http/Controllers/VehiclePlanController.php');
    $start = strpos($source, 'public function eligibleOrders(');
    $end = strpos($source, 'public function index(');
    assertTrue($start !== false && $end !== false && $end > $start, 'eligibleOrders() method located');
    $body = substr($source, $start, $end - $start);

    // RemainingQuantityService must appear only AFTER $where/$whereSql are
    // already fully built (i.e. purely additive to the response shaping,
    // never part of the eligibility WHERE clause itself).
    $whereBuiltAt = strpos($body, '$whereSql = implode');
    $rqsUsedAt = strpos($body, 'RemainingQuantityService::forOrders');
    assertTrue($whereBuiltAt !== false, 'WHERE clause construction found');
    assertTrue($rqsUsedAt !== false, 'RemainingQuantityService call found');
    assertTrue($rqsUsedAt > $whereBuiltAt, 'RemainingQuantityService must be called after eligibility WHERE clause is already fixed');
});

// ---------------------------------------------------------------------
// R: response remains backward-compatible.
// ---------------------------------------------------------------------

check('R. response remains backward-compatible — every pre-existing field still present with its old meaning', function () {
    vpSeedBase();
    vpSeedOrder(RQ_ORDER_1, ['status' => 'PACKED']);

    $res = rqHttp('GET', '/vehicle-plans/eligible-orders');
    $row = rqRow($res, RQ_ORDER_1);

    foreach ([
        'orderId', 'orderNumber', 'orderDate', 'status', 'retailerId', 'retailerName', 'retailerCode',
        'routeId', 'routeName', 'areaId', 'areaName', 'salesExecutiveId', 'salespersonName',
        'totalAmount', 'totalQuantity', 'totalWeightKg', 'totalVolumeLtr',
    ] as $field) {
        assertTrue(array_key_exists($field, $row), "pre-existing field '$field' must still be present");
    }

    // New fields are additive, never a replacement.
    assertTrue(array_key_exists('remainingQuantity', $row), 'new field remainingQuantity present');
    assertTrue(array_key_exists('remainingWeightKg', $row), 'new field remainingWeightKg present');
});

echo "\n$pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
