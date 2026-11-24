#!/usr/bin/env bash
# P35 STEP 1 — PREFLIGHT, READ-ONLY. Fresh comparison of the server with the deployed P28d + P29 + P29a + P29b + P32 + P30 +
# P33 + P34 state: whole src/ = P34's after-list (106 files, incl. OrderController 36ef2dc0, VehiclePlanService 1d83bc62,
# OrderService cd5d1019, VehiclePlanController 84e1586b, routes.php d128ec86), the new controller absent, index.html
# cc3f0626, index.php unchanged, ledger 34, no release backup newer than P34's. Verifies that SADMS's own database connections
# run at READ COMMITTED (iso_check: application connection, a transaction opened as the app opens one, no isolation
# override in the package code). Then runs the PACKAGE's code read-only on
# the live data for every company (staging copy outside src/, READ ONLY transaction, plain reads: 7 checks each) and prints
# the existing-data report (summary). Changes nothing. If it fails: STOP — no backup, no rollback.
#   cd ~/release_staging/P35_VEHICLE_PLAN_READINESS_2026-10-29 && bash tools/1_preflight_readonly.sh
set -u
. "$(dirname "$0")/_p35.sh"
( cd "$PKG" && sha256sum -c --quiet SHA256SUMS >/dev/null 2>&1 ) && ok "package checksums (SHA256SUMS)" yes || ok "package checksums (SHA256SUMS)" no
n=$(src_diff "$PKG/backend/EXPECTED_PRODUCTION_SRC.sha256"); ok "live src/ = deployed P34 state (106 files; differences: $n)" "$([ "$n" = 0 ] && echo yes || echo no)"
while read -r sum file; do f="${file#./}"; [ "$(sha256sum "$APP_ROOT/$f" 2>/dev/null | cut -d' ' -f1)" = "$sum" ] && ok "live $f = baseline ${sum:0:8} (P35 replaces it)" yes || ok "live $f = baseline ${sum:0:8}" no; done < "$PKG/backend/BASELINE_FILES.sha256"
for f in $NEW_FILES; do [ ! -e "$APP_ROOT/$f" ] && ok "live $f absent (new in P35)" yes || ok "live $f absent (new in P35)" no; done
[ "$(h16 "$PUB/index.php")" = "$INDEXPHP16" ] && ok "live public_html/index.php = P25 52bb17d4… (not touched)" yes || ok "live public_html/index.php = P25 52bb17d4… (not touched)" no
live="$(h16 "$PUB/index.html")"; ok "live index.html = P34 $OLD_INDEX… (found $live…) — no other frontend live" "$([ "$live" = "$OLD_INDEX" ] && echo yes || echo no)"
new=0; clash=0
while read -r sum file; do f="${file#./}"; [ "$f" = index.html ] && continue
  if [ -e "$PUB/$f" ]; then [ "$(sha256sum "$PUB/$f" | cut -d' ' -f1)" = "$sum" ] || clash=$((clash+1)); else new=$((new+1)); fi
done < "$PKG/frontend/UPLOAD_FILES.sha256"
ok "frontend assets: $new to add, $clash name clashes with different content" "$([ "$clash" = 0 ] && echo yes || echo no)"
REF="${P34_BACKUP:-$HOME/sadms_release_backups/$PREV_BACKUP_NAME}/BACKUP_SHA256SUMS"
if [ -f "$REF" ]; then
  later=$(find "$HOME/sadms_release_backups" -mindepth 1 -maxdepth 1 -type d -name 'pre_*' ! -name 'pre_p35_*' -newer "$REF" 2>/dev/null | tr '\n' ' ')
  ok "no other release backup newer than P34's $PREV_BACKUP_NAME (no later deployment)${later:+ — found: $later}" "$([ -z "$later" ] && echo yes || echo no)"
else ok "P34's backup $PREV_BACKUP_NAME present (reference for 'no later deployment')" no; fi
PHPV="$(php -r 'echo PHP_VERSION;')"; [ "${PHPV%.*}" = "8.2" ] && ok "PHP 8.2.x CLI ($PHPV; local tests 8.2 and 8.5)" yes || ok "PHP 8.2.x CLI ($PHPV)" no
for f in $(cut -c67- "$PKG/backend/DEPLOY_FILES.sha256" | sed 's#^\./##'); do php -l "$PKG/backend/files/$f" >/dev/null 2>&1 && ok "php -l $f (package)" yes || ok "php -l $f (package)" no; done
php -l "$PKG/tools/p35_check.php" >/dev/null 2>&1 && ok "php -l tools/p35_check.php" yes || ok "php -l tools/p35_check.php" no
free=$(df -Pm "$HOME" | awk 'NR==2{print $4}'); ok "free disk > 1 GB ($free MB)" "$([ "${free:-0}" -gt 1024 ] && echo yes || echo no)"
bad="$(routes_401)"; ok "existing routes answer 401 signed out ($CHECK_ROUTES)${bad:+ — not:$bad}" "$([ -z "$bad" ] && echo yes || echo no)"
CNF="$(dbcnf)"; CLIENT="$(command -v mariadb || command -v mysql)"; DB="$(envval DB_NAME)"
led=$("$CLIENT" --defaults-extra-file="$CNF" -N "$DB" -e "SELECT COUNT(*) FROM schema_migrations"); ok "migration ledger has $LEDGER rows (found $led) — P35 adds no migration" "$([ "$led" = "$LEDGER" ] && echo yes || echo no)"
tbl=$("$CLIENT" --defaults-extra-file="$CNF" -N "$DB" -e "SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND ((TABLE_NAME = 'settings' AND INDEX_NAME = 'uq_settings') OR (TABLE_NAME = 'vehicle_plan_orders' AND INDEX_NAME = 'uq_vpo_active_order'))")
ok "settings(tenant_id,key) and vehicle_plan_orders(active_order_id) unique keys exist (index columns found: $tbl)" "$([ "${tbl:-0}" -ge 3 ] && echo yes || echo no)"
on=$("$CLIENT" --defaults-extra-file="$CNF" -N "$DB" -e "SELECT COUNT(*) FROM settings WHERE \`key\` = 'vehicle_planning.required'"); rm -f "${CNF:?}"
ok "no company has the P35 switch row yet ($on) — every company starts OFF" "$([ "$on" = 0 ] && echo yes || echo no)"
echo "the PACKAGE's code, read-only, on the live data (staging copy, not installed):"
CR="$(pkg_code_root)"; iso_check "$CR" || fail=1; code_check "$CR" || fail=1; rm -rf "${CR:?}"
echo "existing-data report (INFO, read-only):"; bash "$PKG/tools/0_p35_existing_data_report_readonly.sh" | sed 's/^/INFO  /'
echo "----"; [ $fail = 0 ] && echo "PREFLIGHT: ALL PASS" || { echo "PREFLIGHT: FAILED — do not continue (no backup, no rollback)"; exit 1; }
