#!/usr/bin/env bash
# P28d STEP 8 — retire the staged P28c code-rollback tool. After P28d it would put P28b files over the P28d code (it only
# refuses when P28c records exist, and production may have none). P28c1's frontend rollback refuses by itself once the
# index changes, and P28c's 9b refuses while TripReconciliationActionsService is installed, so neither is touched.
#   bash tools/8_retire_superseded_rollback_tools.sh            dry run (default)
#   bash tools/8_retire_superseded_rollback_tools.sh --apply    rename in place (bytes unchanged) + archive copy + note
#   bash tools/8_retire_superseded_rollback_tools.sh --restore  put the original back
set -euo pipefail
. "$(dirname "$0")/_p28d.sh"
ST="${STAGING:-$HOME/release_staging}"; AR="$ST/_P28D_retired_rollback_tools"
mode="${1:-dry}"; problems=0; n=0
while read -r dir sum rest; do
  case "$dir" in \#*|'') continue;; esac
  f="$ST/$dir/tools/9_rollback.sh"; r="$f.retired_by_P28D"
  if [ "$mode" = "--restore" ]; then
    [ -e "$r" ] && { mv -f "$r" "$f"; rm -f "$ST/$dir/tools/RETIRED_BY_P28D.txt"; echo "RESTORED  $dir/tools/9_rollback.sh"; }; continue
  fi
  if [ -e "$r" ] && [ ! -e "$f" ]; then echo "ALREADY RETIRED  $dir/tools/9_rollback.sh"; n=$((n+1)); continue; fi
  if [ ! -e "$f" ]; then echo "NOT STAGED  $dir/tools/9_rollback.sh"; continue; fi
  if [ -L "$f" ] || [ "$(sha256sum "$f" | cut -d' ' -f1)" != "$sum" ]; then echo "PROBLEM  $dir/tools/9_rollback.sh differs from the listed script"; problems=$((problems+1)); continue; fi
  n=$((n+1))
  if [ "$mode" = "--apply" ]; then
    mkdir -p "$AR/$dir"; cp -p "$f" "$AR/$dir/9_rollback.sh"; (cd "$AR" && sha256sum "$dir/9_rollback.sh" >> RETIRED.sha256)
    mv "$f" "$r"; [ "$(sha256sum "$r" | cut -d' ' -f1)" = "$sum" ] || { echo "FAILED: bytes changed" >&2; exit 4; }
    echo "Retired by P28D on $(date -u +%Y-%m-%dT%H:%MZ): would restore P28b files over the P28d code. Original: 9_rollback.sh.retired_by_P28D (unchanged), copy in $AR." > "$ST/$dir/tools/RETIRED_BY_P28D.txt"
    echo "RETIRED  $dir/tools/9_rollback.sh  ${sum:0:16}…"
  else echo "WOULD RETIRE  $dir/tools/9_rollback.sh  ${sum:0:16}…  ($rest)"; fi
done < "$PKG/tools/8_RETIRE_LIST.txt"
[ "$mode" = "--restore" ] && exit 0
[ "$mode" = "--apply" ] && [ $problems -gt 0 ] && { echo "REFUSED: $problems problem(s)" >&2; exit 3; }
echo "superseded rollback tools to retire: $n · problems: $problems$([ "$mode" = dry ] && echo ' (dry run — rerun with --apply)')"
