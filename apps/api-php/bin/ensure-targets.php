<?php declare(strict_types=1);

/**
 * Creates the target rows the Targets panel reads. Run once a day.
 *
 * Targets are rows, not rules: the panel shows those whose period covers
 * today, so a monthly target exists for one month and a daily target for one
 * date. Without something creating them, both panels go empty at midnight on
 * the 1st and stay empty — which is exactly what happened before this existed.
 *
 * Run daily rather than monthly, and the job self-heals: each run creates
 * whatever is missing between today and the end of the month, so a night the
 * cron does not fire costs nothing as long as the next one does.
 *
 * IDEMPOTENT. Existing rows are never touched — INSERT IGNORE, not REPLACE.
 * Somebody who raises one rep's target by hand keeps that change, and a second
 * run in the same day is a no-op rather than a reset to the default.
 *
 * Dates are the business day in IST, never the server's. Hostinger runs UTC,
 * so between 18:30 and 24:00 UTC the server is already on tomorrow's date in
 * Pune — a job at 00:15 IST reading CURDATE() would build the wrong day.
 *
 * Usage:  php bin/ensure-targets.php [--dry-run] [--date=YYYY-MM-DD]
 *
 * --date pretends it is that business day. It is how month rollover gets
 * tested without waiting for the 1st, and how a month missed because the cron
 * was off gets filled in afterwards.
 */

require dirname(__DIR__) . '/src/autoload.php';

use App\Core\Config;
use App\Core\Database;
use App\Support\Clock;
use App\Support\Uuid;

Config::load(dirname(__DIR__) . '/.env');

$dryRun = in_array('--dry-run', $argv, true);

/** Scheme values, overridable in .env so changing them is not a code edit. */
$monthlyKg = (string) (Config::get('TARGET_MONTHLY_KG', '13000') ?? '13000');
$monthlyPayout = (string) (Config::get('TARGET_MONTHLY_INCENTIVE', '15000') ?? '15000');
$dailyKg = (string) (Config::get('TARGET_DAILY_KG', '500') ?? '500');
$dailyPayout = (string) (Config::get('TARGET_DAILY_INCENTIVE', '500') ?? '500');

$override = null;
foreach ($argv as $arg) {
    if (str_starts_with($arg, '--date=')) {
        $override = substr($arg, 7);

        if (strtotime($override) === false) {
            fwrite(STDERR, "--date must be YYYY-MM-DD\n");
            exit(1);
        }
    }
}

$today = $override ?? Clock::businessDate();
$monthStart = date('Y-m-01', strtotime($today));
$monthEnd = date('Y-m-t', strtotime($today));
$offset = Clock::BUSINESS_OFFSET;

printf("ensure-targets  business date %s  (server %s UTC)\n", $today, gmdate('Y-m-d H:i'));
printf("  monthly %s KG -> %s   daily %s KG -> %s%s\n\n",
    $monthlyKg, $monthlyPayout, $dailyKg, $dailyPayout, $dryRun ? '   [DRY RUN]' : '');

$executives = Database::select(
    'SELECT se.id, se.tenant_id, u.name
       FROM sales_executives se
       JOIN users u ON u.id = se.user_id
      WHERE se.deleted_at IS NULL AND se.is_active = 1
      ORDER BY u.name'
);

if ($executives === []) {
    echo "No active sales executives. Nothing to do.\n";
    exit(0);
}

/**
 * Delivered weight for one executive over a range of business days.
 *
 * Counted the way the incentive engine counts it — IST day boundaries — so the
 * progress bar and the payout never disagree about which day a delivery fell
 * in.
 */
$deliveredKg = static function (string $executiveId, string $fromDate, string $toDate) use ($offset): string {
    return (string) (Database::scalar(
        "SELECT COALESCE(SUM(o.total_weight_kg), 0)
           FROM orders o
          WHERE o.sales_executive_id = :e
            AND o.status = 'DELIVERED' AND o.deleted_at IS NULL
            AND DATE(CONVERT_TZ(o.delivered_at, '+00:00', '{$offset}')) BETWEEN :a AND :b",
        ['e' => $executiveId, 'a' => $fromDate, 'b' => $toDate]
    ) ?? '0');
};

/**
 * Insert one target unless that executive already has one for the period.
 *
 * `achieved_value` is seeded from sales already delivered in the period rather
 * than starting at zero: creditTargets only adds to a target from the moment
 * it exists, so a row created mid-period would read 0% against real sales and
 * look broken.
 */
$ensure = static function (array $exec, string $period, string $start, string $end,
                           string $target, string $payout, string $achieved) use ($dryRun): bool {
    $exists = Database::scalar(
        'SELECT 1 FROM targets
          WHERE sales_executive_id = :e AND period = :p AND metric = :m AND period_start = :s
          LIMIT 1',
        ['e' => $exec['id'], 'p' => $period, 'm' => 'WEIGHT_KG', 's' => $start]
    );

    if ($exists !== null) {
        return false;
    }

    if (!$dryRun) {
        Database::insert('targets', [
            'id' => Uuid::v4(),
            'tenant_id' => $exec['tenant_id'],
            'sales_executive_id' => $exec['id'],
            'period' => $period,
            'metric' => 'WEIGHT_KG',
            'period_start' => $start,
            'period_end' => $end,
            'target_value' => $target,
            'achieved_value' => $achieved,
            'incentive_amount' => $payout,
        ]);
    }

    return true;
};

$createdMonthly = 0;
$createdDaily = 0;

foreach ($executives as $exec) {
    // ---- This month --------------------------------------------------
    if ($ensure($exec, 'MONTHLY', $monthStart, $monthEnd, $monthlyKg, $monthlyPayout,
                $deliveredKg($exec['id'], $monthStart, $monthEnd))) {
        $createdMonthly++;
        printf("  + MONTHLY %-22s %s .. %s\n", $exec['name'], $monthStart, $monthEnd);
    }

    // ---- Today, and the rest of the month ----------------------------
    //
    // Days already past are skipped: creditTargets only credits a target that
    // covers the current date, so a back-dated row could never be credited and
    // would sit at zero looking like a day the rep failed.
    for ($day = $today; $day <= $monthEnd; $day = date('Y-m-d', strtotime($day . ' +1 day'))) {
        // Only today can already have sales against it.
        $achieved = $day === $today ? $deliveredKg($exec['id'], $day, $day) : '0';

        if ($ensure($exec, 'DAILY', $day, $day, $dailyKg, $dailyPayout, $achieved)) {
            $createdDaily++;
        }
    }
}

printf("\n%s %d monthly and %d daily target(s) across %d executive(s).\n",
    $dryRun ? 'Would create' : 'Created',
    $createdMonthly, $createdDaily, count($executives));

if ($createdMonthly === 0 && $createdDaily === 0) {
    echo "Everything was already in place.\n";
}

exit(0);
