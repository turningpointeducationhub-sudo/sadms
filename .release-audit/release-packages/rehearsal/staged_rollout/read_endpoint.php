<?php declare(strict_types=1);
// Runs ONE real GET handler from a chosen tree's routes.php against a chosen DB, read-only DB session, stub auth (same pattern as production's index.php).
// env: SRC_ROOT DB_NAME ; argv: METHOD PATH QUERYSTRING ROLE USERID   -> prints JSON body to stdout
putenv('DB_HOST=sadms-mariadb-rehearsal'); putenv('DB_PORT=3306'); putenv('DB_NAME=' . getenv('DB_NAME')); putenv('DB_USER=root'); putenv('DB_PASS=');
putenv('APP_ENV=testing'); putenv('JWT_SECRET=rehearsal-only-secret-32-characters-long');
$root = getenv('SRC_ROOT'); require $root . '/src/autoload.php';
use App\Core\{Auth, Config, Database, Request, Router};
Config::load('/nonexistent.env'); Database::connection()->exec('SET SESSION TRANSACTION READ ONLY');
[$_, $method, $path, $qs, $role, $userId] = array_pad($argv, 6, '');
parse_str($qs === 'x=1' ? '' : $qs, $_GET); $request = new Request(); $router = new Router(); require $root . '/src/routes.php';
$route = $router->match($method, $path); if ($route === null) { echo json_encode(['__error' => 'NO ROUTE']); exit; }
$user = Database::selectOne('SELECT u.*, se.id AS sales_executive_id, r.id AS retailer_id, d.id AS driver_id FROM users u LEFT JOIN sales_executives se ON se.user_id=u.id AND se.deleted_at IS NULL LEFT JOIN retailers r ON r.user_id=u.id AND r.deleted_at IS NULL LEFT JOIN drivers d ON d.user_id=u.id AND d.deleted_at IS NULL WHERE u.id = :i', ['i' => $userId]);
Auth::set($user); ob_start();
register_shutdown_function(function () { $raw = ob_get_clean(); echo $raw; });
try { ($route['handler'])($request, $route['params']); } catch (\Throwable $e) { ob_end_clean(); echo json_encode(['__exception' => get_class($e) . ': ' . $e->getMessage()]); }
