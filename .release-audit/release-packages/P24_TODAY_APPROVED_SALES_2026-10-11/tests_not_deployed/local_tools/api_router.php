<?php declare(strict_types=1);
// P24 local-only router: the real front controller (public_html/index.php + src/routes.php) against the isolated
// synthetic database sadms_p24 in the sadms-p24-db container (MariaDB 11.8, UTC, READ-COMMITTED) on 127.0.0.1:3324.
// SADMS_API_DIR selects which backend tree answers: the production baseline or the P24 candidate.
putenv('APP_ENV=testing'); putenv('DB_HOST=127.0.0.1'); putenv('DB_PORT=3324'); putenv('DB_NAME=' . (getenv('P24_DB') ?: 'sadms_p24'));
putenv('DB_USER=root'); putenv('DB_PASS=');
putenv('JWT_SECRET=test-only-secret-p24-today-approved-sales-0000');
putenv('CORS_ORIGIN=http://127.0.0.1:5340,http://127.0.0.1:5341');
require getenv('SADMS_API_DIR') . '/public_html/index.php';
