#!/usr/bin/env bash
# P25 + P26 COMBINED deployment rehearsal — simulated server only (inside sadms-php82-pdf sharing sadms-p24-db's network;
# database sim_prod). Never run on a real server. Proves that deploying one package does not make the other's
# preflight, install, server check or rollback fail or overwrite it, in both orders, with rollbacks in either order.
#   /pkg25, /pkg26 = the packages (read-only), /prodtree = P24 api-php tree, /proddist = live P24 build (77d24c99…)
set -u
h() { sha256sum "$APP_ROOT/$1" | cut -c1-16; }
step() { echo; echo "===== $*"; }
fresh() {
  pkill -f 'php -S 127.0.0.1:8998' 2>/dev/null; rm -rf /home/sim; sleep 0.3
  export HOME=/home/sim APP_ROOT=/home/sim/domains/sadms.shop SIM_SKIP_SSL=1 SITE=http://127.0.0.1:8998
  mkdir -p "$APP_ROOT/public_html" /home/sim/release_staging
  cp -a /prodtree/src "$APP_ROOT/src"; cp -a /prodtree/vendor "$APP_ROOT/vendor" 2>/dev/null; cp -p /prodtree/public_html/index.php "$APP_ROOT/public_html/index.php"; cp -a /proddist/. "$APP_ROOT/public_html/"
  printf 'APP_ENV=production\nDB_HOST=127.0.0.1\nDB_PORT=3306\nDB_NAME=sim_prod\nDB_USER=root\nDB_PASS=\nJWT_SECRET=rehearsal-only-secret-0000000000000000\n' > "$APP_ROOT/.env"
  (cd "$APP_ROOT" && php -S 127.0.0.1:8998 public_html/index.php >/dev/null 2>&1 &); sleep 1
  cp -a /pkg25 /home/sim/release_staging/P25; cp -a /pkg26 /home/sim/release_staging/P26
}
p25() { (cd /home/sim/release_staging/P25 && bash "tools/$@"); }
p26() { (cd /home/sim/release_staging/P26 && bash "tools/$@"); }
fingerprint() { echo "P25 files: index.php $(h public_html/index.php) Auth $(h src/Http/Controllers/AuthController.php) Retailer $(h src/Http/Controllers/RetailerController.php)"
                echo "P26 files: Order $(h src/Domain/OrderService.php) Return $(h src/Domain/DeliveryReturnService.php) Product $(h src/Http/Controllers/ProductController.php) index.html $(h public_html/index.html)"; }
must() { "$@" || { echo "REHEARSAL FAILED at: $*"; exit 1; }; }

echo "################ A: P25 first, then P26; rollback P26 then P25"
fresh
step "A1 P25 preflight";            must p25 1_preflight_readonly.sh
B25=$(p25 2_backup_before_release.sh | tail -1); must p25 4_install_backend.sh; must p25 6_post_deploy_server_check.sh "$B25"
step "A2 P26 preflight with P25 live (expected ALL PASS, INFO P25 installed)"; must p26 1_preflight_readonly.sh
B26=$(p26 2_backup_before_release.sh | tail -1); must p26 4_install_backend.sh; must p26 5_install_frontend.sh
step "A3 P26 server check";         must p26 6_post_deploy_server_check.sh "$B26"
step "A4 P25 server check again with P26 live"; must p25 6_post_deploy_server_check.sh "$B25"
fingerprint
step "A5 rollback P26 (P25 must stay)"; must p26 9_rollback.sh "$B26"; fingerprint
(cd "$APP_ROOT" && sed 's#  \./#  #' /pkg25/backend/DEPLOY_FILES.sha256 | sha256sum -c --quiet) && echo "PASS  P25 files intact after P26 rollback" || { echo "FAIL  P25 overwritten"; exit 1; }
must p25 6_post_deploy_server_check.sh "$B25"
step "A6 rollback P25";             must p25 9_rollback.sh "$B25"
step "A7 P25 preflight after both rollbacks (expected ALL PASS)"; must p25 1_preflight_readonly.sh

echo; echo "################ B: P26 first, then P25; rollback P25 then P26, and P26 first then P25"
fresh
step "B1 P26 preflight";            must p26 1_preflight_readonly.sh
B26=$(p26 2_backup_before_release.sh | tail -1); must p26 4_install_backend.sh; must p26 5_install_frontend.sh; must p26 6_post_deploy_server_check.sh "$B26"
step "B2 P25 preflight with P26 live (expected ALL PASS, INFO P26 installed)"; must p25 1_preflight_readonly.sh
B25=$(p25 2_backup_before_release.sh | tail -1); must p25 4_install_backend.sh
step "B3 P25 server check";         must p25 6_post_deploy_server_check.sh "$B25"
step "B4 P26 server check again with P25 live"; must p26 6_post_deploy_server_check.sh "$B26"
step "B5 rollback P25 (P26 must stay)"; must p25 9_rollback.sh "$B25"; fingerprint
(cd "$APP_ROOT" && sed 's#  \./#  #' /pkg26/backend/DEPLOY_FILES.sha256 | sha256sum -c --quiet) && echo "PASS  P26 files intact after P25 rollback" || { echo "FAIL  P26 overwritten"; exit 1; }
must p26 6_post_deploy_server_check.sh "$B26"
step "B6 redeploy P25, then roll back P26 FIRST (P25 must stay)"; must p25 4_install_backend.sh; must p26 9_rollback.sh "$B26"; fingerprint
(cd "$APP_ROOT" && sed 's#  \./#  #' /pkg25/backend/DEPLOY_FILES.sha256 | sha256sum -c --quiet) && echo "PASS  P25 files intact after P26 rollback" || { echo "FAIL  P25 overwritten"; exit 1; }
must p25 9_rollback.sh "$B25"
step "B7 P26 preflight after both rollbacks (expected: all PASS except the asset line — rolled-back assets stay)"; p26 1_preflight_readonly.sh; true

echo; echo "################ C: a half-installed companion must still fail the preflight"
fresh
cp -p /pkg25/backend/files/src/Http/Controllers/AuthController.php "$APP_ROOT/src/Http/Controllers/AuthController.php"
step "C1 P26 preflight with only one P25 file live (expected FAIL)"
if p26 1_preflight_readonly.sh; then echo "UNEXPECTED: passed"; exit 1; else echo "refused as designed"; fi
cp -p /prodtree/src/Http/Controllers/AuthController.php "$APP_ROOT/src/Http/Controllers/AuthController.php"
echo '// stray edit' >> "$APP_ROOT/src/Domain/OrderService.php"
step "C2 P25 preflight with a P26 file in a non-packaged form (expected FAIL)"
if p25 1_preflight_readonly.sh; then echo "UNEXPECTED: passed"; exit 1; else echo "refused as designed"; fi
pkill -f 'php -S 127.0.0.1:8998' 2>/dev/null
echo; echo "COMBINED REHEARSAL COMPLETE"
