<?php declare(strict_types=1);
/**
 * P28b test helper (not deployed). Owner decision D2: goods are never carried directly between trips — what a trip
 * never actioned is recorded as an expected return at Complete Plan and must be physically received before the order
 * can be re-planned. Re-planning suites written before P28b went straight from completion to re-plan; they now call
 * this helper right after completing the earlier trip, which records the receipt (saleable, through the real
 * DeliveryReturnService) exactly as the office would.
 */
require_once __DIR__ . '/src/autoload.php';

use App\Core\Database;
use App\Domain\DeliveryReturnService;
use App\Support\Money;
use App\Support\Uuid;

function p28bReceiveExpectedReturns(string $planId): void
{
    if ((int) Database::scalar("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'trip_return_expectations'") === 0) {
        return;
    }
    $byOrder = [];
    foreach (Database::select(
        'SELECT tre.id, tre.order_id, tre.expected_qty - COALESCE((SELECT SUM(drr.returned_qty) FROM delivery_rejection_returns drr
                 WHERE drr.trip_return_expectation_id = tre.id AND drr.reversed_at IS NULL), 0) AS pending
           FROM trip_return_expectations tre WHERE tre.vehicle_plan_id = :p',
        ['p' => $planId]
    ) as $row) {
        if (Money::compare((string) $row['pending'], '0') > 0) {
            $byOrder[$row['order_id']][] = ['tripReturnExpectationId' => $row['id'], 'returnQty' => (string) $row['pending'], 'disposition' => 'RESTOCK'];
        }
    }
    foreach ($byOrder as $orderId => $items) {
        DeliveryReturnService::receiveReturn($orderId, 'Test: goods physically back at the godown before re-planning (P28b, D2)', $items, Uuid::v4());
    }
}

/**
 * Models a trip that was completed BEFORE P28b went live (owner decision D4: no backfill): no expected-return record
 * and no completion marker. Used by the pre-P28b re-dispatch suites whose subject is exactly that legacy path — an
 * untouched remainder re-dispatched without a stock movement — which P28b deliberately keeps for older trips. The P28b
 * path (receipt first, then a deduction on re-dispatch) is covered by test_trip_returns_p28b.php.
 */
function p28bMarkCompletedBeforeGoLive(string $planId): void
{
    if ((int) Database::scalar("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'trip_return_expectations'") === 0) {
        return;
    }
    Database::run('DELETE FROM trip_return_expectations WHERE vehicle_plan_id = :p
                    AND NOT EXISTS (SELECT 1 FROM delivery_rejection_returns drr WHERE drr.trip_return_expectation_id = trip_return_expectations.id)', ['p' => $planId]);
    Database::run('UPDATE vehicle_plans SET trip_returns_recorded_at = NULL WHERE id = :p', ['p' => $planId]);
    // ...and P28b went live after that completion: the server-side cut-off the legacy cancellation exception keys on.
    if ((int) Database::scalar("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'trip_reconciliation_control'") > 0) {
        Database::run('INSERT IGNORE INTO trip_reconciliation_control (id) VALUES (1)');
        Database::run('UPDATE trip_reconciliation_control
                          SET go_live_at = GREATEST(COALESCE(go_live_at, \'1970-01-01\'), (SELECT DATE_ADD(completed_at, INTERVAL 1 SECOND) FROM vehicle_plans WHERE id = :p))
                        WHERE id = 1', ['p' => $planId]);
    }
}

/** The owner's separate policy decision (default DISABLED): suites that exercise the legacy cancellation turn it on. */
function p28bSetLegacyCancelException(bool $enabled): void
{
    Database::run('INSERT IGNORE INTO trip_reconciliation_control (id) VALUES (1)');
    Database::run('UPDATE trip_reconciliation_control SET legacy_cancel_exception = :v WHERE id = 1', ['v' => $enabled ? 'ENABLED' : 'DISABLED']);
}

/**
 * Fixture only: records a cancellation the way it happened BEFORE P28b — through the real OrderService::transition()
 * (P26 checks, restoreStock, history, notification) — for suites that need a historically cancelled order on a trip.
 * P28b refuses that cancellation while goods are on a dispatched vehicle trip; the helper hides the trips' dispatch
 * time for the duration of the call (so the guard sees no vehicle trip) and restores it, inside one transaction.
 */
function p28bPreGoLiveCancel(string $orderId, ?string $remarks): void
{
    Database::transaction(static function () use ($orderId, $remarks): void {
        $plans = Database::select(
            'SELECT vp.id, vp.dispatched_at FROM vehicle_plans vp JOIN vehicle_plan_orders vpo ON vpo.vehicle_plan_id = vp.id
              WHERE vpo.order_id = :o AND vp.dispatched_at IS NOT NULL', ['o' => $orderId]);
        foreach ($plans as $p) { Database::run('UPDATE vehicle_plans SET dispatched_at = NULL WHERE id = :p', ['p' => $p['id']]); }
        \App\Domain\OrderService::transition($orderId, 'CANCELLED', $remarks);
        foreach ($plans as $p) { Database::run('UPDATE vehicle_plans SET dispatched_at = :d WHERE id = :p', ['d' => $p['dispatched_at'], 'p' => $p['id']]); }
    });
}
