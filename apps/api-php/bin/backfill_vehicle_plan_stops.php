<?php declare(strict_types=1);

/**
 * Vehicle Planning Phase 5B — historical stop backfill.
 *
 * Every vehicle_plan_orders row created before this phase shipped has
 * vehicle_plan_stop_id = NULL (the migration is purely additive — no
 * backfill runs as part of it, by design, exactly like every prior
 * additive Vehicle Planning migration in this codebase). This script finds
 * every such row still ACTIVE (removed_at IS NULL — a released/historical
 * row never had a live stop link and backfilling one would misrepresent
 * history, so those are deliberately left alone) and resolves/creates its
 * stop via VehiclePlanService::backfillStopForRow(), which is the exact
 * same resolveStopForOrder() logic every live create()/addOrder() call
 * already goes through.
 *
 * DESIGN ONLY IN THIS PHASE — NOT RUN AGAINST PRODUCTION. Explicitly
 * scoped out of Vehicle Planning Phase 5B's local-implementation approval;
 * running it (even in --dry-run) against the production database requires
 * its own separate, explicit approval turn.
 *
 * Idempotent and resumable: re-running only ever touches rows that still
 * have vehicle_plan_stop_id IS NULL, so an interrupted run (crash, timeout,
 * Ctrl-C) can simply be re-invoked with no cleanup step. Each row commits
 * in its own transaction (see backfillStopForRow()'s own doc comment for
 * why per-row, not one giant transaction) — a failure partway through a
 * large tenant leaves every row processed so far correctly backfilled.
 *
 * Usage:
 *   php bin/backfill_vehicle_plan_stops.php --dry-run   # report only, no writes
 *   php bin/backfill_vehicle_plan_stops.php              # apply
 *   php bin/backfill_vehicle_plan_stops.php --tenant=<uuid>   # scope to one tenant
 *
 * Requires the same DB_* environment variables as the real application
 * (loaded from .env via Config::load(), exactly like public_html/index.php
 * does) — this script uses the REAL Database/VehiclePlanService classes,
 * not a copy, so its behaviour is guaranteed identical to the live
 * application's own stop-resolution logic.
 */

require __DIR__ . '/../src/Core/Config.php';
require __DIR__ . '/../src/Core/HttpException.php';
require __DIR__ . '/../src/Core/Database.php';
require __DIR__ . '/../src/Support/Uuid.php';
require __DIR__ . '/../src/Domain/DocumentNumber.php';
require __DIR__ . '/../src/Domain/OrderStatus.php';
require __DIR__ . '/../src/Domain/OrderService.php';
require __DIR__ . '/../src/Domain/VehiclePlanService.php';

use App\Core\Config;
use App\Core\Database;
use App\Domain\VehiclePlanService;

Config::load(__DIR__ . '/../.env');

$args = array_slice($argv, 1);
$dryRun = in_array('--dry-run', $args, true);
$tenantId = null;
foreach ($args as $arg) {
    if (str_starts_with($arg, '--tenant=')) {
        $tenantId = substr($arg, strlen('--tenant='));
    }
}

$where = ['vpo.vehicle_plan_stop_id IS NULL', 'vpo.removed_at IS NULL'];
$params = [];
if ($tenantId !== null) {
    $where[] = 'vpo.tenant_id = :tenantId';
    $params['tenantId'] = $tenantId;
}
$whereSql = implode(' AND ', $where);

$rows = Database::select(
    "SELECT vpo.id, vpo.tenant_id, vpo.vehicle_plan_id, vpo.order_id, vpo.retailer_id,
            vpo.retailer_name, vpo.retailer_code, vpo.delivery_address,
            vpo.vehicle_plan_stop_id, vpo.removed_at
       FROM vehicle_plan_orders vpo
      WHERE $whereSql
      ORDER BY vpo.tenant_id ASC, vpo.vehicle_plan_id ASC, vpo.sequence_no ASC",
    $params
);

$total = count($rows);
printf("Found %d active vehicle_plan_orders row(s) missing vehicle_plan_stop_id%s.\n",
    $total, $tenantId !== null ? " for tenant $tenantId" : '');

if ($total === 0) {
    exit(0);
}

if ($dryRun) {
    $plans = [];
    foreach ($rows as $row) {
        $plans[$row['vehicle_plan_id']] = true;
    }
    printf("[dry-run] Would backfill %d row(s) across %d vehicle plan(s). No writes performed.\n",
        $total, count($plans));
    exit(0);
}

$done = 0;
$failed = 0;
foreach ($rows as $row) {
    try {
        VehiclePlanService::backfillStopForRow($row);
        $done++;
    } catch (\Throwable $e) {
        $failed++;
        fwrite(STDERR, sprintf("FAILED row %s (plan %s, order %s): %s\n",
            $row['id'], $row['vehicle_plan_id'], $row['order_id'], $e->getMessage()));
    }
}

printf("Backfill complete: %d succeeded, %d failed, %d total.\n", $done, $failed, $total);
exit($failed > 0 ? 1 : 0);
