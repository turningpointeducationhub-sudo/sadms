<?php declare(strict_types=1);

/**
 * Router for test_dashboard_today_approved.php and test_dashboard_month_boundaries.php — registers the order write
 * routes and the two dashboard reads EXACTLY as src/routes.php does, in front of the real, unmodified OrderController
 * and DashboardController. Identity comes from X-Test-* headers (role, user, tenant, sales-executive id, retailer id),
 * as in test_order_create_role_gate_router.php. X-Test-Now (an ISO instant) pins DashboardController's clock through
 * reflection, so IST midnights at month ends can be rehearsed; X-Test-Db selects the throwaway database.
 */

putenv('DB_HOST=127.0.0.1');
putenv('DB_PORT=3306');
putenv('DB_NAME=' . (in_array($_SERVER['HTTP_X_TEST_DB'] ?? '', ['sadms_dashboard_month_test'], true) ? $_SERVER['HTTP_X_TEST_DB'] : 'sadms_dashboard_today_test'));
putenv('DB_USER=root');
putenv('DB_PASS=');
putenv('APP_ENV=testing');
putenv('JWT_SECRET=test-only-secret-not-used-in-production-32chars');
require __DIR__ . '/src/autoload.php';

use App\Core\Auth;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Router;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\OrderController;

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
if (isset($_SERVER['HTTP_X_TEST_NOW'])) {
    (new \ReflectionProperty(DashboardController::class, 'now'))->setValue(null, new \DateTimeImmutable($_SERVER['HTTP_X_TEST_NOW']));
}

$router = new Router();
$orders = new OrderController();
$dashboard = new DashboardController();
$router->post('/orders', [$orders, 'store'], ['*']);                                          // = src/routes.php
$router->get('/orders/{id}', [$orders, 'show'], ['SUPER_ADMIN', 'SALES_EXECUTIVE', 'RETAILER']);   // = src/routes.php ($orderReaders)
$router->post('/orders/{id}/status', [$orders, 'transition'], ['*']);                         // = src/routes.php
$router->get('/dashboard/summary', [$dashboard, 'summary'], ['SUPER_ADMIN', 'SALES_EXECUTIVE']); // = src/routes.php
$router->get('/dashboard/sales-trend', [$dashboard, 'salesTrend'], ['SUPER_ADMIN', 'SALES_EXECUTIVE']); // = src/routes.php
$router->get('/dashboard/top-performers', [$dashboard, 'topPerformers'], ['SUPER_ADMIN', 'SALES_EXECUTIVE']); // = src/routes.php
$router->get('/dashboard/my-orders', [$dashboard, 'myOrders'], ['RETAILER']);                     // = src/routes.php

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
    echo json_encode(['success' => false, 'error' => ['code' => $e->errorCode, 'message' => $e->getMessage()]]);
}
