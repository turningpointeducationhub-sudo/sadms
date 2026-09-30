<?php declare(strict_types=1);

/**
 * php -S entrypoint for the Driver Master / assignment / auth (Phase 5A)
 * HTTP-level test harness. Route table is a hand copy of src/routes.php's
 * relevant entries (auth + vehicle-plans + drivers).
 */

require __DIR__ . '/test_driver_bootstrap.php';

use App\Core\Auth;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Router;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\DriverController;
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

$auth = new AuthController();
$router->post('/auth/login', [$auth, 'login']);
$router->post('/auth/refresh', [$auth, 'refresh']);
$router->post('/auth/logout', [$auth, 'logout']);
$router->get('/auth/me', [$auth, 'me'], ['*']);
$router->post('/auth/change-password', [$auth, 'changePassword'], ['*']);

$plans = new VehiclePlanController();
$router->get('/vehicle-plans/eligible-orders', [$plans, 'eligibleOrders'], ['SUPER_ADMIN']);
$router->get('/vehicle-plans', [$plans, 'index'], ['SUPER_ADMIN']);
$router->get('/vehicle-plans/{id}', [$plans, 'show'], ['SUPER_ADMIN']);
$router->post('/vehicle-plans', [$plans, 'store'], ['SUPER_ADMIN']);
$router->patch('/vehicle-plans/{id}', [$plans, 'update'], ['SUPER_ADMIN']);
$router->post('/vehicle-plans/{id}/orders', [$plans, 'addOrder'], ['SUPER_ADMIN']);
$router->delete('/vehicle-plans/{id}/orders/{orderId}', [$plans, 'removeOrder'], ['SUPER_ADMIN']);
$router->patch('/vehicle-plans/{id}/sequence', [$plans, 'resequence'], ['SUPER_ADMIN']);
$router->post('/vehicle-plans/{id}/plan', [$plans, 'plan'], ['SUPER_ADMIN']);
$router->post('/vehicle-plans/{id}/reopen', [$plans, 'reopen'], ['SUPER_ADMIN']);
$router->post('/vehicle-plans/{id}/cancel', [$plans, 'cancel'], ['SUPER_ADMIN']);
$router->post('/vehicle-plans/{id}/dispatch', [$plans, 'dispatch'], ['SUPER_ADMIN']);

$drivers = new DriverController();
$router->get('/drivers/options', [$drivers, 'options'], ['SUPER_ADMIN']);
$router->get('/drivers', [$drivers, 'index'], ['SUPER_ADMIN']);
$router->get('/drivers/{id}', [$drivers, 'show'], ['SUPER_ADMIN']);
$router->post('/drivers', [$drivers, 'store'], ['SUPER_ADMIN']);
$router->patch('/drivers/{id}', [$drivers, 'update'], ['SUPER_ADMIN']);
$router->post('/drivers/{id}/reset-password', [$drivers, 'resetPassword'], ['SUPER_ADMIN']);
$router->delete('/drivers/{id}', [$drivers, 'destroy'], ['SUPER_ADMIN']);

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

    if ($route['roles'] !== [] && !in_array('*', $route['roles'], true)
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
