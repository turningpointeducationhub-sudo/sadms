#!/usr/bin/env bash
# P28b1 STEP 1 — PREFLIGHT, READ-ONLY. Fresh comparison of the server with the deployed P28b state. Changes nothing.
#   bash tools/1_preflight_readonly.sh
set -u
. "$(dirname "$0")/_common.sh"
( cd "$PKG" && sha256sum -c --quiet SHA256SUMS >/dev/null 2>&1 ) && ok "package checksums (SHA256SUMS)" yes || ok "package checksums (SHA256SUMS)" no
n=$(src_diff); ok "live src/ = deployed P28b state (99 files; differences: $n) — P28b1 does not change it" "$([ "$n" = 0 ] && echo yes || echo no)"
[ "$(h16 "$PUB/index.php")" = "52bb17d4e96d2faf" ] && ok "live public_html/index.php = P25 52bb17d4… (not touched)" yes || ok "live public_html/index.php = P25 52bb17d4… (not touched)" no
[ "$(h16 "$PUB/index.html")" = "$OLD_INDEX" ] && ok "live index.html = P28b $OLD_INDEX…" yes || ok "live index.html = P28b $OLD_INDEX… (found $(h16 "$PUB/index.html")…)" no
new=0; clash=0
while read -r sum file; do f="${file#./}"; [ "$f" = index.html ] && continue
  if [ -e "$PUB/$f" ]; then [ "$(sha256sum "$PUB/$f" | cut -d' ' -f1)" = "$sum" ] || clash=$((clash+1)); else new=$((new+1)); fi
done < "$PKG/frontend/UPLOAD_FILES.sha256"
want=$(grep -c . "$PKG/frontend/NEW_ASSETS.txt")
ok "frontend assets: $new new (expected $want), $clash name clashes with different content" "$([ "$new" = "$want" ] && [ "$clash" = 0 ] && echo yes || echo no)"
free=$(df -Pm "$APP_ROOT" | awk 'NR==2 {print $4}'); ok "free disk > 200 MB ($free MB)" "$([ "$free" -gt 200 ] && echo yes || echo no)"
S="$(db_snapshot 2>&1)" || { ok "database readable (read-only snapshot)" no; echo "$S"; }
g() { echo "$S" | awk -F'\t' -v k="$1" '$1==k {print $2}'; }
ok "M12 present (ledger row, trigger, 3 tables)" "$([ "$(g m12_ledger_row)" = 1 ] && [ "$(g m12_trigger)" = 1 ] && [ "$(g m12_tables)" = 3 ] && echo yes || echo no)"
ok "P28b control row: $(g control_desc) (go-live recorded; exception DISABLED)" "$(echo "$(g control_desc)" | grep -qE '^[0-9]{4}-.* / (ACTIVE|RECEIPTS_PAUSED|ALL_PAUSED) / DISABLED$' && echo yes || echo no)"
echo "INFO  P28b records: return records $(g return_records), expected-back rows $(g expectations); ledger $(g schema_migrations) — P28b1 changes none of them"
echo "----"; [ $fail = 0 ] && echo "PREFLIGHT: ALL PASS" || { echo "PREFLIGHT: FAILED — do not continue"; exit 1; }
