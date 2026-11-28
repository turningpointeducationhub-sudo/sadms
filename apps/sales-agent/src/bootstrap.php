<?php

declare(strict_types=1);

/*
 * Entry point shared by public/*.php and bin/*.php. The app root (this folder's parent) holds
 * vendor/, .env, prompts/, knowledge/ and storage/ and should sit outside the web root; only
 * public/ is served. If you move public/ elsewhere, set SALES_AGENT_ROOT to the app root.
 */

$appRoot = getenv('SALES_AGENT_ROOT') ?: ($_SERVER['SALES_AGENT_ROOT'] ?? dirname(__DIR__));
$autoload = $appRoot . '/vendor/autoload.php';
if (!is_file($autoload)) {
    http_response_code(500);
    exit("Run `composer install` in {$appRoot} first (see README).\n");
}
require $autoload;

return \SalesAgent\App::boot($appRoot);
