<?php declare(strict_types=1);

/**
 * Router for test_submission_keys.php — registers the order and retailer write routes EXACTLY as src/routes.php does,
 * in front of the real, unmodified OrderController and RetailerController. Identity comes from X-Test-* headers
 * (role, user, tenant, sales-executive id, retailer id, driver id). DB port from SADMS_TEST_DB_PORT (default 3324).
 */

putenv('DB_HOST=127.0.0.1');
putenv('DB_PORT=' . (getenv('SADMS_TEST_DB_PORT') ?: '3324'));
putenv('DB_NAME=sadms_p29b_submission_test');
putenv('DB_USER=root');
putenv('DB_PASS=');
putenv('APP_ENV=testing');
putenv('JWT_SECRET=test-only-secret-not-used-in-production-32chars');
require __DIR__ . '/src/autoload.php';

use App\Core\Auth;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Router;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\RetailerController;

$role = $_SERVER['HTTP_X_TEST_ROLE'] ?? null;
if ($role !== null) {
    $user = ['id' => $_SERVER['HTTP_X_TEST_USER'] ?? 'test-user', 'tenant_id' => $_SERVER['HTTP_X_TEST_TENANT'] ?? '', 'role' => $role];
    foreach (['sales_executive_id' => 'HTTP_X_TEST_SE', 'retailer_id' => 'HTTP_X_TEST_RETAILER', 'driver_id' => 'HTTP_X_TEST_DRIVER'] as $k => $h) {
        if (isset($_SERVER[$h])) {
            $user[$k] = $_SERVER[$h];
        }
    }
    Auth::set($user);
}

$router = new Router();
$orders = new OrderController();
$retailers = new RetailerController();
$router->post('/orders', [$orders, 'store'], ['*']);                                              // = src/routes.php
$router->get('/retailers/options', [$retailers, 'options'], ['SUPER_ADMIN', 'SALES_EXECUTIVE']);  // = src/routes.php
$router->get('/retailers', [$retailers, 'index'], ['SUPER_ADMIN', 'SALES_EXECUTIVE']);            // = src/routes.php
$router->post('/retailers', [$retailers, 'store'], ['SUPER_ADMIN', 'SALES_EXECUTIVE']);           // = src/routes.php
$router->patch('/retailers/{id}', [$retailers, 'update'], ['SUPER_ADMIN', 'SALES_EXECUTIVE']);    // = src/routes.php

$method = $_SERVER['REQUEST_METHOD'];
$path = rtrim((string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), '/') ?: '/';
try {
    $route = $router->match($method, $path);
    if ($route === null) {
        http_response_code(404);
        echo json_encode(['success' => false, 'error' => ['code' => 'NOT_FOUND']]);
        exit;
    }
    if (!Auth::check()) {
        http_response_code(401);
        echo json_encode(['success' => false, 'error' => ['code' => 'UNAUTHENTICATED']]);
        exit;
    }
    if ($route['roles'] !== ['*'] && !in_array(Auth::role(), $route['roles'], true)) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => ['code' => 'FORBIDDEN']]);
        exit;
    }
    ($route['handler'])(new Request(), $route['params']);
} catch (HttpException $e) {
    http_response_code($e->status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => false, 'error' => ['code' => $e->errorCode, 'message' => $e->getMessage(), 'details' => $e->details]]);
} catch (\PDOException $e) {
    // Mirrors public_html/index.php: an unhandled duplicate key surfaces as 409 DUPLICATE_ENTRY.
    http_response_code(str_contains($e->getMessage(), '1062') ? 409 : 500);
    echo json_encode(['success' => false, 'error' => ['code' => str_contains($e->getMessage(), '1062') ? 'DUPLICATE_ENTRY' : 'DATABASE_ERROR',
        'message' => $e->getMessage()]]);
}
