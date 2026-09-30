<?php declare(strict_types=1);

/**
 * php -S entrypoint for the Driver Portal (Phase 5D) HTTP-level test
 * harness. Route table is a hand copy of src/routes.php's driver-portal
 * entries, mirroring test_vehicle_plan_stops_router.php's own shape.
 */

require __DIR__ . '/test_driver_portal_bootstrap.php';

use App\Core\Auth;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Router;
use App\Http\Controllers\DriverPortalController;

$role = $_SERVER['HTTP_X_TEST_ROLE'] ?? null;
if ($role !== null) {
    $user = [
        'id' => $_SERVER['HTTP_X_TEST_USER'] ?? 'test-user',
        'tenant_id' => $_SERVER['HTTP_X_TEST_TENANT'] ?? '',
        'role' => $role,
    ];
    // Simulates the real per-request Auth::set() rebuild (front controller
    // / login / refresh) resolving driver_id server-side — never taken
    // from a client-supplied header/body field for the actual identity
    // used by DriverPortalService itself (that always reads
    // Auth::driverId()), only used here to seed the test harness's own
    // simulated session the same way a real request would arrive already
    // resolved.
    if (isset($_SERVER['HTTP_X_TEST_DRIVER_ID'])) {
        $user['driver_id'] = $_SERVER['HTTP_X_TEST_DRIVER_ID'];
    }
    Auth::set($user);
}

$router = new Router();

$driverPortal = new DriverPortalController();
$router->get('/driver/vehicle-plans', [$driverPortal, 'index'], ['DRIVER']);
$router->get('/driver/vehicle-plans/{id}', [$driverPortal, 'show'], ['DRIVER']);

$method = $_SERVER['REQUEST_METHOD'];
$path = rtrim((string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), '/') ?: '/';

header('Content-Type: application/json; charset=utf-8');

try {
    $route = $router->match($method, $path);

    if ($route === null) {
        http_response_code(404);
        echo json_encode(['success' => false, 'error' => ['code' => 'NOT_FOUND', 'message' => 'No such route.']]);
        exit;
    }

    // Mirrors production's real public_html/index.php distinction exactly
    // (checked directly against that file this session): no/invalid
    // session is 401 UNAUTHORIZED, an authenticated-but-wrong role is 403
    // FORBIDDEN — two different failure modes, not one collapsed check.
    if ($route['roles'] !== [] && !in_array('*', $route['roles'], true)) {
        if (!Auth::check()) {
            http_response_code(401);
            echo json_encode(['success' => false, 'error' => ['code' => 'UNAUTHORIZED', 'message' => 'Your session has expired. Please sign in again.']]);
            exit;
        }
        if (!in_array(Auth::role(), $route['roles'], true)) {
            http_response_code(403);
            echo json_encode(['success' => false, 'error' => ['code' => 'FORBIDDEN', 'message' => 'Your role does not permit that.']]);
            exit;
        }
    }

    ($route['handler'])(new Request(), $route['params']);
} catch (HttpException $e) {
    http_response_code($e->status);
    echo json_encode(['success' => false, 'error' => ['code' => $e->errorCode, 'message' => $e->getMessage(), 'details' => $e->details]]);
}
