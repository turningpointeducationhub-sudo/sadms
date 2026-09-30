<?php declare(strict_types=1);

/**
 * Vehicle Planning Phase 7E2A — shared closure-aware remaining-quantity
 * primitive (DeliveryItemProgressService::forOrderItems()) and its
 * vehicle-planning wrapper (RemainingQuantityService). Same style as
 * test_delivery_reconciliation.php: real local MySQL, real unmodified
 * Database/Auth/OrderService/VehiclePlanService/DriverPortalService, no
 * PHPUnit in this project.
 *
 * Run: php test_remaining_quantity.php
 */

require __DIR__ . '/test_remaining_quantity_bootstrap.php';

use App\Core\Auth;
use App\Domain\DeliveryItemProgressService;
use App\Domain\RemainingQuantityService;
use App\Support\Money;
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
// A-F: the core formula, via DeliveryItemProgressService::forOrderItems()
// directly (the shared primitive itself).
// ---------------------------------------------------------------------

check('A. ordered 10 / delivered 0 / closed 0 -> remaining 10', function () {
    drcSetAdmin();
    drcSeedBase();
    $fixture = drcSeedOrderWithItems('a', [['productName' => 'A-Prod', 'quantity' => '10.000']]);
    $itemId = $fixture['itemIds']['A-Prod'];

    $result = DeliveryItemProgressService::forOrderItems([$itemId], D6A_TENANT_A);

    assertSame('10.000', $result[$itemId]['orderedQty'], 'orderedQty');
    assertSame('0.000', $result[$itemId]['deliveredQty'], 'deliveredQty');
    assertSame('0.000', $result[$itemId]['activeClosedQty'], 'activeClosedQty');
    assertSame('10.000', $result[$itemId]['remainingQty'], 'remainingQty');
    assertSame(false, $result[$itemId]['dataInconsistent'], 'dataInconsistent');
});

check('B. ordered 10 / delivered 6 -> remaining 4', function () {
    drcSetAdmin();
    drcSeedBase();
    $fixture = drcSeedOrderWithItems('b', [['productName' => 'B-Prod', 'quantity' => '10.000']]);
    $itemId = $fixture['itemIds']['B-Prod'];
    $dispatch = drcDispatch($fixture['orderId'], 'b');

    drcAsDriver($dispatch);
    drcDeliverAttempt($dispatch['planId'], $fixture['orderId'], [
        $itemId => ['delivered' => '6.000', 'rejected' => '4.000', 'reason' => 'Shop refused rest'],
    ]);

    drcSetAdmin();
    $result = DeliveryItemProgressService::forOrderItems([$itemId], D6A_TENANT_A);

    assertSame('4.000', $result[$itemId]['remainingQty'], 'remainingQty');
});

check('C. ordered 10 / rejected 4 only (nothing delivered) -> remaining 10', function () {
    drcSetAdmin();
    drcSeedBase();
    $fixture = drcSeedOrderWithItems('c', [['productName' => 'C-Prod', 'quantity' => '10.000']]);
    $itemId = $fixture['itemIds']['C-Prod'];
    $dispatch = drcDispatch($fixture['orderId'], 'c');

    drcAsDriver($dispatch);
    drcDeliverAttempt($dispatch['planId'], $fixture['orderId'], [
        $itemId => ['delivered' => '0.000', 'rejected' => '4.000', 'reason' => 'Wrong item'],
    ]);

    drcSetAdmin();
    $result = DeliveryItemProgressService::forOrderItems([$itemId], D6A_TENANT_A);

    assertSame('10.000', $result[$itemId]['remainingQty'], 'rejected qty alone must never reduce remaining');
});

check('D. ordered 10 / delivered 6 / active closure 2 -> remaining 2', function () {
    drcSetAdmin();
    drcSeedBase();
    $fixture = drcSeedOrderWithItems('d', [['productName' => 'D-Prod', 'quantity' => '10.000']]);
    $itemId = $fixture['itemIds']['D-Prod'];
    $dispatch = drcDispatch($fixture['orderId'], 'd');

    drcAsDriver($dispatch);
    drcDeliverAttempt($dispatch['planId'], $fixture['orderId'], [
        $itemId => ['delivered' => '6.000', 'rejected' => '4.000'],
    ]);

    drcSetAdmin();
    drcSeedClosure($fixture['orderId'], $itemId, '2.000', ['remaining_before' => '4.000', 'remaining_after' => '2.000']);

    $result = DeliveryItemProgressService::forOrderItems([$itemId], D6A_TENANT_A);

    assertSame('2.000', $result[$itemId]['remainingQty'], 'remainingQty');
    assertSame('2.000', $result[$itemId]['activeClosedQty'], 'activeClosedQty');
});

check('E. ordered 10 / delivered 6 / active closure 4 -> remaining 0', function () {
    drcSetAdmin();
    drcSeedBase();
    $fixture = drcSeedOrderWithItems('e', [['productName' => 'E-Prod', 'quantity' => '10.000']]);
    $itemId = $fixture['itemIds']['E-Prod'];
    $dispatch = drcDispatch($fixture['orderId'], 'e');

    drcAsDriver($dispatch);
    drcDeliverAttempt($dispatch['planId'], $fixture['orderId'], [
        $itemId => ['delivered' => '6.000', 'rejected' => '4.000'],
    ]);

    drcSetAdmin();
    drcSeedClosure($fixture['orderId'], $itemId, '4.000', ['remaining_before' => '4.000', 'remaining_after' => '0.000']);

    $result = DeliveryItemProgressService::forOrderItems([$itemId], D6A_TENANT_A);

    assertSame('0.000', $result[$itemId]['remainingQty'], 'remainingQty');
});

check('F. reversed closure ignored -> remaining returns to pre-closure value', function () {
    drcSetAdmin();
    drcSeedBase();
    $fixture = drcSeedOrderWithItems('f', [['productName' => 'F-Prod', 'quantity' => '10.000']]);
    $itemId = $fixture['itemIds']['F-Prod'];
    $dispatch = drcDispatch($fixture['orderId'], 'f');

    drcAsDriver($dispatch);
    drcDeliverAttempt($dispatch['planId'], $fixture['orderId'], [
        $itemId => ['delivered' => '6.000', 'rejected' => '4.000'],
    ]);

    drcSetAdmin();
    drcSeedClosure($fixture['orderId'], $itemId, '4.000', [
        'remaining_before' => '4.000', 'remaining_after' => '0.000',
        'reversed_at' => \App\Support\Clock::utc(), 'reversed_by_user_id' => D6A_ADMIN_ID, 'reversal_reason' => 'Closed in error',
    ]);

    $result = DeliveryItemProgressService::forOrderItems([$itemId], D6A_TENANT_A);

    assertSame('0.000', $result[$itemId]['activeClosedQty'], 'a reversed closure must not count as active');
    assertSame('4.000', $result[$itemId]['remainingQty'], 'remaining must return to 4 once the closure is reversed');
});

// ---------------------------------------------------------------------
// G: multi-item order (primitive handles many ids in one call; wrapper
// rolls them up per order).
// ---------------------------------------------------------------------

check('G. multi-item order — each item independent, order rollup sums correctly', function () {
    drcSetAdmin();
    drcSeedBase();
    $fixture = drcSeedOrderWithItems('g', [
        ['productName' => 'G-Item1', 'quantity' => '10.000', 'weightPerUnit' => '1.000'],
        ['productName' => 'G-Item2', 'quantity' => '5.000', 'weightPerUnit' => '2.000'],
    ]);
    $item1 = $fixture['itemIds']['G-Item1'];
    $item2 = $fixture['itemIds']['G-Item2'];
    $dispatch = drcDispatch($fixture['orderId'], 'g');

    drcAsDriver($dispatch);
    drcDeliverAttempt($dispatch['planId'], $fixture['orderId'], [
        $item1 => ['delivered' => '4.000', 'rejected' => '0.000'],
        // item2 untouched this attempt.
    ]);

    drcSetAdmin();
    $items = DeliveryItemProgressService::forOrderItems([$item1, $item2], D6A_TENANT_A);
    assertSame('6.000', $items[$item1]['remainingQty'], 'item1 remaining after partial delivery');
    assertSame('5.000', $items[$item2]['remainingQty'], 'item2 untouched, full remaining');

    $rollup = RemainingQuantityService::forOrders([$fixture['orderId']]);
    assertSame(11.0, $rollup[$fixture['orderId']]['remainingQty'], 'order rollup: 6 + 5');
    assertSame(15.0, $rollup[$fixture['orderId']]['orderedQty'], 'order rollup ordered: 10 + 5');
});

// ---------------------------------------------------------------------
// H: decimal quantities (exact, non-integer, arithmetic).
// ---------------------------------------------------------------------

check('H. decimal quantities — exact subtraction, no floating-point drift', function () {
    drcSetAdmin();
    drcSeedBase();
    $fixture = drcSeedOrderWithItems('h', [['productName' => 'H-Prod', 'quantity' => '7.250']]);
    $itemId = $fixture['itemIds']['H-Prod'];
    $dispatch = drcDispatch($fixture['orderId'], 'h');

    drcAsDriver($dispatch);
    drcDeliverAttempt($dispatch['planId'], $fixture['orderId'], [
        $itemId => ['delivered' => '2.125', 'rejected' => '0.000'],
    ]);

    drcSetAdmin();
    drcSeedClosure($fixture['orderId'], $itemId, '1.000', ['remaining_before' => '5.125', 'remaining_after' => '4.125']);

    $result = DeliveryItemProgressService::forOrderItems([$itemId], D6A_TENANT_A);

    // 7.250 - 2.125 - 1.000 = 4.125, exactly.
    assertSame('4.125', $result[$itemId]['remainingQty'], 'exact decimal remaining');
});

// ---------------------------------------------------------------------
// I/J: proportional line weight + non-terminating rounding — the spec's
// own worked example (ordered 3, delivered 1, lineWeight 10.000 ->
// remainingWeight 6.667).
// ---------------------------------------------------------------------

check('I/J. proportional weight + non-terminating rounding (3 ordered, 1 delivered, 10.000 line weight -> 6.667 remaining)', function () {
    drcSetAdmin();
    drcSeedBase();
    // weightPerUnit chosen so quantity(3.000) x weightPerUnit rounds to
    // exactly 10.000 (Money::weight rounding), matching the spec's own
    // worked example's lineWeight verbatim.
    $fixture = drcSeedOrderWithItems('ij', [
        ['productName' => 'IJ-Prod', 'quantity' => '3.000', 'weightPerUnit' => '3.3333333333'],
    ]);
    $itemId = $fixture['itemIds']['IJ-Prod'];
    $orderItemRow = \App\Core\Database::selectOne('SELECT weight_kg FROM order_items WHERE id = :i', ['i' => $itemId]);
    assertSame('10.000', $orderItemRow['weight_kg'], 'fixture sanity check: line weight is exactly 10.000');

    $dispatch = drcDispatch($fixture['orderId'], 'ij');
    drcAsDriver($dispatch);
    drcDeliverAttempt($dispatch['planId'], $fixture['orderId'], [
        $itemId => ['delivered' => '1.000', 'rejected' => '0.000'],
    ]);

    drcSetAdmin();
    $result = RemainingQuantityService::forOrderItems([$itemId]);

    assertSame(2.0, $result[$itemId]['remainingQty'], 'remainingQty: 3 - 1 = 2');
    assertSame(10.0, $result[$itemId]['orderedWeightKg'], 'orderedWeightKg unchanged');
    // 10.000 x 2 / 3 = 6.6666... -> rounded once, to 3 decimals -> 6.667.
    assertSame(6.667, $result[$itemId]['remainingWeightKg'], 'remainingWeightKg rounded to 3 decimals, half-up');
});

check('rounding is applied once at the leaf, never re-rounded on the order rollup', function () {
    drcSetAdmin();
    drcSeedBase();
    // Two items, each individually producing a repeating-decimal weight
    // proportion; the rollup must equal the exact sum of the two already-
    // rounded per-item figures, not a re-rounding of a raw accumulated sum.
    $fixture = drcSeedOrderWithItems('rr', [
        ['productName' => 'RR-Item1', 'quantity' => '3.000', 'weightPerUnit' => '3.3333333333'], // weight_kg = 10.000
        ['productName' => 'RR-Item2', 'quantity' => '3.000', 'weightPerUnit' => '3.3333333333'], // weight_kg = 10.000
    ]);
    $item1 = $fixture['itemIds']['RR-Item1'];
    $item2 = $fixture['itemIds']['RR-Item2'];
    $dispatch = drcDispatch($fixture['orderId'], 'rr');

    drcAsDriver($dispatch);
    drcDeliverAttempt($dispatch['planId'], $fixture['orderId'], [
        $item1 => ['delivered' => '1.000', 'rejected' => '0.000'],
        $item2 => ['delivered' => '1.000', 'rejected' => '0.000'],
    ]);

    drcSetAdmin();
    $items = RemainingQuantityService::forOrderItems([$item1, $item2]);
    assertSame(6.667, $items[$item1]['remainingWeightKg'], 'item1 leaf-rounded');
    assertSame(6.667, $items[$item2]['remainingWeightKg'], 'item2 leaf-rounded');

    $rollup = RemainingQuantityService::forOrders([$fixture['orderId']]);
    // 6.667 + 6.667 = 13.334 exactly — the sum of the two already-rounded
    // leaf values, not a re-derivation from raw 6.6666...+6.6666...=13.333...
    assertSame(13.334, $rollup[$fixture['orderId']]['remainingWeightKg'], 'rollup sums already-rounded leaves');
});

// ---------------------------------------------------------------------
// K: tenant isolation.
// ---------------------------------------------------------------------

check('K. tenant isolation — a foreign tenant\'s item id is silently absent, never guessed', function () {
    drcSetAdmin();
    drcSeedBase();
    $fixtureA = drcSeedOrderWithItems('k-a', [['productName' => 'K-TenantA', 'quantity' => '10.000']]);
    $fixtureB = drcSeedOrderWithItems('k-b', [['productName' => 'K-TenantB', 'quantity' => '10.000']], ['tenant_id' => D6A_TENANT_B]);
    $itemA = $fixtureA['itemIds']['K-TenantA'];
    $itemB = $fixtureB['itemIds']['K-TenantB'];

    // Ask as Tenant A for BOTH ids — a caller-influenced list spanning
    // tenants, exactly the adversarial case the primitive's own TENANT
    // SAFETY MODEL doc describes.
    $result = DeliveryItemProgressService::forOrderItems([$itemA, $itemB], D6A_TENANT_A);

    assertTrue(isset($result[$itemA]), 'Tenant A item present');
    assertTrue(!isset($result[$itemB]), 'Tenant B item silently absent, not zeroed or guessed');

    // Asked as Tenant B, the same id now resolves correctly.
    $resultB = DeliveryItemProgressService::forOrderItems([$itemB], D6A_TENANT_B);
    assertSame('10.000', $resultB[$itemB]['remainingQty'], 'Tenant B sees its own item correctly');
});

check('K2. RemainingQuantityService derives tenant from Auth, not from caller input', function () {
    drcSetAdmin(D6A_TENANT_A);
    drcSeedBase();
    $fixtureB = drcSeedOrderWithItems('k2-b', [['productName' => 'K2-TenantB', 'quantity' => '5.000']], ['tenant_id' => D6A_TENANT_B]);
    $itemB = $fixtureB['itemIds']['K2-TenantB'];

    // drcSeedOrderWithItems() switches Auth to the fixture's own tenant
    // while building it — switch back to Tenant A explicitly before
    // asserting what Tenant A can see.
    drcSetAdmin(D6A_TENANT_A);
    $result = RemainingQuantityService::forOrderItems([$itemB]);
    assertSame([], $result, 'Tenant A must see nothing for a Tenant B item id');

    drcSetAdmin(D6A_TENANT_B);
    $resultB = RemainingQuantityService::forOrderItems([$itemB]);
    assertTrue(isset($resultB[$itemB]), 'Tenant B sees its own item once authenticated as Tenant B');
});

// ---------------------------------------------------------------------
// L: batched / no N+1.
// ---------------------------------------------------------------------

check('L. no N+1 — a fixed number of query call-sites, none inside a per-item loop', function () {
    $primitiveSource = file_get_contents(__DIR__ . '/src/Domain/DeliveryItemProgressService.php');
    // forOrderItems() itself is appended after itemProgressForOrder()'s own
    // Database:: calls, so isolate just the new method's body for an exact
    // count rather than counting the whole file.
    $start = strpos($primitiveSource, 'public static function forOrderItems(');
    assertTrue($start !== false, 'forOrderItems() method found');
    $methodSource = substr($primitiveSource, $start);

    $callSites = preg_match_all('/Database::select\(/', $methodSource);
    assertSame(3, $callSites, 'expected exactly 3 Database::select call sites in forOrderItems()');

    // The one per-row loop that exists (building $out from $ownedRows) must
    // contain zero Database:: calls of its own — every fact it needs
    // ($deliveredByItem/$closedByItem) was already fetched into a
    // keyed-by-id array before the loop starts.
    if (preg_match('/foreach \(\$ownedRows as \$row\) \{[^}]*Database::/s', $methodSource) === 1) {
        throw new \RuntimeException('a Database:: call was found inside the per-order-item loop');
    }

    $wrapperSource = file_get_contents(__DIR__ . '/src/Domain/RemainingQuantityService.php');
    // rawForOrderItems(): exactly 1 Database::select (the batched weight
    // query) beyond the primitive's own 3. forOrders(): exactly 1 more
    // (the order_id-by-item_id mapping query). 2 total in this file.
    $wrapperCallSites = preg_match_all('/Database::select\(/', $wrapperSource);
    assertSame(2, $wrapperCallSites, 'expected exactly 2 Database::select call sites in RemainingQuantityService.php');
    if (preg_match('/foreach \(\$weightRows as \$row\) \{[^}]*Database::/s', $wrapperSource) === 1) {
        throw new \RuntimeException('a Database:: call was found inside rawForOrderItems()\'s per-item loop');
    }
    if (preg_match('/foreach \(\$rows as \$itemId => \$r\) \{[^}]*Database::/s', $wrapperSource) === 1) {
        throw new \RuntimeException('a Database:: call was found inside forOrders()\'s per-item rollup loop');
    }

    // Functional confirmation on a real bulk fixture — 10 items on one
    // order — completes correctly (a real N+1 bug would still return
    // correct numbers, just via many more queries, so this is a secondary
    // sanity check, not the proof itself).
    drcSetAdmin();
    drcSeedBase();
    $manyItems = [];
    for ($i = 1; $i <= 10; $i++) {
        $manyItems[] = ['productName' => "BulkProduct$i", 'quantity' => '10.000'];
    }
    $fixture = drcSeedOrderWithItems('l', $manyItems);
    $ids = array_values($fixture['itemIds']);

    $result = DeliveryItemProgressService::forOrderItems($ids, D6A_TENANT_A);
    assertSame(10, count($result), 'all 10 items present in one batched call');

    $wrapped = RemainingQuantityService::forOrderItems($ids);
    assertSame(10, count($wrapped), 'wrapper also returns all 10 in one batched call');
});

// ---------------------------------------------------------------------
// M: data inconsistency handling.
// ---------------------------------------------------------------------

check('M. delivered + closed > ordered is flagged, never silently hidden, and clamped (not negative)', function () {
    drcSetAdmin();
    drcSeedBase();
    $fixture = drcSeedOrderWithItems('m', [['productName' => 'M-Prod', 'quantity' => '10.000']]);
    $itemId = $fixture['itemIds']['M-Prod'];
    $dispatch = drcDispatch($fixture['orderId'], 'm');

    drcAsDriver($dispatch);
    drcDeliverAttempt($dispatch['planId'], $fixture['orderId'], [
        $itemId => ['delivered' => '8.000', 'rejected' => '2.000'],
    ]);

    drcSetAdmin();
    // A closure of 5 on top of 8 already delivered exceeds the original 10
    // — structurally prevented once Phase 7E4's own locked cumulative
    // check ships, but this table has no cross-row CHECK (can't, per its
    // own migration doc comment) and 7E1 shipped no write endpoint to
    // enforce it at write time either, so this read path must be able to
    // detect and report it today.
    // remaining_before/remaining_after are audit-snapshot columns only —
    // this method's formula never reads them (only `qty`) — so they are set
    // here to whatever satisfies the table's own row-local CHECK
    // constraints; the actual cross-row inconsistency (delivered 8 + closed
    // 5 > ordered 10) is invisible to those CHECKs by construction (the
    // migration's own doc comment explains why: MySQL CHECK constraints
    // cannot reference other rows), which is exactly the gap this read
    // path exists to surface.
    drcSeedClosure($fixture['orderId'], $itemId, '5.000', ['remaining_before' => '2.000', 'remaining_after' => '0.000']);

    $result = DeliveryItemProgressService::forOrderItems([$itemId], D6A_TENANT_A);

    assertSame(true, $result[$itemId]['dataInconsistent'], 'dataInconsistent must be flagged, never silently absorbed');
    assertSame('0.000', $result[$itemId]['remainingQty'], 'remainingQty is clamped to zero, never negative, once flagged');
});

// ---------------------------------------------------------------------
// Section 7 of the spec — first-time order no-op proof: for every
// currently-eligible (APPROVED/PACKED, never dispatched) Vehicle Plan
// order, remaining must equal ordered exactly, because no delivery/closure
// history can possibly exist yet.
// ---------------------------------------------------------------------

check('7. first-time order no-op — APPROVED order, zero delivered/closed -> remaining == ordered exactly', function () {
    drcSetAdmin();
    drcSeedBase();
    $fixture = drcSeedOrderWithItems('n1', [
        ['productName' => 'NoOp-A1', 'quantity' => '12.500', 'weightPerUnit' => '2.000'],
        ['productName' => 'NoOp-A2', 'quantity' => '3.000', 'weightPerUnit' => '0.750'],
    ], ['status' => 'APPROVED']);

    $rollup = RemainingQuantityService::forOrders([$fixture['orderId']]);

    assertSame($rollup[$fixture['orderId']]['orderedQty'], $rollup[$fixture['orderId']]['remainingQty'], 'remainingQty === orderedQty');
    assertSame($rollup[$fixture['orderId']]['orderedWeightKg'], $rollup[$fixture['orderId']]['remainingWeightKg'], 'remainingWeightKg === orderedWeightKg');
    assertSame(false, $rollup[$fixture['orderId']]['dataInconsistent'], 'a fresh order is never inconsistent');
});

check('7b. first-time order no-op — PACKED order, per-item proof', function () {
    drcSetAdmin();
    drcSeedBase();
    $fixture = drcSeedOrderWithItems('n2', [
        ['productName' => 'NoOp-B1', 'quantity' => '20.000'],
    ], ['status' => 'PACKED']);
    $itemId = $fixture['itemIds']['NoOp-B1'];

    $items = RemainingQuantityService::forOrderItems([$itemId]);

    assertSame(20.0, $items[$itemId]['orderedQty'], 'orderedQty');
    assertSame(20.0, $items[$itemId]['remainingQty'], 'remainingQty');
    assertSame($items[$itemId]['orderedWeightKg'], $items[$itemId]['remainingWeightKg'], 'remainingWeightKg == orderedWeightKg');
});

echo "\n$pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
