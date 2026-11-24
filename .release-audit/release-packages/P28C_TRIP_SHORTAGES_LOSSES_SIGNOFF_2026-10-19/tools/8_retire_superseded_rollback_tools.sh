#!/usr/bin/env bash
# P28c STEP 8 — retire the staged P28b code-rollback tool. After P28c it would put P28a files over the P28c code (it only
# refuses when P28b records exist, and production may have none). P28b1's frontend rollback refuses by itself once the
# index changes, and P28b's 9b refuses unless the P28a routes are live, so neither is touched.
#   bash tools/8_retire_superseded_rollback_tools.sh            dry run (default)
#   bash tools/8_retire_superseded_rollback_tools.sh --apply    rename in place (bytes unchanged) + archive copy + note
#   bash tools/8_retire_superseded_rollback_tools.sh --restore  put the original back
set -euo pipefail
. "$(dirname "$0")/_p28c.sh"
ST="${STAGING:-$HOME/release_staging}"; AR="$ST/_P28C_retired_rollback_tools"
mode="${1:-dry}"; problems=0; n=0
while read -r dir sum rest; do
  case "$dir" in \#*|'') continue;; esac
  f="$ST/$dir/tools/9_rollback.sh"; r="$f.retired_by_P28C"
  if [ "$mode" = "--restore" ]; then
    [ -e "$r" ] && { mv -f "$r" "$f"; rm -f "$ST/$dir/tools/RETIRED_BY_P28C.txt"; echo "RESTORED  $dir/tools/9_rollback.sh"; }; continue
  fi
  if [ -e "$r" ] && [ ! -e "$f" ]; then echo "ALREADY RETIRED  $dir/tools/9_rollback.sh"; n=$((n+1)); continue; fi
  if [ ! -e "$f" ]; then echo "NOT STAGED  $dir/tools/9_rollback.sh"; continue; fi
  if [ -L "$f" ] || [ "$(sha256sum "$f" | cut -d' ' -f1)" != "$sum" ]; then echo "PROBLEM  $dir/tools/9_rollback.sh differs from the listed script"; problems=$((problems+1)); continue; fi
  n=$((n+1))
  if [ "$mode" = "--apply" ]; then
    mkdir -p "$AR/$dir"; cp -p "$f" "$AR/$dir/9_rollback.sh"; (cd "$AR" && sha256sum "$dir/9_rollback.sh" >> RETIRED.sha256)
    mv "$f" "$r"; [ "$(sha256sum "$r" | cut -d' ' -f1)" = "$sum" ] || { echo "FAILED: bytes changed" >&2; exit 4; }
    echo "Retired by P28C on $(date -u +%Y-%m-%dT%H:%MZ): would restore P28a files over the P28c code. Original: 9_rollback.sh.retired_by_P28C (unchanged), copy in $AR." > "$ST/$dir/tools/RETIRED_BY_P28C.txt"
    echo "RETIRED  $dir/tools/9_rollback.sh  ${sum:0:16}…"
  else echo "WOULD RETIRE  $dir/tools/9_rollback.sh  ${sum:0:16}…  ($rest)"; fi
done < "$PKG/tools/8_RETIRE_LIST.txt"
[ "$mode" = "--restore" ] && exit 0
[ "$mode" = "--apply" ] && [ $problems -gt 0 ] && { echo "REFUSED: $problems problem(s)" >&2; exit 3; }
echo "superseded rollback tools to retire: $n · problems: $problems$([ "$mode" = dry ] && echo ' (dry run — rerun with --apply)')"
