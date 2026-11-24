<?php declare(strict_types=1);

/**
 * Vehicle Planning Phase 6D1 — Vehicle Plan Completion Backend Foundation
 * test harness. Sequential scenarios (business rules, validation,
 * idempotency, snapshot content, tenant/role scope, Driver-write
 * rejection, financial safety, induced rollback). Genuine concurrent
 * scenarios live in test_delivery6d_concurrency.php — see that file for
 * why they cannot be honestly tested here.
 *
 * Run: php test_delivery6d.php
 */

require __DIR__ . '/test_delivery6a_bootstrap.php';
require_once __DIR__ . '/test_p28b_receive_helper.php';

use App\Core\Database;
use App\Core\HttpException;
use App\Domain\DriverPortalService;
use App\Domain\OrderService;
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

// ---- shared fixture ----------------------------------------------------

const D_RETAILER = 'd7000000-0000-0000-0000-000000000001';
const D_ADDRESS = 'd7000000-0000-0000-0000-000000000002';
const D_DRIVER_USER = '97000000-0000-0000-0000-000000000001';
const D_DRIVER = '97000000-0000-0000-0000-000000000002';

function d6dResetFixture(): void
{
    d6aSeedBase();
    d6aSeedRetailer(D_RETAILER);
    d6aSeedAddress(D_ADDRESS, D_RETAILER);
    d6aSeedDriverUser(D_DRIVER_USER);
    d6aSeedDriver(D_DRIVER, D_DRIVER_USER);
}

/** @return array<string,mixed> */
function d6dSnapshotFinancials(string $orderId, string $retailerId): array
{
    return [
        'orderStatus' => Database::scalar('SELECT status FROM orders WHERE id = :id', ['id' => $orderId]),
        'outstanding' => Database::scalar('SELECT outstanding_amount FROM retailers WHERE id = :id', ['id' => $retailerId]),
        'stockMovements' => (int) Database::scalar('SELECT COUNT(*) FROM stock_movements', []),
        'invoices' => (int) Database::scalar('SELECT COUNT(*) FROM invoices', []),
        'payments' => (int) Database::scalar('SELECT COUNT(*) FROM payments', []),
        'events' => (int) Database::scalar('SELECT COUNT(*) FROM delivery_events', []),
        'historyCount' => (int) Database::scalar('SELECT COUNT(*) FROM order_status_history WHERE order_id = :id', ['id' => $orderId]),
    ];
}

d6aSetAdmin();

// =========================================================================
// 1. All-delivered clean completion
// =========================================================================

check('1. all-delivered plan completes cleanly, no acknowledgement needed', function (): void {
    d6dResetFixture();
    $planId = 'd7100000-0000-0000-0000-000000000001';
    $oId = 'e7100000-0000-0000-0000-000000000001';
    d6aSeedOrder($oId, D_RETAILER, D_ADDRESS, ['status' => 'PACKED']);
    d6aBuildAssignedPlan($planId, D_DRIVER, [$oId], 'DISPATCHED');

    d6aSetDriver(D_DRIVER_USER, D_DRIVER);
    DriverPortalService::deliverOrder($planId, $oId, Uuid::v4(), []);

    d6aSetAdmin();
    $result = VehiclePlanService::complete($planId, false, null);

    assertSame('COMPLETED', $result['status'], 'plan status');
    assertTrue($result['completedAt'] !== null, 'completedAt set');
    assertSame(D6A_ADMIN_ID, $result['completedByUserId'], 'completedByUserId is server-derived');
    assertSame('Admin', $result['completedByName'], 'completedByName resolved');
    assertSame(null, $result['completionNotes'], 'no note needed for a clean completion');
    assertSame(null, $result['completionSnapshot'], 'no unresolved orders — snapshot null');
});

check('2. mixed delivered/cancelled is still clean — cancelled is a resolved bucket', function (): void {
    d6dResetFixture();
    $planId = 'd7100000-0000-0000-0000-000000000002';
    $o1 = 'e7100000-0000-0000-0000-000000000002';
    $o2 = 'e7100000-0000-0000-0000-000000000003';
    d6aSeedOrder($o1, D_RETAILER, D_ADDRESS, ['status' => 'PACKED']);
    d6aSeedOrder($o2, D_RETAILER, D_ADDRESS, ['status' => 'PACKED']);
    d6aBuildAssignedPlan($planId, D_DRIVER, [$o1, $o2], 'DISPATCHED');

    d6aSetDriver(D_DRIVER_USER, D_DRIVER);
    DriverPortalService::deliverOrder($planId, $o1, Uuid::v4(), []);

    d6aSetAdmin();
    p28bPreGoLiveCancel($o2, 'test cancel before completion'); // P28b: a pre-go-live cancellation (fixture)

    $result = VehiclePlanService::complete($planId, false, null);
    assertSame('COMPLETED', $result['status'], 'completes cleanly');
    assertSame(null, $result['completionSnapshot'], 'delivered+cancelled needs no snapshot');
});

// =========================================================================
// 3-5. Unresolved orders require acknowledgement + note
// =========================================================================

check('3. an unresolved PENDING order requires acknowledged=true and a note, else 422', function (): void {
    d6dResetFixture();
    $planId = 'd7100000-0000-0000-0000-000000000003';
    $oId = 'e7100000-0000-0000-0000-000000000004';
    d6aSeedOrder($oId, D_RETAILER, D_ADDRESS, ['status' => 'PACKED']);
    d6aBuildAssignedPlan($planId, D_DRIVER, [$oId], 'DISPATCHED');

    $threw = false;
    try {
        VehiclePlanService::complete($planId, false, null);
    } catch (HttpException $e) {
        $threw = true;
        assertSame(422, $e->status, 'validation status');
        assertTrue(isset($e->details['acknowledged']), 'acknowledged flagged');
        assertTrue(isset($e->details['completionNotes']), 'completionNotes flagged');
    }
    assertTrue($threw, 'must reject an unacknowledged, unresolved completion');

    $result = VehiclePlanService::complete($planId, true, 'Driver ran out of time, will retry tomorrow.');
    assertSame('COMPLETED', $result['status'], 'succeeds once acknowledged with a note');
    assertSame(1, count($result['completionSnapshot']), 'one unresolved order snapshotted');
    assertSame(null, $result['completionSnapshot'][0]['latestEventType'], 'a never-attempted order has no latest event at all — the PENDING bucket, not FAILED/SKIPPED');
});

check('4. a Failed/Skipped exception also requires acknowledgement + note', function (): void {
    d6dResetFixture();
    $planId = 'd7100000-0000-0000-0000-000000000004';
    $oId = 'e7100000-0000-0000-0000-000000000005';
    d6aSeedOrder($oId, D_RETAILER, D_ADDRESS, ['status' => 'PACKED']);
    d6aBuildAssignedPlan($planId, D_DRIVER, [$oId], 'DISPATCHED');

    d6aSetDriver(D_DRIVER_USER, D_DRIVER);
    DriverPortalService::failOrder($planId, $oId, Uuid::v4(), 'SHOP_CLOSED', 'closed today');

    d6aSetAdmin();
    $threw = false;
    try {
        VehiclePlanService::complete($planId, true, '   ');
    } catch (HttpException $e) {
        $threw = true;
        assertSame(422, $e->status, 'whitespace-only note is treated as empty');
    }
    assertTrue($threw, 'a whitespace-only note must be rejected, not silently accepted');

    $result = VehiclePlanService::complete($planId, true, 'Shop closed, will attempt redelivery.');
    assertSame(1, count($result['completionSnapshot']), 'one unresolved exception snapshotted');
    assertSame('FAILED', $result['completionSnapshot'][0]['latestEventType'], 'snapshot captures the latest event type');
    assertSame('SHOP_CLOSED', $result['completionSnapshot'][0]['latestEventReason'], 'and the reason');
});

check('5. missing note (acknowledged true, note omitted entirely) is rejected the same way', function (): void {
    d6dResetFixture();
    $planId = 'd7100000-0000-0000-0000-000000000005';
    $oId = 'e7100000-0000-0000-0000-000000000006';
    d6aSeedOrder($oId, D_RETAILER, D_ADDRESS, ['status' => 'PACKED']);
    d6aBuildAssignedPlan($planId, D_DRIVER, [$oId], 'DISPATCHED');

    $threw = false;
    try {
        VehiclePlanService::complete($planId, true, null);
    } catch (HttpException $e) {
        $threw = true;
        assertSame(422, $e->status, 'status');
    }
    assertTrue($threw, 'acknowledged alone, without a note, must not be sufficient');
});

// =========================================================================
// 6. Zero active orders defensive rejection
// =========================================================================

check('6. zero active orders on a DISPATCHED plan is rejected defensively', function (): void {
    d6dResetFixture();
    $planId = 'd7100000-0000-0000-0000-000000000006';
    $oId = 'e7100000-0000-0000-0000-000000000007';
    d6aSeedOrder($oId, D_RETAILER, D_ADDRESS, ['status' => 'PACKED']);
    d6aBuildAssignedPlan($planId, D_DRIVER, [$oId], 'DISPATCHED');

    // Structurally unreachable via any real write endpoint (removeOrder()
    // is DRAFT-only) — simulated here by directly soft-removing the
    // membership row, purely to exercise this defensive guard, never a
    // real app code path.
    Database::run(
        "UPDATE vehicle_plan_orders SET removed_at = NOW(3), active_order_id = NULL WHERE vehicle_plan_id = :p",
        ['p' => $planId]
    );

    $threw = false;
    try {
        VehiclePlanService::complete($planId, true, 'forced empty plan');
    } catch (HttpException $e) {
        $threw = true;
        assertSame(422, $e->status, 'business rule status');
    }
    assertTrue($threw, 'a plan with zero active orders must be rejected, not completed');
});

// =========================================================================
// 7. Historical dispatched plan, zero delivery_events
// =========================================================================

check('7. a historical DISPATCHED plan with zero delivery_events classifies everything pending and requires acknowledgement', function (): void {
    d6dResetFixture();
    $planId = 'd7100000-0000-0000-0000-000000000007';
    $oId = 'e7100000-0000-0000-0000-000000000008';
    d6aSeedOrder($oId, D_RETAILER, D_ADDRESS, ['status' => 'PACKED']);
    d6aBuildAssignedPlan($planId, D_DRIVER, [$oId], 'DISPATCHED');

    assertSame(0, (int) Database::scalar('SELECT COUNT(*) FROM delivery_events WHERE vehicle_plan_id = :p', ['p' => $planId]), 'sanity: zero events');

    $threw = false;
    try {
        VehiclePlanService::complete($planId, false, null);
    } catch (HttpException $e) {
        $threw = true;
    }
    assertTrue($threw, 'never attempted is still unresolved, not silently clean');

    $result = VehiclePlanService::complete($planId, true, 'Never attempted — vehicle broke down.');
    assertSame('COMPLETED', $result['status'], 'completes once acknowledged');
});

// =========================================================================
// 8-9. Idempotent repeat completion, immutable metadata
// =========================================================================

check('8/9. repeated completion is an idempotent no-op — a conflicting second note never overwrites the original', function (): void {
    d6dResetFixture();
    $planId = 'd7100000-0000-0000-0000-000000000008';
    $oId = 'e7100000-0000-0000-0000-000000000009';
    d6aSeedOrder($oId, D_RETAILER, D_ADDRESS, ['status' => 'PACKED']);
    d6aBuildAssignedPlan($planId, D_DRIVER, [$oId], 'DISPATCHED');

    d6aSetDriver(D_DRIVER_USER, D_DRIVER);
    DriverPortalService::deliverOrder($planId, $oId, Uuid::v4(), []);
    d6aSetAdmin();

    $first = VehiclePlanService::complete($planId, false, 'Original note.');
    $originalCompletedAt = $first['completedAt'];

    $auditCountAfterFirst = (int) Database::scalar(
        "SELECT COUNT(*) FROM audit_logs WHERE entity_type='vehicle_plan' AND entity_id=:id AND action='completed'",
        ['id' => $planId]
    );
    assertSame(1, $auditCountAfterFirst, 'exactly one completion audit row after the first call');

    // A materially different second call — different acknowledged/notes —
    // must still return the ORIGINAL result untouched.
    $second = VehiclePlanService::complete($planId, true, 'A completely different, conflicting note.');
    assertSame($first, $second, 'repeat completion returns the byte-identical original result');
    assertSame($originalCompletedAt, $second['completedAt'], 'completedAt never changes');
    assertSame('Original note.', $second['completionNotes'], 'the original note is never overwritten');

    $auditCountAfterSecond = (int) Database::scalar(
        "SELECT COUNT(*) FROM audit_logs WHERE entity_type='vehicle_plan' AND entity_id=:id AND action='completed'",
        ['id' => $planId]
    );
    assertSame(1, $auditCountAfterSecond, 'still exactly one audit row — no second write');
});

// =========================================================================
// 10. Wrong role / wrong tenant
// =========================================================================

check('10. wrong tenant is a 404, matching every other VehiclePlanService method\'s own convention', function (): void {
    d6dResetFixture();
    $planId = 'd7100000-0000-0000-0000-000000000010';
    $oId = 'e7100000-0000-0000-0000-000000000010';
    d6aSeedOrder($oId, D_RETAILER, D_ADDRESS, ['status' => 'PACKED']);
    d6aBuildAssignedPlan($planId, D_DRIVER, [$oId], 'DISPATCHED');

    \App\Core\Auth::set(['id' => D6A_ADMIN_ID, 'tenant_id' => D6A_TENANT_B, 'role' => 'SUPER_ADMIN']);
    $threw = false;
    try {
        VehiclePlanService::complete($planId, true, 'cross tenant attempt');
    } catch (HttpException $e) {
        $threw = true;
        assertSame(404, $e->status, 'cross-tenant plan is a 404, not a leaked 409');
    }
    assertTrue($threw, 'must reject');
    d6aSetAdmin();
});

// =========================================================================
// 11. Induced transaction rollback
// =========================================================================

check('11. a failure at the final vehicle_plans write (AFTER order-row locks/reads) rolls back the entire transaction', function (): void {
    d6dResetFixture();
    $planId = 'd7100000-0000-0000-0000-000000000011';
    $oId = 'e7100000-0000-0000-0000-000000000011';
    d6aSeedOrder($oId, D_RETAILER, D_ADDRESS, ['status' => 'PACKED']);
    d6aBuildAssignedPlan($planId, D_DRIVER, [$oId], 'DISPATCHED');

    $before = Database::selectOne('SELECT status, completed_at, completed_by_user_id, completion_notes, completion_snapshot FROM vehicle_plans WHERE id = :id', ['id' => $planId]);
    $auditBefore = (int) Database::scalar(
        "SELECT COUNT(*) FROM audit_logs WHERE entity_type='vehicle_plan' AND entity_id=:id AND action='completed'",
        ['id' => $planId]
    );

    Database::run('DROP TRIGGER IF EXISTS trg_d6d_inject_failure');
    Database::run(
        "CREATE TRIGGER trg_d6d_inject_failure BEFORE UPDATE ON vehicle_plans
         FOR EACH ROW
         BEGIN
           IF NEW.id = '$planId' AND NEW.status = 'COMPLETED' THEN
             SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Injected test failure for Phase 6D1 rollback verification';
           END IF;
         END"
    );

    $threw = false;
    try {
        VehiclePlanService::complete($planId, true, 'should never persist');
    } catch (\Throwable $e) {
        $threw = true;
    } finally {
        Database::run('DROP TRIGGER IF EXISTS trg_d6d_inject_failure');
    }
    assertTrue($threw, 'the injected failure must propagate, not be swallowed');

    $after = Database::selectOne('SELECT status, completed_at, completed_by_user_id, completion_notes, completion_snapshot FROM vehicle_plans WHERE id = :id', ['id' => $planId]);
    assertSame($before, $after, 'the plan row is EXACTLY as it was — status, completed_at, completed_by_user_id, completion_notes, completion_snapshot all unchanged');

    $auditAfter = (int) Database::scalar(
        "SELECT COUNT(*) FROM audit_logs WHERE entity_type='vehicle_plan' AND entity_id=:id AND action='completed'",
        ['id' => $planId]
    );
    assertSame($auditBefore, $auditAfter, 'no audit row was left behind by the rolled-back attempt');
});

// =========================================================================
// 12. Immutable snapshot after later order reconciliation
// =========================================================================

check('12. the completion snapshot stays immutable after a later order-status reconciliation; live progress reflects the new truth', function (): void {
    d6dResetFixture();
    $planId = 'd7100000-0000-0000-0000-000000000012';
    $oId = 'e7100000-0000-0000-0000-000000000012';
    d6aSeedOrder($oId, D_RETAILER, D_ADDRESS, ['status' => 'PACKED']);
    d6aBuildAssignedPlan($planId, D_DRIVER, [$oId], 'DISPATCHED');

    $result = VehiclePlanService::complete($planId, true, 'Unresolved at close of trip.');
    assertSame(1, count($result['completionSnapshot']), 'one unresolved order captured');
    assertSame('DISPATCHED', $result['completionSnapshot'][0]['status'], 'snapshot shows the order still DISPATCHED at completion time');

    // Reconciled through the EXISTING, unmodified generic order-status
    // path — exactly as Phase 6C's own audit recommended, no new
    // endpoint.
    p28bPreGoLiveCancel($oId, 'Reconciled after trip closed'); // P28b: a pre-go-live cancellation (fixture)

    $detail = VehiclePlanService::detail($planId);
    assertSame(1, count($detail['completionSnapshot']), 'the historical snapshot entry count is unchanged');
    assertSame('DISPATCHED', $detail['completionSnapshot'][0]['status'], 'the snapshot itself is frozen — still says DISPATCHED, never rewritten to CANCELLED');
    assertSame(1, $detail['deliveryProgress']['cancelled'], 'but LIVE deliveryProgress correctly reflects the order is now cancelled');
    assertSame(0, $detail['deliveryProgress']['pending'], 'and no longer counts as pending live');
});

// =========================================================================
// 13. Completed-plan Driver writes rejected
// =========================================================================

check('13. every one of the four Driver delivery-write actions is rejected on a COMPLETED plan', function (): void {
    d6dResetFixture();
    $planId = 'd7100000-0000-0000-0000-000000000013';
    $o1 = 'e7100000-0000-0000-0000-000000000013';
    $o2 = 'e7100000-0000-0000-0000-000000000014';
    d6aSeedOrder($o1, D_RETAILER, D_ADDRESS, ['status' => 'PACKED']);
    d6aSeedOrder($o2, D_RETAILER, D_ADDRESS, ['status' => 'PACKED']);
    d6aBuildAssignedPlan($planId, D_DRIVER, [$o1, $o2], 'DISPATCHED');
    $stopId = d6aStopIdForOrder($o1);

    VehiclePlanService::complete($planId, true, 'Closing trip with one unresolved order.');

    d6aSetDriver(D_DRIVER_USER, D_DRIVER);
    foreach ([
        fn () => DriverPortalService::recordArrival($planId, $stopId, Uuid::v4()),
        fn () => DriverPortalService::deliverOrder($planId, $o2, Uuid::v4(), []),
        fn () => DriverPortalService::failOrder($planId, $o2, Uuid::v4(), 'SHOP_CLOSED', null),
        fn () => DriverPortalService::skipOrder($planId, $o2, Uuid::v4(), null, null),
    ] as $i => $action) {
        $threw = false;
        try {
            $action();
        } catch (HttpException $e) {
            $threw = true;
            assertSame(409, $e->status, "action $i status");
        }
        assertTrue($threw, "action $i must be rejected on a COMPLETED plan");
    }
    d6aSetAdmin();
});

// =========================================================================
// 14. No financial mutation
// =========================================================================

check('14. completion itself causes zero financial or order-status mutation beyond what Delivered already legitimately did', function (): void {
    d6dResetFixture();
    $planId = 'd7100000-0000-0000-0000-000000000014';
    $oId = 'e7100000-0000-0000-0000-000000000015';
    d6aSeedOrder($oId, D_RETAILER, D_ADDRESS, ['status' => 'PACKED', 'sales_executive_id' => null]);
    d6aBuildAssignedPlan($planId, D_DRIVER, [$oId], 'DISPATCHED');

    $before = d6dSnapshotFinancials($oId, D_RETAILER);
    VehiclePlanService::complete($planId, true, 'Order never attempted.');
    $after = d6dSnapshotFinancials($oId, D_RETAILER);

    assertSame($before, $after, 'completing a plan with an unresolved order changes nothing about that order, its history, or any financial table');
});

echo "\n$pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
