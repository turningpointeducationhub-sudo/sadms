<?php declare(strict_types=1);

/**
 * php -S entrypoint for the Vehicle Planning Phase 7F2 MANDATORY real-HTTP
 * concurrency race between a return-confirmation request
 * (POST /orders/{id}/delivery-reconciliation/returns) and a vehicle-plan-
 * dispatch request (POST /vehicle-plans/{id}/dispatch) on the SAME order.
 *
 * test_vehicle_plan_release_bootstrap.php's own chain already loads
 * VehiclePlanController (via test_delivery6a_bootstrap.php at its base), so
 * this file only needs to additionally load the three 7F2-specific files
 * and register both routes as a hand copy of src/routes.php's own two
 * entries.
 */

require __DIR__ . '/test_vehicle_plan_release_bootstrap.php';
require __DIR__ . '/src/Domain/Stock.php';
require __DIR__ . '/src/Domain/DeliveryReturnService.php';
require __DIR__ . '/src/Http/Controllers/DeliveryReturnController.php';

use App\Core\Auth;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Router;
use App\Http\Controllers\DeliveryReturnController;
use App\Http\Controllers\VehiclePlanController;

$role = $_SERVER['HTTP_X_TEST_ROLE'] ?? null;
if ($role !== null) {
    Auth::set([
        'id' => $_SERVER['HTTP_X_TEST_USER'] ?? 'test-user',
        'tenant_id' => $_SERVER['HTTP_X_TEST_TENANT'] ?? '',
        'role' => $role,
    ]);
}

$router = new Router();
$returns = new DeliveryReturnController();
$plans = new VehiclePlanController();
$router->post('/orders/{id}/delivery-reconciliation/returns', [$returns, 'receiveReturn'], ['SUPER_ADMIN']);
$router->post('/vehicle-plans/{id}/dispatch', [$plans, 'dispatch'], ['SUPER_ADMIN']);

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

    if (!in_array('*', $route['roles'], true)
        && (!Auth::check() || !in_array(Auth::role(), $route['roles'], true))) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => ['code' => 'FORBIDDEN', 'message' => 'Your role does not permit that.']]);
        exit;
    }

    ($route['handler'])(new Request(), $route['params']);
} catch (HttpException $e) {
    http_response_code($e->status);
    echo json_encode(['success' => false, 'error' => ['code' => $e->errorCode, 'message' => $e->getMessage(), 'details' => $e->details]]);
}
