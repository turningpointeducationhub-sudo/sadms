#!/usr/bin/env bash
# P28b1 ROLLBACK — FRONTEND ONLY. Puts back P28b's index.html (33272093…) from the step-2 backup by atomic rename.
# Touches nothing else: no src/ file, no database object or record, no P28b tool. P28b1's new assets stay on disk
# (permanent Vite rule; unreferenced). Then verifies the P28b page over HTTP and that P28b's backend/database are as before.
#   bash tools/9_rollback_frontend.sh <backup-dir-from-step-2>
set -euo pipefail
. "$(dirname "$0")/_common.sh"
BK="${1:?usage: 9_rollback_frontend.sh <backup dir>}"
(cd "$BK" && sha256sum -c --quiet BACKUP_SHA256SUMS) || { echo "REFUSED: backup does not verify" >&2; exit 2; }
[ "$(h16 "$BK/index.html.bak_before_p28b1")" = "$OLD_INDEX" ] || { echo "REFUSED: the backup's index.html is not P28b's" >&2; exit 2; }
live="$(h16 "$PUB/index.html")"
if [ "$live" = "$OLD_INDEX" ]; then echo "index.html is already P28b's ($OLD_INDEX…) — nothing to restore"
else
  [ "$live" = "$NEW_INDEX" ] || { echo "REFUSED: live index.html ($live…) is neither P28b1's nor P28b's — a later release is installed; use its tools" >&2; exit 2; }
  # every file P28b's page needs must still be there with its recorded bytes (they were never removed)
  miss=0; for a in $(grep -oE 'assets/[^"]+\.(js|css)' "$BK/index.html.bak_before_p28b1" | sort -u); do
    want=$(grep "  \./$a\$" "$BK/public_html_sha256_before.txt" | cut -d' ' -f1); [ "$(sha256sum "$PUB/$a" 2>/dev/null | cut -d' ' -f1)" = "$want" ] || miss=$((miss+1)); done
  [ "$miss" = 0 ] || { echo "REFUSED: $miss of P28b's entry files missing or changed" >&2; exit 2; }
  cp "$BK/index.html.bak_before_p28b1" "$PUB/index.html.p28b1.tmp"; chmod 644 "$PUB/index.html.p28b1.tmp"; mv -f "$PUB/index.html.p28b1.tmp" "$PUB/index.html"
  echo "index.html -> $(h16 "$PUB/index.html")… (P28b) at $(date -u +%H:%M:%SZ)"
fi
set +e
[ "$(h16 "$PUB/index.html")" = "$OLD_INDEX" ] && ok "live index.html = P28b $OLD_INDEX…" yes || ok "live index.html = P28b $OLD_INDEX…" no
[ $(( $(stat -c %a "$PUB/index.html") % 10 & 4 )) -ne 0 ] && ok "index.html readable by the web server ($(stat -c %a "$PUB/index.html"))" yes || ok "index.html readable by the web server" no
n=$(src_diff); ok "backend untouched: whole src/ = deployed P28b state (differences: $n)" "$([ "$n" = 0 ] && echo yes || echo no)"
NOW="$(db_snapshot 2>&1)"
for k in schema_migrations m12_ledger_row m12_trigger m12_tables control_row control_log; do
  b=$(awk -F'\t' -v k="$k" '$1==k {print $2}' "$BK/p28b_db_snapshot_before.tsv"); a=$(echo "$NOW" | awk -F'\t' -v k="$k" '$1==k {print $2}')
  ok "P28b database untouched: $k ($b)" "$([ -n "$a" ] && [ "$a" = "$b" ] && echo yes || echo no)"
done
echo "INFO  P28b records now: return records $(echo "$NOW" | awk -F'\t' '$1=="return_records" {print $2}'), expected-back rows $(echo "$NOW" | awk -F'\t' '$1=="expectations" {print $2}') (this tool writes none); control row $(echo "$NOW" | awk -F'\t' '$1=="control_desc" {print $2}')"
read -r c s <<<"$(http_get "$SITE_URL/")"; ok "HTTP GET / -> $c, body = P28b index.html $OLD_INDEX…" "$([ "$c" = 200 ] && [ "${s:0:16}" = "$OLD_INDEX" ] && echo yes || echo no)"
hb=0; for a in $(grep -oE 'assets/[^"]+\.(js|css)' "$BK/index.html.bak_before_p28b1" | sort -u); do read -r c s <<<"$(http_get "$SITE_URL/$a")"; [ "$c" = 200 ] || hb=$((hb+1)); done
ok "HTTP GET of P28b's entry files: 200 (failures: $hb)" "$([ $hb = 0 ] && echo yes || echo no)"
echo "----"; [ $fail = 0 ] && echo "ROLLBACK: DONE — P28b frontend live; P28b backend, migration, records and safeguards untouched" || { echo "ROLLBACK: CHECK FAILED — investigate"; exit 1; }
