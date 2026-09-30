<?php declare(strict_types=1);

/**
 * php -S entrypoint for scripts/render_document_history_samples.php. A permanent, separate physical file
 * (not dynamically generated) -- see test_document_history_dispatch_worker.php's own docblock for why: a
 * nested heredoc/nowdoc string written via file_put_contents() to build a worker script on the fly proved
 * fragile (quote-escaping), so this codebase's established convention is a real, standalone file instead.
 */

putenv('DB_HOST=' . (getenv('DB_HOST') ?: '127.0.0.1'));
putenv('DB_PORT=' . (getenv('DB_PORT') ?: '3306'));
putenv('DB_NAME=sadms_document_history_test');
putenv('DB_USER=root');
putenv('DB_PASS=');
putenv('APP_ENV=testing');
putenv('JWT_SECRET=test-only-secret-not-used-in-production-32chars');

require __DIR__ . '/../src/autoload.php';
require_once __DIR__ . '/../src/Support/Capabilities.php';
require __DIR__ . '/../src/Domain/DocumentSellerSnapshot.php';

use App\Core\Auth;
use App\Core\Config;
use App\Core\Request;
use App\Core\Router;
use App\Http\Controllers\DocumentController;

Config::load('/nonexistent.env');
Auth::set(['id' => 'a0000000-0000-0000-0000-00000000dh02', 'tenant_id' => 'a0000000-0000-0000-0000-00000000dh01', 'role' => 'SUPER_ADMIN']);

$router = new Router();
$documents = new DocumentController();
$router->get('/documents/orders/{id}/invoice.pdf', [$documents, 'invoice'], ['*']);
$router->get('/orders/{id}/credit-notes/{creditNoteId}/document.pdf', [$documents, 'creditNote'], ['SUPER_ADMIN']);

$path = rtrim((string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), '/') ?: '/';
$route = $router->match($_SERVER['REQUEST_METHOD'], $path);
if ($route === null) {
    http_response_code(404);
    exit;
}
($route['handler'])(new Request(), $route['params']);
