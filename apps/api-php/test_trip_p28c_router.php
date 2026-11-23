<?php declare(strict_types=1);
// P28c test router — real index.php + routes.php against the synthetic test database only.
putenv('APP_ENV=testing');
putenv('DB_HOST=127.0.0.1');
putenv('DB_PORT=' . (getenv('TEST_DB_PORT') ?: '3306'));
putenv('DB_NAME=sadms_p28c_trip_test');
putenv('DB_USER=root');
putenv('DB_PASS=');
putenv('JWT_SECRET=test-only-secret-p28c-trip-actions-0000000000');

require __DIR__ . '/public_html/index.php';
