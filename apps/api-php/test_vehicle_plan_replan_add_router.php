<?php declare(strict_types=1);

/**
 * php -S entrypoint for the Vehicle Planning Phase 7E3D HTTP-level test
 * harness (test_vehicle_plan_replan_add.php). Route table is a hand copy
 * of src/routes.php's relevant vehicle-plans entries (eligible-orders +
 * list), against the same DB test_vehicle_plan_release_bootstrap.php's own
 * chain already uses (sadms_delivery6a_test) -- so eligibleOrders() sees
 * exactly the same released/legacy/replan fixtures this suite's own PHP
 * process builds directly.
 */

require __DIR__ . '/test_vehicle_plan_release_bootstrap.php';

use App\Core\Auth;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Router;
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
$plans = new VehiclePlanController();
$router->get('/vehicle-plans/eligible-orders', [$plans, 'eligibleOrders'], ['SUPER_ADMIN']);
$router->get('/vehicle-plans', [$plans, 'index'], ['SUPER_ADMIN']);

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
