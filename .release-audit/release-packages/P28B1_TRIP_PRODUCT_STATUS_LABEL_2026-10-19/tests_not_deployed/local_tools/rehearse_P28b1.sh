#!/usr/bin/env bash
# P28b1 deployment REHEARSAL — simulated server only (inside sadms-php82-pdf:p22final sharing sadms-p24-db's network;
# database sim_prod_p28b1 = clone of the fictional P28b1 preview DB, which holds real P28b records). Never run on a server.
#   /pkg = P28b1 package, /pkgb = P28b package, /pkga = P28a package, /p27dist = P27 build, /src = P28b src (99 files),
#   /vendor = vendor/, /indexphp = P25 public_html/index.php        (all read-only)
set -u
export HOME=/home/sim APP_ROOT=/home/sim/domains/sadms.shop SITE_URL=http://127.0.0.1:8300
P=/home/sim/domains/sadms.shop/public_html
mkdir -p "$P" /home/sim/release_staging
cp -a /src "$APP_ROOT/src"; cp -a /vendor "$APP_ROOT/vendor"; cp -p /indexphp "$P/index.php"
# live public_html after P28b, as on the server: P27 build, then P28a's and P28b's files (assets accumulate)
cp -a /p27dist/. "$P/"; cp -a /pkga/frontend/dist/. "$P/"; cp -a /pkgb/frontend/dist/. "$P/"; chmod -R a+rX "$P"
printf 'APP_ENV=production\nDB_HOST=127.0.0.1\nDB_PORT=3306\nDB_NAME=sim_prod_p28b1\nDB_USER=root\nDB_PASS=\nJWT_SECRET=rehearsal-only-0000000000000000000000\nCORS_ORIGIN=http://127.0.0.1:8300\n' > "$APP_ROOT/.env"
# the staged copy is owner-only, as after a umask-077 extraction on the server (P28a incident 2026-10-15)
cp -a /pkg /home/sim/release_staging/P28B1; chmod -R go-rwx /home/sim/release_staging/P28B1
# web server: /api -> index.php; existing file -> served as is; anything else -> index.html (the SPA)
cat > /home/sim/router.php <<'PHP'
<?php
$u = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (str_starts_with($u, '/api/')) { require __DIR__ . '/domains/sadms.shop/public_html/index.php'; return true; }
$f = __DIR__ . '/domains/sadms.shop/public_html' . $u;
if ($u !== '/' && is_file($f)) { return false; }
header('Content-Type: text/html; charset=utf-8'); readfile(__DIR__ . '/domains/sadms.shop/public_html/index.html'); return true;
PHP
(cd "$P" && exec php -S 127.0.0.1:8300 /home/sim/router.php >/dev/null 2>&1) & sleep 1
step() { echo; echo "===== $*"; }
cd /home/sim/release_staging/P28B1
idx() { sha256sum "$P/index.html" | cut -c1-16; }
step "P28b state before: index $(idx); HTTP / $(curl -s -o /dev/null -w %{http_code} $SITE_URL/); P28b control: $(cd /pkgb && bash tools/7_reconciliation_mode.sh status 2>&1 | head -3 | tr '\n' ';')"
step "install without a backup must be REFUSED"
bash tools/3_install_frontend.sh /home/sim/no_such_backup 2>&1 | tail -1
step "1 preflight"; bash tools/1_preflight_readonly.sh
step "2 backup"; BK=$(bash tools/2_backup_before_release.sh); echo "$BK"; ls -la "$BK" | tail -n +2
step "3 install"; bash tools/3_install_frontend.sh "$BK"
step "4 server check"; bash tools/4_post_deploy_server_check.sh "$BK"
step "4 must FAIL if an installed asset is not readable by the web server (set to 600, then back)"
a=$(head -1 /pkg/frontend/NEW_ASSETS.txt); chmod 600 "$P/$a"; bash tools/4_post_deploy_server_check.sh "$BK" | grep -E "readable|SERVER CHECK"; chmod 644 "$P/$a"
step "4 must FAIL if a backend file changed (tamper, then restore)"
cp -p "$APP_ROOT/src/routes.php" /home/sim/routes.keep; echo '// tamper' >> "$APP_ROOT/src/routes.php"; bash tools/4_post_deploy_server_check.sh "$BK" | grep -E "backend|SERVER CHECK"; cp -p /home/sim/routes.keep "$APP_ROOT/src/routes.php"
step "P28b1 page served: HTTP / body = $(curl -s $SITE_URL/ | sha256sum | cut -c1-16) (expected $(sha256sum /pkg/frontend/dist/index.html | cut -c1-16)); a deep link /vehicle-plans/x -> $(curl -s -o /dev/null -w %{http_code} $SITE_URL/vehicle-plans/x)"
step "9 frontend-only rollback"; bash tools/9_rollback_frontend.sh "$BK"
step "after rollback: P28b safeguards and records"
(cd /pkgb && bash tools/7_reconciliation_mode.sh status 2>&1 | head -3)
echo "receipts route without sign-in: $(curl -s -o /dev/null -w %{http_code} -X POST -H 'Content-Type: application/json' -d '{}' $SITE_URL/api/v1/vehicle-plans/00000000-0000-4000-8000-000000000000/stock-reconciliation/receipts)"
mariadb -h127.0.0.1 -uroot --skip-ssl -N sim_prod_p28b1 -e "select concat('return records ', count(*), ', damaged held ', sum(disposition='DAMAGED_RECEIVED')) from delivery_rejection_returns; select concat('expected-back rows ', count(*)) from trip_return_expectations; select concat('ledger ', count(*)) from schema_migrations"
echo "P28b1 assets left on disk after rollback (unreferenced, permanent Vite rule): $(cd "$P" && while read -r a; do [ -e "$a" ] && echo x; done < /pkg/frontend/NEW_ASSETS.txt | wc -l) of $(grep -c . /pkg/frontend/NEW_ASSETS.txt)"
step "9 again: idempotent"; bash tools/9_rollback_frontend.sh "$BK" | grep -E "nothing to restore|ROLLBACK"
step "9 must REFUSE when another index.html is live (a later release)"
cp -p "$P/index.html" /home/sim/idx.keep; echo '<!-- other -->' >> "$P/index.html"; bash tools/9_rollback_frontend.sh "$BK" 2>&1 | tail -1; cp -p /home/sim/idx.keep "$P/index.html"
step "redeploy after rollback (new backup, install, check)"
BK2=$(bash tools/2_backup_before_release.sh); bash tools/3_install_frontend.sh "$BK2"; bash tools/4_post_deploy_server_check.sh "$BK2" | tail -3
step "file modes: package files after install (staged copy was owner-only)"
(cd "$P" && for f in $(cut -c67- /pkg/frontend/UPLOAD_FILES.sha256 | sed 's#^\./##'); do stat -c %a "$f"; done | sort | uniq -c)
echo; echo "REHEARSAL COMPLETE"
