<?php declare(strict_types=1);

require __DIR__ . '/test_retailer_destroy_bootstrap.php';

use App\Core\Database;
use App\Core\HttpException;
use App\Core\Request;
use App\Http\Controllers\RetailerController;

$scenario = $argv[1] ?? '';

function seedRetailer(string $id, ?string $userId, string $code = 'BLZ01'): void
{
    Database::insert('retailers', [
        'id' => $id, 'tenant_id' => TENANT_A, 'user_id' => $userId, 'code' => $code,
        'shop_name' => 'Test Shop', 'is_active' => 1,
    ]);
}

function seedUser(string $id, string $tenant, string $role, string $status): void
{
    Database::insert('users', [
        'id' => $id, 'tenant_id' => $tenant, 'email' => $id . '@example.com',
        'role' => $role, 'status' => $status,
    ]);
}

// A third, wholly unrelated retailer+user pair present in every scenario run
// — proves no scenario's destroy() call ever touches something it wasn't
// given.
seedRetailer('rUUUUUUU-0000-0000-0000-000000000000', 'uUUUUUUU-0000-0000-0000-000000000000', 'UNRELATED');
seedUser('uUUUUUUU-0000-0000-0000-000000000000', TENANT_A, 'RETAILER', 'ACTIVE');

switch ($scenario) {
    case 'active_user':
        seedUser('u1111111-1111-1111-1111-111111111111', TENANT_A, 'RETAILER', 'ACTIVE');
        seedRetailer('r1111111-1111-1111-1111-111111111111', 'u1111111-1111-1111-1111-111111111111');
        $retailerId = 'r1111111-1111-1111-1111-111111111111';
        break;

    case 'no_user':
        seedRetailer('r2222222-2222-2222-2222-222222222222', null);
        $retailerId = 'r2222222-2222-2222-2222-222222222222';
        break;

    case 'already_suspended':
        seedUser('u3333333-3333-3333-3333-333333333333', TENANT_A, 'RETAILER', 'SUSPENDED');
        seedRetailer('r3333333-3333-3333-3333-333333333333', 'u3333333-3333-3333-3333-333333333333');
        $retailerId = 'r3333333-3333-3333-3333-333333333333';
        break;

    case 'wrong_tenant':
        seedUser('u4444444-4444-4444-4444-444444444444', TENANT_B, 'RETAILER', 'ACTIVE');
        seedRetailer('r4444444-4444-4444-4444-444444444444', 'u4444444-4444-4444-4444-444444444444');
        $retailerId = 'r4444444-4444-4444-4444-444444444444';
        break;

    case 'wrong_role':
        seedUser('u5555555-5555-5555-5555-555555555555', TENANT_A, 'SALES_EXECUTIVE', 'ACTIVE');
        seedRetailer('r5555555-5555-5555-5555-555555555555', 'u5555555-5555-5555-5555-555555555555');
        $retailerId = 'r5555555-5555-5555-5555-555555555555';
        break;

    default:
        fwrite(STDERR, "unknown scenario: $scenario\n");
        exit(1);
}

setAdmin();

try {
    (new RetailerController())->destroy(new Request(), ['id' => $retailerId]);
} catch (HttpException $e) {
    echo "BLOCKED:{$e->errorCode}:{$e->getMessage()}\n";
}
