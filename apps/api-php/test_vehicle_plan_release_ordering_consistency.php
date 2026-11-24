<?php declare(strict_types=1);

/**
 * Vehicle Planning Phase 7E3 cleanup — release-ordering consistency.
 *
 * Proves the `released_for_replan_at DESC, created_at DESC` tiebreak (fixed
 * in this cleanup turn, replacing the old `id DESC` tiebreak) resolves a
 * genuine SAME-SECOND release collision correctly and IDENTICALLY across
 * every surface that answers "what was this order's most recently released
 * plan":
 *
 *   - VehiclePlanController::previousPlanNumbers() (eligible-orders picker)
 *   - VehiclePlanService::previousPlanNumbersForOrders() (Plan detail)
 *   - VehiclePlanService::previousReleasedPlanNumbers() (redispatch audit)
 *   - DeliveryReconciliationService::forOrder() (releasedFromPlanNumber)
 *
 * The same-second collision is constructed DIRECTLY (never via an
 * artificial sleep): Clock::utc() is whole-second precision (see that
 * class's own doc comment), so this test writes both Plan A's and Plan B's
 * real, already-written released_for_replan_at values to the exact same
 * second after the real releaseForReplan() calls complete — a 100%
 * faithful reproduction of what two releases within the same second
 * naturally produce, not an artificial scenario. created_at is left
 * completely untouched (each membership's own real MySQL-assigned
 * DEFAULT CURRENT_TIMESTAMP(3), genuinely chronological).
 *
 * Real-DB, real-code style: every fixture goes through the real write
 * paths (addOrder, transitionToPlanned, dispatchPlan, complete,
 * releaseForReplan, DriverPortalService::deliverOrder) — only the
 * timestamp collision itself is constructed directly, the one fact no
 * synchronous test process can otherwise force deterministically.
 *
 * Run: php test_vehicle_plan_release_ordering_consistency.php
 */

require __DIR__ . '/test_vehicle_plan_release_bootstrap.php';
require_once __DIR__ . '/test_p28b_receive_helper.php';

use App\Core\Auth;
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

// ---------------------------------------------------------------------
// server lifecycle — reuses test_vehicle_plan_replan_add_router.php
// verbatim (already wires GET /vehicle-plans/eligible-orders against this
// exact bootstrap chain), on its own port.
// ---------------------------------------------------------------------

const ROC_PORT = 8109;
const ROC_BASE = 'http://127.0.0.1:' . ROC_PORT;

$process = proc_open(
    sprintf('exec php -S 127.0.0.1:%d %s', ROC_PORT, escapeshellarg(__DIR__ . '/test_vehicle_plan_replan_add_router.php')),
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
    $ch = curl_init(ROC_BASE . '/vehicle-plans/eligible-orders');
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
function rocHttp(string $method, string $path): array
{
    $ch = curl_init(ROC_BASE . $path);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-Test-Role: SUPER_ADMIN', 'X-Test-Tenant: ' . D6A_TENANT_A, 'X-Test-User: ' . D6A_ADMIN_ID],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 5,
    ]);
    $raw = curl_exec($ch);

    return ['status' => (int) curl_getinfo($ch, CURLINFO_HTTP_CODE), 'body' => $raw === '' || $raw === false ? [] : (json_decode($raw, true) ?? [])];
}

function rocEligibleRow(string $orderId): ?array
{
    $res = rocHttp('GET', '/vehicle-plans/eligible-orders?perPage=100&mode=replan'); // P35: re-plan rows have their own list
    foreach ($res['body']['data'] ?? [] as $row) {
        if ($row['orderId'] === $orderId) {
            return $row;
        }
    }

    return null;
}

// ---------------------------------------------------------------------
// fixture: real Plan A -> real Plan B, both released, forced to the
// EXACT SAME SECOND after the fact.
// ---------------------------------------------------------------------

check('SAME-SECOND CHAIN + CROSS-SURFACE CONSISTENCY: a rapid A->B->C chain, with A and B released in the identical second, resolves to Plan B (never Plan A) on every surface', function () {
    drcSeedBase();
    drcSetAdmin();
    $fixture = drcSeedOrderWithItems('roc1', [['productName' => 'Roc1', 'quantity' => '10.000', 'weightPerUnit' => '1.000']]);
    $itemId = $fixture['itemIds']['Roc1'];
    $orderId = $fixture['orderId'];

    // Plan A: real dispatch -> deliver 3 -> complete -> release.
    $dispatchA = rfrRealDispatch($orderId, 'rc1a');
    drcAsDriver($dispatchA);
    drcDeliverAttempt($dispatchA['planId'], $orderId, [$itemId => ['delivered' => '3.000', 'rejected' => '0.000']]);
    drcSetAdmin();
    rfrCompletePlan($dispatchA['planId']);
    p28bReceiveExpectedReturns($dispatchA['planId']); // P28b, D2: receive never-attempted goods before re-planning
    VehiclePlanService::releaseForReplan($dispatchA['planId'], $orderId, 'Release A', Uuid::v4());
    $planANumber = Database::selectOne('SELECT plan_number FROM vehicle_plans WHERE id = :id', ['id' => $dispatchA['planId']])['plan_number'];

    // Plan B: real addOrder -> transitionToPlanned -> real safe redispatch
    // -> deliver 2 more -> complete -> release. Its membership row is,
    // structurally, always created (real MySQL created_at) strictly AFTER
    // Plan A's own membership row — the fact the created_at tiebreak
    // depends on.
    $planB = vpoiCreatePlan(['driverId' => $dispatchA['driverId']]);
    VehiclePlanService::addOrder($planB['id'], $orderId);
    VehiclePlanService::transitionToPlanned($planB['id']);
    VehiclePlanService::dispatchPlan($planB['id']);

    Auth::set(['id' => $dispatchA['driverUserId'], 'tenant_id' => D6A_TENANT_A, 'role' => 'DRIVER', 'driver_id' => $dispatchA['driverId']]);
    DriverPortalService::deliverOrder($planB['id'], $orderId, Uuid::v4(), [
        'items' => [['orderItemId' => $itemId, 'deliveredQty' => '2.000', 'rejectedQty' => '0.000']],
    ]);
    drcSetAdmin();
    VehiclePlanService::complete($planB['id'], true, 'Plan B closed with remainder for ordering-consistency test.');
    p28bReceiveExpectedReturns($planB['id']); // P28b, D2: receive never-attempted goods before re-planning
    VehiclePlanService::releaseForReplan($planB['id'], $orderId, 'Release B', Uuid::v4());
    $planBNumber = Database::selectOne('SELECT plan_number FROM vehicle_plans WHERE id = :id', ['id' => $planB['id']])['plan_number'];

    assertTrue($planANumber !== $planBNumber, 'sanity: two genuinely different plan numbers');

    // Force the same-second collision: both releases' already-written
    // released_for_replan_at now read identically, to the second — exactly
    // what Clock::utc() (whole-second precision) would naturally produce
    // for two releases completing within the same second. created_at is
    // NOT touched on either row.
    $collisionSecond = Database::selectOne(
        'SELECT released_for_replan_at FROM vehicle_plan_orders WHERE vehicle_plan_id = :p AND order_id = :o',
        ['p' => $planB['id'], 'o' => $orderId]
    )['released_for_replan_at'];
    Database::update('vehicle_plan_orders', ['released_for_replan_at' => $collisionSecond],
        'vehicle_plan_id = :p AND order_id = :o', ['p' => $dispatchA['planId'], 'o' => $orderId]);

    $rowA = Database::selectOne('SELECT released_for_replan_at, created_at FROM vehicle_plan_orders WHERE vehicle_plan_id = :p AND order_id = :o',
        ['p' => $dispatchA['planId'], 'o' => $orderId]);
    $rowB = Database::selectOne('SELECT released_for_replan_at, created_at FROM vehicle_plan_orders WHERE vehicle_plan_id = :p AND order_id = :o',
        ['p' => $planB['id'], 'o' => $orderId]);
    assertSame($rowA['released_for_replan_at'], $rowB['released_for_replan_at'], 'sanity: the collision is real — both rows now report the identical released_for_replan_at');
    assertTrue($rowA['created_at'] !== $rowB['created_at'], 'sanity: created_at genuinely differs (Plan B\'s membership created after Plan A\'s)');

    // ---- Surface 1: VehiclePlanController::previousPlanNumbers() (eligible-orders picker) ----
    Database::update('orders', ['order_date' => date('Y-m-d') . ' 10:00:00'], 'id = :id', ['id' => $orderId]);
    $eligibleRow = rocEligibleRow($orderId);
    assertTrue($eligibleRow !== null, 'sanity: order still eligible (5 remaining)');
    assertSame($planBNumber, $eligibleRow['previousPlanNumber'], 'SURFACE 1 (eligible picker): previousPlanNumber is Plan B, never Plan A, despite the same-second collision');

    // ---- Build Plan C (real add) so detail()/redispatch-audit surfaces can be exercised ----
    $planC = vpoiCreatePlan(['driverId' => $dispatchA['driverId']]);
    VehiclePlanService::addOrder($planC['id'], $orderId);

    // ---- Surface 2: VehiclePlanService::detail() -> previousPlanNumber ----
    $detail = VehiclePlanService::detail($planC['id']);
    $detailRow = null;
    foreach ($detail['orders'] as $row) {
        if ($row['orderId'] === $orderId) {
            $detailRow = $row;
        }
    }
    assertTrue($detailRow !== null, 'sanity: order present on Plan C detail');
    assertSame($planBNumber, $detailRow['previousPlanNumber'], 'SURFACE 2 (Plan detail): previousPlanNumber is Plan B, never Plan A');

    // ---- Surface 3: redispatched_for_replan audit metadata ----
    VehiclePlanService::transitionToPlanned($planC['id']);
    VehiclePlanService::dispatchPlan($planC['id']);

    $auditRow = Database::selectOne(
        "SELECT changes FROM audit_logs WHERE action = 'redispatched_for_replan' AND entity_id = :o ORDER BY created_at DESC LIMIT 1",
        ['o' => $orderId]
    );
    assertTrue($auditRow !== null, 'sanity: redispatched_for_replan audit row exists for Plan C\'s real safe redispatch');
    $auditMetadata = json_decode((string) $auditRow['changes'], true, flags: JSON_THROW_ON_ERROR);
    assertSame($planBNumber, $auditMetadata['previousPlanNumber'], 'SURFACE 3 (redispatch audit): previousPlanNumber is Plan B, never Plan A');

    // ---- Surface 4: DeliveryReconciliationService::forOrder() -> releasedFromPlanNumber ----
    $reconciliation = DeliveryReconciliationService::forOrder($orderId);
    assertSame($planBNumber, $reconciliation['releasedFromPlanNumber'], 'SURFACE 4 (delivery reconciliation): releasedFromPlanNumber is Plan B, never Plan A');

    // ---- All four surfaces agree with each other, not merely with the fixture ----
    assertSame($eligibleRow['previousPlanNumber'], $detailRow['previousPlanNumber'], 'cross-surface: eligible picker and Plan detail agree');
    assertSame($detailRow['previousPlanNumber'], $auditMetadata['previousPlanNumber'], 'cross-surface: Plan detail and redispatch audit agree');
    assertSame($auditMetadata['previousPlanNumber'], $reconciliation['releasedFromPlanNumber'], 'cross-surface: redispatch audit and delivery reconciliation agree');
});

echo "\n$pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
