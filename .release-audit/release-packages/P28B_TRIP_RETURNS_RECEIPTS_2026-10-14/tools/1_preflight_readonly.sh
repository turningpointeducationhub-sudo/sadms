#!/usr/bin/env bash
# P28b STEP 1 — PREFLIGHT, READ-ONLY. Run on the server from the uploaded staging copy of this package:
#   cd ~/release_staging/P28B_TRIP_RETURNS_RECEIPTS_2026-10-14 && bash tools/1_preflight_readonly.sh
# Writes nothing. One DB connection. Prints PASS/FAIL/INFO lines only (hashes and counts, no secrets, no names).
# Every PASS/FAIL line must be PASS before going on. Any FAIL = stop (production changed since the package was built).
set -u
APP_ROOT="${APP_ROOT:-$HOME/domains/sadms.shop}"
PKG="$(cd "$(dirname "$0")/.." && pwd)"
fail=0
ok() { if [ "$2" = "yes" ]; then echo "PASS  $1"; else echo "FAIL  $1"; fail=1; fi; }

( cd "$PKG" && sha256sum -c --quiet SHA256SUMS >/dev/null 2>&1 ) && ok "package checksums (SHA256SUMS)" yes || ok "package checksums (SHA256SUMS)" no

# Live backend = the deployed state after P27 (97 src files). Temporary files, not <(...): no /dev/fd on this host.
T1="$(mktemp)"; T2="$(mktemp)"
( cd "$APP_ROOT" && find src -type f -name '*.php' | sort | xargs sha256sum ) | sed 's#  \./#  #' | sort -k2 > "$T1"
sed 's#  \./#  #' "$PKG/backend/EXPECTED_PRODUCTION_SRC.sha256" | sort -k2 > "$T2"
cmp -s "$T1" "$T2" && ok "live src/ = deployed P28a state (99 files)" yes || ok "live src/ = deployed P28a state (99 files)" no
rm -f "$T1" "$T2"
while read -r sum file; do
  f="${file#./}"
  [ "$(sha256sum "$APP_ROOT/$f" | cut -d' ' -f1)" = "$sum" ] && ok "live $f = baseline ${sum:0:16}…" yes || ok "live $f = baseline ${sum:0:16}…" no
done < "$PKG/backend/BASELINE_FILES.sha256"
[ "$(sha256sum "$APP_ROOT/public_html/index.php" | cut -c1-16)" = "52bb17d4e96d2faf" ] && ok "live public_html/index.php = P25 52bb17d4… (not touched by P28b)" yes || ok "live public_html/index.php = P25 52bb17d4… (not touched by P28b)" no

BASEIDX="$(cat "$PKG/frontend/LIVE_INDEX_BEFORE.txt")"
[ "$(sha256sum "$APP_ROOT/public_html/index.html" | cut -c1-16)" = "${BASEIDX:0:16}" ] && ok "live index.html = P28a ${BASEIDX:0:16}…" yes || ok "live index.html = P28a ${BASEIDX:0:16}…" no
expect_new=$(grep -c . "$PKG/frontend/NEW_ASSETS.txt"); new_assets=0; clash=0
while read -r sum file; do
  f="${file#./}"; [ "$f" = "index.html" ] && continue
  if [ -e "$APP_ROOT/public_html/$f" ]; then
    [ "$(sha256sum "$APP_ROOT/public_html/$f" | cut -d' ' -f1)" = "$sum" ] || clash=$((clash+1))
  else new_assets=$((new_assets+1)); fi
done < "$PKG/frontend/UPLOAD_FILES.sha256"
ok "frontend assets: $new_assets new (expected $expect_new), 0 name clashes with different content" "$([ $clash -eq 0 ] && [ $new_assets -eq $expect_new ] && echo yes || echo no)"

php -v | head -1 | grep -q 'PHP 8\.2\.' && ok "PHP 8.2 CLI" yes || ok "PHP 8.2 CLI" no
for f in $(cut -c67- "$PKG/backend/DEPLOY_FILES.sha256" | sed 's#^\./##'); do
  php -l "$PKG/backend/files/$f" >/dev/null 2>&1 && ok "php -l $f (package)" yes || ok "php -l $f (package)" no
done
[ -f "$APP_ROOT/vendor/phpoffice/phpspreadsheet/src/PhpSpreadsheet/Spreadsheet.php" ] && ok "PhpSpreadsheet present in vendor/ (Excel report)" yes || ok "PhpSpreadsheet present in vendor/ (Excel report)" no
free_mb=$(df -Pm "$HOME" | awk 'NR==2{print $4}'); [ "${free_mb:-0}" -gt 1024 ] && ok "free disk > 1 GB (${free_mb} MB)" yes || ok "free disk > 1 GB (${free_mb} MB)" no

php -- "$APP_ROOT" <<'PHP'
<?php
$root = $argv[1]; $env = [];
foreach (file("$root/.env", FILE_IGNORE_NEW_LINES) as $l) { if (preg_match('/^\s*([A-Z0-9_]+)\s*=\s*(.*)$/', $l, $m)) { $env[$m[1]] = trim($m[2], " \t\"'"); } }
$db = new PDO('mysql:host=' . ($env['DB_HOST'] ?? '127.0.0.1') . ';port=' . ($env['DB_PORT'] ?? '3306') . ';dbname=' . $env['DB_NAME'] . ';charset=utf8mb4', $env['DB_USER'], $env['DB_PASS'] ?? '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->exec('SET SESSION TRANSACTION READ ONLY'); $db->beginTransaction();
$one = fn ($s) => $db->query($s)->fetchColumn();
$bad = 0;
$p = function ($label, $ok) use (&$bad) { print(($ok ? 'PASS  ' : 'FAIL  ') . $label . "\n"); $bad += $ok ? 0 : 1; };
$need = ['units', 'order_items', 'vehicle_plans', 'vehicle_plan_orders', 'vehicle_plan_order_items', 'delivery_events', 'delivery_event_items', 'delivery_rejection_returns', 'delivery_return_reconsumptions', 'godowns', 'stock_movements'];
$have = (int) $one("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name IN ('" . implode("','", $need) . "')");
$p('tables P28b reads/extends present (' . $have . ' of ' . count($need) . ')', $have === count($need));
$p('migration ledger has 30 rows and M12 is not applied yet', (int) $one('SELECT COUNT(*) FROM schema_migrations') === 30
    && (int) $one("SELECT COUNT(*) FROM schema_migrations WHERE filename = '2026_10_13_trip_return_expectations.sql'") === 0);
$p('trip_return_expectations does not exist yet', (int) $one("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'trip_return_expectations'") === 0);
$p("delivery_rejection_returns has the pre-M12 definition (disposition RESTOCK/WRITTEN_OFF, key uq_drr_idempotency)",
    $one("SELECT column_type FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'delivery_rejection_returns' AND column_name = 'disposition'") === "enum('RESTOCK','WRITTEN_OFF')"
    && (int) $one("SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'delivery_rejection_returns' AND index_name = 'uq_drr_idempotency'") === 3);
// M12 creates a trigger and a procedure: the account needs TRIGGER and CREATE ROUTINE (or ALL PRIVILEGES) on this DB.
$grants = implode("\n", array_map(fn ($r) => (string) $r[0], $db->query('SHOW GRANTS FOR CURRENT_USER()')->fetchAll(PDO::FETCH_NUM)));
$p('database account may create triggers and procedures (TRIGGER, CREATE ROUTINE or ALL PRIVILEGES)',
    str_contains($grants, 'ALL PRIVILEGES') || (str_contains($grants, 'TRIGGER') && str_contains($grants, 'CREATE ROUTINE')));
$nullSource = (int) $one('SELECT COUNT(*) FROM delivery_rejection_returns WHERE delivery_event_item_id IS NULL');
$p("every existing return record has an attempt line (source_id can be filled for all: $nullSource without)", $nullSource === 0);
foreach (['delivery_rejection_returns' => 'existing return records', 'vehicle_plans' => 'vehicle plans'] as $t => $l) {
    print("INFO  $l: " . (int) $one("SELECT COUNT(*) FROM `$t`") . "\n");
}
print('INFO  vehicle plans DISPATCHED now (completed under P28b will record never-attempted goods): ' . (int) $one("SELECT COUNT(*) FROM vehicle_plans WHERE status = 'DISPATCHED'") . "\n");
// Orders the legacy cancellation exception could ever apply to (only if the owner enables it): still DISPATCHED /
// OUT_FOR_DELIVERY, every vehicle trip completed (i.e. before go-live), nothing delivered, returned or closed.
print('INFO  orders the legacy cancellation exception could apply to (if enabled): ' . (int) $one("SELECT COUNT(*) FROM orders o
    WHERE o.status IN ('DISPATCHED','OUT_FOR_DELIVERY') AND o.deleted_at IS NULL
      AND EXISTS (SELECT 1 FROM vehicle_plan_orders vpo JOIN vehicle_plans vp ON vp.id = vpo.vehicle_plan_id WHERE vpo.order_id = o.id AND vpo.removed_at IS NULL AND vp.dispatched_at IS NOT NULL)
      AND NOT EXISTS (SELECT 1 FROM vehicle_plan_orders vpo JOIN vehicle_plans vp ON vp.id = vpo.vehicle_plan_id WHERE vpo.order_id = o.id AND vpo.removed_at IS NULL AND vp.status <> 'COMPLETED' AND vp.status <> 'CANCELLED')
      AND NOT EXISTS (SELECT 1 FROM delivery_events de WHERE de.order_id = o.id)
      AND NOT EXISTS (SELECT 1 FROM delivery_rejection_returns d WHERE d.order_id = o.id AND d.reversed_at IS NULL)
      AND NOT EXISTS (SELECT 1 FROM partial_delivery_closures c WHERE c.order_id = o.id AND c.reversed_at IS NULL)") . "\n");
print('INFO  vehicle plans COMPLETED before go-live (no backfill): ' . (int) $one("SELECT COUNT(*) FROM vehicle_plans WHERE status = 'COMPLETED'") . "\n");
$db->rollBack();
exit($bad > 0 ? 1 : 0);
PHP
[ $? -eq 0 ] || fail=1
# Legacy never-attempted goods (tools/0, read-only): category A = goods of a pre-P28b trip with no receipt path in P28b.
# A > 0 stops the deployment until the owner has decided how those orders are handled (LEGACY_CANCELLATION_EXCEPTION.md
# §6); proceed only with LEGACY_OPEN_ACKNOWLEDGED=<the number of A orders> once that decision is recorded.
LEG="$(bash "$PKG/tools/0_legacy_unattempted_report_readonly.sh" 2>&1)"; echo "$LEG" | sed 's/^/INFO  legacy report: /'
A_ORDERS="$(echo "$LEG" | sed -n 's/^A  OPEN.*orders \([0-9]*\),.*/\1/p')"
if [ -z "$A_ORDERS" ]; then ok "legacy never-attempted report readable" no
elif [ "$A_ORDERS" = 0 ] || [ "${LEGACY_OPEN_ACKNOWLEDGED:-}" = "$A_ORDERS" ]; then ok "open legacy never-attempted orders: $A_ORDERS$([ "$A_ORDERS" != 0 ] && echo ' (acknowledged per owner decision)')" yes
else ok "open legacy never-attempted orders: $A_ORDERS — owner handling decision required before go-live" no; fi
echo "----"; [ $fail -eq 0 ] && echo "PREFLIGHT: ALL PASS" || { echo "PREFLIGHT: FAILED — do not continue"; exit 1; }
