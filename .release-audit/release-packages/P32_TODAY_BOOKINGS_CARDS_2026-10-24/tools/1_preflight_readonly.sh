#!/usr/bin/env bash
# P32 STEP 1 — PREFLIGHT, READ-ONLY. Fresh comparison of the server with the deployed P28d + P29 + P29a + P29b state (src/
# 104 files, routes.php 05dd55a2…, Clock 6d1fb9ab…, OrderController ab0ed361…, DashboardController 174bc0fa…, index.html
# f6589dba…, ledger 34). Changes nothing. Also prints (INFO, read-only) how the last 30 days' orders were created, and STOPS
# if any order's source and creator role disagree (listed for review; pass only with P32_MISMATCH_ACKNOWLEDGED=<exact count>).
# If it fails: STOP — no backup, no rollback.
#   cd ~/release_staging/P32_TODAY_BOOKINGS_CARDS_2026-10-24 && bash tools/1_preflight_readonly.sh
#   (after the owner reviewed listed mismatches:  P32_MISMATCH_ACKNOWLEDGED=<n> bash tools/1_preflight_readonly.sh)
set -u
. "$(dirname "$0")/_p32.sh"
( cd "$PKG" && sha256sum -c --quiet SHA256SUMS >/dev/null 2>&1 ) && ok "package checksums (SHA256SUMS)" yes || ok "package checksums (SHA256SUMS)" no
n=$(src_diff "$PKG/backend/EXPECTED_PRODUCTION_SRC.sha256"); ok "live src/ = deployed P28d + P29 + P29a + P29b state (104 files; differences: $n)" "$([ "$n" = 0 ] && echo yes || echo no)"
while read -r sum file; do f="${file#./}"
  [ "$(sha256sum "$APP_ROOT/$f" | cut -d' ' -f1)" = "$sum" ] && ok "live $f = P29b baseline ${sum:0:16}…" yes || ok "live $f = P29b baseline ${sum:0:16}…" no
done < "$PKG/backend/BASELINE_FILES.sha256"
[ "$(sha256sum "$APP_ROOT/src/routes.php" | cut -d' ' -f1)" = "$ROUTES_SHA" ] && ok "live src/routes.php = 05dd55a2… (P32 does not change it)" yes || ok "live src/routes.php = 05dd55a2…" no
[ "$(h16 "$PUB/index.php")" = "$INDEXPHP16" ] && ok "live public_html/index.php = P25 52bb17d4… (not touched)" yes || ok "live public_html/index.php = P25 52bb17d4… (not touched)" no
live="$(h16 "$PUB/index.html")"; ok "live index.html = P29b $OLD_INDEX… (found $live…) — P30/P31 or any other frontend NOT live" "$([ "$live" = "$OLD_INDEX" ] && echo yes || echo no)"
new=0; clash=0
while read -r sum file; do f="${file#./}"; [ "$f" = index.html ] && continue
  if [ -e "$PUB/$f" ]; then [ "$(sha256sum "$PUB/$f" | cut -d' ' -f1)" = "$sum" ] || clash=$((clash+1)); else new=$((new+1)); fi
done < "$PKG/frontend/UPLOAD_FILES.sha256"
ok "frontend assets: $new to add, $clash name clashes with different content" "$([ "$clash" = 0 ] && echo yes || echo no)"
REF="${P29B_BACKUP:-$HOME/sadms_release_backups/pre_p29b_20261023_113658Z}/BACKUP_SHA256SUMS"
if [ -f "$REF" ]; then
  later=$(find "$HOME/sadms_release_backups" -mindepth 1 -maxdepth 1 -type d -name 'pre_*' ! -name 'pre_p32_*' -newer "$REF" 2>/dev/null | tr '\n' ' ')
  ok "no other release backup newer than P29b's pre_p29b_20261023_113658Z (no later deployment)${later:+ — found: $later}" "$([ -z "$later" ] && echo yes || echo no)"
else ok "P29b's backup pre_p29b_20261023_113658Z present (reference for 'no later deployment')" no; fi
PHPV="$(php -r 'echo PHP_VERSION;')"; [ "${PHPV%.*}" = "8.2" ] && ok "PHP 8.2.x CLI ($PHPV; local tests 8.2.33 and 8.5.9)" yes || ok "PHP 8.2.x CLI ($PHPV)" no
for f in $(cut -c67- "$PKG/backend/DEPLOY_FILES.sha256" | sed 's#^\./##'); do php -l "$PKG/backend/files/$f" >/dev/null 2>&1 && ok "php -l $f (package)" yes || ok "php -l $f (package)" no; done
php -l "$PKG/tools/p32_check.php" >/dev/null 2>&1 && ok "php -l tools/p32_check.php" yes || ok "php -l tools/p32_check.php" no
free=$(df -Pm "$HOME" | awk 'NR==2{print $4}'); ok "free disk > 1 GB ($free MB)" "$([ "${free:-0}" -gt 1024 ] && echo yes || echo no)"
bad="$(routes_401)"; ok "routes answer 401 signed out ($CHECK_ROUTES)${bad:+ — not:$bad}" "$([ -z "$bad" ] && echo yes || echo no)"
CNF="$(dbcnf)"; CLIENT="$(command -v mariadb || command -v mysql)"; DB="$(envval DB_NAME)"
led=$("$CLIENT" --defaults-extra-file="$CNF" -N "$DB" -e "SELECT COUNT(*) FROM schema_migrations"); ok "migration ledger has $LEDGER rows (M15 applied; found $led) — P32 adds no migration" "$([ "$led" = "$LEDGER" ] && echo yes || echo no)"
cols=$("$CLIENT" --defaults-extra-file="$CNF" -N "$DB" -e "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND ((TABLE_NAME = 'orders' AND COLUMN_NAME IN ('order_date','source','placed_by_user_id','total_amount','deleted_at')) OR (TABLE_NAME = 'users' AND COLUMN_NAME IN ('role','tenant_id')))"); rm -f "${CNF:?}"
ok "every column P32 reads exists (7/7; found $cols)" "$([ "$cols" = 7 ] && echo yes || echo no)"
php "$PKG/tools/p32_check.php" "$APP_ROOT" info || ok "read-only order-creator summary ran" no
# STOP GATE (owner, 2026-10-24): any order whose source and creator role disagree would be left out of the salesperson
# bookings; the preflight fails and lists them for review. Only the exact count, acknowledged after review, lets it pass.
php "$PKG/tools/p32_check.php" "$APP_ROOT" gate "${P32_MISMATCH_ACKNOWLEDGED:-}" || fail=1
CNF="$(dbcnf)"
fkr=$("$CLIENT" --defaults-extra-file="$CNF" -N "$DB" -e "SELECT DELETE_RULE FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND CONSTRAINT_NAME = 'fk_orders_placedby'"); rm -f "${CNF:?}"
ok "fk_orders_placedby is ON DELETE RESTRICT (a login that created orders cannot be hard-deleted; found: ${fkr:-none})" "$([ "$fkr" = RESTRICT ] && echo yes || echo no)"
echo "----"; [ $fail = 0 ] && echo "PREFLIGHT: ALL PASS" || { echo "PREFLIGHT: FAILED — do not continue (no backup, no rollback)"; exit 1; }
