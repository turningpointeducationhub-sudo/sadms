<?php declare(strict_types=1);

/**
 * Vehicle Planning Phase 7E3A — release-state SCHEMA ONLY on
 * vehicle_plan_orders. No application write path exists yet (Phase 7E3B) —
 * every "released"/"removed"/"active" row constructed below is built by
 * direct Database::insert()/update(), exactly how test_delivery_reconciliation.php's
 * own drcSeedClosure() builds partial_delivery_closures rows before that
 * table's own write endpoint existed. Same style as every other schema
 * test in this project: real local MySQL, no PHPUnit.
 *
 * Run: php test_vehicle_plan_replan_release_state.php
 */

require __DIR__ . '/test_vehicle_plan_order_items_bootstrap.php';

use App\Core\Database;
use App\Support\Clock;
use App\Support\Uuid;

$pass = 0;
$fail = 0;

function check(string $label, callable $fn): void
{
    global $pass, $fail;

    try {
        $fn();
        echo "PASS: $label\n";
        $pass++;
    } catch (\Throwable $e) {
        echo 'FAIL: ' . $label . ' -- ' . $e->getMessage() . "\n";
        $fail++;
    }
}

function assertSame(mixed $expected, mixed $actual, string $context = ''): void
{
    if ($expected !== $actual) {
        throw new \RuntimeException("$context: expected " . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

function assertTrue(bool $condition, string $message): void
{
    if (!$condition) {
        throw new \RuntimeException($message);
    }
}

function assertThrowsPdo(callable $fn, string $context): void
{
    try {
        $fn();
    } catch (\PDOException $e) {
        return;
    }
    throw new \RuntimeException("$context: expected a PDOException, nothing was thrown");
}

const MIGRATION_FILE = __DIR__ . '/database/migrations/2026_09_14_vehicle_plan_replan_release_state.sql';

/**
 * Builds one raw vehicle_plan_orders row (bypassing addOrderToPlan()
 * entirely — no application write path for release exists yet) with the
 * given state fields, filling every other NOT NULL column with harmless
 * fixture values.
 *
 * @param array<string,mixed> $state
 */
function rrsInsertMembership(string $planId, string $orderId, string $retailerId, array $state): string
{
    $id = $state['id'] ?? Uuid::v4();
    Database::insert('vehicle_plan_orders', array_merge([
        'id' => $id,
        'tenant_id' => D6A_TENANT_A,
        'vehicle_plan_id' => $planId,
        'order_id' => $orderId,
        'sequence_no' => 1,
        'retailer_id' => $retailerId,
        'retailer_name' => 'RRS Retailer',
        'retailer_code' => 'RRS1',
        'removed_at' => null,
        'active_order_id' => $orderId,
        'released_for_replan_at' => null,
        'released_by_user_id' => null,
        'release_reason' => null,
        'release_idempotency_key' => null,
        'release_request_fingerprint' => null,
    ], $state));

    return $id;
}

/** A full, internally-consistent set of release metadata for a RELEASED row. */
function rrsReleaseFields(array $overrides = []): array
{
    return array_merge([
        'removed_at' => null,
        'active_order_id' => null,
        'released_for_replan_at' => Clock::utc(),
        'released_by_user_id' => D6A_ADMIN_ID,
        'release_reason' => 'Customer unavailable for remainder; releasing for re-plan.',
        'release_idempotency_key' => Uuid::v4(),
        'release_request_fingerprint' => hash('sha256', Uuid::v4()),
    ], $overrides);
}

function rrsSecondUser(string $tenant = D6A_TENANT_A): string
{
    $id = Uuid::v4();
    Database::insert('users', [
        'id' => $id, 'tenant_id' => $tenant, 'name' => 'Second Admin', 'role' => 'SUPER_ADMIN',
        'password_hash' => password_hash('x', PASSWORD_BCRYPT),
    ]);

    return $id;
}

/**
 * Direct-insert Tenant B vehicle_plans row -- bypasses
 * VehiclePlanService::create() entirely (its own vehicle lookup is
 * tenant-scoped to whatever Auth::tenantId() is, and D6A_VEHICLE_1 only
 * exists for Tenant A) since the write path itself is not what test 17
 * is checking; a real vehicle_plans row satisfying the FK is all that's
 * needed for a vehicle_plan_orders row to attach to.
 */
function rrsSecondTenantPlan(string $tenant, string $userId): array
{
    $vehicleId = Uuid::v4();
    Database::insert('vehicles', [
        'id' => $vehicleId, 'tenant_id' => $tenant, 'code' => 'VEH-B', 'registration_number' => 'MH12ZZ' . substr($vehicleId, -4),
    ]);

    $planId = Uuid::v4();
    Database::insert('vehicle_plans', [
        'id' => $planId, 'tenant_id' => $tenant, 'plan_number' => 'VP-B-' . substr($planId, -6),
        'plan_date' => '2026-09-14', 'vehicle_id' => $vehicleId,
        'driver_name' => 'Tenant B Driver', 'driver_phone' => '9000000001',
        'vehicle_registration_number' => 'MH12ZZ' . substr($vehicleId, -4),
        'created_by_user_id' => $userId,
    ]);

    return ['id' => $planId];
}

// ---------------------------------------------------------------------
// A-C: migration.
// ---------------------------------------------------------------------

check('A. migration applies cleanly', function () {
    $out = shell_exec('mysql -u root sadms_delivery6a_test < ' . escapeshellarg(MIGRATION_FILE) . ' 2>&1');
    if (trim((string) $out) !== '') {
        throw new \RuntimeException('migration produced output/errors: ' . $out);
    }
});

check('B. migration applies twice cleanly (idempotent)', function () {
    $out = shell_exec('mysql -u root sadms_delivery6a_test < ' . escapeshellarg(MIGRATION_FILE) . ' 2>&1');
    if (trim((string) $out) !== '') {
        throw new \RuntimeException('second run produced output/errors: ' . $out);
    }

    // No duplicate constraints from the second run.
    $dupes = Database::select(
        "SELECT CONSTRAINT_NAME, COUNT(*) AS c FROM information_schema.TABLE_CONSTRAINTS
          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'vehicle_plan_orders'
          GROUP BY CONSTRAINT_NAME HAVING COUNT(*) > 1"
    );
    assertSame([], $dupes, 'no duplicate constraints after a second migration run');
});

check('C. five new columns present with correct types', function () {
    $columns = Database::select("SHOW COLUMNS FROM vehicle_plan_orders");
    $byName = [];
    foreach ($columns as $c) {
        $byName[$c['Field']] = $c['Type'];
    }
    assertSame('datetime(3)', $byName['released_for_replan_at'] ?? null, 'released_for_replan_at type');
    assertSame('char(36)', $byName['released_by_user_id'] ?? null, 'released_by_user_id type');
    assertSame('varchar(500)', $byName['release_reason'] ?? null, 'release_reason type');
    assertSame('char(36)', $byName['release_idempotency_key'] ?? null, 'release_idempotency_key type');
    assertSame('char(64)', $byName['release_request_fingerprint'] ?? null, 'release_request_fingerprint type');
});

// ---------------------------------------------------------------------
// 11-13: the three valid states.
// ---------------------------------------------------------------------

check('11. ACTIVE row succeeds', function () {
    drcSetAdmin();
    drcSeedBase();
    $fixture = drcSeedOrderWithItems('a11', [['productName' => 'A11', 'quantity' => '1.000']]);
    $plan = vpoiCreatePlan();

    $id = rrsInsertMembership($plan['id'], $fixture['orderId'], $fixture['retailerId'], []);

    $row = Database::selectOne('SELECT * FROM vehicle_plan_orders WHERE id = :id', ['id' => $id]);
    assertTrue($row !== null, 'row inserted');
    assertSame(null, $row['removed_at'], 'removed_at');
    assertSame($fixture['orderId'], $row['active_order_id'], 'active_order_id');
    assertSame(null, $row['released_for_replan_at'], 'released_for_replan_at');
});

check('12. REMOVED row succeeds', function () {
    drcSetAdmin();
    drcSeedBase();
    $fixture = drcSeedOrderWithItems('a12', [['productName' => 'A12', 'quantity' => '1.000']]);
    $plan = vpoiCreatePlan();

    $id = rrsInsertMembership($plan['id'], $fixture['orderId'], $fixture['retailerId'], [
        'removed_at' => Clock::utc(), 'active_order_id' => null,
    ]);

    $row = Database::selectOne('SELECT * FROM vehicle_plan_orders WHERE id = :id', ['id' => $id]);
    assertTrue($row['removed_at'] !== null, 'removed_at set');
    assertSame(null, $row['active_order_id'], 'active_order_id null');
    assertSame(null, $row['released_for_replan_at'], 'released_for_replan_at null');
});

check('13. RELEASED row succeeds with full release metadata', function () {
    drcSetAdmin();
    drcSeedBase();
    $fixture = drcSeedOrderWithItems('a13', [['productName' => 'A13', 'quantity' => '1.000']]);
    $plan = vpoiCreatePlan();

    $id = rrsInsertMembership($plan['id'], $fixture['orderId'], $fixture['retailerId'], rrsReleaseFields());

    $row = Database::selectOne('SELECT * FROM vehicle_plan_orders WHERE id = :id', ['id' => $id]);
    assertSame(null, $row['removed_at'], 'removed_at stays null');
    assertSame(null, $row['active_order_id'], 'active_order_id null');
    assertTrue($row['released_for_replan_at'] !== null, 'released_for_replan_at set');
    assertSame(D6A_ADMIN_ID, $row['released_by_user_id'], 'released_by_user_id');
    assertTrue($row['release_reason'] !== null && $row['release_reason'] !== '', 'release_reason present');
    assertTrue($row['release_idempotency_key'] !== null, 'release_idempotency_key present');
    assertTrue($row['release_request_fingerprint'] !== null, 'release_request_fingerprint present');
});

// ---------------------------------------------------------------------
// 14: invalid states A-I, every one must be rejected by a CHECK.
// ---------------------------------------------------------------------

check('14A. removed_at NULL, released_for_replan_at NULL, active_order_id NULL -> rejected', function () {
    drcSetAdmin();
    drcSeedBase();
    $fixture = drcSeedOrderWithItems('a14a', [['productName' => 'A14A', 'quantity' => '1.000']]);
    $plan = vpoiCreatePlan();

    assertThrowsPdo(function () use ($plan, $fixture) {
        rrsInsertMembership($plan['id'], $fixture['orderId'], $fixture['retailerId'], ['active_order_id' => null]);
    }, '14A: no state claims ownership at all');
});

check('14B. removed_at NULL, released_for_replan_at set, active_order_id = order_id -> rejected (cannot be both active AND released)', function () {
    drcSetAdmin();
    drcSeedBase();
    $fixture = drcSeedOrderWithItems('a14b', [['productName' => 'A14B', 'quantity' => '1.000']]);
    $plan = vpoiCreatePlan();

    assertThrowsPdo(function () use ($plan, $fixture) {
        rrsInsertMembership($plan['id'], $fixture['orderId'], $fixture['retailerId'], array_merge(
            rrsReleaseFields(), ['active_order_id' => $fixture['orderId']]
        ));
    }, '14B: released row cannot also hold active_order_id');
});

check('14C. removed_at set, released_for_replan_at NULL, active_order_id = order_id -> rejected (removed row cannot stay active)', function () {
    drcSetAdmin();
    drcSeedBase();
    $fixture = drcSeedOrderWithItems('a14c', [['productName' => 'A14C', 'quantity' => '1.000']]);
    $plan = vpoiCreatePlan();

    assertThrowsPdo(function () use ($plan, $fixture) {
        rrsInsertMembership($plan['id'], $fixture['orderId'], $fixture['retailerId'], [
            'removed_at' => Clock::utc(), 'active_order_id' => $fixture['orderId'],
        ]);
    }, '14C: removed row cannot keep active_order_id');
});

check('14D. removed_at set AND released_for_replan_at set -> rejected (mutually exclusive)', function () {
    drcSetAdmin();
    drcSeedBase();
    $fixture = drcSeedOrderWithItems('a14d', [['productName' => 'A14D', 'quantity' => '1.000']]);
    $plan = vpoiCreatePlan();

    assertThrowsPdo(function () use ($plan, $fixture) {
        rrsInsertMembership($plan['id'], $fixture['orderId'], $fixture['retailerId'], array_merge(
            rrsReleaseFields(), ['removed_at' => Clock::utc()]
        ));
    }, '14D: a row can never be both removed and released');
});

check('14E. released_for_replan_at set but released_by_user_id missing -> rejected', function () {
    drcSetAdmin();
    drcSeedBase();
    $fixture = drcSeedOrderWithItems('a14e', [['productName' => 'A14E', 'quantity' => '1.000']]);
    $plan = vpoiCreatePlan();

    assertThrowsPdo(function () use ($plan, $fixture) {
        rrsInsertMembership($plan['id'], $fixture['orderId'], $fixture['retailerId'], array_merge(
            rrsReleaseFields(), ['released_by_user_id' => null]
        ));
    }, '14E: half-written release state (missing actor) rejected');
});

check('14F. released_for_replan_at set but release_reason missing -> rejected', function () {
    drcSetAdmin();
    drcSeedBase();
    $fixture = drcSeedOrderWithItems('a14f', [['productName' => 'A14F', 'quantity' => '1.000']]);
    $plan = vpoiCreatePlan();

    assertThrowsPdo(function () use ($plan, $fixture) {
        rrsInsertMembership($plan['id'], $fixture['orderId'], $fixture['retailerId'], array_merge(
            rrsReleaseFields(), ['release_reason' => null]
        ));
    }, '14F: half-written release state (missing reason) rejected');
});

check('14G. released_for_replan_at set but release_idempotency_key missing -> rejected', function () {
    drcSetAdmin();
    drcSeedBase();
    $fixture = drcSeedOrderWithItems('a14g', [['productName' => 'A14G', 'quantity' => '1.000']]);
    $plan = vpoiCreatePlan();

    assertThrowsPdo(function () use ($plan, $fixture) {
        rrsInsertMembership($plan['id'], $fixture['orderId'], $fixture['retailerId'], array_merge(
            rrsReleaseFields(), ['release_idempotency_key' => null]
        ));
    }, '14G: half-written release state (missing idempotency key) rejected');
});

check('14H. released_for_replan_at set but release_request_fingerprint missing -> rejected', function () {
    drcSetAdmin();
    drcSeedBase();
    $fixture = drcSeedOrderWithItems('a14h', [['productName' => 'A14H', 'quantity' => '1.000']]);
    $plan = vpoiCreatePlan();

    assertThrowsPdo(function () use ($plan, $fixture) {
        rrsInsertMembership($plan['id'], $fixture['orderId'], $fixture['retailerId'], array_merge(
            rrsReleaseFields(), ['release_request_fingerprint' => null]
        ));
    }, '14H: half-written release state (missing fingerprint) rejected');
});

check('14I. released_for_replan_at NULL but release metadata populated -> rejected', function () {
    drcSetAdmin();
    drcSeedBase();
    $fixture = drcSeedOrderWithItems('a14i', [['productName' => 'A14I', 'quantity' => '1.000']]);
    $plan = vpoiCreatePlan();

    assertThrowsPdo(function () use ($plan, $fixture) {
        rrsInsertMembership($plan['id'], $fixture['orderId'], $fixture['retailerId'], [
            'removed_at' => null, 'active_order_id' => $fixture['orderId'],
            'released_for_replan_at' => null,
            'released_by_user_id' => D6A_ADMIN_ID,
            'release_reason' => 'orphaned metadata',
            'release_idempotency_key' => Uuid::v4(),
            'release_request_fingerprint' => hash('sha256', Uuid::v4()),
        ]);
    }, '14I: release metadata present without released_for_replan_at itself is rejected');
});

// ---------------------------------------------------------------------
// 15-16: unique active assignment preserved; multiple historical releases coexist.
// ---------------------------------------------------------------------

check('15. released row (active_order_id NULL) + active row coexist; a THIRD active row for the same order fails', function () {
    drcSetAdmin();
    drcSeedBase();
    $fixture = drcSeedOrderWithItems('a15', [['productName' => 'A15', 'quantity' => '1.000']]);
    $planA = vpoiCreatePlan();
    $planB = vpoiCreatePlan();
    $planC = vpoiCreatePlan();

    // Plan A: released (historical, active_order_id NULL).
    rrsInsertMembership($planA['id'], $fixture['orderId'], $fixture['retailerId'], rrsReleaseFields());

    // Plan B: the new active owner.
    rrsInsertMembership($planB['id'], $fixture['orderId'], $fixture['retailerId'], []);

    // Plan C: a second SIMULTANEOUS active claim for the same order -> must violate uq_vpo_active_order.
    assertThrowsPdo(function () use ($planC, $fixture) {
        rrsInsertMembership($planC['id'], $fixture['orderId'], $fixture['retailerId'], []);
    }, '15: only one live active_order_id per (tenant, order) at a time');
});

check('16. multiple historical released rows for the SAME order coexist (Plan A released, Plan B released, Plan C active)', function () {
    drcSetAdmin();
    drcSeedBase();
    $fixture = drcSeedOrderWithItems('a16', [['productName' => 'A16', 'quantity' => '1.000']]);
    $planA = vpoiCreatePlan();
    $planB = vpoiCreatePlan();
    $planC = vpoiCreatePlan();

    rrsInsertMembership($planA['id'], $fixture['orderId'], $fixture['retailerId'], rrsReleaseFields());
    rrsInsertMembership($planB['id'], $fixture['orderId'], $fixture['retailerId'], rrsReleaseFields());
    rrsInsertMembership($planC['id'], $fixture['orderId'], $fixture['retailerId'], []);

    $count = (int) Database::scalar(
        'SELECT COUNT(*) FROM vehicle_plan_orders WHERE order_id = :o AND released_for_replan_at IS NOT NULL',
        ['o' => $fixture['orderId']]
    );
    assertSame(2, $count, 'both historical released rows persist simultaneously');

    $activeCount = (int) Database::scalar(
        'SELECT COUNT(*) FROM vehicle_plan_orders WHERE order_id = :o AND active_order_id IS NOT NULL',
        ['o' => $fixture['orderId']]
    );
    assertSame(1, $activeCount, 'exactly one live active owner');
});

// ---------------------------------------------------------------------
// 17: release idempotency unique.
// ---------------------------------------------------------------------

check('17. same tenant + same non-null idempotency key -> duplicate rejected; different tenant + same key OK; multiple NULL keys OK', function () {
    drcSetAdmin();
    drcSeedBase();
    // Tenant A fixtures built (and Auth left as Tenant A) BEFORE the Tenant
    // B fixture below -- drcSeedOrderWithItems() switches Auth to whichever
    // tenant it's building for and leaves it there, so building Tenant B's
    // fixture first would leave vpoiCreatePlan() below looking for a
    // Tenant-A-only vehicle under a Tenant B session.
    $fixtureA1 = drcSeedOrderWithItems('a17a', [['productName' => 'A17A', 'quantity' => '1.000']]);
    $fixtureA2 = drcSeedOrderWithItems('a17b', [['productName' => 'A17B', 'quantity' => '1.000']]);
    $planA1 = vpoiCreatePlan();
    $planA2 = vpoiCreatePlan();

    $fixtureB = drcSeedOrderWithItems('a17c', [['productName' => 'A17C', 'quantity' => '1.000']], ['tenant_id' => D6A_TENANT_B]);
    $userB = rrsSecondUser(D6A_TENANT_B);
    $planB = rrsSecondTenantPlan(D6A_TENANT_B, $userB);

    $sharedKey = Uuid::v4();

    rrsInsertMembership($planA1['id'], $fixtureA1['orderId'], $fixtureA1['retailerId'], array_merge(
        rrsReleaseFields(), ['release_idempotency_key' => $sharedKey]
    ));

    // Same tenant, same key -> reject.
    assertThrowsPdo(function () use ($planA2, $fixtureA2, $sharedKey) {
        rrsInsertMembership($planA2['id'], $fixtureA2['orderId'], $fixtureA2['retailerId'], array_merge(
            rrsReleaseFields(), ['release_idempotency_key' => $sharedKey]
        ));
    }, '17: duplicate (tenant, idempotency key) within the same tenant is rejected');

    // Different tenant, SAME key value -> allowed (tenant-scoped uniqueness).
    $idB = rrsInsertMembership($planB['id'], $fixtureB['orderId'], $fixtureB['retailerId'], array_merge(
        rrsReleaseFields(), ['tenant_id' => D6A_TENANT_B, 'released_by_user_id' => $userB, 'release_idempotency_key' => $sharedKey]
    ));
    assertTrue($idB !== null, 'cross-tenant reuse of the same key value succeeds');

    // Multiple NULL keys (ordinary active/removed rows) already proven throughout
    // 11/12/15/16 above (every non-released row inserted has a NULL key) — an
    // explicit extra pair here for clarity.
    drcSetAdmin(D6A_TENANT_A);
    $fixtureN1 = drcSeedOrderWithItems('17n1', [['productName' => 'N1', 'quantity' => '1.000']]);
    $fixtureN2 = drcSeedOrderWithItems('17n2', [['productName' => 'N2', 'quantity' => '1.000']]);
    $planN1 = vpoiCreatePlan();
    $planN2 = vpoiCreatePlan();
    rrsInsertMembership($planN1['id'], $fixtureN1['orderId'], $fixtureN1['retailerId'], []);
    rrsInsertMembership($planN2['id'], $fixtureN2['orderId'], $fixtureN2['retailerId'], []);
    // Both succeeded (no exception) -- multiple NULL keys for the same tenant coexist.
});

// ---------------------------------------------------------------------
// 18: FK behaviour.
// ---------------------------------------------------------------------

check('18. released_by_user_id FK: valid user succeeds, invalid user fails, referenced user cannot be hard-deleted (RESTRICT)', function () {
    drcSetAdmin();
    drcSeedBase();
    $fixture = drcSeedOrderWithItems('a18', [['productName' => 'A18', 'quantity' => '1.000']]);
    $plan = vpoiCreatePlan();
    $secondUser = rrsSecondUser();

    // Valid user succeeds.
    $id = rrsInsertMembership($plan['id'], $fixture['orderId'], $fixture['retailerId'], array_merge(
        rrsReleaseFields(), ['released_by_user_id' => $secondUser]
    ));
    assertTrue($id !== null, 'valid released_by_user_id succeeds');

    // Invalid (nonexistent) user fails.
    $fixture2 = drcSeedOrderWithItems('a18b', [['productName' => 'A18B', 'quantity' => '1.000']]);
    $plan2 = vpoiCreatePlan();
    assertThrowsPdo(function () use ($plan2, $fixture2) {
        rrsInsertMembership($plan2['id'], $fixture2['orderId'], $fixture2['retailerId'], array_merge(
            rrsReleaseFields(), ['released_by_user_id' => \App\Support\Uuid::v4()]
        ));
    }, '18: a nonexistent released_by_user_id is rejected by the FK');

    // Deleting the referenced user is blocked (RESTRICT).
    assertThrowsPdo(function () use ($secondUser) {
        Database::run('DELETE FROM users WHERE id = :id', ['id' => $secondUser]);
    }, '18: RESTRICT blocks deleting a user referenced by a release row');
});

// ---------------------------------------------------------------------
// 19: existing constraints unchanged.
// ---------------------------------------------------------------------

check('19. pre-existing constraints/indexes preserved; only the expected 4 are new/replaced', function () {
    $constraints = Database::select(
        "SELECT CONSTRAINT_NAME, CONSTRAINT_TYPE FROM information_schema.TABLE_CONSTRAINTS
          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'vehicle_plan_orders'"
    );
    $byName = [];
    foreach ($constraints as $c) {
        $byName[$c['CONSTRAINT_NAME']] = $c['CONSTRAINT_TYPE'];
    }

    // Universally present across every variant of this table's schema in
    // this project (hand-maintained test fixtures differ on how many FKs
    // they include -- e.g. test_delivery6a_schema.sql predates the full FK
    // set test_vehicle_plan_schema.sql/production carry -- but every
    // variant has always had these three) -- must still be present,
    // unmodified in type/name.
    foreach ([
        'PRIMARY' => 'PRIMARY KEY',
        'uq_vpo_plan_order' => 'UNIQUE',
        'uq_vpo_active_order' => 'UNIQUE',
    ] as $name => $type) {
        assertTrue(isset($byName[$name]), "pre-existing constraint $name still present");
        assertSame($type, $byName[$name], "constraint $name type unchanged");
    }

    // Whatever FK set this particular database's own vehicle_plan_orders
    // already had (fk_vpo_tenant/fk_vpo_plan/fk_vpo_order/fk_vpo_retailer/
    // fk_vpo_stop -- varies by fixture file) must still all be present —
    // this migration must never DROP an existing FK, only add one.
    $preMigrationFkNames = ['fk_vpo_tenant', 'fk_vpo_plan', 'fk_vpo_order', 'fk_vpo_retailer', 'fk_vpo_stop'];
    foreach ($preMigrationFkNames as $name) {
        if (isset($byName[$name])) {
            assertSame('FOREIGN KEY', $byName[$name], "pre-existing FK $name, if present, keeps its type");
        }
        // absent is fine too -- this particular fixture file may never have had it.
    }

    // New, expected from this migration -- must be present regardless of
    // which hand-maintained fixture file this database started from.
    foreach ([
        'uq_vpo_release_idempotency' => 'UNIQUE',
        'fk_vpo_released_by' => 'FOREIGN KEY',
        'chk_vpo_active_assignment' => 'CHECK',
        'chk_vpo_release_fields_consistent' => 'CHECK',
    ] as $name => $type) {
        assertTrue(isset($byName[$name]), "new constraint $name present");
        assertSame($type, $byName[$name], "constraint $name type correct");
    }

    // Nothing outside the known pre-existing set + the 4 new ones -- proves
    // the migration didn't accidentally introduce anything extra/unnamed.
    $knownPossible = array_merge(
        ['PRIMARY', 'uq_vpo_plan_order', 'uq_vpo_active_order'],
        $preMigrationFkNames,
        ['uq_vpo_release_idempotency', 'fk_vpo_released_by', 'chk_vpo_active_assignment', 'chk_vpo_release_fields_consistent']
    );
    foreach (array_keys($byName) as $actualName) {
        assertTrue(in_array($actualName, $knownPossible, true), "unexpected constraint found: $actualName");
    }
});

// ---------------------------------------------------------------------
// 20: vehicle_plan_order_items compatibility.
// ---------------------------------------------------------------------

check('20. vehicle_plan_order_items (7E2C) unaffected -- schema, FK, and snapshot writes all still correct', function () {
    drcSetAdmin();
    drcSeedBase();
    $fixture = drcSeedOrderWithItems('a20', [['productName' => 'A20', 'quantity' => '6.000', 'weightPerUnit' => '1.500']]);

    // A real addOrderToPlan() call (via VehiclePlanService::create(), unmodified
    // this phase) still produces a correct snapshot row -- proves the new
    // release-state columns/constraints on the PARENT table do not interfere
    // with the CHILD table's own insert at all.
    $plan = vpoiCreatePlan(['orderIds' => [$fixture['orderId']]]);
    $membershipId = vpoiMembershipRow($plan['id'], $fixture['orderId'])['id'];
    $rows = vpoiSnapshotRows($membershipId);

    assertSame(1, count($rows), 'snapshot still written normally');
    assertSame('6.000', $rows[0]['planned_qty'], 'snapshot value still correct');

    // vehicle_plan_order_items' own schema is untouched by this migration.
    $childColumns = array_column(Database::select('SHOW COLUMNS FROM vehicle_plan_order_items'), 'Field');
    $expectedChildColumns = [
        'id', 'tenant_id', 'vehicle_plan_order_id', 'vehicle_plan_id', 'order_id', 'order_item_id',
        'planned_qty', 'planned_weight_kg', 'planned_volume_ltr', 'created_at',
    ];
    sort($childColumns);
    sort($expectedChildColumns);
    assertSame($expectedChildColumns, $childColumns, 'vehicle_plan_order_items columns unchanged by this migration');

    // The child row's own FK to the (now-wider) parent membership row still works.
    $membershipRow = Database::selectOne('SELECT id FROM vehicle_plan_orders WHERE id = :id', ['id' => $membershipId]);
    assertTrue($membershipRow !== null, 'parent membership row still reachable via its own PK, unaffected by the new columns');
});

echo "\n$pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
