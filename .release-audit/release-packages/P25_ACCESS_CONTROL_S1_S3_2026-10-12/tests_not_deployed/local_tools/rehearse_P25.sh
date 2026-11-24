#!/usr/bin/env bash
# P25 deployment REHEARSAL — simulated server only (inside sadms-php82-pdf sharing sadms-p24-db's network; database
# sim_prod = synthetic data + 30-row ledger). Never run on a real server.
#   /pkg = the package (read-only), /prodtree = P24 api-php tree (= production src/ + public_html/index.php)
set -u
export HOME=/home/sim APP_ROOT=/home/sim/domains/sadms.shop SIM_SKIP_SSL=1 SITE=http://127.0.0.1:8998
mkdir -p "$APP_ROOT/public_html" /home/sim/release_staging
cp -a /prodtree/src "$APP_ROOT/src"; cp -a /prodtree/vendor "$APP_ROOT/vendor" 2>/dev/null; cp -p /prodtree/public_html/index.php "$APP_ROOT/public_html/index.php"
printf 'APP_ENV=production\nDB_HOST=127.0.0.1\nDB_PORT=3306\nDB_NAME=sim_prod\nDB_USER=root\nDB_PASS=\nJWT_SECRET=rehearsal-only-secret-0000000000000000\n' > "$APP_ROOT/.env"
(cd "$APP_ROOT" && php -S 127.0.0.1:8998 public_html/index.php >/dev/null 2>&1 &); sleep 1
cp -a /pkg /home/sim/release_staging/P25; cd /home/sim/release_staging/P25
h() { sha256sum "$APP_ROOT/$1" | cut -c1-16; }
step() { echo; echo "===== $*"; }
step "1 preflight";      bash tools/1_preflight_readonly.sh || exit 1
step "2 backup";         BK=$(bash tools/2_backup_before_release.sh | tail -1) || exit 1; echo "$BK"; ls "$BK"
step "4 backend";        bash tools/4_install_backend.sh || exit 1
step "6 server check";   bash tools/6_post_deploy_server_check.sh "$BK" || exit 1
step "4 again must refuse (live files are no longer the baseline)"; bash tools/4_install_backend.sh && { echo "UNEXPECTED: reinstalled over P25"; exit 1; } || echo "refused as designed"
step "1 preflight after deploy (expected FAILs: the three replaced files)"; bash tools/1_preflight_readonly.sh; true
step "9 rollback";       bash tools/9_rollback.sh "$BK" || exit 1
echo "after rollback: index.php $(h public_html/index.php) Auth $(h src/Http/Controllers/AuthController.php) Retailer $(h src/Http/Controllers/RetailerController.php)"
step "1 preflight after rollback (expected ALL PASS)"; bash tools/1_preflight_readonly.sh || exit 1
step "redeploy after rollback: 4, 6"; bash tools/4_install_backend.sh && bash tools/6_post_deploy_server_check.sh "$BK" || exit 1
echo; echo "REHEARSAL COMPLETE"
