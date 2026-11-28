<?php

declare(strict_types=1);

use SalesAgent\Http\Responder;

set_time_limit(120);

try {
    /** @var \SalesAgent\App $app */
    $app = require __DIR__ . '/../src/bootstrap.php';
} catch (\Throwable $e) {
    error_log('SADMS sales agent failed to start: ' . $e->getMessage());
    Responder::send(['status' => 503, 'headers' => ['Content-Type' => 'application/json; charset=utf-8'], 'body' => '{"ok":false,"error":"The assistant is not available right now. Please contact us directly."}']);
    exit;
}

Responder::send($app->chat->handle([
    'method' => (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'),
    'origin' => isset($_SERVER['HTTP_ORIGIN']) ? (string) $_SERVER['HTTP_ORIGIN'] : null,
    'ip' => Responder::clientIp($app->config->clientIpHeader),
    'body' => (string) file_get_contents('php://input', false, null, 0, \SalesAgent\Http\ChatController::MAX_BODY_BYTES + 1),
]));
