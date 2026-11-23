#!/usr/bin/env bash
# P37 deployment + rollback REHEARSAL — simulated server only, starting in the deployed P36 state. Synthetic data only.
set -u
rm -f /dev/fd; [ ! -e /dev/fd ] && echo "host imitation: /dev/fd absent (as on sadms-hostinger)"
export HOME=/home/sim APP_ROOT=/home/sim/domains/sadms.shop SITE_URL=http://127.0.0.1:8300 SIM_SKIP_SSL=1
P=$APP_ROOT/public_html; DB=sim_p37_rehearsal; ST=/home/sim/release_staging; BKS=/home/sim/sadms_release_backups
mkdir -p "$P" $ST $BKS $APP_ROOT/src
cp -a /src/. "$APP_ROOT/src/"; cp -a /vendor "$APP_ROOT/vendor"; cp -p /indexphp "$P/index.php"
cp -a /p36dist/. "$P/"; find "$P" -name '*.map' -delete; chmod -R a+rX "$P"; chmod -R go-w "$APP_ROOT/src"
printf "APP_ENV=production\nDB_HOST=127.0.0.1\nDB_PORT=3306\nDB_NAME=$DB\nDB_USER=sadms_app\nDB_PASS=Rehearsal-App-1\nJWT_SECRET=rehearsal-only-0000000000000000000000\nCORS_ORIGIN=http://127.0.0.1:8300\n" > "$APP_ROOT/.env"
cp -a /pkg "$ST/P37"; chmod -R go-rwx "$ST"
B36=$BKS/pre_p36_20261102_054937Z; mkdir -p $B36; echo x > $B36/BACKUP_SHA256SUMS; touch -d '2026-11-02 05:49' $B36/BACKUP_SHA256SUMS $B36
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
step() { echo; echo "===== $*"; }
idx() { sha256sum $P/index.html | cut -c1-16; }
srcfp() { (cd "$APP_ROOT" && find src -type f -name '*.php' | sort | xargs sha256sum | sha256sum | cut -c1-16); }
dbfp() { sql "SELECT (SELECT COUNT(*) FROM orders),(SELECT COUNT(*) FROM invoices),(SELECT COUNT(*) FROM vehicle_plans),(SELECT COUNT(*) FROM vehicle_plan_orders),(SELECT COUNT(*) FROM stock_movements)"; }
SRC36=$(srcfp); DB0=$(dbfp)
step "start = live P36: index $(idx) · src $(find $APP_ROOT/src -name '*.php' | wc -l) files · ledger $(sql 'select count(*) from schema_migrations') · data counts (orders, invoices, plans, plan orders, stock) $DB0"
cd $ST/P37
step "refusals before the right step: backend without a verified backup, frontend before backend"
mkdir -p /home/sim/notabackup; bash tools/3_install_backend.sh /home/sim/notabackup 2>&1 | tail -1; bash tools/4_install_frontend.sh 2>&1 | tail -1
step "preflight FAILURE = STOP (live index not P36)"; cp -p $P/index.html /home/sim/i.keep; echo '<!-- other -->' >> $P/index.html
bash tools/1_preflight_readonly.sh | grep -E "live index|PREFLIGHT"; echo "P37 backups after the failed preflight: $(ls -d $BKS/pre_p37_* 2>/dev/null | wc -l)"; cp -p /home/sim/i.keep $P/index.html
step "preflight FAILURE = STOP (a replaced file differs from P36)"; F=$APP_ROOT/src/Http/Controllers/VehiclePlanSummaryController.php; cp -p $F /home/sim/f.keep; echo '// other' >> $F
bash tools/1_preflight_readonly.sh | grep -E "VehiclePlanSummaryController|live src|PREFLIGHT"; cp -p /home/sim/f.keep $F
step "preflight FAILURE = STOP (a later release backup exists)"; mkdir -p $BKS/pre_other_later; touch $BKS/pre_other_later/x
bash tools/1_preflight_readonly.sh | grep -E "newer than P36|PREFLIGHT"; rm -rf $BKS/pre_other_later
step "1 preflight"; bash tools/1_preflight_readonly.sh
step "2 backup"; BK=$(bash tools/2_backup_before_release.sh); echo "$BK"
step "3 backend"; bash tools/3_install_backend.sh "$BK"
step "4 frontend"; bash tools/4_install_frontend.sh
step "5 server check (single run)"; bash tools/5_post_deploy_server_check.sh "$BK"
step "data unchanged by the deployment"; echo "before $DB0 | after $(dbfp)"; [ "$DB0" = "$(dbfp)" ] && echo "business counts identical"
step "the new routes answer signed-out with 401, old query parameters still reach the old routes"
for r in /vehicle-plans/eligible-salespersons /reports/vehicle-plan-summary/vehicle-export.xlsx "/vehicle-plans/eligible-orders?salesExecutiveId=x"; do echo "$r -> $(curl -s -o /dev/null -w '%{http_code}' "$SITE_URL/api/v1$r")"; done
step "5 must FAIL on an unreadable asset"; a=$(head -1 /pkg/frontend/NEW_ASSETS.txt); chmod 600 "$P/$a"; bash tools/5_post_deploy_server_check.sh "$BK" | grep -E "readable|SERVER CHECK"; chmod 644 "$P/$a"
step "5 must FAIL if routes.php is not the P37 file"; cp -p $APP_ROOT/src/routes.php /home/sim/r1.keep; echo '// x' >> $APP_ROOT/src/routes.php; bash tools/5_post_deploy_server_check.sh "$BK" | grep -E "routes|SERVER CHECK"; cp -p /home/sim/r1.keep $APP_ROOT/src/routes.php
step "9 guard: --check; refuses another frontend / a newer backup / a routes change (nothing changed)"
bash tools/9_rollback.sh "$BK" --check | tail -1
cp -p $P/index.html /home/sim/i2.keep; echo '<!-- later -->' >> $P/index.html; echo "(a) $(bash tools/9_rollback.sh "$BK" 2>&1 | tail -1)"; cp -p /home/sim/i2.keep $P/index.html
mkdir -p $BKS/pre_p38_later; touch $BKS/pre_p38_later/x; echo "(b) $(bash tools/9_rollback.sh "$BK" 2>&1 | tail -1 | cut -c1-140)"; rm -rf $BKS/pre_p38_later
cp -p $APP_ROOT/src/routes.php /home/sim/r2.keep; echo '// later' >> $APP_ROOT/src/routes.php; echo "(c) $(bash tools/9_rollback.sh "$BK" 2>&1 | tail -1)"; cp -p /home/sim/r2.keep $APP_ROOT/src/routes.php
echo "index still P37: $(idx)"
step "9 ROLLBACK → P36"; bash tools/9_rollback.sh "$BK"
step "after the rollback: src = P36 exactly, index = P36, data unchanged"
echo "src $([ "$(srcfp)" = "$SRC36" ] && echo '= P36 exactly' || echo DIFFERENT) · index $(idx) (7ee514a3) · data $([ "$DB0" = "$(dbfp)" ] && echo unchanged || echo CHANGED)"
step "redeploy P37: 1, 2, 3, 4, 5"; bash tools/1_preflight_readonly.sh | tail -1; BK2=$(bash tools/2_backup_before_release.sh); bash tools/3_install_backend.sh "$BK2" | tail -1
bash tools/4_install_frontend.sh | tail -1; bash tools/5_post_deploy_server_check.sh "$BK2" | tail -1
step "file modes of every installed file"; { (cd "$APP_ROOT" && for f in $(cut -c67- /pkg/backend/DEPLOY_FILES.sha256 | sed 's#^\./##'); do stat -c %a "$f"; done); (cd "$P" && for f in $(cut -c67- /pkg/frontend/UPLOAD_FILES.sha256 | sed 's#^\./##'); do stat -c %a "$f"; done); } | sort | uniq -c
echo; echo "REHEARSAL COMPLETE"
