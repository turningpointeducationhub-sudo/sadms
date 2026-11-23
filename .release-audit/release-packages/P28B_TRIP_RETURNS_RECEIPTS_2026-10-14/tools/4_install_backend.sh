#!/usr/bin/env bash
# P28b STEP 4 — INSTALL BACKEND, only AFTER step 3 (M12): the new code reads and writes the M12 columns. Run BEFORE step 5.
#   bash tools/4_install_backend.sh
# Nine replaced files, no new file. Verified against their baseline, staged and syntax-checked first, then installed by
# atomic rename: domain services first, controllers next, routes.php LAST.
set -euo pipefail
APP_ROOT="${APP_ROOT:-$HOME/domains/sadms.shop}"
PKG="$(cd "$(dirname "$0")/.." && pwd)"
SRC="$PKG/backend/files"
ORDER="src/Domain/DeliveryReturnService.php src/Domain/DeliveryReconciliationService.php src/Domain/TripStockReconciliationService.php src/Domain/VehiclePlanService.php src/Domain/OrderService.php src/Http/Controllers/DeliveryReturnController.php src/Http/Controllers/TripStockReconciliationController.php src/Http/Controllers/OrderController.php src/routes.php"
cleanup() { for f in $ORDER; do rm -f "$APP_ROOT/$f.p28b.tmp"; done; }
(cd "$SRC" && sha256sum -c --quiet ../DEPLOY_FILES.sha256) || { echo "REFUSED: package backend checksum mismatch" >&2; exit 2; }
php -- "$APP_ROOT" <<'PHP' || { echo "REFUSED: run tools/3_apply_m12.sh first (M12 not found)" >&2; exit 2; }
<?php
$e = [];
foreach (file($argv[1] . '/.env', FILE_IGNORE_NEW_LINES) as $l) { if (preg_match('/^\s*([A-Z0-9_]+)\s*=\s*(.*)$/', $l, $m)) { $e[$m[1]] = trim($m[2], " \t\"'"); } }
$db = new PDO('mysql:host=' . ($e['DB_HOST'] ?? '127.0.0.1') . ';port=' . ($e['DB_PORT'] ?? '3306') . ';dbname=' . $e['DB_NAME'], $e['DB_USER'], $e['DB_PASS'] ?? '');
exit((int) $db->query("SELECT COUNT(*) FROM schema_migrations WHERE filename = '2026_10_13_trip_return_expectations.sql'")->fetchColumn() === 1 ? 0 : 1);
PHP
while read -r want file; do
  f="${file#./}"
  [ "$(sha256sum "$APP_ROOT/$f" | cut -d' ' -f1)" = "$want" ] || { echo "REFUSED: live $f is not the expected baseline" >&2; exit 2; }
done < "$PKG/backend/BASELINE_FILES.sha256"
for f in $ORDER; do
  dst="$APP_ROOT/$f"
  cp -p "$SRC/$f" "$dst.p28b.tmp"; chmod 644 "$dst.p28b.tmp"   # explicit mode: the staged copy may be owner-only (P28a, 2026-10-15)
  [ "$(sha256sum "$dst.p28b.tmp" | cut -d' ' -f1)" = "$(sha256sum "$SRC/$f" | cut -d' ' -f1)" ] || { echo "copy mismatch: $f" >&2; cleanup; exit 3; }
  php -l "$dst.p28b.tmp" >/dev/null || { echo "php -l failed: $f" >&2; cleanup; exit 3; }
done
for f in $ORDER; do mv -f "$APP_ROOT/$f.p28b.tmp" "$APP_ROOT/$f"; echo "installed $f $(date -u +%H:%M:%SZ)"; done
echo "verify:"; (cd "$APP_ROOT" && sed 's#  \./#  #' "$PKG/backend/DEPLOY_FILES.sha256" | sha256sum -c --quiet) && echo "installed files = package"
# P28b go-live cut-off: recorded once, now that the P28b code is live. Trips completed before this moment are
# "pre-P28b" for the legacy cancellation exception; nothing is backfilled. A re-run keeps the first value.
php -- "$APP_ROOT" "${USER:-unknown}" <<'PHP'
<?php
[$_, $root, $user] = $argv; $e = [];
foreach (file("$root/.env", FILE_IGNORE_NEW_LINES) as $l) { if (preg_match('/^\s*([A-Z0-9_]+)\s*=\s*(.*)$/', $l, $m)) { $e[$m[1]] = trim($m[2], " \t\"'"); } }
$db = new PDO('mysql:host=' . ($e['DB_HOST'] ?? '127.0.0.1') . ';port=' . ($e['DB_PORT'] ?? '3306') . ';dbname=' . $e['DB_NAME'] . ';charset=utf8mb4', $e['DB_USER'], $e['DB_PASS'] ?? '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->beginTransaction();
$c = $db->query('SELECT go_live_at FROM trip_reconciliation_control WHERE id = 1 FOR UPDATE')->fetch(PDO::FETCH_ASSOC);
if ($c === false) { fwrite(fopen('php://stderr', 'w'), "control row missing (M12)\n"); exit(3); }
if ($c['go_live_at'] === null) {
    $db->exec('UPDATE trip_reconciliation_control SET go_live_at = UTC_TIMESTAMP(3) WHERE id = 1');
    $db->prepare("INSERT INTO trip_reconciliation_control_log (field, old_value, new_value, note, changed_via) VALUES ('go_live_at', NULL, (SELECT DATE_FORMAT(go_live_at, '%Y-%m-%d %H:%i:%s.%f') FROM trip_reconciliation_control WHERE id = 1), 'P28b backend installed', :v)")
       ->execute(['v' => 'tools/4_install_backend.sh by ' . $user]);
}
$db->commit();
echo 'go-live (UTC) recorded: ' . $db->query('SELECT go_live_at FROM trip_reconciliation_control WHERE id = 1')->fetchColumn() . "\n";
PHP
