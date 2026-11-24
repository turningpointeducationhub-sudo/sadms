#!/usr/bin/env bash
# P26 deployment REHEARSAL — simulated server only (see rehearse_P25.sh). /proddist = live P24 build (77d24c99…).
set -u
export HOME=/home/sim APP_ROOT=/home/sim/domains/sadms.shop SIM_SKIP_SSL=1
mkdir -p "$APP_ROOT/public_html" /home/sim/release_staging
cp -a /prodtree/src "$APP_ROOT/src"; cp -p /prodtree/public_html/index.php "$APP_ROOT/public_html/index.php"
cp -a /proddist/. "$APP_ROOT/public_html/"
printf 'APP_ENV=production\nDB_HOST=127.0.0.1\nDB_PORT=3306\nDB_NAME=sim_prod\nDB_USER=root\nDB_PASS=\n' > "$APP_ROOT/.env"
cp -a /pkg /home/sim/release_staging/P26; cd /home/sim/release_staging/P26
h() { sha256sum "$APP_ROOT/$1" | cut -c1-16; }
step() { echo; echo "===== $*"; }
step "1 preflight";      bash tools/1_preflight_readonly.sh || exit 1
step "5 frontend BEFORE backend must be refused"; bash tools/5_install_frontend.sh && { echo "UNEXPECTED: frontend installed before backend"; exit 1; } || echo "refused as designed"
step "2 backup";         BK=$(bash tools/2_backup_before_release.sh | tail -1) || exit 1; echo "$BK"; ls "$BK"
step "4 backend";        bash tools/4_install_backend.sh || exit 1
step "5 frontend";       bash tools/5_install_frontend.sh || exit 1
step "6 server check";   bash tools/6_post_deploy_server_check.sh "$BK" || exit 1
step "1 preflight after deploy (expected FAILs: replaced files + index)"; bash tools/1_preflight_readonly.sh; true
step "9 rollback";       bash tools/9_rollback.sh "$BK" || exit 1
echo "after rollback: index $(h public_html/index.html) OrderService $(h src/Domain/OrderService.php)"
step "1 preflight after rollback (expected: every line PASS except the asset line — the 60 rolled-back assets stay on disk)"
bash tools/1_preflight_readonly.sh; true
step "redeploy after rollback: 4, 5, 6"; bash tools/4_install_backend.sh && bash tools/5_install_frontend.sh && bash tools/6_post_deploy_server_check.sh "$BK" || exit 1
echo; echo "REHEARSAL COMPLETE"
