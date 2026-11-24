#!/usr/bin/env bash
# P36 STEP 1 — PREFLIGHT, READ-ONLY. Fresh comparison of the server with the deployed P28d + P29 + P29a + P29b + P32 + P30 +
# P33 + P34 + P35 state (src/ 107 files = P35's after-list, routes.php bd196252…, the three CA export files = P33's, index.html
# 056f2734…, ledger 34, PhpSpreadsheet 5.9.0, no release backup newer than P35's). Changes nothing. Prints (INFO) the saved
# CA export batches per profile version. If it fails: STOP — no backup, no rollback.
#   cd ~/release_staging/P36_CA_EXPORT_SALES_IMPORT_2026-11-02 && bash tools/1_preflight_readonly.sh
set -u
. "$(dirname "$0")/_p36.sh"
( cd "$PKG" && sha256sum -c --quiet SHA256SUMS >/dev/null 2>&1 ) && ok "package checksums (SHA256SUMS)" yes || ok "package checksums (SHA256SUMS)" no
n=$(src_diff "$PKG/backend/EXPECTED_PRODUCTION_SRC.sha256"); ok "live src/ = deployed P35 state ($SRC_COUNT files; differences: $n)" "$([ "$n" = 0 ] && echo yes || echo no)"
while read -r sum file; do f="${file#./}"
  [ "$(sha256sum "$APP_ROOT/$f" | cut -d' ' -f1)" = "$sum" ] && ok "live $f = P33 baseline ${sum:0:16}…" yes || ok "live $f = P33 baseline ${sum:0:16}…" no
done < "$PKG/backend/BASELINE_FILES.sha256"
[ "$(sha256sum "$APP_ROOT/src/routes.php" | cut -d' ' -f1)" = "$ROUTES_SHA" ] && ok "live src/routes.php = bd196252… (P36 does not change it)" yes || ok "live src/routes.php = bd196252…" no
[ "$(h16 "$PUB/index.php")" = "$INDEXPHP16" ] && ok "live public_html/index.php = P25 52bb17d4… (not touched)" yes || ok "live public_html/index.php = P25 52bb17d4… (not touched)" no
live="$(h16 "$PUB/index.html")"; ok "live index.html = P35 $OLD_INDEX… (found $live…) — no other frontend live" "$([ "$live" = "$OLD_INDEX" ] && echo yes || echo no)"
new=0; clash=0
while read -r sum file; do f="${file#./}"; [ "$f" = index.html ] && continue
  if [ -e "$PUB/$f" ]; then [ "$(sha256sum "$PUB/$f" | cut -d' ' -f1)" = "$sum" ] || clash=$((clash+1)); else new=$((new+1)); fi
done < "$PKG/frontend/UPLOAD_FILES.sha256"
ok "frontend assets: $new to add, $clash name clashes with different content" "$([ "$clash" = 0 ] && echo yes || echo no)"
REF="$HOME/sadms_release_backups/$PREV_BACKUP_NAME/BACKUP_SHA256SUMS"
if [ -f "$REF" ]; then
  later=$(find "$HOME/sadms_release_backups" -mindepth 1 -maxdepth 1 -type d -name 'pre_*' ! -name 'pre_p36_*' -newer "$REF" 2>/dev/null | tr '\n' ' ')
  ok "no other release backup newer than P35's $PREV_BACKUP_NAME (no later deployment)${later:+ — found: $later}" "$([ -z "$later" ] && echo yes || echo no)"
else ok "P35's backup $PREV_BACKUP_NAME present (reference for 'no later deployment')" no; fi
PHPV="$(php -r 'echo PHP_VERSION;')"; [ "${PHPV%.*}" = "8.2" ] && ok "PHP 8.2.x CLI ($PHPV; local tests 8.2 and 8.5)" yes || ok "PHP 8.2.x CLI ($PHPV)" no
php "$PKG/tools/p36_check.php" "$APP_ROOT" phpspreadsheet >/dev/null 2>&1 && ok "vendor phpoffice/phpspreadsheet = 5.9.0 (as tested; P36 adds no dependency)" yes || ok "vendor phpoffice/phpspreadsheet = 5.9.0 ($(php "$PKG/tools/p36_check.php" "$APP_ROOT" phpspreadsheet 2>&1 | head -1))" no
for f in $(cut -c67- "$PKG/backend/DEPLOY_FILES.sha256" | sed 's#^\./##'); do php -l "$PKG/backend/files/$f" >/dev/null 2>&1 && ok "php -l $f (package)" yes || ok "php -l $f (package)" no; done
php -l "$PKG/tools/p36_check.php" >/dev/null 2>&1 && ok "php -l tools/p36_check.php" yes || ok "php -l tools/p36_check.php" no
free=$(df -Pm "$HOME" | awk 'NR==2{print $4}'); ok "free disk > 1 GB ($free MB)" "$([ "${free:-0}" -gt 1024 ] && echo yes || echo no)"
bad="$(routes_401)"; ok "routes answer 401 signed out ($CHECK_ROUTES)${bad:+ — not:$bad}" "$([ -z "$bad" ] && echo yes || echo no)"
CNF="$(dbcnf)"; CLIENT="$(command -v mariadb || command -v mysql)"; DB="$(envval DB_NAME)"
led=$("$CLIENT" --defaults-extra-file="$CNF" -N "$DB" -e "SELECT COUNT(*) FROM schema_migrations"); ok "migration ledger has $LEDGER rows (found $led) — P36 adds no migration" "$([ "$led" = "$LEDGER" ] && echo yes || echo no)"
plen=$("$CLIENT" --defaults-extra-file="$CNF" -N "$DB" -e "SELECT CHARACTER_MAXIMUM_LENGTH FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ca_export_batches' AND COLUMN_NAME = 'profile_version'")
ok "ca_export_batches.profile_version holds the 59-character v5 label (VARCHAR($plen))" "$([ "${plen:-0}" -ge 59 ] && echo yes || echo no)"
cols=$("$CLIENT" --defaults-extra-file="$CNF" -N "$DB" -e "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND ((TABLE_NAME = 'invoices' AND COLUMN_NAME IN ('place_of_supply','cess_amount','round_off','total_amount')) OR (TABLE_NAME = 'order_items' AND COLUMN_NAME IN ('hsn_code','cess_amount','unit_code','tax_rate','discount_percent','discount_amount','quantity','unit_price')) OR (TABLE_NAME = 'invoice_issue_snapshots' AND COLUMN_NAME IN ('state_code','invoice_business_date')))"); rm -f "${CNF:?}"
ok "every column the v5 export reads for its new/checked values exists (14/14; found $cols)" "$([ "$cols" = 14 ] && echo yes || echo no)"
php "$PKG/tools/p36_check.php" "$APP_ROOT" info || ok "read-only CA export summary ran" no
echo "----"; [ $fail = 0 ] && echo "PREFLIGHT: ALL PASS" || { echo "PREFLIGHT: FAILED — do not continue (no backup, no rollback)"; exit 1; }
