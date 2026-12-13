<?php

declare(strict_types=1);

/*
 * WhatsApp Cloud API webhook. In Meta's app dashboard set the callback URL to
 * https://<your-domain>/whatsapp.php, the verify token to WHATSAPP_VERIFY_TOKEN, and subscribe to "messages".
 */

$appRoot = getenv('SALES_AGENT_ROOT') ?: ($_SERVER['SALES_AGENT_ROOT'] ?? dirname(__DIR__));
/** @var \SalesAgent\App $app */
$app = require $appRoot . '/src/bootstrap.php';

if (!$app->config->whatsappEnabled()) {
    http_response_code(404);
    exit;
}

$handler = $app->whatsapp;

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
    [$status, $body] = $handler->verify($_GET);
    http_response_code($status);
    header('Content-Type: text/plain; charset=utf-8');
    echo $body;
    exit;
}

$raw = (string) file_get_contents('php://input', false, null, 0, 1_000_000);
$parsed = $handler->parse($raw, isset($_SERVER['HTTP_X_HUB_SIGNATURE_256']) ? (string) $_SERVER['HTTP_X_HUB_SIGNATURE_256'] : null);
if (!$parsed['ok']) {
    http_response_code(401);
    exit;
}

// Answer Meta at once (it retries slow webhooks), then keep working on the reply.
http_response_code(200);
header('Content-Type: text/plain; charset=utf-8');
echo 'EVENT_RECEIVED';
ignore_user_abort(true);
set_time_limit(180);
if (function_exists('fastcgi_finish_request')) {
    fastcgi_finish_request();
} elseif (function_exists('litespeed_finish_request')) {
    litespeed_finish_request();
} else {
    flush();
}

foreach ($parsed['messages'] as $message) {
    try {
        $handler->process($message);
    } catch (\Throwable $e) {
        error_log('SADMS WhatsApp processing failed: ' . $e->getMessage());
    }
}
