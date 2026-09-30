<?php declare(strict_types=1);

/**
 * php -S entrypoint for the Vehicle Planning Phase 6E3B (POD Discoverability
 * in Orders) HTTP-level test harness. Route table is a hand copy of the
 * relevant src/routes.php entries: the Orders list/detail (role-open,
 * internally scoped) and the new order-level pod-evidence route
 * (SUPER_ADMIN-only), plus the existing evidence view route so a full
 * viewer round-trip can be exercised against a real router.
 */

require __DIR__ . '/test_delivery6e1_bootstrap.php';
require_once __DIR__ . '/src/Domain/OrderFinancialPosition.php'; // 2026-09-26: OrderController's balance uses the shared collectible rule.
require __DIR__ . '/src/Http/Controllers/OrderController.php';

use App\Core\Auth;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Router;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\PodEvidenceController;

$role = $_SERVER['HTTP_X_TEST_ROLE'] ?? null;
if ($role !== null) {
    $user = [
        'id' => $_SERVER['HTTP_X_TEST_USER'] ?? 'test-user',
        'tenant_id' => $_SERVER['HTTP_X_TEST_TENANT'] ?? '',
        'role' => $role,
    ];
    if (isset($_SERVER['HTTP_X_TEST_DRIVER_ID'])) {
        $user['driver_id'] = $_SERVER['HTTP_X_TEST_DRIVER_ID'];
    }
    // P18 (2026-09-29): a retailer identity, so "non-Admin reader" checks use a role that may read orders.
    if (isset($_SERVER['HTTP_X_TEST_RETAILER_ID'])) {
        $user['retailer_id'] = $_SERVER['HTTP_X_TEST_RETAILER_ID'];
    }
    Auth::set($user);
}

$router = new Router();

$orders = new OrderController();
$router->get('/orders', [$orders, 'index'], ['*']);
$router->get('/orders/{id}', [$orders, 'show'], ['*']);

$podEvidence = new PodEvidenceController();
$router->get('/orders/{orderId}/pod-evidence', [$podEvidence, 'adminEvidenceForOrder'], ['SUPER_ADMIN']);
$router->get('/evidence/{evidenceId}/view', [$podEvidence, 'view'], ['SUPER_ADMIN', 'DRIVER']);

$method = $_SERVER['REQUEST_METHOD'];
$path = rtrim((string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), '/') ?: '/';

try {
    $route = $router->match($method, $path);

    if ($route === null) {
        http_response_code(404);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false, 'error' => ['code' => 'NOT_FOUND', 'message' => 'No such route.']]);
        exit;
    }

    if ($route['roles'] !== [] && !in_array('*', $route['roles'], true)) {
        if (!Auth::check()) {
            http_response_code(401);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['success' => false, 'error' => ['code' => 'UNAUTHORIZED', 'message' => 'Your session has expired. Please sign in again.']]);
            exit;
        }
        if (!in_array(Auth::role(), $route['roles'], true)) {
            http_response_code(403);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['success' => false, 'error' => ['code' => 'FORBIDDEN', 'message' => 'Your role does not permit that.']]);
            exit;
        }
    }

    ($route['handler'])(new Request(), $route['params']);
} catch (HttpException $e) {
    http_response_code($e->status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => false, 'error' => ['code' => $e->errorCode, 'message' => $e->getMessage(), 'details' => $e->details]]);
}
