#!/usr/bin/env bash
# P34 ROLLBACK → exactly the deployed P33 (P34 creates no records, changes no setting, has no migration).
# Use only after changes began (step 3 or later). If step 1 (preflight) failed, nothing was changed: stop, do NOT roll back.
# Refuses — changing nothing — if it would overwrite anything but P34: a release backup newer than this one exists (another
# deployment after P34), a live src/ file is neither the P33 nor the P34 version, a P33 file is missing, routes.php is
# neither 05dd55a2 nor P34's, or the live index.html is neither P33's nor P34's. A partial P34 install is accepted.
# Order: P33 index.html first, then routes.php (switches the four new routes off), then the two new files are removed.
# Verifies src/ = the deployed P33 state (104 files) and that the existing routes answer 401 and the new ones no longer do.
#   bash tools/9_rollback.sh <backup-dir> --check     # read-only: would the rollback be allowed?
#   bash tools/9_rollback.sh <backup-dir>
set -euo pipefail
. "$(dirname "$0")/_p34.sh"
BK="${1:?usage: 9_rollback.sh <backup dir> [--check]}"
(cd "$BK" && sha256sum -c --quiet BACKUP_SHA256SUMS) || { echo "REFUSED: backup checksum mismatch" >&2; exit 2; }
[ "$(h16 "$BK/index.html.bak_before_p34")" = "$OLD_INDEX" ] || { echo "REFUSED: backup index is not the P33 build" >&2; exit 2; }
[ "$(sha256sum "$BK/replaced_files/src/routes.php" | cut -d' ' -f1)" = "$ROUTES_SHA" ] || { echo "REFUSED: backup routes.php is not 05dd55a2" >&2; exit 2; }
# ---- guard: never overwrite a concurrent or later deployment
later=$(find "$HOME/sadms_release_backups" -mindepth 1 -maxdepth 1 -type d -name 'pre_*' -newer "$BK/BACKUP_SHA256SUMS" ! -path "$BK" 2>/dev/null | sort | tr '\n' ' ')
[ -z "$later" ] || { echo "REFUSED: release backup(s) newer than $BK exist — another deployment may have run after P34: $later(if it is a second P34 backup, use the newest P34 backup instead)" >&2; exit 7; }
allowed="$(mktemp)"; cat "$PKG/backend/EXPECTED_PRODUCTION_SRC.sha256" "$PKG/backend/EXPECTED_SRC_AFTER_P34.sha256" | sed 's#  \./#  #' | sort -u > "$allowed"
unexpected=$( (cd "$APP_ROOT" && find src -type f -name '*.php' | sort | xargs sha256sum) | sed 's#  \./#  #' | grep -v -x -F -f "$allowed" || true); rm -f "$allowed"
[ -z "$unexpected" ] || { echo "REFUSED: live src/ files that are neither P33 nor P34 (a concurrent or later change would be overwritten):" >&2; echo "$unexpected" | cut -c1-16,65- | sed 's/^/  /' >&2; exit 7; }
missing=0; while read -r _ f; do f="${f#./}"; [ -e "$APP_ROOT/$f" ] || missing=$((missing+1)); done < "$PKG/backend/EXPECTED_PRODUCTION_SRC.sha256"
[ "$missing" = 0 ] || { echo "REFUSED: $missing P33 src file(s) missing — not a P34 install on P33" >&2; exit 7; }
lr="$(sha256sum "$APP_ROOT/src/routes.php" | cut -d' ' -f1)"; { [ "$lr" = "$ROUTES_SHA" ] || [ "$lr" = "$NEW_ROUTES_SHA" ]; } || { echo "REFUSED: routes.php ${lr:0:16}… is neither 05dd55a2 nor P34's — another change was made" >&2; exit 7; }
li="$(h16 "$PUB/index.html")"; { [ "$li" = "$OLD_INDEX" ] || [ "$li" = "$NEW_INDEX" ]; } || { echo "REFUSED: live index.html $li… is neither P33 $OLD_INDEX… nor P34 $NEW_INDEX… — another frontend was deployed" >&2; exit 7; }
p34=0; while read -r sum file; do f="$APP_ROOT/${file#./}"; [ -e "$f" ] && [ "$(sha256sum "$f" | cut -d' ' -f1)" = "$sum" ] && p34=$((p34+1)); done < "$PKG/backend/DEPLOY_FILES.sha256"
echo "guard: live = P33 + $p34/3 P34 files, routes.php ${lr:0:16}…, index.html $li… — no other deployment found; rollback allowed"
[ "${2:-}" = "--check" ] && { echo "CHECK ONLY: nothing changed"; exit 0; }
cp "$BK/index.html.bak_before_p34" "$PUB/index.html.rb.tmp"; chmod 644 "$PUB/index.html.rb.tmp"; mv -f "$PUB/index.html.rb.tmp" "$PUB/index.html"
echo "index.html -> $(h16 "$PUB/index.html")… (P33)"
cp "$BK/replaced_files/src/routes.php" "$APP_ROOT/src/routes.php.rb.tmp"; chmod 644 "$APP_ROOT/src/routes.php.rb.tmp"; php -l "$APP_ROOT/src/routes.php.rb.tmp" >/dev/null
mv -f "$APP_ROOT/src/routes.php.rb.tmp" "$APP_ROOT/src/routes.php"; echo "restored src/routes.php (05dd55a2…)"
for f in $NEW_FILES; do rm -f "${APP_ROOT:?}/${f:?}"; echo "removed $f (new in P34)"; done
n=$(src_diff "$PKG/backend/EXPECTED_PRODUCTION_SRC.sha256"); [ "$n" = 0 ] || { echo "FAILED: src/ is not the P33 state ($n differences)" >&2; exit 5; }
t0=$(date +%s); streak=0
while :; do bad="$(routes_401)"
  [ -z "$bad" ] && streak=$((streak+1)) || streak=0
  [ "$streak" -ge 3 ] && { echo "existing routes answer 401 (3 consecutive rounds, $(( $(date +%s) - t0 )) s): P33 serving"; break; }
  [ $(( $(date +%s) - t0 )) -ge 120 ] && { echo "WARNING: routes not consistently 401 after 120 s (last:$bad) — files are restored; check again"; for x in $bad; do http_diag "$SITE_URL/api/v1${x%%=*}"; done; break; }
  sleep 2; done
echo "INFO  /reports/sales-report signed out now -> $(http_code "$SITE_URL/api/v1/reports/sales-report") (P33 has no such route)"
# This backup no longer stands for a live deployment: keep it, but move it out of the top level so that P33's own guarded
# rollback (which refuses while a newer top-level pre_* backup exists) is not blocked by a rolled-back P34.
mkdir -p "$HOME/sadms_release_backups/rolled_back"; mv "$BK" "$HOME/sadms_release_backups/rolled_back/"
echo "backup kept, moved to $HOME/sadms_release_backups/rolled_back/$(basename "$BK")"
echo "Rolled back to P33 (src/ = P33, 104 files; index.html $(h16 "$PUB/index.html")…). No data to undo. New assets stay (unreferenced)."
