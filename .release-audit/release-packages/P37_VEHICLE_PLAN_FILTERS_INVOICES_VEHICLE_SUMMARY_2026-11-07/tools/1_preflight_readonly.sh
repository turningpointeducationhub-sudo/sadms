#!/usr/bin/env bash
# P37 STEP 1 — PREFLIGHT, READ-ONLY. Fresh comparison of the server with the deployed P36 state (src/ 107 files = P36's after-list,
# the three files P37 replaces = P36's, routes.php bd196252…, index.html 7ee514a3…, ledger 34, PhpSpreadsheet 5.9.0, no release backup
# newer than P36's). Changes nothing. If it fails: STOP — no backup, no rollback.
#   cd ~/release_staging/P37_VEHICLE_PLAN_FILTERS_INVOICES_VEHICLE_SUMMARY_2026-11-07 && bash tools/1_preflight_readonly.sh
set -u
. "$(dirname "$0")/_p37.sh"
( cd "$PKG" && sha256sum -c --quiet SHA256SUMS >/dev/null 2>&1 ) && ok "package checksums (SHA256SUMS)" yes || ok "package checksums (SHA256SUMS)" no
# ---- WHICH SERVER, WHICH PATH, WHICH DOMAIN — verified on the machine itself, before anything else is trusted. Local release
# records do not establish the current remote state; every comparison below is made fresh against the live files.
echo "INFO  host $(hostname) · user $(id -un) · APP_ROOT $APP_ROOT (real path $(cd "$APP_ROOT" 2>/dev/null && pwd -P || echo MISSING)) · $(date -u +%Y-%m-%dT%H:%M:%SZ)"
[ -d "$APP_ROOT/src" ] && [ -f "$APP_ROOT/.env" ] && [ -f "$PUB/index.php" ] && [ -f "$PUB/index.html" ] && ok "APP_ROOT $APP_ROOT is a SADMS application root (src/, .env, public_html/index.php and index.html present)" yes || ok "APP_ROOT $APP_ROOT is a SADMS application root (src/, .env, public_html/index.php, index.html)" no
[ "$(cd "$APP_ROOT" 2>/dev/null && pwd -P)" = "$(cd "$HOME/domains/sadms.shop" 2>/dev/null && pwd -P)" ] && ok "APP_ROOT is this account's domains/sadms.shop (not another site such as coupgrade.com or a VPS app)" yes || ok "APP_ROOT is this account's domains/sadms.shop" no
case "$APP_ROOT" in *coupgrade*|*crm*) ok "APP_ROOT is not coupgrade.com or the CRM" no;; *) ok "APP_ROOT is not coupgrade.com or the CRM" yes;; esac
read -r hc hs <<<"$(http_get "$SITE_URL/")"; { [ "$hc" = 200 ] && [ "$hs" = "$(h64 "$PUB/index.html")" ]; } && ok "the domain $SITE_URL serves exactly this path's public_html/index.html (domain → path mapping proven)" yes || ok "the domain $SITE_URL serves exactly this path's public_html/index.html (HTTP $hc)" no
[ "$(grep -E '^APP_ENV=' "$APP_ROOT/.env" | cut -d= -f2 | tr -d ' "'"'"'')" = production ] && ok "APP_ENV is production (value only; no other .env content is read or printed)" yes || ok "APP_ENV is production" no
n=$(src_diff "$PKG/backend/EXPECTED_PRODUCTION_SRC.sha256"); ok "live src/ = deployed P36 state ($SRC_COUNT files; differences: $n)" "$([ "$n" = 0 ] && echo yes || echo no)"
while read -r sum file; do f="${file#./}"
  [ "$(sha256sum "$APP_ROOT/$f" | cut -d' ' -f1)" = "$sum" ] && ok "live $f = P36 baseline ${sum:0:16}…" yes || ok "live $f = P36 baseline ${sum:0:16}…" no
done < "$PKG/backend/BASELINE_FILES.sha256"
[ "$(sha256sum "$APP_ROOT/src/routes.php" | cut -d' ' -f1)" = "$ROUTES_BEFORE" ] && ok "live src/routes.php = bd196252… (P36)" yes || ok "live src/routes.php = bd196252… (P36)" no
[ "$(h16 "$PUB/index.php")" = "$INDEXPHP16" ] && ok "live public_html/index.php = P25 52bb17d4… (not touched)" yes || ok "live public_html/index.php = P25 52bb17d4… (not touched)" no
live="$(h64 "$PUB/index.html")"; ok "live index.html = P36 $OLD_INDEX (found $live) — no other frontend live" "$([ "$live" = "$OLD_INDEX" ] && echo yes || echo no)"
new=0; clash=0
while read -r sum file; do f="${file#./}"; [ "$f" = index.html ] && continue
  if [ -e "$PUB/$f" ]; then [ "$(sha256sum "$PUB/$f" | cut -d' ' -f1)" = "$sum" ] || clash=$((clash+1)); else new=$((new+1)); fi
done < "$PKG/frontend/UPLOAD_FILES.sha256"
ok "frontend assets: $new to add, $clash name clashes with different content" "$([ "$clash" = 0 ] && echo yes || echo no)"
REF="$HOME/sadms_release_backups/$PREV_BACKUP_NAME/BACKUP_SHA256SUMS"
if [ -f "$REF" ]; then
  later=$(find "$HOME/sadms_release_backups" -mindepth 1 -maxdepth 1 -type d -name 'pre_*' ! -name 'pre_p37_*' -newer "$REF" 2>/dev/null | tr '\n' ' ')
  ok "no other release backup newer than P36's $PREV_BACKUP_NAME (no later deployment)${later:+ — found: $later}" "$([ -z "$later" ] && echo yes || echo no)"
else ok "P36's backup $PREV_BACKUP_NAME present (reference for 'no later deployment')" no; fi
# no later deployment, from the live state itself: every src/ file is a P36 file (checked above), no staging leftovers, no unexpected top-level backup, no *.tmp from an interrupted install
left=$(find "$APP_ROOT/src" "$PUB" -maxdepth 3 \( -name '*.p37.tmp' -o -name '*.rb.tmp' \) 2>/dev/null | wc -l); ok "no leftovers of an interrupted P37 install or rollback ($left)" "$([ "$left" = 0 ] && echo yes || echo no)"
echo "INFO  newest release backups on this host: $(ls -1dt "$HOME"/sadms_release_backups/pre_* 2>/dev/null | head -3 | xargs -n1 basename 2>/dev/null | tr '\n' ' ')"
PHPV="$(php -r 'echo PHP_VERSION;')"; [ "${PHPV%.*}" = "8.2" ] && ok "PHP 8.2.x CLI ($PHPV; local tests 8.5, one 8.2 container run)" yes || ok "PHP 8.2.x CLI ($PHPV)" no
php "$PKG/tools/p37_check.php" "$APP_ROOT" phpspreadsheet >/dev/null 2>&1 && ok "vendor phpoffice/phpspreadsheet = 5.9.0 (as tested; P37 adds no dependency)" yes || ok "vendor phpoffice/phpspreadsheet = 5.9.0" no
for f in $(cut -c67- "$PKG/backend/DEPLOY_FILES.sha256" | sed 's#^\./##'); do php -l "$PKG/backend/files/$f" >/dev/null 2>&1 && ok "php -l $f (package)" yes || ok "php -l $f (package)" no; done
php -l "$PKG/tools/p37_check.php" >/dev/null 2>&1 && ok "php -l tools/p37_check.php" yes || ok "php -l tools/p37_check.php" no
free=$(df -Pm "$HOME" | awk 'NR==2{print $4}'); ok "free disk > 1 GB ($free MB)" "$([ "${free:-0}" -gt 1024 ] && echo yes || echo no)"
bad="$(routes_401 "$CHECK_ROUTES_P36")"; ok "routes answer 401 signed out ($CHECK_ROUTES_P36)${bad:+ — not:$bad}" "$([ -z "$bad" ] && echo yes || echo no)"
CNF="$(dbcnf)"; CLIENT="$(command -v mariadb || command -v mysql)"; DB="$(envval DB_NAME)"
led=$("$CLIENT" --defaults-extra-file="$CNF" -N "$DB" -e "SELECT COUNT(*) FROM schema_migrations"); ok "migration ledger has $LEDGER rows (found $led) — P37 adds no migration" "$([ "$led" = "$LEDGER" ] && echo yes || echo no)"
cols=$("$CLIENT" --defaults-extra-file="$CNF" -N "$DB" -e "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND ((TABLE_NAME = 'invoices' AND COLUMN_NAME IN ('order_id','invoice_number','total_amount')) OR (TABLE_NAME = 'orders' AND COLUMN_NAME IN ('sales_executive_id','order_date')) OR (TABLE_NAME = 'vehicle_plans' AND COLUMN_NAME IN ('vehicle_id','plan_date','driver_name','driver_phone')) OR (TABLE_NAME = 'tenants' AND COLUMN_NAME IN ('name','legal_name')) OR (TABLE_NAME = 'vehicles' AND COLUMN_NAME IN ('code','registration_number')))")
ok "every column P37 reads exists (13/13; found $cols)" "$([ "$cols" = 13 ] && echo yes || echo no)"
rm -f "${CNF:?}"
php "$PKG/tools/p37_check.php" "$APP_ROOT" info || ok "read-only summary ran" no
echo "----"; [ $fail = 0 ] && echo "PREFLIGHT: ALL PASS" || { echo "PREFLIGHT: FAILED — do not continue (no backup, no rollback)"; exit 1; }
