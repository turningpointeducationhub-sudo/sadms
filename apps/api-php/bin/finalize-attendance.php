<?php declare(strict_types=1);

/**
 * Closes out attendance rows left open past their own business day.
 *
 * A Sales Executive who punches in but never punches out has still made a
 * physical claim — the selfie and GPS from that punch-in are real evidence
 * and this script never touches them, or punch_in_time, or self-target, or
 * the active beat, or anything else already captured. But an open
 * PUNCHED_IN row from a day that has already ended is not "still working";
 * it is a day whose shift was never confirmed finished, and counting it as
 * Present would be wrong. INCOMPLETE is a third, explicit status for
 * exactly this case — distinct from both PUNCHED_IN (open, today) and
 * PUNCHED_OUT (closed normally) — so a report can tell "worked and closed
 * the day" apart from "showed up, then the day just... stopped."
 *
 * A row qualifies only when ALL of:
 *   - status = 'PUNCHED_IN'
 *   - punch_out_time IS NULL
 *   - attendance_date is BEFORE today's business date
 *
 * Today's own open row is never touched, on purpose — the shift may still
 * be in progress. Only once the business day has actually turned over does
 * yesterday's silence become finalizable. No fixed clock-hour cutoff is
 * used, because the app has no configurable business-day-close time to
 * read one from — "the next business day has begun" is the one boundary
 * that is already authoritative everywhere else in this system.
 *
 * IDEMPOTENT. The UPDATE re-checks status='PUNCHED_IN' in its own WHERE
 * clause, so a row already finalized on an earlier run matches nothing on
 * a later one — running this ten times in a row after the first is ten
 * no-ops, the same discipline ensure-targets.php already follows.
 *
 * Dates are the business day in IST, never the server's — same reasoning
 * as ensure-targets.php: Hostinger runs UTC, and a job reading the
 * server's own date near midnight IST would finalize a day too early.
 *
 * Usage:  php bin/finalize-attendance.php [--dry-run] [--date=YYYY-MM-DD]
 *
 * --date pretends today is that business day — how a missed cron night
 * gets caught up, and how this gets tested without waiting for tomorrow.
 */

require dirname(__DIR__) . '/src/autoload.php';

use App\Core\Config;
use App\Core\Database;
use App\Support\Clock;

Config::load(dirname(__DIR__) . '/.env');

$dryRun = in_array('--dry-run', $argv, true);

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

printf("finalize-attendance  business date %s  (server %s UTC)%s\n\n",
    $today, gmdate('Y-m-d H:i'), $dryRun ? '   [DRY RUN]' : '');

/*
 * Reported, never touched. A PUNCHED_IN row that somehow already carries a
 * punch_out_time is a data inconsistency the app's own punch-out endpoint
 * should never produce (it sets status='PUNCHED_OUT' in the same write),
 * but this script must not silently paper over it by "fixing" it either
 * way. It simply cannot match the finalization query below — which
 * requires punch_out_time IS NULL — and is surfaced here so it gets looked
 * at by a person rather than passing unnoticed.
 */
$anomalies = Database::select(
    "SELECT id, sales_executive_id, attendance_date
       FROM attendance_records
      WHERE status = 'PUNCHED_IN' AND punch_out_time IS NOT NULL AND deleted_at IS NULL"
);

if ($anomalies !== []) {
    printf("WARNING: %d row(s) have status=PUNCHED_IN with a punch_out_time already set. Left untouched — needs manual review:\n",
        count($anomalies));

    foreach ($anomalies as $row) {
        printf("  - %s  executive %s  date %s\n", $row['id'], $row['sales_executive_id'], $row['attendance_date']);
    }

    echo "\n";
}

$candidates = Database::select(
    "SELECT id, sales_executive_id, attendance_date
       FROM attendance_records
      WHERE status = 'PUNCHED_IN'
        AND punch_out_time IS NULL
        AND attendance_date < :today
        AND deleted_at IS NULL
      ORDER BY attendance_date, id",
    ['today' => $today]
);

if ($candidates === []) {
    echo "Nothing to finalize.\n";
    exit(0);
}

$finalized = 0;

foreach ($candidates as $row) {
    printf("  %s executive %-38s date %s\n",
        $dryRun ? 'would finalize' : 'finalizing    ', $row['sales_executive_id'], $row['attendance_date']);

    if ($dryRun) {
        continue;
    }

    /*
     * Re-checked in the WHERE clause, not just trusted from the SELECT
     * above — the same guard the app's own punch-out endpoint already uses
     * against a race, and what makes running this script twice in a row a
     * genuine no-op on the second run rather than one that merely assumes
     * nothing changed in between.
     */
    $updated = Database::update(
        'attendance_records',
        ['status' => 'INCOMPLETE', 'updated_at' => Clock::utc()],
        'id = :id AND status = :status AND punch_out_time IS NULL',
        ['id' => $row['id'], 'status' => 'PUNCHED_IN']
    );

    $finalized += $updated;
}

printf("\n%s %d of %d candidate row(s).\n",
    $dryRun ? 'Would finalize' : 'Finalized', $dryRun ? count($candidates) : $finalized, count($candidates));

exit(0);
