<?php
declare(strict_types=1);

$configFile = getenv('PTC_CONFIG') ?: __DIR__ . '/config.php';
if (!is_file($configFile)) {
    http_response_code(500);
    header('Content-Type: application/json');
    echo json_encode(['error' => ['code' => 'not_configured', 'message' => 'Server is not set up: in the parshwa-server folder, copy config.example.php to config.php and fill it in.']]);
    exit;
}
$GLOBALS['PTC_CONFIG'] = require $configFile;
// Photos: by default saved in <website folder>/uploads/products and served from <site address>/uploads/products.
if (empty($GLOBALS['PTC_CONFIG']['uploads_dir']) && defined('PTC_PUBLIC_DIR')) {
    $GLOBALS['PTC_CONFIG']['uploads_dir'] = PTC_PUBLIC_DIR . '/uploads/products';
}
if (empty($GLOBALS['PTC_CONFIG']['uploads_url'])) {
    $base = PHP_SAPI === 'cli' ? '' : rtrim(str_replace('\\', '/', dirname(dirname($_SERVER['SCRIPT_NAME'] ?? '/api/index.php'))), '/');
    $GLOBALS['PTC_CONFIG']['uploads_url'] = $base . '/uploads/products';
}
date_default_timezone_set($GLOBALS['PTC_CONFIG']['timezone'] ?? 'Asia/Kolkata');
mb_internal_encoding('UTF-8');

require __DIR__ . '/src/core.php';
require __DIR__ . '/src/schema.php';
require __DIR__ . '/src/store.php';
require __DIR__ . '/src/auth.php';
require __DIR__ . '/src/orders.php';
require __DIR__ . '/src/admin_ops.php';
require __DIR__ . '/src/phase2.php';
require __DIR__ . '/src/sadms.php';
require __DIR__ . '/src/phase3.php';
require __DIR__ . '/src/phase4.php';
require __DIR__ . '/src/phase5.php';
require __DIR__ . '/src/phase6.php';
require __DIR__ . '/src/routes.php';

/** Handles one API request. $path is the part after /api, e.g. "/orders/12". */
function handle_api(string $method, string $path): void
{
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    if (cors_headers() && $method === 'OPTIONS') {
        http_response_code(204);
        return;
    }
    $path = '/' . trim($path, '/');
    try {
        $allowed = [];
        foreach (routes() as [$m, $pattern, $handler]) {
            $regex = '#^' . str_replace('\{id\}', '(\d{1,10})', preg_quote($pattern, '#')) . '$#';
            if (!preg_match($regex, $path, $mm)) {
                continue;
            }
            if ($m !== $method) {
                $allowed[] = $m;
                continue;
            }
            $args = array_map('intval', array_slice($mm, 1));
            $result = $handler(...$args);
            echo json_encode(['data' => $result], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            return;
        }
        if ($allowed) {
            fail(405, 'method_not_allowed', 'Method not allowed.');
        }
        fail(404, 'not_found', 'No such API endpoint.');
    } catch (ApiError $e) {
        http_response_code($e->status);
        $err = ['code' => $e->errCode, 'message' => $e->getMessage()];
        if ($e->details) {
            $err['details'] = $e->details;
        }
        echo json_encode(['error' => $err], JSON_UNESCAPED_UNICODE);
    } catch (Throwable $e) {
        error_log('[parshwa-api] ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
        http_response_code(500);
        echo json_encode(['error' => ['code' => 'server_error', 'message' => 'Something went wrong. Please try again.']]);
    }
}
