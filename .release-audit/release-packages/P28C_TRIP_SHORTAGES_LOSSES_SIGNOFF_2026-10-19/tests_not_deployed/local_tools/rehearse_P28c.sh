#!/usr/bin/env bash
# P28c deployment + migration + recovery REHEARSAL — simulated server only (inside sadms-php82-pdf:p22final sharing
# sadms-p24-db's network; database sim_prod_p28c = clone of the fictional P28b1 rehearsal DB, which holds real P28b
# records: 2 returns incl. 1 damaged held, 1 expected-back row, M12, control row ACTIVE/DISABLED). Never run on a server.
#   /pkg = P28c package, /pkgb = P28b package (staged, for step 8), /pkgb1 /pkga = P28b1/P28a packages, /p27dist,
#   /src = P28b src (99 files), /vendor, /indexphp = P25 index.php        (all read-only)
set -u
export HOME=/home/sim APP_ROOT=/home/sim/domains/sadms.shop SITE_URL=http://127.0.0.1:8300 SIM_SKIP_SSL=1
P=$APP_ROOT/public_html; DB=sim_prod_p28c
mkdir -p "$P" /home/sim/release_staging
cp -a /src "$APP_ROOT/src"; cp -a /vendor "$APP_ROOT/vendor"; cp -p /indexphp "$P/index.php"
cp -a /p27dist/. "$P/"; cp -a /pkga/frontend/dist/. "$P/"; cp -a /pkgb/frontend/dist/. "$P/"; cp -a /pkgb1/frontend/dist/. "$P/"; chmod -R a+rX "$P"
printf "APP_ENV=production\nDB_HOST=127.0.0.1\nDB_PORT=3306\nDB_NAME=$DB\nDB_USER=root\nDB_PASS=\nJWT_SECRET=rehearsal-only-0000000000000000000000\nCORS_ORIGIN=http://127.0.0.1:8300\n" > "$APP_ROOT/.env"
cp -a /pkg /home/sim/release_staging/P28C; chmod -R go-rwx /home/sim/release_staging/P28C   # owner-only, as after a umask-077 extraction
cp -a /pkgb /home/sim/release_staging/P28B_TRIP_RETURNS_RECEIPTS_2026-10-14
cat > /home/sim/router.php <<'PHP'
<?php
$u = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (str_starts_with($u, '/api/')) { require __DIR__ . '/domains/sadms.shop/public_html/index.php'; return true; }
$f = __DIR__ . '/domains/sadms.shop/public_html' . $u;
if ($u !== '/' && is_file($f)) { return false; }
header('Content-Type: text/html; charset=utf-8'); readfile(__DIR__ . '/domains/sadms.shop/public_html/index.html'); return true;
PHP
(cd "$P" && PHP_CLI_SERVER_WORKERS=4 exec php -S 127.0.0.1:8300 /home/sim/router.php >/dev/null 2>&1) & sleep 1
sql() { mariadb -h127.0.0.1 -uroot --skip-ssl -N "$DB" -e "$1"; }
schema() { mariadb-dump -h127.0.0.1 -uroot --skip-ssl --no-data --skip-dump-date --triggers "$DB" | sed 's/ AUTO_INCREMENT=[0-9]*//'; }
step() { echo; echo "===== $*"; }
cd /home/sim/release_staging/P28C
api() { curl -s -X "$1" -H 'Content-Type: application/json' -H "Authorization: Bearer $TOK" ${3:+-d "$3"} "$SITE_URL/api/v1$2"; }
code() { curl -s -o /dev/null -w '%{http_code}' -X "$1" -H 'Content-Type: application/json' -H "Authorization: Bearer $TOK" ${3:+-d "$3"} "$SITE_URL/api/v1$2"; }
uuid() { cat /proc/sys/kernel/random/uuid; }

step "start: P28b + P28b1 live; P28b records $(sql "select count(*) from delivery_rejection_returns") returns, $(sql "select count(*) from trip_return_expectations") expected-back; ledger $(sql "select count(*) from schema_migrations")"
step "M13 before backup must be REFUSED"; bash tools/3_apply_m13.sh /home/sim/none 2>&1 | tail -1
step "1 preflight"; bash tools/1_preflight_readonly.sh
step "2 backup"; BK=$(bash tools/2_backup_before_release.sh); echo "$BK"; (cd "$BK" && sha256sum -c --quiet BACKUP_SHA256SUMS && echo "BACKUP_SHA256SUMS OK ($(wc -l < BACKUP_SHA256SUMS) files)")
step "4 backend before M13 must be REFUSED"; bash tools/4_install_backend.sh 2>&1 | tail -1
step "3 M13 (twice: re-runnable)"; bash tools/3_apply_m13.sh "$BK"; bash tools/3_apply_m13.sh "$BK" | tail -2
step "5 frontend before backend must be REFUSED"; bash tools/5_install_frontend.sh 2>&1 | tail -1
step "4 backend"; bash tools/4_install_backend.sh
step "5 frontend"; bash tools/5_install_frontend.sh
step "6 server check"; bash tools/6_post_deploy_server_check.sh "$BK"
step "6 must FAIL on an unreadable file (600) and on a changed src file"
a=$(head -1 /pkg/frontend/NEW_ASSETS.txt); chmod 600 "$P/$a"; bash tools/6_post_deploy_server_check.sh "$BK" | grep -E "readable|SERVER CHECK"; chmod 644 "$P/$a"
cp -p "$APP_ROOT/src/routes.php" /home/sim/r.keep; echo '// tamper' >> "$APP_ROOT/src/routes.php"; bash tools/6_post_deploy_server_check.sh "$BK" | grep -E "whole live src|SERVER CHECK"; cp -p /home/sim/r.keep "$APP_ROOT/src/routes.php"
step "7 status (unchanged P28b control)"; bash tools/7_reconciliation_mode.sh status | head -3
step "8 retire the staged P28b code rollback: dry run, apply, restore, apply"
bash tools/8_retire_superseded_rollback_tools.sh; bash tools/8_retire_superseded_rollback_tools.sh --apply | tail -2
ls /home/sim/release_staging/P28B_TRIP_RETURNS_RECEIPTS_2026-10-14/tools | grep -E "9_rollback|RETIRED"
bash tools/8_retire_superseded_rollback_tools.sh --restore; bash tools/8_retire_superseded_rollback_tools.sh --apply | tail -1

step "smoke over HTTP (fictional data): sign in, Write Off refused, shortage -> loss, sign-off blocked/allowed"
TOK=$(curl -s -X POST -H 'Content-Type: application/json' -d '{"identifier":"admin@demo.test","password":"Preview-Pass-1"}' "$SITE_URL/api/v1/auth/login" | php -r 'echo json_decode(stream_get_contents(STDIN), true)["data"]["accessToken"] ?? "";')
PA=$(sql "select vehicle_plan_id from trip_return_expectations limit 1")
EI=$(sql "select dei.id from delivery_event_items dei join delivery_events de on de.id=dei.delivery_event_id where de.vehicle_plan_id='$PA' and dei.rejected_qty>0 limit 1")
OA=$(sql "select de.order_id from delivery_event_items dei join delivery_events de on de.id=dei.delivery_event_id where dei.id='$EI'")
TRE=$(sql "select id from trip_return_expectations where vehicle_plan_id='$PA' limit 1")
echo "trip read model: $(code GET /vehicle-plans/$PA/stock-reconciliation) · legacy=$(api GET /vehicle-plans/$PA/stock-reconciliation | php -r 'echo json_encode(json_decode(stream_get_contents(STDIN), true)["data"]["reconciliation"]["legacy"] ?? null);')"
echo "order-level Write Off: $(code POST /orders/$OA/delivery-reconciliation/returns "{\"reason\":\"x\",\"idempotencyKey\":\"$(uuid)\",\"items\":[{\"deliveryEventItemId\":\"$EI\",\"returnQty\":\"1\",\"disposition\":\"WRITTEN_OFF\"}]}") (expect 422)"
echo "declare 1 on the attempt line: $(code POST /vehicle-plans/$PA/stock-reconciliation/shortages "{\"idempotencyKey\":\"$(uuid)\",\"lines\":[{\"sourceType\":\"ATTEMPT_LINE\",\"sourceId\":\"$EI\",\"qty\":\"1\",\"driverExplanation\":\"bag fell\",\"adminReason\":\"vehicle being searched\"}]}")"
SH=$(sql "select id from trip_return_shortages limit 1")
echo "approve 1: $(code POST /vehicle-plans/$PA/stock-reconciliation/losses "{\"idempotencyKey\":\"$(uuid)\",\"reason\":\"searched, not found anywhere\",\"confirm\":true,\"lines\":[{\"shortageId\":\"$SH\",\"qty\":\"1\"}]}")"
echo "sign-off while goods still out: $(code POST /vehicle-plans/$PA/stock-reconciliation/sign-off "{\"idempotencyKey\":\"$(uuid)\",\"confirm\":true}") (expect 409)"
echo "P28c records now: $(sql "$(. tools/_p28c.sh; echo "$P28C_RECORDS_SQL")")"

step "recovery-mode drill (P28b tool 7)"
bash tools/7_reconciliation_mode.sh pause-receipts "rehearsal drill: receipts paused" >/dev/null
echo "RECEIPTS_PAUSED: declare 1 more $(code POST /vehicle-plans/$PA/stock-reconciliation/shortages "{\"idempotencyKey\":\"$(uuid)\",\"lines\":[{\"sourceType\":\"EXPECTATION\",\"sourceId\":\"$TRE\",\"qty\":\"1\",\"driverExplanation\":\"not reached\",\"adminReason\":\"checking with driver\"}]}") (expect 200) · recovery $(code POST /vehicle-plans/$PA/stock-reconciliation/recoveries "{\"idempotencyKey\":\"$(uuid)\",\"lossFactId\":\"$(sql "select id from delivery_rejection_returns where shortage_id is not null limit 1")\",\"saleableQty\":\"1\",\"damagedQty\":\"0\",\"reason\":\"found at the godown\"}") (expect 409) · sign-off $(code POST /vehicle-plans/$PA/stock-reconciliation/sign-off "{\"idempotencyKey\":\"$(uuid)\",\"confirm\":true}") (expect 409)"
bash tools/7_reconciliation_mode.sh pause-all "rehearsal drill: all paused" >/dev/null
echo "ALL_PAUSED: approve $(code POST /vehicle-plans/$PA/stock-reconciliation/losses "{\"idempotencyKey\":\"$(uuid)\",\"reason\":\"searched, not found anywhere\",\"confirm\":true,\"lines\":[{\"shortageId\":\"$(sql "select id from trip_return_shortages order by created_at desc limit 1")\",\"qty\":\"1\"}]}") (expect 409) · read $(code GET /vehicle-plans/$PA/stock-reconciliation) · Excel $(code GET /vehicle-plans/$PA/stock-reconciliation/report.xlsx)"
step "9 code rollback with P28c records: must be REFUSED (all paused)"; bash tools/9_rollback.sh "$BK" 2>&1 | tail -2
step "9b schema rollback while P28c code is installed: must be REFUSED"; bash tools/9b_rollback_m13.sh 2>&1 | tail -1
echo "M13 rollback SQL with P28c records: $(mariadb -h127.0.0.1 -uroot --skip-ssl $DB < /pkg/migrations/2026_10_19_trip_shortages_losses_signoff.ROLLBACK.sql 2>&1 | tail -1)"

step "no-records case (simulated for the rehearsal only: P28c records removed directly) -> 9, 9b, redeploy"
mariadb -h127.0.0.1 -uroot --skip-ssl $DB -e "SET FOREIGN_KEY_CHECKS=0; DELETE FROM trip_shortage_withdrawals; DELETE FROM damaged_goods_decisions; DELETE FROM trip_loss_recoveries; DELETE FROM trip_reconciliation_corrections; DELETE FROM trip_reconciliation_signoffs; DELETE FROM delivery_rejection_returns WHERE shortage_id IS NOT NULL; DELETE FROM trip_return_shortages; UPDATE vehicle_plans SET stock_reconciled_at = NULL, stock_reconciled_by_user_id = NULL; SET FOREIGN_KEY_CHECKS=1;"
bash tools/9_rollback.sh "$BK"
echo "after 9: index $(sha256sum $P/index.html | cut -c1-16) · HTTP / $(curl -s -o /dev/null -w %{http_code} $SITE_URL/) · trip view $(code GET /vehicle-plans/$PA/stock-reconciliation)"
bash tools/9b_rollback_m13.sh | tail -2
schema > /home/sim/schema_after_9b.sql
diff -q <(sed 's/ AUTO_INCREMENT=[0-9]*//' "$BK/schema_before_m13.sql") /home/sim/schema_after_9b.sql && echo "schema after 9b IDENTICAL to the backup's pre-M13 schema"
bash tools/7_reconciliation_mode.sh resume "rehearsal: resumed after rollback" >/dev/null 2>&1 || true
step "redeploy (new backup, M13, backend, frontend, check)"
BK2=$(bash tools/2_backup_before_release.sh); bash tools/3_apply_m13.sh "$BK2" | tail -1; bash tools/4_install_backend.sh | tail -1; bash tools/5_install_frontend.sh | tail -1
bash tools/6_post_deploy_server_check.sh "$BK2" | tail -4
step "file modes of every installed file (staged copy was owner-only)"
( for f in $(cut -c67- /pkg/backend/DEPLOY_FILES.sha256 | sed 's#^\./##'); do stat -c %a "$APP_ROOT/$f"; done; cd "$P" && for f in $(cut -c67- /pkg/frontend/UPLOAD_FILES.sha256 | sed 's#^\./##'); do stat -c %a "$f"; done ) | sort | uniq -c
echo; echo "REHEARSAL COMPLETE"
