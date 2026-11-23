#!/usr/bin/env bash
# P28d deployment + migration + emergency-bypass + recovery REHEARSAL — simulated server only (inside
# sadms-php82-pdf:p22final sharing sadms-p24-db's network; database sim_prod_p28d = clone of the fictional sim_prod_p28c,
# which is in the deployed P28c state: M12 + M13, ledger 32, control ACTIVE/DISABLED). Never run on a server.
#   /pkg = P28d package, /pkgc1 = P28c1 package, /pkgc = P28c package (staged, for step 8), /pkgb1 /pkgb /pkga, /p27dist,
#   /src = P28c src (100 files), /vendor, /indexphp = P25 index.php        (all read-only)
set -u
export HOME=/home/sim APP_ROOT=/home/sim/domains/sadms.shop SITE_URL=http://127.0.0.1:8300 SIM_SKIP_SSL=1
P=$APP_ROOT/public_html; DB=sim_prod_p28d
mkdir -p "$P" /home/sim/release_staging
cp -a /src "$APP_ROOT/src"; cp -a /vendor "$APP_ROOT/vendor"; cp -p /indexphp "$P/index.php"
cp -a /p27dist/. "$P/"; cp -a /pkga/frontend/dist/. "$P/"; cp -a /pkgb/frontend/dist/. "$P/"; cp -a /pkgb1/frontend/dist/. "$P/"; cp -a /pkgc/frontend/dist/. "$P/"; chmod -R a+rX "$P"
printf "APP_ENV=production\nDB_HOST=127.0.0.1\nDB_PORT=3306\nDB_NAME=$DB\nDB_USER=root\nDB_PASS=\nJWT_SECRET=rehearsal-only-0000000000000000000000\nCORS_ORIGIN=http://127.0.0.1:8300\n" > "$APP_ROOT/.env"
for x in "pkg P28D_LOADING_CONFIRMATION_2026-10-22" "pkgc1 P28C1_RECEIPT_WORDING_PRODUCT_NAME_2026-10-22" "pkgc P28C_TRIP_SHORTAGES_LOSSES_SIGNOFF_2026-10-19"; do
  set -- $x; cp -a "/$1" "/home/sim/release_staging/$2"; chmod -R go-rwx "/home/sim/release_staging/$2"   # owner-only, as after a umask-077 extraction
done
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
uuid() { cat /proc/sys/kernel/random/uuid; }
login() { curl -s -X POST -H 'Content-Type: application/json' -d "{\"identifier\":\"$1\",\"password\":\"Preview-Pass-1\"}" "$SITE_URL/api/v1/auth/login" | php -r 'echo json_decode(stream_get_contents(STDIN), true)["data"]["accessToken"] ?? "";'; }
call() { curl -s -X "$1" -H 'Content-Type: application/json' -H "Authorization: Bearer $2" ${4:+-d "$4"} "$SITE_URL/api/v1$3"; }
code() { curl -s -o /dev/null -w '%{http_code}' -X "$1" -H 'Content-Type: application/json' -H "Authorization: Bearer $2" ${4:+-d "$4"} "$SITE_URL/api/v1$3"; }
jget() { php -r '$d = json_decode(stream_get_contents(STDIN), true); foreach (explode(".", $argv[1]) as $k) { $d = is_array($d) ? ($d[$k] ?? null) : null; } echo is_scalar($d) ? (string) $d : json_encode($d);' "$1"; }
ADM=$(login admin@demo.test); SE=$(login se@demo.test)
RET=$(sql "select id from retailers where is_active = 1 order by code limit 1"); RICE=$(sql "select id from products where is_active = 1 and sku = 'F-RICE' limit 1")
[ -n "$RICE" ] || RICE=$(sql "select id from products where is_active = 1 order by sku limit 1")
VEH=$(sql "select id from vehicles where is_active = 1 order by registration_number limit 1"); DRV=$(sql "select id from drivers where is_active = 1 order by code limit 1"); GD=$(sql "select id from godowns where is_active = 1 limit 1")
TODAY=$(TZ=Asia/Kolkata date +%Y-%m-%d)
# P28c's own records and control values — must be identical at every stage (P28d never touches them)
p28c_fp() { sql "select concat('P28c records/control fingerprint: ', md5(concat_ws('|',(select count(*) from trip_return_shortages),(select count(*) from trip_shortage_withdrawals),(select count(*) from trip_loss_recoveries),(select count(*) from damaged_goods_decisions),(select count(*) from trip_reconciliation_signoffs),(select count(*) from trip_reconciliation_corrections),(select coalesce(group_concat(id,returned_qty,disposition,coalesce(reversed_at,''),coalesce(shortage_id,'') order by id),'') from delivery_rejection_returns),(select coalesce(group_concat(id,expected_qty order by id),'') from trip_return_expectations),(select concat(go_live_at,writes_mode,legacy_cancel_exception) from trip_reconciliation_control where id = 1)))) "; }
newOrder() { local o; o=$(call POST "$SE" /orders "{\"retailerId\":\"$RET\",\"items\":[{\"productId\":\"$RICE\",\"quantity\":\"$1\"}]}" | jget data.id)
  call POST "$ADM" "/orders/$o/status" '{"status":"APPROVED","remarks":"rehearsal"}' >/dev/null; call POST "$ADM" "/orders/$o/status" '{"status":"PACKED","remarks":"rehearsal"}' >/dev/null; echo "$o"; }
newPlan() { local p; p=$(call POST "$ADM" /vehicle-plans "{\"planDate\":\"$TODAY\",\"vehicleId\":\"$VEH\",\"driverId\":\"$DRV\",\"godownId\":\"$GD\",\"orderIds\":[\"$1\"]}" | jget data.id)
  call POST "$ADM" "/vehicle-plans/$p/plan" '{}' >/dev/null; echo "$p"; }

step "start: P28c live (index $(sha256sum $P/index.html | cut -c1-16)); ledger $(sql "select count(*) from schema_migrations"); plans $(sql "select group_concat(concat(status,' ',n)) from (select status, count(*) n from vehicle_plans group by status) x")"
step "fictional plans BEFORE P28d (P28c code): one dispatched (vehicle out), one PLANNED (not dispatched)"
OY=$(newOrder 3); PY=$(newPlan "$OY"); echo "dispatch Y under P28c: $(code POST "$ADM" "/vehicle-plans/$PY/dispatch" '{}')"
OX=$(newOrder 5); PX=$(newPlan "$OX"); echo "plan X PLANNED: $(sql "select concat(plan_number,' ',status) from vehicle_plans where id='$PX'") · plan Y: $(sql "select concat(plan_number,' ',status) from vehicle_plans where id='$PY'")"
cd /home/sim/release_staging/P28D_LOADING_CONFIRMATION_2026-10-22
step "P28d preflight against plain P28c (frontend 107f28e4) — accepted"; bash tools/1_preflight_readonly.sh | grep -E "index.html|PREFLIGHT|PLANNED plans|INFO      "
step "P28c1 first (recommended order): its own tools 1-4"
( cd /home/sim/release_staging/P28C1_RECEIPT_WORDING_PRODUCT_NAME_2026-10-22 && bash tools/1_preflight_readonly.sh | tail -1 && B1=$(bash tools/2_backup_before_release.sh) && bash tools/3_install_frontend.sh "$B1" | tail -1 && bash tools/4_post_deploy_server_check.sh "$B1" | tail -1 )
step "M14 before backup must be REFUSED"; bash tools/3_apply_m14.sh /home/sim/none 2>&1 | tail -1
p28c_fp
step "1 preflight (now over P28c1)"; bash tools/1_preflight_readonly.sh
step "2 backup"; BK=$(bash tools/2_backup_before_release.sh); echo "$BK"; (cd "$BK" && sha256sum -c --quiet BACKUP_SHA256SUMS && echo "BACKUP_SHA256SUMS OK ($(wc -l < BACKUP_SHA256SUMS) files)"); cat "$BK/planned_plans_at_backup.txt"
step "4 backend before M14 must be REFUSED"; bash tools/4_install_backend.sh 2>&1 | tail -1
step "3 M14 (twice: re-runnable)"; bash tools/3_apply_m14.sh "$BK"; bash tools/3_apply_m14.sh "$BK" | tail -2
echo "old P28c code with M14 applied, gate off: plan list $(code GET "$ADM" /vehicle-plans) · trip view of Y $(code GET "$ADM" "/vehicle-plans/$PY/stock-reconciliation")"
step "5 frontend before backend must be REFUSED"; bash tools/5_install_frontend.sh 2>&1 | tail -1
step "4 backend (+ loading gate go-live)"; bash tools/4_install_backend.sh
step "5 frontend"; bash tools/5_install_frontend.sh
step "6 server check"; bash tools/6_post_deploy_server_check.sh "$BK"
step "activation safeguard: a second web server still running the P28c code (from the step-2 backup) cannot dispatch after go-live"
mkdir -p /home/sim/old/public_html && tar -C /home/sim/old -xzf "$BK/src.tar.gz" && cp -a /vendor /home/sim/old/vendor && cp -p /indexphp /home/sim/old/public_html/index.php && cp -p "$APP_ROOT/.env" /home/sim/old/.env
printf '<?php\nrequire "/home/sim/old/public_html/index.php"; return true;\n' > /home/sim/oldrouter.php
(cd /home/sim/old/public_html && exec php -S 127.0.0.1:8301 /home/sim/oldrouter.php >/dev/null 2>&1) & OLDPID=$!; sleep 1
echo "old server runs P28c code: P28d route there -> $(curl -s -o /dev/null -w %{http_code} http://127.0.0.1:8301/api/v1/vehicle-plans/00000000-0000-4000-8000-000000000000/loading-checks) (404 = old code)"
OQ=$(newOrder 2); PQ=$(newPlan "$OQ")
oc() { curl -s -o /dev/null -w '%{http_code}' -X POST -H 'Content-Type: application/json' -H "Authorization: Bearer $ADM" -d "$2" "http://127.0.0.1:8301/api/v1$1"; }
echo "old-code dispatch of PLANNED plan Q: $(oc "/vehicle-plans/$PQ/dispatch" '{}') (expect an error) · old-code generic Dispatched of its order: $(oc "/orders/$OQ/status" '{"status":"DISPATCHED"}') (expect an error)"
echo "after both: Q $(sql "select status from vehicle_plans where id='$PQ'") · order $(sql "select status from orders where id='$OQ'") · SALE $(sql "select count(*) from stock_movements where order_id='$OQ'") · invoices $(sql "select count(*) from invoices where order_id='$OQ'") (expect PLANNED · PACKED · 0 · 0)"
kill $OLDPID 2>/dev/null
p28c_fp

step "6 must FAIL on an unreadable file (600) and on a changed src file"
a=$(head -1 /pkg/frontend/NEW_ASSETS.txt); chmod 600 "$P/$a"; bash tools/6_post_deploy_server_check.sh "$BK" | grep -E "readable|SERVER CHECK"; chmod 644 "$P/$a"
cp -p "$APP_ROOT/src/routes.php" /home/sim/r.keep; echo '// tamper' >> "$APP_ROOT/src/routes.php"; bash tools/6_post_deploy_server_check.sh "$BK" | grep -E "whole live src|SERVER CHECK"; cp -p /home/sim/r.keep "$APP_ROOT/src/routes.php"
step "7 bypass status after deployment (must be OFF)"; bash tools/7_loading_bypass.sh status
step "8 retire the staged P28c code rollback: dry run, apply, restore, apply"
bash tools/8_retire_superseded_rollback_tools.sh; bash tools/8_retire_superseded_rollback_tools.sh --apply | tail -2
ls /home/sim/release_staging/P28C_TRIP_SHORTAGES_LOSSES_SIGNOFF_2026-10-19/tools | grep -E "9_rollback|RETIRED"
bash tools/8_retire_superseded_rollback_tools.sh --restore; bash tools/8_retire_superseded_rollback_tools.sh --apply | tail -1

step "smoke over HTTP (fictional data): plan X was PLANNED before go-live; plan Y was dispatched before go-live"
echo "older tab, dispatch X without a check: $(code POST "$ADM" "/vehicle-plans/$PX/dispatch" '{}') (expect 409) · generic status Dispatched of X's order: $(code POST "$ADM" "/orders/$OX/status" '{"status":"DISPATCHED"}') (expect 409)"
ST=$(call GET "$ADM" "/vehicle-plans/$PX/loading-checks"); V=$(echo "$ST" | jget data.contentVersion); L=$(echo "$ST" | jget data.lines.0.vehiclePlanOrderItemId); PQ=$(echo "$ST" | jget data.lines.0.plannedQty)
echo "loading state of X: gate live $(echo "$ST" | jget data.gate.live) · lines $(echo "$ST" | php -r 'echo count(json_decode(stream_get_contents(STDIN), true)["data"]["lines"]);') · dispatchable $(echo "$ST" | jget data.dispatchable)"
S0=$(sql "select concat(count(*),'/',coalesce(sum(quantity),0)) from stock_movements where order_id='$OX'"); I0=$(sql "select count(*) from invoices where order_id='$OX'")
R=$(call POST "$ADM" "/vehicle-plans/$PX/loading-checks" "{\"idempotencyKey\":\"$(uuid)\",\"basedOnContentVersion\":$V,\"lines\":[{\"vehiclePlanOrderItemId\":\"$L\",\"loadedQty\":\"4\"}]}")
echo "count 4 of $PQ: $(echo "$R" | jget data.activeCheck.label) $(echo "$R" | jget data.activeCheck.result) · stock movements/invoices of the order unchanged: $([ "$(sql "select concat(count(*),'/',coalesce(sum(quantity),0)) from stock_movements where order_id='$OX'")" = "$S0" ] && [ "$(sql "select count(*) from invoices where order_id='$OX'")" = "$I0" ] && echo yes || echo NO)"
echo "dispatch with the SHORT check: $(code POST "$ADM" "/vehicle-plans/$PX/dispatch" "{\"idempotencyKey\":\"$(uuid)\",\"loadingCheckId\":\"$(echo "$R" | jget data.activeCheck.id)\"}") (expect 409)"
R=$(call POST "$ADM" "/vehicle-plans/$PX/loading-checks" "{\"idempotencyKey\":\"$(uuid)\",\"basedOnContentVersion\":$V,\"lines\":[{\"vehiclePlanOrderItemId\":\"$L\",\"loadedQty\":\"$PQ\"}]}"); CK=$(echo "$R" | jget data.activeCheck.id)
K=$(uuid); echo "recount $(echo "$R" | jget data.activeCheck.label) $(echo "$R" | jget data.activeCheck.result) → dispatch: $(code POST "$ADM" "/vehicle-plans/$PX/dispatch" "{\"idempotencyKey\":\"$K\",\"loadingCheckId\":\"$CK\"}") · same key again: $(call POST "$ADM" "/vehicle-plans/$PX/dispatch" "{\"idempotencyKey\":\"$K\",\"loadingCheckId\":\"$CK\"}" | jget data.dispatchReplayed) (replayed) · new key: $(code POST "$ADM" "/vehicle-plans/$PX/dispatch" "{\"idempotencyKey\":\"$(uuid)\",\"loadingCheckId\":\"$CK\"}") (expect 409)"
echo "X after dispatch: $(sql "select concat(status,' / ',loading_evidence) from vehicle_plans where id='$PX'") · SALE movements $(sql "select count(*) from stock_movements where order_id='$OX' and type='SALE'") · invoices $(sql "select count(*) from invoices where order_id='$OX'")"
echo "trip view labels: X '$(call GET "$ADM" "/vehicle-plans/$PX/stock-reconciliation" | jget data.loading.label)' · Y '$(call GET "$ADM" "/vehicle-plans/$PY/stock-reconciliation" | jget data.loading.label)' · Y loading checks $(sql "select count(*) from vehicle_plan_loading_checks where vehicle_plan_id='$PY'") (no backfill)"

step "emergency bypass drill (tools/7): refused without authorisation; enable; dispatch; disable; expiry"
bash tools/7_loading_bypass.sh enable --minutes 5 --reason "rehearsal: loading screen defect" --authorised-by "Demo Owner" --ref "rehearsal call ref 0001" 2>&1 | tail -1
bash tools/7_loading_bypass.sh enable --minutes 1441 --reason "rehearsal: too long" --authorised-by "Demo Owner" --ref "rehearsal call ref 0002" --i-have-owner-authorisation 2>&1 | tail -1
bash tools/7_loading_bypass.sh enable --minutes 5 --reason "rehearsal: loading screen defect" --authorised-by "Demo Owner" --ref "rehearsal call ref 0003" --i-have-owner-authorisation
OZ=$(newOrder 2); PZ=$(newPlan "$OZ")
echo "Z without check, bypass not chosen: $(code POST "$ADM" "/vehicle-plans/$PZ/dispatch" "{\"idempotencyKey\":\"$(uuid)\"}") (expect 409) · chosen explicitly: $(code POST "$ADM" "/vehicle-plans/$PZ/dispatch" "{\"idempotencyKey\":\"$(uuid)\",\"emergencyBypass\":true}") (expect 200)"
echo "Z: $(sql "select concat(status,' / ',loading_evidence) from vehicle_plans where id='$PZ'") · label '$(call GET "$ADM" "/vehicle-plans/$PZ/stock-reconciliation" | jget data.loading.label)' · SALE $(sql "select count(*) from stock_movements where order_id='$OZ' and type='SALE'") · invoices $(sql "select count(*) from invoices where order_id='$OZ'")"
bash tools/7_loading_bypass.sh status | grep -E "bypass:|dispatches|log"
bash tools/7_loading_bypass.sh disable "rehearsal: defect fixed, bypass no longer needed"
bash tools/7_loading_bypass.sh enable --minutes 1 --reason "rehearsal: expiry test window" --authorised-by "Demo Owner" --ref "rehearsal call ref 0004" --i-have-owner-authorisation | head -1
OW=$(newOrder 1); PW=$(newPlan "$OW")
echo "waiting for the 1-minute window to lapse by itself…"; for i in $(seq 1 80); do [ "$(sql "select count(*) from loading_gate_bypass_windows where ended_at is null and expires_at > utc_timestamp(3)")" = 0 ] && break; sleep 1; done
bash tools/7_loading_bypass.sh status | grep -E "bypass:"
echo "W bypass dispatch after expiry: $(code POST "$ADM" "/vehicle-plans/$PW/dispatch" "{\"idempotencyKey\":\"$(uuid)\",\"emergencyBypass\":true}") (expect 409) · W status $(sql "select status from vehicle_plans where id='$PW'")"
bash tools/7_loading_bypass.sh record-expiry
echo "windows: $(sql "select group_concat(concat(ended_reason) order by enabled_at) from loading_gate_bypass_windows") · bypass log rows: $(sql "select count(*) from trip_reconciliation_control_log where field in ('loading_bypass','loading_bypass_used')")"

step "9 code rollback with P28d records: must be REFUSED"; bash tools/9_rollback.sh "$BK" 2>&1 | tail -1
step "9b schema rollback while P28d code is installed: must be REFUSED"; bash tools/9b_rollback_m14.sh 2>&1 | tail -1
echo "M14 rollback SQL with P28d records: $(mariadb -h127.0.0.1 -uroot --skip-ssl $DB < /pkg/migrations/2026_10_22_trip_loading_confirmation.ROLLBACK.sql 2>&1 | tail -1)"

step "no-records case (simulated for the rehearsal only: P28d records removed directly) -> 9, 9b, redeploy"
mariadb -h127.0.0.1 -uroot --skip-ssl $DB -e "SET FOREIGN_KEY_CHECKS=0; UPDATE vehicle_plans SET loading_evidence = NULL, dispatch_loading_check_id = NULL, dispatch_bypass_window_id = NULL; DELETE FROM vehicle_plan_loading_check_lines; DELETE FROM vehicle_plan_loading_checks; DELETE FROM loading_gate_bypass_windows; UPDATE trip_return_expectations SET quantity_basis = 'PLANNED_LOADING_NOT_RECORDED'; SET FOREIGN_KEY_CHECKS=1;"
bash tools/9_rollback.sh "$BK"
echo "after 9: index $(sha256sum $P/index.html | cut -c1-16) (P28c1 1fa2c789 expected) · HTTP / $(curl -s -o /dev/null -w %{http_code} $SITE_URL/) · gate $(sql "select coalesce(loading_gate_go_live_at,'off') from trip_reconciliation_control") · new plan dispatch under P28c code: $(P2=$(newPlan "$(newOrder 1)"); code POST "$ADM" "/vehicle-plans/$P2/dispatch" '{}')"
bash tools/9b_rollback_m14.sh | tail -2
p28c_fp
schema > /home/sim/schema_after_9b.sql
diff -q <(sed 's/ AUTO_INCREMENT=[0-9]*//' "$BK/schema_before_m14.sql") /home/sim/schema_after_9b.sql && echo "schema after 9b IDENTICAL to the backup's pre-M14 schema"
step "redeploy (new backup, M14, backend, frontend, check)"
BK2=$(bash tools/2_backup_before_release.sh); bash tools/3_apply_m14.sh "$BK2" | tail -1; bash tools/4_install_backend.sh | tail -1; bash tools/5_install_frontend.sh | tail -1
bash tools/6_post_deploy_server_check.sh "$BK2" | grep -E "FAIL|SERVER CHECK|loading gate|bypass window|triggers"
p28c_fp
step "file modes of every installed file (staged copy was owner-only)"
( for f in $(cut -c67- /pkg/backend/DEPLOY_FILES.sha256 | sed 's#^\./##'); do stat -c %a "$APP_ROOT/$f"; done; cd "$P" && for f in $(cut -c67- /pkg/frontend/UPLOAD_FILES.sha256 | sed 's#^\./##'); do stat -c %a "$f"; done ) | sort | uniq -c
echo; echo "REHEARSAL COMPLETE"
