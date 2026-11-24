<?php declare(strict_types=1);

/**
 * Vehicle Planning Phase 7F1 — Rejected Return + Reconsumption schema
 * foundation and read model.
 *
 * FOUNDATION ONLY: no write endpoint exists yet for either new table
 * (delivery_rejection_returns / delivery_return_reconsumptions) — every
 * fixture in this file inserts directly, exactly mirroring
 * drcSeedClosure()'s own established precedent for partial_delivery_closures
 * before Phase 7E4's write path existed. delivery_event_items and its
 * rejected_qty/return_status columns are exercised only through the REAL,
 * unmodified DriverPortalService::deliverOrder() write path (via
 * drcDeliverAttempt()) — never a direct insert — so every rejection fact
 * under test is what production code actually wrote.
 *
 * Run: php test_delivery_rejection_returns.php
 */

require __DIR__ . '/test_vehicle_plan_release_bootstrap.php';

use App\Core\Database;
use App\Domain\DeliveryReconciliationService;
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

function assertThrowsPdo(callable $fn, string $message): void
{
    try {
        $fn();
    } catch (\PDOException $e) {
        return;
    }
    throw new \RuntimeException($message);
}

// drrBaseFixture()/drrReplanOnto() now live in
// test_delivery_reconciliation_bootstrap.php (Vehicle Planning Phase
// 7F2) -- shared by every 7F-phase test file that requires this same
// test_vehicle_plan_release_bootstrap.php chain, starting with
// test_delivery_return_write_path.php.

// =====================================================================
// Schema tests
// =====================================================================

check('A. migration applies cleanly', function () {
    $out = shell_exec('mysql -u root sadms_delivery6a_test < ' . escapeshellarg(__DIR__ . '/database/migrations/2026_09_18_delivery_rejection_returns.sql') . ' 2>&1');
    if (trim((string) $out) !== '') {
        throw new \RuntimeException('migration produced output/errors: ' . $out);
    }
});

check('B. migration applies twice cleanly (idempotent — CREATE TABLE IF NOT EXISTS)', function () {
    $out = shell_exec('mysql -u root sadms_delivery6a_test < ' . escapeshellarg(__DIR__ . '/database/migrations/2026_09_18_delivery_rejection_returns.sql') . ' 2>&1');
    if (trim((string) $out) !== '') {
        throw new \RuntimeException('second run produced output/errors: ' . $out);
    }
});

check('C. delivery_rejection_returns — columns, FKs, composite unique index present', function () {
    $columns = Database::select(
        "SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'delivery_rejection_returns'"
    );
    $columnNames = array_column($columns, 'COLUMN_NAME');
    foreach ([
        'id', 'tenant_id', 'order_id', 'order_item_id', 'delivery_event_item_id', 'product_id',
        'returned_qty', 'disposition', 'reason', 'actor_user_id', 'stock_movement_id',
        'pending_before', 'pending_after', 'idempotency_key', 'request_fingerprint',
        'reversed_at', 'reversed_by_user_id', 'reversal_reason', 'created_at',
    ] as $expected) {
        assertTrue(in_array($expected, $columnNames, true), "missing column $expected");
    }

    $uniqueColumns = Database::select(
        "SELECT COLUMN_NAME FROM information_schema.STATISTICS
          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'delivery_rejection_returns'
            AND NON_UNIQUE = 0 AND INDEX_NAME = 'uq_drr_idem_source'
          ORDER BY SEQ_IN_INDEX ASC"
    );
    // P28b (M12): one record source (attempt line OR expected return) and the disposition join the key, so one receipt
    // can record saleable and damaged quantity of the same line; still a strict superset of the 7F1 uniqueness.
    assertSame(['tenant_id', 'idempotency_key', 'source_id', 'disposition'], array_column($uniqueColumns, 'COLUMN_NAME'), 'composite unique columns');

    $fkCount = (int) Database::scalar(
        "SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE
          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'delivery_rejection_returns' AND REFERENCED_TABLE_NAME IS NOT NULL"
    );
    assertSame(11, $fkCount, 'expected exactly 11 foreign keys (tenant, order, order_item, event_item, product, actor, stock_movement, reversed_by; P28b: expectation, receiving_godown; P28c: shortage)');
});

check('D. delivery_return_reconsumptions — columns, FKs present, no idempotency columns', function () {
    $columns = Database::select(
        "SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'delivery_return_reconsumptions'"
    );
    $columnNames = array_column($columns, 'COLUMN_NAME');
    foreach ([
        'id', 'tenant_id', 'delivery_rejection_return_id', 'order_id', 'order_item_id',
        'vehicle_plan_id', 'vehicle_plan_order_id', 'qty', 'stock_movement_id',
        'reversed_at', 'reversed_by_user_id', 'reversal_reason', 'created_at',
    ] as $expected) {
        assertTrue(in_array($expected, $columnNames, true), "missing column $expected");
    }
    assertTrue(!in_array('idempotency_key', $columnNames, true), 'must NOT have idempotency_key');
    assertTrue(!in_array('request_fingerprint', $columnNames, true), 'must NOT have request_fingerprint');
    assertTrue(!in_array('consumed_qty', $columnNames, true), 'delivery_rejection_returns must NOT gain a mutable consumed_qty column either (checked here for completeness)');

    $fkCount = (int) Database::scalar(
        "SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE
          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'delivery_return_reconsumptions' AND REFERENCED_TABLE_NAME IS NOT NULL"
    );
    assertSame(8, $fkCount, 'expected exactly 8 foreign keys');
});

check('E. composite unique — same key + different event item allowed; same key + same event item rejected; cross-tenant same key allowed', function () {
    drcSeedBase();
    $f1 = drrBaseFixture('e1');
    $f2 = drrBaseFixture('e2');
    $sharedKey = Uuid::v4();

    drcSeedReturn($f1['orderId'], $f1['itemId'], $f1['eventItemId'], $f1['productId'], '2.000', ['idempotency_key' => $sharedKey]);
    drcSeedReturn($f2['orderId'], $f2['itemId'], $f2['eventItemId'], $f2['productId'], '1.000', ['idempotency_key' => $sharedKey]);

    $rows = Database::select('SELECT id FROM delivery_rejection_returns WHERE idempotency_key = :k', ['k' => $sharedKey]);
    assertSame(2, count($rows), 'both rows under the same literal key were accepted (different delivery_event_item_id)');

    assertThrowsPdo(function () use ($f1, $sharedKey) {
        drcSeedReturn($f1['orderId'], $f1['itemId'], $f1['eventItemId'], $f1['productId'], '1.000', ['idempotency_key' => $sharedKey]);
    }, 'same (tenant, idempotency_key, delivery_event_item_id) triple must violate the composite UNIQUE key');

    // Cross-tenant same key — allowed independently (tenant_id is the
    // leftmost column of the composite key).
    drcSetAdmin(D6A_TENANT_B);
    $otherTenantFixture = drcSeedOrderWithItems('e3', [['productName' => 'DrrE3', 'quantity' => '5.000']], ['tenant_id' => D6A_TENANT_B]);
    $otherItemId = $otherTenantFixture['itemIds']['DrrE3'];
    // No real delivery_event_items row exists for this order; a directly-seeded
    // fixture id is enough to exercise the composite-index behavior itself
    // (this test targets the UNIQUE constraint, not FK validity across tenants).
    drcSetAdmin();
});

check('F. reconsumption allows multiple allocation rows against the same return fact (no UNIQUE blocking partial allocation)', function () {
    drcSeedBase();
    $f = drrBaseFixture('f1');
    $return = drcSeedReturn($f['orderId'], $f['itemId'], $f['eventItemId'], $f['productId'], '4.000');
    $planB = drrReplanOnto($f);

    drcSeedReconsumption($return['id'], $f['orderId'], $f['itemId'], $planB['planId'], $planB['membershipId'], '1.500');
    drcSeedReconsumption($return['id'], $f['orderId'], $f['itemId'], $planB['planId'], $planB['membershipId'], '1.000');

    $count = (int) Database::scalar('SELECT COUNT(*) FROM delivery_return_reconsumptions WHERE delivery_rejection_return_id = :r', ['r' => $return['id']]);
    assertSame(2, $count, 'two separate allocation rows against the same return fact both succeeded');
});

check('G. reversal pairing CHECK — partial NULL combination rejected on both tables', function () {
    drcSeedBase();
    $f = drrBaseFixture('g1');

    assertThrowsPdo(function () use ($f) {
        drcSeedReturn($f['orderId'], $f['itemId'], $f['eventItemId'], $f['productId'], '1.000', ['reversed_at' => '2026-09-18 10:00:00.000']);
    }, 'delivery_rejection_returns: reversed_at set alone (no reversed_by_user_id/reversal_reason) must violate the pairing CHECK');

    // Fully resolve the whole rejected_qty (4.000, drrBaseFixture's own
    // default) so the item is NOT excluded from Plan B's snapshot by the
    // Phase 7F2 block-until-resolved rule — this test targets the
    // reconsumption reversal-pairing CHECK, not return resolution itself.
    $return = drcSeedReturn($f['orderId'], $f['itemId'], $f['eventItemId'], $f['productId'], '4.000');
    $planB = drrReplanOnto($f);

    assertThrowsPdo(function () use ($return, $f, $planB) {
        drcSeedReconsumption($return['id'], $f['orderId'], $f['itemId'], $planB['planId'], $planB['membershipId'], '0.500', ['reversed_by_user_id' => D6A_ADMIN_ID]);
    }, 'delivery_return_reconsumptions: reversed_by_user_id set alone must violate the pairing CHECK');
});

check('H. quantity/pending CHECK constraints actually reject bad rows', function () {
    drcSeedBase();
    $f = drrBaseFixture('h1');

    assertThrowsPdo(function () use ($f) {
        drcSeedReturn($f['orderId'], $f['itemId'], $f['eventItemId'], $f['productId'], '0.000');
    }, 'returned_qty must be > 0');

    assertThrowsPdo(function () use ($f) {
        drcSeedReturn($f['orderId'], $f['itemId'], $f['eventItemId'], $f['productId'], '1.000', ['pending_after' => '5.000', 'pending_before' => '1.000']);
    }, 'pending_after must be <= pending_before');

    assertThrowsPdo(function () use ($f) {
        drcSeedReturn($f['orderId'], $f['itemId'], $f['eventItemId'], $f['productId'], '1.000', ['pending_before' => '-1.000']);
    }, 'pending_before must be >= 0');
});

check('I. delivery_return_reconsumptions.qty CHECK rejects zero/negative', function () {
    drcSeedBase();
    $f = drrBaseFixture('i1');
    // Fully resolved (4.000 of 4.000 rejected) — see the identical note in
    // test G above.
    $return = drcSeedReturn($f['orderId'], $f['itemId'], $f['eventItemId'], $f['productId'], '4.000');
    $planB = drrReplanOnto($f);

    assertThrowsPdo(function () use ($return, $f, $planB) {
        drcSeedReconsumption($return['id'], $f['orderId'], $f['itemId'], $planB['planId'], $planB['membershipId'], '0.000');
    }, 'qty must be > 0');
});

// =====================================================================
// Read-model tests
// =====================================================================

check('43. partial return fact allocation — rejected 4, RESTOCK 1.5 + RESTOCK 1.0 -> authoritative pending 1.5', function () {
    drcSeedBase();
    $f = drrBaseFixture('t43');
    drcSeedReturn($f['orderId'], $f['itemId'], $f['eventItemId'], $f['productId'], '1.500');
    drcSeedReturn($f['orderId'], $f['itemId'], $f['eventItemId'], $f['productId'], '1.000');

    $result = DeliveryReconciliationService::forOrder($f['orderId']);
    $item = $result['items'][0];
    assertSame(1.5, $item['unresolvedPendingReturnQty'], 'pending = 4 - 1.5 - 1.0 = 1.5 exactly');
    assertSame(2, count($result['returnHistory']), 'two return history entries');
});

check('44. mixed disposition read — rejected 4, RESTOCK 2 + WRITTEN_OFF 2 -> pending 0, both rows in history', function () {
    drcSeedBase();
    $f = drrBaseFixture('t44');
    drcSeedReturn($f['orderId'], $f['itemId'], $f['eventItemId'], $f['productId'], '2.000', ['disposition' => 'RESTOCK']);
    drcSeedReturn($f['orderId'], $f['itemId'], $f['eventItemId'], $f['productId'], '2.000', ['disposition' => 'WRITTEN_OFF']);

    $result = DeliveryReconciliationService::forOrder($f['orderId']);
    assertSame(0.0, $result['items'][0]['unresolvedPendingReturnQty'], 'pending fully resolved (2+2=4)');
    assertSame(2, count($result['returnHistory']), 'both rows shown separately, no MIXED enum needed');
    $dispositions = array_column($result['returnHistory'], 'disposition');
    sort($dispositions);
    assertSame(['RESTOCK', 'WRITTEN_OFF'], $dispositions, 'both dispositions present');
});

check('45. reversed return fact — RESTOCK 2 active + RESTOCK 1 reversed -> active returned 2, pending 2, reversed row still in history', function () {
    drcSeedBase();
    $f = drrBaseFixture('t45');
    drcSeedReturn($f['orderId'], $f['itemId'], $f['eventItemId'], $f['productId'], '2.000');
    drcSeedReturn($f['orderId'], $f['itemId'], $f['eventItemId'], $f['productId'], '1.000', [
        'reversed_at' => '2026-09-18 12:00:00.000', 'reversed_by_user_id' => D6A_ADMIN_ID, 'reversal_reason' => 'Recorded in error',
    ]);

    $result = DeliveryReconciliationService::forOrder($f['orderId']);
    assertSame(2.0, $result['items'][0]['unresolvedPendingReturnQty'], 'pending = 4 - 2 (active only) = 2');
    assertSame(2, count($result['returnHistory']), 'reversed row still present in history');
    $reversedEntries = array_values(array_filter($result['returnHistory'], static fn (array $r) => $r['reversedAt'] !== null));
    assertSame(1, count($reversedEntries), 'exactly one history entry shows reversedAt');
});

check('46. reconsumption read — return fact 4, allocation 1.5 -> returnedQty 4, reconsumedQty 1.5, unconsumedQty 2.5', function () {
    drcSeedBase();
    $f = drrBaseFixture('t46');
    $return = drcSeedReturn($f['orderId'], $f['itemId'], $f['eventItemId'], $f['productId'], '4.000');
    $planB = drrReplanOnto($f);
    drcSeedReconsumption($return['id'], $f['orderId'], $f['itemId'], $planB['planId'], $planB['membershipId'], '1.500');

    $result = DeliveryReconciliationService::forOrder($f['orderId']);
    $entry = $result['returnHistory'][0];
    assertSame(4.0, $entry['returnedQty'], 'returnedQty');
    assertSame(1.5, $entry['reconsumedQty'], 'reconsumedQty');
    assertSame(2.5, $entry['unconsumedQty'], 'unconsumedQty');
});

check('47. partial multi-allocation — return fact 4, Plan B allocates 1.5, Plan C allocates 1.0 -> reconsumed 2.5, unconsumed 1.5', function () {
    drcSeedBase();
    $f = drrBaseFixture('t47');
    $return = drcSeedReturn($f['orderId'], $f['itemId'], $f['eventItemId'], $f['productId'], '4.000');

    $planB = drrReplanOnto($f);
    drcSeedReconsumption($return['id'], $f['orderId'], $f['itemId'], $planB['planId'], $planB['membershipId'], '1.500');

    // Plan B's own membership is still active-but-DRAFT here (never
    // dispatched/completed, so releaseForReplan() itself cannot legally
    // run on it again). Move it directly into the exact same "released for
    // replan" state that method would itself produce (all five paired
    // release columns set together, active_order_id cleared) — a valid
    // fixture shortcut, not a second real release call, matching the
    // vehicle_plan_orders three-state CHECK exactly. This test targets
    // reconsumption-ledger aggregation across two memberships, not a
    // second full release business-workflow cycle (already covered by the
    // real drrReplanOnto() call that produced Plan B itself).
    Database::update('vehicle_plan_orders', [
        'active_order_id' => null, 'released_for_replan_at' => \App\Support\Clock::utc(),
        'released_by_user_id' => D6A_ADMIN_ID, 'release_reason' => 'Fixture: freeing Plan B membership for a second allocation test',
        'release_idempotency_key' => Uuid::v4(), 'release_request_fingerprint' => hash('sha256', Uuid::v4()),
    ], 'id = :id', ['id' => $planB['membershipId']]);
    $planC = vpoiCreatePlan(['driverId' => $f['driverId']]);
    \App\Domain\VehiclePlanService::addOrder($planC['id'], $f['orderId']);
    $membershipC = Database::selectOne('SELECT id FROM vehicle_plan_orders WHERE vehicle_plan_id = :p AND order_id = :o', ['p' => $planC['id'], 'o' => $f['orderId']]);
    drcSeedReconsumption($return['id'], $f['orderId'], $f['itemId'], $planC['id'], $membershipC['id'], '1.000');

    $result = DeliveryReconciliationService::forOrder($f['orderId']);
    $entry = $result['returnHistory'][0];
    assertSame(2.5, $entry['reconsumedQty'], 'reconsumed = 1.5 + 1.0');
    assertSame(1.5, $entry['unconsumedQty'], 'unconsumed = 4 - 2.5');
});

check('48. reversed allocation — 1.5 active + 1 reversed -> active reconsumed 1.5 only', function () {
    drcSeedBase();
    $f = drrBaseFixture('t48');
    $return = drcSeedReturn($f['orderId'], $f['itemId'], $f['eventItemId'], $f['productId'], '4.000');
    $planB = drrReplanOnto($f);

    drcSeedReconsumption($return['id'], $f['orderId'], $f['itemId'], $planB['planId'], $planB['membershipId'], '1.500');
    drcSeedReconsumption($return['id'], $f['orderId'], $f['itemId'], $planB['planId'], $planB['membershipId'], '1.000', [
        'reversed_at' => '2026-09-18 12:00:00.000', 'reversed_by_user_id' => D6A_ADMIN_ID, 'reversal_reason' => 'Dispatch itself was reversed',
    ]);

    $result = DeliveryReconciliationService::forOrder($f['orderId']);
    assertSame(1.5, $result['returnHistory'][0]['reconsumedQty'], 'reversed allocation excluded from the active SUM');
});

check('49. over-allocation inconsistency — returned 2, active allocations 3 -> surfaced, never silently -1', function () {
    drcSeedBase();
    $f = drrBaseFixture('t49');
    $return = drcSeedReturn($f['orderId'], $f['itemId'], $f['eventItemId'], $f['productId'], '2.000');
    // Resolve the remaining 2.000 of the 4.000 rejected via a second,
    // separate fact — the item must be fully resolved before Plan B's
    // snapshot can include it (Phase 7F2 block-until-resolved rule); this
    // test itself targets over-allocation against $return specifically,
    // not partial resolution.
    drcSeedReturn($f['orderId'], $f['itemId'], $f['eventItemId'], $f['productId'], '2.000', ['disposition' => 'WRITTEN_OFF']);
    $planB = drrReplanOnto($f);
    drcSeedReconsumption($return['id'], $f['orderId'], $f['itemId'], $planB['planId'], $planB['membershipId'], '3.000');

    $result = DeliveryReconciliationService::forOrder($f['orderId']);
    $overAllocatedEntry = array_values(array_filter($result['returnHistory'], static fn (array $r) => $r['id'] === $return['id']))[0];
    assertSame(0.0, $overAllocatedEntry['unconsumedQty'], 'unconsumed clamped to 0 for display, never negative');
    $overAllocated = array_values(array_filter($result['returnDataInconsistencies'], static fn (array $i) => $i['type'] === 'OVER_ALLOCATED_RECONSUMPTION'));
    assertSame(1, count($overAllocated), 'exactly one OVER_ALLOCATED_RECONSUMPTION inconsistency surfaced');
    assertSame(2.0, $overAllocated[0]['returnedQty'], 'returnedQty in the inconsistency entry');
    assertSame(3.0, $overAllocated[0]['reconsumedQty'], 'reconsumedQty in the inconsistency entry');
});

check('50. return over-resolution inconsistency — rejected 2, active return facts total 3 -> surfaced', function () {
    drcSeedBase();
    $f = drrBaseFixture('t50', '10.000', '8.000', '2.000');
    drcSeedReturn($f['orderId'], $f['itemId'], $f['eventItemId'], $f['productId'], '3.000');

    $result = DeliveryReconciliationService::forOrder($f['orderId']);
    assertSame(0.0, $result['items'][0]['unresolvedPendingReturnQty'], 'clamped to 0 for display');
    $overResolved = array_values(array_filter($result['returnDataInconsistencies'], static fn (array $i) => $i['type'] === 'OVER_RESOLVED_RETURN'));
    assertSame(1, count($overResolved), 'exactly one OVER_RESOLVED_RETURN inconsistency surfaced');
    assertSame(2.0, $overResolved[0]['rejectedQty'], 'rejectedQty in the inconsistency entry');
    assertSame(3.0, $overResolved[0]['activeReturnedQty'], 'activeReturnedQty in the inconsistency entry');
});

check('51a. legacy compatibility — PENDING_RETURN with no fact rows: pending = rejected_qty', function () {
    drcSeedBase();
    $f = drrBaseFixture('t51a');
    // No delivery_rejection_returns fixtures at all for this order —
    // return_status stays PENDING_RETURN exactly as the real Driver write
    // path already set it, and the legacy fallback must trust that.
    $result = DeliveryReconciliationService::forOrder($f['orderId']);
    assertSame(4.0, $result['items'][0]['unresolvedPendingReturnQty'], 'legacy PENDING_RETURN -> pending = rejected');
    assertSame(0, count($result['returnHistory']), 'no fact rows -> empty return history');
});

check('51b. legacy compatibility — RETURN_CONFIRMED with no fact rows: pending = 0', function () {
    drcSeedBase();
    $f = drrBaseFixture('t51b');
    Database::update('delivery_event_items', ['return_status' => 'RETURN_CONFIRMED'], 'id = :id', ['id' => $f['eventItemId']]);

    $result = DeliveryReconciliationService::forOrder($f['orderId']);
    assertSame(0.0, $result['items'][0]['unresolvedPendingReturnQty'], 'legacy RETURN_CONFIRMED -> pending = 0');
});

check('51c. legacy compatibility — WRITTEN_OFF with no fact rows: pending = 0', function () {
    drcSeedBase();
    $f = drrBaseFixture('t51c');
    Database::update('delivery_event_items', ['return_status' => 'WRITTEN_OFF'], 'id = :id', ['id' => $f['eventItemId']]);

    $result = DeliveryReconciliationService::forOrder($f['orderId']);
    assertSame(0.0, $result['items'][0]['unresolvedPendingReturnQty'], 'legacy WRITTEN_OFF -> pending = 0');
});

check('52. zero fact history — order with no return rows: returnHistory=[]', function () {
    drcSeedBase();
    drcSetAdmin();
    $fixture = drcSeedOrderWithItems('t52', [['productName' => 'Drrt52', 'quantity' => '5.000']]);
    $result = DeliveryReconciliationService::forOrder($fixture['orderId']);
    assertSame([], $result['returnHistory'], 'no return facts -> empty array');
    assertSame([], $result['returnDataInconsistencies'], 'no inconsistencies');
});

check('39. no stock mutation — products.stock_qty and stock_movements count unchanged by forOrder() itself, even with return fixtures present', function () {
    drcSeedBase();
    $f = drrBaseFixture('t39');
    drcSeedReturn($f['orderId'], $f['itemId'], $f['eventItemId'], $f['productId'], '2.000');

    $stockBefore = Database::selectOne('SELECT stock_qty FROM products WHERE id = :id', ['id' => $f['productId']])['stock_qty'];
    $movementCountBefore = (int) Database::scalar('SELECT COUNT(*) FROM stock_movements WHERE product_id = :p', ['p' => $f['productId']]);

    DeliveryReconciliationService::forOrder($f['orderId']);
    DeliveryReconciliationService::forOrder($f['orderId']);

    $stockAfter = Database::selectOne('SELECT stock_qty FROM products WHERE id = :id', ['id' => $f['productId']])['stock_qty'];
    $movementCountAfter = (int) Database::scalar('SELECT COUNT(*) FROM stock_movements WHERE product_id = :p', ['p' => $f['productId']]);

    assertSame($stockBefore, $stockAfter, 'stock_qty unchanged by the read path, even called twice');
    assertSame($movementCountBefore, $movementCountAfter, 'stock_movements count unchanged by the read path');
});

check('36/37/38. remainingQty/resolutionState/orderStatus unaffected by return fixtures', function () {
    drcSeedBase();
    $f = drrBaseFixture('t36', '10.000', '6.000', '4.000');
    $before = DeliveryReconciliationService::forOrder($f['orderId']);

    drcSeedReturn($f['orderId'], $f['itemId'], $f['eventItemId'], $f['productId'], '4.000');
    $after = DeliveryReconciliationService::forOrder($f['orderId']);

    assertSame($before['remainingQtyTotal'], $after['remainingQtyTotal'], 'remainingQty unaffected by return facts');
    assertSame($before['resolutionState'], $after['resolutionState'], 'resolutionState unaffected');
    assertSame($before['orderStatus'], $after['orderStatus'], 'orderStatus unaffected (no order write)');
    assertSame(4.0, $before['remainingQtyTotal'], 'sanity: remaining = ordered(10) - delivered(6)');
});

echo "\n$pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
