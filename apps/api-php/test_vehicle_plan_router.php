<?php declare(strict_types=1);

/**
 * php -S entrypoint for the Vehicle Plan HTTP-level test harness — same
 * reasoning as test_vehicle_router.php: every VehiclePlanController method
 * ends in Response::json()/created()/noContent(), all of which exit(), so a
 * success path can only be observed from a real HTTP response.
 *
 * The route table is a deliberate hand copy of the vehicle-plan entries in
 * src/routes.php (same paths, methods, roles) — now twelve, including
 * Vehicle Planning Phase 7E3B's release-for-replan action.
 */

require __DIR__ . '/test_vehicle_plan_bootstrap.php';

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
$router->get('/vehicle-plans/{id}', [$plans, 'show'], ['SUPER_ADMIN']);
$router->post('/vehicle-plans', [$plans, 'store'], ['SUPER_ADMIN']);
$router->patch('/vehicle-plans/{id}', [$plans, 'update'], ['SUPER_ADMIN']);
$router->post('/vehicle-plans/{id}/orders', [$plans, 'addOrder'], ['SUPER_ADMIN']);
$router->delete('/vehicle-plans/{id}/orders/{orderId}', [$plans, 'removeOrder'], ['SUPER_ADMIN']);
$router->post('/vehicle-plans/{id}/orders/{orderId}/release-for-replan', [$plans, 'releaseForReplan'], ['SUPER_ADMIN']);
$router->patch('/vehicle-plans/{id}/sequence', [$plans, 'resequence'], ['SUPER_ADMIN']);
$router->post('/vehicle-plans/{id}/plan', [$plans, 'plan'], ['SUPER_ADMIN']);
$router->post('/vehicle-plans/{id}/reopen', [$plans, 'reopen'], ['SUPER_ADMIN']);
$router->post('/vehicle-plans/{id}/cancel', [$plans, 'cancel'], ['SUPER_ADMIN']);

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
