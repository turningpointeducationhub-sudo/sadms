<?php

declare(strict_types=1);

use SalesAgent\Http\Responder;

$appRoot = getenv('SALES_AGENT_ROOT') ?: ($_SERVER['SALES_AGENT_ROOT'] ?? dirname(__DIR__));
/** @var \SalesAgent\App $app */
$app = require $appRoot . '/src/bootstrap.php';

// Shared hosting (LiteSpeed/FastCGI) may hide PHP_AUTH_*; .htaccess passes the header through.
$user = $_SERVER['PHP_AUTH_USER'] ?? null;
$password = $_SERVER['PHP_AUTH_PW'] ?? null;
$header = (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
if ($user === null && str_starts_with($header, 'Basic ')) {
    $decoded = base64_decode(substr($header, 6), true);
    if (is_string($decoded) && str_contains($decoded, ':')) {
        [$user, $password] = explode(':', $decoded, 2);
    }
}

Responder::send($app->admin->handle([
    'query' => $_GET,
    'user' => is_string($user) ? $user : null,
    'password' => is_string($password) ? $password : null,
    'ip' => Responder::clientIp($app->config->clientIpHeader),
]));
