<?php declare(strict_types=1);
// LOCAL ONLY: production-equivalent (P27) code against a FICTIONAL database copy named in CORR_DB.
putenv('APP_ENV=testing'); putenv('DB_HOST=127.0.0.1'); putenv('DB_PORT=3324'); putenv('DB_NAME=' . getenv('CORR_DB'));
putenv('DB_USER=root'); putenv('DB_PASS='); putenv('JWT_SECRET=local-preview-only-p28a-000000000000000');
require getenv('TREE_INDEX');
