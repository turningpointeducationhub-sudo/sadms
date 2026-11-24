<?php declare(strict_types=1);
// LOCAL CHECK ONLY: P28a code (rolled back) against a copy of the P28b preview DB.
putenv('APP_ENV=testing'); putenv('DB_HOST=127.0.0.1'); putenv('DB_PORT=3325'); putenv('DB_NAME=sadms_p28b_rbcheck');
putenv('DB_USER=root'); putenv('DB_PASS='); putenv('JWT_SECRET=local-preview-only-p28b-000000000000000');
require '/Users/hiteshkulkarni/Downloads/sfa-oms/.release-audit/work/P28a_trip_reconciliation_view/tree/apps/api-php/public_html/index.php';
