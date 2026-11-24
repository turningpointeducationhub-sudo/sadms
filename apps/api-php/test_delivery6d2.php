<?php declare(strict_types=1);

/**
 * Vehicle Planning Phase 6D2 — Driver completed-trip history window test
 * harness. Covers DriverPortalService::listAssignedPlans()'s new bounded
 * COMPLETED-plan visibility, plus a final confirmation sweep of the
 * read-only guarantees this phase depends on (already fully proven in
 * test_delivery6d.php test 13, re-confirmed here from the list/detail
 * angle instead of the write-rejection angle).
 *
 * Run: php test_delivery6d2.php
 */

require __DIR__ . '/test_delivery6a_bootstrap.php';

use App\Core\Auth;
use App\Core\Database;
use App\Core\HttpException;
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

// ---- fixture ------------------------------------------------------------

const H_RETAILER = 'd7d00000-0000-0000-0000-000000000001';
const H_ADDRESS = 'd7d00000-0000-0000-0000-000000000002';
const H_DRIVER_USER = '99000000-0000-0000-0000-000000000001';
const H_DRIVER = '99000000-0000-0000-0000-000000000002';

function h6dResetFixture(): array
{
    d6aSeedBase();
    d6aSeedRetailer(H_RETAILER);
    d6aSeedAddress(H_ADDRESS, H_RETAILER);
    d6aSeedDriverUser(H_DRIVER_USER);

    return d6aSeedDriver(H_DRIVER, H_DRIVER_USER);
}

/** Builds a DISPATCHED plan with one order, completes it, then rewrites completed_at to $daysAgo days in the past — the only way to genuinely exercise a time-boundary rule without waiting real days. */
function buildCompletedPlan(string $planId, string $orderId, int $daysAgo): void
{
    d6aSetAdmin();
    d6aSeedOrder($orderId, H_RETAILER, H_ADDRESS, ['status' => 'PACKED']);
    d6aBuildAssignedPlan($planId, H_DRIVER, [$orderId], 'DISPATCHED');
    // The fresh order is unattempted (pending) — acknowledge it so
    // complete() succeeds; these tests are about list-window visibility,
    // not the completion rule itself (already fully covered by
    // test_delivery6d.php).
    VehiclePlanService::complete($planId, true, 'Test completion for Phase 6D2 history-window fixtures.');

    Database::run(
        'UPDATE vehicle_plans SET completed_at = DATE_SUB(NOW(), INTERVAL :d DAY) WHERE id = :id',
        ['d' => $daysAgo, 'id' => $planId]
    );
}

// =========================================================================
// 1. Active plans remain fully visible
// =========================================================================

check('1. PLANNED and DISPATCHED plans remain fully visible, unaffected by the history-window change', function (): void {
    h6dResetFixture();
    $planned = 'd7d10000-0000-0000-0000-000000000001';
    $o1 = 'e7d10000-0000-0000-0000-000000000001';
    d6aSetAdmin();
    d6aSeedOrder($o1, H_RETAILER, H_ADDRESS, ['status' => 'PACKED']);
    d6aBuildAssignedPlan($planned, H_DRIVER, [$o1], 'PLANNED');

    $dispatched = 'd7d10000-0000-0000-0000-000000000002';
    $o2 = 'e7d10000-0000-0000-0000-000000000002';
    d6aSeedOrder($o2, H_RETAILER, H_ADDRESS, ['status' => 'PACKED']);
    d6aBuildAssignedPlan($dispatched, H_DRIVER, [$o2], 'DISPATCHED');

    Auth::set(['id' => H_DRIVER_USER, 'tenant_id' => D6A_TENANT_A, 'role' => 'DRIVER', 'driver_id' => H_DRIVER]);
    $ids = array_column(DriverPortalService::listAssignedPlans(), 'id');
    assertTrue(in_array($planned, $ids, true), 'PLANNED plan visible');
    assertTrue(in_array($dispatched, $ids, true), 'DISPATCHED plan visible');
});

// =========================================================================
// 2/3. Recently completed visible, old completed excluded
// =========================================================================

check('2/3. a plan completed 2 days ago is visible; one completed 10 days ago (past the 7-day window) is excluded', function (): void {
    h6dResetFixture();
    $recent = 'd7d20000-0000-0000-0000-000000000001';
    $old = 'd7d20000-0000-0000-0000-000000000002';
    buildCompletedPlan($recent, 'e7d20000-0000-0000-0000-000000000001', 2);
    buildCompletedPlan($old, 'e7d20000-0000-0000-0000-000000000002', 10);

    Auth::set(['id' => H_DRIVER_USER, 'tenant_id' => D6A_TENANT_A, 'role' => 'DRIVER', 'driver_id' => H_DRIVER]);
    $ids = array_column(DriverPortalService::listAssignedPlans(), 'id');
    assertTrue(in_array($recent, $ids, true), 'recently-completed plan (2 days ago) is visible');
    assertTrue(!in_array($old, $ids, true), 'a plan completed 10 days ago is excluded from the list');
});

check('2b. a plan completed exactly at the 7-day boundary is included (>=, not >)', function (): void {
    h6dResetFixture();
    $boundary = 'd7d20000-0000-0000-0000-000000000003';
    buildCompletedPlan($boundary, 'e7d20000-0000-0000-0000-000000000003', 7);

    Auth::set(['id' => H_DRIVER_USER, 'tenant_id' => D6A_TENANT_A, 'role' => 'DRIVER', 'driver_id' => H_DRIVER]);
    $ids = array_column(DriverPortalService::listAssignedPlans(), 'id');
    assertTrue(in_array($boundary, $ids, true), 'a plan completed exactly 7 days ago is still within the window');
});

// =========================================================================
// 4. Direct own completed-plan detail remains readable regardless of window
// =========================================================================

check('4. a completed plan far outside the list window is still directly readable via planDetail()', function (): void {
    h6dResetFixture();
    $planId = 'd7d40000-0000-0000-0000-000000000001';
    buildCompletedPlan($planId, 'e7d40000-0000-0000-0000-000000000001', 90);

    Auth::set(['id' => H_DRIVER_USER, 'tenant_id' => D6A_TENANT_A, 'role' => 'DRIVER', 'driver_id' => H_DRIVER]);
    $listIds = array_column(DriverPortalService::listAssignedPlans(), 'id');
    assertTrue(!in_array($planId, $listIds, true), 'sanity: excluded from the list at 90 days');

    $detail = DriverPortalService::planDetail($planId);
    assertSame('COMPLETED', $detail['status'], 'planDetail() has no status/time filter at all — still fully readable');
});

// =========================================================================
// 5. Foreign driver / tenant denied
// =========================================================================

check('5. a completed plan is denied to a foreign driver and a foreign tenant, exactly like an active one', function (): void {
    h6dResetFixture();
    $planId = 'd7d50000-0000-0000-0000-000000000001';
    buildCompletedPlan($planId, 'e7d50000-0000-0000-0000-000000000001', 1);

    $otherDriverUser = '99000000-0000-0000-0000-0000000000f1';
    $otherDriver = '99000000-0000-0000-0000-0000000000f2';
    d6aSeedDriverUser($otherDriverUser);
    d6aSeedDriver($otherDriver, $otherDriverUser);
    Auth::set(['id' => $otherDriverUser, 'tenant_id' => D6A_TENANT_A, 'role' => 'DRIVER', 'driver_id' => $otherDriver]);

    $threw = false;
    try {
        DriverPortalService::planDetail($planId);
    } catch (HttpException $e) {
        $threw = true;
        assertSame(404, $e->status, 'a foreign driver gets a 404, not a leaked 403');
    }
    assertTrue($threw, 'must deny');

    $listIds = array_column(DriverPortalService::listAssignedPlans(), 'id');
    assertTrue(!in_array($planId, $listIds, true), 'and it never appears in the foreign driver\'s own list either');
});

// =========================================================================
// 6. Inactive driver denied
// =========================================================================

check('6. an inactive driver is denied both the list and a completed plan\'s detail', function (): void {
    $driver = h6dResetFixture();
    $planId = 'd7d60000-0000-0000-0000-000000000001';
    buildCompletedPlan($planId, 'e7d60000-0000-0000-0000-000000000001', 1);

    d6aSetAdmin();
    Database::run('UPDATE drivers SET is_active = 0 WHERE id = :id', ['id' => H_DRIVER]);

    Auth::set(['id' => H_DRIVER_USER, 'tenant_id' => D6A_TENANT_A, 'role' => 'DRIVER', 'driver_id' => H_DRIVER]);
    $threw = false;
    try {
        DriverPortalService::listAssignedPlans();
    } catch (HttpException $e) {
        $threw = true;
        assertSame(403, $e->status, 'inactive driver status');
    }
    assertTrue($threw, 'inactive driver denied the list');

    $threw = false;
    try {
        DriverPortalService::planDetail($planId);
    } catch (HttpException $e) {
        $threw = true;
        assertSame(403, $e->status, 'inactive driver status on detail too');
    }
    assertTrue($threw, 'inactive driver denied the detail');
});

// =========================================================================
// 7. All four delivery actions reject COMPLETED (re-confirmed from the list/detail angle)
// =========================================================================

check('7. every one of the four Driver delivery-write actions is still rejected on a plan visible via the new history window', function (): void {
    h6dResetFixture();
    $planId = 'd7d70000-0000-0000-0000-000000000001';
    $orderId = 'e7d70000-0000-0000-0000-000000000001';
    buildCompletedPlan($planId, $orderId, 1);
    $stopId = d6aStopIdForOrder($orderId);

    Auth::set(['id' => H_DRIVER_USER, 'tenant_id' => D6A_TENANT_A, 'role' => 'DRIVER', 'driver_id' => H_DRIVER]);
    foreach ([
        fn () => DriverPortalService::recordArrival($planId, $stopId, Uuid::v4()),
        fn () => DriverPortalService::deliverOrder($planId, $orderId, Uuid::v4(), []),
        fn () => DriverPortalService::failOrder($planId, $orderId, Uuid::v4(), 'SHOP_CLOSED', null),
        fn () => DriverPortalService::skipOrder($planId, $orderId, Uuid::v4(), null, null),
    ] as $i => $action) {
        $threw = false;
        try {
            $action();
        } catch (HttpException $e) {
            $threw = true;
            assertSame(409, $e->status, "action $i status");
        }
        assertTrue($threw, "action $i must still be rejected — visible in history is not the same as writable");
    }
});

// =========================================================================
// 8. No finance in the Driver list/detail DTO
// =========================================================================

check('8. no financial field appears anywhere in the Driver list or detail response for a completed plan', function (): void {
    h6dResetFixture();
    $planId = 'd7d80000-0000-0000-0000-000000000001';
    buildCompletedPlan($planId, 'e7d80000-0000-0000-0000-000000000001', 1);

    Auth::set(['id' => H_DRIVER_USER, 'tenant_id' => D6A_TENANT_A, 'role' => 'DRIVER', 'driver_id' => H_DRIVER]);
    $listJson = json_encode(DriverPortalService::listAssignedPlans(), JSON_THROW_ON_ERROR);
    $detailJson = json_encode(DriverPortalService::planDetail($planId), JSON_THROW_ON_ERROR);

    // totalValue is a pre-existing, legitimate field on this DTO (the
    // goods-to-deliver total a driver has always seen, since Phase 5D) —
    // not a margin/cost/outstanding figure. What Phase 6D2 must NOT do is
    // leak Admin-only completion metadata into the Driver's read model.
    foreach (['outstandingAmount', 'completionNotes', 'completionSnapshot', 'completedByUserId', 'completedByName'] as $forbidden) {
        assertTrue(!str_contains($listJson, $forbidden), "list must not contain $forbidden");
        assertTrue(!str_contains($detailJson, $forbidden), "detail must not contain $forbidden");
    }
});

// =========================================================================
// 9. No new Driver write route / permission
// =========================================================================

check('9. routes.php still registers exactly the same six DRIVER-scoped routes (2 reads + 4 writes) — nothing new added for completion', function (): void {
    $routesFile = file_get_contents(__DIR__ . '/src/routes.php');
    $driverRouteCount = substr_count($routesFile, "'DRIVER'");
    // Updated for Phase 6E1: +3 for the new '/driver/...' Proof-of-Delivery
    // routes (stage/finalize/recovery-resolver), +1 more for 'DRIVER'
    // appearing in the shared evidence-view route's role array
    // (['SUPER_ADMIN', 'DRIVER']) — that route itself lives outside
    // '/driver/' (both roles reach it), which is why it is a 'DRIVER'
    // substring hit here but not a '/driver/' line hit in
    // test_delivery6a.php test 19 / test_delivery6b.php test 33.
    // Updated for P21 (2026-10-02): +2 approved DRIVER-only routes — POST .../orders/{orderId}/delivery-quote (read-only)
    // and POST .../orders/{orderId}/complete-delivery (the Delivered screen). Still a closed list: any other new route fails.
    // Updated for P22 (2026-10-07): +1 — the Ask SADMS role list ($assistantRoles), shared by exactly six read-only-help
    // /assistant/ routes. Still a closed list.
    assertSame(13, $driverRouteCount, '6 pre-existing DRIVER routes + 3 new Phase 6E1 /driver/ routes + 1 Phase 6E1 shared-role view route + 2 P21 + 1 P22 Ask SADMS role list — the history-window change itself touched a query, not the route table');
    // P21: the intent is "a driver can never complete a TRIP" (plan completion stays SUPER_ADMIN-only). P21's
    // per-order .../orders/{orderId}/complete-delivery is a delivery action, not plan completion, so the pattern now
    // targets a plan-level complete route under /driver/ specifically.
    assertTrue(!preg_match('#/driver/vehicle-plans/\{id\}/complete\b#', $routesFile), 'no Driver-facing plan-complete route exists anywhere');
    assertTrue(!preg_match("#'/driver/[^']*complete'[^\n]*'SUPER_ADMIN'|'/vehicle-plans/\{id\}/complete'[^\n]*'DRIVER'#", $routesFile), 'plan completion is not reachable by a driver');
});

echo "\n$pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
