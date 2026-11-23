<?php declare(strict_types=1);

/**
 * Router for test_shop_order_report.php — loads the REAL src/routes.php (so the role lists under test are the ones
 * that ship) in front of the real controllers, with the same match / 401 / 403 order as public_html/index.php.
 * Identity comes from X-Test-* headers instead of a JWT. LOCAL TEST ONLY.
 */

putenv('DB_HOST=127.0.0.1');
putenv('DB_PORT=' . (getenv('P29_DB_PORT') ?: '3306'));
putenv('DB_NAME=sadms_p29_shop_report_test');
putenv('DB_USER=root');
putenv('DB_PASS=');
putenv('APP_ENV=testing');
putenv('JWT_SECRET=test-only-secret-not-used-in-production-32chars');
require __DIR__ . '/src/autoload.php';

use App\Core\Auth;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Router;

$role = $_SERVER['HTTP_X_TEST_ROLE'] ?? null;
if ($role !== null) {
    $user = ['id' => $_SERVER['HTTP_X_TEST_USER'] ?? 'test-user', 'tenant_id' => $_SERVER['HTTP_X_TEST_TENANT'] ?? '', 'role' => $role];
    foreach (['sales_executive_id' => 'HTTP_X_TEST_SE', 'retailer_id' => 'HTTP_X_TEST_RETAILER'] as $k => $h) {
        if (isset($_SERVER[$h])) {
            $user[$k] = $_SERVER[$h];
        }
    }
    Auth::set($user);
}

$router = new Router();
require __DIR__ . '/src/routes.php';

$method = $_SERVER['REQUEST_METHOD'];
$path = rtrim((string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), '/') ?: '/';
try {
    $route = $router->match($method, $path);
    if ($route === null) {
        throw HttpException::notFound('Route');
    }
    if (!Auth::check()) {
        throw HttpException::unauthorized();
    }
    if ($route['roles'] !== ['*'] && !in_array(Auth::role(), $route['roles'], true)) {
        throw HttpException::forbidden('Your role does not permit that.');
    }
    ($route['handler'])(new Request(), $route['params']);
} catch (HttpException $e) {
    http_response_code($e->status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => false, 'error' => ['code' => $e->errorCode, 'message' => $e->getMessage(), 'details' => $e->details]]);
}
