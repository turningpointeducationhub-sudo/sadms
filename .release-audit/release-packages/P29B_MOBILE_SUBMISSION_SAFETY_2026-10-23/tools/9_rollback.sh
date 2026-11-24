#!/usr/bin/env bash
# P29b ROLLBACK → exactly the deployed P29a code and frontend. M15 (two nullable columns + indexes) stays: the P29a code never
# names it, and keys already stored are harmless retry tokens. Removing it is optional: tools/9b_rollback_m15.sh, afterwards.
# Use only after changes began (step 3 or later). If step 1 (preflight) failed, nothing was changed: stop, do NOT roll back.
# Refuses — changing nothing — if it would overwrite anything but P29b: a release backup newer than this one exists (another
# deployment after P29b), a live src/ file is neither the P29a nor the P29b version, a P29a file is missing, routes.php is
# not 05dd55a2, or the live index.html is neither P29a's nor P29b's. A partial P29b install is accepted.
# Order: P29a index.html first (phones stop sending keys), then RetailerController, OrderController, OrderService.
# Orders and retailers saved while P29b was live stay as they are (nothing to undo).
#   bash tools/9_rollback.sh <backup-dir> --check     # read-only: would the rollback be allowed?
#   bash tools/9_rollback.sh <backup-dir>
set -euo pipefail
. "$(dirname "$0")/_p29b.sh"
BK="${1:?usage: 9_rollback.sh <backup dir> [--check]}"
(cd "$BK" && sha256sum -c --quiet BACKUP_SHA256SUMS) || { echo "REFUSED: backup checksum mismatch" >&2; exit 2; }
[ "$(h16 "$BK/index.html.bak_before_p29b")" = "$OLD_INDEX" ] || { echo "REFUSED: backup index is not the P29a build" >&2; exit 2; }
later=$(find "$HOME/sadms_release_backups" -mindepth 1 -maxdepth 1 -type d -name 'pre_*' -newer "$BK/BACKUP_SHA256SUMS" ! -path "$BK" 2>/dev/null | sort | tr '\n' ' ')
[ -z "$later" ] || { echo "REFUSED: release backup(s) newer than $BK exist — another deployment may have run after P29b: $later(if it is a second P29b backup, use the newest P29b backup instead)" >&2; exit 7; }
allowed="$(mktemp)"; cat "$PKG/backend/EXPECTED_PRODUCTION_SRC.sha256" "$PKG/backend/EXPECTED_SRC_AFTER_P29B.sha256" | sed 's#  \./#  #' | sort -u > "$allowed"
unexpected=$( (cd "$APP_ROOT" && find src -type f -name '*.php' | sort | xargs sha256sum) | sed 's#  \./#  #' | grep -v -x -F -f "$allowed" || true); rm -f "$allowed"
[ -z "$unexpected" ] || { echo "REFUSED: live src/ files that are neither P29a nor P29b (a concurrent or later change would be overwritten):" >&2; echo "$unexpected" | cut -c1-16,65- | sed 's/^/  /' >&2; exit 7; }
missing=0; while read -r _ f; do f="${f#./}"; [ -e "$APP_ROOT/$f" ] || missing=$((missing+1)); done < "$PKG/backend/EXPECTED_PRODUCTION_SRC.sha256"
[ "$missing" = 0 ] || { echo "REFUSED: $missing P29a src file(s) missing — not a P29b install on P29a" >&2; exit 7; }
[ "$(sha256sum "$APP_ROOT/src/routes.php" | cut -d' ' -f1)" = "$ROUTES_SHA" ] || { echo "REFUSED: routes.php is not 05dd55a2 — another change was made" >&2; exit 7; }
li="$(h16 "$PUB/index.html")"; { [ "$li" = "$OLD_INDEX" ] || [ "$li" = "$NEW_INDEX" ]; } || { echo "REFUSED: live index.html $li… is neither P29a $OLD_INDEX… nor P29b $NEW_INDEX… — another frontend was deployed" >&2; exit 7; }
p29b=0; while read -r sum file; do [ "$(sha256sum "$APP_ROOT/${file#./}" | cut -d' ' -f1)" = "$sum" ] && p29b=$((p29b+1)); done < "$PKG/backend/DEPLOY_FILES.sha256"
echo "guard: live = P29a + $p29b/3 P29b files, routes.php 05dd55a2…, index.html $li… — no other deployment found; rollback allowed"
[ "${2:-}" = "--check" ] && { echo "CHECK ONLY: nothing changed"; exit 0; }
cp "$BK/index.html.bak_before_p29b" "$PUB/index.html.rb.tmp"; chmod 644 "$PUB/index.html.rb.tmp"; mv -f "$PUB/index.html.rb.tmp" "$PUB/index.html"
echo "index.html -> $(h16 "$PUB/index.html")… (P29a)"
for f in src/Http/Controllers/RetailerController.php src/Http/Controllers/OrderController.php src/Domain/OrderService.php; do
  cp "$BK/replaced_files/$f" "$APP_ROOT/$f.rb.tmp"; chmod 644 "$APP_ROOT/$f.rb.tmp"; php -l "$APP_ROOT/$f.rb.tmp" >/dev/null; mv -f "$APP_ROOT/$f.rb.tmp" "$APP_ROOT/$f"; echo "restored $f (P29a)"; done
n=$(src_diff "$PKG/backend/EXPECTED_PRODUCTION_SRC.sha256"); [ "$n" = 0 ] || { echo "FAILED: src/ is not the P29a state ($n differences)" >&2; exit 5; }
t0=$(date +%s); streak=0
while :; do bad="$(routes_401)"; [ -z "$bad" ] && streak=$((streak+1)) || streak=0
  [ "$streak" -ge 3 ] && { echo "checked routes answer 401 (3 consecutive rounds, $(( $(date +%s) - t0 )) s): P29a serving"; break; }
  [ $(( $(date +%s) - t0 )) -ge 120 ] && { echo "WARNING: routes not consistently 401 after 120 s (last:$bad) — files are restored; check again"; break; }
  sleep 2; done
# This backup no longer stands for a live deployment: keep it, but move it out of the top level so that P29a's own guarded
# rollback (which refuses while a newer top-level pre_* backup exists) is not blocked by a rolled-back P29b.
mkdir -p "$HOME/sadms_release_backups/rolled_back"; mv "$BK" "$HOME/sadms_release_backups/rolled_back/"
echo "backup kept, moved to $HOME/sadms_release_backups/rolled_back/$(basename "$BK")"
echo "Rolled back to P29a (src/ = P29a, 104 files; index.html $(h16 "$PUB/index.html")…). M15 stays (harmless; optional: tools/9b_rollback_m15.sh). New assets stay (unreferenced)."
