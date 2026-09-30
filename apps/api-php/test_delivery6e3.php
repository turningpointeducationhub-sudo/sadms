<?php declare(strict_types=1);

/**
 * Vehicle Planning Phase 6E3 — Admin POD Review & Evidence Management test
 * harness.
 *
 * Reuses test_delivery6e1_bootstrap.php wholesale (same isolated throwaway
 * local MySQL database, same fixtures) — this phase adds zero new tables
 * and zero new columns, only new read-only PodEvidenceService methods and
 * one new read-only field on VehiclePlanService::detail()'s existing
 * response, so there is nothing for a fourth bootstrap/schema to set up.
 *
 * Run: php test_delivery6e3.php
 */

require __DIR__ . '/test_delivery6e1_bootstrap.php';

use App\Core\Auth;
use App\Core\Database;
use App\Core\HttpException;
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

function d6e3SetAdmin(string $tenant = 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa'): void
{
    Auth::set(['id' => 'a0000000-0000-0000-0000-000000000001', 'tenant_id' => $tenant, 'role' => 'SUPER_ADMIN']);
}

/**
 * Delivers with a photo AND signature attached — the one fixture shape
 * that should classify COMPLETE.
 *
 * @return array{planId:string,orderId:string,driverId:string,driverUserId:string,eventId:string}
 */
function d6e3DeliverWithFullEvidence(string $suffix): array
{
    $f = d6e1BuildDispatchedPlanWithOrder($suffix);
    Auth::set(['id' => $f['driverUserId'], 'tenant_id' => 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa', 'role' => 'DRIVER', 'driver_id' => $f['driverId']]);
    $eventId = d6e1DeliverAndGetEventId($f['planId'], $f['orderId'], ['recipientName' => 'Reception Desk']);

    $photo = PodEvidenceService::finalize(
        PodEvidenceService::stage($f['planId'], $f['orderId'], $eventId, 'DELIVERY_PHOTO', Uuid::v4(), d6e1Jpeg())['evidenceId']
    );
    $signature = PodEvidenceService::finalize(
        PodEvidenceService::stage($f['planId'], $f['orderId'], $eventId, 'SIGNATURE', Uuid::v4(), d6e1SignaturePng())['evidenceId']
    );

    return $f + ['eventId' => $eventId, 'photoEvidenceId' => $photo['evidenceId'], 'signatureEvidenceId' => $signature['evidenceId']];
}

// =========================================================================
// podStatus derivation — all four states
// =========================================================================

check('1. NOT_APPLICABLE when the order has never been delivered', function (): void {
    d6e1SeedBase();
    $f = d6e1BuildDispatchedPlanWithOrder('s1');

    d6e3SetAdmin();
    $detail = VehiclePlanService::detail($f['planId']);
    assertSame('NOT_APPLICABLE', $detail['orders'][0]['podStatus'], 'podStatus for an un-delivered order');
});

check('2. MISSING for a DELIVERED order with zero evidence attached', function (): void {
    d6e1SeedBase();
    $f = d6e1BuildDispatchedPlanWithOrder('s2');
    Auth::set(['id' => $f['driverUserId'], 'tenant_id' => 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa', 'role' => 'DRIVER', 'driver_id' => $f['driverId']]);
    d6e1DeliverAndGetEventId($f['planId'], $f['orderId']);

    d6e3SetAdmin();
    $detail = VehiclePlanService::detail($f['planId']);
    assertSame('MISSING', $detail['orders'][0]['podStatus'], 'podStatus with no evidence at all');
});

check('3. PARTIAL for a DELIVERED order with only a photo, no signature', function (): void {
    d6e1SeedBase();
    $f = d6e1BuildDispatchedPlanWithOrder('s3');
    Auth::set(['id' => $f['driverUserId'], 'tenant_id' => 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa', 'role' => 'DRIVER', 'driver_id' => $f['driverId']]);
    $eventId = d6e1DeliverAndGetEventId($f['planId'], $f['orderId']);
    PodEvidenceService::finalize(
        PodEvidenceService::stage($f['planId'], $f['orderId'], $eventId, 'DELIVERY_PHOTO', Uuid::v4(), d6e1Jpeg())['evidenceId']
    );

    d6e3SetAdmin();
    $detail = VehiclePlanService::detail($f['planId']);
    assertSame('PARTIAL', $detail['orders'][0]['podStatus'], 'podStatus with only a photo');
});

check('3b. PARTIAL for a DELIVERED order with only a signature, no photo', function (): void {
    d6e1SeedBase();
    $f = d6e1BuildDispatchedPlanWithOrder('s3b');
    Auth::set(['id' => $f['driverUserId'], 'tenant_id' => 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa', 'role' => 'DRIVER', 'driver_id' => $f['driverId']]);
    $eventId = d6e1DeliverAndGetEventId($f['planId'], $f['orderId']);
    PodEvidenceService::finalize(
        PodEvidenceService::stage($f['planId'], $f['orderId'], $eventId, 'SIGNATURE', Uuid::v4(), d6e1SignaturePng())['evidenceId']
    );

    d6e3SetAdmin();
    $detail = VehiclePlanService::detail($f['planId']);
    assertSame('PARTIAL', $detail['orders'][0]['podStatus'], 'podStatus with only a signature');
});

check('4. COMPLETE for a DELIVERED order with both photo and signature attached', function (): void {
    d6e1SeedBase();
    $f = d6e3DeliverWithFullEvidence('s4');

    d6e3SetAdmin();
    $detail = VehiclePlanService::detail($f['planId']);
    assertSame('COMPLETE', $detail['orders'][0]['podStatus'], 'podStatus with both photo and signature');
});

check('5. a STAGED-but-not-yet-ATTACHED photo does not count toward COMPLETE/PARTIAL', function (): void {
    d6e1SeedBase();
    $f = d6e1BuildDispatchedPlanWithOrder('s5');
    Auth::set(['id' => $f['driverUserId'], 'tenant_id' => 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa', 'role' => 'DRIVER', 'driver_id' => $f['driverId']]);
    $eventId = d6e1DeliverAndGetEventId($f['planId'], $f['orderId']);
    // Staged only — finalize() deliberately never called.
    PodEvidenceService::stage($f['planId'], $f['orderId'], $eventId, 'DELIVERY_PHOTO', Uuid::v4(), d6e1Jpeg());

    d6e3SetAdmin();
    $detail = VehiclePlanService::detail($f['planId']);
    assertSame('MISSING', $detail['orders'][0]['podStatus'], 'a STAGED-only row must not count as attached evidence');
});

// =========================================================================
// Admin metadata endpoint — access control
// =========================================================================

check('6. Admin same-tenant access returns the full evidence list and context', function (): void {
    d6e1SeedBase();
    $f = d6e3DeliverWithFullEvidence('a1');

    d6e3SetAdmin();
    $result = PodEvidenceService::adminEvidenceForOrder($f['planId'], $f['orderId']);

    assertSame($f['orderId'], $result['orderId'], 'orderId');
    assertSame('DELIVERED', $result['orderStatus'], 'orderStatus');
    assertSame('COMPLETE', $result['podStatus'], 'podStatus');
    assertSame(2, count($result['evidence']), 'both evidence rows returned');
    assertSame('Reception Desk', $result['events'][0]['recipientName'], 'recipient name surfaced from the DELIVERED event');
});

check('7. cross-tenant denial — an Admin in a different tenant cannot read this order\'s evidence', function (): void {
    d6e1SeedBase();
    $f = d6e3DeliverWithFullEvidence('a2');

    $tenantBAdmin = 'b0000000-0000-0000-0000-000000000002';
    Database::insert('users', ['id' => $tenantBAdmin, 'tenant_id' => 'bbbbbbbb-bbbb-bbbb-bbbb-bbbbbbbbbbbb', 'name' => 'Tenant B Admin', 'role' => 'SUPER_ADMIN', 'password_hash' => password_hash('x', PASSWORD_BCRYPT)]);
    Auth::set(['id' => $tenantBAdmin, 'tenant_id' => 'bbbbbbbb-bbbb-bbbb-bbbb-bbbbbbbbbbbb', 'role' => 'SUPER_ADMIN']);

    assertThrows(HttpException::class, function () use ($f): void {
        PodEvidenceService::adminEvidenceForOrder($f['planId'], $f['orderId']);
    }, 'cross-tenant admin metadata read rejected');
});

check('8. a Driver cannot use the Admin metadata endpoint, even for their own delivery', function (): void {
    d6e1SeedBase();
    $f = d6e3DeliverWithFullEvidence('a3');

    Auth::set(['id' => $f['driverUserId'], 'tenant_id' => 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa', 'role' => 'DRIVER', 'driver_id' => $f['driverId']]);

    assertThrows(HttpException::class, function () use ($f): void {
        PodEvidenceService::adminEvidenceForOrder($f['planId'], $f['orderId']);
    }, 'driver rejected from admin metadata endpoint');
});

check('9. order/plan mismatch — an order that exists but does not belong to this plan is rejected', function (): void {
    d6e1SeedBase();
    $f1 = d6e3DeliverWithFullEvidence('a4');
    $f2 = d6e1BuildDispatchedPlanWithOrder('a5');

    d6e3SetAdmin();
    assertThrows(HttpException::class, function () use ($f1, $f2): void {
        // f2's order id against f1's plan id — real order, wrong plan.
        PodEvidenceService::adminEvidenceForOrder($f1['planId'], $f2['orderId']);
    }, 'order/plan mismatch rejected');
});

check('10. deleted evidence is excluded from both the evidence list and podStatus', function (): void {
    d6e1SeedBase();
    $f = d6e3DeliverWithFullEvidence('a6');

    // Soft-delete the signature directly (no delete endpoint exists in this
    // phase or any prior one — this simulates a future/manual correction,
    // exercising exactly the deleted_at IS NULL filter every read here uses).
    Database::update('pod_evidence', ['deleted_at' => date('Y-m-d H:i:s')], 'id = :id', ['id' => $f['signatureEvidenceId']]);

    d6e3SetAdmin();
    $result = PodEvidenceService::adminEvidenceForOrder($f['planId'], $f['orderId']);
    assertSame(1, count($result['evidence']), 'only the still-active photo is returned');
    assertSame('DELIVERY_PHOTO', $result['evidence'][0]['evidenceType'], 'the remaining row is the photo, not the deleted signature');
    assertSame('PARTIAL', $result['podStatus'], 'podStatus recomputes without the deleted signature');

    $detail = VehiclePlanService::detail($f['planId']);
    assertSame('PARTIAL', $detail['orders'][0]['podStatus'], 'plan detail agrees with the metadata endpoint');
});

check('11. private fields are never present in the admin evidence metadata response', function (): void {
    d6e1SeedBase();
    $f = d6e3DeliverWithFullEvidence('a7');

    d6e3SetAdmin();
    $result = PodEvidenceService::adminEvidenceForOrder($f['planId'], $f['orderId']);

    $forbidden = ['storageKey', 'storage_key', 'sha256', 'uploadToken', 'upload_token',
        'requestFingerprint', 'request_fingerprint', 'uploadedByUserId', 'uploaded_by_user_id'];
    foreach ($result['evidence'] as $item) {
        foreach ($forbidden as $key) {
            assertTrue(!array_key_exists($key, $item), "evidence item must not contain $key");
        }
        assertTrue(!str_contains((string) $item['viewUrl'], '/storage/'), 'viewUrl must never be a filesystem path');
    }
});

check('12. completed-plan read access — Admin can still review existing POD evidence after the plan is COMPLETED', function (): void {
    d6e1SeedBase();
    $f = d6e3DeliverWithFullEvidence('a8');

    d6e3SetAdmin();
    VehiclePlanService::complete($f['planId'], true, 'closing out the day');
    $statusAfter = Database::scalar('SELECT status FROM vehicle_plans WHERE id = :id', ['id' => $f['planId']]);
    assertSame('COMPLETED', $statusAfter, 'plan is genuinely completed');

    $result = PodEvidenceService::adminEvidenceForOrder($f['planId'], $f['orderId']);
    assertSame('COMPLETE', $result['podStatus'], 'evidence remains fully readable after completion');
    assertSame(2, count($result['evidence']), 'both evidence rows still readable after completion');

    $detail = VehiclePlanService::detail($f['planId']);
    assertSame('COMPLETE', $detail['orders'][0]['podStatus'], 'plan detail also still shows it after completion');
});

check('13. a nonexistent plan id is rejected, not silently empty', function (): void {
    d6e1SeedBase();
    d6e3SetAdmin();

    assertThrows(HttpException::class, function (): void {
        PodEvidenceService::adminEvidenceForOrder(Uuid::v4(), Uuid::v4());
    }, 'nonexistent plan rejected');
});

echo "\n$pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
