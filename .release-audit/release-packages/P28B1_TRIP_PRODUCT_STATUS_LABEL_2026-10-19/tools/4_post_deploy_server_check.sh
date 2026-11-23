#!/usr/bin/env bash
# P28b1 STEP 4 — POST-DEPLOY CHECK, READ-ONLY: files, modes, P28b backend/database untouched, and HTTP fetches of the
# page and every file it needs (status 200 and the exact bytes of the package).
#   bash tools/4_post_deploy_server_check.sh <backup-dir>      (SITE_URL defaults to https://sadms.shop)
set -u
. "$(dirname "$0")/_common.sh"
BK="${1:?usage: 4_post_deploy_server_check.sh <backup dir>}"
[ "$(h16 "$PUB/index.html")" = "$NEW_INDEX" ] && ok "live index.html = P28b1 $NEW_INDEX…" yes || ok "live index.html = P28b1 $NEW_INDEX… (found $(h16 "$PUB/index.html")…)" no
bad=0; while read -r sum file; do f="${file#./}"; [ "$(sha256sum "$PUB/$f" 2>/dev/null | cut -d' ' -f1)" = "$sum" ] || bad=$((bad+1)); done < "$PKG/frontend/UPLOAD_FILES.sha256"
ok "every package file on disk = package ($(grep -c . "$PKG/frontend/UPLOAD_FILES.sha256") files; differences: $bad)" "$([ $bad = 0 ] && echo yes || echo no)"
unreadable=0; for f in $(cut -c67- "$PKG/frontend/UPLOAD_FILES.sha256" | sed 's#^\./##'); do [ $(( $(stat -c %a "$PUB/$f") % 10 & 4 )) -ne 0 ] || unreadable=$((unreadable+1)); done
ok "installed files readable by the web server (mode o+r; unreadable: $unreadable)" "$([ "$unreadable" = 0 ] && echo yes || echo no)"
modes=$(for f in $(cut -c67- "$PKG/frontend/UPLOAD_FILES.sha256" | sed 's#^\./##'); do stat -c %a "$PUB/$f"; done | sort | uniq -c | tr -s ' ' | tr '\n' ';')
echo "INFO  modes of the package files: $modes"
leftover=$(find "$PUB" -maxdepth 3 -name '*.p28b1.tmp' | wc -l); ok "no staging leftovers (*.p28b1.tmp: $leftover)" "$([ "$leftover" = 0 ] && echo yes || echo no)"
removed=$(cd "$PUB" && cut -c67- "$BK/public_html_sha256_before.txt" | while read -r f; do [ -e "$f" ] || echo x; done | wc -l)
ok "no previously deployed public_html file removed ($removed)" "$([ "$removed" = 0 ] && echo yes || echo no)"
changed=$(cd "$PUB" && grep -v '  \./index.html$' "$BK/public_html_sha256_before.txt" | sha256sum -c --quiet 2>/dev/null | wc -l)
ok "every earlier public_html file unchanged except index.html ($changed changed)" "$([ "$changed" = 0 ] && echo yes || echo no)"
[ "$(h16 "$PUB/index.php")" = "52bb17d4e96d2faf" ] && ok "public_html/index.php unchanged (52bb17d4…)" yes || ok "public_html/index.php unchanged (52bb17d4…)" no
n=$(src_diff); ok "backend: whole live src/ = deployed P28b state (differences: $n)" "$([ "$n" = 0 ] && echo yes || echo no)"
srcchg=$(cd "$APP_ROOT" && sha256sum -c --quiet "$BK/src_sha256_before.txt" 2>/dev/null | wc -l); ok "backend: every src/ file unchanged since the backup ($srcchg changed)" "$([ "$srcchg" = 0 ] && echo yes || echo no)"
NOW="$(db_snapshot 2>&1)"
for k in schema_migrations m12_ledger_row m12_trigger m12_tables control_row control_log return_records_fp expectations_fp; do
  b=$(awk -F'\t' -v k="$k" '$1==k {print $2}' "$BK/p28b_db_snapshot_before.tsv"); a=$(echo "$NOW" | awk -F'\t' -v k="$k" '$1==k {print $2}')
  [ "$k" = return_records_fp ] || [ "$k" = expectations_fp ] && { [ "$a" = "$b" ] && ok "P28b database: $k unchanged" yes || echo "INFO  P28b database: $k changed since the backup (normal use may add records; P28b1 writes none)"; continue; }
  ok "P28b database: $k unchanged ($b)" "$([ -n "$a" ] && [ "$a" = "$b" ] && echo yes || echo no)"
done
echo "INFO  P28b control row now: $(echo "$NOW" | awk -F'\t' '$1=="control_desc" {print $2}')"
# HTTP: the page, its entry files, and every new asset — status 200 and the package's bytes.
read -r c s <<<"$(http_get "$SITE_URL/")"; ok "HTTP GET / -> $c, body = index.html $NEW_INDEX…" "$([ "$c" = 200 ] && [ "${s:0:16}" = "$NEW_INDEX" ] && echo yes || echo no)"
hb=0; hn=0
for a in $( { grep -oE 'assets/[^"]+\.(js|css)' "$PKG/frontend/dist/index.html"; cat "$PKG/frontend/NEW_ASSETS.txt"; } | sort -u); do
  hn=$((hn+1)); want=$(grep "  \./$a\$" "$PKG/frontend/UPLOAD_FILES.sha256" | cut -d' ' -f1)
  read -r c s <<<"$(http_get "$SITE_URL/$a")"; { [ "$c" = 200 ] && [ "$s" = "$want" ]; } || { hb=$((hb+1)); echo "      $a -> $c"; }
done
ok "HTTP GET of entry files + every new asset ($hn): 200 with the package's bytes (failures: $hb)" "$([ $hb = 0 ] && echo yes || echo no)"
read -r c s <<<"$(http_get "$SITE_URL/api/v1/vehicle-plans/00000000-0000-4000-8000-000000000000/stock-reconciliation")"
ok "HTTP trip view API without sign-in -> 401 (P28b route in place) [$c]" "$([ "$c" = 401 ] && echo yes || echo no)"
echo "----"; [ $fail = 0 ] && echo "SERVER CHECK: ALL PASS" || { echo "SERVER CHECK: FAILED — consider tools/9_rollback_frontend.sh"; exit 1; }
