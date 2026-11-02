<?php
// API entry point. The server code ("parshwa-server" folder) must sit OUTSIDE the public web folder.
// It is looked for in these places, first match wins:
//   1. the PTC_SERVER_DIR environment variable
//   2. next to this website's folder          e.g. domains/yourshop.com/parshwa-server
//   3. one level higher (site in a subfolder)  e.g. for a subdomain inside public_html
//   4. ../../server                            the layout in the source repository
define('PTC_PUBLIC_DIR', dirname(__DIR__));
$candidates = array_filter([
    getenv('PTC_SERVER_DIR') ?: null,
    dirname(__DIR__, 2) . '/parshwa-server',
    dirname(__DIR__, 3) . '/parshwa-server',
    dirname(__DIR__, 2) . '/server',
]);
$serverDir = null;
foreach ($candidates as $dir) {
    if (is_file($dir . '/bootstrap.php')) {
        $serverDir = $dir;
        break;
    }
}
if ($serverDir === null) {
    http_response_code(500);
    header('Content-Type: application/json');
    echo json_encode(['error' => ['code' => 'not_installed', 'message' => 'Server folder "parshwa-server" not found. See INSTALL.txt.']]);
    exit;
}
require $serverDir . '/bootstrap.php';

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$pos = strpos($path, '/api/');
$route = $pos === false ? '/' : substr($path, $pos + 4);
handle_api($_SERVER['REQUEST_METHOD'] ?? 'GET', $route);
