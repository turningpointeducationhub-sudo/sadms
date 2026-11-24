#!/usr/bin/env bash
# P27 deployment REHEARSAL — simulated server only (inside sadms-php82-pdf:p22final sharing sadms-p24-db's network;
# database sim_prod_p27 = clone of the synthetic sim_prod + one synthetic v2 batch). Never run on a real server.
#   /pkg = the package (read-only), /prodtree = production-state api-php (P26 src + P25's two controllers + P25 index.php
#   + vendor), /proddist = the live P26 build (8d4902b0…)
set -u
export HOME=/home/sim APP_ROOT=/home/sim/domains/sadms.shop SIM_SKIP_SSL=1
mkdir -p "$APP_ROOT/public_html" /home/sim/release_staging
cp -a /prodtree/src "$APP_ROOT/src"; cp -a /prodtree/vendor "$APP_ROOT/vendor"; cp -p /prodtree/public_html/index.php "$APP_ROOT/public_html/index.php"
cp -a /proddist/. "$APP_ROOT/public_html/"
printf 'APP_ENV=production\nDB_HOST=127.0.0.1\nDB_PORT=3306\nDB_NAME=sim_prod_p27\nDB_USER=root\nDB_PASS=\n' > "$APP_ROOT/.env"
cp -a /pkg /home/sim/release_staging/P27; cd /home/sim/release_staging/P27
h() { sha256sum "$APP_ROOT/$1" | cut -c1-16; }
step() { echo; echo "===== $*"; }
# What the installed code generates (profile version, column count, AJ width, AJ1 cell) — run with the app's own files.
probe() { php -r 'require getenv("APP_ROOT")."/src/autoload.php"; $c=App\Domain\CaSalesExportProfile::columns(); $f=tempnam("/tmp","p").".xlsx"; file_put_contents($f, App\Domain\CaSalesExportWorkbook::build($c, [["cells"=>["invoice_number"=>"SIM-1","hsn"=>"1234"]]])); $s=PhpOffice\PhpSpreadsheet\IOFactory::load($f)->getActiveSheet(); printf("probe: %s | %d columns | data to %s | defined to %s | AJ width %s | AJ1 %s | HSN cell %s\n", App\Domain\CaSalesExportProfile::version(), count($c), $s->getHighestDataColumn(), $s->getHighestColumn(), var_export($s->getColumnDimension("AJ")->getWidth(), true), var_export($s->cellExists("AJ1"), true), var_export($s->getCell(count($c) === 44 ? "AA2" : "Z2")->getValue(), true));'; }
step "probe before deploy (P26 code)"; probe
step "1 preflight";      bash tools/1_preflight_readonly.sh || exit 1
step "5 frontend BEFORE backend must be refused"; bash tools/5_install_frontend.sh && { echo "UNEXPECTED: frontend installed before backend"; exit 1; } || echo "refused as designed"
step "2 backup";         BK=$(bash tools/2_backup_before_release.sh | tail -1) || exit 1; echo "$BK"; ls "$BK"; cat "$BK/business_counts_before.tsv"; cut -f2,3,5 "$BK/ca_batches_before.tsv"
step "4 backend";        bash tools/4_install_backend.sh || exit 1
step "4 again must refuse (live files are no longer the baseline)"; bash tools/4_install_backend.sh && { echo "UNEXPECTED: reinstalled over P27"; exit 1; } || echo "refused as designed"
step "probe after backend (P27 code)"; probe
step "5 frontend";       bash tools/5_install_frontend.sh || exit 1
step "6 server check";   bash tools/6_post_deploy_server_check.sh "$BK" || exit 1
step "6 must FAIL if a saved batch file changed (tamper on the simulated DB, then restore)"
php -r '$e=parse_ini_file(getenv("APP_ROOT")."/.env"); $d=new PDO("mysql:host=127.0.0.1;dbname=".$e["DB_NAME"],"root",""); $d->exec("UPDATE ca_export_batches SET file_content = CONCAT(file_content, 0x00) WHERE batch_number = 1");'
bash tools/6_post_deploy_server_check.sh "$BK" > /tmp/tamper6.txt && { cat /tmp/tamper6.txt; echo "UNEXPECTED: server check passed a changed batch"; exit 1; } || grep -E 'saved CA export|SERVER CHECK' /tmp/tamper6.txt
bash tools/1_preflight_readonly.sh > /tmp/tamper1.txt && { echo "UNEXPECTED: preflight passed a corrupted batch"; exit 1; } || grep -E 'saved batch file|PREFLIGHT' /tmp/tamper1.txt
php -r '$e=parse_ini_file(getenv("APP_ROOT")."/.env"); $d=new PDO("mysql:host=127.0.0.1;dbname=".$e["DB_NAME"],"root",""); $d->exec("UPDATE ca_export_batches SET file_content = LEFT(file_content, LENGTH(file_content) - 1) WHERE batch_number = 1");'
bash tools/6_post_deploy_server_check.sh "$BK" | grep -E 'saved CA export|SERVER CHECK'
step "1 preflight after deploy (expected FAILs: the three replaced files + index)"; bash tools/1_preflight_readonly.sh; true
step "9 rollback";       bash tools/9_rollback.sh "$BK" || exit 1
echo "after rollback: index $(h public_html/index.html) Profile $(h src/Domain/CaSalesExportProfile.php) Workbook $(h src/Domain/CaSalesExportWorkbook.php) Service $(h src/Domain/CaSalesExportService.php)"
step "probe after rollback (P26 code again)"; probe
step "1 preflight after rollback (expected: every line PASS except the asset line — the 60 rolled-back assets stay on disk)"
bash tools/1_preflight_readonly.sh; true
step "redeploy after rollback: 4, 5, 6"; bash tools/4_install_backend.sh && bash tools/5_install_frontend.sh && bash tools/6_post_deploy_server_check.sh "$BK" || exit 1
echo; echo "REHEARSAL COMPLETE"
