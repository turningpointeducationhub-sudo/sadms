<?php declare(strict_types=1);

/**
 * Vehicle Planning Phase 6E3A — Structured POD Evidence Exceptions test
 * harness.
 *
 * Reuses test_delivery6e1_bootstrap.php wholesale (same isolated throwaway
 * local MySQL database, same fixtures, same delivery_events schema — this
 * phase's own migration, 2026_09_10_delivery_events_pod_exceptions.sql,
 * has already been applied to that database).
 *
 * Run: php test_delivery6e3a.php
 */

require __DIR__ . '/test_delivery6e1_bootstrap.php';

use App\Core\Auth;
use App\Core\Database;
use App\Core\HttpException;
use App\Domain\DriverPortalService;
use App\Domain\PodEvidenceService;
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

function d6e3aSetAdmin(string $tenant = 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa'): void
{
    Auth::set(['id' => 'a0000000-0000-0000-0000-000000000001', 'tenant_id' => $tenant, 'role' => 'SUPER_ADMIN']);
}

function d6e3aRow(string $orderId): array
{
    return Database::selectOne(
        "SELECT * FROM delivery_events WHERE order_id = :o AND event_type = 'DELIVERED'",
        ['o' => $orderId]
    ) ?? throw new \RuntimeException('missing DELIVERED row');
}

// =========================================================================
// Write path — structured exception fields
// =========================================================================

check('1. photo exception only — stored with the flag set, reason preserved, signature exception left false', function (): void {
    d6e1SeedBase();
    $f = d6e1BuildDispatchedPlanWithOrder('a1');
    Auth::set(['id' => $f['driverUserId'], 'tenant_id' => 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa', 'role' => 'DRIVER', 'driver_id' => $f['driverId']]);

    d6e1DeliverAndGetEventId($f['planId'], $f['orderId'], [
        'photoExceptionFlag' => true, 'photoExceptionReason' => 'Recipient refused a photo',
    ]);

    $row = d6e3aRow($f['orderId']);
    assertSame(1, (int) $row['photo_exception_flag'], 'photo flag stored true');
    assertSame('Recipient refused a photo', $row['photo_exception_reason'], 'photo reason stored verbatim');
    assertSame(0, (int) $row['signature_exception_flag'], 'signature flag defaults false, not null');
    assertTrue($row['signature_exception_reason'] === null, 'signature reason stays null');
});

check('2. signature exception only — stored with the flag set, reason preserved, photo exception left false', function (): void {
    d6e1SeedBase();
    $f = d6e1BuildDispatchedPlanWithOrder('a2');
    Auth::set(['id' => $f['driverUserId'], 'tenant_id' => 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa', 'role' => 'DRIVER', 'driver_id' => $f['driverId']]);

    d6e1DeliverAndGetEventId($f['planId'], $f['orderId'], [
        'signatureExceptionFlag' => true, 'signatureExceptionReason' => 'Recipient has no free hand',
    ]);

    $row = d6e3aRow($f['orderId']);
    assertSame(0, (int) $row['photo_exception_flag'], 'photo flag defaults false');
    assertSame(1, (int) $row['signature_exception_flag'], 'signature flag stored true');
    assertSame('Recipient has no free hand', $row['signature_exception_reason'], 'signature reason stored verbatim');
});

check('3. both exceptions declared together', function (): void {
    d6e1SeedBase();
    $f = d6e1BuildDispatchedPlanWithOrder('a3');
    Auth::set(['id' => $f['driverUserId'], 'tenant_id' => 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa', 'role' => 'DRIVER', 'driver_id' => $f['driverId']]);

    d6e1DeliverAndGetEventId($f['planId'], $f['orderId'], [
        'photoExceptionFlag' => true, 'photoExceptionReason' => 'Camera broken',
        'signatureExceptionFlag' => true, 'signatureExceptionReason' => 'No signal to load canvas',
    ]);

    $row = d6e3aRow($f['orderId']);
    assertSame(1, (int) $row['photo_exception_flag'], 'photo flag true');
    assertSame(1, (int) $row['signature_exception_flag'], 'signature flag true');
    assertSame('Camera broken', $row['photo_exception_reason'], 'photo reason');
    assertSame('No signal to load canvas', $row['signature_exception_reason'], 'signature reason');
});

check('4. reason required — flag true with an empty reason is rejected, and writes nothing', function (): void {
    d6e1SeedBase();
    $f = d6e1BuildDispatchedPlanWithOrder('a4');
    Auth::set(['id' => $f['driverUserId'], 'tenant_id' => 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa', 'role' => 'DRIVER', 'driver_id' => $f['driverId']]);

    assertThrows(HttpException::class, function () use ($f): void {
        DriverPortalService::deliverOrder($f['planId'], $f['orderId'], Uuid::v4(), [
            'photoExceptionFlag' => true, 'photoExceptionReason' => '   ',
        ]);
    }, 'empty (whitespace-only) reason rejected');

    assertSame(0, (int) Database::scalar('SELECT COUNT(*) FROM delivery_events WHERE order_id = :o', ['o' => $f['orderId']]), 'no row written');
    assertSame('DISPATCHED', Database::scalar('SELECT status FROM orders WHERE id = :id', ['id' => $f['orderId']]), 'order status untouched');
});

check('5. a reason given while the flag is false is rejected, not silently dropped', function (): void {
    d6e1SeedBase();
    $f = d6e1BuildDispatchedPlanWithOrder('a5');
    Auth::set(['id' => $f['driverUserId'], 'tenant_id' => 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa', 'role' => 'DRIVER', 'driver_id' => $f['driverId']]);

    assertThrows(HttpException::class, function () use ($f): void {
        DriverPortalService::deliverOrder($f['planId'], $f['orderId'], Uuid::v4(), [
            'photoExceptionFlag' => false, 'photoExceptionReason' => 'Stray reason with no flag',
        ]);
    }, 'reason without its flag rejected');

    assertSame(0, (int) Database::scalar('SELECT COUNT(*) FROM delivery_events WHERE order_id = :o', ['o' => $f['orderId']]), 'no row written');
});

check('6. idempotent replay with the identical exception payload returns the same eventId, writes no second row', function (): void {
    d6e1SeedBase();
    $f = d6e1BuildDispatchedPlanWithOrder('a6');
    Auth::set(['id' => $f['driverUserId'], 'tenant_id' => 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa', 'role' => 'DRIVER', 'driver_id' => $f['driverId']]);

    $key = Uuid::v4();
    $payload = ['photoExceptionFlag' => true, 'photoExceptionReason' => 'Camera broken'];
    $first = DriverPortalService::deliverOrder($f['planId'], $f['orderId'], $key, $payload);
    $second = DriverPortalService::deliverOrder($f['planId'], $f['orderId'], $key, $payload);

    assertSame($first['eventId'], $second['eventId'], 'same exact eventId on replay');
    assertSame(1, (int) Database::scalar('SELECT COUNT(*) FROM delivery_events WHERE order_id = :o', ['o' => $f['orderId']]), 'exactly one row total');
});

check('7. the same idempotency key with a changed reason is rejected as a conflict, never silently accepted', function (): void {
    d6e1SeedBase();
    $f = d6e1BuildDispatchedPlanWithOrder('a7');
    Auth::set(['id' => $f['driverUserId'], 'tenant_id' => 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa', 'role' => 'DRIVER', 'driver_id' => $f['driverId']]);

    $key = Uuid::v4();
    DriverPortalService::deliverOrder($f['planId'], $f['orderId'], $key, [
        'photoExceptionFlag' => true, 'photoExceptionReason' => 'Camera broken',
    ]);

    assertThrows(HttpException::class, function () use ($f, $key): void {
        DriverPortalService::deliverOrder($f['planId'], $f['orderId'], $key, [
            'photoExceptionFlag' => true, 'photoExceptionReason' => 'A totally different reason',
        ]);
    }, 'changed reason under the same key is a fingerprint mismatch');

    assertSame(1, (int) Database::scalar('SELECT COUNT(*) FROM delivery_events WHERE order_id = :o', ['o' => $f['orderId']]), 'still exactly one row — the first one');
});

check('7b. the same idempotency key with the exception flag itself flipped is also a conflict', function (): void {
    d6e1SeedBase();
    $f = d6e1BuildDispatchedPlanWithOrder('a7b');
    Auth::set(['id' => $f['driverUserId'], 'tenant_id' => 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa', 'role' => 'DRIVER', 'driver_id' => $f['driverId']]);

    $key = Uuid::v4();
    DriverPortalService::deliverOrder($f['planId'], $f['orderId'], $key, [
        'photoExceptionFlag' => true, 'photoExceptionReason' => 'Camera broken',
    ]);

    assertThrows(HttpException::class, function () use ($f, $key): void {
        DriverPortalService::deliverOrder($f['planId'], $f['orderId'], $key, [
            'photoExceptionFlag' => false, 'photoExceptionReason' => null,
        ]);
    }, 'flipped flag under the same key is a fingerprint mismatch');
});

check('8. notes is never parsed for exception markers — a literal "[POD]"-style string in notes stays inert, plain text', function (): void {
    d6e1SeedBase();
    $f = d6e1BuildDispatchedPlanWithOrder('a8');
    Auth::set(['id' => $f['driverUserId'], 'tenant_id' => 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa', 'role' => 'DRIVER', 'driver_id' => $f['driverId']]);

    d6e1DeliverAndGetEventId($f['planId'], $f['orderId'], [
        'notes' => '[POD] Photo not captured: this looks like the old format but is just notes text',
    ]);

    $row = d6e3aRow($f['orderId']);
    assertSame('[POD] Photo not captured: this looks like the old format but is just notes text', $row['notes'], 'notes preserved verbatim');
    assertSame(0, (int) $row['photo_exception_flag'], 'the structured flag is NOT set by anything in notes text');
    assertTrue($row['photo_exception_reason'] === null, 'no reason inferred from notes');

    d6e3aSetAdmin();
    $detail = VehiclePlanService::detail($f['planId']);
    // Photo was never actually attached and no structured exception was
    // declared, so this order is genuinely MISSING — notes text alone
    // never satisfies the requirement, confirming no parsing occurred.
    assertSame('MISSING', $detail['orders'][0]['podStatus'], 'podStatus is not influenced by notes content');
});

check('9. existing Delivered behavior is unchanged: DISPATCHED -> DELIVERED still transitions via OrderService, delivered_at is set', function (): void {
    d6e1SeedBase();
    $f = d6e1BuildDispatchedPlanWithOrder('a9');
    Auth::set(['id' => $f['driverUserId'], 'tenant_id' => 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa', 'role' => 'DRIVER', 'driver_id' => $f['driverId']]);

    d6e1DeliverAndGetEventId($f['planId'], $f['orderId'], [
        'photoExceptionFlag' => true, 'photoExceptionReason' => 'Camera broken',
    ]);

    $order = Database::selectOne('SELECT status, delivered_at FROM orders WHERE id = :id', ['id' => $f['orderId']]);
    assertSame('DELIVERED', $order['status'], 'order transitioned to DELIVERED as normal');
    assertTrue($order['delivered_at'] !== null, 'delivered_at set as normal');
});

check('10. cross-tenant safety unchanged — a driver in one tenant cannot deliver an order belonging to another', function (): void {
    d6e1SeedBase();
    $f1 = d6e1BuildDispatchedPlanWithOrder('a10');

    $tenantBDriverUser = 'e1900000-0000-0000-0000-0000000b10';
    $tenantBDriver = 'e1910000-0000-0000-0000-0000000b10';
    Database::insert('users', ['id' => $tenantBDriverUser, 'tenant_id' => 'bbbbbbbb-bbbb-bbbb-bbbb-bbbbbbbbbbbb', 'name' => 'Tenant B Driver', 'role' => 'DRIVER', 'password_hash' => password_hash('x', PASSWORD_BCRYPT)]);
    Database::insert('drivers', ['id' => $tenantBDriver, 'tenant_id' => 'bbbbbbbb-bbbb-bbbb-bbbb-bbbbbbbbbbbb', 'user_id' => $tenantBDriverUser, 'code' => 'DRV-B10', 'name' => 'Tenant B Driver', 'phone' => '9000000010', 'is_active' => 1]);
    Auth::set(['id' => $tenantBDriverUser, 'tenant_id' => 'bbbbbbbb-bbbb-bbbb-bbbb-bbbbbbbbbbbb', 'role' => 'DRIVER', 'driver_id' => $tenantBDriver]);

    assertThrows(HttpException::class, function () use ($f1): void {
        DriverPortalService::deliverOrder($f1['planId'], $f1['orderId'], Uuid::v4(), [
            'photoExceptionFlag' => true, 'photoExceptionReason' => 'irrelevant — should never reach this far',
        ]);
    }, 'cross-tenant delivery attempt (with an exception payload) still rejected before any write');
});

check('10b. the admin evidence endpoint never leaks another tenant\'s exception reason text', function (): void {
    d6e1SeedBase();
    $f = d6e1BuildDispatchedPlanWithOrder('a11');
    Auth::set(['id' => $f['driverUserId'], 'tenant_id' => 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa', 'role' => 'DRIVER', 'driver_id' => $f['driverId']]);
    d6e1DeliverAndGetEventId($f['planId'], $f['orderId'], [
        'photoExceptionFlag' => true, 'photoExceptionReason' => 'Tenant A secret reason',
    ]);

    $tenantBAdmin = 'b0000000-0000-0000-0000-000000000011';
    Database::insert('users', ['id' => $tenantBAdmin, 'tenant_id' => 'bbbbbbbb-bbbb-bbbb-bbbb-bbbbbbbbbbbb', 'name' => 'Tenant B Admin', 'role' => 'SUPER_ADMIN', 'password_hash' => password_hash('x', PASSWORD_BCRYPT)]);
    Auth::set(['id' => $tenantBAdmin, 'tenant_id' => 'bbbbbbbb-bbbb-bbbb-bbbb-bbbbbbbbbbbb', 'role' => 'SUPER_ADMIN']);

    assertThrows(HttpException::class, function () use ($f): void {
        PodEvidenceService::adminEvidenceForOrder($f['planId'], $f['orderId']);
    }, 'cross-tenant admin read of exception data rejected');
});

// =========================================================================
// POD status model — structured exceptions combined with evidence
// =========================================================================

check('11. photo exception + signature EVIDENCE = COMPLETE', function (): void {
    d6e1SeedBase();
    $f = d6e1BuildDispatchedPlanWithOrder('b1');
    Auth::set(['id' => $f['driverUserId'], 'tenant_id' => 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa', 'role' => 'DRIVER', 'driver_id' => $f['driverId']]);
    $eventId = d6e1DeliverAndGetEventId($f['planId'], $f['orderId'], [
        'photoExceptionFlag' => true, 'photoExceptionReason' => 'Camera broken',
    ]);
    PodEvidenceService::finalize(
        PodEvidenceService::stage($f['planId'], $f['orderId'], $eventId, 'SIGNATURE', Uuid::v4(), d6e1SignaturePng())['evidenceId']
    );

    d6e3aSetAdmin();
    $detail = VehiclePlanService::detail($f['planId']);
    assertSame('COMPLETE', $detail['orders'][0]['podStatus'], 'photo exception + real signature = COMPLETE');
});

check('12. photo EVIDENCE + signature exception = COMPLETE', function (): void {
    d6e1SeedBase();
    $f = d6e1BuildDispatchedPlanWithOrder('b2');
    Auth::set(['id' => $f['driverUserId'], 'tenant_id' => 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa', 'role' => 'DRIVER', 'driver_id' => $f['driverId']]);
    $eventId = d6e1DeliverAndGetEventId($f['planId'], $f['orderId'], [
        'signatureExceptionFlag' => true, 'signatureExceptionReason' => 'No free hand',
    ]);
    PodEvidenceService::finalize(
        PodEvidenceService::stage($f['planId'], $f['orderId'], $eventId, 'DELIVERY_PHOTO', Uuid::v4(), d6e1Jpeg())['evidenceId']
    );

    d6e3aSetAdmin();
    $detail = VehiclePlanService::detail($f['planId']);
    assertSame('COMPLETE', $detail['orders'][0]['podStatus'], 'real photo + signature exception = COMPLETE');
});

check('13. both structured exceptions, zero evidence at all = COMPLETE', function (): void {
    d6e1SeedBase();
    $f = d6e1BuildDispatchedPlanWithOrder('b3');
    Auth::set(['id' => $f['driverUserId'], 'tenant_id' => 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa', 'role' => 'DRIVER', 'driver_id' => $f['driverId']]);
    d6e1DeliverAndGetEventId($f['planId'], $f['orderId'], [
        'photoExceptionFlag' => true, 'photoExceptionReason' => 'Camera broken',
        'signatureExceptionFlag' => true, 'signatureExceptionReason' => 'No signal',
    ]);

    d6e3aSetAdmin();
    $detail = VehiclePlanService::detail($f['planId']);
    assertSame('COMPLETE', $detail['orders'][0]['podStatus'], 'two declared exceptions, no evidence = COMPLETE');
});

check('14. only a photo exception declared (no signature anything) = PARTIAL', function (): void {
    d6e1SeedBase();
    $f = d6e1BuildDispatchedPlanWithOrder('b4');
    Auth::set(['id' => $f['driverUserId'], 'tenant_id' => 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa', 'role' => 'DRIVER', 'driver_id' => $f['driverId']]);
    d6e1DeliverAndGetEventId($f['planId'], $f['orderId'], [
        'photoExceptionFlag' => true, 'photoExceptionReason' => 'Camera broken',
    ]);

    d6e3aSetAdmin();
    $detail = VehiclePlanService::detail($f['planId']);
    assertSame('PARTIAL', $detail['orders'][0]['podStatus'], 'photo exception alone = PARTIAL');
});

check('15. only a signature exception declared (no photo anything) = PARTIAL', function (): void {
    d6e1SeedBase();
    $f = d6e1BuildDispatchedPlanWithOrder('b5');
    Auth::set(['id' => $f['driverUserId'], 'tenant_id' => 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa', 'role' => 'DRIVER', 'driver_id' => $f['driverId']]);
    d6e1DeliverAndGetEventId($f['planId'], $f['orderId'], [
        'signatureExceptionFlag' => true, 'signatureExceptionReason' => 'No free hand',
    ]);

    d6e3aSetAdmin();
    $detail = VehiclePlanService::detail($f['planId']);
    assertSame('PARTIAL', $detail['orders'][0]['podStatus'], 'signature exception alone = PARTIAL');
});

check('16. the admin evidence viewer payload surfaces the structured exception fields verbatim', function (): void {
    d6e1SeedBase();
    $f = d6e1BuildDispatchedPlanWithOrder('b6');
    Auth::set(['id' => $f['driverUserId'], 'tenant_id' => 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa', 'role' => 'DRIVER', 'driver_id' => $f['driverId']]);
    d6e1DeliverAndGetEventId($f['planId'], $f['orderId'], [
        'photoExceptionFlag' => true, 'photoExceptionReason' => 'Camera broken',
    ]);

    d6e3aSetAdmin();
    $result = PodEvidenceService::adminEvidenceForOrder($f['planId'], $f['orderId']);
    $event = $result['events'][0];
    assertSame(true, $event['photoExceptionFlag'], 'photoExceptionFlag surfaced as a real bool');
    assertSame('Camera broken', $event['photoExceptionReason'], 'reason surfaced verbatim');
    assertSame(false, $event['signatureExceptionFlag'], 'the untouched flag surfaces as false, not null, on a fresh row');
});

check('17. a legacy DELIVERED row (both flags NULL) is treated as neither requirement satisfied — never inferred as COMPLETE', function (): void {
    d6e1SeedBase();
    $f = d6e1BuildDispatchedPlanWithOrder('b7');
    Auth::set(['id' => $f['driverUserId'], 'tenant_id' => 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa', 'role' => 'DRIVER', 'driver_id' => $f['driverId']]);
    d6e1DeliverAndGetEventId($f['planId'], $f['orderId']);

    // Simulate a genuinely pre-6E3A row: force both structured columns
    // back to NULL, exactly what every real historical row already has.
    Database::run('UPDATE delivery_events SET photo_exception_flag = NULL, signature_exception_flag = NULL WHERE order_id = ?', [$f['orderId']]);

    d6e3aSetAdmin();
    $detail = VehiclePlanService::detail($f['planId']);
    assertSame('MISSING', $detail['orders'][0]['podStatus'], 'legacy NULL flags never satisfy a requirement');

    $result = PodEvidenceService::adminEvidenceForOrder($f['planId'], $f['orderId']);
    assertTrue($result['events'][0]['photoExceptionFlag'] === null, 'legacy row surfaces null, not false, to the Admin viewer');
});

echo "\n$pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
