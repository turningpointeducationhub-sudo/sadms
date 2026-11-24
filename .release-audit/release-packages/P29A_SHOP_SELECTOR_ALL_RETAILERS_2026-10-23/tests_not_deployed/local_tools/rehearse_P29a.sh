#!/usr/bin/env bash
# P29a deployment + rollback REHEARSAL — simulated server only, inside sadms-php82-pdf:p22final sharing sadms-p24-db's network.
# Database sim_prod_p29a = fresh clone of the fictional sim_prod_p28c (read-only source). The simulated server starts in the
# deployed P28c layout; P28d and then P29 are installed WITH THEIR OWN package tools (= the exact production baseline), then
# P29a. Never run on a server. Mounts (read-only): /pkg = P29a, /pkg29 = P29, /pkgd = P28d, /pkgc /pkgb1 /pkgb /pkga /p27dist,
# /src = P28c src (100 files), /vendor, /indexphp = P25 index.php.
set -u
export HOME=/home/sim APP_ROOT=/home/sim/domains/sadms.shop SITE_URL=http://127.0.0.1:8300 SIM_SKIP_SSL=1
P=$APP_ROOT/public_html; DB=sim_prod_p29a; ST=/home/sim/release_staging
mkdir -p "$P" $ST
cp -a /src "$APP_ROOT/src"; cp -a /vendor "$APP_ROOT/vendor"; cp -p /indexphp "$P/index.php"
cp -a /p27dist/. "$P/"; cp -a /pkga/frontend/dist/. "$P/"; cp -a /pkgb/frontend/dist/. "$P/"; cp -a /pkgb1/frontend/dist/. "$P/"; cp -a /pkgc/frontend/dist/. "$P/"; chmod -R a+rX "$P"
printf "APP_ENV=production\nDB_HOST=127.0.0.1\nDB_PORT=3306\nDB_NAME=$DB\nDB_USER=root\nDB_PASS=\nJWT_SECRET=rehearsal-only-0000000000000000000000\nCORS_ORIGIN=http://127.0.0.1:8300\n" > "$APP_ROOT/.env"
for x in "pkg P29A_SHOP_SELECTOR_ALL_RETAILERS_2026-10-23" "pkg29 P29_SHOP_ORDER_REPORT_2026-10-23" "pkgd P28D_LOADING_CONFIRMATION_2026-10-22"; do
  set -- $x; cp -a "/$1" "$ST/$2"; chmod -R go-rwx "$ST/$2"   # owner-only, as after a umask-077 extraction
done
cat > /home/sim/router.php <<'PHP'
<?php
// CDN imitation (as seen on sadms.shop): /home/sim/cdn_self → every FIRST request to a URL gets a 307 to the same URL;
// /home/sim/cdn_other → a 307 elsewhere (never followed).
if (is_file('/home/sim/cdn_other')) { header('Location: http://127.0.0.1:8300/elsewhere', true, 307); return true; }
if (is_file('/home/sim/cdn_self')) { @mkdir('/home/sim/cdn_state'); $k = '/home/sim/cdn_state/' . md5($_SERVER['REQUEST_URI']);
  if (!is_file($k)) { touch($k); header('Location: http://127.0.0.1:8300' . $_SERVER['REQUEST_URI'], true, 307); return true; } unlink($k); }
$u = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
// Report-route availability imitation (/home/sim/emul = "delay <until>" | "flaky <until>" | "down"): a 404 like the app's own.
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
emul() { case "$1" in off) rm -f /home/sim/emul;; down) echo down > /home/sim/emul;; *) echo "$1 $(( $(date +%s) + $2 ))" > /home/sim/emul;; esac; }
cdn() { rm -rf /home/sim/cdn_self /home/sim/cdn_other /home/sim/cdn_state; [ "$1" = off ] || touch "/home/sim/cdn_$1"; }
login() { curl -s -X POST -H 'Content-Type: application/json' -d "{\"identifier\":\"$1\",\"password\":\"Preview-Pass-1\"}" "$SITE_URL/api/v1/auth/login" | php -r 'echo json_decode(stream_get_contents(STDIN), true)["data"]["accessToken"] ?? "";'; }
call() { curl -s -H "Authorization: Bearer $2" "$SITE_URL/api/v1$1"; }
code() { curl -s -o /dev/null -w '%{http_code}' ${2:+-H "Authorization: Bearer $2"} "$SITE_URL/api/v1$1"; }
jget() { php -r '$d = json_decode(stream_get_contents(STDIN), true); foreach (explode(".", $argv[1]) as $k) { $d = is_array($d) ? ($d[$k] ?? null) : null; } echo is_scalar($d) ? (string) $d : json_encode($d);' "$1"; }
srcfp() { (cd "$APP_ROOT" && find src -type f -name '*.php' | sort | xargs sha256sum | sha256sum | cut -c1-16); }
datafp() { sql "CHECKSUM TABLE orders, order_items, retailers, products, invoices, payments, credit_notes, stock_movements, vehicle_plans, vehicle_plan_loading_checks, trip_reconciliation_control, schema_migrations" | awk '{print $2}' | sha256sum | cut -c1-16; }
schemafp() { mariadb-dump -h127.0.0.1 -uroot --skip-ssl --no-data --skip-dump-date --triggers "$DB" | sed 's/ AUTO_INCREMENT=[0-9]*//' | sha256sum | cut -c1-16; }
# report JSON (summary + every order's id/total) and the details workbook's Orders sheet — must be identical before/after P29a
reportfp() { call "/reports/shop-orders?shopId=$RET&month=$MONTH&perPage=100" "$ADM" | php -r '$d = json_decode(stream_get_contents(STDIN), true)["data"]; echo md5(json_encode([$d["summary"], array_map(fn ($o) => [$o["orderNumber"], $o["totalAmount"], $o["status"], array_map(fn ($i) => [$i["productName"], $i["quantity"], $i["rate"], $i["lineTotal"]], $o["items"])], $d["orders"]["items"])]));'; }
xlsxfp() { curl -s -o /home/sim/d.xlsx -H "Authorization: Bearer $ADM" "$SITE_URL/api/v1/reports/shop-orders/details.xlsx?shopId=$RET&month=$MONTH"; php -r 'require "/vendor/autoload.php"; $b = \PhpOffice\PhpSpreadsheet\IOFactory::load("/home/sim/d.xlsx"); $o = []; foreach (["Orders", "Order Items"] as $s) { $o[$s] = $b->getSheetByName($s)->toArray(null, false, false, false); } $sum = $b->getSheetByName("Summary")->toArray(null, false, false, false); $sum = array_values(array_filter($sum, fn ($r) => !str_starts_with((string) $r[0], "Generated"))); echo md5(json_encode([$o, $sum]));'; }

step "start: P28c layout (index $(sha256sum $P/index.html | cut -c1-16)); ledger $(sql "select count(*) from schema_migrations")"
step "install the EXACT production baseline: P28d with its own tools, then P29 with its own tools"
cd $ST/P28D_LOADING_CONFIRMATION_2026-10-22
bash tools/1_preflight_readonly.sh | tail -1; BKD=$(bash tools/2_backup_before_release.sh); bash tools/3_apply_m14.sh "$BKD" | tail -1
bash tools/4_install_backend.sh | tail -1; bash tools/5_install_frontend.sh | tail -1; bash tools/6_post_deploy_server_check.sh "$BKD" | tail -1
cd $ST/P29_SHOP_ORDER_REPORT_2026-10-23
bash tools/1_preflight_readonly.sh | tail -1; BK29=$(bash tools/2_backup_before_release.sh); bash tools/3_install_backend.sh | tail -1; bash tools/4_install_frontend.sh | tail -1; bash tools/5_post_deploy_server_check.sh "$BK29" | tail -1
echo "baseline now: index $(sha256sum $P/index.html | cut -c1-16) (P29 97b00049) · routes $(sha256sum $APP_ROOT/src/routes.php | cut -c1-16) (05dd55a2) · service $(sha256sum $APP_ROOT/src/Domain/ShopOrderReportService.php | cut -c1-8) (99783de9) · controller $(sha256sum $APP_ROOT/src/Http/Controllers/ShopOrderReportController.php | cut -c1-8) (7b55a36f) · src files $(find $APP_ROOT/src -name '*.php' | wc -l) · ledger $(sql "select count(*) from schema_migrations")"

step "fictional data: 3 orders (1 cancelled) + 300 more shops (spread over the alphabet; 3 inactive, 4 deleted; shared names)"
ADM=$(login admin@demo.test); SE=$(login se@demo.test); DRV=$(login drv@demo.test)
RET=$(sql "select id from retailers where is_active = 1 order by code limit 1"); RICE=$(sql "select id from products where is_active = 1 order by sku limit 1")
for q in 2 3 4; do O=$(curl -s -X POST -H 'Content-Type: application/json' -H "Authorization: Bearer $SE" -d "{\"retailerId\":\"$RET\",\"items\":[{\"productId\":\"$RICE\",\"quantity\":\"$q\"}]}" "$SITE_URL/api/v1/orders" | jget data.id); done
curl -s -o /dev/null -X POST -H 'Content-Type: application/json' -H "Authorization: Bearer $SE" -d '{"status":"CANCELLED","remarks":"rehearsal"}' "$SITE_URL/api/v1/orders/$O/status"
T=$(sql "select tenant_id from retailers where id='$RET'")
php -r '$t = $argv[1]; $v = []; for ($i = 1; $i <= 300; $i++) { $n = sprintf("%s %s %03d", ["Sai", "Om", "Jai", "Shree", "Zeta", "Apna"][$i % 6], ["Kirana", "Traders", "Mart"][$i % 3], $i % 40); $v[] = sprintf("(UUID(),\x27%s\x27,\x27RH-%04d\x27,\x27%s\x27,%s,%d,%s)", $t, $i, $n, $i % 7 === 0 ? "\x27Owner Rehearsal $i\x27" : "NULL", $i % 100 === 0 ? 0 : 1, $i % 75 === 0 ? "\x272026-10-01 00:00:00\x27" : "NULL"); } echo "INSERT INTO retailers (id, tenant_id, code, shop_name, owner_name, is_active, deleted_at) VALUES " . implode(",", $v) . ";";' "$T" | mariadb -h127.0.0.1 -uroot --skip-ssl "$DB"
TODAY=$(TZ=Asia/Kolkata date +%Y-%m-%d); MONTH=${TODAY:0:7}
echo "shops in the company: $(sql "select count(*) from retailers where tenant_id='$T'") (active $(sql "select count(*) from retailers where tenant_id='$T' and deleted_at is null and is_active=1"), inactive $(sql "select count(*) from retailers where tenant_id='$T' and deleted_at is null and is_active=0"), deleted $(sql "select count(*) from retailers where tenant_id='$T' and deleted_at is not null"))"
SRC_P29=$(srcfp); SCHEMA_P29=$(schemafp); DATA0=$(datafp); REP0=$(reportfp); X0=$(xlsxfp)
echo "P29 fingerprints: src $SRC_P29 · schema $SCHEMA_P29 · data $DATA0 · report $REP0 · details.xlsx $X0"
echo "P29 selector (before): $(call "/reports/shop-orders/shops" "$ADM" | php -r 'echo count(json_decode(stream_get_contents(STDIN), true)["data"]);') shops returned (the P29 limit)"

cd $ST/P29A_SHOP_SELECTOR_ALL_RETAILERS_2026-10-23
step "P29a refusals: frontend before backend, backend before backup"
bash tools/4_install_frontend.sh 2>&1 | tail -1; bash tools/3_install_backend.sh 2>&1 | tail -1
step "preflight FAILURE before any change = STOP (no backup, no rollback): live index.html temporarily not P29"
cp -p "$P/index.html" /home/sim/idx.keep; cp -p /pkgd/frontend/dist/index.html "$P/index.html"
F0=$(srcfp); bash tools/1_preflight_readonly.sh | grep -E "live index.html|PREFLIGHT"; echo "after the failed preflight: src unchanged $([ "$(srcfp)" = "$F0" ] && echo yes || echo NO) · P29a backups $(ls -d /home/sim/sadms_release_backups/pre_p29a_* 2>/dev/null | wc -l) → stop here, nothing to roll back"
cp -p /home/sim/idx.keep "$P/index.html"
step "P29a 1 preflight (fresh, read-only) — CDN imitation ON"; cdn self; bash tools/1_preflight_readonly.sh; cdn off
step "P29a 2 backup"; BK=$(bash tools/2_backup_before_release.sh); echo "$BK"; (cd "$BK" && sha256sum -c --quiet BACKUP_SHA256SUMS && echo "BACKUP_SHA256SUMS OK ($(wc -l < BACKUP_SHA256SUMS) files)")

step "COMPATIBILITY state A — mid-install: P29a service + P29 controller (+ P29 frontend)"
cp -p "$APP_ROOT/src/Domain/ShopOrderReportService.php" /home/sim/svc.keep; cp /pkg/backend/files/src/Domain/ShopOrderReportService.php "$APP_ROOT/src/Domain/ShopOrderReportService.php"; sleep 2
echo "P29 page contract: shops (no page) $(code '/reports/shop-orders/shops?search=a' "$ADM") → $(call '/reports/shop-orders/shops?search=a' "$ADM" | php -r '$d = json_decode(stream_get_contents(STDIN), true)["data"]; echo array_is_list($d) ? "array of " . count($d) : "NOT an array";') · lookup by id → $(call "/reports/shop-orders/shops?shopId=$RET" "$ADM" | jget data.0.code) · report $(code "/reports/shop-orders?shopId=$RET&month=$MONTH" "$ADM") · details.xlsx $(code "/reports/shop-orders/details.xlsx?shopId=$RET&month=$MONTH" "$ADM") · report figures $([ "$(reportfp)" = "$REP0" ] && echo unchanged || echo CHANGED)"
cp -p /home/sim/svc.keep "$APP_ROOT/src/Domain/ShopOrderReportService.php"; sleep 2; echo "(state A undone — P29 service restored for the real step 3)"

step "P29a 3 backend — CDN imitation ON + DELAYED report-route availability (404 for the first 12 s)"; cdn self; emul delay 12; bash tools/3_install_backend.sh; echo "step 3 exit=$?"; emul off; cdn off
step "COMPATIBILITY state B — P29a backend + P29 frontend still live (index.html $(sha256sum $P/index.html | cut -c1-16))"
echo "P29 page contract: shops (no page) → $(call '/reports/shop-orders/shops?search=a' "$ADM" | php -r '$d = json_decode(stream_get_contents(STDIN), true)["data"]; echo array_is_list($d) ? "array of " . count($d) : "NOT an array";') · lookup by id → $(call "/reports/shop-orders/shops?shopId=$RET" "$ADM" | jget data.0.code) · report $(code "/reports/shop-orders?shopId=$RET&month=$MONTH" "$ADM") · summary.xlsx $(code "/reports/shop-orders/summary.xlsx?shopId=$RET&month=$MONTH" "$ADM") · report figures $([ "$(reportfp)" = "$REP0" ] && echo unchanged || echo CHANGED)"
step "P29a 4 frontend (CDN imitation ON)"; cdn self; bash tools/4_install_frontend.sh; cdn off
step "P29a 5 server check (CDN imitation ON) — single run"; cdn self; bash tools/5_post_deploy_server_check.sh "$BK"; cdn off

step "smoke over HTTP (fictional data) — the full selector and unchanged report"
for r in "/reports/shop-orders/shops?page=1" "/reports/shop-orders?shopId=$RET&month=$MONTH" "/reports/shop-orders/details.xlsx?shopId=$RET&month=$MONTH"; do
  echo "$(printf '%-48s' "${r%%\?*}") signed out $(code "$r") · Sales Executive $(code "$r" "$SE") · Driver $(code "$r" "$DRV") · Super Admin $(code "$r" "$ADM")"; done
# one id per line; a page's ids are appended to a file (not concatenated through $(…), which drops the trailing newline)
: > /home/sim/sel_ids.txt; page=1
while :; do R=$(call "/reports/shop-orders/shops?page=$page&perPage=100" "$ADM"); echo "$R" | php -r '$d = json_decode(stream_get_contents(STDIN), true)["data"]; foreach (array_column($d["items"], "id") as $i) { echo $i, "\n"; }' >> /home/sim/sel_ids.txt
  tp=$(echo "$R" | jget data.totalPages); [ "$page" -ge "$tp" ] && break; page=$((page+1)); done
ALL=$(cat /home/sim/sel_ids.txt)
SQLL=$(sql "select id from retailers where tenant_id='$T' order by shop_name, code, id")
echo "selector via HTTP: total $(call '/reports/shop-orders/shops?page=1&perPage=50' "$ADM" | jget data.total) · paged ids $(echo "$ALL" | grep -c .) · distinct $(echo "$ALL" | sort -u | grep -c .) · identical to SQL alphabetical list: $([ "$ALL" = "$SQLL" ] && echo yes || echo NO)"
LASTCODE=$(sql "select code from retailers where tenant_id='$T' order by shop_name desc, code desc limit 1")
echo "search for the alphabetically last shop's code ($LASTCODE): $(call "/reports/shop-orders/shops?page=1&search=$LASTCODE" "$ADM" | jget data.total) hit(s) · by owner 'Owner Rehearsal 147': $(call '/reports/shop-orders/shops?page=1&search=Owner%20Rehearsal%20147' "$ADM" | jget data.items.0.code)"
echo "report figures after P29a: $([ "$(reportfp)" = "$REP0" ] && echo 'IDENTICAL to P29' || echo CHANGED) · details.xlsx contents: $([ "$(xlsxfp)" = "$X0" ] && echo 'IDENTICAL to P29' || echo CHANGED)"
echo "P28d still in place: loading-check route $(code /vehicle-plans/00000000-0000-4000-8000-000000000000/loading-checks) (401) · Super Admin on a real plan $(code "/vehicle-plans/$(sql "select id from vehicle_plans order by created_at desc limit 1")/loading-checks" "$ADM") (200) · gate $(sql "select if(loading_gate_go_live_at is null,'OFF','ON') from trip_reconciliation_control where id=1")"
echo "business data: $([ "$(datafp)" = "$DATA0" ] && echo UNCHANGED || echo CHANGED) · routes.php $(sha256sum $APP_ROOT/src/routes.php | cut -c1-16) (05dd55a2, unchanged)"

step "5 must FAIL on an unreadable file and on a changed src file"
a=$(head -1 /pkg/frontend/NEW_ASSETS.txt); chmod 600 "$P/$a"; bash tools/5_post_deploy_server_check.sh "$BK" | grep -E "readable|SERVER CHECK"; chmod 644 "$P/$a"
cp -p "$APP_ROOT/src/routes.php" /home/sim/r.keep; echo '// tamper' >> "$APP_ROOT/src/routes.php"; bash tools/5_post_deploy_server_check.sh "$BK" | grep -E "whole live src|routes.php|SERVER CHECK"; cp -p /home/sim/r.keep "$APP_ROOT/src/routes.php"
step "P29's own server check while P29a is installed (expected FAILs only: the 2 files, the src list, index.html, HTTP / body)"
(cd $ST/P29_SHOP_ORDER_REPORT_2026-10-23 && bash tools/5_post_deploy_server_check.sh "$BK29" | grep -E "^FAIL|SERVER CHECK")
step "P29's rollback while P29a is installed must REFUSE (order: P29a first)"; (cd $ST/P29_SHOP_ORDER_REPORT_2026-10-23 && bash tools/9_rollback.sh "$BK29" --check 2>&1 | tail -1)

step "9 guard: --check read-only; refuses (nothing changed) a later backend change / another frontend / a newer backup"
bash tools/9_rollback.sh "$BK" --check | tail -2
F1=$(srcfp); I1=$(sha256sum $P/index.html | cut -c1-16)
cp -p "$APP_ROOT/src/Domain/OrderService.php" /home/sim/os.keep; echo '// later release' >> "$APP_ROOT/src/Domain/OrderService.php"
echo "(a) a later backend change: $(bash tools/9_rollback.sh "$BK" 2>&1 | head -2 | tr '\n' ' ')"; cp -p /home/sim/os.keep "$APP_ROOT/src/Domain/OrderService.php"
cp -p "$P/index.html" /home/sim/idx2.keep; echo '<!-- later frontend -->' >> "$P/index.html"
echo "(b) another frontend: $(bash tools/9_rollback.sh "$BK" 2>&1 | tail -1)"; cp -p /home/sim/idx2.keep "$P/index.html"
mkdir -p /home/sim/sadms_release_backups/pre_p30_later; touch /home/sim/sadms_release_backups/pre_p30_later/x
echo "(c) a newer release backup: $(bash tools/9_rollback.sh "$BK" 2>&1 | tail -1 | cut -c1-150)"; rm -rf /home/sim/sadms_release_backups/pre_p30_later
echo "after the refusals nothing changed: src $([ "$(srcfp)" = "$F1" ] && echo unchanged || echo CHANGED) · index $([ "$(sha256sum $P/index.html | cut -c1-16)" = "$I1" ] && echo unchanged || echo CHANGED)"

step "9 ROLLBACK to P29 (CDN imitation ON)"; cdn self; bash tools/9_rollback.sh "$BK"; cdn off
echo "after rollback: index $(sha256sum $P/index.html | cut -c1-16) (97b00049) · routes $(sha256sum $APP_ROOT/src/routes.php | cut -c1-16) (05dd55a2) · src $([ "$(srcfp)" = "$SRC_P29" ] && echo '= P29 exactly' || echo DIFFERENT) · schema $([ "$(schemafp)" = "$SCHEMA_P29" ] && echo '= P29' || echo DIFFERENT) · data $([ "$(datafp)" = "$DATA0" ] && echo UNCHANGED || echo CHANGED) · report $([ "$(reportfp)" = "$REP0" ] && echo '= P29' || echo CHANGED) · P29 selector returns $(call "/reports/shop-orders/shops" "$ADM" | php -r 'echo count(json_decode(stream_get_contents(STDIN), true)["data"]);') shops (P29 behaviour)"
echo "backup moved: $(ls -d /home/sim/sadms_release_backups/rolled_back/pre_p29a_* | head -1) · top-level P29a backups $(ls -d /home/sim/sadms_release_backups/pre_p29a_* 2>/dev/null | wc -l)"
step "P29's own server check after the P29a rollback (must be ALL PASS = P29 fully restored)"
(cd $ST/P29_SHOP_ORDER_REPORT_2026-10-23 && bash tools/5_post_deploy_server_check.sh "$BK29" | grep -E "^FAIL|whole live src|live index.html|SERVER CHECK")
step "P29's own rollback guard is NOT blocked by the rolled-back P29a backup (check only)"; (cd $ST/P29_SHOP_ORDER_REPORT_2026-10-23 && bash tools/9_rollback.sh "$BK29" --check | tail -2)
step "P28d's own server check after the P29a rollback (expected: only its 4 known P29 differences)"
(cd $ST/P28D_LOADING_CONFIRMATION_2026-10-22 && bash tools/6_post_deploy_server_check.sh "$BKD" | grep -E "^FAIL|SERVER CHECK")

step "partial install (step 3 stopped after the service) → rollback cleans it up"
BK3=$(bash tools/2_backup_before_release.sh); cp /pkg/backend/files/src/Domain/ShopOrderReportService.php "$APP_ROOT/src/Domain/ShopOrderReportService.php"
bash tools/9_rollback.sh "$BK3" | grep -E "guard:|restored|Rolled back|moved"; echo "src after: $([ "$(srcfp)" = "$SRC_P29" ] && echo '= P29' || echo DIFFERENT)"

step "PERMANENT failure: report routes never answer 401 → step 3 must STOP (exit 6; rehearsal timeout 30 s instead of 180 s) → guarded rollback"
bash tools/1_preflight_readonly.sh | tail -1; BK4=$(bash tools/2_backup_before_release.sh); emul down
ROUTE_TIMEOUT=30 bash tools/3_install_backend.sh 2>&1 | grep -E "installed|routes.php|waiting|not ready|DIAG|STOPPED|answered"; echo "step 3 exit=${PIPESTATUS[0]}"
emul off; bash tools/9_rollback.sh "$BK4" --check | tail -1; bash tools/9_rollback.sh "$BK4" | grep -E "guard|restored|401|WARNING|Rolled back"
echo "after the failed attempt + rollback: src $([ "$(srcfp)" = "$SRC_P29" ] && echo '= P29' || echo DIFFERENT) · index $(sha256sum $P/index.html | cut -c1-16) · data $([ "$(datafp)" = "$DATA0" ] && echo UNCHANGED || echo CHANGED)"
(cd $ST/P29_SHOP_ORDER_REPORT_2026-10-23 && bash tools/5_post_deploy_server_check.sh "$BK29" | grep -E "^FAIL|SERVER CHECK")

step "redeploy P29a — INTERMITTENT report-route answers (~40 % 404 for 20 s) must reset the count; then 1, 2, 3, 4, 5"
bash tools/1_preflight_readonly.sh | tail -1; BK5=$(bash tools/2_backup_before_release.sh); emul flaky 20; bash tools/3_install_backend.sh | grep -E "waiting|reset|answered|STOPPED"; emul off
bash tools/4_install_frontend.sh | tail -1; cdn self; bash tools/5_post_deploy_server_check.sh "$BK5" | grep -E "FAIL|selector|SERVER CHECK"; cdn off
step "file modes of every installed file (staged copy was owner-only)"
( for f in $(cut -c67- /pkg/backend/DEPLOY_FILES.sha256 | sed 's#^\./##'); do stat -c %a "$APP_ROOT/$f"; done; cd "$P" && for f in $(cut -c67- /pkg/frontend/UPLOAD_FILES.sha256 | sed 's#^\./##'); do stat -c %a "$f"; done ) | sort | uniq -c
echo; echo "REHEARSAL COMPLETE"
