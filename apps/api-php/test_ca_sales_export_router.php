<?php declare(strict_types=1);

/**
 * php -S entrypoint for the CA sales export's real-HTTP access tests. Unlike the older router stubs this loads
 * the REAL src/routes.php, so the role list under test is the one production would register. Identity comes
 * from X-Test-* headers in place of a JWT; the role check is the same rule public_html/index.php applies.
 */

require __DIR__ . '/test_ca_sales_export_bootstrap.php';

use App\Core\Auth;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Router;

$request = new Request();
$router = new Router();
require __DIR__ . '/src/routes.php';

try {
    $route = $router->match($request->method(), $request->path());
    if ($route === null) {
        throw HttpException::notFound('Route');
    }
    if ($route['roles'] !== []) {
        $role = $_SERVER['HTTP_X_TEST_ROLE'] ?? null;
        if ($role === null) {
            throw HttpException::unauthorized();
        }
        Auth::set(['id' => $_SERVER['HTTP_X_TEST_USER'] ?? 'test-user', 'tenant_id' => $_SERVER['HTTP_X_TEST_TENANT'] ?? '', 'role' => $role]);
        if (!in_array('*', $route['roles'], true) && !in_array($role, $route['roles'], true)) {
            throw HttpException::forbidden('Your role does not permit that.');
        }
    }
    ($route['handler'])($request, $route['params']);
} catch (HttpException $e) {
    Response::error($e->errorCode, $e->getMessage(), $e->status, $e->details);
}
