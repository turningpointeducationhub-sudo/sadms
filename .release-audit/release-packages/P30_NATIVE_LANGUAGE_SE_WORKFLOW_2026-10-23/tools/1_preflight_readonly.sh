#!/usr/bin/env bash
# P30 STEP 1 — PREFLIGHT, READ-ONLY. Requires the deployed P32 exactly (live index.html = the P32 build, src/ = after
# P32, 104 files) and the frontend assets free of name clashes. Changes nothing. FAIL → STOP (no backup, no rollback).
set -u
. "$(dirname "$0")/_p30.sh"
( cd "$PKG" && sha256sum -c --quiet SHA256SUMS >/dev/null 2>&1 ) && ok "package checksums (SHA256SUMS)" yes || ok "package checksums (SHA256SUMS)" no
live="$(h16 "$PUB/index.html")"; ok "live index.html = P32 $OLD_INDEX… (found $live…)" "$([ "$live" = "$OLD_INDEX" ] && echo yes || echo no)"
n=$(src_diff "$PKG/backend/EXPECTED_LIVE_SRC.sha256"); ok "live src/ = deployed P32 state (104 files; differences: $n) — P30 changes no backend file" "$([ "$n" = 0 ] && echo yes || echo no)"
new=0; clash=0
while read -r sum file; do f="${file#./}"; [ "$f" = index.html ] && continue
  if [ -e "$PUB/$f" ]; then [ "$(sha256sum "$PUB/$f" | cut -d' ' -f1)" = "$sum" ] || clash=$((clash+1)); else new=$((new+1)); fi
done < "$PKG/frontend/UPLOAD_FILES.sha256"
ok "frontend assets: $new to add, $clash name clashes with different content" "$([ "$clash" = 0 ] && echo yes || echo no)"
free=$(df -Pm "$HOME" | awk 'NR==2{print $4}'); ok "free disk > 1 GB ($free MB)" "$([ "${free:-0}" -gt 1024 ] && echo yes || echo no)"
echo "----"; [ $fail = 0 ] && echo "PREFLIGHT: ALL PASS" || { echo "PREFLIGHT: FAILED — do not continue (no backup, no rollback)"; exit 1; }
