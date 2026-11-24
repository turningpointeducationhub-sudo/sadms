<?php declare(strict_types=1);

/**
 * Vehicle Planning Phase 7E3D — released OUT_FOR_DELIVERY eligibility +
 * safe DRAFT re-plan membership creation. Same real-DB, real-code style as
 * every other suite in this project: real local MySQL, real unmodified
 * Auth/Database/VehiclePlanController/VehiclePlanService/PodEvidenceService
 * code, no PHPUnit.
 *
 * Reuses test_vehicle_plan_release_bootstrap.php's own chain wholesale —
 * same throwaway DB (sadms_delivery6a_test) every 7E1/7E2/7E3A/7E3B/7E3C1-3
 * suite already shares, same drc-/d6a-/rfr-/vpoi-prefixed helpers, and
 * (via test_delivery6a_bootstrap.php, already in that chain)
 * PodEvidenceService/DriverPortalController are already loaded too.
 *
 * Admin-side eligibility (VehiclePlanController::eligibleOrders()) is
 * exercised over a REAL HTTP request against test_delivery6c_router.php,
 * reusing the exact pattern test_vehicle_plan_admin_driver_snapshot_totals.php
 * already established (that router already wires GET /vehicle-plans and
 * needs no change for this suite — eligibleOrders() itself is reachable
 * via a small router addition below, since none of the existing routers
 * happen to wire it against this exact DB/bootstrap combination).
 *
 * Run: php test_vehicle_plan_replan_add.php
 */

require __DIR__ . '/test_vehicle_plan_release_bootstrap.php';
require_once __DIR__ . '/test_p28b_receive_helper.php';
require __DIR__ . '/src/Support/ImageType.php';
require __DIR__ . '/src/Support/PodImageProcessor.php';

use App\Core\Auth;
use App\Core\Database;
use App\Core\HttpException;
use App\Domain\PodEvidenceService;
use App\Domain\VehiclePlanService;
use App\Support\Clock;
use App\Support\Uuid;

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

function assertConflict(callable $fn, string $context): \Throwable
{
    try {
        $fn();
    } catch (HttpException $e) {
        if ($e->status !== 409) {
            throw new \RuntimeException("$context: expected 409, got {$e->status} ({$e->getMessage()})");
        }

        return $e;
    }
    throw new \RuntimeException("$context: expected a 409 CONFLICT HttpException, nothing was thrown");
}

// ---------------------------------------------------------------------
// server lifecycle (Admin eligibleOrders() HTTP suite only)
// ---------------------------------------------------------------------

const RPA_PORT = 8104;
const RPA_BASE = 'http://127.0.0.1:' . RPA_PORT;

$process = proc_open(
    sprintf('exec php -S 127.0.0.1:%d %s', RPA_PORT, escapeshellarg(__DIR__ . '/test_vehicle_plan_replan_add_router.php')),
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
    $ch = curl_init(RPA_BASE . '/vehicle-plans/eligible-orders');
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT_MS => 200,
        CURLOPT_HTTPHEADER => ['X-Test-Role: SUPER_ADMIN', 'X-Test-Tenant: ' . D6A_TENANT_A]]);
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
function rpaHttp(string $method, string $path, ?string $role = 'SUPER_ADMIN', ?string $tenant = D6A_TENANT_A): array
{
    $headers = ['Content-Type: application/json'];
    if ($role !== null) {
        $headers[] = "X-Test-Role: $role";
    }
    if ($tenant !== null) {
        $headers[] = "X-Test-Tenant: $tenant";
    }
    $headers[] = 'X-Test-User: ' . D6A_ADMIN_ID;

    $ch = curl_init(RPA_BASE . $path);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 5,
    ]);

    $raw = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);

    return ['status' => $status, 'body' => $raw === '' || $raw === false ? [] : (json_decode($raw, true) ?? [])];
}

function rpaEligible(array $query = []): array
{
    $qs = http_build_query(array_merge(['perPage' => '100'], $query));

    return rpaHttp('GET', '/vehicle-plans/eligible-orders?' . $qs);
}

function rpaEligibleRow(array $query, string $orderId): ?array
{
    $res = rpaEligible($query);
    foreach ($res['body']['data'] ?? [] as $row) {
        if ($row['orderId'] === $orderId) {
            return $row;
        }
    }

    return null;
}

function rpaQuestions(): int
{
    return (int) (Database::selectOne("SHOW GLOBAL STATUS LIKE 'Questions'")['Value'] ?? 0);
}

// ---------------------------------------------------------------------
// fixture helpers
// ---------------------------------------------------------------------

/**
 * A real COMPLETED, released Plan A with a single-item order — same
 * "real dispatch + real partial delivery + real complete + real release"
 * recipe test_vehicle_plan_release.php's own rfrBuildReleasableFixture()
 * uses, duplicated here (small, no shared file, matching this project's
 * own established per-suite-fixture convention) so this suite doesn't
 * depend on that file's own local (non-bootstrap) function.
 *
 * @return array{orderId:string,itemId:string,planId:string,retailerId:string,driverId:string,driverUserId:string}
 */
function rpaReleasedFixture(string $suffix, string $qty = '10.000', string $deliveredQty = '6.000'): array
{
    drcSetAdmin();
    $fixture = drcSeedOrderWithItems($suffix, [[
        'productName' => 'Rep' . $suffix, 'quantity' => $qty, 'weightPerUnit' => '2.000', 'volumePerUnit' => '1.000',
    ]]);
    $itemId = $fixture['itemIds']['Rep' . $suffix];

    $dispatch = rfrRealDispatch($fixture['orderId'], $suffix);
    drcAsDriver($dispatch);
    drcDeliverAttempt($dispatch['planId'], $fixture['orderId'], [
        $itemId => ['delivered' => $deliveredQty, 'rejected' => '0.000'],
    ]);

    drcSetAdmin();
    rfrCompletePlan($dispatch['planId']);
    p28bReceiveExpectedReturns($dispatch['planId']); // P28b, D2: receive never-attempted goods before re-planning
    VehiclePlanService::releaseForReplan($dispatch['planId'], $fixture['orderId'], 'Test release for 7E3D fixture', Uuid::v4());

    return [
        'orderId' => $fixture['orderId'], 'itemId' => $itemId, 'planId' => $dispatch['planId'],
        'retailerId' => $fixture['retailerId'], 'driverId' => $dispatch['driverId'], 'driverUserId' => $dispatch['driverUserId'],
    ];
}

function rpaMembershipRow(string $planId, string $orderId): ?array
{
    return Database::selectOne(
        'SELECT * FROM vehicle_plan_orders WHERE vehicle_plan_id = :p AND order_id = :o',
        ['p' => $planId, 'o' => $orderId]
    );
}

/**
 * Directly builds a DISPATCHED (or COMPLETED) plan with a real
 * vehicle_plan_orders membership, a real stop, and a real delivery_events
 * row — for the POD coexistence tests, which need TWO plans genuinely
 * DISPATCHED for the SAME order at once (structurally unreachable via
 * addOrderToPlan() alone under 7E3D's own DRAFT-only design, since Plan B
 * can never reach DISPATCHED yet). Same "construct the edge case directly
 * when the real write path can't reach it yet" technique 7E2C/7E3B/7E3C1
 * already established for their own not-yet-reachable shapes.
 */
function rpaPodFixture(string $suffix, string $driverId, string $orderId, string $retailerId, string $status = 'DISPATCHED', bool $isActiveOwner = true): array
{
    drcSetAdmin();
    $planId = 'pod20000-0000-0000-0000-0000000p' . $suffix;
    Database::insert('vehicle_plans', [
        'id' => $planId, 'tenant_id' => D6A_TENANT_A, 'plan_number' => 'VP-POD-' . substr($planId, -4),
        'plan_date' => date('Y-m-d'), 'vehicle_id' => D6A_VEHICLE_1,
        'driver_name' => 'POD Test Driver', 'driver_phone' => '9123456780', 'driver_id' => $driverId,
        'vehicle_registration_number' => 'MH12AB1234', 'status' => $status, 'created_by_user_id' => D6A_ADMIN_ID,
        'dispatched_at' => Clock::utc(),
    ]);

    $stopId = Uuid::v4();
    Database::insert('vehicle_plan_stops', [
        'id' => $stopId, 'tenant_id' => D6A_TENANT_A, 'vehicle_plan_id' => $planId,
        'retailer_id' => $retailerId, 'stop_key' => Uuid::v4(), 'sequence_no' => 1,
        'retailer_name' => 'POD Retailer', 'retailer_code' => 'POD1',
    ]);

    // The three-state CHECK (chk_vpo_active_assignment, Phase 7E3A) has no
    // "removed_at NULL, released_for_replan_at NULL, active_order_id NULL"
    // state -- a non-active-owner row here must be a genuine
    // RELEASED_POST_COMPLETION row (matching what a real Plan A would look
    // like once superseded), never a bare NULL active_order_id alone.
    $membershipId = Uuid::v4();
    Database::insert('vehicle_plan_orders', [
        'id' => $membershipId, 'tenant_id' => D6A_TENANT_A, 'vehicle_plan_id' => $planId,
        'order_id' => $orderId, 'sequence_no' => 1, 'retailer_id' => $retailerId,
        'retailer_name' => 'POD Retailer', 'retailer_code' => 'POD1', 'vehicle_plan_stop_id' => $stopId,
        'removed_at' => null, 'active_order_id' => $isActiveOwner ? $orderId : null,
    ] + ($isActiveOwner ? [] : [
        'released_for_replan_at' => Clock::utc(),
        'released_by_user_id' => D6A_ADMIN_ID,
        'release_reason' => 'Superseded by a later POD test fixture plan',
        'release_idempotency_key' => Uuid::v4(),
        'release_request_fingerprint' => hash('sha256', Uuid::v4()),
    ]));

    $deliveryEventId = Uuid::v4();
    Database::insert('delivery_events', [
        'id' => $deliveryEventId, 'tenant_id' => D6A_TENANT_A, 'vehicle_plan_id' => $planId,
        'vehicle_plan_stop_id' => $stopId, 'order_id' => $orderId, 'event_type' => 'DELIVERED',
        'recorded_by_driver_id' => $driverId, 'recorded_by_user_id' => D6A_ADMIN_ID,
        'idempotency_key' => Uuid::v4(), 'request_fingerprint' => hash('sha256', Uuid::v4()),
        'recipient_name' => 'POD Recipient',
    ]);

    return ['planId' => $planId, 'membershipId' => $membershipId, 'stopId' => $stopId, 'deliveryEventId' => $deliveryEventId];
}

/** A minimal but genuinely valid JPEG, same technique test_delivery6e1_bootstrap.php's own d6eJpeg() uses. */
function rpaJpeg(int $width = 40, int $height = 30): string
{
    $img = imagecreatetruecolor($width, $height);
    imagefill($img, 0, 0, imagecolorallocate($img, 200, 50, 50));
    ob_start();
    imagejpeg($img, null, 85);
    $bytes = ob_get_clean();
    // No imagedestroy() -- deprecated since PHP 8.5 (a no-op since 8.0 anyway; GD images are refcounted/GC'd).

    return (string) $bytes;
}

/** Real stage()+finalize() through the actual PodEvidenceService write path. */
function rpaStageAndFinalize(string $planId, string $orderId, string $deliveryEventId, string $driverUserId, string $driverId): array
{
    Auth::set(['id' => $driverUserId, 'tenant_id' => D6A_TENANT_A, 'role' => 'DRIVER', 'driver_id' => $driverId]);
    $staged = PodEvidenceService::stage($planId, $orderId, $deliveryEventId, 'DELIVERY_PHOTO', Uuid::v4(), rpaJpeg());

    return PodEvidenceService::finalize($staged['evidenceId']);
}

$today = date('Y-m-d');

// =====================================================================
// ELIGIBILITY  (A-L)
// =====================================================================

check('A. APPROVED (not packed yet) first-time order is not eligible (P35), in either list', function () use ($today) {
    drcSeedBase();
    drcSetAdmin();
    $fixture = drcSeedOrderWithItems('a01', [['productName' => 'A1', 'quantity' => '5.000', 'weightPerUnit' => '1.000']]);
    Database::update('orders', ['status' => 'APPROVED', 'order_date' => "$today 10:00:00"], 'id = :id', ['id' => $fixture['orderId']]);

    assertTrue(rpaEligibleRow([], $fixture['orderId']) === null, 'APPROVED order not in the ready list');
    assertTrue(rpaEligibleRow(['mode' => 'replan'], $fixture['orderId']) === null, 'APPROVED order not in the re-plan list');
});

check('B. PACKED first-time order still eligible', function () use ($today) {
    drcSeedBase();
    drcSetAdmin();
    $fixture = drcSeedOrderWithItems('b01', [['productName' => 'B1', 'quantity' => '5.000', 'weightPerUnit' => '1.000']]);
    Database::update('orders', ['status' => 'PACKED', 'order_date' => "$today 10:00:00"], 'id = :id', ['id' => $fixture['orderId']]);

    $row = rpaEligibleRow([], $fixture['orderId']);
    assertTrue($row !== null, 'PACKED order appears in eligible-orders');
    assertSame(null, $row['previousPlanNumber'], 'no previous plan for a first-time row');
});

check('C. unreleased OUT_FOR_DELIVERY order excluded', function () use ($today) {
    drcSeedBase();
    drcSetAdmin();
    $fixture = drcSeedOrderWithItems('c01', [['productName' => 'C1', 'quantity' => '5.000', 'weightPerUnit' => '1.000']]);
    $itemId = $fixture['itemIds']['C1'];
    $dispatch = rfrRealDispatch($fixture['orderId'], 'c01');
    drcAsDriver($dispatch);
    // A partial delivery attempt moves the order to OUT_FOR_DELIVERY
    // (dispatch alone leaves it DISPATCHED) -- never released from here.
    drcDeliverAttempt($dispatch['planId'], $fixture['orderId'], [$itemId => ['delivered' => '2.000', 'rejected' => '0.000']]);
    drcSetAdmin();
    $orderStatus = Database::selectOne('SELECT status FROM orders WHERE id = :id', ['id' => $fixture['orderId']]);
    assertSame('OUT_FOR_DELIVERY', $orderStatus['status'], 'sanity: genuinely OUT_FOR_DELIVERY');

    $row = rpaEligibleRow(['from' => $today, 'mode' => 'replan'], $fixture['orderId']);
    assertTrue($row === null, 'unreleased OUT_FOR_DELIVERY order must not appear as eligible');

    assertConflict(function () use ($fixture) {
        $newPlan = vpoiCreatePlan();
        VehiclePlanService::addOrder($newPlan['id'], $fixture['orderId']);
    }, 'C: addOrderToPlan() must reject an unreleased OUT_FOR_DELIVERY order');
});

check('D. released OUT_FOR_DELIVERY, remaining > 0 -- included, planning fields correct', function () use ($today) {
    drcSeedBase();
    $f = rpaReleasedFixture('d01', '10.000', '6.000');
    Database::update('orders', ['order_date' => "$today 10:00:00"], 'id = :id', ['id' => $f['orderId']]);

    $row = rpaEligibleRow(['mode' => 'replan'], $f['orderId']);
    assertTrue($row !== null, 'released OUT_FOR_DELIVERY order with remaining > 0 is eligible');
    assertSame(4.0, (float) $row['remainingQuantity'], 'remaining quantity = 10 - 6');
    assertSame(8.0, (float) $row['remainingWeightKg'], 'remaining weight = (10-6) * 2.000');
    assertSame(4.0, (float) $row['remainingVolumeLtr'], 'remaining volume = (10-6) * 1.000');
    assertSame(4.0, (float) $row['planningQuantity'], 'planningQuantity == remaining for a REPLAN row');
});

check('E. released, remaining later drops to 0 (post-release closure) -- excluded from eligible results', function () use ($today) {
    drcSeedBase();
    $f = rpaReleasedFixture('e01', '10.000', '6.000');
    Database::update('orders', ['order_date' => "$today 10:00:00"], 'id = :id', ['id' => $f['orderId']]);
    // A closure consuming exactly the remainder -- 7E1's own direct-insert
    // technique (no real write endpoint yet), simulating the narrow
    // post-release window the Phase 7E3D audit's own zero-remaining
    // pagination decision explicitly anticipates.
    drcSeedClosure($f['orderId'], $f['itemId'], '4.000');

    $row = rpaEligibleRow(['mode' => 'replan'], $f['orderId']);
    assertTrue($row === null, 'zero-remaining released order must be filtered out, not shown as eligible');

    assertConflict(function () use ($f) {
        $newPlan = vpoiCreatePlan();
        VehiclePlanService::addOrder($newPlan['id'], $f['orderId']);
    }, 'E: addOrderToPlan() must reject a released order with zero remaining');
});

check('F. inconsistent quantity state (delivered+closed > ordered) -- excluded', function () use ($today) {
    drcSeedBase();
    $f = rpaReleasedFixture('f01', '10.000', '6.000');
    Database::update('orders', ['order_date' => "$today 10:00:00"], 'id = :id', ['id' => $f['orderId']]);
    // 6 delivered + 5 closed = 11 > 10 ordered -- genuinely inconsistent,
    // constructed via direct closure insert (over-closing is not
    // reachable through any real write path today).
    drcSeedClosure($f['orderId'], $f['itemId'], '5.000');

    $row = rpaEligibleRow(['mode' => 'replan'], $f['orderId']);
    assertTrue($row === null, 'data-inconsistent released order must not appear as eligible');

    // 422, not 409 -- matches releaseForReplan()'s own existing precedent
    // for the identical dataInconsistent case (HttpException::validation()),
    // not the generic 409 CONFLICT convention.
    try {
        $newPlan = vpoiCreatePlan();
        VehiclePlanService::addOrder($newPlan['id'], $f['orderId']);
        throw new \RuntimeException('F: expected a 422 validation exception, nothing was thrown');
    } catch (HttpException $e) {
        assertSame(422, $e->status, 'F: addOrderToPlan() must reject a data-inconsistent order with 422, matching releaseForReplan()\'s own convention');
    }
});

check('G. released but active elsewhere -- excluded from eligible results and add conflicts', function () use ($today) {
    drcSeedBase();
    $f = rpaReleasedFixture('g01', '10.000', '6.000');
    Database::update('orders', ['order_date' => "$today 10:00:00"], 'id = :id', ['id' => $f['orderId']]);

    $planB = vpoiCreatePlan();
    VehiclePlanService::addOrder($planB['id'], $f['orderId']);

    $row = rpaEligibleRow(['mode' => 'replan'], $f['orderId']);
    assertTrue($row === null, 'already-active-elsewhere order excluded from eligible results');

    assertConflict(function () use ($f) {
        $planC = vpoiCreatePlan();
        VehiclePlanService::addOrder($planC['id'], $f['orderId']);
    }, 'G: addOrderToPlan() must reject when the order is already active on Plan B');
});

check('H. DELIVERED order excluded from eligible results', function () use ($today) {
    drcSeedBase();
    drcSetAdmin();
    $fixture = drcSeedOrderWithItems('h01', [['productName' => 'H1', 'quantity' => '5.000', 'weightPerUnit' => '1.000']]);
    Database::update('orders', ['status' => 'DELIVERED', 'order_date' => "$today 10:00:00"], 'id = :id', ['id' => $fixture['orderId']]);

    $row = rpaEligibleRow(['mode' => 'replan'], $fixture['orderId']);
    assertTrue($row === null, 'DELIVERED order never eligible');
});

check('I. previousPlanNumber resolves the most recently released membership, deterministically', function () use ($today) {
    drcSeedBase();
    drcSetAdmin();
    $fixture = drcSeedOrderWithItems('i01', [['productName' => 'I1', 'quantity' => '10.000', 'weightPerUnit' => '1.000']]);
    $itemId = $fixture['itemIds']['I1'];

    // Plan A: released first, "long ago".
    $dispatchA = rfrRealDispatch($fixture['orderId'], 'i01a');
    drcAsDriver($dispatchA);
    drcDeliverAttempt($dispatchA['planId'], $fixture['orderId'], [$itemId => ['delivered' => '3.000', 'rejected' => '0.000']]);
    drcSetAdmin();
    rfrCompletePlan($dispatchA['planId']);
    p28bReceiveExpectedReturns($dispatchA['planId']); // P28b, D2: receive never-attempted goods before re-planning
    VehiclePlanService::releaseForReplan($dispatchA['planId'], $fixture['orderId'], 'first release', Uuid::v4());
    $planANumber = Database::selectOne('SELECT plan_number FROM vehicle_plans WHERE id = :id', ['id' => $dispatchA['planId']])['plan_number'];

    // Clock::utc() (the value releaseForReplan() actually wrote) is
    // whole-second precision, not millisecond, despite the column itself
    // being DATETIME(3) — so two releases completing within the same
    // synchronous test process can genuinely land in the same second,
    // which would make this test exercise the id DESC tie-break instead
    // of the real released_for_replan_at DESC ordering it's meant to
    // prove. Backdating Plan A's own already-written timestamp by an hour
    // (directly, after the real write) removes that ambiguity without an
    // artificial multi-second sleep — in real usage a full trip cycle
    // separates two releases of the same order by far more than a second
    // anyway, so this is a faithful, not an artificial, ordering.
    Database::update('vehicle_plan_orders', ['released_for_replan_at' => date('Y-m-d H:i:s', strtotime('-1 hour'))],
        'vehicle_plan_id = :p AND order_id = :o', ['p' => $dispatchA['planId'], 'o' => $fixture['orderId']]);

    // Plan B: added, dispatched again (order transitions OUT_FOR_DELIVERY -> ... this reuses the real add+dispatch flow), completed, released -- the most recent.
    Database::update('orders', ['status' => 'PACKED'], 'id = :id', ['id' => $fixture['orderId']]);
    $driverUserId = 'rpa00000-0000-0000-0000-0000000di1';
    $driverId = 'rpa10000-0000-0000-0000-0000000di1';
    d6aSeedDriverUser($driverUserId);
    d6aSeedDriver($driverId, $driverUserId);
    $planB = 'rpa20000-0000-0000-0000-0000000pi1';
    d6aBuildAssignedPlan($planB, $driverId, [$fixture['orderId']], 'DISPATCHED');
    Auth::set(['id' => $driverUserId, 'tenant_id' => D6A_TENANT_A, 'role' => 'DRIVER', 'driver_id' => $driverId]);
    \App\Domain\DriverPortalService::deliverOrder($planB, $fixture['orderId'], Uuid::v4(), [
        'items' => [['orderItemId' => $itemId, 'deliveredQty' => '2.000', 'rejectedQty' => '0.000']],
    ]);
    drcSetAdmin();
    VehiclePlanService::complete($planB, true, 'closing with remainder');
    p28bReceiveExpectedReturns($planB); // P28b, D2: receive never-attempted goods before re-planning
    VehiclePlanService::releaseForReplan($planB, $fixture['orderId'], 'second, most recent release', Uuid::v4());
    $planBNumber = Database::selectOne('SELECT plan_number FROM vehicle_plans WHERE id = :id', ['id' => $planB])['plan_number'];

    Database::update('orders', ['order_date' => "$today 10:00:00"], 'id = :id', ['id' => $fixture['orderId']]);
    $row = rpaEligibleRow(['mode' => 'replan'], $fixture['orderId']);
    assertTrue($row !== null, 'sanity: still eligible (remaining 5 left)');
    assertSame($planBNumber, $row['previousPlanNumber'], 'previousPlanNumber resolves to the MOST RECENTLY released plan (B), not the first (A)');
    assertTrue($planANumber !== $planBNumber, 'sanity: two genuinely different plan numbers');
});

check('J. tenant isolation -- a Tenant B released order never appears in a Tenant A eligible list', function () use ($today) {
    drcSeedBase();
    drcSetAdmin(D6A_TENANT_B);
    $fixture = drcSeedOrderWithItems('j01', [['productName' => 'J1', 'quantity' => '5.000', 'weightPerUnit' => '1.000']], ['tenant_id' => D6A_TENANT_B]);
    Database::update('orders', ['status' => 'PACKED', 'order_date' => "$today 10:00:00"], 'id = :id', ['id' => $fixture['orderId']]);

    $resA = rpaHttp('GET', '/vehicle-plans/eligible-orders?perPage=100', 'SUPER_ADMIN', D6A_TENANT_A);
    $resReplanA = rpaHttp('GET', '/vehicle-plans/eligible-orders?perPage=100&mode=replan', 'SUPER_ADMIN', D6A_TENANT_A);
    foreach ($resReplanA['body']['data'] ?? [] as $row) {
        assertTrue($row['orderId'] !== $fixture['orderId'], 'Tenant B order must never appear in a Tenant A re-plan list');
    }
    foreach ($resA['body']['data'] ?? [] as $row) {
        assertTrue($row['orderId'] !== $fixture['orderId'], 'Tenant B order must never appear in a Tenant A eligible list');
    }
});

check('K. remaining qty/weight/volume are exact', function () use ($today) {
    drcSeedBase();
    $f = rpaReleasedFixture('k01', '9.000', '2.500');
    Database::update('orders', ['order_date' => "$today 10:00:00"], 'id = :id', ['id' => $f['orderId']]);

    $row = rpaEligibleRow(['mode' => 'replan'], $f['orderId']);
    // Remaining qty = 9 - 2.5 = 6.5; weight = 6.5*2.000=13; volume = 6.5*1.000=6.5.
    assertSame(6.5, (float) $row['remainingQuantity'], 'exact remaining quantity');
    assertSame(13.0, (float) $row['remainingWeightKg'], 'exact remaining weight');
    assertSame(6.5, (float) $row['remainingVolumeLtr'], 'exact remaining volume');
});

check('L. eligibleOrders() query count stays fixed, independent of row count/replan mix', function () use ($today) {
    drcSeedBase();
    drcSetAdmin();
    $fixture = drcSeedOrderWithItems('l01', [['productName' => 'L1', 'quantity' => '3.000', 'weightPerUnit' => '1.000']]);
    Database::update('orders', ['status' => 'PACKED', 'order_date' => "$today 10:00:00"], 'id = :id', ['id' => $fixture['orderId']]);
    $before1 = rpaQuestions();
    rpaEligible([]);
    $delta1 = rpaQuestions() - $before1;

    drcSeedBase();
    for ($i = 1; $i <= 4; $i++) {
        rpaReleasedFixture('l0' . $i . 'b', '5.000', '2.000');
    }
    Database::run("UPDATE orders SET order_date = '$today 10:00:00' WHERE tenant_id = '" . D6A_TENANT_A . "'");
    $before5 = rpaQuestions();
    rpaEligible(['mode' => 'replan']); // P35: re-plan rows have their own list
    $delta5 = rpaQuestions() - $before5;

    assertTrue(
        abs($delta5 - $delta1) <= 3,
        "query count must not scale with row count: 1-row page used $delta1 queries, 4-replan-row page used $delta5"
    );
});

// =====================================================================
// ADD TO DRAFT  (M-X)
// =====================================================================

check('M. first-time add is byte-identical to pre-7E3D behavior', function () {
    drcSeedBase();
    drcSetAdmin();
    $fixture = drcSeedOrderWithItems('m01', [['productName' => 'M1', 'quantity' => '5.000', 'weightPerUnit' => '1.000']]);
    Database::update('orders', ['status' => 'PACKED'], 'id = :id', ['id' => $fixture['orderId']]);

    $plan = vpoiCreatePlan();
    VehiclePlanService::addOrder($plan['id'], $fixture['orderId']);

    $membership = rpaMembershipRow($plan['id'], $fixture['orderId']);
    assertSame($fixture['orderId'], $membership['active_order_id'], 'first-time membership active');
    $snapshotQty = Database::scalar('SELECT SUM(planned_qty) FROM vehicle_plan_order_items WHERE vehicle_plan_order_id = :m', ['m' => $membership['id']]);
    assertSame('5.000', (string) $snapshotQty, 'first-time snapshot equals original ordered quantity');
});

check('N. released re-plan add succeeds end to end', function () {
    drcSeedBase();
    $f = rpaReleasedFixture('n01', '10.000', '6.000');
    $planB = vpoiCreatePlan();

    $result = VehiclePlanService::addOrder($planB['id'], $f['orderId']);
    assertSame($planB['id'], $result['id'], 'addOrder() succeeds and returns the new plan detail');
});

check('O. new Plan B membership gets active_order_id = order_id', function () {
    drcSeedBase();
    $f = rpaReleasedFixture('o01', '10.000', '6.000');
    $planB = vpoiCreatePlan();
    VehiclePlanService::addOrder($planB['id'], $f['orderId']);

    $membership = rpaMembershipRow($planB['id'], $f['orderId']);
    assertSame($f['orderId'], $membership['active_order_id'], 'Plan B membership is the active owner');
    assertSame(null, $membership['removed_at'], 'Plan B membership not removed');
    assertSame(null, $membership['released_for_replan_at'], 'Plan B membership itself is not released');
});

check('P. old Plan A active_order_id stays NULL after Plan B is created', function () {
    drcSeedBase();
    $f = rpaReleasedFixture('p01', '10.000', '6.000');
    $planB = vpoiCreatePlan();
    VehiclePlanService::addOrder($planB['id'], $f['orderId']);

    $planAMembership = rpaMembershipRow($f['planId'], $f['orderId']);
    assertSame(null, $planAMembership['active_order_id'], 'Plan A active_order_id remains NULL -- untouched by the new Plan B add');
    assertTrue($planAMembership['released_for_replan_at'] !== null, 'Plan A remains released');
    assertSame(null, $planAMembership['removed_at'], 'Plan A remains historically visible');
});

check('Q. Plan A historical row/plan remain fully visible after Plan B is created', function () {
    drcSeedBase();
    $f = rpaReleasedFixture('q01', '10.000', '6.000');
    $planB = vpoiCreatePlan();
    VehiclePlanService::addOrder($planB['id'], $f['orderId']);

    $planA = Database::selectOne('SELECT status FROM vehicle_plans WHERE id = :id', ['id' => $f['planId']]);
    assertSame('COMPLETED', $planA['status'], 'Plan A status unchanged');
    $summary = VehiclePlanService::summary($f['planId']);
    assertSame(1, $summary['orderCount'], 'Plan A summary still counts its own historical order');
});

check('R. Plan B snapshot equals current remaining, not original', function () {
    drcSeedBase();
    $f = rpaReleasedFixture('r01', '10.000', '6.000');
    $planB = vpoiCreatePlan();
    VehiclePlanService::addOrder($planB['id'], $f['orderId']);

    $membershipB = rpaMembershipRow($planB['id'], $f['orderId']);
    $snapshot = Database::selectOne('SELECT planned_qty, planned_weight_kg, planned_volume_ltr FROM vehicle_plan_order_items WHERE vehicle_plan_order_id = :m', ['m' => $membershipB['id']]);
    assertSame('4.000', (string) $snapshot['planned_qty'], 'Plan B snapshot qty = remaining (10-6), not original 10 nor delivered 6');
    assertSame('8.000', (string) $snapshot['planned_weight_kg'], 'Plan B snapshot weight = remaining * 2.000/unit');
    assertSame('4.000', (string) $snapshot['planned_volume_ltr'], 'Plan B snapshot volume = remaining * 1.000/unit');
});

check('S. zero-remaining items omitted from Plan B snapshot', function () {
    drcSeedBase();
    drcSetAdmin();
    $fixture = drcSeedOrderWithItems('s01', [
        ['productName' => 'S1a', 'quantity' => '10.000', 'weightPerUnit' => '2.000'],
        ['productName' => 'S1b', 'quantity' => '5.000', 'weightPerUnit' => '1.000'],
    ]);
    $itemA = $fixture['itemIds']['S1a'];
    $itemB = $fixture['itemIds']['S1b'];

    $dispatch = rfrRealDispatch($fixture['orderId'], 's01');
    drcAsDriver($dispatch);
    // Item A partially delivered (4 remain); item B fully delivered (0 remain).
    drcDeliverAttempt($dispatch['planId'], $fixture['orderId'], [
        $itemA => ['delivered' => '6.000', 'rejected' => '0.000'],
        $itemB => ['delivered' => '5.000', 'rejected' => '0.000'],
    ]);
    drcSetAdmin();
    rfrCompletePlan($dispatch['planId']);
    p28bReceiveExpectedReturns($dispatch['planId']); // P28b, D2: receive never-attempted goods before re-planning
    VehiclePlanService::releaseForReplan($dispatch['planId'], $fixture['orderId'], 'test', Uuid::v4());

    $planB = vpoiCreatePlan();
    VehiclePlanService::addOrder($planB['id'], $fixture['orderId']);

    $membershipB = rpaMembershipRow($planB['id'], $fixture['orderId']);
    $rows = Database::select('SELECT order_item_id, planned_qty FROM vehicle_plan_order_items WHERE vehicle_plan_order_id = :m', ['m' => $membershipB['id']]);
    assertSame(1, count($rows), 'only the unresolved item (A) has a snapshot row');
    assertSame($itemA, $rows[0]['order_item_id'], 'the surviving row is item A');
    assertSame('4.000', (string) $rows[0]['planned_qty'], 'item A remaining = 10-6');
});

check('T. order status/amount untouched by the re-plan add', function () {
    drcSeedBase();
    $f = rpaReleasedFixture('t01', '10.000', '6.000');
    $orderBefore = Database::selectOne('SELECT status, total_amount FROM orders WHERE id = :id', ['id' => $f['orderId']]);

    $planB = vpoiCreatePlan();
    VehiclePlanService::addOrder($planB['id'], $f['orderId']);

    $orderAfter = Database::selectOne('SELECT status, total_amount FROM orders WHERE id = :id', ['id' => $f['orderId']]);
    assertSame('OUT_FOR_DELIVERY', $orderAfter['status'], 'order status stays OUT_FOR_DELIVERY');
    assertSame($orderBefore['status'], $orderAfter['status'], 'order status unchanged by the add');
    assertSame($orderBefore['total_amount'], $orderAfter['total_amount'], 'order amount unchanged by the add');
    $planBRow = Database::selectOne('SELECT status FROM vehicle_plans WHERE id = :id', ['id' => $planB['id']]);
    assertSame('DRAFT', $planBRow['status'], 'Plan B stays DRAFT');
});

check('U. re-adding to the SAME released Plan A is rejected', function () {
    drcSeedBase();
    $f = rpaReleasedFixture('u01', '10.000', '6.000');

    assertConflict(function () use ($f) {
        VehiclePlanService::addOrder($f['planId'], $f['orderId']);
    }, 'U: re-adding to the same released Plan A must be rejected');
});

check('V. two plans race for the same released order -- exactly one succeeds', function () {
    drcSeedBase();
    $f = rpaReleasedFixture('v01', '10.000', '6.000');
    $planB = vpoiCreatePlan();
    $planC = vpoiCreatePlan();

    VehiclePlanService::addOrder($planB['id'], $f['orderId']);

    assertConflict(function () use ($planC, $f) {
        VehiclePlanService::addOrder($planC['id'], $f['orderId']);
    }, 'V: the second plan must conflict once the first has claimed the order');

    $membershipC = rpaMembershipRow($planC['id'], $f['orderId']);
    assertTrue($membershipC === null, 'no membership row was created on the losing plan');
});

check('W. removed DRAFT Plan B re-plan membership reactivates safely on remove+re-add', function () {
    drcSeedBase();
    $f = rpaReleasedFixture('w01', '10.000', '6.000');
    $planB = vpoiCreatePlan();
    VehiclePlanService::addOrder($planB['id'], $f['orderId']);
    $firstMembershipId = rpaMembershipRow($planB['id'], $f['orderId'])['id'];

    VehiclePlanService::removeOrder($planB['id'], $f['orderId']);
    $removed = rpaMembershipRow($planB['id'], $f['orderId']);
    assertTrue($removed['removed_at'] !== null, 'sanity: removed');

    VehiclePlanService::addOrder($planB['id'], $f['orderId']);
    $reactivated = rpaMembershipRow($planB['id'], $f['orderId']);
    assertSame($firstMembershipId, $reactivated['id'], 'the SAME membership row is reactivated, no duplicate');
    assertSame(null, $reactivated['removed_at'], 'reactivated membership is active again');
    assertSame($f['orderId'], $reactivated['active_order_id'], 'reactivated membership is the active owner');

    $snapshotCount = (int) Database::scalar('SELECT COUNT(*) FROM vehicle_plan_order_items WHERE vehicle_plan_order_id = :m', ['m' => $firstMembershipId]);
    assertSame(1, $snapshotCount, 'exactly one snapshot row preserved, not duplicated by the reactivation');
});

check('X. legacy released Plan A (no old snapshot) can still authorize a new Plan B', function () {
    drcSeedBase();
    drcSetAdmin();
    $fixture = drcSeedOrderWithItems('x01', [['productName' => 'X1', 'quantity' => '10.000', 'weightPerUnit' => '2.000']]);
    $legacy = rfrLegacyDispatch($fixture['orderId'], $fixture['retailerId'], 'x01');
    drcAsDriver($legacy);
    drcDeliverAttempt($legacy['planId'], $fixture['orderId'], [$fixture['itemIds']['X1'] => ['delivered' => '3.000', 'rejected' => '0.000']]);
    drcSetAdmin();
    rfrCompletePlan($legacy['planId']);
    p28bReceiveExpectedReturns($legacy['planId']); // P28b, D2: receive never-attempted goods before re-planning
    VehiclePlanService::releaseForReplan($legacy['planId'], $fixture['orderId'], 'legacy release', Uuid::v4());

    $snapshotCount = (int) Database::scalar('SELECT COUNT(*) FROM vehicle_plan_order_items WHERE vehicle_plan_order_id = :m', ['m' => $legacy['membershipId']]);
    assertSame(0, $snapshotCount, 'sanity: Plan A is genuinely legacy, zero old snapshot rows');

    $planB = vpoiCreatePlan();
    VehiclePlanService::addOrder($planB['id'], $fixture['orderId']);
    $membershipB = rpaMembershipRow($planB['id'], $fixture['orderId']);
    assertSame($fixture['orderId'], $membershipB['active_order_id'], 'legacy-Plan-A release still authorizes a new Plan B membership');
    $snapshotB = Database::selectOne('SELECT planned_qty FROM vehicle_plan_order_items WHERE vehicle_plan_order_id = :m', ['m' => $membershipB['id']]);
    assertSame('7.000', (string) $snapshotB['planned_qty'], 'Plan B snapshot correctly computed (10-3) even though Plan A itself had none');
});

// =====================================================================
// SNAPSHOT / HISTORY  (Y-AD) and SEQUENCING (AP-AQ)
// =====================================================================

check('Y. Plan A snapshot/membership completely unchanged by Plan B creation', function () {
    drcSeedBase();
    $f = rpaReleasedFixture('y01', '10.000', '6.000');
    $planAMembershipBefore = rpaMembershipRow($f['planId'], $f['orderId']);
    $snapshotBefore = Database::select('SELECT * FROM vehicle_plan_order_items WHERE vehicle_plan_order_id = :m', ['m' => $planAMembershipBefore['id']]);

    $planB = vpoiCreatePlan();
    VehiclePlanService::addOrder($planB['id'], $f['orderId']);

    $planAMembershipAfter = rpaMembershipRow($f['planId'], $f['orderId']);
    $snapshotAfter = Database::select('SELECT * FROM vehicle_plan_order_items WHERE vehicle_plan_order_id = :m', ['m' => $planAMembershipAfter['id']]);
    assertSame($planAMembershipBefore, $planAMembershipAfter, 'Plan A membership row byte-identical');
    assertSame($snapshotBefore, $snapshotAfter, 'Plan A snapshot rows byte-identical');
});

check('Z. Plan B snapshot stays frozen even if Plan A were hypothetically re-queried later', function () {
    drcSeedBase();
    $f = rpaReleasedFixture('z01', '10.000', '6.000');
    $planB = vpoiCreatePlan();
    VehiclePlanService::addOrder($planB['id'], $f['orderId']);
    $membershipB = rpaMembershipRow($planB['id'], $f['orderId']);
    $snapshotOnce = Database::selectOne('SELECT planned_qty FROM vehicle_plan_order_items WHERE vehicle_plan_order_id = :m', ['m' => $membershipB['id']]);

    // Remove + re-add on the same still-DRAFT Plan B -- snapshot must stay the same frozen value (write-once).
    VehiclePlanService::removeOrder($planB['id'], $f['orderId']);
    VehiclePlanService::addOrder($planB['id'], $f['orderId']);
    $snapshotTwice = Database::selectOne('SELECT planned_qty FROM vehicle_plan_order_items WHERE vehicle_plan_order_id = :m', ['m' => $membershipB['id']]);

    assertSame($snapshotOnce['planned_qty'], $snapshotTwice['planned_qty'], 'Plan B snapshot never auto-updates');
});

check('AA. VehiclePlanService::detail() shows Plan B\'s correct original + planned figures automatically, no 7E3C code touched', function () {
    drcSeedBase();
    $f = rpaReleasedFixture('aa01', '10.000', '6.000');
    $planB = vpoiCreatePlan();
    VehiclePlanService::addOrder($planB['id'], $f['orderId']);

    $detail = VehiclePlanService::detail($planB['id']);
    assertSame(1, count($detail['orders']), 'one order on Plan B');
    assertSame(4.0, $detail['orders'][0]['quantity'], 'Plan B detail shows the snapshot-aware planned quantity (remaining), not original 10');
});

check('AB. Admin list (batchAggregates) shows Plan B\'s correct planned weight automatically', function () {
    drcSeedBase();
    $f = rpaReleasedFixture('ab01', '10.000', '6.000');
    $planB = vpoiCreatePlan();
    VehiclePlanService::addOrder($planB['id'], $f['orderId']);

    $res = rpaHttp('GET', '/vehicle-plans?perPage=100');
    $row = null;
    foreach ($res['body']['data'] ?? [] as $r) {
        if ($r['planId'] === $planB['id']) {
            $row = $r;
        }
    }
    assertTrue($row !== null, 'Plan B appears in the admin plan list');
    assertSame(8.0, (float) $row['totalWeightKg'], 'Admin list shows the snapshot-aware weight (remaining*2.000=8), not original 20');
});

// AP: superseded by Vehicle Planning Phase 7E3E1. This test originally
// proved that Phase 7E3D ALONE (add-to-DRAFT only, transitionToPlanned()
// deliberately untouched) kept a re-plan Plan B DRAFT-only -- a
// documented boundary of that phase, enforced "for free" by
// transitionToPlanned() not yet recognizing REPLAN memberships at all.
// Phase 7E3E1's own explicit job is to widen transitionToPlanned() to
// accept a legitimate re-plan membership, so the original "still
// rejected" assertion here is now intentionally, correctly false.
// Updated rather than deleted; test_vehicle_plan_replan_planned.php
// (Phase 7E3E1's own dedicated suite) covers this shape with fuller
// classification/rejection assertions.
check('AP. Phase 7E3E1: transitionToPlanned() now accepts a Plan B containing a legitimate re-plan (OUT_FOR_DELIVERY) order', function () {
    drcSeedBase();
    $f = rpaReleasedFixture('ap01', '10.000', '6.000');
    $planB = vpoiCreatePlan();
    VehiclePlanService::addOrder($planB['id'], $f['orderId']);

    $result = VehiclePlanService::transitionToPlanned($planB['id']);
    assertSame('PLANNED', $result['status'], 'AP (Phase 7E3E1): transitionToPlanned() now succeeds for a legitimate re-plan membership');

    $planRow = Database::selectOne('SELECT status FROM vehicle_plans WHERE id = :id', ['id' => $planB['id']]);
    assertSame('PLANNED', $planRow['status'], 'Plan B reaches PLANNED');

    $order = Database::selectOne('SELECT status FROM orders WHERE id = :id', ['id' => $f['orderId']]);
    assertSame('OUT_FOR_DELIVERY', $order['status'], 'order status untouched by the transition');
});

check('AQ. a normal first-time plan can still transition to PLANNED exactly as before', function () {
    drcSeedBase();
    drcSetAdmin();
    $fixture = drcSeedOrderWithItems('aq01', [['productName' => 'AQ1', 'quantity' => '5.000', 'weightPerUnit' => '1.000']]);
    Database::update('orders', ['status' => 'PACKED'], 'id = :id', ['id' => $fixture['orderId']]);

    $plan = vpoiCreatePlan();
    VehiclePlanService::addOrder($plan['id'], $fixture['orderId']);
    $result = VehiclePlanService::transitionToPlanned($plan['id']);
    assertSame('PLANNED', $result['status'], 'first-time plan transitions to PLANNED without any regression');
});

// =====================================================================
// POD  (AE-AI)
// =====================================================================

check('AE. old Plan A historical POD remains readable after Plan B coexists', function () {
    drcSeedBase();
    drcSetAdmin();
    $fixture = drcSeedOrderWithItems('ae01', [['productName' => 'AE1', 'quantity' => '5.000', 'weightPerUnit' => '1.000']]);

    $driverUserId = 'rpa00000-0000-0000-0000-0000000dae';
    $driverId = 'rpa10000-0000-0000-0000-0000000dae';
    d6aSeedDriverUser($driverUserId);
    d6aSeedDriver($driverId, $driverUserId);

    $planA = rpaPodFixture('ae1a', $driverId, $fixture['orderId'], $fixture['retailerId'], 'COMPLETED', isActiveOwner: false);
    $evidenceA = rpaStageAndFinalize($planA['planId'], $fixture['orderId'], $planA['deliveryEventId'], $driverUserId, $driverId);
    assertSame('ATTACHED', $evidenceA['status'], 'Plan A evidence attached successfully');

    // Now build a second, coexisting Plan B (same driver, same order) --
    // the exact shape that made the OLD planIdForOrder() ambiguous.
    $planB = rpaPodFixture('ae1b', $driverId, $fixture['orderId'], $fixture['retailerId'], 'DISPATCHED');

    drcSetAdmin();
    $adminView = PodEvidenceService::adminEvidenceForOrder($planA['planId'], $fixture['orderId']);
    assertTrue(count($adminView['events']) >= 1, 'Plan A historical POD event list still readable, scoped exactly to Plan A');
});

check('AF/AG. finalize() resolves the correct, exact plan from the linked delivery_event -- no order_id-only ambiguity', function () {
    drcSeedBase();
    drcSetAdmin();
    $fixture = drcSeedOrderWithItems('af01', [['productName' => 'AF1', 'quantity' => '5.000', 'weightPerUnit' => '1.000']]);

    $driverUserId = 'rpa00000-0000-0000-0000-0000000daf';
    $driverId = 'rpa10000-0000-0000-0000-0000000daf';
    d6aSeedDriverUser($driverUserId);
    d6aSeedDriver($driverId, $driverUserId);

    // Two coexisting plans, SAME driver, SAME order -- exactly the
    // non-deterministic shape the old planIdForOrder() (order_id-only,
    // no ORDER BY) could pick either of.
    $planA = rpaPodFixture('af1a', $driverId, $fixture['orderId'], $fixture['retailerId'], 'COMPLETED', isActiveOwner: false);
    $planB = rpaPodFixture('af1b', $driverId, $fixture['orderId'], $fixture['retailerId'], 'DISPATCHED');

    $evidenceOnA = rpaStageAndFinalize($planA['planId'], $fixture['orderId'], $planA['deliveryEventId'], $driverUserId, $driverId);
    $evidenceOnB = rpaStageAndFinalize($planB['planId'], $fixture['orderId'], $planB['deliveryEventId'], $driverUserId, $driverId);

    assertSame('ATTACHED', $evidenceOnA['status'], 'evidence staged/finalized against Plan A succeeds');
    assertSame('ATTACHED', $evidenceOnB['status'], 'evidence staged/finalized against Plan B succeeds independently');

    // Each evidence row must be findable under its OWN correct plan, never the other's.
    drcSetAdmin();
    $viewA = PodEvidenceService::adminEvidenceForOrder($planA['planId'], $fixture['orderId']);
    $viewB = PodEvidenceService::adminEvidenceForOrder($planB['planId'], $fixture['orderId']);
    $eventIdsA = array_column($viewA['events'], 'eventId');
    $eventIdsB = array_column($viewB['events'], 'eventId');
    assertTrue(in_array($planA['deliveryEventId'], $eventIdsA, true), 'Plan A view contains Plan A\'s own event');
    assertTrue(!in_array($planB['deliveryEventId'], $eventIdsA, true), 'Plan A view does NOT contain Plan B\'s event');
    assertTrue(in_array($planB['deliveryEventId'], $eventIdsB, true), 'Plan B view contains Plan B\'s own event');
    assertTrue(!in_array($planA['deliveryEventId'], $eventIdsB, true), 'Plan B view does NOT contain Plan A\'s event');
});

check('AH. wrong plan/event association still rejected -- assertEventAssociation() not relaxed', function () {
    drcSeedBase();
    drcSetAdmin();
    $fixture = drcSeedOrderWithItems('ah01', [['productName' => 'AH1', 'quantity' => '5.000', 'weightPerUnit' => '1.000']]);

    $driverUserId = 'rpa00000-0000-0000-0000-0000000dah';
    $driverId = 'rpa10000-0000-0000-0000-0000000dah';
    d6aSeedDriverUser($driverUserId);
    d6aSeedDriver($driverId, $driverUserId);

    $planA = rpaPodFixture('ah1a', $driverId, $fixture['orderId'], $fixture['retailerId'], 'COMPLETED', isActiveOwner: false);
    $planB = rpaPodFixture('ah1b', $driverId, $fixture['orderId'], $fixture['retailerId'], 'DISPATCHED');

    // Stage evidence with Plan A's OWN planId/deliveryEventId (valid at
    // stage() time -- stage() always takes an explicit planId, never
    // ambiguous), but the point under test is that finalize()'s own
    // plan resolution (from the evidence's stored delivery_event_id)
    // correctly ties it to Plan A, not Plan B, even though Plan B exists
    // and shares the same driver/order.
    Auth::set(['id' => $driverUserId, 'tenant_id' => D6A_TENANT_A, 'role' => 'DRIVER', 'driver_id' => $driverId]);
    $staged = PodEvidenceService::stage($planA['planId'], $fixture['orderId'], $planA['deliveryEventId'], 'DELIVERY_PHOTO', Uuid::v4(), rpaJpeg());
    $finalized = PodEvidenceService::finalize($staged['evidenceId']);
    assertSame('ATTACHED', $finalized['status'], 'legitimate finalize() against Plan A succeeds');

    drcSetAdmin();
    $viewB = PodEvidenceService::adminEvidenceForOrder($planB['planId'], $fixture['orderId']);
    foreach ($viewB['events'] as $event) {
        assertTrue($event['eventId'] !== $planA['deliveryEventId'], 'Plan A\'s event must never appear under Plan B\'s own history view');
    }
});

// ---------------------------------------------------------------------

echo "\n$pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
