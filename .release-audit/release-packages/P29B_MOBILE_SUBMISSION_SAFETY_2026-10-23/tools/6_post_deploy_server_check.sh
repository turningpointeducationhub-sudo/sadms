#!/usr/bin/env bash
# P29b STEP 6 — POST-DEPLOY SERVER CHECK, READ-ONLY, independent of steps 3–5 (never re-run to obtain a pass; a FAIL means the
# guarded rollback, MANIFEST §6): files, whole src/ (104 = P29a's with 3 files replaced), routes.php unchanged, modes, M15,
# data counts, HTTP with the package's bytes, write routes protected, and the installed code run
# server-side (read-only) against the live schema. It creates NO order and NO retailer.
#   bash tools/6_post_deploy_server_check.sh <backup-dir>      (SITE_URL defaults to https://sadms.shop)
set -u
. "$(dirname "$0")/_p29b.sh"
BK="${1:?usage: 6_post_deploy_server_check.sh <backup dir>}"
(cd "$APP_ROOT" && sed 's#  \./#  #' "$PKG/backend/DEPLOY_FILES.sha256" > "$HOME/.p29b_df" && sha256sum -c --quiet "$HOME/.p29b_df" >/dev/null 2>&1) && ok "installed backend files = package (3)" yes || ok "installed backend files = package (3)" no; rm -f "${HOME:?}/.p29b_df"
n=$(src_diff "$PKG/backend/EXPECTED_SRC_AFTER_P29B.sha256"); ok "whole live src/ = expected after P29b (104 files; differences: $n)" "$([ "$n" = 0 ] && echo yes || echo no)"
[ "$(sha256sum "$APP_ROOT/src/routes.php" | cut -d' ' -f1)" = "$ROUTES_SHA" ] && ok "routes.php unchanged (05dd55a2…)" yes || ok "routes.php unchanged (05dd55a2…)" no
unreadable=0
for f in $(cut -c67- "$PKG/backend/DEPLOY_FILES.sha256" | sed 's#^\./##'); do [ $(( $(stat -c %a "$APP_ROOT/$f") % 10 & 4 )) -ne 0 ] || unreadable=$((unreadable+1)); done
for f in $(cut -c67- "$PKG/frontend/UPLOAD_FILES.sha256" | sed 's#^\./##'); do [ $(( $(stat -c %a "$PUB/$f") % 10 & 4 )) -ne 0 ] || unreadable=$((unreadable+1)); done
ok "installed files readable by the web server (mode o+r; unreadable: $unreadable)" "$([ "$unreadable" = 0 ] && echo yes || echo no)"
leftover=$(find "$APP_ROOT/src" "$PUB" -maxdepth 3 -name '*.p29b.tmp' | wc -l); ok "no staging leftovers (*.p29b.tmp: $leftover)" "$([ "$leftover" = 0 ] && echo yes || echo no)"
[ "$(h16 "$PUB/index.php")" = "52bb17d4e96d2faf" ] && ok "public_html/index.php unchanged (52bb17d4…)" yes || ok "public_html/index.php unchanged (52bb17d4…)" no
[ "$(h16 "$PUB/index.html")" = "$NEW_INDEX" ] && ok "live index.html = P29b $NEW_INDEX…" yes || ok "live index.html = P29b $NEW_INDEX…" no
removed=$(cd "$PUB" && cut -c67- "$BK/public_html_sha256_before.txt" | while read -r f; do [ -e "$f" ] || echo x; done | wc -l); ok "no previously deployed public_html file removed ($removed)" "$([ "$removed" = 0 ] && echo yes || echo no)"
changed=$(cd "$PUB" && grep -v '  \./index.html$' "$BK/public_html_sha256_before.txt" | sha256sum -c --quiet 2>/dev/null | grep -c FAILED); ok "no previously deployed public_html file changed except index.html ($changed)" "$([ "$changed" = 0 ] && echo yes || echo no)"
CNF="$(dbcnf)"; CLIENT="$(command -v mariadb || command -v mysql)"; DB="$(envval DB_NAME)"
while IFS=$'\t' read -r t before; do now=$("$CLIENT" --defaults-extra-file="$CNF" -N "$DB" -e "SELECT COUNT(*) FROM \`$t\`")
  if [ "$t" = schema_migrations ]; then m15=$("$CLIENT" --defaults-extra-file="$CNF" -N "$DB" -e "SELECT COUNT(*) FROM schema_migrations WHERE filename = '$M15.sql'")
    # +1 when M15 was applied in this run; +0 when it was already there from an earlier rolled-back attempt (backup taken after it)
    ok "$(printf '%-18s before %s, now %s (M15 recorded once; nothing else added)' "$t" "$before" "$now")" "$([ "$m15" = 1 ] && [ "$now" -ge "$before" ] && [ "$now" -le "$((before+1))" ] && [ "$now" = "$((LEDGER_BEFORE+1))" ] && echo yes || echo no)"
  else ok "$(printf '%-18s before %s, now %s (may only grow through normal use)' "$t" "$before" "$now")" "$([ "$now" -ge "$before" ] && echo yes || echo no)"; fi
done < "$BK/business_counts_before.tsv"; rm -f "${CNF:?}"
read -r c s <<<"$(http_get "$SITE_URL/")"; ok "HTTP GET / -> $c, body = index.html $NEW_INDEX…" "$([ "$c" = 200 ] && [ "${s:0:16}" = "$NEW_INDEX" ] && echo yes || echo no)"
hb=0; hn=0
for a in $( { grep -oE 'assets/[^"]+\.(js|css)' "$PKG/frontend/dist/index.html"; cat "$PKG/frontend/NEW_ASSETS.txt"; } | sort -u); do
  hn=$((hn+1)); want=$(grep "  \./$a\$" "$PKG/frontend/UPLOAD_FILES.sha256" | cut -d' ' -f1)
  read -r c s <<<"$(http_get "$SITE_URL/$a")"; { [ "$c" = 200 ] && [ "$s" = "$want" ]; } || { hb=$((hb+1)); echo "      $a -> $c"; }
done
ok "HTTP GET of entry files + every new asset ($hn): 200 with the package's bytes (failures: $hb)" "$([ $hb = 0 ] && echo yes || echo no)"
bad=$(routes_401); ok "signed out: POST /orders, POST /retailers, P29 report, P28d loading-check route -> 401 (bad:${bad:- none})" "$([ -z "$bad" ] && echo yes || echo no)"
code_check || fail=1
echo "INFO  signed-in checks (owner) and the field confirmation (Sales Executive's phone): POST_DEPLOY_CHECKLIST.md"
echo "----"; [ $fail = 0 ] && echo "SERVER CHECK: ALL PASS" || { echo "SERVER CHECK: FAILED — guarded rollback: tools/9_rollback.sh $BK --check, then tools/9_rollback.sh $BK only if the check passes"; exit 1; }
