#!/usr/bin/env bash
# P34 STEP 1 — PREFLIGHT, READ-ONLY. Fresh comparison of the server with the deployed P28d + P29 + P29a + P29b + P32 + P30 +
# P33 state (src/ 104 files = P33's after-list, routes.php 05dd55a2…, the two new files absent, index.html fd701dcc…,
# ledger 34, PHP 8.2, PhpSpreadsheet present). Then runs the PACKAGE's new report code read-only on the live data for every
# company (staging copy outside src/, READ ONLY transaction: 11 checks each — all nine filters alone and with two values,
# combinations, line-based totals, option lists, downloads, salesperson permissions), and prints (INFO) where the old
# report's figures differ on the live data. Changes nothing. If it fails: STOP — no backup, no rollback.
#   cd ~/release_staging/P34_SALES_REPORT_FILTERS_2026-10-28 && bash tools/1_preflight_readonly.sh
set -u
. "$(dirname "$0")/_p34.sh"
( cd "$PKG" && sha256sum -c --quiet SHA256SUMS >/dev/null 2>&1 ) && ok "package checksums (SHA256SUMS)" yes || ok "package checksums (SHA256SUMS)" no
n=$(src_diff "$PKG/backend/EXPECTED_PRODUCTION_SRC.sha256"); ok "live src/ = deployed P33 state (104 files; differences: $n)" "$([ "$n" = 0 ] && echo yes || echo no)"
for f in $NEW_FILES; do [ ! -e "$APP_ROOT/$f" ] && ok "live $f absent (new in P34)" yes || ok "live $f absent (new in P34)" no; done
[ "$(sha256sum "$APP_ROOT/src/routes.php" | cut -d' ' -f1)" = "$ROUTES_SHA" ] && ok "live src/routes.php = baseline 05dd55a2… (P34 replaces it)" yes || ok "live src/routes.php = baseline 05dd55a2…" no
[ "$(h16 "$PUB/index.php")" = "$INDEXPHP16" ] && ok "live public_html/index.php = P25 52bb17d4… (not touched)" yes || ok "live public_html/index.php = P25 52bb17d4… (not touched)" no
live="$(h16 "$PUB/index.html")"; ok "live index.html = P33 $OLD_INDEX… (found $live…) — no other frontend live" "$([ "$live" = "$OLD_INDEX" ] && echo yes || echo no)"
new=0; clash=0
while read -r sum file; do f="${file#./}"; [ "$f" = index.html ] && continue
  if [ -e "$PUB/$f" ]; then [ "$(sha256sum "$PUB/$f" | cut -d' ' -f1)" = "$sum" ] || clash=$((clash+1)); else new=$((new+1)); fi
done < "$PKG/frontend/UPLOAD_FILES.sha256"
ok "frontend assets: $new to add, $clash name clashes with different content" "$([ "$clash" = 0 ] && echo yes || echo no)"
REF="${P33_BACKUP:-$HOME/sadms_release_backups/pre_p33_20261026_195058Z}/BACKUP_SHA256SUMS"
if [ -f "$REF" ]; then
  later=$(find "$HOME/sadms_release_backups" -mindepth 1 -maxdepth 1 -type d -name 'pre_*' ! -name 'pre_p34_*' -newer "$REF" 2>/dev/null | tr '\n' ' ')
  ok "no other release backup newer than P33's pre_p33_20261026_195058Z (no later deployment)${later:+ — found: $later}" "$([ -z "$later" ] && echo yes || echo no)"
else ok "P33's backup pre_p33_20261026_195058Z present (reference for 'no later deployment')" no; fi
PHPV="$(php -r 'echo PHP_VERSION;')"; [ "${PHPV%.*}" = "8.2" ] && ok "PHP 8.2.x CLI ($PHPV; local tests 8.2.33 and 8.5)" yes || ok "PHP 8.2.x CLI ($PHPV)" no
[ -f "$APP_ROOT/vendor/phpoffice/phpspreadsheet/src/PhpSpreadsheet/Spreadsheet.php" ] && ok "vendor phpoffice/phpspreadsheet present (Excel download; P34 adds no dependency)" yes || ok "vendor phpoffice/phpspreadsheet present" no
for f in $(cut -c67- "$PKG/backend/DEPLOY_FILES.sha256" | sed 's#^\./##'); do php -l "$PKG/backend/files/$f" >/dev/null 2>&1 && ok "php -l $f (package)" yes || ok "php -l $f (package)" no; done
php -l "$PKG/tools/p34_check.php" >/dev/null 2>&1 && ok "php -l tools/p34_check.php" yes || ok "php -l tools/p34_check.php" no
free=$(df -Pm "$HOME" | awk 'NR==2{print $4}'); ok "free disk > 1 GB ($free MB)" "$([ "${free:-0}" -gt 1024 ] && echo yes || echo no)"
bad="$(routes_401)"; ok "existing routes answer 401 signed out ($CHECK_ROUTES)${bad:+ — not:$bad}" "$([ -z "$bad" ] && echo yes || echo no)"
CNF="$(dbcnf)"; CLIENT="$(command -v mariadb || command -v mysql)"; DB="$(envval DB_NAME)"
led=$("$CLIENT" --defaults-extra-file="$CNF" -N "$DB" -e "SELECT COUNT(*) FROM schema_migrations"); ok "migration ledger has $LEDGER rows (found $led) — P34 adds no migration" "$([ "$led" = "$LEDGER" ] && echo yes || echo no)"
cols=$("$CLIENT" --defaults-extra-file="$CNF" -N "$DB" -e "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND ((TABLE_NAME = 'order_items' AND COLUMN_NAME IN ('unit_code','weight_kg','volume_ltr','taxable_amount','line_total')) OR (TABLE_NAME = 'orders' AND COLUMN_NAME IN ('round_off','sales_executive_id','order_date')) OR (TABLE_NAME = 'retailers' AND COLUMN_NAME IN ('shop_type','route_id')) OR (TABLE_NAME = 'retailer_addresses' AND COLUMN_NAME IN ('state_code','is_default')))"); rm -f "${CNF:?}"
ok "the columns the report reads exist (12/12; found $cols)" "$([ "$cols" = 12 ] && echo yes || echo no)"
echo "the PACKAGE's report code, read-only, on the live data (staging copy, not installed):"
CR="$(pkg_code_root)"; code_check "$CR" || fail=1; rm -rf "${CR:?}"
echo "expected differences from the old report on the live data (INFO, read-only):"; old_report_info
echo "----"; [ $fail = 0 ] && echo "PREFLIGHT: ALL PASS" || { echo "PREFLIGHT: FAILED — do not continue (no backup, no rollback)"; exit 1; }
