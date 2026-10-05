<?php declare(strict_types=1);

/**
 * php -S entrypoint for the Vehicle Planning Phase 7G3A credit-note
 * document endpoint's real-HTTP tests (auth, tenant isolation, headers,
 * filename) — DocumentController::stream() calls exit() after writing the
 * PDF body, so this cannot be exercised in-process the way
 * DocumentBuilder::creditNote() itself is (see test_document_credit_note.php's
 * own direct-call tests for that half). Same shape as
 * test_credit_note_race_router.php: role/tenant simulated via
 * X-Test-Role/X-Test-User/X-Test-Tenant headers, Auth::set() only when a
 * role header is actually present so an unauthenticated request is a real
 * unauthenticated request.
 */

require __DIR__ . '/test_vehicle_plan_release_bootstrap.php';
require_once __DIR__ . '/src/Domain/OrderFinancialPosition.php';
require_once __DIR__ . '/src/Domain/PaymentService.php'; // 2026-09-26: CreditNoteService::issue() refreshes the settlement status.
require_once __DIR__ . '/src/Domain/DeliveryCollectionService.php'; // P21b: PaymentService::create() reserves pending driver cheques.
require __DIR__ . '/src/Domain/CreditNoteService.php';
require_once __DIR__ . '/src/Domain/OrderFinancialPosition.php';
require __DIR__ . '/src/Domain/RefundService.php';
require_once __DIR__ . '/src/Support/CompanyLogo.php'; // Document history (2026-09-22) -- CreditNoteService::issue() now calls DocumentSellerSnapshot::captureAtIssue(), which needs this.
require_once __DIR__ . '/src/Domain/DocumentSellerSnapshot.php';
require __DIR__ . '/src/Domain/DocumentBuilder.php';
require __DIR__ . '/src/Http/Controllers/DocumentController.php';

use App\Core\Auth;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Router;
use App\Http\Controllers\DocumentController;

$role = $_SERVER['HTTP_X_TEST_ROLE'] ?? null;
if ($role !== null) {
    Auth::set([
        'id' => $_SERVER['HTTP_X_TEST_USER'] ?? 'test-user',
        'tenant_id' => $_SERVER['HTTP_X_TEST_TENANT'] ?? '',
        'role' => $role,
    ]);
}

$router = new Router();
$documents = new DocumentController();
$router->get('/orders/{id}/credit-notes/{creditNoteId}/document.pdf', [$documents, 'creditNote'], ['SUPER_ADMIN']);

$method = $_SERVER['REQUEST_METHOD'];
$path = rtrim((string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), '/') ?: '/';

try {
    $route = $router->match($method, $path);

    if ($route === null) {
        header('Content-Type: application/json; charset=utf-8');
        http_response_code(404);
        echo json_encode(['success' => false, 'error' => ['code' => 'NOT_FOUND', 'message' => 'No such route.']]);
        exit;
    }

    if (!in_array('*', $route['roles'], true)
        && (!Auth::check() || !in_array(Auth::role(), $route['roles'], true))) {
        header('Content-Type: application/json; charset=utf-8');
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => ['code' => 'FORBIDDEN', 'message' => 'Your role does not permit that.']]);
        exit;
    }

    ($route['handler'])(new Request(), $route['params']);
} catch (HttpException $e) {
    header('Content-Type: application/json; charset=utf-8');
    http_response_code($e->status);
    echo json_encode(['success' => false, 'error' => ['code' => $e->errorCode, 'message' => $e->getMessage(), 'details' => $e->details]]);
}
