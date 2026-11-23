#!/usr/bin/env bash
# P36 STEP 5 — POST-DEPLOY SERVER CHECK, READ-ONLY, independent of step 3 (never re-run to obtain a pass; a FAIL means the
# guarded rollback, MANIFEST §6): files, whole src/ (107 = P35's with the 3 CA export files replaced), routes.php unchanged,
# modes, data unchanged, saved CA export batches unchanged, HTTP with the package's bytes, routes protected, and the installed
# CA export code run server-side (read-only) for every company.
#   bash tools/5_post_deploy_server_check.sh <backup-dir>      (SITE_URL defaults to https://sadms.shop)
set -u
. "$(dirname "$0")/_p36.sh"
BK="${1:?usage: 5_post_deploy_server_check.sh <backup dir>}"
(cd "$APP_ROOT" && sed 's#  \./#  #' "$PKG/backend/DEPLOY_FILES.sha256" > "$HOME/.p36_df" && sha256sum -c --quiet "$HOME/.p36_df" >/dev/null 2>&1) && ok "installed backend files = package (3)" yes || ok "installed backend files = package (3)" no; rm -f "${HOME:?}/.p36_df"
n=$(src_diff "$PKG/backend/EXPECTED_SRC_AFTER_P36.sha256"); ok "whole live src/ = expected after P36 ($SRC_COUNT files; differences: $n)" "$([ "$n" = 0 ] && echo yes || echo no)"
[ "$(sha256sum "$APP_ROOT/src/routes.php" | cut -d' ' -f1)" = "$ROUTES_SHA" ] && ok "routes.php unchanged (bd196252…)" yes || ok "routes.php unchanged (bd196252…)" no
unreadable=0
for f in $(cut -c67- "$PKG/backend/DEPLOY_FILES.sha256" | sed 's#^\./##'); do [ $(( $(stat -c %a "$APP_ROOT/$f") % 10 & 4 )) -ne 0 ] || unreadable=$((unreadable+1)); done
for f in $(cut -c67- "$PKG/frontend/UPLOAD_FILES.sha256" | sed 's#^\./##'); do [ $(( $(stat -c %a "$PUB/$f") % 10 & 4 )) -ne 0 ] || unreadable=$((unreadable+1)); done
ok "installed files readable by the web server (mode o+r; unreadable: $unreadable)" "$([ "$unreadable" = 0 ] && echo yes || echo no)"
echo "INFO  modes of the installed files: $( { for f in $(cut -c67- "$PKG/backend/DEPLOY_FILES.sha256" | sed 's#^\./##'); do stat -c %a "$APP_ROOT/$f"; done; for f in $(cut -c67- "$PKG/frontend/UPLOAD_FILES.sha256" | sed 's#^\./##'); do stat -c %a "$PUB/$f"; done; } | sort | uniq -c | tr -s ' ' | tr '\n' ';')"
leftover=$(find "$APP_ROOT/src" "$PUB" -maxdepth 3 -name '*.p36.tmp' | wc -l); ok "no staging leftovers (*.p36.tmp: $leftover)" "$([ "$leftover" = 0 ] && echo yes || echo no)"
[ "$(h16 "$PUB/index.php")" = "$INDEXPHP16" ] && ok "public_html/index.php unchanged (52bb17d4…)" yes || ok "public_html/index.php unchanged (52bb17d4…)" no
[ "$(h16 "$PUB/index.html")" = "$NEW_INDEX" ] && ok "live index.html = P36 $NEW_INDEX…" yes || ok "live index.html = P36 $NEW_INDEX…" no
removed=$(cd "$PUB" && cut -c67- "$BK/public_html_sha256_before.txt" | while read -r f; do [ -e "$f" ] || echo x; done | wc -l); ok "no previously deployed public_html file removed ($removed)" "$([ "$removed" = 0 ] && echo yes || echo no)"
changed=$(cd "$PUB" && grep -v '  \./index.html$' "$BK/public_html_sha256_before.txt" | sha256sum -c --quiet 2>/dev/null | grep -c FAILED); ok "no previously deployed public_html file changed except index.html ($changed)" "$([ "$changed" = 0 ] && echo yes || echo no)"
CNF="$(dbcnf)"; CLIENT="$(command -v mariadb || command -v mysql)"; DB="$(envval DB_NAME)"
while IFS=$'\t' read -r t before; do now=$("$CLIENT" --defaults-extra-file="$CNF" -N "$DB" -e "SELECT COUNT(*) FROM \`$t\`")
  if [ "$t" = schema_migrations ]; then ok "$(printf '%-18s before %s, now %s (must be equal: no migration)' "$t" "$before" "$now")" "$([ "$now" = "$before" ] && echo yes || echo no)"
  else ok "$(printf '%-18s before %s, now %s (may only grow through normal use)' "$t" "$before" "$now")" "$([ "$now" -ge "$before" ] && echo yes || echo no)"; fi
done < "$BK/business_counts_before.tsv"; rm -f "${CNF:?}"
now="$(mktemp)"; php "$PKG/tools/p36_check.php" "$APP_ROOT" batches > "$now"
gone=0; while IFS=$'\t' read -r id _ _ ver sha act; do grep -q -F "$id	" "$now" || { gone=$((gone+1)); continue; }
  line=$(grep -F "$id	" "$now"); [ "$(echo "$line" | cut -f4-6)" = "$(printf '%s\t%s\t%s' "$ver" "$sha" "$act")" ] || gone=$((gone+1)); done < "$BK/ca_export_batches_before.tsv"
ok "every saved CA export batch from before ($(wc -l < "$BK/ca_export_batches_before.tsv")): same profile version and the same stored bytes (differences: $gone)" "$([ "$gone" = 0 ] && echo yes || echo no)"; rm -f "$now"
read -r c s <<<"$(http_get "$SITE_URL/")"; ok "HTTP GET / -> $c, body = index.html $NEW_INDEX…" "$([ "$c" = 200 ] && [ "${s:0:16}" = "$NEW_INDEX" ] && echo yes || echo no)"
hb=0; hn=0
for a in $( { grep -oE 'assets/[^"]+\.(js|css)' "$PKG/frontend/dist/index.html"; cat "$PKG/frontend/NEW_ASSETS.txt"; } | sort -u); do
  hn=$((hn+1)); want=$(grep "  \./$a\$" "$PKG/frontend/UPLOAD_FILES.sha256" | cut -d' ' -f1)
  read -r c s <<<"$(http_get "$SITE_URL/$a")"; { [ "$c" = 200 ] && [ "$s" = "$want" ]; } || { hb=$((hb+1)); echo "      $a -> $c"; }
done
ok "HTTP GET of entry files + every new asset ($hn): 200 with the package's bytes (failures: $hb)" "$([ $hb = 0 ] && echo yes || echo no)"
for r in $CHECK_ROUTES /reports/sales; do c=$(http_code "$SITE_URL/api/v1$r"); ok "HTTP $r without sign-in -> 401 (protected) [$c]" "$([ "$c" = 401 ] && echo yes || echo no)"; [ "$c" = 401 ] || http_diag "$SITE_URL/api/v1$r"; done
code_check "$BK/ca_export_batches_before.tsv" || fail=1
echo "INFO  signed-in checks (owner): POST_DEPLOY_CHECKLIST.md"
echo "----"; [ $fail = 0 ] && echo "SERVER CHECK: ALL PASS" || { echo "SERVER CHECK: FAILED — guarded rollback: tools/9_rollback.sh $BK --check, then tools/9_rollback.sh $BK only if the check passes"; exit 1; }
