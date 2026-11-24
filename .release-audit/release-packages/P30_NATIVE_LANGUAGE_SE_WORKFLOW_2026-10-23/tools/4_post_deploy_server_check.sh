#!/usr/bin/env bash
# P30 STEP 4 — POST-DEPLOY SERVER CHECK, READ-ONLY (run once; a FAIL means the guarded rollback): index.html = P30, every
# file 644 and served with the package's bytes, nothing previously deployed removed or changed, backend untouched.
#   bash tools/4_post_deploy_server_check.sh <backup-dir>
set -u
. "$(dirname "$0")/_p30.sh"
BK="${1:?usage: 4_post_deploy_server_check.sh <backup dir>}"
[ "$(h16 "$PUB/index.html")" = "$NEW_INDEX" ] && ok "live index.html = P30 $NEW_INDEX…" yes || ok "live index.html = P30 $NEW_INDEX…" no
n=$(src_diff "$PKG/backend/EXPECTED_LIVE_SRC.sha256"); ok "backend untouched: src/ = P32 state (differences: $n)" "$([ "$n" = 0 ] && echo yes || echo no)"
unreadable=0; for f in $(cut -c67- "$PKG/frontend/UPLOAD_FILES.sha256" | sed 's#^\./##'); do [ $(( $(stat -c %a "$PUB/$f") % 10 & 4 )) -ne 0 ] || unreadable=$((unreadable+1)); done
ok "installed files readable by the web server (unreadable: $unreadable)" "$([ "$unreadable" = 0 ] && echo yes || echo no)"
leftover=$(find "$PUB" -maxdepth 3 -name '*.p30.tmp' | wc -l); ok "no staging leftovers ($leftover)" "$([ "$leftover" = 0 ] && echo yes || echo no)"
removed=$(cd "$PUB" && cut -c67- "$BK/public_html_sha256_before.txt" | while read -r f; do [ -e "$f" ] || echo x; done | wc -l); ok "no previously deployed public_html file removed ($removed)" "$([ "$removed" = 0 ] && echo yes || echo no)"
changed=$(cd "$PUB" && grep -v '  \./index.html$' "$BK/public_html_sha256_before.txt" | sha256sum -c --quiet 2>/dev/null | grep -c FAILED); ok "no previously deployed public_html file changed except index.html ($changed)" "$([ "$changed" = 0 ] && echo yes || echo no)"
read -r c s <<<"$(http_get "$SITE_URL/")"; ok "HTTP GET / -> $c, body = index.html $NEW_INDEX…" "$([ "$c" = 200 ] && [ "${s:0:16}" = "$NEW_INDEX" ] && echo yes || echo no)"
hb=0; hn=0
for a in $( { grep -oE 'assets/[^"]+\.(js|css)' "$PKG/frontend/dist/index.html"; cat "$PKG/frontend/NEW_ASSETS.txt"; } | sort -u); do
  hn=$((hn+1)); want=$(grep "  \./$a\$" "$PKG/frontend/UPLOAD_FILES.sha256" | cut -d' ' -f1)
  read -r c s <<<"$(http_get "$SITE_URL/$a")"; { [ "$c" = 200 ] && [ "$s" = "$want" ]; } || { hb=$((hb+1)); echo "      $a -> $c"; }
done
ok "HTTP GET of entry files + every new asset ($hn): 200 with the package's bytes (failures: $hb)" "$([ $hb = 0 ] && echo yes || echo no)"
lang=$(grep -l 'sfa-language' $(grep -oE 'assets/index-[^"]+\.js' "$PKG/frontend/dist/index.html" | sed "s#^#$PUB/#") 2>/dev/null | wc -l)
ok "served entry bundle contains the language switcher store (sfa-language)" "$([ "$lang" -ge 1 ] && echo yes || echo no)"
echo "INFO  signed-in checks (owner) and the field confirmation on the Sales Executive's phone: POST_DEPLOY_CHECKLIST.md"
echo "----"; [ $fail = 0 ] && echo "SERVER CHECK: ALL PASS" || { echo "SERVER CHECK: FAILED — guarded rollback: tools/9_rollback.sh $BK --check, then tools/9_rollback.sh $BK"; exit 1; }
