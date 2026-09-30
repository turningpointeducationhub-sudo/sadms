<?php declare(strict_types=1);

/**
 * Vehicle Planning Phase 7C Release Gate — GST/discount/fractional
 * multi-attempt financial spot-check.
 *
 * Closes the specific remaining risk flagged in the Phase 7C FINAL
 * RETURN: the original test_delivery7c.php suite deliberately used
 * tax_rate=0 fixtures for easy hand-verification. This file instead
 * builds order_items through the REAL App\Support\Gst::line() computation
 * (the exact same function OrderService::create() itself calls), with a
 * real 18% GST rate, a real discount, a fractional quantity, and a
 * fractional unit price — then proves OrderService::creditDeliveredQuantities()'s
 * telescoping formula still credits exactly the item's real line_total
 * across two delivery attempts, with no drift.
 *
 * Run: php test_delivery7c_gate_gst.php
 */

require __DIR__ . '/test_delivery6e1_bootstrap.php';
// DeliveryItemProgressService.php is already required by test_delivery6a_bootstrap.php (Vehicle Planning Phase 7E2C) -- requiring it again here would fatal with "Cannot redeclare class".

use App\Core\Auth;
use App\Core\Database;
use App\Domain\DriverPortalService;
use App\Support\Gst;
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

function d7cgSetAdmin(): void
{
    Auth::set(['id' => D6A_ADMIN_ID, 'tenant_id' => D6A_TENANT_A, 'role' => 'SUPER_ADMIN']);
}

check('GST1. real 18% GST + 10% discount + fractional qty/rate, two attempts, cumulative credit equals real line_total exactly', function (): void {
    d6e1SeedBase();
    d7cgSetAdmin();

    // ---- Build one order_item via the REAL Gst::line() computation, the
    // exact same call OrderService::create() itself makes (OrderService.php
    // lines ~130-137) — not a simplified test-only formula.
    $quantity = '7.500';
    $unitPrice = '133.33';
    $discountPercent = '10';
    $taxRate = '18.00';
    $cessRate = '0.00';

    $gross = Money::mul($quantity, $unitPrice);
    $discountAmount = Money::money(Money::div(Money::mul($gross, $discountPercent), '100'));
    $tax = Gst::line($quantity, $unitPrice, $discountAmount, $taxRate, $cessRate, false, false);

    echo "    (fixture: gross=$gross discount=$discountAmount taxable={$tax['taxableAmount']} cgst={$tax['cgstAmount']} sgst={$tax['sgstAmount']} lineTotal={$tax['lineTotal']})\n";

    $retailerId = 'g7c00000-0000-0000-0000-000000000r1';
    $addressId = 'g7c00000-0000-0000-0000-000000000a1';
    d6aSeedRetailer($retailerId);
    d6aSeedAddress($addressId, $retailerId);

    $orderId = 'g7c00000-0000-0000-0000-000000000o1';
    $itemId = Uuid::v4();

    Database::insert('order_items', [
        'id' => $itemId, 'order_id' => $orderId, 'product_id' => D6A_PRODUCT_1,
        'product_name' => 'GST Product', 'sku' => 'GSTP', 'unit_code' => 'PCS',
        'quantity' => $quantity, 'unit_price' => $unitPrice, 'mrp' => $unitPrice,
        'discount_percent' => $discountPercent, 'discount_amount' => $discountAmount,
        'tax_rate' => $taxRate, 'cess_rate' => $cessRate,
        'taxable_amount' => $tax['taxableAmount'], 'cgst_amount' => $tax['cgstAmount'],
        'sgst_amount' => $tax['sgstAmount'], 'igst_amount' => $tax['igstAmount'], 'cess_amount' => $tax['cessAmount'],
        'line_total' => $tax['lineTotal'], 'weight_kg' => $quantity,
    ]);
    Database::insert('orders', [
        'id' => $orderId, 'tenant_id' => D6A_TENANT_A, 'retailer_id' => $retailerId,
        'placed_by_user_id' => D6A_ADMIN_ID,
        'delivery_address_id' => $addressId, 'order_number' => 'ORD-GST-1',
        'status' => 'APPROVED', 'order_date' => date('Y-m-d H:i:s'),
        'total_amount' => $tax['lineTotal'], 'total_quantity' => $quantity,
        'total_weight_kg' => $quantity, 'total_volume_ltr' => '0.000',
    ]);

    $driverUserId = 'g7c10000-0000-0000-0000-0000000d1';
    $driverId = 'g7c20000-0000-0000-0000-0000000d1';
    d6aSeedDriverUser($driverUserId);
    d6aSeedDriver($driverId, $driverUserId);
    Database::update('orders', ['status' => 'PACKED'], 'id = :id', ['id' => $orderId]);
    $planId = 'g7c30000-0000-0000-0000-0000000p1';
    d6aBuildAssignedPlan($planId, $driverId, [$orderId], 'DISPATCHED');

    Auth::set(['id' => $driverUserId, 'tenant_id' => D6A_TENANT_A, 'role' => 'DRIVER', 'driver_id' => $driverId]);

    // Attempt 1: deliver 4.5 of 7.5 (a genuinely fractional partial split).
    DriverPortalService::deliverOrder($planId, $orderId, Uuid::v4(), [
        'items' => [['orderItemId' => $itemId, 'deliveredQty' => '4.5', 'rejectedQty' => '0']],
    ]);
    $afterFirst = (string) Database::scalar('SELECT outstanding_amount FROM retailers WHERE id = :id', ['id' => $retailerId]);

    // Attempt 2: deliver the remaining 3.0 — completes the order.
    DriverPortalService::deliverOrder($planId, $orderId, Uuid::v4(), [
        'items' => [['orderItemId' => $itemId, 'deliveredQty' => '3.0', 'rejectedQty' => '0']],
    ]);
    $afterSecond = (string) Database::scalar('SELECT outstanding_amount FROM retailers WHERE id = :id', ['id' => $retailerId]);
    $status = (string) Database::scalar('SELECT status FROM orders WHERE id = :id', ['id' => $orderId]);

    assertSame('DELIVERED', $status, 'order reaches DELIVERED after both fractional attempts');
    assertSame($tax['lineTotal'], Money::money($afterSecond), 'cumulative credit across two fractional attempts equals the REAL Gst::line()-computed line_total exactly, starting from zero outstanding');

    echo "    (cumulative credited=$afterSecond, expected line_total={$tax['lineTotal']} -- MATCH)\n";
});

check('GST2. interstate IGST variant — cumulative credit still equals real line_total exactly', function (): void {
    d6e1SeedBase();
    d7cgSetAdmin();

    $quantity = '3.333';
    $unitPrice = '250.00';
    $discountAmount = '0.00';
    $taxRate = '12.00';
    $cessRate = '1.50';

    $tax = Gst::line($quantity, $unitPrice, $discountAmount, $taxRate, $cessRate, false, true);

    $retailerId = 'g7c00000-0000-0000-0000-000000000r2';
    $addressId = 'g7c00000-0000-0000-0000-000000000a2';
    d6aSeedRetailer($retailerId);
    d6aSeedAddress($addressId, $retailerId);

    $orderId = 'g7c00000-0000-0000-0000-000000000o2';
    $itemId = Uuid::v4();

    Database::insert('order_items', [
        'id' => $itemId, 'order_id' => $orderId, 'product_id' => D6A_PRODUCT_1,
        'product_name' => 'IGST Product', 'sku' => 'IGSTP', 'unit_code' => 'PCS',
        'quantity' => $quantity, 'unit_price' => $unitPrice, 'mrp' => $unitPrice,
        'tax_rate' => $taxRate, 'cess_rate' => $cessRate,
        'taxable_amount' => $tax['taxableAmount'], 'cgst_amount' => $tax['cgstAmount'],
        'sgst_amount' => $tax['sgstAmount'], 'igst_amount' => $tax['igstAmount'], 'cess_amount' => $tax['cessAmount'],
        'line_total' => $tax['lineTotal'], 'weight_kg' => $quantity,
    ]);
    Database::insert('orders', [
        'id' => $orderId, 'tenant_id' => D6A_TENANT_A, 'retailer_id' => $retailerId,
        'placed_by_user_id' => D6A_ADMIN_ID,
        'delivery_address_id' => $addressId, 'order_number' => 'ORD-GST-2',
        'status' => 'APPROVED', 'order_date' => date('Y-m-d H:i:s'),
        'total_amount' => $tax['lineTotal'], 'total_quantity' => $quantity,
        'total_weight_kg' => $quantity, 'total_volume_ltr' => '0.000',
    ]);

    $driverUserId = 'g7c10000-0000-0000-0000-0000000d2';
    $driverId = 'g7c20000-0000-0000-0000-0000000d2';
    d6aSeedDriverUser($driverUserId);
    d6aSeedDriver($driverId, $driverUserId);
    Database::update('orders', ['status' => 'PACKED'], 'id = :id', ['id' => $orderId]);
    $planId = 'g7c30000-0000-0000-0000-0000000p2';
    d6aBuildAssignedPlan($planId, $driverId, [$orderId], 'DISPATCHED');

    Auth::set(['id' => $driverUserId, 'tenant_id' => D6A_TENANT_A, 'role' => 'DRIVER', 'driver_id' => $driverId]);

    // Single-attempt full delivery of a fractional-quantity IGST line.
    DriverPortalService::deliverOrder($planId, $orderId, Uuid::v4(), [
        'items' => [['orderItemId' => $itemId, 'deliveredQty' => $quantity, 'rejectedQty' => '0']],
    ]);

    $outstanding = (string) Database::scalar('SELECT outstanding_amount FROM retailers WHERE id = :id', ['id' => $retailerId]);
    assertSame($tax['lineTotal'], Money::money($outstanding), 'IGST fractional-quantity full delivery credits exactly the real line_total');
});

echo "\n$pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
