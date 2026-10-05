<?php declare(strict_types=1);

/**
 * php -S entrypoint for the 2026-09-25 refund register's real-HTTP tests:
 * role/tenant enforcement and concurrent-recording races. Mirrors
 * test_credit_note_race_router.php exactly, for the refund routes.
 */

require __DIR__ . '/test_vehicle_plan_release_bootstrap.php';
require __DIR__ . '/src/Domain/CreditNoteService.php';
require_once __DIR__ . '/src/Support/CompanyLogo.php';
require_once __DIR__ . '/src/Domain/DocumentSellerSnapshot.php';
require_once __DIR__ . '/src/Domain/OrderFinancialPosition.php';
require __DIR__ . '/src/Domain/RefundService.php';
require __DIR__ . '/src/Http/Controllers/RefundController.php';
require __DIR__ . '/src/Http/Controllers/CreditNoteController.php';
require_once __DIR__ . '/src/Domain/PaymentService.php';
require_once __DIR__ . '/src/Domain/DeliveryCollectionService.php'; // P21b: PaymentService::create() reserves pending driver cheques.
require_once __DIR__ . '/src/Http/Controllers/PaymentController.php';
// 2026-09-26 payment-status consistency: the real Orders list/detail and Payment Summary, so one HTTP test can
// read the same order through every status reader.
require_once __DIR__ . '/src/Core/ListQuery.php';
require_once __DIR__ . '/src/Domain/OrderFilter.php';
require_once __DIR__ . '/src/Domain/PodEvidenceService.php';
require_once __DIR__ . '/src/Http/Controllers/OrderController.php';
require_once __DIR__ . '/src/Http/Controllers/PaymentReportController.php';

use App\Core\Auth;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Router;
use App\Http\Controllers\CreditNoteController;
use App\Http\Controllers\PaymentController;
use App\Http\Controllers\RefundController;

$role = $_SERVER['HTTP_X_TEST_ROLE'] ?? null;
if ($role !== null) {
    Auth::set([
        'id' => $_SERVER['HTTP_X_TEST_USER'] ?? 'test-user',
        'tenant_id' => $_SERVER['HTTP_X_TEST_TENANT'] ?? '',
        'role' => $role,
    ]);
}

$router = new Router();
$refunds = new RefundController();
$creditNotes = new CreditNoteController();
$router->post('/orders/{id}/refunds', [$refunds, 'record'], ['SUPER_ADMIN']);
$router->post('/orders/{id}/refunds/{refundId}/correct', [$refunds, 'correct'], ['SUPER_ADMIN']);
$router->get('/orders/{id}/credit-notes', [$creditNotes, 'eligibility'], ['SUPER_ADMIN']);
$payments = new PaymentController();
$router->post('/orders/{orderId}/payments', [$payments, 'store'], ['SUPER_ADMIN', 'SALES_EXECUTIVE']);
$router->get('/orders/{orderId}/payments', [$payments, 'forOrder'], ['*']);
$orders = new \App\Http\Controllers\OrderController();
$router->get('/orders', [$orders, 'index'], ['*']);
$router->get('/orders/{id}', [$orders, 'show'], ['*']);
$router->get('/reports/payment-summary', [new \App\Http\Controllers\PaymentReportController(), 'summary'], ['SUPER_ADMIN', 'SALES_EXECUTIVE']);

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
