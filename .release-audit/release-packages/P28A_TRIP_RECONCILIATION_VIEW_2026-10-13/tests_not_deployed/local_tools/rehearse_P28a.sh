#!/usr/bin/env bash
# P28a deployment REHEARSAL — simulated server only (inside sadms-php82-pdf:p22final sharing sadms-p24-db's network;
# database sim_prod_p28a = clone of the synthetic sim_prod). Never run on a real server.
#   /pkg = the package (read-only), /prodtree = production-state api-php (P27 src incl. P25 files + P25 index.php +
#   vendor), /proddist = the live P27 build (0d0b13e4…)
set -u
export HOME=/home/sim APP_ROOT=/home/sim/domains/sadms.shop SIM_SKIP_SSL=1
mkdir -p "$APP_ROOT/public_html" /home/sim/release_staging
cp -a /prodtree/src "$APP_ROOT/src"; cp -a /prodtree/vendor "$APP_ROOT/vendor"; cp -p /prodtree/public_html/index.php "$APP_ROOT/public_html/index.php"
cp -a /proddist/. "$APP_ROOT/public_html/"
printf 'APP_ENV=production\nDB_HOST=127.0.0.1\nDB_PORT=3306\nDB_NAME=sim_prod_p28a\nDB_USER=root\nDB_PASS=\nJWT_SECRET=rehearsal-only-0000000000000000000000\n' > "$APP_ROOT/.env"
cp -a /pkg /home/sim/release_staging/P28A; cd /home/sim/release_staging/P28A
h() { sha256sum "$APP_ROOT/$1" | cut -c1-16; }
step() { echo; echo "===== $*"; }
# Route probe through the app's own front controller: the new route answers 401 (registered, needs sign-in);
# without P28a the same path is an unknown route.
PROBE_PORT=8100
probe() {
  PROBE_PORT=$((PROBE_PORT + 1))   # a fresh server per probe, so an earlier one can never answer with old code
  (cd "$APP_ROOT/public_html" && exec php -S 127.0.0.1:$PROBE_PORT index.php >/dev/null 2>&1) & PID=$!; sleep 1
  PROBE_PORT=$PROBE_PORT php -r '$p=getenv("PROBE_PORT"); $c=stream_context_create(["http"=>["ignore_errors"=>true]]); $b=file_get_contents("http://127.0.0.1:$p/api/v1/vehicle-plans/00000000-0000-4000-8000-000000000000/stock-reconciliation",false,$c); preg_match("#HTTP/\S+ (\d+)#",$http_response_header[0],$m); file_get_contents("http://127.0.0.1:$p/api/v1/vehicle-plans/00000000-0000-4000-8000-000000000000/stock-reconciliation/report.xlsx",false,$c); preg_match("#HTTP/\S+ (\d+)#",$http_response_header[0],$m3); file_get_contents("http://127.0.0.1:$p/api/v1/orders",false,$c); preg_match("#HTTP/\S+ (\d+)#",$http_response_header[0],$m2); printf("probe (port %s): trip route %s | report route %s | /orders %s | %s\n",$p,$m[1],$m3[1],$m2[1],substr((string)$b,0,80));'
  kill $PID 2>/dev/null; wait $PID 2>/dev/null
}
step "probe before deploy (P27 code)"; probe
step "1 preflight";      bash tools/1_preflight_readonly.sh || exit 1
step "5 frontend BEFORE backend must be refused"; bash tools/5_install_frontend.sh && { echo "UNEXPECTED: frontend installed before backend"; exit 1; } || echo "refused as designed"
step "2 backup";         BK=$(bash tools/2_backup_before_release.sh | tail -1) || exit 1; echo "$BK"; ls "$BK"; cat "$BK/business_counts_before.tsv"
step "4 backend";        bash tools/4_install_backend.sh || exit 1
step "4 again must refuse (live files are no longer the baseline / new files exist)"; bash tools/4_install_backend.sh && { echo "UNEXPECTED: reinstalled over P28a"; exit 1; } || echo "refused as designed"
step "probe after backend (P28a code)"; probe
step "5 frontend";       bash tools/5_install_frontend.sh || exit 1
step "6 server check";   bash tools/6_post_deploy_server_check.sh "$BK" || exit 1
step "6 must FAIL if a src file is changed (tamper, then restore)"
cp -p "$APP_ROOT/src/Domain/Stock.php" /tmp/Stock.php.keep; echo "// tamper" >> "$APP_ROOT/src/Domain/Stock.php"
bash tools/6_post_deploy_server_check.sh "$BK" > /tmp/tamper6.txt && { cat /tmp/tamper6.txt; echo "UNEXPECTED: server check passed a changed src file"; exit 1; } || grep -E 'whole live src|SERVER CHECK' /tmp/tamper6.txt
cp -p /tmp/Stock.php.keep "$APP_ROOT/src/Domain/Stock.php"; bash tools/6_post_deploy_server_check.sh "$BK" | grep -E 'whole live src|SERVER CHECK'
step "1 preflight after deploy (expected FAILs: replaced files, new files present, index)"; bash tools/1_preflight_readonly.sh; true
step "9 rollback";       bash tools/9_rollback.sh "$BK" || exit 1
echo "after rollback: index $(h public_html/index.html) routes $(h src/routes.php) new service present: $([ -e "$APP_ROOT/src/Domain/TripStockReconciliationService.php" ] && echo yes || echo no)"
step "probe after rollback (P27 code again)"; probe
step "1 preflight after rollback (expected: every line PASS except the asset line — the rolled-back assets stay on disk)"
bash tools/1_preflight_readonly.sh; true
step "redeploy after rollback: 4, 5, 6"; bash tools/4_install_backend.sh && bash tools/5_install_frontend.sh && bash tools/6_post_deploy_server_check.sh "$BK" || exit 1
step "probe after redeploy"; probe
echo; echo "REHEARSAL COMPLETE"
