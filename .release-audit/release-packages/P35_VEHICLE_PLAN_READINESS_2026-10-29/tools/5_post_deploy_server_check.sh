#!/usr/bin/env bash
# P35 STEP 5 — POST-DEPLOY SERVER CHECK, READ-ONLY, independent of step 3 (never re-run to obtain a pass; a FAIL means the
# guarded rollback, MANIFEST §6): files, whole src/ (107 = P34's 106 with five replaced + 1 new), modes, data unchanged
# (ledger equal, nothing else may shrink), the per-company switch still OFF everywhere, HTTP with the package's bytes, old
# and new routes protected, and the installed code run server-side (read-only) for every company.
#   bash tools/5_post_deploy_server_check.sh <backup-dir>      (SITE_URL defaults to https://sadms.shop)
set -u
. "$(dirname "$0")/_p35.sh"
BK="${1:?usage: 5_post_deploy_server_check.sh <backup dir>}"
backend_installed && ok "installed backend files = package (6)" yes || ok "installed backend files = package (6)" no
n=$(src_diff "$PKG/backend/EXPECTED_SRC_AFTER_P35.sha256"); ok "whole live src/ = expected after P35 (107 files; differences: $n)" "$([ "$n" = 0 ] && echo yes || echo no)"
unreadable=0
for f in $(cut -c67- "$PKG/backend/DEPLOY_FILES.sha256" | sed 's#^\./##'); do [ $(( $(stat -c %a "$APP_ROOT/$f") % 10 & 4 )) -ne 0 ] || unreadable=$((unreadable+1)); done
for f in $(cut -c67- "$PKG/frontend/UPLOAD_FILES.sha256" | sed 's#^\./##'); do [ $(( $(stat -c %a "$PUB/$f") % 10 & 4 )) -ne 0 ] || unreadable=$((unreadable+1)); done
ok "installed files readable by the web server (mode o+r; unreadable: $unreadable)" "$([ "$unreadable" = 0 ] && echo yes || echo no)"
leftover=$(find "$APP_ROOT/src" "$PUB" -maxdepth 4 -name '*.p35.tmp' | wc -l); ok "no staging leftovers (*.p35.tmp: $leftover)" "$([ "$leftover" = 0 ] && echo yes || echo no)"
[ "$(h16 "$PUB/index.php")" = "$INDEXPHP16" ] && ok "public_html/index.php unchanged (52bb17d4…)" yes || ok "public_html/index.php unchanged (52bb17d4…)" no
[ "$(h16 "$PUB/index.html")" = "$NEW_INDEX" ] && ok "live index.html = P35 $NEW_INDEX…" yes || ok "live index.html = P35 $NEW_INDEX…" no
removed=$(cd "$PUB" && cut -c67- "$BK/public_html_sha256_before.txt" | while read -r f; do [ -e "$f" ] || echo x; done | wc -l); ok "no previously deployed public_html file removed ($removed)" "$([ "$removed" = 0 ] && echo yes || echo no)"
changed=$(cd "$PUB" && grep -v '  \./index.html$' "$BK/public_html_sha256_before.txt" | sha256sum -c --quiet 2>/dev/null | grep -c FAILED); ok "no previously deployed public_html file changed except index.html ($changed)" "$([ "$changed" = 0 ] && echo yes || echo no)"
CNF="$(dbcnf)"; CLIENT="$(command -v mariadb || command -v mysql)"; DB="$(envval DB_NAME)"
while IFS=$'\t' read -r t before; do now=$("$CLIENT" --defaults-extra-file="$CNF" -N "$DB" -e "SELECT COUNT(*) FROM \`$t\`")
  if [ "$t" = schema_migrations ]; then ok "$(printf '%-20s before %s, now %s (must be equal: no migration)' "$t" "$before" "$now")" "$([ "$now" = "$before" ] && echo yes || echo no)"
  else ok "$(printf '%-20s before %s, now %s (may only grow through normal use)' "$t" "$before" "$now")" "$([ "$now" -ge "$before" ] && echo yes || echo no)"; fi
done < "$BK/business_counts_before.tsv"
on=$("$CLIENT" --defaults-extra-file="$CNF" -N "$DB" -e "SELECT COUNT(*) FROM settings WHERE \`key\` = 'vehicle_planning.required' AND value = '1'"); rm -f "${CNF:?}"
ok "the switch \"dispatch only through a vehicle plan\" is ON for no company ($on) — deployment never turns it on" "$([ "$on" = 0 ] && echo yes || echo no)"
read -r c s <<<"$(http_get "$SITE_URL/")"; ok "HTTP GET / -> $c, body = index.html $NEW_INDEX…" "$([ "$c" = 200 ] && [ "${s:0:16}" = "$NEW_INDEX" ] && echo yes || echo no)"
hb=0; hn=0
for a in $( { grep -oE 'assets/[^"]+\.(js|css)' "$PKG/frontend/dist/index.html"; cat "$PKG/frontend/NEW_ASSETS.txt"; } | sort -u); do
  hn=$((hn+1)); want=$(grep "  \./$a\$" "$PKG/frontend/UPLOAD_FILES.sha256" | cut -d' ' -f1)
  read -r c s <<<"$(http_get "$SITE_URL/$a")"; { [ "$c" = 200 ] && [ "$s" = "$want" ]; } || { hb=$((hb+1)); echo "      $a -> $c"; }
done
ok "HTTP GET of entry files + every new asset ($hn): 200 with the package's bytes (failures: $hb)" "$([ $hb = 0 ] && echo yes || echo no)"
for r in $CHECK_ROUTES $NEW_ROUTES; do c=$(http_code "$SITE_URL/api/v1$r"); ok "HTTP $r without sign-in -> 401 (protected) [$c]" "$([ "$c" = 401 ] && echo yes || echo no)"; [ "$c" = 401 ] || http_diag "$SITE_URL/api/v1$r"; done
iso_check || fail=1
code_check || fail=1
echo "INFO  signed-in checks (owner): POST_DEPLOY_CHECKLIST.md"
echo "----"; [ $fail = 0 ] && echo "SERVER CHECK: ALL PASS" || { echo "SERVER CHECK: FAILED — guarded rollback: tools/9_rollback.sh $BK --check, then tools/9_rollback.sh $BK only if the check passes"; exit 1; }
