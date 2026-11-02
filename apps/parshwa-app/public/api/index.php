<?php
// API entry point. The server code lives outside the public web folder:
// by default in a folder called "server" next to this site's folder (see README "Put it online").
$serverDir = getenv('PTC_SERVER_DIR') ?: dirname(__DIR__, 2) . '/server';
require $serverDir . '/bootstrap.php';

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$pos = strpos($path, '/api/');
$route = $pos === false ? '/' : substr($path, $pos + 4);
handle_api($_SERVER['REQUEST_METHOD'] ?? 'GET', $route);
