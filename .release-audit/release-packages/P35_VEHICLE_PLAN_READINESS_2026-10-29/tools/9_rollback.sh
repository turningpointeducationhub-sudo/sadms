#!/usr/bin/env bash
# P35 ROLLBACK → exactly the deployed P34 code. P35 has no migration. Use only after changes began (step 3 or later). If
# step 1 (preflight) failed, nothing was changed: stop, do NOT roll back.
# DATA: nothing is deleted or reset. Plans, memberships, dispatches and their stock/invoice records made while P35 was live
# stay as they are and remain valid under P34. Any company's "dispatch only through a vehicle plan" settings row
# (vehicle_planning.required) is KEPT but no longer read: with P34 code the generic Dispatched button is offered again to
# every company. Its audit history stays.
# Refuses — changing nothing — if it would overwrite anything but P35: a release backup newer than this one exists (another
# deployment after P35), a live src/ file is neither the P34 nor the P35 version, a P34 file is missing, routes.php is neither
# d128ec86 nor P35's, or the live index.html is neither P34's nor P35's. A partial P35 install is accepted.
# Order: P34 index.html first, then routes.php (switches the new route off), OrderController, VehiclePlanController,
# VehiclePlanService, OrderService, then the new controller is removed. Verifies src/ = the deployed P34 state (106 files),
# that the existing routes answer 401, and that /vehicle-planning-settings no longer exists.
#   bash tools/9_rollback.sh <backup-dir> --check     # read-only: would the rollback be allowed?
#   bash tools/9_rollback.sh <backup-dir>
set -euo pipefail
. "$(dirname "$0")/_p35.sh"
BK="${1:?usage: 9_rollback.sh <backup dir> [--check]}"
(cd "$BK" && sha256sum -c --quiet BACKUP_SHA256SUMS) || { echo "REFUSED: backup checksum mismatch" >&2; exit 2; }
[ "$(h16 "$BK/index.html.bak_before_p35")" = "$OLD_INDEX" ] || { echo "REFUSED: backup index is not the P34 build" >&2; exit 2; }
(cd "$BK/replaced_files" && sed 's#  \./#  #' "$PKG/backend/BASELINE_FILES.sha256" | sha256sum -c --quiet >/dev/null 2>&1) || { echo "REFUSED: backup's replaced files are not the P34 baseline" >&2; exit 2; }
# ---- guard: never overwrite a concurrent or later deployment
later=$(find "$HOME/sadms_release_backups" -mindepth 1 -maxdepth 1 -type d -name 'pre_*' -newer "$BK/BACKUP_SHA256SUMS" ! -path "$BK" 2>/dev/null | sort | tr '\n' ' ')
[ -z "$later" ] || { echo "REFUSED: release backup(s) newer than $BK exist — another deployment may have run after P35: $later(if it is a second P35 backup, use the newest P35 backup instead)" >&2; exit 7; }
allowed="$(mktemp)"; cat "$PKG/backend/EXPECTED_PRODUCTION_SRC.sha256" "$PKG/backend/EXPECTED_SRC_AFTER_P35.sha256" | sed 's#  \./#  #' | sort -u > "$allowed"
unexpected=$( (cd "$APP_ROOT" && find src -type f -name '*.php' | sort | xargs sha256sum) | sed 's#  \./#  #' | grep -v -x -F -f "$allowed" || true); rm -f "$allowed"
[ -z "$unexpected" ] || { echo "REFUSED: live src/ files that are neither P34 nor P35 (a concurrent or later change would be overwritten):" >&2; echo "$unexpected" | cut -c1-16,65- | sed 's/^/  /' >&2; exit 7; }
missing=0; while read -r _ f; do f="${f#./}"; [ -e "$APP_ROOT/$f" ] || missing=$((missing+1)); done < "$PKG/backend/EXPECTED_PRODUCTION_SRC.sha256"
[ "$missing" = 0 ] || { echo "REFUSED: $missing P34 src file(s) missing — not a P35 install on P34" >&2; exit 7; }
lr="$(sha256sum "$APP_ROOT/src/routes.php" | cut -d' ' -f1)"; { [ "$lr" = "$ROUTES_SHA" ] || [ "$lr" = "$NEW_ROUTES_SHA" ]; } || { echo "REFUSED: routes.php ${lr:0:16}… is neither d128ec86 nor P35's — another change was made" >&2; exit 7; }
li="$(h16 "$PUB/index.html")"; { [ "$li" = "$OLD_INDEX" ] || [ "$li" = "$NEW_INDEX" ]; } || { echo "REFUSED: live index.html $li… is neither P34 $OLD_INDEX… nor P35 $NEW_INDEX… — another frontend was deployed" >&2; exit 7; }
p35=0; while read -r sum file; do f="$APP_ROOT/${file#./}"; [ -e "$f" ] && [ "$(sha256sum "$f" | cut -d' ' -f1)" = "$sum" ] && p35=$((p35+1)); done < "$PKG/backend/DEPLOY_FILES.sha256"
echo "guard: live = P34 + $p35/6 P35 files, routes.php ${lr:0:16}…, index.html $li… — no other deployment found; rollback allowed"
[ "${2:-}" = "--check" ] && { echo "CHECK ONLY: nothing changed"; exit 0; }
cp "$BK/index.html.bak_before_p35" "$PUB/index.html.rb.tmp"; chmod 644 "$PUB/index.html.rb.tmp"; mv -f "$PUB/index.html.rb.tmp" "$PUB/index.html"
echo "index.html -> $(h16 "$PUB/index.html")… (P34)"
for f in $ROLLBACK_ORDER; do
  cp "$BK/replaced_files/$f" "$APP_ROOT/$f.rb.tmp"; chmod 644 "$APP_ROOT/$f.rb.tmp"; php -l "$APP_ROOT/$f.rb.tmp" >/dev/null
  mv -f "$APP_ROOT/$f.rb.tmp" "$APP_ROOT/$f"; echo "restored $f ($(h16 "$APP_ROOT/$f" | cut -c1-8)…)"
done
for f in $NEW_FILES; do rm -f "${APP_ROOT:?}/${f:?}"; echo "removed $f (new in P35)"; done
n=$(src_diff "$PKG/backend/EXPECTED_PRODUCTION_SRC.sha256"); [ "$n" = 0 ] || { echo "FAILED: src/ is not the P34 state ($n differences)" >&2; exit 5; }
t0=$(date +%s); streak=0
while :; do bad="$(routes_401)"
  [ -z "$bad" ] && streak=$((streak+1)) || streak=0
  [ "$streak" -ge 3 ] && { echo "existing routes answer 401 (3 consecutive rounds, $(( $(date +%s) - t0 )) s): P34 serving"; break; }
  [ $(( $(date +%s) - t0 )) -ge 120 ] && { echo "WARNING: routes not consistently 401 after 120 s (last:$bad) — files are restored; check again"; for x in $bad; do http_diag "$SITE_URL/api/v1${x%%=*}"; done; break; }
  sleep 2; done
echo "INFO  /vehicle-planning-settings signed out now -> $(http_code "$SITE_URL/api/v1/vehicle-planning-settings") (P34 has no such route)"
CNF="$(dbcnf)"; CLIENT="$(command -v mariadb || command -v mysql)"; DB="$(envval DB_NAME)"
echo "INFO  companies whose P35 switch row is ON (kept, no longer read by P34 code): $("$CLIENT" --defaults-extra-file="$CNF" -N "$DB" -e "SELECT COUNT(*) FROM settings WHERE \`key\` = 'vehicle_planning.required' AND value = '1'")"; rm -f "${CNF:?}"
# This backup no longer stands for a live deployment: keep it, but move it out of the top level so that P34's own guarded
# rollback (which refuses while a newer top-level pre_* backup exists) is not blocked by a rolled-back P35.
mkdir -p "$HOME/sadms_release_backups/rolled_back"; mv "$BK" "$HOME/sadms_release_backups/rolled_back/"
echo "backup kept, moved to $HOME/sadms_release_backups/rolled_back/$(basename "$BK")"
echo "Rolled back to P34 (src/ = P34, 106 files; index.html $(h16 "$PUB/index.html")…). No data to undo. New assets stay (unreferenced)."
