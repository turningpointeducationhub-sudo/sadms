<?php declare(strict_types=1);

/**
 * php -S entrypoint for the Vehicle Master HTTP-level test harness.
 *
 * VehicleController's every method ends in Response::json()/created()/
 * noContent(), which all exit() — so a success path can only be observed
 * from a REAL HTTP response, not an in-process call (confirmed this session:
 * PHP's CLI SAPI never populates php://input regardless of piped stdin, so
 * store()/update()'s $request->all() would always see an empty body without
 * a real server). Failure paths that throw an HttpException BEFORE reaching
 * Response::*() (validation, uniqueness, not-found) are still tested
 * in-process in test_vehicle_controller.php, matching test_payment_service.
 * php's own documented split — this file exists only for the success paths.
 *
 * Auth is simulated with test-only headers (X-Test-Role / X-Test-Tenant /
 * X-Test-User) standing in for the real JWT middleware, which is production's
 * front-controller concern and not part of this app's own src/ tree.
 *
 * The route table below is a deliberate hand copy of the six vehicle entries
 * in src/routes.php (same paths, methods and roles) — kept intentionally
 * small rather than loading the real routes.php, which would require every
 * unrelated controller in this API to construct cleanly for a test that only
 * concerns vehicles.
 */

require __DIR__ . '/test_vehicle_bootstrap.php';

use App\Core\Auth;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Router;
use App\Http\Controllers\VehicleController;

$role = $_SERVER['HTTP_X_TEST_ROLE'] ?? null;
if ($role !== null) {
    Auth::set([
        'id' => $_SERVER['HTTP_X_TEST_USER'] ?? 'test-user',
        'tenant_id' => $_SERVER['HTTP_X_TEST_TENANT'] ?? '',
        'role' => $role,
    ]);
}

$router = new Router();
$vehicles = new VehicleController();
$router->get('/vehicles/options', [$vehicles, 'options'], ['SUPER_ADMIN']);
$router->get('/vehicles', [$vehicles, 'index'], ['SUPER_ADMIN']);
$router->get('/vehicles/{id}', [$vehicles, 'show'], ['SUPER_ADMIN']);
$router->post('/vehicles', [$vehicles, 'store'], ['SUPER_ADMIN']);
$router->patch('/vehicles/{id}', [$vehicles, 'update'], ['SUPER_ADMIN']);
$router->delete('/vehicles/{id}', [$vehicles, 'destroy'], ['SUPER_ADMIN']);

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

    // The same check production's public_html/index.php performs before
    // dispatch — reproduced here because that file lives outside this app's
    // src/ tree and this test intentionally exercises only this app's code.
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
