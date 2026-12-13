<?php declare(strict_types=1);

/**
 * php -S entrypoint for the Tally sync's real-HTTP tests. Loads the REAL src/routes.php, so the role lists under test
 * are the ones production would register. User identity comes from X-Test-* headers in place of a JWT (the role check is
 * the same rule public_html/index.php applies). The agent routes declare no roles and authenticate their own token,
 * exactly as in production.
 */

require __DIR__ . '/test_tally_sync_bootstrap.php';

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
