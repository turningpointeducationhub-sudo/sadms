<?php declare(strict_types=1);

/**
 * Shared bootstrap for the Proof of Delivery (Vehicle Planning Phase 6E1)
 * test harness. Same real-DB, real-code approach as every prior Vehicle
 * Planning test harness — reuses test_delivery6a_bootstrap.php's schema,
 * fixtures, and Driver/Admin helpers wholesale (same isolated throwaway
 * local MySQL database, sadms_delivery6a_test) rather than standing up a
 * fourth copy of the same tenant/user/vehicle/product/retailer/order
 * scaffolding this table now also depends on via its own order_id/
 * tenant_id/uploaded_by_user_id FKs.
 */

require __DIR__ . '/test_delivery6a_bootstrap.php';
require __DIR__ . '/src/Support/ImageType.php';
require __DIR__ . '/src/Support/PodImageProcessor.php';
// PodEvidenceService.php itself now comes transitively from
// test_delivery6a_bootstrap.php (Vehicle Planning Phase 6E3 — VehiclePlanService
// depends on it directly) — requiring it again here would redeclare the class.
require __DIR__ . '/src/Http/Controllers/PodEvidenceController.php';

use App\Core\Database;
use App\Domain\DriverPortalService;
use App\Support\Uuid;

/**
 * d6aSeedBase()'s own DELETE list does not know about pod_evidence (a
 * table it predates), and pod_evidence.delivery_event_id is a plain
 * RESTRICT FK into delivery_events — exactly like every other FK this
 * phase's own migration deliberately chose — so clearing delivery_events
 * first would fail with a real, correct integrity-constraint violation.
 * pod_evidence is cleared FIRST here for exactly that reason.
 */
function d6e1SeedBase(): void
{
    Database::run('DELETE FROM `pod_evidence`');
    d6aSeedBase();
}

/** A minimal, valid JPEG of the given pixel size. */
function d6e1Jpeg(int $width = 200, int $height = 150, int $quality = 85): string
{
    $image = imagecreatetruecolor($width, $height);
    imagefill($image, 0, 0, imagecolorallocate($image, 40, 160, 40));
    ob_start();
    imagejpeg($image, null, $quality);

    return (string) ob_get_clean();
}

/** A minimal, valid PNG — stands in for a signature-canvas export. */
function d6e1SignaturePng(int $width = 600, int $height = 300): string
{
    $image = imagecreatetruecolor($width, $height);
    $white = imagecolorallocate($image, 255, 255, 255);
    imagefill($image, 0, 0, $white);
    imageline($image, 10, 10, $width - 10, $height - 10, imagecolorallocate($image, 0, 0, 0));
    ob_start();
    imagepng($image, null, 6);

    return (string) ob_get_clean();
}

/**
 * Delivers the given order through the REAL, unmodified DriverPortalService
 * write path (never a direct delivery_events insert for this one specific
 * case — the whole point of these fixtures is exercising the real
 * eventId-exposure code this phase added), returning the exact eventId.
 */
function d6e1DeliverAndGetEventId(string $planId, string $orderId, array $payload = []): string
{
    $result = DriverPortalService::deliverOrder($planId, $orderId, Uuid::v4(), $payload);

    if ($result['eventId'] === null) {
        throw new \RuntimeException('d6e1DeliverAndGetEventId: deliverOrder() returned no eventId — was the order already DELIVERED?');
    }

    return (string) $result['eventId'];
}

/** Fails the order via the REAL, unmodified DriverPortalService write path, returning the exact eventId. */
function d6e1FailAndGetEventId(string $planId, string $orderId, string $reason = 'CUSTOMER_UNAVAILABLE'): string
{
    $result = DriverPortalService::failOrder($planId, $orderId, Uuid::v4(), $reason, null);

    if ($result['eventId'] === null) {
        throw new \RuntimeException('d6e1FailAndGetEventId: failOrder() returned no eventId.');
    }

    return (string) $result['eventId'];
}

/**
 * Builds a fully DISPATCHED plan with one PACKED-then-dispatched order,
 * ready for a delivery action — the one additional precondition every
 * Phase 6E1 scenario needs beyond what d6aBuildAssignedPlan() itself
 * requires (that helper's own default order fixture is APPROVED, one
 * status short of PACKED, which VehiclePlanService::dispatchPlan() itself
 * requires — confirmed directly against that method, not assumed).
 *
 * @return array{planId:string,orderId:string,driverId:string,driverUserId:string}
 */
function d6e1BuildDispatchedPlanWithOrder(string $suffix = '01'): array
{
    $driverUserId = 'e1000000-0000-0000-0000-0000000d' . $suffix;
    $driverId = 'e1100000-0000-0000-0000-0000000d' . $suffix;
    d6aSeedDriverUser($driverUserId);
    d6aSeedDriver($driverId, $driverUserId);

    $retailerId = 'e1200000-0000-0000-0000-0000000r' . $suffix;
    $addressId = 'e1300000-0000-0000-0000-0000000a' . $suffix;
    d6aSeedRetailer($retailerId);
    d6aSeedAddress($addressId, $retailerId);

    $orderId = 'e1400000-0000-0000-0000-0000000o' . $suffix;
    d6aSeedOrder($orderId, $retailerId, $addressId, ['status' => 'PACKED']);

    $planId = 'e1500000-0000-0000-0000-0000000p' . $suffix;
    d6aBuildAssignedPlan($planId, $driverId, [$orderId], 'DISPATCHED');

    return ['planId' => $planId, 'orderId' => $orderId, 'driverId' => $driverId, 'driverUserId' => $driverUserId];
}
