<?php declare(strict_types=1);

/**
 * php -S entrypoint for the Godown / Dispatch Location (Phase 5E)
 * HTTP-level test harness. Route table is a hand copy of src/routes.php's
 * relevant entries (godowns + vehicle-plans + driver portal), mirroring
 * every prior Vehicle Planning test router's own shape and its 401-vs-403
 * distinction (checked directly against production's real
 * public_html/index.php this session, not assumed).
 */

require __DIR__ . '/test_godown_bootstrap.php';

use App\Core\Auth;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Router;
use App\Http\Controllers\DriverPortalController;
use App\Http\Controllers\GodownController;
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

$godowns = new GodownController();
$router->get('/godowns/options', [$godowns, 'options'], ['SUPER_ADMIN']);
$router->get('/godowns', [$godowns, 'index'], ['SUPER_ADMIN']);
$router->get('/godowns/{id}', [$godowns, 'show'], ['SUPER_ADMIN']);
$router->post('/godowns', [$godowns, 'store'], ['SUPER_ADMIN']);
$router->patch('/godowns/{id}', [$godowns, 'update'], ['SUPER_ADMIN']);
$router->delete('/godowns/{id}', [$godowns, 'destroy'], ['SUPER_ADMIN']);

$plans = new VehiclePlanController();
$router->get('/vehicle-plans/eligible-orders', [$plans, 'eligibleOrders'], ['SUPER_ADMIN']);
$router->get('/vehicle-plans', [$plans, 'index'], ['SUPER_ADMIN']);
$router->get('/vehicle-plans/{id}', [$plans, 'show'], ['SUPER_ADMIN']);
$router->post('/vehicle-plans', [$plans, 'store'], ['SUPER_ADMIN']);
$router->patch('/vehicle-plans/{id}', [$plans, 'update'], ['SUPER_ADMIN']);
$router->post('/vehicle-plans/{id}/orders', [$plans, 'addOrder'], ['SUPER_ADMIN']);
$router->delete('/vehicle-plans/{id}/orders/{orderId}', [$plans, 'removeOrder'], ['SUPER_ADMIN']);
$router->post('/vehicle-plans/{id}/plan', [$plans, 'plan'], ['SUPER_ADMIN']);
$router->post('/vehicle-plans/{id}/reopen', [$plans, 'reopen'], ['SUPER_ADMIN']);
$router->post('/vehicle-plans/{id}/cancel', [$plans, 'cancel'], ['SUPER_ADMIN']);
$router->post('/vehicle-plans/{id}/dispatch', [$plans, 'dispatch'], ['SUPER_ADMIN']);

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
