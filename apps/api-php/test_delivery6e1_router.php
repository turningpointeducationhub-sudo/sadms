<?php declare(strict_types=1);

/**
 * php -S entrypoint for the Proof of Delivery (Vehicle Planning Phase 6E1)
 * HTTP-level test harness. Route table is a hand copy of the relevant
 * src/routes.php entries — the Driver delivered action (to obtain a real
 * eventId over real HTTP) plus the four new Phase 6E1 routes. Mirrors
 * test_delivery6d_router.php's own shape exactly.
 */

require __DIR__ . '/test_delivery6e1_bootstrap.php';
// Vehicle Planning Phase 7C — DriverPortalService::presentQuantityAwareOutcome()
// references this class; this router runs as its own separate `php -S`
// worker process, so it needs its own explicit require exactly like every
// controller below, never inheriting whatever the parent test process
// itself happened to require.
// DeliveryItemProgressService.php is already required by test_delivery6a_bootstrap.php (Vehicle Planning Phase 7E2C) -- requiring it again here would fatal with "Cannot redeclare class".

use App\Core\Auth;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Router;
use App\Http\Controllers\DriverPortalController;
use App\Http\Controllers\PodEvidenceController;

$role = $_SERVER['HTTP_X_TEST_ROLE'] ?? null;
if ($role !== null) {
    $user = [
        'id' => $_SERVER['HTTP_X_TEST_USER'] ?? 'test-user',
        'tenant_id' => $_SERVER['HTTP_X_TEST_TENANT'] ?? '',
        'role' => $role,
    ];
    if (isset($_SERVER['HTTP_X_TEST_DRIVER_ID'])) {
        $user['driver_id'] = $_SERVER['HTTP_X_TEST_DRIVER_ID'];
    }
    Auth::set($user);
}

$router = new Router();

$driverPortal = new DriverPortalController();
$router->post('/driver/vehicle-plans/{id}/orders/{orderId}/delivered', [$driverPortal, 'delivered'], ['DRIVER']);

$podEvidence = new PodEvidenceController();
$router->post('/driver/vehicle-plans/{id}/orders/{orderId}/evidence', [$podEvidence, 'stage'], ['DRIVER']);
$router->post('/driver/evidence/{evidenceId}/finalize', [$podEvidence, 'finalize'], ['DRIVER']);
$router->get('/driver/vehicle-plans/{id}/orders/{orderId}/delivered-event', [$podEvidence, 'resolveDeliveredEvent'], ['DRIVER']);
$router->get('/evidence/{evidenceId}/view', [$podEvidence, 'view'], ['SUPER_ADMIN', 'DRIVER']);

$method = $_SERVER['REQUEST_METHOD'];
$path = rtrim((string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), '/') ?: '/';

try {
    $route = $router->match($method, $path);

    if ($route === null) {
        http_response_code(404);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false, 'error' => ['code' => 'NOT_FOUND', 'message' => 'No such route.']]);
        exit;
    }

    if ($route['roles'] !== [] && !in_array('*', $route['roles'], true)) {
        if (!Auth::check()) {
            http_response_code(401);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['success' => false, 'error' => ['code' => 'UNAUTHORIZED', 'message' => 'Your session has expired. Please sign in again.']]);
            exit;
        }
        if (!in_array(Auth::role(), $route['roles'], true)) {
            http_response_code(403);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['success' => false, 'error' => ['code' => 'FORBIDDEN', 'message' => 'Your role does not permit that.']]);
            exit;
        }
    }

    // view() streams its own headers/body and exits — every other handler
    // returns JSON via Response::json(), which also sets its own
    // Content-Type. Neither path needs one set here first.
    ($route['handler'])(new Request(), $route['params']);
} catch (HttpException $e) {
    http_response_code($e->status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => false, 'error' => ['code' => $e->errorCode, 'message' => $e->getMessage(), 'details' => $e->details]]);
}
