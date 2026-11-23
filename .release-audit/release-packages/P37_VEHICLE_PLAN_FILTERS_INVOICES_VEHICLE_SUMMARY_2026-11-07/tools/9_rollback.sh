#!/usr/bin/env bash
# P37 ROLLBACK → exactly the deployed P36 (P37 creates no records, changes no setting, has no migration).
# Use only after changes began (step 3 or later). If step 1 (preflight) failed, nothing was changed: stop, do NOT roll back.
# Refuses — changing nothing — if it would overwrite anything but P37: a release backup newer than this one exists (another
# deployment after P37), a live src/ file is neither the P36 nor the P37 version, a P36 file is missing, routes.php is neither the
# P36 nor the P37 file, or the live index.html is neither P36's nor P37's. A partial P37 install is accepted.
# Order: P36 index.html first, then routes.php, VehiclePlanSummaryController, VehiclePlanController. Verifies src/ = the deployed P36
# state (107 files) and that the routes still answer 401. Nothing P37 creates needs undoing (no data is written).
#   bash tools/9_rollback.sh <backup-dir> --check     # read-only: would the rollback be allowed?
#   bash tools/9_rollback.sh <backup-dir>
set -euo pipefail
. "$(dirname "$0")/_p37.sh"
BK="${1:?usage: 9_rollback.sh <backup dir> [--check]}"
(cd "$BK" && sha256sum -c --quiet BACKUP_SHA256SUMS) || { echo "REFUSED: backup checksum mismatch" >&2; exit 2; }
[ "$(h64 "$BK/index.html.bak_before_p37")" = "$OLD_INDEX" ] || { echo "REFUSED: backup index is not the P36 build" >&2; exit 2; }
# ---- guard: never overwrite a concurrent or later deployment
later=$(find "$HOME/sadms_release_backups" -mindepth 1 -maxdepth 1 -type d -name 'pre_*' -newer "$BK/BACKUP_SHA256SUMS" ! -path "$BK" 2>/dev/null | sort | tr '\n' ' ')
[ -z "$later" ] || { echo "REFUSED: release backup(s) newer than $BK exist — another deployment may have run after P37: $later(if it is a second P37 backup, use the newest P37 backup instead)" >&2; exit 7; }
allowed="$(mktemp)"; cat "$PKG/backend/EXPECTED_PRODUCTION_SRC.sha256" "$PKG/backend/EXPECTED_SRC_AFTER_P37.sha256" | sed 's#  \./#  #' | sort -u > "$allowed"
unexpected=$( (cd "$APP_ROOT" && find src -type f -name '*.php' | sort | xargs sha256sum) | sed 's#  \./#  #' | grep -v -x -F -f "$allowed" || true); rm -f "$allowed"
[ -z "$unexpected" ] || { echo "REFUSED: live src/ files that are neither P36 nor P37 (a concurrent or later change would be overwritten):" >&2; echo "$unexpected" | cut -c1-16,65- | sed 's/^/  /' >&2; exit 7; }
missing=0; while read -r _ f; do f="${f#./}"; [ -e "$APP_ROOT/$f" ] || missing=$((missing+1)); done < "$PKG/backend/EXPECTED_PRODUCTION_SRC.sha256"
[ "$missing" = 0 ] || { echo "REFUSED: $missing P36 src file(s) missing — not a P37 install on P36" >&2; exit 7; }
rs="$(sha256sum "$APP_ROOT/src/routes.php" | cut -d' ' -f1)"; { [ "$rs" = "$ROUTES_BEFORE" ] || [ "$rs" = "$ROUTES_AFTER" ]; } || { echo "REFUSED: routes.php is neither the P36 nor the P37 file — another change was made" >&2; exit 7; }
li="$(h64 "$PUB/index.html")"; { [ "$li" = "$OLD_INDEX" ] || [ "$li" = "$NEW_INDEX" ]; } || { echo "REFUSED: live index.html $li is neither P36 $OLD_INDEX nor P37 $NEW_INDEX — another frontend was deployed" >&2; exit 7; }
p37=0; while read -r sum file; do [ "$(sha256sum "$APP_ROOT/${file#./}" | cut -d' ' -f1)" = "$sum" ] && p37=$((p37+1)); done < "$PKG/backend/DEPLOY_FILES.sha256"
echo "guard: live = P36 + $p37/3 P37 files, routes.php ${rs:0:8}…, index.html $li — no other deployment found; rollback allowed"
[ "${2:-}" = "--check" ] && { echo "CHECK ONLY: nothing changed"; exit 0; }
cp "$BK/index.html.bak_before_p37" "$PUB/index.html.rb.tmp"; chmod 644 "$PUB/index.html.rb.tmp"; mv -f "$PUB/index.html.rb.tmp" "$PUB/index.html"
echo "index.html -> $(h64 "$PUB/index.html")… (P36)"
for f in $RESTORE_ORDER; do cp "$BK/replaced_files/$f" "$APP_ROOT/$f.rb.tmp"; chmod 644 "$APP_ROOT/$f.rb.tmp"; php -l "$APP_ROOT/$f.rb.tmp" >/dev/null; mv -f "$APP_ROOT/$f.rb.tmp" "$APP_ROOT/$f"; echo "restored $f (P33/P36 state)"; done
n=$(src_diff "$PKG/backend/EXPECTED_PRODUCTION_SRC.sha256"); [ "$n" = 0 ] || { echo "FAILED: src/ is not the P36 state ($n differences)" >&2; exit 5; }
t0=$(date +%s); streak=0
while :; do bad="$(routes_401 "$CHECK_ROUTES_P36")"
  [ -z "$bad" ] && streak=$((streak+1)) || streak=0
  [ "$streak" -ge 3 ] && { echo "routes answer 401 (3 consecutive rounds, $(( $(date +%s) - t0 )) s): P36 serving"; break; }
  [ $(( $(date +%s) - t0 )) -ge 120 ] && { echo "WARNING: routes not consistently 401 after 120 s (last:$bad) — files are restored; check again"; for x in $bad; do http_diag "$SITE_URL/api/v1${x%%=*}"; done; break; }
  sleep 2; done
# This backup no longer stands for a live deployment: keep it, but move it out of the top level so that P36's own guarded
# rollback (which refuses while a newer top-level pre_* backup exists) is not blocked by a rolled-back P37.
mkdir -p "$HOME/sadms_release_backups/rolled_back"; mv "$BK" "$HOME/sadms_release_backups/rolled_back/"
echo "backup kept, moved to $HOME/sadms_release_backups/rolled_back/$(basename "$BK")"
echo "Rolled back to P36 (src/ = P36, 107 files; index.html $(h64 "$PUB/index.html")…). No data to undo. New assets stay (unreferenced)."
