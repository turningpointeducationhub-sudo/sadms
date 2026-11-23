#!/usr/bin/env bash
# P28b CODE ROLLBACK — ONLY while NO P28b record exists (verified here), back to the exact P28a files.
#   bash tools/7_reconciliation_mode.sh pause-all "<why>"     (first: stops every P28b write, waits for writes in flight)
#   bash tools/9_rollback.sh <backup-dir-from-step-2>
# Refuses — with no override — once any P28b record exists (an expected return, a receipt recorded by P28b, a damaged-
# held record, a trip completed under P28b). Running the P28a code over such records would hide pending expected
# returns, show damaged goods as "Written off" and remove the dispatched-order cancellation guard. In that case use
# RECOVERY mode instead (RECOVERY.md): pause with tools/7, keep the P28b code and its reads, fix forward.
# Order: index.html first, routes.php first among the backend files. Afterwards the control row is reset (go-live not
# recorded, writes active) so a later redeploy records a fresh go-live; M12 stays (tools/9b_rollback_m12.sh removes it).
set -euo pipefail
APP_ROOT="${APP_ROOT:-$HOME/domains/sadms.shop}"
PKG="$(cd "$(dirname "$0")/.." && pwd)"
BK="${1:?usage: 9_rollback.sh <backup dir>}"

# 1. The database decides first: recovery mode ALL_PAUSED, then zero P28b records.
php -- "$APP_ROOT" <<'PHP'
<?php
$e = [];
foreach (file($argv[1] . '/.env', FILE_IGNORE_NEW_LINES) as $l) { if (preg_match('/^\s*([A-Z0-9_]+)\s*=\s*(.*)$/', $l, $m)) { $e[$m[1]] = trim($m[2], " \t\"'"); } }
$db = new PDO('mysql:host=' . ($e['DB_HOST'] ?? '127.0.0.1') . ';port=' . ($e['DB_PORT'] ?? '3306') . ';dbname=' . $e['DB_NAME'] . ';charset=utf8mb4', $e['DB_USER'], $e['DB_PASS'] ?? '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$mode = $db->query('SELECT writes_mode FROM trip_reconciliation_control WHERE id = 1')->fetchColumn();
if ($mode !== 'ALL_PAUSED') {
    fwrite(fopen('php://stderr', 'w'), "REFUSED: run tools/7_reconciliation_mode.sh pause-all \"<why>\" first (writes are " . var_export($mode, true) . ")\n");
    exit(3);
}
$one = fn (string $q): int => (int) $db->query($q)->fetchColumn();
$exp = $one('SELECT COUNT(*) FROM trip_return_expectations');
$rec = $one("SELECT COUNT(*) FROM delivery_rejection_returns WHERE trip_return_expectation_id IS NOT NULL OR disposition = 'DAMAGED_RECEIVED' OR receipt_batch_id IS NOT NULL OR receiving_godown_id IS NOT NULL");
$plans = $one('SELECT COUNT(*) FROM vehicle_plans WHERE trip_returns_recorded_at IS NOT NULL');
echo "P28b records: expected returns $exp, returns recorded by P28b $rec, trips completed under P28b $plans\n";
if ($exp + $rec + $plans > 0) {
    fwrite(fopen('php://stderr', 'w'), "REFUSED: P28b records exist. A code rollback would hide them and remove the cancellation guard.\n"
        . "Stay on P28b in recovery mode (writes paused, reads and guards intact) and fix forward: see RECOVERY.md.\n");
    exit(4);
}
PHP

# 2. The backup must be the P28a state.
(cd "$BK" && sha256sum -c --quiet BACKUP_SHA256SUMS) || { echo "REFUSED: backup checksum mismatch" >&2; exit 2; }
BASEIDX="$(cat "$PKG/frontend/LIVE_INDEX_BEFORE.txt")"
[ "$(sha256sum "$BK/index.html.bak_before_p28b" | cut -d' ' -f1)" = "$BASEIDX" ] || { echo "REFUSED: backup index is not the P28a build" >&2; exit 2; }
(cd "$BK/replaced_files" && sed 's#  \./#  #' "$PKG/backend/BASELINE_FILES.sha256" | sha256sum -c --quiet) || { echo "REFUSED: backup files are not the P28a baseline" >&2; exit 2; }

# 3. Swap (every P28b write is paused; the P28a code never writes P28b records).
cp -p "$BK/index.html.bak_before_p28b" "$APP_ROOT/public_html/index.html.rb.tmp"; mv -f "$APP_ROOT/public_html/index.html.rb.tmp" "$APP_ROOT/public_html/index.html"
echo "index.html -> $(sha256sum "$APP_ROOT/public_html/index.html" | cut -c1-16)… (expected ${BASEIDX:0:16})"
ORDER="src/routes.php src/Http/Controllers/OrderController.php src/Http/Controllers/TripStockReconciliationController.php src/Http/Controllers/DeliveryReturnController.php src/Domain/OrderService.php src/Domain/VehiclePlanService.php src/Domain/TripStockReconciliationService.php src/Domain/DeliveryReconciliationService.php src/Domain/DeliveryReturnService.php"
for f in $ORDER; do cp -p "$BK/replaced_files/$f" "$APP_ROOT/$f.rb.tmp"; php -l "$APP_ROOT/$f.rb.tmp" >/dev/null; done
for f in $ORDER; do mv -f "$APP_ROOT/$f.rb.tmp" "$APP_ROOT/$f"; echo "restored $f -> $(sha256sum "$APP_ROOT/$f" | cut -c1-16)…"; done
(cd "$APP_ROOT" && sed 's#  \./#  #' "$PKG/backend/BASELINE_FILES.sha256" | sha256sum -c --quiet) || { echo "FAILED: restored files do not match the P28a baseline" >&2; exit 5; }

# 4. Control row back to "never live" (P28a ignores it; a redeploy records a fresh go-live through tools/4).
php -- "$APP_ROOT" "${USER:-unknown}" <<'PHP'
<?php
[$_, $root, $user] = $argv; $e = [];
foreach (file("$root/.env", FILE_IGNORE_NEW_LINES) as $l) { if (preg_match('/^\s*([A-Z0-9_]+)\s*=\s*(.*)$/', $l, $m)) { $e[$m[1]] = trim($m[2], " \t\"'"); } }
$db = new PDO('mysql:host=' . ($e['DB_HOST'] ?? '127.0.0.1') . ';port=' . ($e['DB_PORT'] ?? '3306') . ';dbname=' . $e['DB_NAME'] . ';charset=utf8mb4', $e['DB_USER'], $e['DB_PASS'] ?? '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->beginTransaction();
$c = $db->query('SELECT go_live_at, writes_mode FROM trip_reconciliation_control WHERE id = 1 FOR UPDATE')->fetch(PDO::FETCH_ASSOC);
$db->exec("UPDATE trip_reconciliation_control SET go_live_at = NULL, writes_mode = 'ACTIVE', note = NULL WHERE id = 1");
$log = $db->prepare("INSERT INTO trip_reconciliation_control_log (field, old_value, new_value, note, changed_via) VALUES (:f, :o, :n, 'code rolled back to P28a (no P28b records)', :v)");
$log->execute(['f' => 'go_live_at', 'o' => $c['go_live_at'], 'n' => null, 'v' => 'tools/9_rollback.sh by ' . $user]);
$log->execute(['f' => 'writes_mode', 'o' => $c['writes_mode'], 'n' => 'ACTIVE', 'v' => 'tools/9_rollback.sh by ' . $user]);
$db->commit();
PHP
echo "Rolled back to the P28a files (no P28b record existed). M12 left in place (see tools/9b_rollback_m12.sh)."
