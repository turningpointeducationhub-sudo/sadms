<?php declare(strict_types=1);
/**
 * Router for test_handover_safeguards.php: the REAL front controller (public_html/index.php → src/routes.php, JWT
 * verification, role gate) with test-only configuration supplied through the environment. Config::get() falls back
 * to getenv() when no .env file is readable, which is the case in the repository.
 */
putenv('APP_ENV=testing');
putenv('DB_HOST=127.0.0.1');
putenv('DB_PORT=3306');
putenv('DB_NAME=sadms_handover_safeguards_test');
putenv('DB_USER=root');
putenv('DB_PASS=');
putenv('JWT_SECRET=test-only-secret-handover-safeguards-000000');

require __DIR__ . '/public_html/index.php';
