#!/usr/bin/env bash
# P29 deployment + rollback REHEARSAL — simulated server only, inside sadms-php82-pdf:p22final sharing sadms-p24-db's network.
# Database sim_prod_p29 = fresh clone of the fictional sim_prod_p28c (read-only source). The simulated server starts in the
# deployed P28c layout, gets P28d installed WITH P28d's OWN package tools (= the exact production baseline), then P29.
# Never run on a server. Mounts (read-only): /pkg = P29 package, /pkgd = P28d package, /pkgc /pkgb1 /pkgb /pkga /p27dist,
# /src = P28c src (100 files), /vendor, /indexphp = P25 index.php.
set -u
export HOME=/home/sim APP_ROOT=/home/sim/domains/sadms.shop SITE_URL=http://127.0.0.1:8300 SIM_SKIP_SSL=1
P=$APP_ROOT/public_html; DB=sim_prod_p29
mkdir -p "$P" /home/sim/release_staging
cp -a /src "$APP_ROOT/src"; cp -a /vendor "$APP_ROOT/vendor"; cp -p /indexphp "$P/index.php"
cp -a /p27dist/. "$P/"; cp -a /pkga/frontend/dist/. "$P/"; cp -a /pkgb/frontend/dist/. "$P/"; cp -a /pkgb1/frontend/dist/. "$P/"; cp -a /pkgc/frontend/dist/. "$P/"; chmod -R a+rX "$P"
printf "APP_ENV=production\nDB_HOST=127.0.0.1\nDB_PORT=3306\nDB_NAME=$DB\nDB_USER=root\nDB_PASS=\nJWT_SECRET=rehearsal-only-0000000000000000000000\nCORS_ORIGIN=http://127.0.0.1:8300\n" > "$APP_ROOT/.env"
for x in "pkg P29_SHOP_ORDER_REPORT_2026-10-23" "pkgd P28D_LOADING_CONFIRMATION_2026-10-22"; do
  set -- $x; cp -a "/$1" "/home/sim/release_staging/$2"; chmod -R go-rwx "/home/sim/release_staging/$2"   # owner-only, as after a umask-077 extraction
done
cat > /home/sim/router.php <<'PHP'
<?php
// CDN imitation (as seen on sadms.shop 2026-10-22): with /home/sim/cdn_self every FIRST request to a URL gets a 307 to the same
// URL (the retry passes through); with /home/sim/cdn_other a 307 to a different URL (must never be followed).
if (is_file('/home/sim/cdn_other')) { header('Location: http://127.0.0.1:8300/elsewhere', true, 307); return true; }
if (is_file('/home/sim/cdn_self')) { @mkdir('/home/sim/cdn_state'); $k = '/home/sim/cdn_state/' . md5($_SERVER['REQUEST_URI']);
  if (!is_file($k)) { touch($k); header('Location: http://127.0.0.1:8300' . $_SERVER['REQUEST_URI'], true, 307); return true; } unlink($k); }
$u = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
// Route-availability imitation for the P29 routes only (/home/sim/emul = "delay <until>" | "flaky <until>" | "down"): answers like
// the application's own 404 (as a worker on the old routes.php would) — delayed, intermittent (~40 %), or permanently.
if (str_starts_with($u, '/api/v1/reports/shop-orders') && is_file('/home/sim/emul')) {
  [$m, $until] = array_pad(explode(' ', trim((string) file_get_contents('/home/sim/emul'))), 2, '0');
  if ($m === 'down' || ($m === 'delay' && time() < (int) $until) || ($m === 'flaky' && time() < (int) $until && random_int(1, 100) <= 40)) {
    http_response_code(404); header('Content-Type: application/json; charset=utf-8');
    echo '{"success":false,"error":{"code":"NOT_FOUND","message":"Route not found (rehearsal imitation: ' . $m . ')"}}'; return true; } }
if (str_starts_with($u, '/api/')) { require __DIR__ . '/domains/sadms.shop/public_html/index.php'; return true; }
$f = __DIR__ . '/domains/sadms.shop/public_html' . $u;
if ($u !== '/' && is_file($f)) { return false; }
header('Content-Type: text/html; charset=utf-8'); readfile(__DIR__ . '/domains/sadms.shop/public_html/index.html'); return true;
PHP
(cd "$P" && PHP_CLI_SERVER_WORKERS=4 exec php -S 127.0.0.1:8300 /home/sim/router.php >/dev/null 2>&1) & sleep 1
sql() { mariadb -h127.0.0.1 -uroot --skip-ssl -N "$DB" -e "$1"; }
step() { echo; echo "===== $*"; }
emul() { case "$1" in off) rm -f /home/sim/emul;; down) echo down > /home/sim/emul;; *) echo "$1 $(( $(date +%s) + $2 ))" > /home/sim/emul;; esac; }   # off | down | delay N | flaky N
cdn() { rm -rf /home/sim/cdn_self /home/sim/cdn_other /home/sim/cdn_state; [ "$1" = off ] || touch "/home/sim/cdn_$1"; }   # self | other | off
login() { curl -s -X POST -H 'Content-Type: application/json' -d "{\"identifier\":\"$1\",\"password\":\"Preview-Pass-1\"}" "$SITE_URL/api/v1/auth/login" | php -r 'echo json_decode(stream_get_contents(STDIN), true)["data"]["accessToken"] ?? "";'; }
call() { curl -s -X "$1" -H 'Content-Type: application/json' -H "Authorization: Bearer $2" ${4:+-d "$4"} "$SITE_URL/api/v1$3"; }
code() { curl -s -o /dev/null -w '%{http_code}' -X "$1" -H 'Content-Type: application/json' ${2:+-H "Authorization: Bearer $2"} ${4:+-d "$4"} "$SITE_URL/api/v1$3"; }
jget() { php -r '$d = json_decode(stream_get_contents(STDIN), true); foreach (explode(".", $argv[1]) as $k) { $d = is_array($d) ? ($d[$k] ?? null) : null; } echo is_scalar($d) ? (string) $d : json_encode($d);' "$1"; }
srcfp() { (cd "$APP_ROOT" && find src -type f -name '*.php' | sort | xargs sha256sum | sha256sum | cut -c1-16); }
# business data P29 must never change (refresh_tokens / login_attempts / audit of sign-ins excluded on purpose)
datafp() { sql "CHECKSUM TABLE orders, order_items, retailers, products, invoices, payments, credit_notes, stock_movements, vehicle_plans, vehicle_plan_loading_checks, trip_reconciliation_control, schema_migrations" | awk '{print $2}' | sha256sum | cut -c1-16; }
schemafp() { mariadb-dump -h127.0.0.1 -uroot --skip-ssl --no-data --skip-dump-date --triggers "$DB" | sed 's/ AUTO_INCREMENT=[0-9]*//' | sha256sum | cut -c1-16; }

step "start: P28c layout (index $(sha256sum $P/index.html | cut -c1-16)); ledger $(sql "select count(*) from schema_migrations")"
step "install the EXACT production baseline with P28d's own package tools (1,2,3,4,5,6)"
cd /home/sim/release_staging/P28D_LOADING_CONFIRMATION_2026-10-22
bash tools/1_preflight_readonly.sh | tail -1; BKD=$(bash tools/2_backup_before_release.sh); bash tools/3_apply_m14.sh "$BKD" | tail -1
bash tools/4_install_backend.sh | tail -1; bash tools/5_install_frontend.sh | tail -1; bash tools/6_post_deploy_server_check.sh "$BKD" | tail -1
echo "baseline now: index $(sha256sum $P/index.html | cut -c1-16) (P28d a8335be9 expected) · routes.php $(sha256sum $APP_ROOT/src/routes.php | cut -c1-16) (6f0b080e expected) · src files $(find $APP_ROOT/src -name '*.php' | wc -l) · ledger $(sql "select count(*) from schema_migrations")"
SRC_P28D=$(srcfp); SCHEMA_P28D=$(schemafp)

step "fictional orders under P28d (Sales Executive places 3, cancels 1) — the data the report will read"
ADM=$(login admin@demo.test); SE=$(login se@demo.test); DRV=$(login drv@demo.test)
RET=$(sql "select id from retailers where is_active = 1 order by code limit 1"); RETNAME=$(sql "select concat(shop_name,' / ',code) from retailers where id='$RET'")
RICE=$(sql "select id from products where is_active = 1 and sku = 'F-RICE' limit 1"); [ -n "$RICE" ] || RICE=$(sql "select id from products where is_active = 1 order by sku limit 1")
for q in 2 3 4; do O=$(call POST "$SE" /orders "{\"retailerId\":\"$RET\",\"items\":[{\"productId\":\"$RICE\",\"quantity\":\"$q\"}]}" | jget data.id); echo "order $(sql "select concat(order_number,' ',status,' ',total_amount) from orders where id='$O'")"; done
echo "cancel the last one (field cancel of PENDING): $(code POST "$SE" "/orders/$O/status" '{"status":"CANCELLED","remarks":"rehearsal"}')"
TODAY=$(TZ=Asia/Kolkata date +%Y-%m-%d); MONTH=${TODAY:0:7}
EXP=$(sql "select concat(count(*),' orders; value excl cancelled/rejected ',coalesce(sum(case when status not in ('CANCELLED','REJECTED') then total_amount end),0),'; cancelled ',sum(status='CANCELLED')) from orders where retailer_id='$RET' and deleted_at is null and order_date >= convert_tz('$MONTH-01 00:00:00','+05:30','+00:00') and order_date < convert_tz(date_add(last_day('$MONTH-01'), interval 1 day),'+05:30','+00:00')")
echo "expected for $RETNAME, month $MONTH (direct SQL): $EXP"

cd /home/sim/release_staging/P29_SHOP_ORDER_REPORT_2026-10-23
step "P29 refusals: frontend before backend, backend before backup"
bash tools/4_install_frontend.sh 2>&1 | tail -1; bash tools/3_install_backend.sh 2>&1 | tail -1
step "preflight FAILURE before any change = STOP (no backup, no rollback): live index.html temporarily not P28d"
cp -p "$P/index.html" /home/sim/idx.keep; cp -p /pkgc/frontend/dist/index.html "$P/index.html"
F0=$(srcfp); bash tools/1_preflight_readonly.sh | grep -E "live index.html|PREFLIGHT"; echo "after the failed preflight: src unchanged $([ "$(srcfp)" = "$F0" ] && echo yes || echo NO) · P29 backups $(ls -d /home/sim/sadms_release_backups/pre_p29_* 2>/dev/null | wc -l) · P29 route $(code GET '' /reports/shop-orders/shops) (404) → stop here, nothing to roll back"
cp -p /home/sim/idx.keep "$P/index.html"
step "CDN imitation: a 307 to ANOTHER url is never followed — preflight must FAIL (nothing changed)"
cdn other; bash tools/1_preflight_readonly.sh | grep -E "not live yet|PREFLIGHT"; cdn off
step "P29 1 preflight (fresh, read-only) — CDN imitation ON (every first request answered 307 to itself)"; cdn self; bash tools/1_preflight_readonly.sh; cdn off
DATA0=$(datafp)
step "P29 2 backup"; BK=$(bash tools/2_backup_before_release.sh); echo "$BK"; (cd "$BK" && sha256sum -c --quiet BACKUP_SHA256SUMS && echo "BACKUP_SHA256SUMS OK ($(wc -l < BACKUP_SHA256SUMS) files)")
step "P29 3 backend — CDN imitation ON + DELAYED route availability (P29 routes answer 404 for the first 12 s)"; cdn self; emul delay 12; bash tools/3_install_backend.sh; echo "step 3 exit=$?"; emul off; cdn off
step "P29 4 frontend (CDN imitation ON)"; cdn self; bash tools/4_install_frontend.sh; cdn off
step "P29 5 server check (CDN imitation ON)"; cdn self; bash tools/5_post_deploy_server_check.sh "$BK"; cdn off

step "smoke over HTTP (fictional data)"
for r in "/reports/shop-orders/shops?search=a" "/reports/shop-orders?shopId=$RET&month=$MONTH" "/reports/shop-orders/summary.xlsx?shopId=$RET&month=$MONTH" "/reports/shop-orders/details.xlsx?shopId=$RET&month=$MONTH"; do
  echo "$(printf '%-60s' "${r%%\?*}") signed out $(code GET '' "$r") · Sales Executive $(code GET "$SE" "$r") · Driver $(code GET "$DRV" "$r") · Super Admin $(code GET "$ADM" "$r")"
done
R=$(call GET "$ADM" "/reports/shop-orders?shopId=$RET&month=$MONTH")
echo "report JSON: $(echo "$R" | jget data.summary.totalOrders) orders; value $(echo "$R" | jget data.summary.orderValue); cancelled $(echo "$R" | jget data.summary.cancelledOrders) (must equal the direct SQL above) · period '$(echo "$R" | jget data.filter.periodLabel)'"
echo "shop lookup by id: $(call GET "$ADM" "/reports/shop-orders/shops?shopId=$RET" | jget data.0.code) · unknown shop report: $(code GET "$ADM" "/reports/shop-orders?shopId=00000000-0000-4000-8000-000000000000") (404) · reversed range: $(code GET "$ADM" "/reports/shop-orders?shopId=$RET&from=$TODAY&to=$MONTH-01") ($( [ "$TODAY" = "$MONTH-01" ] && echo 200 || echo 422) expected)"
for k in summary details; do
  curl -s -D /home/sim/h.txt -o /home/sim/$k.xlsx -H "Authorization: Bearer $ADM" "$SITE_URL/api/v1/reports/shop-orders/$k.xlsx?shopId=$RET&month=$MONTH"
  echo "$k.xlsx: $(grep -i '^content-disposition' /home/sim/h.txt | tr -d '\r') · $(stat -c %s /home/sim/$k.xlsx) bytes"
done
php -r 'require "/vendor/autoload.php"; $b = \PhpOffice\PhpSpreadsheet\IOFactory::load("/home/sim/details.xlsx"); $o = $b->getSheetByName("Orders"); $n = $o->getHighestDataRow() - 1; $v = "0"; for ($r = 2; $r <= $n + 1; $r++) { if ($o->getCell("P$r")->getValue() === "Yes") { $v = bcadd($v, (string) $o->getCell("O$r")->getValue(), 2); } } echo "details.xlsx: sheets " . implode("/", $b->getSheetNames()) . " · Orders rows $n · valued sum $v · Order Items rows " . ($b->getSheetByName("Order Items")->getHighestDataRow() - 1) . "\n";'
echo "P28d still in place: loading-check route signed out $(code GET '' /vehicle-plans/00000000-0000-4000-8000-000000000000/loading-checks) (401) · Super Admin on a real plan $(code GET "$ADM" "/vehicle-plans/$(sql "select id from vehicle_plans order by created_at desc limit 1")/loading-checks") (200) · gate $(sql "select if(loading_gate_go_live_at is null,'OFF','ON') from trip_reconciliation_control where id=1")"
DATA1=$(datafp); echo "business data fingerprint before P29 $DATA0 · after deploy + all report calls $DATA1 → $([ "$DATA0" = "$DATA1" ] && echo UNCHANGED || echo CHANGED)"

step "5 must FAIL on an unreadable file (600) and on a changed src file"
a=$(head -1 /pkg/frontend/NEW_ASSETS.txt); chmod 600 "$P/$a"; bash tools/5_post_deploy_server_check.sh "$BK" | grep -E "readable|SERVER CHECK"; chmod 644 "$P/$a"
cp -p "$APP_ROOT/src/routes.php" /home/sim/r.keep; echo '// tamper' >> "$APP_ROOT/src/routes.php"; bash tools/5_post_deploy_server_check.sh "$BK" | grep -E "whole live src|SERVER CHECK"; cp -p /home/sim/r.keep "$APP_ROOT/src/routes.php"
step "P28d's own server check while P29 is installed (expected FAILs, exactly 4: its routes.php in 'installed backend files', whole src = 102, index.html, HTTP / body)"
(cd /home/sim/release_staging/P28D_LOADING_CONFIRMATION_2026-10-22 && bash tools/6_post_deploy_server_check.sh "$BKD" | grep -E "^FAIL|SERVER CHECK")

step "9 guard: --check is read-only; refuses (changing nothing) when a later/concurrent deployment would be overwritten"
bash tools/9_rollback.sh "$BK" --check | tail -2
F1=$(srcfp); I1=$(sha256sum $P/index.html | cut -c1-16)
cp -p "$APP_ROOT/src/Domain/OrderService.php" /home/sim/os.keep; echo '// later release' >> "$APP_ROOT/src/Domain/OrderService.php"
echo "(a) a later backend change: $(bash tools/9_rollback.sh "$BK" 2>&1 | head -2 | tr '\n' ' ')"; cp -p /home/sim/os.keep "$APP_ROOT/src/Domain/OrderService.php"
cp -p "$P/index.html" /home/sim/idx2.keep; echo '<!-- later frontend -->' >> "$P/index.html"
echo "(b) another frontend: $(bash tools/9_rollback.sh "$BK" 2>&1 | tail -1)"; cp -p /home/sim/idx2.keep "$P/index.html"
mkdir -p /home/sim/sadms_release_backups/pre_p30_later; touch /home/sim/sadms_release_backups/pre_p30_later/x
echo "(c) a newer release backup: $(bash tools/9_rollback.sh "$BK" 2>&1 | tail -1 | cut -c1-140)"; rm -rf /home/sim/sadms_release_backups/pre_p30_later
echo "after the three refusals nothing changed: src $([ "$(srcfp)" = "$F1" ] && echo unchanged || echo CHANGED) · index $([ "$(sha256sum $P/index.html | cut -c1-16)" = "$I1" ] && echo unchanged || echo CHANGED) · P29 route $(code GET '' /reports/shop-orders/shops) (401 = still P29)"
step "9 ROLLBACK to P28d (CDN imitation ON)"; cdn self; bash tools/9_rollback.sh "$BK"; cdn off
echo "after rollback: index $(sha256sum $P/index.html | cut -c1-16) (a8335be9) · routes.php $(sha256sum $APP_ROOT/src/routes.php | cut -c1-16) (6f0b080e) · src fingerprint $([ "$(srcfp)" = "$SRC_P28D" ] && echo '= P28d' || echo DIFFERENT) · schema $([ "$(schemafp)" = "$SCHEMA_P28D" ] && echo '= P28d' || echo DIFFERENT) · business data $([ "$(datafp)" = "$DATA0" ] && echo UNCHANGED || echo CHANGED)"
for r in /reports/shop-orders/shops /reports/shop-orders /reports/shop-orders/summary.xlsx /reports/shop-orders/details.xlsx; do printf '%s %s · ' "$r" "$(code GET "$ADM" "$r?shopId=$RET")"; done; echo "(404 expected)"
echo "P28d after rollback: Super Admin loading checks $(code GET "$ADM" "/vehicle-plans/$(sql "select id from vehicle_plans order by created_at desc limit 1")/loading-checks") (200) · HTTP / $(curl -s -o /dev/null -w %{http_code} $SITE_URL/)"
step "P28d's own server check after the P29 rollback (must be ALL PASS = P28d fully restored)"
(cd /home/sim/release_staging/P28D_LOADING_CONFIRMATION_2026-10-22 && bash tools/6_post_deploy_server_check.sh "$BKD" | grep -E "^FAIL|whole live src|index.html|SERVER CHECK")

step "partial install (step 3 stopped after the two new files, routes.php not yet replaced) → rollback cleans it up"
for f in src/Domain/ShopOrderReportService.php src/Http/Controllers/ShopOrderReportController.php; do cp /pkg/backend/files/$f "$APP_ROOT/$f"; chmod 644 "$APP_ROOT/$f"; done
bash tools/9_rollback.sh "$BK" | grep -E "guard:|removed|Rolled back"; echo "src after: $([ "$(srcfp)" = "$SRC_P28D" ] && echo '= P28d' || echo DIFFERENT)"
step "PERMANENT failure: P29 routes never answer 401 → step 3 must STOP (exit 6; rehearsal timeout 30 s instead of 180 s) → guarded rollback"
bash tools/1_preflight_readonly.sh | tail -1; BK3=$(bash tools/2_backup_before_release.sh); emul down
ROUTE_TIMEOUT=30 bash tools/3_install_backend.sh 2>&1 | grep -E "waiting|not ready|DIAG|STOPPED|answered"; echo "step 3 exit=${PIPESTATUS[0]}"
bash tools/9_rollback.sh "$BK3" --check | tail -1; bash tools/9_rollback.sh "$BK3" | grep -E "guard|restored|removed|404|WARNING|Rolled back"; emul off
echo "after the failed attempt + rollback: src $([ "$(srcfp)" = "$SRC_P28D" ] && echo '= P28d' || echo DIFFERENT) · index $(sha256sum $P/index.html | cut -c1-16) · business data $([ "$(datafp)" = "$DATA0" ] && echo UNCHANGED || echo CHANGED)"
(cd /home/sim/release_staging/P28D_LOADING_CONFIRMATION_2026-10-22 && bash tools/6_post_deploy_server_check.sh "$BKD" | grep -E "^FAIL|SERVER CHECK")
step "redeploy P29 — INTERMITTENT route answers (~40 % 404 for 20 s) must reset the count; then 1, 3, 4, 5"
bash tools/1_preflight_readonly.sh | tail -1; BK2=$(bash tools/2_backup_before_release.sh); emul flaky 20; bash tools/3_install_backend.sh | grep -E "waiting|not ready|reset|answered|STOPPED"; emul off; bash tools/4_install_frontend.sh | tail -1
cdn self; bash tools/5_post_deploy_server_check.sh "$BK2" | grep -E "FAIL|SERVER CHECK"; cdn off
echo "report after redeploy: $(call GET "$ADM" "/reports/shop-orders?shopId=$RET&month=$MONTH" | jget data.summary.totalOrders) orders"
step "file modes of every installed file (staged copy was owner-only)"
( for f in $(cut -c67- /pkg/backend/DEPLOY_FILES.sha256 | sed 's#^\./##'); do stat -c %a "$APP_ROOT/$f"; done; cd "$P" && for f in $(cut -c67- /pkg/frontend/UPLOAD_FILES.sha256 | sed 's#^\./##'); do stat -c %a "$f"; done ) | sort | uniq -c
echo; echo "REHEARSAL COMPLETE"
