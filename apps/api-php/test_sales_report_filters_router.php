<?php declare(strict_types=1);

/**
 * Router for test_sales_report_filters.php (P34) — registers the Sales Report routes EXACTLY as src/routes.php does,
 * in front of the real, unmodified controllers (including the old /reports/sales for the parity checks). Identity comes
 * from X-Test-* headers as in the P32 router; X-Test-Now pins SalesReportService's clock through reflection. The session
 * runs with ONLY_FULL_GROUP_BY added, so every query is also proven under the strictest grouping mode.
 */

putenv('DB_HOST=' . (getenv('P34_DB_HOST') ?: '127.0.0.1'));
putenv('DB_PORT=' . (getenv('P34_DB_PORT') ?: '3325'));
putenv('DB_NAME=' . (getenv('P34_DB_NAME') ?: 'sadms_p34_sales_report_test'));
putenv('DB_USER=root');
putenv('DB_PASS=');
putenv('APP_ENV=testing');
putenv('JWT_SECRET=test-only-secret-not-used-in-production-32chars');
require __DIR__ . '/src/autoload.php';

use App\Core\Auth;
use App\Core\Database;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Router;
use App\Domain\SalesReportService;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\SalesReportController;

Database::run("SET SESSION sql_mode = CONCAT(@@sql_mode, ',ONLY_FULL_GROUP_BY')");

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
    (new \ReflectionProperty(SalesReportService::class, 'now'))->setValue(null, new \DateTimeImmutable($_SERVER['HTTP_X_TEST_NOW']));
}

$router = new Router();
$orderReaders = ['SUPER_ADMIN', 'SALES_EXECUTIVE', 'RETAILER'];
$reports = new ReportController();
$router->get('/reports/sales', [$reports, 'sales'], $orderReaders);                                          // = src/routes.php
$salesReport = new SalesReportController();
$router->get('/reports/sales-report', [$salesReport, 'report'], ['SUPER_ADMIN', 'SALES_EXECUTIVE']);          // = src/routes.php
$router->get('/reports/sales-report/options', [$salesReport, 'options'], ['SUPER_ADMIN', 'SALES_EXECUTIVE']); // = src/routes.php
$router->get('/reports/sales-report/export.csv', [$salesReport, 'exportCsv'], ['SUPER_ADMIN', 'SALES_EXECUTIVE']);   // = src/routes.php
$router->get('/reports/sales-report/export.xlsx', [$salesReport, 'exportXlsx'], ['SUPER_ADMIN', 'SALES_EXECUTIVE']); // = src/routes.php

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
    echo json_encode(['success' => false, 'error' => ['code' => $e->errorCode, 'message' => $e->getMessage(), 'details' => $e->details ?? null]]);
}
