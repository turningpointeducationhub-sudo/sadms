#!/usr/bin/env bash
# P30 ROLLBACK → exactly the deployed P32 frontend (index.html). P30 changes nothing else (no backend, no data). A person's
# saved language choice stays in their browser and is simply not used by P32. Refuses (exit 7, nothing changed) if a
# newer release backup exists, the live index.html is neither P32's nor P30's, or src/ is not the P32 state.
#   bash tools/9_rollback.sh <backup-dir> --check     # read-only
#   bash tools/9_rollback.sh <backup-dir>
set -euo pipefail
. "$(dirname "$0")/_p30.sh"
BK="${1:?usage: 9_rollback.sh <backup dir> [--check]}"
(cd "$BK" && sha256sum -c --quiet BACKUP_SHA256SUMS) || { echo "REFUSED: backup checksum mismatch" >&2; exit 2; }
[ "$(h16 "$BK/index.html.bak_before_p30")" = "$OLD_INDEX" ] || { echo "REFUSED: backup index is not the P32 build" >&2; exit 2; }
later=$(find "$HOME/sadms_release_backups" -mindepth 1 -maxdepth 1 -type d -name 'pre_*' -newer "$BK/BACKUP_SHA256SUMS" ! -path "$BK" 2>/dev/null | sort | tr '\n' ' ')
[ -z "$later" ] || { echo "REFUSED: release backup(s) newer than $BK exist — another deployment may have run after P30: $later" >&2; exit 7; }
li="$(h16 "$PUB/index.html")"; { [ "$li" = "$OLD_INDEX" ] || [ "$li" = "$NEW_INDEX" ]; } || { echo "REFUSED: live index.html $li… is neither P32 $OLD_INDEX… nor P30 $NEW_INDEX…" >&2; exit 7; }
[ "$(src_diff "$PKG/backend/EXPECTED_LIVE_SRC.sha256")" = 0 ] || { echo "REFUSED: src/ is not the P32 state — another change was made" >&2; exit 7; }
echo "guard: index.html $li…, src/ = P32 — no other deployment found; rollback allowed"
[ "${2:-}" = "--check" ] && { echo "CHECK ONLY: nothing changed"; exit 0; }
cp "$BK/index.html.bak_before_p30" "$PUB/index.html.rb.tmp"; chmod 644 "$PUB/index.html.rb.tmp"; mv -f "$PUB/index.html.rb.tmp" "$PUB/index.html"
echo "index.html -> $(h16 "$PUB/index.html")… (P32)"
mkdir -p "$HOME/sadms_release_backups/rolled_back"; mv "$BK" "$HOME/sadms_release_backups/rolled_back/"
echo "backup kept, moved to $HOME/sadms_release_backups/rolled_back/$(basename "$BK")"
echo "Rolled back to P32 (index.html $(h16 "$PUB/index.html")…). New assets stay (unreferenced)."
