<?php declare(strict_types=1);
// P28d test router — the DEPLOYED P28c code (stands for a web worker still running old code: stale opcache, or a request
// already in flight when the gate is switched on) against the same synthetic P28d test database.
putenv('APP_ENV=testing');
putenv('DB_HOST=127.0.0.1');
putenv('DB_PORT=' . (getenv('TEST_DB_PORT') ?: '3306'));
putenv('DB_NAME=sadms_p28d_trip_test');
putenv('DB_USER=root');
putenv('DB_PASS=');
putenv('JWT_SECRET=test-only-secret-p28d-trip-loading-00000000000');
require getenv('P28C_OLD_TREE_INDEX') ?: '/Users/hiteshkulkarni/Downloads/sfa-oms/.release-audit/work/P28c_shortage_loss_signoff/tree/apps/api-php/public_html/index.php';
