<?php declare(strict_types=1);
putenv('APP_ENV=testing'); putenv('DB_HOST=127.0.0.1'); putenv('DB_PORT=3325'); putenv('DB_NAME=sadms_p28b_rbcheck');
putenv('DB_USER=root'); putenv('DB_PASS='); putenv('JWT_SECRET=local-preview-only-p28b-000000000000000');
require getenv('TREE_INDEX');
