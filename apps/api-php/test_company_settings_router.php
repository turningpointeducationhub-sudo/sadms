<?php declare(strict_types=1);

/** php -S entrypoint for test_company_settings.php: the real CompanyController behind a 401/403-aware route table. */

require __DIR__ . '/test_company_bootstrap.php';

use App\Core\Auth;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Router;
use App\Http\Controllers\CompanyController;

$role = $_SERVER['HTTP_X_TEST_ROLE'] ?? null;
if ($role !== null) {
    Auth::set(['id' => $_SERVER['HTTP_X_TEST_USER'] ?? CO_ADMIN_A, 'tenant_id' => $_SERVER['HTTP_X_TEST_TENANT'] ?? '', 'role' => $role]);
}

$router = new Router();
$company = new CompanyController();
$router->get('/company', [$company, 'show'], ['SUPER_ADMIN']);
$router->patch('/company', [$company, 'update'], ['SUPER_ADMIN']);

$method = $_SERVER['REQUEST_METHOD'];
$path = rtrim((string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), '/') ?: '/';
header('Content-Type: application/json; charset=utf-8');

try {
    $route = $router->match($method, $path);
    if ($route === null) {
        http_response_code(404);
        echo json_encode(['success' => false, 'error' => ['code' => 'NOT_FOUND']]);
        exit;
    }
    if (!Auth::check()) {
        http_response_code(401);
        echo json_encode(['success' => false, 'error' => ['code' => 'UNAUTHORIZED']]);
        exit;
    }
    if (!in_array(Auth::role(), $route['roles'], true)) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => ['code' => 'FORBIDDEN']]);
        exit;
    }
    ($route['handler'])(new Request(), $route['params']);
} catch (HttpException $e) {
    http_response_code($e->status);
    echo json_encode(['success' => false, 'error' => ['code' => $e->errorCode, 'message' => $e->getMessage(), 'details' => $e->details]]);
}
