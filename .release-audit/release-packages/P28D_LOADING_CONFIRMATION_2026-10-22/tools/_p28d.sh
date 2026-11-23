# P28d shared helpers (sourced by the tools; never run on its own).
APP_ROOT="${APP_ROOT:-$HOME/domains/sadms.shop}"
PKG="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
PUB="$APP_ROOT/public_html"
SITE_URL="${SITE_URL:-https://sadms.shop}"
fail=0
ok() { if [ "$2" = "yes" ]; then echo "PASS  $1"; else echo "FAIL  $1"; fail=1; fi; }
h16() { sha256sum "$1" | cut -c1-16; }
NEW_FILES="src/Domain/TripLoadingService.php src/Http/Controllers/TripLoadingController.php"
# install order: new files, then the replaced files, routes.php LAST
MODIFIED="src/Domain/OrderService.php src/Domain/VehiclePlanService.php src/Domain/TripStockReconciliationService.php src/Http/Controllers/TripStockReconciliationController.php src/Http/Controllers/VehiclePlanController.php src/routes.php"
M14="2026_10_22_trip_loading_confirmation"
NEW_INDEX="$(grep '  \./index.html$' "$PKG/frontend/UPLOAD_FILES.sha256" | cut -c1-16)"
# accepted live frontends before P28d: P28c (107f28e4) or P28c1 (1fa2c789), whichever is deployed
OLD_INDEXES="$(cut -c1-16 "$PKG/frontend/LIVE_INDEX_BEFORE_ACCEPTED.txt" | tr '\n' ' ')"
is_old_index() { case " $OLD_INDEXES " in *" $1 "*) return 0;; esac; return 1; }
# whole live src/ (PHP files) against an expected list; prints the number of differences
src_diff() { local a b n; a="$(mktemp)"; b="$(mktemp)"
  ( cd "$APP_ROOT" && find src -type f -name '*.php' | sort | xargs sha256sum ) | sed 's#  \./#  #' | sort -k2 > "$a"
  sed 's#  \./#  #' "$1" | sort -k2 > "$b"; n=$(diff "$a" "$b" | grep -c '^[<>]'); rm -f "$a" "$b"; echo "$n"; }
envval() { grep -E "^$1=" "$APP_ROOT/.env" | tail -1 | cut -d= -f2- | sed -e 's/^[[:space:]]*//' -e 's/[[:space:]]*$//' -e "s/^[\"']//" -e "s/[\"']\$//"; }
dbcnf() { local c; c="$(mktemp)"; { echo "[client]"; echo "host=$(envval DB_HOST)"; p="$(envval DB_PORT)"; [ -n "$p" ] && echo "port=$p"; echo "user=$(envval DB_USER)"; echo "password=$(envval DB_PASS)"; [ "${SIM_SKIP_SSL:-0}" = 1 ] && echo "skip-ssl"; } > "$c"; chmod 600 "$c"; echo "$c"; }
# P28d records (any) — the code/schema rollback refuses while one exists
P28D_RECORDS_SQL="SELECT (SELECT COUNT(*) FROM vehicle_plan_loading_checks) + (SELECT COUNT(*) FROM loading_gate_bypass_windows)
  + (SELECT COUNT(*) FROM vehicle_plans WHERE loading_evidence IN ('CONFIRMED','EMERGENCY_BYPASS'))
  + (SELECT COUNT(*) FROM trip_return_expectations WHERE quantity_basis = 'LOADED_CONFIRMED')"
http_get() { local tmp code; tmp="$(mktemp)"; code=$(curl -s -o "$tmp" -w '%{http_code}' --max-time 20 "$1"); echo "$code $(sha256sum "$tmp" | cut -d' ' -f1)"; rm -f "$tmp"; }
# The PLANNED plans that need a loading check after go-live (owner decision 1) — read only.
planned_plans_report() {
php -- "$APP_ROOT" <<'PHP'
<?php
$e = []; foreach (file($argv[1] . '/.env', FILE_IGNORE_NEW_LINES) as $l) { if (preg_match('/^\s*([A-Z0-9_]+)\s*=\s*(.*)$/', $l, $m)) { $e[$m[1]] = trim($m[2], " \t\"'"); } }
$db = new PDO('mysql:host=' . ($e['DB_HOST'] ?? '127.0.0.1') . ';port=' . ($e['DB_PORT'] ?? '3306') . ';dbname=' . $e['DB_NAME'] . ';charset=utf8mb4', $e['DB_USER'], $e['DB_PASS'] ?? '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->exec('SET SESSION TRANSACTION READ ONLY'); $db->beginTransaction();
$rows = $db->query("SELECT vp.plan_number, vp.plan_date, vp.planned_at, (SELECT COUNT(*) FROM vehicle_plan_orders vpo WHERE vpo.vehicle_plan_id = vp.id AND vpo.removed_at IS NULL) AS n
                      FROM vehicle_plans vp WHERE vp.status = 'PLANNED' AND vp.deleted_at IS NULL ORDER BY vp.plan_date, vp.plan_number")->fetchAll(PDO::FETCH_ASSOC);
print('INFO  PLANNED plans (not dispatched) - each needs a real loading check before dispatch once P28d is live: ' . count($rows) . "\n");
foreach ($rows as $r) { printf("INFO      %s  plan date %s  planned %s UTC  orders %d\n", $r['plan_number'], $r['plan_date'], $r['planned_at'] ?? '-', $r['n']); }
print("INFO  Do not dispatch any of them only to avoid the new requirement (owner decision 2026-10-22).\n");
printf("INFO  DRAFT plans: %d · DISPATCHED (out now; stay 'Loading not recorded', no backfill): %d\n",
  $db->query("SELECT COUNT(*) FROM vehicle_plans WHERE status = 'DRAFT' AND deleted_at IS NULL")->fetchColumn(),
  $db->query("SELECT COUNT(*) FROM vehicle_plans WHERE status = 'DISPATCHED' AND deleted_at IS NULL")->fetchColumn());
$db->rollBack();
PHP
}
