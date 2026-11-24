#!/usr/bin/env bash
# P28b STEP 8 — RETIRE THE STAGED SADMS ROLLBACK SCRIPTS THAT WOULD OVERWRITE P28b's FILES (after step 6 = ALL PASS).
#   bash tools/8_retire_superseded_rollback_tools.sh             dry run: lists exactly what it would do, changes nothing
#   bash tools/8_retire_superseded_rollback_tools.sh --apply
#   bash tools/8_retire_superseded_rollback_tools.sh --restore    puts every retired script back under its own name
# Scope — nothing else is ever touched:
#   * only ~/release_staging/<package>/tools/9_rollback.sh for the packages in tools/8_RETIRE_LIST.txt (SADMS packages
#     whose rollback restores or moves one of P28b's nine files), and only when the script's sha256 is exactly the one
#     listed; never ~/sadms_release_backups, never ~/domains, never another site, never any other file of a package;
#   * any other staged script that would overwrite a P28b file, or a listed script with different content, is reported
#     and makes --apply refuse (review first).
# Preservation: the script is renamed in place to 9_rollback.sh.retired_by_P28B (bytes unchanged, verified) and a byte
# copy goes to ~/release_staging/_P28B_retired_rollback_tools/ with RETIRED.sha256; a RETIRED_BY_P28B.txt note sits
# beside it. DEPLOYMENT_LOG, SHA256SUMS, evidence and backups stay as they are; the only path a package's own
# `sha256sum -c SHA256SUMS` then reports is tools/9_rollback.sh (renamed) — `--restore` undoes that exactly.
set -euo pipefail
PKG="$(cd "$(dirname "$0")/.." && pwd)"
STAGE="${STAGE_ROOT:-$HOME/release_staging}"
ARCH="$STAGE/_P28B_retired_rollback_tools"
MODE="${1:-}"
LIST="$PKG/tools/8_RETIRE_LIST.txt"
FILES="$(cut -c67- "$PKG/backend/DEPLOY_FILES.sha256" | sed 's#^\./##')"
[ -d "$STAGE" ] || { echo "nothing staged ($STAGE does not exist)"; exit 0; }

if [ "$MODE" = "--restore" ]; then
  [ -f "$ARCH/RETIRED.sha256" ] || { echo "nothing to restore"; exit 0; }
  while read -r sum rel; do
    s="$STAGE/$rel"
    [ -f "$s.retired_by_P28B" ] && [ "$(sha256sum "$s.retired_by_P28B" | cut -d' ' -f1)" = "$sum" ] || { echo "REFUSED: $rel.retired_by_P28B missing or changed" >&2; exit 2; }
    [ -e "$s" ] && { echo "REFUSED: $rel already exists" >&2; exit 2; }
    mv "$s.retired_by_P28B" "$s"; chmod u+x "$s"; rm -f "$(dirname "$s")/RETIRED_BY_P28B.txt"; echo "RESTORED  $rel"
  done < "$ARCH/RETIRED.sha256"
  mv "$ARCH/RETIRED.sha256" "$ARCH/RETIRED.sha256.restored_$(date -u +%Y%m%dT%H%M%SZ)"
  exit 0
fi

problems=0; todo=""
# 1. the listed scripts
while read -r dir want what; do
  [ -n "$dir" ] && [ "${dir#\#}" = "$dir" ] || continue
  s="$STAGE/$dir/tools/9_rollback.sh"
  if [ -L "$s" ] || [ -L "$STAGE/$dir" ]; then echo "REFUSED  $dir: symbolic link — not touched"; problems=$((problems+1)); continue; fi
  if [ -e "$s.retired_by_P28B" ] && [ ! -e "$s" ]; then echo "ALREADY RETIRED  $dir/tools/9_rollback.sh"; continue; fi
  if [ ! -e "$s" ]; then echo "NOT STAGED  $dir/tools/9_rollback.sh (nothing to do)"; continue; fi
  grep -qi "sadms.shop" "$STAGE/$dir/MANIFEST.md" 2>/dev/null || { echo "REFUSED  $dir: no SADMS MANIFEST.md beside it — not touched"; problems=$((problems+1)); continue; }
  have="$(sha256sum "$s" | cut -d' ' -f1)"
  if [ "$have" != "$want" ]; then echo "DIFFERENT CONTENT  $dir/tools/9_rollback.sh (${have:0:16}…, listed ${want:0:16}…) — not touched, review"; problems=$((problems+1)); continue; fi
  echo "$([ "$MODE" = "--apply" ] && echo WILL || echo WOULD) RETIRE  $dir/tools/9_rollback.sh  ${want:0:16}…  (would restore:$what)"
  todo="$todo $dir"
done < "$LIST"
# 2. anything else staged that would overwrite a P28b file
for s in "$STAGE"/*/tools/*rollback*.sh; do
  [ -e "$s" ] || continue
  dir="$(basename "$(dirname "$(dirname "$s")")")"
  [ "$STAGE/$dir" = "$PKG" ] && continue
  [ "$dir" = "_P28B_retired_rollback_tools" ] && continue
  grep -q "^$dir " "$LIST" && [ "$(basename "$s")" = 9_rollback.sh ] && continue
  for f in $FILES; do
    if grep -qF "$f" "$s" || grep -qsF "$f" "$STAGE/$dir/backend/BASELINE_FILES.sha256" "$STAGE/$dir/backend/NEW_FILES.sha256"; then
      echo "UNLISTED  ${s#$STAGE/} would overwrite $f — not touched, review"; problems=$((problems+1)); break
    fi
  done
done

if [ "$MODE" != "--apply" ]; then echo "superseded rollback tools to retire: $(echo $todo | wc -w | tr -d ' ') · problems: $problems (dry run — rerun with --apply)"; exit 0; fi
[ "$problems" -eq 0 ] || { echo "REFUSED: $problems problem(s) above — nothing changed" >&2; exit 3; }
umask 077; mkdir -p "$ARCH"
for dir in $todo; do
  s="$STAGE/$dir/tools/9_rollback.sh"; sum="$(sha256sum "$s" | cut -d' ' -f1)"
  mkdir -p "$ARCH/$dir/tools"; cp -p "$s" "$ARCH/$dir/tools/9_rollback.sh"
  mv "$s" "$s.retired_by_P28B"; chmod a-x "$s.retired_by_P28B"
  [ "$(sha256sum "$s.retired_by_P28B" | cut -d' ' -f1)" = "$sum" ] && [ "$(sha256sum "$ARCH/$dir/tools/9_rollback.sh" | cut -d' ' -f1)" = "$sum" ] || { echo "FAILED: copy check $dir" >&2; exit 4; }
  echo "$sum  $dir/tools/9_rollback.sh" >> "$ARCH/RETIRED.sha256"
  printf 'tools/9_rollback.sh was retired by P28B_TRIP_RETURNS_RECEIPTS on %s (renamed, bytes unchanged; copy in %s).\nRun after P28b it would copy older versions of P28b files back. Use the P28b package tools (recovery mode: tools/7).\nUndo: bash <P28b package>/tools/8_retire_superseded_rollback_tools.sh --restore\n' \
    "$(date -u +%Y-%m-%dT%H:%M:%SZ)" "$ARCH" > "$STAGE/$dir/tools/RETIRED_BY_P28B.txt"
  echo "RETIRED  $dir/tools/9_rollback.sh  ${sum:0:16}…"
done
echo "superseded rollback tools retired: $(echo $todo | wc -w | tr -d ' ') (originals: renamed in place + $ARCH)"
