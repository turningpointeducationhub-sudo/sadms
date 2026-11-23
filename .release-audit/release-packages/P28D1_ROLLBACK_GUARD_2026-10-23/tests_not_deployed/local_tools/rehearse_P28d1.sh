#!/usr/bin/env bash
# P28D1 REHEARSAL (guarded P28d rollback) — simulated server only, inside sadms-php82-pdf:p22final sharing sadms-p24-db's network.
# Database sim_prod_p28d1 = fresh clone of the fictional sim_prod_p28c (read-only source). P28d is installed with P28d's OWN
# package tools, the guard with P28D1's install tool, P29 with P29's OWN package tools. Never run on a server.
# Mounts (read-only): /pkgd P28d, /pkgd1 P28D1, /pkg29 P29, /pkgc /pkgb1 /pkgb /pkga /p27dist, /src, /vendor, /indexphp.
set -u
export HOME=/home/sim APP_ROOT=/home/sim/domains/sadms.shop SITE_URL=http://127.0.0.1:8300 SIM_SKIP_SSL=1
P=$APP_ROOT/public_html; DB=sim_prod_p28d1; ST=/home/sim/release_staging
mkdir -p "$P" "$ST"
cp -a /src "$APP_ROOT/src"; cp -a /vendor "$APP_ROOT/vendor"; cp -p /indexphp "$P/index.php"
cp -a /p27dist/. "$P/"; cp -a /pkga/frontend/dist/. "$P/"; cp -a /pkgb/frontend/dist/. "$P/"; cp -a /pkgb1/frontend/dist/. "$P/"; cp -a /pkgc/frontend/dist/. "$P/"; chmod -R a+rX "$P"
printf "APP_ENV=production\nDB_HOST=127.0.0.1\nDB_PORT=3306\nDB_NAME=$DB\nDB_USER=root\nDB_PASS=\nJWT_SECRET=rehearsal-only-0000000000000000000000\nCORS_ORIGIN=http://127.0.0.1:8300\n" > "$APP_ROOT/.env"
for x in "pkgd P28D_LOADING_CONFIRMATION_2026-10-22" "pkgd1 P28D1_ROLLBACK_GUARD_2026-10-23" "pkg29 P29_SHOP_ORDER_REPORT_2026-10-23"; do
  set -- $x; cp -a "/$1" "$ST/$2"; chmod -R go-rwx "$ST/$2"   # owner-only, as after a umask-077 extraction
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
step() { echo; echo "===== $*"; }
h16() { sha256sum "$1" | cut -c1-16; }
# everything a refused rollback must leave untouched: every src/ file, every public_html file, the schema, and the data
srcfp() { (cd "$APP_ROOT" && find src -type f | sort | xargs sha256sum | sha256sum | cut -c1-16); }
pubfp() { (cd "$P" && find . -type f | sort | xargs sha256sum | sha256sum | cut -c1-16); }
schemafp() { mariadb-dump -h127.0.0.1 -uroot --skip-ssl --no-data --skip-dump-date --triggers "$DB" | sed 's/ AUTO_INCREMENT=[0-9]*//' | sha256sum | cut -c1-16; }
datafp() { sql "CHECKSUM TABLE orders, order_items, invoices, payments, stock_movements, vehicle_plans, vehicle_plan_loading_checks, loading_gate_bypass_windows, trip_reconciliation_control, trip_reconciliation_control_log, schema_migrations" | awk '{print $2}' | sha256sum | cut -c1-16; }
fp() { echo "src $(srcfp) · public_html $(pubfp) · schema $(schemafp) · data $(datafp)"; }
code() { curl -s -o /dev/null -w '%{http_code}' "$SITE_URL/api/v1$1"; }
G() { (cd "$ST/P28D_LOADING_CONFIRMATION_2026-10-22" && bash tools/9_rollback.sh "$@" 2>&1); echo "exit=$?"; }   # the staged P28d rollback (guarded once installed)
refused() { local before after out; before="$(fp)"; out="$(G "$@")"; after="$(fp)"; echo "$out" | grep -E "REFUSED|exit=" | tail -3 | cut -c1-230
  echo "  unchanged: $([ "$before" = "$after" ] && echo "YES ($after)" || echo "NO — before $before / after $after")"; }

step "start: P28c layout (index $(h16 $P/index.html)); ledger $(sql "select count(*) from schema_migrations")"
step "install P28d with P28d's own package tools (1,2,3,4,5,6)"
cd "$ST/P28D_LOADING_CONFIRMATION_2026-10-22"
bash tools/1_preflight_readonly.sh | tail -1; BKD=$(bash tools/2_backup_before_release.sh); echo "P28d backup $BKD"; bash tools/3_apply_m14.sh "$BKD" | tail -1
bash tools/4_install_backend.sh | tail -1; bash tools/5_install_frontend.sh | tail -1; bash tools/6_post_deploy_server_check.sh "$BKD" | tail -1
SRC_P28D=$(srcfp); echo "P28d live: index $(h16 $P/index.html) · routes $(h16 $APP_ROOT/src/routes.php) · src files $(find $APP_ROOT/src -type f | wc -l) · ledger $(sql "select count(*) from schema_migrations")"

step "P28D1 install tool: dry run, apply, apply again, restore, apply (staging folder only)"
cd "$ST/P28D1_ROLLBACK_GUARD_2026-10-23"; before="$(fp)"
bash tools/1_install_guarded_rollback.sh "$BKD" | head -2
bash tools/1_install_guarded_rollback.sh "$BKD" --apply | grep -E "INSTALLED|guard:|CHECK ONLY|exit"
bash tools/1_install_guarded_rollback.sh "$BKD" --apply | head -1
bash tools/1_install_guarded_rollback.sh "$BKD" --restore; echo "after restore: $(h16 $ST/P28D_LOADING_CONFIRMATION_2026-10-22/tools/9_rollback.sh) (original 4a49b89b expected)"
bash tools/1_install_guarded_rollback.sh "$BKD" --apply | head -1
ls "$ST/P28D_LOADING_CONFIRMATION_2026-10-22/tools/" | grep -E "9_rollback|P28D1"; echo "staged 9_rollback.sh now $(h16 $ST/P28D_LOADING_CONFIRMATION_2026-10-22/tools/9_rollback.sh) · archive: $(cat $ST/_P28D1_superseded_tools/SUPERSEDED.sha256 | cut -c1-16)"
echo "application, schema and data unchanged by the install tool: $([ "$before" = "$(fp)" ] && echo YES || echo NO)"

step "A. P28d only, no records: guarded --check ALLOWS (nothing changed)"
before="$(fp)"; G "$BKD" --check | grep -E "guard:|CHECK ONLY|exit="; echo "  unchanged: $([ "$before" = "$(fp)" ] && echo YES || echo NO)"

step "B. P29 installed with P29's own tools (1-5) on top of P28d"
cd "$ST/P29_SHOP_ORDER_REPORT_2026-10-23"
bash tools/1_preflight_readonly.sh | tail -1; BK29=$(bash tools/2_backup_before_release.sh); echo "P29 backup $BK29"
bash tools/3_install_backend.sh | tail -1; bash tools/4_install_frontend.sh | tail -1; bash tools/5_post_deploy_server_check.sh "$BK29" | tail -1
echo "live: index $(h16 $P/index.html) (P29 97b00049) · routes $(h16 $APP_ROOT/src/routes.php) (05dd55a2) · src files $(find $APP_ROOT/src -type f -name '*.php' | wc -l) PHP"

step "B1. guarded P28d rollback with P29 installed: --check, real run, and real run with --later-releases-rolled-back — all REFUSED, nothing changed"
refused "$BKD" --check
refused "$BKD"
refused "$BKD" --later-releases-rolled-back
echo "gate still live: $(sql "select loading_gate_go_live_at is not null from trip_reconciliation_control where id=1") · P29 route $(code /reports/shop-orders/shops) (401 expected) · P28d route $(code /vehicle-plans/00000000-0000-4000-8000-000000000000/loading-checks) (401)"

step "C. P29 rolled back with ITS OWN tool, then the guarded P28d rollback"
cd "$ST/P29_SHOP_ORDER_REPORT_2026-10-23"; bash tools/9_rollback.sh "$BK29" | tail -1
echo "live after P29 rollback: src $([ "$(srcfp)" = "$SRC_P28D" ] && echo '= P28d' || echo DIFFERENT) · index $(h16 $P/index.html)"
echo "C1. newer P29 backup exists, flag not given:"; refused "$BKD" --check
echo "C2. with --later-releases-rolled-back (check only):"; before="$(fp)"; G "$BKD" --check --later-releases-rolled-back | grep -E "note:|guard:|CHECK ONLY|exit="; echo "  unchanged: $([ "$before" = "$(fp)" ] && echo YES || echo NO)"

step "D. other later-release shapes (flag given) — each REFUSED, nothing changed"
cp -p "$P/index.html" /home/sim/idx.keep; cp -p "$ST/P29_SHOP_ORDER_REPORT_2026-10-23/frontend/dist/index.html" "$P/index.html"
echo "D1. another frontend only (P29's index.html):"; refused "$BKD" --later-releases-rolled-back; cp -p /home/sim/idx.keep "$P/index.html"
sql "INSERT INTO schema_migrations (filename, notes) VALUES ('2026_10_30_later_release.sql', 'rehearsal: a later migration')"
echo "D2. a later migration in the ledger:"; refused "$BKD" --later-releases-rolled-back; sql "DELETE FROM schema_migrations WHERE filename = '2026_10_30_later_release.sql'"
J=$(cd $APP_ROOT && find src -type f ! -name '*.php' | head -1); cp -p "$APP_ROOT/$J" /home/sim/j.keep; echo ' ' >> "$APP_ROOT/$J"
echo "D3. a later change to a non-PHP src file ($J):"; refused "$BKD" --later-releases-rolled-back; cp -p /home/sim/j.keep "$APP_ROOT/$J"
cp -p "$P/index.php" /home/sim/ip.keep; echo '<?php // later' >> "$P/index.php"
echo "D4. public_html/index.php changed:"; refused "$BKD" --later-releases-rolled-back; cp -p /home/sim/ip.keep "$P/index.php"
touch "$APP_ROOT/src/Domain/LaterReleaseService.php"
echo "D5. an extra src file:"; refused "$BKD" --later-releases-rolled-back; rm -f "$APP_ROOT/src/Domain/LaterReleaseService.php"
echo "after D: src $([ "$(srcfp)" = "$SRC_P28D" ] && echo '= P28d' || echo DIFFERENT)"

step "E. existing restriction kept: a P28d record (bypass window via tools/7, rehearsal only) — REFUSED"
cd "$ST/P28D_LOADING_CONFIRMATION_2026-10-22"
bash tools/7_loading_bypass.sh enable --minutes 1 --reason "rehearsal record for the rollback guard" --authorised-by "Demo Owner" --ref "rehearsal ref P28D1" --i-have-owner-authorisation | head -1
refused "$BKD" --later-releases-rolled-back
bash tools/7_loading_bypass.sh disable "rehearsal done, ending the window" | head -1
echo "(rehearsal only: P28d records removed directly to reach the permitted no-records state)"; sql "DELETE FROM loading_gate_bypass_windows; DELETE FROM trip_reconciliation_control_log WHERE field = 'loading_bypass'"

step "F. permitted state (P28d only, no records): the guarded rollback RUNS and restores P28c; then 9b"
SCHEMA_PRE_M14=$(sed 's/ AUTO_INCREMENT=[0-9]*//' "$BKD/schema_before_m14.sql" | sha256sum | cut -c1-16)
G "$BKD" --later-releases-rolled-back | grep -E "guard:|loading gate off|index.html ->|removed|Rolled back|exit="
echo "after: index $(h16 $P/index.html) (P28c 107f28e4 expected) · src PHP $(find $APP_ROOT/src -type f -name '*.php' | wc -l) · gate $(sql "select coalesce(loading_gate_go_live_at,'off') from trip_reconciliation_control where id=1") · P28d route $(code /vehicle-plans/00000000-0000-4000-8000-000000000000/loading-checks) (404 expected)"
bash tools/9b_rollback_m14.sh | tail -2
echo "schema after 9b $([ "$(schemafp)" = "$SCHEMA_PRE_M14" ] && echo 'IDENTICAL to the backup pre-M14 schema' || echo "DIFFERENT ($(schemafp) vs $SCHEMA_PRE_M14)")"

step "G. evidence of the gap: P28d + P29 installed again, then the ORIGINAL (unguarded) P28d tool"
cd "$ST/P28D_LOADING_CONFIRMATION_2026-10-22"; BKD2=$(bash tools/2_backup_before_release.sh); bash tools/3_apply_m14.sh "$BKD2" | tail -1; bash tools/4_install_backend.sh | tail -1; bash tools/5_install_frontend.sh | tail -1
cd "$ST/P29_SHOP_ORDER_REPORT_2026-10-23"; BK29b=$(bash tools/2_backup_before_release.sh); bash tools/3_install_backend.sh | tail -1; bash tools/4_install_frontend.sh | tail -1
echo "guarded tool: $(G "$BKD2" | grep -E "REFUSED" | head -1 | cut -c1-120)"
before="$(fp)"; cd "$ST/P28D_LOADING_CONFIRMATION_2026-10-22"; bash tools/9_rollback.sh.superseded_by_P28D1 "$BKD2" > /home/sim/orig.out 2>&1; rc=$?; tail -4 /home/sim/orig.out; echo "original exit=$rc"
echo "  changed by the ORIGINAL tool: $([ "$before" = "$(fp)" ] && echo NOTHING || echo "YES — before $before / after $(fp)") · gate $(sql "select coalesce(loading_gate_go_live_at,'OFF') from trip_reconciliation_control where id=1") · index $(h16 $P/index.html) · P29 files left: $(ls $APP_ROOT/src/Domain/ShopOrderReportService.php 2>/dev/null | wc -l)"
echo; echo "REHEARSAL COMPLETE"
