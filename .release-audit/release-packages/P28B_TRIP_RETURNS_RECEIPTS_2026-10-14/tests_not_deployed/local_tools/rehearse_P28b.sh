#!/usr/bin/env bash
# P28b deployment REHEARSAL — simulated server only (inside sadms-php82-pdf:p22final sharing sadms-p24-db's network;
# database sim_prod_p28b = clone of the synthetic sim_prod). Never run on a real server.
#   /pkga = P28a package, /pkg = P28b package, /pkg26 /pkg27 = deployed P26/P27 packages (all read-only), /prodtree = P27 production-state api-php
#   (P27 src incl. P25 files + P25 index.php + vendor), /proddist = the live P27 build (0d0b13e4…)
# Starts from the P27 state, proves P28b refuses there, installs P28a with its own tools, then rehearses P28b.
set -u
export HOME=/home/sim APP_ROOT=/home/sim/domains/sadms.shop SIM_SKIP_SSL=1
mkdir -p "$APP_ROOT/public_html" /home/sim/release_staging
cp -a /prodtree/src "$APP_ROOT/src"; cp -a /prodtree/vendor "$APP_ROOT/vendor"; cp -p /prodtree/public_html/index.php "$APP_ROOT/public_html/index.php"
cp -a /proddist/. "$APP_ROOT/public_html/"
printf 'APP_ENV=production\nDB_HOST=127.0.0.1\nDB_PORT=3306\nDB_NAME=sim_prod_p28b\nDB_USER=root\nDB_PASS=\nJWT_SECRET=rehearsal-only-0000000000000000000000\n' > "$APP_ROOT/.env"
cp -a /pkga /home/sim/release_staging/P28A_TRIP_RECONCILIATION_VIEW_2026-10-13; cp -a /pkg /home/sim/release_staging/P28B_TRIP_RETURNS_RECEIPTS_2026-10-14
# as on the real server (P28a incident 2026-10-15): the staged P28b copy is owner-only (umask 077 extraction)
chmod -R go-rwx /home/sim/release_staging/P28B_TRIP_RETURNS_RECEIPTS_2026-10-14
# earlier packages as they sit in ~/release_staging on the server (their rollback tools are what step 8 retires)
for d in P22_P23_COMBINED_RELEASE_2026-10-08 P24_TODAY_APPROVED_SALES_2026-10-11 P25_ACCESS_CONTROL_S1_S3_2026-10-12 P26_STOCK_DELIVERY_G2_S5_L02_2026-10-12 P27_CA_EXPORT_TEMPLATE_LAYOUT_2026-10-13; do
  cp -a "/staged/$d" "/home/sim/release_staging/$d"; done
h() { sha256sum "$APP_ROOT/$1" | cut -c1-16; }
step() { echo; echo "===== $*"; }
sql() { mariadb -h127.0.0.1 -uroot --skip-ssl -N sim_prod_p28b -e "$1"; }
schema() { mariadb-dump -h127.0.0.1 -uroot --skip-ssl --no-data --skip-triggers --skip-dump-date sim_prod_p28b delivery_rejection_returns vehicle_plans | sed 's/ AUTO_INCREMENT=[0-9]*//'; }
# Route probe through the app's own front controller: 401 = route registered (needs sign-in); 404 = unknown route.
PROBE_PORT=8200
probe() {
  PROBE_PORT=$((PROBE_PORT + 1))
  (cd "$APP_ROOT/public_html" && exec php -S 127.0.0.1:$PROBE_PORT index.php >/dev/null 2>&1) & PID=$!; sleep 1
  PROBE_PORT=$PROBE_PORT php -r '$p=getenv("PROBE_PORT"); $u="http://127.0.0.1:$p/api/v1/vehicle-plans/00000000-0000-4000-8000-000000000000/stock-reconciliation";
    $st=function($url,$m="GET") { $c=stream_context_create(["http"=>["ignore_errors"=>true,"method"=>$m,"header"=>"Content-Type: application/json","content"=>"{}"]]); @file_get_contents($url,false,$c); preg_match("#HTTP/\S+ (\d+)#",$http_response_header[0]??"",$m2); return $m2[1]??"none"; };
    printf("probe (port %s): trip view %s | receipt POST %s | /orders %s\n",$p,$st($u),$st("$u/receipts","POST"),$st("http://127.0.0.1:$p/api/v1/orders"));'
  kill $PID 2>/dev/null; wait $PID 2>/dev/null
}

step "P27 state: P28b preflight must FAIL (P28a not installed)"
(cd /home/sim/release_staging/P28B_TRIP_RETURNS_RECEIPTS_2026-10-14 && bash tools/1_preflight_readonly.sh > /tmp/pf0.txt) && { cat /tmp/pf0.txt; echo "UNEXPECTED: P28b preflight passed on P27"; exit 1; } || grep -E '^FAIL|PREFLIGHT' /tmp/pf0.txt
step "0 legacy never-attempted report on the P27 state (read-only, no M12)"; (cd /home/sim/release_staging/P28B_TRIP_RETURNS_RECEIPTS_2026-10-14 && bash tools/0_legacy_unattempted_report_readonly.sh --detail)
step "P28b backend on P27 must be refused"; (cd /home/sim/release_staging/P28B_TRIP_RETURNS_RECEIPTS_2026-10-14 && bash tools/4_install_backend.sh) && { echo "UNEXPECTED"; exit 1; } || echo "refused as designed"

step "install P28a with its own tools (1, 2, 4, 5, 6)"
cd /home/sim/release_staging/P28A_TRIP_RECONCILIATION_VIEW_2026-10-13
bash tools/1_preflight_readonly.sh | tail -1 || exit 1
BKA=$(bash tools/2_backup_before_release.sh | tail -1) || exit 1
bash tools/4_install_backend.sh | tail -1 && bash tools/5_install_frontend.sh | tail -1 && bash tools/6_post_deploy_server_check.sh "$BKA" | tail -1 || exit 1
step "probe with P28a (receipt route unknown)"; probe

cd /home/sim/release_staging/P28B_TRIP_RETURNS_RECEIPTS_2026-10-14
step "1 preflight";      bash tools/1_preflight_readonly.sh || exit 1
step "4 backend BEFORE M12 must be refused"; bash tools/4_install_backend.sh && { echo "UNEXPECTED: backend installed without M12"; exit 1; } || echo "refused as designed"
step "5 frontend BEFORE backend must be refused"; bash tools/5_install_frontend.sh && { echo "UNEXPECTED: frontend installed before backend"; exit 1; } || echo "refused as designed"
step "2 backup";         BK=$(bash tools/2_backup_before_release.sh | tail -1) || exit 1; echo "$BK"; ls "$BK"; cat "$BK/business_counts_before.tsv"
schema > /tmp/schema_pre_m12.sql
step "3 M12";            bash tools/3_apply_m12.sh || exit 1
step "3 M12 again (re-runnable, no second ledger row)"; bash tools/3_apply_m12.sh | tail -2 || exit 1
step "probe: P28a code on the M12 schema"; probe
step "4 backend";        bash tools/4_install_backend.sh || exit 1
step "4 again must refuse"; bash tools/4_install_backend.sh && { echo "UNEXPECTED: reinstalled over P28b"; exit 1; } || echo "refused as designed"
step "probe after backend (P28b code)"; probe
step "5 frontend";       bash tools/5_install_frontend.sh || exit 1
step "6 server check";   bash tools/6_post_deploy_server_check.sh "$BK" || exit 1
step "6 must FAIL if a src file is changed (tamper, then restore)"
cp -p "$APP_ROOT/src/Domain/Stock.php" /tmp/Stock.php.keep; echo "// tamper" >> "$APP_ROOT/src/Domain/Stock.php"
bash tools/6_post_deploy_server_check.sh "$BK" > /tmp/tamper6.txt && { cat /tmp/tamper6.txt; echo "UNEXPECTED: server check passed a changed src file"; exit 1; } || grep -E 'whole live src|SERVER CHECK' /tmp/tamper6.txt
cp -p /tmp/Stock.php.keep "$APP_ROOT/src/Domain/Stock.php"; bash tools/6_post_deploy_server_check.sh "$BK" | grep -E 'whole live src|SERVER CHECK'
step "6 must FAIL if an installed file is not readable by the web server (index.html set to 600, then back)"
chmod 600 "$APP_ROOT/public_html/index.html"
bash tools/6_post_deploy_server_check.sh "$BK" > /tmp/mode6.txt && { echo "UNEXPECTED: unreadable file passed"; exit 1; } || grep -E 'readable by the web|SERVER CHECK' /tmp/mode6.txt
chmod 644 "$APP_ROOT/public_html/index.html"; bash tools/6_post_deploy_server_check.sh "$BK" | grep -E 'readable by the web|SERVER CHECK'

step "7 status after deploy (go-live recorded by step 4, writes ACTIVE, exception DISABLED)"; bash tools/7_reconciliation_mode.sh status
step "7 legacy decision: a note is required; enable then disable again (rehearsal only — the owner decides)"
bash tools/7_reconciliation_mode.sh legacy-exception enable "x" && { echo "UNEXPECTED: no-reason change accepted"; exit 1; } || echo "refused as designed"
bash tools/7_reconciliation_mode.sh legacy-exception enable "rehearsal: owner approval ref" | head -1 && bash tools/7_reconciliation_mode.sh legacy-exception disable "rehearsal: back to the default" | head -1
step "P28a's rollback on the P28b state must REFUSE (live files are not P28a; M12 present)"
(cd /home/sim/release_staging/P28A_TRIP_RECONCILIATION_VIEW_2026-10-13 && bash tools/9_rollback.sh "$BKA") && { echo "UNEXPECTED: P28a rollback ran over P28b"; exit 1; } || echo "refused as designed"
echo "still P28b: routes $(h src/routes.php)"

step "simulate a P28b record (REHEARSAL DB ONLY: one synthetic trip marked as completed under P28b)"
sql "SET FOREIGN_KEY_CHECKS=0; INSERT INTO vehicle_plans (id, tenant_id, plan_number, plan_date, vehicle_id, driver_name, driver_phone, vehicle_registration_number, created_by_user_id, status, trip_returns_recorded_at)
     VALUES ('rehearsal-p28b-plan', (SELECT id FROM tenants LIMIT 1), 'VP/REHEARSAL/1', CURDATE(), 'x', 'x', 'x', 'x', 'x', 'COMPLETED', UTC_TIMESTAMP(3)); SET FOREIGN_KEY_CHECKS=1;
     SELECT CONCAT('plans marked: ', COUNT(*)) FROM vehicle_plans WHERE trip_returns_recorded_at IS NOT NULL;"
step "9 rollback without pausing must REFUSE"; bash tools/9_rollback.sh "$BK" && { echo "UNEXPECTED"; exit 1; } || echo "refused as designed"
step "7 pause-all"; bash tools/7_reconciliation_mode.sh pause-all "rehearsal: checking before rollback" | head -1
step "9 rollback with a P28b record must REFUSE even when paused, and the old override is gone"
bash tools/9_rollback.sh "$BK" && { echo "UNEXPECTED"; exit 1; } || echo "refused as designed"
ROLLBACK_AFTER_P28B_RECORDS=1 bash tools/9_rollback.sh "$BK" && { echo "UNEXPECTED: override accepted"; exit 1; } || echo "refused as designed (no override)"
step "9b M12 rollback must REFUSE while the P28b record exists"
bash tools/9b_rollback_m12.sh && { echo "UNEXPECTED: M12 removed with a P28b record"; exit 1; } || echo "refused as designed"
echo "still P28b: routes $(h src/routes.php) index $(h public_html/index.html)"
step "recovery = stay on P28b paused, then resume (the drill with real records is rehearse_recovery_P28b.sh)"; bash tools/7_reconciliation_mode.sh resume "rehearsal: resume" | head -1

step "remove the synthetic record -> the verified no-records case: pause-all, 9, 9b"
sql "DELETE FROM vehicle_plans WHERE id = 'rehearsal-p28b-plan'"
bash tools/7_reconciliation_mode.sh pause-all "rehearsal: no-records rollback" | head -1
bash tools/9_rollback.sh "$BK" || exit 1
sql "SELECT CONCAT('control after code rollback: go-live ', COALESCE(go_live_at, 'not recorded'), ', writes ', writes_mode) FROM trip_reconciliation_control"
step "probe after code rollback (P28a code on M12, receipt route unknown)"; probe
step "P28a server check after code rollback (P28a backup; schema_migrations now +1 = M12 left in place)"
(cd /home/sim/release_staging/P28A_TRIP_RECONCILIATION_VIEW_2026-10-13 && bash tools/6_post_deploy_server_check.sh "$BKA" | grep -vE '^PASS') ; true
bash tools/9b_rollback_m12.sh || exit 1
schema > /tmp/schema_post_rb.sql
cmp -s /tmp/schema_pre_m12.sql /tmp/schema_post_rb.sql && echo "schema after M12 rollback = schema before M12 (delivery_rejection_returns, vehicle_plans): IDENTICAL" || { diff /tmp/schema_pre_m12.sql /tmp/schema_post_rb.sql; echo "UNEXPECTED: schema differs"; exit 1; }
sql "SELECT CONCAT('P28b tables/triggers left: ', (SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name IN ('trip_return_expectations','trip_reconciliation_control','trip_reconciliation_control_log')) + (SELECT COUNT(*) FROM information_schema.triggers WHERE trigger_schema = DATABASE() AND trigger_name = 'trg_drr_source_id'))"
step "P28a server check after full rollback"; (cd /home/sim/release_staging/P28A_TRIP_RECONCILIATION_VIEW_2026-10-13 && bash tools/6_post_deploy_server_check.sh "$BKA" | tail -1)
step "redeploy after rollback: 3, 4 (fresh go-live), 5, 6"; bash tools/3_apply_m12.sh | tail -1 && bash tools/4_install_backend.sh | tail -1 && bash tools/5_install_frontend.sh | tail -1 && bash tools/6_post_deploy_server_check.sh "$BK" || exit 1
step "probe after redeploy"; probe
step "8 retire superseded rollback tools: list, dry run, apply, verify, restore, re-apply"
ST=/home/sim/release_staging
sha_all() { find "$ST" -path "$ST/_P28B_retired_rollback_tools" -prune -o -type f -print | sort | xargs sha256sum; }
cat tools/8_RETIRE_LIST.txt
sha_all > /tmp/staging_before.txt
bash tools/8_retire_superseded_rollback_tools.sh
bash tools/8_retire_superseded_rollback_tools.sh --apply || exit 1
for d in $(ls "$ST"); do echo "$d: $(ls "$ST/$d/tools" 2>/dev/null | grep -i -E 'rollback|RETIRED' | tr '\n' ' ')"; done
echo "archive:"; cat "$ST/_P28B_retired_rollback_tools/RETIRED.sha256"
sha_all > /tmp/staging_after.txt
echo "files changed in staging (expected: only the three renamed scripts + three notes):"; diff /tmp/staging_before.txt /tmp/staging_after.txt | grep '^[<>]' | sed 's#  /home/sim/release_staging/#  #'
for d in P22_P23_COMBINED_RELEASE_2026-10-08 P26_STOCK_DELIVERY_G2_S5_L02_2026-10-12 P27_CA_EXPORT_TEMPLATE_LAYOUT_2026-10-13; do
  echo "$d own SHA256SUMS: $(cd "$ST/$d" && sha256sum -c --quiet SHA256SUMS 2>&1 | grep -v 'WARNING' | tr '\n' ' ' || true)"; done
(cd "$ST/P28A_TRIP_RECONCILIATION_VIEW_2026-10-13" && bash tools/9_rollback.sh "$BKA") 2>&1 | head -1; echo "(P28a rollback after step 8: not runnable)"
step "8 --restore puts them back byte-for-byte, then --apply again (the deployed state)"
bash tools/8_retire_superseded_rollback_tools.sh --restore || exit 1
sha_all > /tmp/staging_restored.txt
cmp -s /tmp/staging_before.txt /tmp/staging_restored.txt && echo "staging after restore = staging before step 8: IDENTICAL" || { diff /tmp/staging_before.txt /tmp/staging_restored.txt; echo "UNEXPECTED"; exit 1; }
bash tools/8_retire_superseded_rollback_tools.sh --apply | tail -1
step "8 refuses when a listed script has different content (tamper a copy, then put it back)"
bash tools/8_retire_superseded_rollback_tools.sh --restore >/dev/null
cp -p "$ST/P26_STOCK_DELIVERY_G2_S5_L02_2026-10-12/tools/9_rollback.sh" /tmp/p26rb.keep; echo "# changed" >> "$ST/P26_STOCK_DELIVERY_G2_S5_L02_2026-10-12/tools/9_rollback.sh"
bash tools/8_retire_superseded_rollback_tools.sh --apply && { echo "UNEXPECTED: applied with a changed script"; exit 1; } || echo "refused as designed"
cp -p /tmp/p26rb.keep "$ST/P26_STOCK_DELIVERY_G2_S5_L02_2026-10-12/tools/9_rollback.sh"
bash tools/8_retire_superseded_rollback_tools.sh --apply | tail -1
bash tools/8_retire_superseded_rollback_tools.sh | tail -1
step "file modes after redeploy (staged copy was owner-only)"
for f in public_html/index.html src/routes.php src/Domain/OrderService.php; do echo "$(stat -c %a "$APP_ROOT/$f") $f"; done
echo "new P28b assets not world-readable: $(cd "$APP_ROOT/public_html" && while read -r a; do [ $(( $(stat -c %a "$a") % 10 & 4 )) -ne 0 ] || echo x; done < /pkg/frontend/NEW_ASSETS.txt | wc -l)"
echo; echo "REHEARSAL COMPLETE"
