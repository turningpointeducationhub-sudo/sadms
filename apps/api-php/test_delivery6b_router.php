<?php declare(strict_types=1);

/**
 * php -S entrypoint for the Driver Delivery Actions (Phase 6B) HTTP-level
 * test harness. Route table is a hand copy of src/routes.php's relevant
 * entries (vehicle-plans + driver portal, including the four new
 * delivery-action POST routes), mirroring every prior Vehicle Planning
 * test router's own shape and its 401-vs-403 distinction (checked
 * directly against production's real public_html/index.php earlier this
 * session, not assumed). Reuses test_delivery6a_bootstrap.php verbatim —
 * same scratch DB, same seed helpers, same schema (delivery_events
 * already present from Phase 6A).
 */

require __DIR__ . '/test_delivery6a_bootstrap.php';

use App\Core\Auth;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Router;
use App\Http\Controllers\DriverPortalController;
use App\Http\Controllers\VehiclePlanController;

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

$plans = new VehiclePlanController();
$router->get('/vehicle-plans/{id}', [$plans, 'show'], ['SUPER_ADMIN']);

$driverPortal = new DriverPortalController();
$router->get('/driver/vehicle-plans', [$driverPortal, 'index'], ['DRIVER']);
$router->get('/driver/vehicle-plans/{id}', [$driverPortal, 'show'], ['DRIVER']);
$router->post('/driver/vehicle-plans/{id}/stops/{stopId}/arrived', [$driverPortal, 'arrived'], ['DRIVER']);
$router->post('/driver/vehicle-plans/{id}/orders/{orderId}/delivered', [$driverPortal, 'delivered'], ['DRIVER']);
$router->post('/driver/vehicle-plans/{id}/orders/{orderId}/failed', [$driverPortal, 'failed'], ['DRIVER']);
$router->post('/driver/vehicle-plans/{id}/orders/{orderId}/skipped', [$driverPortal, 'skipped'], ['DRIVER']);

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
