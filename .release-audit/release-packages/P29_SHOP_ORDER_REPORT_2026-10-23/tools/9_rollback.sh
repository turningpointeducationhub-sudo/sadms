#!/usr/bin/env bash
# P29 ROLLBACK — always allowed (P29 is read-only: it creates no records, changes no setting, has no migration).
# Order: previous index.html first (the screen disappears), then the P28d routes.php (the four routes stop answering), then
# the two P29 files are moved into the backup directory. Verifies src/ = the deployed P28d state (102 files) and that the
# P29 route answers 404 while P28d's routes still answer.
# Use only after changes began (step 3 or 4 ran). If step 1 (preflight) failed, nothing was changed: stop, do NOT roll back.
# Refuses — changing nothing — if it would overwrite anything but P29: a release backup newer than this one exists (another
# deployment after P29), a live src/ file is neither the P28d nor the P29 version, a P28d file is missing, or the live
# index.html is neither P28d's nor P29's. A partial P29 install (stopped mid-way) is accepted.
#   bash tools/9_rollback.sh <backup-dir> --check     # read-only: would the rollback be allowed?
#   bash tools/9_rollback.sh <backup-dir>
set -euo pipefail
. "$(dirname "$0")/_p29.sh"
BK="${1:?usage: 9_rollback.sh <backup dir> [--check]}"
(cd "$BK" && sha256sum -c --quiet BACKUP_SHA256SUMS) || { echo "REFUSED: backup checksum mismatch" >&2; exit 2; }
[ "$(h16 "$BK/index.html.bak_before_p29")" = "$OLD_INDEX" ] || { echo "REFUSED: backup index is not the P28d build" >&2; exit 2; }
# ---- guard: never overwrite a concurrent or later deployment
later=$(find "$HOME/sadms_release_backups" -mindepth 1 -maxdepth 1 -type d -name 'pre_*' -newer "$BK/BACKUP_SHA256SUMS" ! -path "$BK" 2>/dev/null | sort | tr '\n' ' ')
[ -z "$later" ] || { echo "REFUSED: release backup(s) newer than $BK exist — another deployment may have run after P29: $later(if it is a second P29 backup, use the newest P29 backup instead)" >&2; exit 7; }
allowed="$(mktemp)"; cat "$PKG/backend/EXPECTED_PRODUCTION_SRC.sha256" "$PKG/backend/EXPECTED_SRC_AFTER_P29.sha256" | sed 's#  \./#  #' | sort -u > "$allowed"
unexpected=$( (cd "$APP_ROOT" && find src -type f -name '*.php' | sort | xargs sha256sum) | sed 's#  \./#  #' | grep -v -x -F -f "$allowed" || true); rm -f "$allowed"
[ -z "$unexpected" ] || { echo "REFUSED: live src/ files that are neither P28d nor P29 (a concurrent or later change would be overwritten):" >&2; echo "$unexpected" | cut -c1-16,65- | sed 's/^/  /' >&2; exit 7; }
missing=0; while read -r _ f; do f="${f#./}"; [ "$f" = src/routes.php ] && continue; [ -e "$APP_ROOT/$f" ] || missing=$((missing+1)); done < "$PKG/backend/EXPECTED_PRODUCTION_SRC.sha256"
[ "$missing" = 0 ] || { echo "REFUSED: $missing P28d src file(s) missing — not a P29 install on P28d" >&2; exit 7; }
li="$(h16 "$PUB/index.html")"; { [ "$li" = "$OLD_INDEX" ] || [ "$li" = "$NEW_INDEX" ]; } || { echo "REFUSED: live index.html $li… is neither P28d $OLD_INDEX… nor P29 $NEW_INDEX… — another frontend was deployed" >&2; exit 7; }
echo "guard: live = P28d + $( (cd "$APP_ROOT" && for f in $NEW_FILES; do [ -e "$f" ] && echo x; done) | wc -l | tr -d ' ')/2 P29 files, routes.php $(h16 "$APP_ROOT/src/routes.php")…, index.html $li… — no other deployment found; rollback allowed"
[ "${2:-}" = "--check" ] && { echo "CHECK ONLY: nothing changed"; exit 0; }
cp "$BK/index.html.bak_before_p29" "$PUB/index.html.rb.tmp"; chmod 644 "$PUB/index.html.rb.tmp"; mv -f "$PUB/index.html.rb.tmp" "$PUB/index.html"
echo "index.html -> $(h16 "$PUB/index.html")… (P28d)"
for f in $MODIFIED; do cp "$BK/replaced_files/$f" "$APP_ROOT/$f.rb.tmp"; chmod 644 "$APP_ROOT/$f.rb.tmp"; php -l "$APP_ROOT/$f.rb.tmp" >/dev/null; mv -f "$APP_ROOT/$f.rb.tmp" "$APP_ROOT/$f"; echo "restored $f"; done
for f in $NEW_FILES; do if [ -e "$APP_ROOT/$f" ]; then mkdir -p "$BK/removed_by_rollback/$(dirname "$f")"; mv -f "$APP_ROOT/$f" "$BK/removed_by_rollback/$f"; echo "removed $f (kept in the backup directory)"; fi; done
n=$(src_diff "$PKG/backend/EXPECTED_PRODUCTION_SRC.sha256"); [ "$n" = 0 ] || { echo "FAILED: src/ is not the P28d state ($n differences)" >&2; exit 5; }
t0=$(date +%s); streak=0
while :; do bad=""; for r in $P29_ROUTES; do c=$(http_code "$SITE_URL/api/v1$r"); [ "$c" = 404 ] || bad="$bad $r=$c"; done
  [ -z "$bad" ] && streak=$((streak+1)) || streak=0
  [ "$streak" -ge 3 ] && { echo "all four P29 routes answer 404 (3 consecutive rounds, $(( $(date +%s) - t0 )) s): P28d code serving"; break; }
  [ $(( $(date +%s) - t0 )) -ge 120 ] && { echo "WARNING: P29 routes still not consistently 404 after 120 s (last:$bad) — files are restored; check again in a minute"; for x in $bad; do http_diag "$SITE_URL/api/v1${x%%=*}"; done; break; }
  sleep 2; done
p=$(http_code "$SITE_URL/api/v1/vehicle-plans/00000000-0000-4000-8000-000000000000/loading-checks")
echo "P28d loading-check route: HTTP $p (expect 401) · new assets stay in public_html (harmless, unreferenced)"
echo "Rolled back to P28d (src/ = P28d, 102 files; index.html $(h16 "$PUB/index.html")…). No data to undo."
