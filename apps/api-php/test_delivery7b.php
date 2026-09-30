<?php declare(strict_types=1);

/**
 * Vehicle Planning Phase 7B — Partial Delivery Data Foundation test
 * harness.
 *
 * Reuses test_delivery6e1_bootstrap.php wholesale (same isolated throwaway
 * local MySQL database, sadms_delivery6a_test, same tenant/user/vehicle/
 * product/retailer/order/plan fixtures) — this phase's own migration,
 * database/migrations/2026_09_10_partial_delivery_foundation.sql, has
 * already been applied to that database (verified separately: applied
 * twice, exit code 0 both times, identical resulting schema).
 *
 * No write service exists yet for delivery_event_items/credit_notes/
 * credit_note_items (that is Phase 7C+) — every row this file inserts
 * into those three tables is a direct Database::insert(), exactly the
 * same "bypass the not-yet-built service, only the scenario under test
 * exercises real code" convention every prior Vehicle Planning test
 * harness already uses for its own fixture setup (see
 * d6aBuildAssignedPlan()/d6aSeedEvent() in test_delivery6a_bootstrap.php).
 * The one piece of REAL, unmodified application code exercised here is
 * App\Domain\DeliveryItemProgressService — the new Phase 7B read-only
 * helper.
 *
 * Run: php test_delivery7b.php
 */

require __DIR__ . '/test_delivery6e1_bootstrap.php';
// DeliveryItemProgressService.php is already required by test_delivery6a_bootstrap.php (Vehicle Planning Phase 7E2C) -- requiring it again here would fatal with "Cannot redeclare class".

use App\Core\Database;
use App\Domain\DeliveryItemProgressService;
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

function assertThrows(string $expectedClass, callable $fn, string $context): void
{
    try {
        $fn();
    } catch (\Throwable $e) {
        if (!($e instanceof $expectedClass)) {
            throw new \RuntimeException("$context: expected $expectedClass, got " . get_class($e) . ' (' . $e->getMessage() . ')');
        }

        return;
    }

    throw new \RuntimeException("$context: expected $expectedClass, nothing was thrown");
}

// =========================================================================
// Phase 7B fixture helpers
// =========================================================================

/**
 * Layers on top of d6e1SeedBase() exactly the way THAT function layers on
 * top of d6aSeedBase() for pod_evidence: the shared DELETE lists in
 * test_delivery6a_bootstrap.php predate this phase's three new tables, and
 * delivery_event_items carries a plain RESTRICT FK into delivery_events
 * (deliberately, per this phase's own migration doc comment — a
 * partial-delivery record must never silently vanish via a parent-row
 * cascade), so clearing delivery_events first would fail with a real
 * integrity-constraint violation the moment any earlier scenario in this
 * file has left rows behind. credit_note_items is cleared before
 * credit_notes/delivery_event_items for the same reason (its own
 * order_item_id/delivery_event_item_id FKs are RESTRICT too).
 */
function d7bSeedBase(): void
{
    // Vehicle Planning Phase 7F1/7F2 — deleted FIRST, same leaf-table
    // reasoning as test_delivery6a_bootstrap.php's d6aSeedBase(): both hold
    // a plain RESTRICT FK into delivery_event_items, deleted right below.
    // Guarded by an existence check for the same reason d6aSeedBase()'s own
    // copy is guarded — defensive here even though this file's own chain
    // always points at sadms_delivery6a_test, which does carry the Phase
    // 7F1 migration.
    if ((int) Database::scalar(
        "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'delivery_rejection_returns'"
    ) > 0) {
        Database::run('DELETE FROM `delivery_return_reconsumptions`');
        Database::run('DELETE FROM `delivery_rejection_returns`');
    }
    Database::run('DELETE FROM `credit_note_items`');
    Database::run('DELETE FROM `credit_notes`');
    Database::run('DELETE FROM `delivery_event_items`');
    d6e1SeedBase();
}

function d7bSetAdmin(string $tenant = D6A_TENANT_A): void
{
    \App\Core\Auth::set(['id' => D6A_ADMIN_ID, 'tenant_id' => $tenant, 'role' => 'SUPER_ADMIN']);
}

/** Adds a SECOND order_items row to an already-seeded order (d6aSeedOrder always creates exactly one). */
function d7bAddSecondItem(string $orderId, string $qty = '5.000'): string
{
    $id = Uuid::v4();
    Database::insert('order_items', [
        'id' => $id, 'order_id' => $orderId, 'product_id' => D6A_PRODUCT_1,
        'product_name' => 'Second Test Product', 'sku' => 'SKU-2', 'unit_code' => 'PCS',
        'quantity' => $qty, 'weight_kg' => $qty, 'volume_ltr' => $qty,
    ]);

    return $id;
}

function d7bOrderItemId(string $orderId): string
{
    return (string) Database::scalar('SELECT id FROM order_items WHERE order_id = :o ORDER BY created_at ASC LIMIT 1', ['o' => $orderId]);
}

/**
 * Direct insert into delivery_event_items — every column defaults to a
 * valid, constraint-satisfying value; overrides let a scenario deliberately
 * break one field to prove a specific CHECK/FK fires (mirrors
 * d6aSeedEvent()'s own override convention exactly).
 *
 * @param array<string,mixed> $overrides
 */
function d7bInsertItem(string $eventId, string $orderItemId, string $orderedQty, string $deliveredQty, string $rejectedQty, array $overrides = []): string
{
    $id = Uuid::v4();
    $row = array_merge([
        'id' => $id,
        'tenant_id' => D6A_TENANT_A,
        'delivery_event_id' => $eventId,
        'order_item_id' => $orderItemId,
        'ordered_qty' => $orderedQty,
        'delivered_qty' => $deliveredQty,
        'rejected_qty' => $rejectedQty,
        'rejection_reason' => (float) $rejectedQty > 0 ? 'Damaged in transit' : null,
        'return_status' => (float) $rejectedQty > 0 ? 'PENDING_RETURN' : 'NONE',
    ], $overrides);

    Database::insert('delivery_event_items', $row);

    return $id;
}

/**
 * d6e1BuildDispatchedPlanWithOrder() dispatches the order through the
 * REAL, unmodified VehiclePlanService::dispatchPlan() ->
 * OrderService::transition(..., 'DISPATCHED') -> raiseInvoice() path (see
 * the Phase 7A audit, OrderService.php:299-303) — an invoice already
 * exists for that order by the time this helper is needed. Fetches it
 * rather than inserting a second one, which uq_invoice_order (one invoice
 * per order, ever) would correctly reject.
 */
function d7bInvoiceIdForOrder(string $orderId): string
{
    return (string) Database::scalar('SELECT id FROM invoices WHERE order_id = :o', ['o' => $orderId]);
}

// =========================================================================
// 1. Multiple items in one delivery event
// =========================================================================

check('1. multiple items in one delivery event — both rows recorded, progress reflects both', function (): void {
    d7bSeedBase();
    $f = d6e1BuildDispatchedPlanWithOrder('t1');
    $item1 = d7bOrderItemId($f['orderId']);
    $item2 = d7bAddSecondItem($f['orderId'], '5.000');
    $stopId = d6aStopIdForOrder($f['orderId']);

    $event = d6aSeedEvent($f['planId'], $stopId, $f['orderId'], 'DELIVERED', $f['driverId'], D6A_ADMIN_ID);

    d7bInsertItem($event['id'], $item1, '10.000', '6.000', '4.000');
    d7bInsertItem($event['id'], $item2, '5.000', '5.000', '0.000');

    $progress = DeliveryItemProgressService::itemProgressForOrder($f['orderId']);
    assertSame(2, count($progress), 'two item-progress rows');

    $byId = [];
    foreach ($progress as $row) {
        $byId[$row['order_item_id']] = $row;
    }

    assertSame('6.000', $byId[$item1]['delivered_qty'], 'item1 delivered');
    assertSame('4.000', $byId[$item1]['remaining_qty'], 'item1 remaining');
    assertSame('5.000', $byId[$item2]['delivered_qty'], 'item2 delivered');
    assertSame('0.000', $byId[$item2]['remaining_qty'], 'item2 remaining');

    assertSame(DeliveryItemProgressService::PARTIAL, DeliveryItemProgressService::deliveryProgress($f['orderId']), 'order-level progress is PARTIAL (11 of 15 delivered)');
});

// =========================================================================
// 2. Same order_item across multiple delivery events (repeat attempts)
// =========================================================================

check('2. repeat attempts — same order_item across two delivery_events rows, cumulative delivered correct', function (): void {
    d7bSeedBase();
    $f = d6e1BuildDispatchedPlanWithOrder('t2');
    $item = d7bOrderItemId($f['orderId']);
    $stopId = d6aStopIdForOrder($f['orderId']);

    $event1 = d6aSeedEvent($f['planId'], $stopId, $f['orderId'], 'DELIVERED', $f['driverId'], D6A_ADMIN_ID);
    d7bInsertItem($event1['id'], $item, '10.000', '6.000', '0.000');

    // A second, later attempt — a genuinely separate delivery_events row
    // for the SAME order/item, exactly the scenario D shape from the
    // Phase 7A design (first attempt 6/10, second attempt delivers the
    // remaining 4).
    $event2 = d6aSeedEvent($f['planId'], $stopId, $f['orderId'], 'DELIVERED', $f['driverId'], D6A_ADMIN_ID, ['idempotency_key' => Uuid::v4()]);
    d7bInsertItem($event2['id'], $item, '10.000', '4.000', '0.000');

    assertSame('10.000', DeliveryItemProgressService::deliveredQtyForItem($item), 'cumulative delivered across two attempts');
    assertSame('0.000', DeliveryItemProgressService::remainingQtyForItem($item), 'nothing remaining after both attempts');
    assertSame(DeliveryItemProgressService::FULL, DeliveryItemProgressService::deliveryProgress($f['orderId']), 'order-level progress is FULL once cumulative reaches ordered');
});

// =========================================================================
// 3. Unique event/item protection
// =========================================================================

check('3. UNIQUE(delivery_event_id, order_item_id) rejects a second row for the same attempt+item', function (): void {
    d7bSeedBase();
    $f = d6e1BuildDispatchedPlanWithOrder('t3');
    $item = d7bOrderItemId($f['orderId']);
    $stopId = d6aStopIdForOrder($f['orderId']);
    $event = d6aSeedEvent($f['planId'], $stopId, $f['orderId'], 'DELIVERED', $f['driverId'], D6A_ADMIN_ID);

    d7bInsertItem($event['id'], $item, '10.000', '6.000', '4.000');

    assertThrows(\PDOException::class, function () use ($event, $item): void {
        d7bInsertItem($event['id'], $item, '10.000', '10.000', '0.000');
    }, 'duplicate (delivery_event_id, order_item_id)');
});

// =========================================================================
// 4. Negative quantity rejection
// =========================================================================

check('4. negative delivered_qty is rejected by the DB (CHECK constraint)', function (): void {
    d7bSeedBase();
    $f = d6e1BuildDispatchedPlanWithOrder('t4');
    $item = d7bOrderItemId($f['orderId']);
    $stopId = d6aStopIdForOrder($f['orderId']);
    $event = d6aSeedEvent($f['planId'], $stopId, $f['orderId'], 'DELIVERED', $f['driverId'], D6A_ADMIN_ID);

    assertThrows(\PDOException::class, function () use ($event, $item): void {
        d7bInsertItem($event['id'], $item, '10.000', '-1.000', '0.000');
    }, 'negative delivered_qty');
});

check('4b. negative rejected_qty is rejected by the DB (CHECK constraint)', function (): void {
    d7bSeedBase();
    $f = d6e1BuildDispatchedPlanWithOrder('t4b');
    $item = d7bOrderItemId($f['orderId']);
    $stopId = d6aStopIdForOrder($f['orderId']);
    $event = d6aSeedEvent($f['planId'], $stopId, $f['orderId'], 'DELIVERED', $f['driverId'], D6A_ADMIN_ID);

    assertThrows(\PDOException::class, function () use ($event, $item): void {
        d7bInsertItem($event['id'], $item, '10.000', '0.000', '-1.000', ['rejection_reason' => 'x']);
    }, 'negative rejected_qty');
});

// =========================================================================
// 5. delivered + rejected > ordered rejection
// =========================================================================

check('5. delivered_qty + rejected_qty > ordered_qty is rejected by the DB (CHECK constraint)', function (): void {
    d7bSeedBase();
    $f = d6e1BuildDispatchedPlanWithOrder('t5');
    $item = d7bOrderItemId($f['orderId']);
    $stopId = d6aStopIdForOrder($f['orderId']);
    $event = d6aSeedEvent($f['planId'], $stopId, $f['orderId'], 'DELIVERED', $f['driverId'], D6A_ADMIN_ID);

    assertThrows(\PDOException::class, function () use ($event, $item): void {
        d7bInsertItem($event['id'], $item, '10.000', '8.000', '5.000');
    }, 'delivered+rejected (13) > ordered (10)');
});

check('5b. rejected_qty > 0 without a rejection_reason is rejected by the DB (CHECK constraint)', function (): void {
    d7bSeedBase();
    $f = d6e1BuildDispatchedPlanWithOrder('t5b');
    $item = d7bOrderItemId($f['orderId']);
    $stopId = d6aStopIdForOrder($f['orderId']);
    $event = d6aSeedEvent($f['planId'], $stopId, $f['orderId'], 'DELIVERED', $f['driverId'], D6A_ADMIN_ID);

    assertThrows(\PDOException::class, function () use ($event, $item): void {
        d7bInsertItem($event['id'], $item, '10.000', '6.000', '4.000', ['rejection_reason' => null]);
    }, 'rejected_qty > 0 with NULL rejection_reason');
});

// =========================================================================
// 6. Legacy delivery without item rows
// =========================================================================

check('6a. a legacy DELIVERED order with zero delivery_event_items rows derives progress FULL', function (): void {
    d7bSeedBase();
    d7bSetAdmin();
    $retailerId = Uuid::v4();
    $addressId = Uuid::v4();
    d6aSeedRetailer($retailerId);
    d6aSeedAddress($addressId, $retailerId);
    $orderId = Uuid::v4();
    d6aSeedOrder($orderId, $retailerId, $addressId, ['status' => 'DELIVERED']);

    assertSame(DeliveryItemProgressService::FULL, DeliveryItemProgressService::deliveryProgress($orderId), 'legacy DELIVERED order with no item rows reads as FULL');
});

check('6b. a DISPATCHED order with zero delivery_event_items rows derives progress PENDING', function (): void {
    d7bSeedBase();
    d7bSetAdmin();
    $retailerId = Uuid::v4();
    $addressId = Uuid::v4();
    d6aSeedRetailer($retailerId);
    d6aSeedAddress($addressId, $retailerId);
    $orderId = Uuid::v4();
    d6aSeedOrder($orderId, $retailerId, $addressId, ['status' => 'DISPATCHED']);

    assertSame(DeliveryItemProgressService::PENDING, DeliveryItemProgressService::deliveryProgress($orderId), 'DISPATCHED order with no item rows reads as PENDING');
});

check('6c. a PENDING (never-dispatched) order with zero delivery_event_items rows derives progress NONE', function (): void {
    d7bSeedBase();
    d7bSetAdmin();
    $retailerId = Uuid::v4();
    $addressId = Uuid::v4();
    d6aSeedRetailer($retailerId);
    d6aSeedAddress($addressId, $retailerId);
    $orderId = Uuid::v4();
    d6aSeedOrder($orderId, $retailerId, $addressId, ['status' => 'PENDING']);

    assertSame(DeliveryItemProgressService::NONE, DeliveryItemProgressService::deliveryProgress($orderId), 'PENDING order with no item rows reads as NONE');
});

// =========================================================================
// 7. Tenant isolation
// =========================================================================
//
// No write SERVICE exists yet (Phase 7C), so there is nothing at the
// application layer to exercise for cross-tenant write rejection — that
// enforcement point does not exist until 7C, exactly like pod_evidence
// and delivery_events themselves (neither has a cross-table tenant-
// consistency FK either; per the Phase 7A audit, tenant consistency is
// always application-enforced in this codebase, never DB-enforced beyond
// each row's own tenant_id -> tenants FK). What THIS phase's schema can
// prove, and what this test proves: tenant_id is a real, stored, indexed
// column, and a tenant-scoped query correctly isolates by it.

check('7. tenant_id is stored and a tenant-scoped query correctly isolates rows', function (): void {
    d7bSeedBase();
    $f = d6e1BuildDispatchedPlanWithOrder('t7');
    $item = d7bOrderItemId($f['orderId']);
    $stopId = d6aStopIdForOrder($f['orderId']);
    $event = d6aSeedEvent($f['planId'], $stopId, $f['orderId'], 'DELIVERED', $f['driverId'], D6A_ADMIN_ID);
    $rowId = d7bInsertItem($event['id'], $item, '10.000', '6.000', '4.000');

    $row = Database::selectOne('SELECT tenant_id FROM delivery_event_items WHERE id = :i', ['i' => $rowId]);
    assertSame(D6A_TENANT_A, $row['tenant_id'], 'row stored under tenant A');

    $crossTenantCount = (int) Database::scalar('SELECT COUNT(*) FROM delivery_event_items WHERE id = :i AND tenant_id = :t', ['i' => $rowId, 't' => D6A_TENANT_B]);
    assertSame(0, $crossTenantCount, 'tenant-B-scoped query does not see tenant-A row');

    $sameTenantCount = (int) Database::scalar('SELECT COUNT(*) FROM delivery_event_items WHERE id = :i AND tenant_id = :t', ['i' => $rowId, 't' => D6A_TENANT_A]);
    assertSame(1, $sameTenantCount, 'tenant-A-scoped query sees its own row');
});

// =========================================================================
// 8. FK integrity
// =========================================================================

check('8a. a non-existent delivery_event_id is rejected by the DB (FK constraint)', function (): void {
    d7bSeedBase();
    $f = d6e1BuildDispatchedPlanWithOrder('t8a');
    $item = d7bOrderItemId($f['orderId']);

    assertThrows(\PDOException::class, function () use ($item): void {
        d7bInsertItem(Uuid::v4(), $item, '10.000', '6.000', '0.000');
    }, 'non-existent delivery_event_id');
});

check('8b. a non-existent order_item_id is rejected by the DB (FK constraint)', function (): void {
    d7bSeedBase();
    $f = d6e1BuildDispatchedPlanWithOrder('t8b');
    $stopId = d6aStopIdForOrder($f['orderId']);
    $event = d6aSeedEvent($f['planId'], $stopId, $f['orderId'], 'DELIVERED', $f['driverId'], D6A_ADMIN_ID);

    assertThrows(\PDOException::class, function () use ($event): void {
        d7bInsertItem($event['id'], Uuid::v4(), '10.000', '6.000', '0.000');
    }, 'non-existent order_item_id');
});

// =========================================================================
// 9. Migration is safe to run a second time
// =========================================================================

check('9. migration file re-applies cleanly (exit 0) against an already-migrated database', function (): void {
    $migrationPath = __DIR__ . '/database/migrations/2026_09_10_partial_delivery_foundation.sql';
    $cmd = 'mysql -h127.0.0.1 -uroot sadms_delivery6a_test < ' . escapeshellarg($migrationPath) . ' 2>&1';
    exec($cmd, $output, $exitCode);

    assertSame(0, $exitCode, 'second migration run exit code (' . implode(' ', $output) . ')');

    $tables = Database::select("SHOW TABLES LIKE 'delivery_event_items'");
    assertSame(1, count($tables), 'delivery_event_items still exists exactly once after re-run');
});

// =========================================================================
// 10. Credit-note relational integrity
// =========================================================================

check('10a. a credit_note + credit_note_item insert succeeds and reads back correctly', function (): void {
    d7bSeedBase();
    $f = d6e1BuildDispatchedPlanWithOrder('t10');
    $item = d7bOrderItemId($f['orderId']);
    $stopId = d6aStopIdForOrder($f['orderId']);
    $event = d6aSeedEvent($f['planId'], $stopId, $f['orderId'], 'DELIVERED', $f['driverId'], D6A_ADMIN_ID);
    $deliveryItemId = d7bInsertItem($event['id'], $item, '10.000', '6.000', '4.000');

    $order = Database::selectOne('SELECT retailer_id FROM orders WHERE id = :o', ['o' => $f['orderId']]);
    $invoiceId = d7bInvoiceIdForOrder($f['orderId']);

    $creditNoteId = Uuid::v4();
    Database::insert('credit_notes', [
        'id' => $creditNoteId, 'tenant_id' => D6A_TENANT_A, 'order_id' => $f['orderId'],
        'invoice_id' => $invoiceId, 'retailer_id' => $order['retailer_id'],
        'credit_note_number' => 'CN-' . substr($creditNoteId, -8),
        'subtotal' => '400.00', 'taxable_amount' => '400.00', 'total_amount' => '472.00',
        'created_by_user_id' => D6A_ADMIN_ID,
    ]);

    $creditNoteItemId = Uuid::v4();
    Database::insert('credit_note_items', [
        'id' => $creditNoteItemId, 'credit_note_id' => $creditNoteId, 'order_item_id' => $item,
        'delivery_event_item_id' => $deliveryItemId, 'quantity' => '4.000', 'rate' => '100.00',
        'tax_rate' => '18.00', 'taxable_amount' => '400.00', 'line_total' => '472.00',
    ]);

    $readBack = Database::selectOne('SELECT * FROM credit_note_items WHERE id = :i', ['i' => $creditNoteItemId]);
    assertSame($creditNoteId, $readBack['credit_note_id'], 'credit_note_id round-trips');
    assertSame($deliveryItemId, $readBack['delivery_event_item_id'], 'delivery_event_item_id round-trips, traceable back to the exact attempt');

    // ON DELETE CASCADE from credit_notes -> credit_note_items, mirroring
    // order_items' own fk_items_order ON DELETE CASCADE precedent.
    Database::run('DELETE FROM credit_notes WHERE id = :i', ['i' => $creditNoteId]);
    $afterDelete = Database::selectOne('SELECT * FROM credit_note_items WHERE id = :i', ['i' => $creditNoteItemId]);
    assertTrue($afterDelete === null, 'credit_note_items row cascade-deleted with its parent credit_note');
});

check('10b. credit_note_items.quantity <= 0 is rejected by the DB (CHECK constraint)', function (): void {
    d7bSeedBase();
    $f = d6e1BuildDispatchedPlanWithOrder('t10b');
    $item = d7bOrderItemId($f['orderId']);
    $order = Database::selectOne('SELECT retailer_id FROM orders WHERE id = :o', ['o' => $f['orderId']]);
    $invoiceId = d7bInvoiceIdForOrder($f['orderId']);

    $creditNoteId = Uuid::v4();
    Database::insert('credit_notes', [
        'id' => $creditNoteId, 'tenant_id' => D6A_TENANT_A, 'order_id' => $f['orderId'],
        'invoice_id' => $invoiceId, 'retailer_id' => $order['retailer_id'],
        'credit_note_number' => 'CN-' . substr($creditNoteId, -8),
        'created_by_user_id' => D6A_ADMIN_ID,
    ]);

    assertThrows(\PDOException::class, function () use ($creditNoteId, $item): void {
        Database::insert('credit_note_items', [
            'id' => Uuid::v4(), 'credit_note_id' => $creditNoteId, 'order_item_id' => $item,
            'quantity' => '0.000', 'rate' => '100.00', 'tax_rate' => '18.00',
            'taxable_amount' => '0.00', 'line_total' => '0.00',
        ]);
    }, 'zero quantity credit_note_items row');
});

check('10c. two credit_notes for the same order are both allowed (no UNIQUE(order_id), unlike invoices)', function (): void {
    d7bSeedBase();
    $f = d6e1BuildDispatchedPlanWithOrder('t10c');
    $order = Database::selectOne('SELECT retailer_id FROM orders WHERE id = :o', ['o' => $f['orderId']]);
    $invoiceId = d7bInvoiceIdForOrder($f['orderId']);

    foreach (['CN-A', 'CN-B'] as $suffix) {
        Database::insert('credit_notes', [
            'id' => Uuid::v4(), 'tenant_id' => D6A_TENANT_A, 'order_id' => $f['orderId'],
            'invoice_id' => $invoiceId, 'retailer_id' => $order['retailer_id'],
            'credit_note_number' => $suffix . '-' . substr(Uuid::v4(), -8),
            'created_by_user_id' => D6A_ADMIN_ID,
        ]);
    }

    $count = (int) Database::scalar('SELECT COUNT(*) FROM credit_notes WHERE order_id = :o', ['o' => $f['orderId']]);
    assertSame(2, $count, 'a second credit note against the same order is not blocked');
});

// =========================================================================

echo "\n$pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
