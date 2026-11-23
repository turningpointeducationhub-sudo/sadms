<?php declare(strict_types=1);

/**
 * Integration tests for Vehicle Planning Phase 7E1 — Delivery
 * Reconciliation (schema + read-only service + endpoint). Same style as
 * test_delivery7c.php: real local MySQL, real unmodified Database/Auth/
 * OrderService/VehiclePlanService/DriverPortalService, no PHPUnit in this
 * project.
 *
 * Run: php test_delivery_reconciliation.php
 */

require __DIR__ . '/test_delivery_reconciliation_bootstrap.php';

use App\Core\Auth;
use App\Core\Database;
use App\Core\HttpException;
use App\Domain\DeliveryReconciliationService;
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

function itemByName(array $result, string $name): array
{
    foreach ($result['items'] as $item) {
        if ($item['productName'] === $name) {
            return $item;
        }
    }
    throw new \RuntimeException("item '$name' not found in result");
}

// ---------------------------------------------------------------------
// Migration tests A-D.
// ---------------------------------------------------------------------

check('A. migration applies cleanly', function () {
    $out = shell_exec('mysql -u root sadms_delivery6a_test < ' . escapeshellarg(__DIR__ . '/database/migrations/2026_09_12_partial_delivery_closures.sql') . ' 2>&1');
    if (trim((string) $out) !== '') {
        throw new \RuntimeException('migration produced output/errors: ' . $out);
    }
});

check('B. migration applies twice cleanly (idempotent)', function () {
    $out = shell_exec('mysql -u root sadms_delivery6a_test < ' . escapeshellarg(__DIR__ . '/database/migrations/2026_09_12_partial_delivery_closures.sql') . ' 2>&1');
    if (trim((string) $out) !== '') {
        throw new \RuntimeException('second run produced output/errors: ' . $out);
    }
});

// Vehicle Planning Phase 7E4 — the composite-idempotency migration
// (widens uq_pdc_idempotency from (tenant_id, idempotency_key) to
// (tenant_id, idempotency_key, order_item_id), chosen as the FINAL
// idempotency model after the dedicated 7E4 idempotency-blocker audit
// rejected both the single-item-only endpoint and the derived-per-item-key
// workaround).
check('A2. composite-idempotency migration applies cleanly', function () {
    $out = shell_exec('mysql -u root sadms_delivery6a_test < ' . escapeshellarg(__DIR__ . '/database/migrations/2026_09_17_partial_delivery_closures_composite_idempotency.sql') . ' 2>&1');
    if (trim((string) $out) !== '') {
        throw new \RuntimeException('migration produced output/errors: ' . $out);
    }
});

check('B2. composite-idempotency migration applies twice cleanly (idempotent)', function () {
    $out = shell_exec('mysql -u root sadms_delivery6a_test < ' . escapeshellarg(__DIR__ . '/database/migrations/2026_09_17_partial_delivery_closures_composite_idempotency.sql') . ' 2>&1');
    if (trim((string) $out) !== '') {
        throw new \RuntimeException('second run produced output/errors: ' . $out);
    }
});

check('C. table/constraints/FKs correct', function () {
    $columns = Database::select("SHOW COLUMNS FROM partial_delivery_closures");
    $names = array_column($columns, 'Field');
    $expected = [
        'id', 'tenant_id', 'order_id', 'order_item_id', 'qty', 'reason',
        'source_vehicle_plan_id', 'source_delivery_event_id', 'source_delivery_event_item_id',
        'actor_user_id', 'remaining_before', 'remaining_after',
        'idempotency_key', 'request_fingerprint',
        'reversed_at', 'reversed_by_user_id', 'reversal_reason', 'created_at',
    ];
    foreach ($expected as $col) {
        if (!in_array($col, $names, true)) {
            throw new \RuntimeException("missing column: $col");
        }
    }

    $fks = Database::select(
        "SELECT CONSTRAINT_NAME FROM information_schema.TABLE_CONSTRAINTS
          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'partial_delivery_closures' AND CONSTRAINT_TYPE = 'FOREIGN KEY'"
    );
    $fkNames = array_column($fks, 'CONSTRAINT_NAME');
    foreach (['fk_pdc_tenant', 'fk_pdc_order', 'fk_pdc_order_item', 'fk_pdc_source_plan',
              'fk_pdc_source_event', 'fk_pdc_source_event_item', 'fk_pdc_actor', 'fk_pdc_reversed_by'] as $fk) {
        if (!in_array($fk, $fkNames, true)) {
            throw new \RuntimeException("missing FK: $fk");
        }
    }

    // Vehicle Planning Phase 7E4 — the FINAL idempotency model (composite
    // unique key, per the dedicated 7E4 idempotency-blocker audit) widened
    // this index from (tenant_id, idempotency_key) to (tenant_id,
    // idempotency_key, order_item_id). Asserted here by exact ordered
    // column composition, not merely "an index with this name exists" —
    // proves both that the new 3-column shape is present AND that the old
    // 2-column-only shape is gone (a lingering 2-column index would fail
    // this exact-match check even if a differently-named 3-column index
    // also existed).
    $uniqueColumns = Database::select(
        "SELECT COLUMN_NAME, SEQ_IN_INDEX FROM information_schema.STATISTICS
          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'partial_delivery_closures'
            AND NON_UNIQUE = 0 AND INDEX_NAME = 'uq_pdc_idempotency'
          ORDER BY SEQ_IN_INDEX ASC"
    );
    if ($uniqueColumns === []) {
        throw new \RuntimeException('missing unique index uq_pdc_idempotency');
    }
    $columnOrder = array_column($uniqueColumns, 'COLUMN_NAME');
    if ($columnOrder !== ['tenant_id', 'idempotency_key', 'order_item_id']) {
        throw new \RuntimeException(
            'uq_pdc_idempotency must be exactly UNIQUE(tenant_id, idempotency_key, order_item_id), got ('
            . implode(', ', $columnOrder) . ')'
        );
    }
});

check('C2. CHECK constraints actually reject bad rows', function () {
    drcSetAdmin();
    drcSeedBase();
    $fixture = drcSeedOrderWithItems('c2', [['productName' => 'Chk Product', 'quantity' => '10.000']]);
    $itemId = $fixture['itemIds']['Chk Product'];

    assertThrowsPdo(function () use ($fixture, $itemId) {
        drcSeedClosure($fixture['orderId'], $itemId, '0.000'); // qty must be > 0
    }, 'qty=0 should violate chk_pdc_qty_positive');

    assertThrowsPdo(function () use ($fixture, $itemId) {
        drcSeedClosure($fixture['orderId'], $itemId, '5.000', ['remaining_before' => '3.000', 'remaining_after' => '4.000']);
    }, 'remaining_after > remaining_before should violate chk_pdc_remaining_decreases');

    assertThrowsPdo(function () use ($fixture, $itemId) {
        drcSeedClosure($fixture['orderId'], $itemId, '5.000', ['reversed_at' => \App\Support\Clock::utc()]);
    }, 'reversed_at without reversed_by/reversal_reason should violate chk_pdc_reversal_pairing');
});

// Vehicle Planning Phase 7E4 — the composite unique key IS the actual race
// backstop under concurrency (never merely an application-level check-
// then-insert) — proven here directly against raw DB inserts, independent
// of closeRemaining()'s own application logic.
check('C3. composite UNIQUE(tenant_id, idempotency_key, order_item_id) — same key + different item allowed, same key + same item rejected', function () {
    drcSetAdmin();
    drcSeedBase();
    $fixture = drcSeedOrderWithItems('c3', [
        ['productName' => 'C3A', 'quantity' => '10.000'],
        ['productName' => 'C3B', 'quantity' => '10.000'],
    ]);
    $itemA = $fixture['itemIds']['C3A'];
    $itemB = $fixture['itemIds']['C3B'];
    $sharedKey = Uuid::v4();

    // Same tenant + same literal key + DIFFERENT order_item_id -- allowed
    // (this is the whole point of the composite key: it is what lets one
    // multi-item logical request store its client's single idempotency key
    // verbatim across multiple rows).
    drcSeedClosure($fixture['orderId'], $itemA, '2.000', ['idempotency_key' => $sharedKey]);
    drcSeedClosure($fixture['orderId'], $itemB, '3.000', ['idempotency_key' => $sharedKey]);

    $rows = Database::select('SELECT order_item_id FROM partial_delivery_closures WHERE idempotency_key = :k ORDER BY order_item_id ASC', ['k' => $sharedKey]);
    assertSame(2, count($rows), 'both rows under the same literal key were accepted');

    // Same tenant + same literal key + SAME order_item_id (a genuine
    // duplicate attempt against item A again) -- rejected at the DB level.
    assertThrowsPdo(function () use ($fixture, $itemA, $sharedKey) {
        drcSeedClosure($fixture['orderId'], $itemA, '1.000', ['idempotency_key' => $sharedKey]);
    }, 'same (tenant, idempotency_key, order_item_id) triple must violate the composite UNIQUE key');
});

check('D. no existing rows changed by the migration', function () {
    drcSetAdmin();
    drcSeedBase();
    $fixture = drcSeedOrderWithItems('d', [['productName' => 'Unchanged Product', 'quantity' => '5.000']]);
    $before = Database::selectOne('SELECT * FROM orders WHERE id = :id', ['id' => $fixture['orderId']]);

    // Re-running the migration a third time must not perturb this row.
    shell_exec('mysql -u root sadms_delivery6a_test < ' . escapeshellarg(__DIR__ . '/database/migrations/2026_09_12_partial_delivery_closures.sql') . ' 2>&1');

    $after = Database::selectOne('SELECT * FROM orders WHERE id = :id', ['id' => $fixture['orderId']]);
    assertSame($before, $after, 'order row must be byte-identical after re-running the migration');
});

function assertThrowsPdo(callable $fn, string $context): void
{
    try {
        $fn();
    } catch (\PDOException $e) {
        return;
    }
    throw new \RuntimeException("$context: expected a PDOException, nothing was thrown");
}

// ---------------------------------------------------------------------
// Reconciliation logic E-M.
// ---------------------------------------------------------------------

check('E. untouched order -> OPEN', function () {
    drcSetAdmin();
    drcSeedBase();
    $fixture = drcSeedOrderWithItems('e', [['productName' => 'Untouched', 'quantity' => '10.000']]);

    $result = DeliveryReconciliationService::forOrder($fixture['orderId']);

    assertSame('OPEN', $result['resolutionState'], 'resolutionState');
    assertSame('NONE', $result['deliveryProgress'], 'deliveryProgress');
    assertSame(10.0, $result['remainingQtyTotal'], 'remainingQtyTotal');
    assertSame([], $result['attempts'], 'attempts');
});

check('F. legacy DELIVERED with no delivery_event_items -> FULLY_DELIVERED', function () {
    drcSetAdmin();
    drcSeedBase();
    $fixture = drcSeedOrderWithItems('f', [['productName' => 'Legacy', 'quantity' => '10.000']], ['status' => 'DELIVERED']);

    $result = DeliveryReconciliationService::forOrder($fixture['orderId']);

    assertSame('FULLY_DELIVERED', $result['resolutionState'], 'resolutionState');
    assertSame('FULL', $result['deliveryProgress'], 'deliveryProgress');
    assertSame(0.0, $result['remainingQtyTotal'], 'remainingQtyTotal');
    assertSame(10.0, $result['deliveredQtyTotal'], 'deliveredQtyTotal (legacy display override)');
    assertSame(10.0, itemByName($result, 'Legacy')['cumulativeDeliveredQty'], 'per-item legacy delivered override');
});

check('G. partial 6/10 -> PARTIAL, remaining 4', function () {
    drcSetAdmin();
    drcSeedBase();
    $fixture = drcSeedOrderWithItems('g', [['productName' => 'PartialProd', 'quantity' => '10.000']]);
    $itemId = $fixture['itemIds']['PartialProd'];
    $dispatch = drcDispatch($fixture['orderId'], 'g');

    drcAsDriver($dispatch);
    drcDeliverAttempt($dispatch['planId'], $fixture['orderId'], [
        $itemId => ['delivered' => '6.000', 'rejected' => '4.000', 'reason' => 'Shop refused rest'],
    ]);

    drcSetAdmin();
    $result = DeliveryReconciliationService::forOrder($fixture['orderId']);

    assertSame('PARTIAL', $result['resolutionState'], 'resolutionState');
    assertSame('PARTIAL', $result['deliveryProgress'], 'deliveryProgress');
    assertSame(4.0, $result['remainingQtyTotal'], 'remainingQtyTotal');
    assertSame(6.0, $result['deliveredQtyTotal'], 'deliveredQtyTotal');
});

check('H. rejected 4 does NOT reduce remaining beyond delivered', function () use (&$pass, &$fail) {
    // Same fixture/assertion as G, phrased against the brief's own wording:
    // remaining = ordered - delivered - closed, never - rejected.
    drcSetAdmin();
    drcSeedBase();
    $fixture = drcSeedOrderWithItems('h', [['productName' => 'RejectProd', 'quantity' => '10.000']]);
    $itemId = $fixture['itemIds']['RejectProd'];
    $dispatch = drcDispatch($fixture['orderId'], 'h');

    drcAsDriver($dispatch);
    drcDeliverAttempt($dispatch['planId'], $fixture['orderId'], [
        $itemId => ['delivered' => '0.000', 'rejected' => '4.000', 'reason' => 'Wrong item'],
    ]);

    drcSetAdmin();
    $result = DeliveryReconciliationService::forOrder($fixture['orderId']);
    $item = itemByName($result, 'RejectProd');

    // Only 4 of 10 attempted so far (this attempt was zero-delivered, so the
    // order itself is still OUT_FOR_DELIVERY with nothing accepted yet) —
    // remaining must still read the full 10, proving rejected_qty alone
    // never reduces it.
    assertSame(10.0, $item['remainingQty'], 'remainingQty must be unaffected by rejected qty alone');
    assertSame(4.0, $item['cumulativeRejectedQty'], 'cumulativeRejectedQty still recorded');
});

check('I. delivered 6 + closure 4 -> CLOSED_WITH_SHORTFALL', function () {
    drcSetAdmin();
    drcSeedBase();
    $fixture = drcSeedOrderWithItems('i', [['productName' => 'ClosedProd', 'quantity' => '10.000']]);
    $itemId = $fixture['itemIds']['ClosedProd'];
    $dispatch = drcDispatch($fixture['orderId'], 'i');

    drcAsDriver($dispatch);
    drcDeliverAttempt($dispatch['planId'], $fixture['orderId'], [
        $itemId => ['delivered' => '6.000', 'rejected' => '4.000'],
    ]);

    drcSetAdmin();
    drcSeedClosure($fixture['orderId'], $itemId, '4.000', ['remaining_before' => '4.000', 'remaining_after' => '0.000']);

    $result = DeliveryReconciliationService::forOrder($fixture['orderId']);

    assertSame('CLOSED_WITH_SHORTFALL', $result['resolutionState'], 'resolutionState');
    assertSame(0.0, $result['remainingQtyTotal'], 'remainingQtyTotal');
    assertSame(4.0, $result['closedQtyTotal'], 'closedQtyTotal');
});

check('J. delivered 10 -> FULLY_DELIVERED (quantity-aware path, not legacy)', function () {
    drcSetAdmin();
    drcSeedBase();
    $fixture = drcSeedOrderWithItems('j', [['productName' => 'FullProd', 'quantity' => '10.000']]);
    $itemId = $fixture['itemIds']['FullProd'];
    $dispatch = drcDispatch($fixture['orderId'], 'j');

    drcAsDriver($dispatch);
    drcDeliverAttempt($dispatch['planId'], $fixture['orderId'], [
        $itemId => ['delivered' => '10.000', 'rejected' => '0.000'],
    ]);

    drcSetAdmin();
    $result = DeliveryReconciliationService::forOrder($fixture['orderId']);

    assertSame('FULLY_DELIVERED', $result['resolutionState'], 'resolutionState');
    assertSame('FULL', $result['deliveryProgress'], 'deliveryProgress');
    assertSame('DELIVERED', $result['orderStatus'], 'orderStatus should have auto-transitioned via isFullyResolved');
    assertSame(0.0, $result['closedQtyTotal'], 'closedQtyTotal must be zero — this is FULLY_DELIVERED, not CLOSED_WITH_SHORTFALL');
});

check('K. reversed closure no longer reduces remaining', function () {
    drcSetAdmin();
    drcSeedBase();
    $fixture = drcSeedOrderWithItems('k', [['productName' => 'ReversedProd', 'quantity' => '10.000']]);
    $itemId = $fixture['itemIds']['ReversedProd'];
    $dispatch = drcDispatch($fixture['orderId'], 'k');

    drcAsDriver($dispatch);
    drcDeliverAttempt($dispatch['planId'], $fixture['orderId'], [
        $itemId => ['delivered' => '6.000', 'rejected' => '4.000'],
    ]);

    drcSetAdmin();
    drcSeedClosure($fixture['orderId'], $itemId, '4.000', [
        'remaining_before' => '4.000', 'remaining_after' => '0.000',
        'reversed_at' => \App\Support\Clock::utc(), 'reversed_by_user_id' => D6A_ADMIN_ID, 'reversal_reason' => 'Closed in error',
    ]);

    $result = DeliveryReconciliationService::forOrder($fixture['orderId']);
    $item = itemByName($result, 'ReversedProd');

    assertSame(0.0, $item['activeClosedQty'], 'a reversed closure must not count as active');
    assertSame(4.0, $item['remainingQty'], 'remaining must return to 4 once the closure is reversed');
    assertSame('PARTIAL', $result['resolutionState'], 'resolutionState reverts to PARTIAL once closure is reversed');
});

check('L. multiple attempts aggregate correctly', function () {
    drcSetAdmin();
    drcSeedBase();
    $fixture = drcSeedOrderWithItems('l', [['productName' => 'MultiAttempt', 'quantity' => '10.000']]);
    $itemId = $fixture['itemIds']['MultiAttempt'];
    $dispatch = drcDispatch($fixture['orderId'], 'l');

    // Vehicle Planning Phase 7E3F — the first attempt rejects 0 (not 6):
    // this-trip capacity is now delivered+rejected, so an attempt that
    // both delivers 4 AND rejects 6 (=10, the full trip load) would
    // structurally block the second attempt below. This test is about
    // DeliveryReconciliationService's own (unrelated, unchanged) GLOBAL
    // aggregation, so the fixture is adjusted to stay within this-trip
    // capacity while still reaching the exact same end totals.
    drcAsDriver($dispatch);
    drcDeliverAttempt($dispatch['planId'], $fixture['orderId'], [
        $itemId => ['delivered' => '4.000', 'rejected' => '0.000'],
    ]);
    drcDeliverAttempt($dispatch['planId'], $fixture['orderId'], [
        $itemId => ['delivered' => '4.000', 'rejected' => '2.000'],
    ]);

    drcSetAdmin();
    $result = DeliveryReconciliationService::forOrder($fixture['orderId']);
    $item = itemByName($result, 'MultiAttempt');

    assertSame(8.0, $item['cumulativeDeliveredQty'], 'cumulative delivered across two attempts');
    assertSame(2.0, $item['remainingQty'], 'remaining after two attempts');
    assertSame(2, count($result['attempts']), 'two separate attempt rows, not merged');
});

check('M. repeated rejection does not reduce remaining', function () {
    // Same two-attempt fixture as L, focused on the rejection-only claim:
    // cumulativeRejectedQty accumulates (6+2=8) but never subtracts from
    // remaining beyond what delivered already accounts for.
    drcSetAdmin();
    drcSeedBase();
    $fixture = drcSeedOrderWithItems('m', [['productName' => 'RepeatedReject', 'quantity' => '10.000']]);
    $itemId = $fixture['itemIds']['RepeatedReject'];
    $dispatch = drcDispatch($fixture['orderId'], 'm');

    // Vehicle Planning Phase 7E3F — rejected quantities reduced from 6+6=12
    // (exceeding the 10-unit trip's own delivered+rejected capacity) to
    // 2+4=6: this test is about DeliveryReconciliationService's own
    // (unrelated, unchanged) GLOBAL formula proving rejected never
    // subtracts from remaining beyond delivered — the same proof holds at
    // smaller totals that also respect this-trip capacity.
    drcAsDriver($dispatch);
    drcDeliverAttempt($dispatch['planId'], $fixture['orderId'], [
        $itemId => ['delivered' => '4.000', 'rejected' => '2.000'],
    ]);
    drcDeliverAttempt($dispatch['planId'], $fixture['orderId'], [
        $itemId => ['delivered' => '0.000', 'rejected' => '4.000'],
    ]);

    drcSetAdmin();
    $result = DeliveryReconciliationService::forOrder($fixture['orderId']);
    $item = itemByName($result, 'RepeatedReject');

    assertSame(6.0, $item['cumulativeRejectedQty'], 'rejected accumulates across attempts (informational)');
    assertSame(6.0, $item['remainingQty'], 'remaining reflects only delivered(4), never subtracts rejected');
});

// ---------------------------------------------------------------------
// Release-gate additions: multi-item edge cases, PENDING_RETURN-only
// filtering, and broader authorization coverage.
// ---------------------------------------------------------------------

check('multi-item: A fully delivered, B untouched -> overall PARTIAL', function () {
    drcSetAdmin();
    drcSeedBase();
    $fixture = drcSeedOrderWithItems('mi1', [
        ['productName' => 'ItemA', 'quantity' => '5.000'],
        ['productName' => 'ItemB', 'quantity' => '5.000'],
    ]);
    $itemAId = $fixture['itemIds']['ItemA'];
    $dispatch = drcDispatch($fixture['orderId'], 'mi1');

    drcAsDriver($dispatch);
    // Only item A is touched this attempt — item B is not submitted at all,
    // matching a real partial-item delivery (deliverOrder() only requires
    // the submitted items to belong to the order, not every line).
    drcDeliverAttempt($dispatch['planId'], $fixture['orderId'], [
        $itemAId => ['delivered' => '5.000', 'rejected' => '0.000'],
    ]);

    drcSetAdmin();
    $result = DeliveryReconciliationService::forOrder($fixture['orderId']);

    assertSame('PARTIAL', $result['resolutionState'], 'overall resolutionState with one item fully delivered, one untouched');
    assertSame(0.0, itemByName($result, 'ItemA')['remainingQty'], 'Item A fully resolved');
    assertSame(5.0, itemByName($result, 'ItemB')['remainingQty'], 'Item B untouched, full remaining');
});

check('multi-item: A fully delivered, B fully closed -> overall CLOSED_WITH_SHORTFALL', function () {
    drcSetAdmin();
    drcSeedBase();
    $fixture = drcSeedOrderWithItems('mi2', [
        ['productName' => 'ItemC', 'quantity' => '5.000'],
        ['productName' => 'ItemD', 'quantity' => '5.000'],
    ]);
    $itemCId = $fixture['itemIds']['ItemC'];
    $itemDId = $fixture['itemIds']['ItemD'];
    $dispatch = drcDispatch($fixture['orderId'], 'mi2');

    drcAsDriver($dispatch);
    drcDeliverAttempt($dispatch['planId'], $fixture['orderId'], [
        $itemCId => ['delivered' => '5.000', 'rejected' => '0.000'],
        $itemDId => ['delivered' => '0.000', 'rejected' => '5.000'],
    ]);

    drcSetAdmin();
    drcSeedClosure($fixture['orderId'], $itemDId, '5.000', ['remaining_before' => '5.000', 'remaining_after' => '0.000']);

    $result = DeliveryReconciliationService::forOrder($fixture['orderId']);

    assertSame('CLOSED_WITH_SHORTFALL', $result['resolutionState'], 'one item fully delivered, one item fully closed');
    assertSame(0.0, $result['remainingQtyTotal'], 'nothing remains once closed');
});

check('unresolvedPendingReturnQty excludes RETURN_CONFIRMED and WRITTEN_OFF (structural, Phase 7F forward-compat)', function () {
    drcSetAdmin();
    drcSeedBase();
    $fixture = drcSeedOrderWithItems('rs', [['productName' => 'ReturnStatusProd', 'quantity' => '30.000']]);
    $itemId = $fixture['itemIds']['ReturnStatusProd'];
    $dispatch = drcDispatch($fixture['orderId'], 'rs');

    // Three attempts, one per return_status value, via the real write path
    // for the PENDING_RETURN ones (DriverPortalService always writes
    // PENDING_RETURN for a nonzero rejection today — Phase 7F's own
    // confirm/write-off transition doesn't exist yet), then a direct row
    // insert for RETURN_CONFIRMED/WRITTEN_OFF specifically to prove this
    // read method's own SQL filters correctly on return_status regardless
    // of how that value got there — the point of this test per the release
    // gate is to prove FUTURE compatibility structurally, not to simulate
    // Phase 7F's write path (which does not exist yet).
    drcAsDriver($dispatch);
    drcDeliverAttempt($dispatch['planId'], $fixture['orderId'], [
        $itemId => ['delivered' => '0.000', 'rejected' => '10.000'],
    ]);

    drcSetAdmin();
    $eventId = Uuid::v4();
    Database::insert('delivery_events', [
        'id' => $eventId, 'tenant_id' => D6A_TENANT_A, 'vehicle_plan_id' => $dispatch['planId'],
        'vehicle_plan_stop_id' => d6aStopIdForOrder($fixture['orderId']), 'order_id' => $fixture['orderId'],
        'event_type' => 'DELIVERED', 'recorded_by_driver_id' => $dispatch['driverId'], 'recorded_by_user_id' => D6A_ADMIN_ID,
        'idempotency_key' => Uuid::v4(), 'request_fingerprint' => hash('sha256', Uuid::v4()),
    ]);
    Database::insert('delivery_event_items', [
        'id' => Uuid::v4(), 'tenant_id' => D6A_TENANT_A, 'delivery_event_id' => $eventId, 'order_item_id' => $itemId,
        'ordered_qty' => '30.000', 'delivered_qty' => '0.000', 'rejected_qty' => '10.000',
        'rejection_reason' => 'Damaged in transit', 'return_status' => 'RETURN_CONFIRMED',
    ]);
    $eventId2 = Uuid::v4();
    Database::insert('delivery_events', [
        'id' => $eventId2, 'tenant_id' => D6A_TENANT_A, 'vehicle_plan_id' => $dispatch['planId'],
        'vehicle_plan_stop_id' => d6aStopIdForOrder($fixture['orderId']), 'order_id' => $fixture['orderId'],
        'event_type' => 'DELIVERED', 'recorded_by_driver_id' => $dispatch['driverId'], 'recorded_by_user_id' => D6A_ADMIN_ID,
        'idempotency_key' => Uuid::v4(), 'request_fingerprint' => hash('sha256', Uuid::v4()),
    ]);
    Database::insert('delivery_event_items', [
        'id' => Uuid::v4(), 'tenant_id' => D6A_TENANT_A, 'delivery_event_id' => $eventId2, 'order_item_id' => $itemId,
        'ordered_qty' => '30.000', 'delivered_qty' => '0.000', 'rejected_qty' => '10.000',
        'rejection_reason' => 'Written off as lost', 'return_status' => 'WRITTEN_OFF',
    ]);

    $result = DeliveryReconciliationService::forOrder($fixture['orderId']);
    $item = itemByName($result, 'ReturnStatusProd');

    // 30 total rejected across three attempts (10 PENDING_RETURN + 10
    // RETURN_CONFIRMED + 10 WRITTEN_OFF), but unresolvedPendingReturnQty
    // must count ONLY the PENDING_RETURN one.
    assertSame(30.0, $item['cumulativeRejectedQty'], 'all three attempts counted in cumulative rejected (informational)');
    assertSame(10.0, $item['unresolvedPendingReturnQty'], 'only the PENDING_RETURN attempt counted, not RETURN_CONFIRMED/WRITTEN_OFF');
});

check('MANDATORY — attempts[].items[] exposes distinct deliveryEventItemId + correct authoritative per-event pendingReturnQty (Vehicle Planning Phase 7F3)', function () {
    drcSetAdmin();
    drcSeedBase();
    $fixture = drcSeedOrderWithItems('pe', [['productName' => 'PendingEventProd', 'quantity' => '10.000']]);
    $itemId = $fixture['itemIds']['PendingEventProd'];
    $dispatch = drcDispatch($fixture['orderId'], 'pe');

    // Event A — rejected 2, then ONE return fact resolves 1, leaving an
    // authoritative pending of 1 for this event alone (fact-based branch).
    drcAsDriver($dispatch);
    drcDeliverAttempt($dispatch['planId'], $fixture['orderId'], [
        $itemId => ['delivered' => '3.000', 'rejected' => '2.000'],
    ]);
    $eventItemA = drcLatestEventItemId($itemId);

    drcSetAdmin();
    drcSeedReturn($fixture['orderId'], $itemId, $eventItemA, D6A_PRODUCT_1, '1.000');

    // Event B — rejected 1, ZERO return facts ever written for it, so its
    // pending must come from the legacy return_status fallback alone
    // (DriverPortalService always writes PENDING_RETURN for a nonzero
    // rejection today), landing on the same pending value (1) via a
    // completely different code path than Event A.
    drcAsDriver($dispatch);
    drcDeliverAttempt($dispatch['planId'], $fixture['orderId'], [
        $itemId => ['delivered' => '2.000', 'rejected' => '1.000'],
    ]);
    $eventItemB = drcLatestEventItemId($itemId);

    assertTrue($eventItemA !== $eventItemB, 'the two rejection events are genuinely distinct delivery_event_items rows');

    drcSetAdmin();
    $result = DeliveryReconciliationService::forOrder($fixture['orderId']);

    /** @var array{deliveryEventItemId:string,pendingReturnQty:float}|null $lineA */
    $lineA = null;
    /** @var array{deliveryEventItemId:string,pendingReturnQty:float}|null $lineB */
    $lineB = null;
    foreach ($result['attempts'] as $attempt) {
        foreach ($attempt['items'] as $line) {
            if ($line['deliveryEventItemId'] === $eventItemA) $lineA = $line;
            if ($line['deliveryEventItemId'] === $eventItemB) $lineB = $line;
        }
    }

    assertTrue($lineA !== null, 'Event A\'s line is present in attempts[].items[] with its own deliveryEventItemId');
    assertTrue($lineB !== null, 'Event B\'s line is present in attempts[].items[] with its own deliveryEventItemId');
    assertSame(1.0, $lineA['pendingReturnQty'], 'Event A: rejected 2 - active returned 1 (fact-based) = pending 1');
    assertSame(1.0, $lineB['pendingReturnQty'], 'Event B: rejected 1, no facts at all, legacy PENDING_RETURN fallback = pending 1');
    assertSame(2.0, $lineA['rejectedQty'], 'Event A rejectedQty unchanged by this addition');
    assertSame(1.0, $lineB['rejectedQty'], 'Event B rejectedQty unchanged by this addition');
});

check('SALES_EXECUTIVE unauthorized', function () {
    drcSetAdmin();
    drcSeedBase();
    $fixture = drcSeedOrderWithItems('se', [['productName' => 'SeBlocked', 'quantity' => '5.000']]);

    Auth::set(['id' => 'se-user', 'tenant_id' => D6A_TENANT_A, 'role' => 'SALES_EXECUTIVE', 'sales_executive_id' => 'se1']);
    assertThrows(HttpException::class, function () use ($fixture) {
        drcAssertForbidden($fixture['orderId']);
    }, 'SALES_EXECUTIVE must be rejected by the controller\'s role gate');
});

check('RETAILER unauthorized', function () {
    drcSetAdmin();
    drcSeedBase();
    $fixture = drcSeedOrderWithItems('ret', [['productName' => 'RetailerBlocked', 'quantity' => '5.000']]);

    Auth::set(['id' => 'ret-user', 'tenant_id' => D6A_TENANT_A, 'role' => 'RETAILER', 'retailer_id' => 'r1']);
    assertThrows(HttpException::class, function () use ($fixture) {
        drcAssertForbidden($fixture['orderId']);
    }, 'RETAILER must be rejected by the controller\'s role gate');
});

check('unauthenticated is rejected (401, distinct from an authenticated wrong-role 403)', function () {
    drcSetAdmin();
    drcSeedBase();
    $fixture = drcSeedOrderWithItems('ua', [['productName' => 'UnauthBlocked', 'quantity' => '5.000']]);

    // Reflection is the only way to actually clear Auth's private static
    // $user back to "nobody signed in" — Auth exposes set() but no
    // clear()/reset(), by design (a real request always either has a user
    // or never calls anything requiring one).
    // setAccessible() is a no-op since PHP 8.1 (deprecated in 8.5) — private
    // properties are already reachable via Reflection without it.
    $prop = new \ReflectionProperty(Auth::class, 'user');
    $prop->setValue(null, null);

    try {
        assertThrows(HttpException::class, function () use ($fixture) {
            drcAssertForbidden($fixture['orderId']);
        }, 'an unauthenticated caller must be rejected');

        try {
            drcAssertForbidden($fixture['orderId']);
        } catch (HttpException $e) {
            assertSame(401, $e->status, 'unauthenticated must be 401, not 403');
        }
    } finally {
        drcSetAdmin();
    }
});

// ---------------------------------------------------------------------
// N-R.
// ---------------------------------------------------------------------

check('N. exact POD/event mapping — attempt carries its own exact eventId, no cross-attempt bleed', function () {
    drcSetAdmin();
    drcSeedBase();
    // Vehicle Planning Phase 7E3F — ordered qty raised 10 -> 15 so attempt 1
    // (delivered 5 + rejected 5 = 10, needed for this test's own
    // rejectedQty-stays-with-its-attempt assertion below) does not exhaust
    // this-trip capacity before attempt 2 (delivered 5) can run; unrelated
    // to this test's actual subject (POD/event mapping), so only the seed
    // quantity changes.
    $fixture = drcSeedOrderWithItems('n', [['productName' => 'PodMap', 'quantity' => '15.000']]);
    $itemId = $fixture['itemIds']['PodMap'];
    $dispatch = drcDispatch($fixture['orderId'], 'n');

    drcAsDriver($dispatch);
    $first = drcDeliverAttempt($dispatch['planId'], $fixture['orderId'], [
        $itemId => ['delivered' => '5.000', 'rejected' => '5.000'],
    ]);
    $second = drcDeliverAttempt($dispatch['planId'], $fixture['orderId'], [
        $itemId => ['delivered' => '5.000', 'rejected' => '0.000'],
    ]);

    drcSetAdmin();
    $result = DeliveryReconciliationService::forOrder($fixture['orderId']);

    $eventIds = array_column($result['attempts'], 'eventId');
    // Every attempt's own delivery_events.id, distinct, in creation order —
    // never guessed, never a "latest" placeholder.
    assertSame(2, count(array_unique($eventIds)), 'two distinct real event ids');
    assertSame($result['attempts'][0]['items'][0]['deliveredQty'], 5.0, 'attempt 1 delivered qty belongs to attempt 1');
    assertSame($result['attempts'][1]['items'][0]['deliveredQty'], 5.0, 'attempt 2 delivered qty belongs to attempt 2');
    assertSame($result['attempts'][0]['items'][0]['rejectedQty'], 5.0, 'attempt 1 rejected qty stays with attempt 1');
    assertSame($result['attempts'][1]['items'][0]['rejectedQty'], 0.0, 'attempt 2 rejected qty stays with attempt 2 (not attempt 1\'s)');
});

check('O. tenant isolation', function () {
    drcSetAdmin();
    drcSeedBase();
    $tenantAOrder = drcSeedOrderWithItems('o-a', [['productName' => 'TenantAProd', 'quantity' => '5.000']]);
    $tenantBOrder = drcSeedOrderWithItems('o-b', [['productName' => 'TenantBProd', 'quantity' => '5.000']], ['tenant_id' => D6A_TENANT_B]);

    drcSetAdmin(D6A_TENANT_A);
    $resultA = DeliveryReconciliationService::forOrder($tenantAOrder['orderId']);
    assertSame('TenantAProd', $resultA['items'][0]['productName'], 'Tenant A sees its own order');

    assertThrows(HttpException::class, function () use ($tenantBOrder) {
        DeliveryReconciliationService::forOrder($tenantBOrder['orderId']);
    }, 'Tenant A must not be able to read Tenant B\'s order via this endpoint');

    drcSetAdmin(D6A_TENANT_B);
    $resultB = DeliveryReconciliationService::forOrder($tenantBOrder['orderId']);
    assertSame('TenantBProd', $resultB['items'][0]['productName'], 'Tenant B sees its own order');
});

function assertThrows(string $expectedClass, callable $fn, string $context): void
{
    try {
        $fn();
    } catch (\Throwable $e) {
        if (!($e instanceof $expectedClass)) {
            throw new \RuntimeException("$context: expected $expectedClass, got " . get_class($e));
        }
        return;
    }
    throw new \RuntimeException("$context: expected $expectedClass, nothing was thrown");
}

check('P. DRIVER unauthorized', function () {
    drcSetAdmin();
    drcSeedBase();
    $fixture = drcSeedOrderWithItems('p', [['productName' => 'DriverBlocked', 'quantity' => '5.000']]);
    $dispatch = drcDispatch($fixture['orderId'], 'p');

    drcAsDriver($dispatch);
    assertThrows(HttpException::class, function () use ($fixture) {
        drcAssertForbidden($fixture['orderId']);
    }, 'DRIVER must be rejected by the controller\'s role gate');
});

check('P2. route registered SUPER_ADMIN-only, no DRIVER', function () {
    $routes = file_get_contents(__DIR__ . '/src/routes.php');
    if (!preg_match(
        "/\\\$router->get\\('\\/orders\\/\\{id\\}\\/delivery-reconciliation',\\s*\\[new DeliveryReconciliationController\\(\\),\\s*'show'\\],\\s*\\['SUPER_ADMIN'\\]\\)/",
        $routes
    )) {
        throw new \RuntimeException('route not found or not registered as exactly [\'SUPER_ADMIN\']');
    }
});

check('Q. no N+1 — a fixed number of query call-sites, none inside a per-item/per-event loop', function () {
    // Database.php exposes no query counter/logger to instrument at
    // runtime (confirmed: no such method exists), so this asserts the
    // actual property the brief cares about directly from the source: the
    // number of Database::select()/selectOne() call SITES in forOrder() is
    // fixed regardless of how many items/attempts an order has, and none of
    // them sit inside a foreach over $orderItems/$eventRows (the batched
    // per-id-list queries — order_item ids, event ids — are built and
    // issued ONCE, outside any per-row loop).
    $source = file_get_contents(__DIR__ . '/src/Domain/DeliveryReconciliationService.php');

    // Vehicle Planning Phase 7E4 — this file now ALSO contains
    // closeRemaining() and its own helpers (each with their own
    // legitimate Database:: call sites), so the source-text regex below is
    // explicitly scoped to forOrder()'s OWN method body (from its own
    // declaration up to the next method's declaration) — never a whole-file
    // count, which would otherwise conflate two unrelated methods' query
    // shapes.
    $forOrderStart = strpos($source, 'public static function forOrder(');
    $nextMethodStart = strpos($source, 'public static function closeRemaining(', $forOrderStart);
    if ($forOrderStart === false || $nextMethodStart === false) {
        throw new \RuntimeException('could not isolate forOrder()\'s own method body from the source');
    }
    $forOrderSource = substr($source, $forOrderStart, $nextMethodStart - $forOrderStart);

    // Vehicle Planning Phase 7E3G — 6 -> 8 (release/active-plan metadata);
    // Vehicle Planning Phase 7E4 — 8 -> 9 (closure history); Vehicle
    // Planning Phase 7F1 — 9 -> 11 (return facts + reconsumption sums,
    // the latter skipped entirely when there is no return history at all
    // — the query call SITE still exists in source exactly once, which is
    // what this regex counts, never scaling with row count either way).
    // All additive queries are fixed, single-shot, never scaling with
    // item/attempt/return count.
    $callSites = preg_match_all('/Database::(select|selectOne)\(/', $forOrderSource);
    assertSame(12, $callSites, 'expected exactly 12 Database::select/selectOne call sites in forOrder() (Phase 7E3G: 6->8, Phase 7E4: 8->9, Phase 7F1: 9->11, P28b expected returns: 11->12)');

    // The two per-row loops that DO exist (building $items from $orderItems,
    // building $attempts from $eventRows) must contain zero Database:: calls
    // of their own — every fact they need was already fetched into a
    // keyed-by-id array before the loop starts.
    if (preg_match('/foreach \(\$orderItems as \$oi\) \{[^}]*Database::/s', $forOrderSource) === 1) {
        throw new \RuntimeException('a Database:: call was found inside the per-order-item loop');
    }

    // Functional confirmation on a real bulk fixture — 8 items, 2 attempts
    // each touching all 8 — completes correctly with the right aggregate
    // shape (a real N+1 bug would still return correct numbers, just via
    // many more queries, so this is a secondary sanity check, not the proof
    // itself).
    drcSetAdmin();
    drcSeedBase();
    // Vehicle Planning Phase 7E3F — quantity raised 10 -> 15 per item, same
    // reasoning as test N's own updated comment: attempt 1 alone already
    // consumes 10 (5 delivered + 5 rejected) of this-trip capacity per
    // item, so attempt 2's further 5 delivered needs the extra headroom;
    // unrelated to this test's actual subject (query-count/N+1), so only
    // the seed quantity changes.
    $manyItems = [];
    for ($i = 1; $i <= 8; $i++) {
        $manyItems[] = ['productName' => "BulkProduct$i", 'quantity' => '15.000'];
    }
    $fixture = drcSeedOrderWithItems('q', $manyItems);
    $dispatch = drcDispatch($fixture['orderId'], 'q');

    drcAsDriver($dispatch);
    $outcomes = [];
    foreach ($fixture['itemIds'] as $id) {
        $outcomes[$id] = ['delivered' => '5.000', 'rejected' => '5.000'];
    }
    drcDeliverAttempt($dispatch['planId'], $fixture['orderId'], $outcomes);
    $outcomes2 = [];
    foreach ($fixture['itemIds'] as $id) {
        $outcomes2[$id] = ['delivered' => '5.000', 'rejected' => '0.000'];
    }
    drcDeliverAttempt($dispatch['planId'], $fixture['orderId'], $outcomes2);

    drcSetAdmin();
    $result = DeliveryReconciliationService::forOrder($fixture['orderId']);

    assertSame(8, count($result['items']), 'all 8 items present');
    assertSame(2, count($result['attempts']), 'both attempts present');
    assertSame(8, count($result['attempts'][0]['items']), 'attempt 1 covers all 8 items');
    assertSame(80.0, $result['deliveredQtyTotal'], '8 items x 10 delivered');
});

// Vehicle Planning Phase 7E4 cleanup (labeled separately from the 7E4
// closure work above — this file was already being touched for the
// forOrder()-scoping fix, so the already-proven TEST-ONLY fix for this
// long-standing intermittent flake is applied now, per that phase's own
// explicit authorization). Root cause (unchanged, not re-litigated):
// DeliveryReconciliationService::forOrder()'s own order_items query
// (ORDER BY created_at ASC, id ASC) can tie on created_at when two
// order_items are inserted within the same millisecond, falling back to a
// random-UUID id-ASC tiebreak. This test's actual requirement is "Unicode
// names survive intact," never "these two items appear in insertion
// order" — no such ordering guarantee exists anywhere in this response's
// documented contract — so asserting set membership rather than array
// position is the correct fix; it masks no real product requirement.
// DeliveryReconciliationService.php's own query is intentionally left
// unchanged.
check('R. Unicode product names survive intact', function () {
    drcSetAdmin();
    drcSeedBase();
    $fixture = drcSeedOrderWithItems('r', [
        ['productName' => 'आटा', 'quantity' => '10.000'],
        ['productName' => 'उड़द दाल सफेद', 'quantity' => '5.000'],
    ]);

    $result = DeliveryReconciliationService::forOrder($fixture['orderId']);

    $names = array_column($result['items'], 'productName');
    assertTrue(in_array('आटा', $names, true), 'first Unicode product name present');
    assertTrue(in_array('उड़द दाल सफेद', $names, true), 'second Unicode product name present');
    assertSame(2, count($result['items']), 'exactly two items, no duplication/loss');
});

// ---------------------------------------------------------------------
// Capability map (staged-release safety): the response reports which mutation
// routes this deployment exposes; nothing is advertised unless enabled.
// ---------------------------------------------------------------------

check('CAP-1. forOrder() reports the capability map, all false when nothing has been enabled', function () {
    \App\Support\Capabilities::reset();
    drcSetAdmin();
    drcSeedBase();
    $fixture = drcSeedOrderWithItems('cap1', [['productName' => 'Cap', 'quantity' => '10.000']]);

    $result = DeliveryReconciliationService::forOrder($fixture['orderId']);

    assertSame(['closeRemaining' => false, 'receiveReturn' => false, 'releaseForReplan' => false, 'recordRefund' => false], $result['capabilities'], 'capabilities');
});

check('CAP-2. enabling one capability turns on only that flag; the data keys are unaffected', function () {
    \App\Support\Capabilities::reset();
    \App\Support\Capabilities::enable(\App\Support\Capabilities::CLOSE_REMAINING);
    drcSetAdmin();
    drcSeedBase();
    $fixture = drcSeedOrderWithItems('cap2', [['productName' => 'Cap', 'quantity' => '10.000']]);

    $result = DeliveryReconciliationService::forOrder($fixture['orderId']);

    assertSame(['closeRemaining' => true, 'receiveReturn' => false, 'releaseForReplan' => false, 'recordRefund' => false], $result['capabilities'], 'capabilities');
    assertTrue(array_key_exists('closures', $result) && array_key_exists('returnHistory', $result) && array_key_exists('activeVehiclePlanId', $result), 'data keys still present');
    \App\Support\Capabilities::reset();
});

check('CAP-3. an unknown capability name is refused', function () {
    $threw = false;
    try { \App\Support\Capabilities::enable('nonsense'); } catch (\InvalidArgumentException $e) { $threw = true; }
    assertTrue($threw, 'unknown capability must throw');
});

check('CAP-4. routes.php enables each capability on the line directly after its own route registration', function () {
    $lines = file(__DIR__ . '/src/routes.php', FILE_IGNORE_NEW_LINES);
    $pairs = [
        'CLOSE_REMAINING' => "delivery-reconciliation/close-remaining'",
        'RECEIVE_RETURN' => "delivery-reconciliation/returns'",
        'RELEASE_FOR_REPLAN' => "release-for-replan'",
    ];
    foreach ($pairs as $const => $needle) {
        $routeIdx = null;
        foreach ($lines as $i => $line) {
            if (str_contains($line, '$router->post(') && str_contains($line, $needle)) { $routeIdx = $i; }
        }
        assertTrue($routeIdx !== null, "route for $const found");
        assertTrue(str_contains($lines[$routeIdx + 1] ?? '', "Capabilities::$const"), "$const enabled on the line right after its route");
        assertSame(1, substr_count(implode("\n", $lines), "Capabilities::enable(\\App\\Support\\Capabilities::$const)"), "$const enabled exactly once");
    }
});

echo "\n$pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
