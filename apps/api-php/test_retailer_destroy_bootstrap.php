<?php declare(strict_types=1);

/**
 * Shared bootstrap for the F-3 delete-flow local test harness.
 *
 * Points the REAL, unmodified Database.php/Auth.php/Config.php/Request.php/
 * Response.php/Audit.php/Clock.php/Uuid.php at an isolated throwaway local
 * MySQL database (sadms_f2_test), so RetailerController::destroy() runs
 * exactly as it would in production — real SQL, real transaction/rollback,
 * real Auth scoping — rather than against a hand-rolled mock. No PHPUnit
 * exists in this project (confirmed absent from the server during the F-2
 * work), so this is the most faithful test available.
 */

putenv('DB_HOST=127.0.0.1');
putenv('DB_PORT=3306');
putenv('DB_NAME=sadms_f2_test');
putenv('DB_USER=root');
putenv('DB_PASS=');
putenv('APP_ENV=testing');

require __DIR__ . '/src/Core/Config.php';
require __DIR__ . '/src/Core/HttpException.php';
require __DIR__ . '/src/Core/Database.php';
require __DIR__ . '/src/Core/Auth.php';
require __DIR__ . '/src/Core/Request.php';
require __DIR__ . '/src/Core/Response.php';
require __DIR__ . '/src/Core/Audit.php';
require __DIR__ . '/src/Support/Clock.php';
require __DIR__ . '/src/Support/Uuid.php';
require __DIR__ . '/src/Http/Controllers/RetailerController.php';

use App\Core\Auth;

const TENANT_A = 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa';
const TENANT_B = 'bbbbbbbb-bbbb-bbbb-bbbb-bbbbbbbbbbbb';
const ADMIN_ID = '00000000-0000-0000-0000-000000000001';

function setAdmin(): void
{
    Auth::set(['id' => ADMIN_ID, 'tenant_id' => TENANT_A, 'role' => 'SUPER_ADMIN']);
}
