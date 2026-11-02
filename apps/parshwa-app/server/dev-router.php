<?php
// Router for PHP's built-in server, for local testing only:
//   php -S localhost:8080 -t public server/dev-router.php
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($path === '/api' || str_starts_with($path, '/api/')) {
    require __DIR__ . '/../public/api/index.php';
    return true;
}
return false; // let the built-in server serve the file
