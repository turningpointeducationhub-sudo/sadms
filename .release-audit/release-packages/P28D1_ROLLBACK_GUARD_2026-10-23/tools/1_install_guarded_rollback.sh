#!/usr/bin/env bash
# P28D1 — install the GUARDED P28d rollback tool into the staged P28d package on the server. Touches ONLY the staging folder
# ~/release_staging/P28D_LOADING_CONFIRMATION_2026-10-22/tools/: no application file, no database, no public_html change.
# The original tool is kept: renamed in place to 9_rollback.sh.superseded_by_P28D1 (bytes unchanged), an archive copy with its
# hash in ~/release_staging/_P28D1_superseded_tools/, and a note TOOLS_CHANGED_BY_P28D1.txt. Afterwards it runs the guarded tool
# with --check (read-only) and prints what it says (REFUSED is the expected answer while P29 is installed).
#   bash tools/1_install_guarded_rollback.sh <p28d-backup-dir>            dry run: verify only, change nothing
#   bash tools/1_install_guarded_rollback.sh <p28d-backup-dir> --apply
#   bash tools/1_install_guarded_rollback.sh <p28d-backup-dir> --restore  put the original tool back (bytes unchanged)
set -euo pipefail
PKG="$(cd "$(dirname "$0")/.." && pwd)"
BK="${1:?usage: 1_install_guarded_rollback.sh <p28d backup dir> [--apply|--restore]}"; MODE="${2:-dry}"
ST="${STAGING:-$HOME/release_staging}"; T="$ST/P28D_LOADING_CONFIRMATION_2026-10-22/tools"; AR="$ST/_P28D1_superseded_tools"
ORIG_SHA=4a49b89bf0e14dbe83c2a2726002da3618fc7458903910ca2376b6ff375a2e3b
NEW="$PKG/tools_to_install/9_rollback.sh"; NEW_SHA="$(cut -d' ' -f1 "$PKG/tools_to_install/9_rollback.sh.sha256")"
(cd "$PKG" && sha256sum -c --quiet SHA256SUMS) || { echo "REFUSED: P28D1 package checksums do not verify" >&2; exit 2; }
[ "$(sha256sum "$NEW" | cut -d' ' -f1)" = "$NEW_SHA" ] || { echo "REFUSED: guarded tool hash mismatch" >&2; exit 2; }
[ -d "$T" ] && [ -f "$T/_p28d.sh" ] || { echo "REFUSED: staged P28d package not found at $T" >&2; exit 2; }
[ -d "$BK" ] && [ -f "$BK/BACKUP_SHA256SUMS" ] && [ -f "$BK/index.html.bak_before_p28d" ] || { echo "REFUSED: $BK is not a P28d backup directory" >&2; exit 2; }
cur="$(sha256sum "$T/9_rollback.sh" 2>/dev/null | cut -d' ' -f1 || true)"
if [ "$MODE" = --restore ]; then
  [ -f "$T/9_rollback.sh.superseded_by_P28D1" ] || { echo "nothing to restore (no 9_rollback.sh.superseded_by_P28D1)"; exit 0; }
  [ "$(sha256sum "$T/9_rollback.sh.superseded_by_P28D1" | cut -d' ' -f1)" = "$ORIG_SHA" ] || { echo "REFUSED: the kept original differs from $ORIG_SHA" >&2; exit 3; }
  mv -f "$T/9_rollback.sh.superseded_by_P28D1" "$T/9_rollback.sh"; rm -f "$T/TOOLS_CHANGED_BY_P28D1.txt"
  echo "RESTORED  original tools/9_rollback.sh ($(sha256sum "$T/9_rollback.sh" | cut -c1-16)…)"; exit 0
fi
if [ "$cur" = "$NEW_SHA" ]; then echo "ALREADY INSTALLED  guarded tools/9_rollback.sh (${NEW_SHA:0:16}…)"
elif [ "$cur" = "$ORIG_SHA" ]; then
  if [ "$MODE" = --apply ]; then
    mkdir -p "$AR"; cp -p "$T/9_rollback.sh" "$AR/9_rollback.sh.original"; (cd "$AR" && sha256sum 9_rollback.sh.original > SUPERSEDED.sha256)
    mv "$T/9_rollback.sh" "$T/9_rollback.sh.superseded_by_P28D1"
    [ "$(sha256sum "$T/9_rollback.sh.superseded_by_P28D1" | cut -d' ' -f1)" = "$ORIG_SHA" ] || { echo "FAILED: original bytes changed" >&2; exit 4; }
    cp "$NEW" "$T/9_rollback.sh.p28d1.tmp"; chmod --reference="$T/9_rollback.sh.superseded_by_P28D1" "$T/9_rollback.sh.p28d1.tmp"; mv -f "$T/9_rollback.sh.p28d1.tmp" "$T/9_rollback.sh"
    [ "$(sha256sum "$T/9_rollback.sh" | cut -d' ' -f1)" = "$NEW_SHA" ] || { echo "FAILED: installed tool hash mismatch" >&2; exit 4; }
    echo "P28D1 $(date -u +%Y-%m-%dT%H:%MZ): tools/9_rollback.sh replaced by the guarded version ${NEW_SHA:0:16}… (refuses, changing nothing, while P29 or any later release is installed). Original ${ORIG_SHA:0:16}… kept as 9_rollback.sh.superseded_by_P28D1 (unchanged) and in $AR. The package SHA256SUMS still lists the original for tools/9_rollback.sh." > "$T/TOOLS_CHANGED_BY_P28D1.txt"
    echo "INSTALLED  guarded tools/9_rollback.sh (${NEW_SHA:0:16}…); original kept as 9_rollback.sh.superseded_by_P28D1 (${ORIG_SHA:0:16}…) + $AR"
  else echo "WOULD INSTALL  guarded tools/9_rollback.sh (${NEW_SHA:0:16}…) over the original (${ORIG_SHA:0:16}…) — dry run, rerun with --apply"; fi
else echo "REFUSED: staged tools/9_rollback.sh is neither the original (${ORIG_SHA:0:16}…) nor the guarded version (${NEW_SHA:0:16}…): ${cur:0:16}…" >&2; exit 3; fi
echo "--- guarded tool, read-only check (bash tools/9_rollback.sh <backup> --check):"
if [ "$(sha256sum "$T/9_rollback.sh" | cut -d' ' -f1)" = "$NEW_SHA" ]; then
  set +e; bash "$T/9_rollback.sh" "$BK" --check; rc=$?; set -e
  echo "--- guarded check exit $rc (0 = rollback would be allowed; 7 = refused because another release is installed or was deployed later; 4 = P28d records exist)"
else echo "(dry run: the guarded tool is not installed yet, so its check was not run)"; fi
