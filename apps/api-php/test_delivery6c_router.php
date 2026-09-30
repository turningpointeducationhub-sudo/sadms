<?php declare(strict_types=1);

/**
 * php -S entrypoint for the Admin Delivery Progress (Phase 6C) HTTP-level
 * test harness. Route table is a hand copy of src/routes.php's relevant
 * vehicle-plans entries (list + detail, SUPER_ADMIN-only), plus the
 * existing read-only Driver Portal routes so role-isolation tests
 * (DRIVER denied Admin monitoring) can run against a real router rather
 * than being asserted only by source inspection.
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
$router->get('/vehicle-plans', [$plans, 'index'], ['SUPER_ADMIN']);
$router->get('/vehicle-plans/{id}', [$plans, 'show'], ['SUPER_ADMIN']);
$router->get('/vehicle-plans/{id}/delivery-events', [$plans, 'deliveryEvents'], ['SUPER_ADMIN']);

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
