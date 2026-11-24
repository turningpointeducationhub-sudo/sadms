#!/usr/bin/env bash
# P29a ROLLBACK → exactly the deployed P29 (P29a creates no records, changes no setting, has no migration).
# Use only after changes began (step 3 or later). If step 1 (preflight) failed, nothing was changed: stop, do NOT roll back.
# Refuses — changing nothing — if it would overwrite anything but P29a: a release backup newer than this one exists (another
# deployment after P29a), a live src/ file is neither the P29 nor the P29a version, a P29 file is missing, routes.php is not
# 05dd55a2, or the live index.html is neither P29's nor P29a's. A partial P29a install is accepted.
# Order: P29 index.html first, then the P29 controller, then the P29 service. Verifies src/ = the deployed P29 state (104 files)
# and that the report routes still answer 401 (P29 stays live; this is not a P29 rollback).
#   bash tools/9_rollback.sh <backup-dir> --check     # read-only: would the rollback be allowed?
#   bash tools/9_rollback.sh <backup-dir>
set -euo pipefail
. "$(dirname "$0")/_p29a.sh"
BK="${1:?usage: 9_rollback.sh <backup dir> [--check]}"
(cd "$BK" && sha256sum -c --quiet BACKUP_SHA256SUMS) || { echo "REFUSED: backup checksum mismatch" >&2; exit 2; }
[ "$(h16 "$BK/index.html.bak_before_p29a")" = "$OLD_INDEX" ] || { echo "REFUSED: backup index is not the P29 build" >&2; exit 2; }
# ---- guard: never overwrite a concurrent or later deployment
later=$(find "$HOME/sadms_release_backups" -mindepth 1 -maxdepth 1 -type d -name 'pre_*' -newer "$BK/BACKUP_SHA256SUMS" ! -path "$BK" 2>/dev/null | sort | tr '\n' ' ')
[ -z "$later" ] || { echo "REFUSED: release backup(s) newer than $BK exist — another deployment may have run after P29a: $later(if it is a second P29a backup, use the newest P29a backup instead)" >&2; exit 7; }
allowed="$(mktemp)"; cat "$PKG/backend/EXPECTED_PRODUCTION_SRC.sha256" "$PKG/backend/EXPECTED_SRC_AFTER_P29A.sha256" | sed 's#  \./#  #' | sort -u > "$allowed"
unexpected=$( (cd "$APP_ROOT" && find src -type f -name '*.php' | sort | xargs sha256sum) | sed 's#  \./#  #' | grep -v -x -F -f "$allowed" || true); rm -f "$allowed"
[ -z "$unexpected" ] || { echo "REFUSED: live src/ files that are neither P29 nor P29a (a concurrent or later change would be overwritten):" >&2; echo "$unexpected" | cut -c1-16,65- | sed 's/^/  /' >&2; exit 7; }
missing=0; while read -r _ f; do f="${f#./}"; [ -e "$APP_ROOT/$f" ] || missing=$((missing+1)); done < "$PKG/backend/EXPECTED_PRODUCTION_SRC.sha256"
[ "$missing" = 0 ] || { echo "REFUSED: $missing P29 src file(s) missing — not a P29a install on P29" >&2; exit 7; }
[ "$(sha256sum "$APP_ROOT/src/routes.php" | cut -d' ' -f1)" = "$ROUTES_SHA" ] || { echo "REFUSED: routes.php is not P29's 05dd55a2 — another change was made" >&2; exit 7; }
li="$(h16 "$PUB/index.html")"; { [ "$li" = "$OLD_INDEX" ] || [ "$li" = "$NEW_INDEX" ]; } || { echo "REFUSED: live index.html $li… is neither P29 $OLD_INDEX… nor P29a $NEW_INDEX… — another frontend was deployed" >&2; exit 7; }
p29a=0; while read -r sum file; do [ "$(sha256sum "$APP_ROOT/${file#./}" | cut -d' ' -f1)" = "$sum" ] && p29a=$((p29a+1)); done < "$PKG/backend/DEPLOY_FILES.sha256"
echo "guard: live = P29 + $p29a/2 P29a files, routes.php 05dd55a2…, index.html $li… — no other deployment found; rollback allowed"
[ "${2:-}" = "--check" ] && { echo "CHECK ONLY: nothing changed"; exit 0; }
cp "$BK/index.html.bak_before_p29a" "$PUB/index.html.rb.tmp"; chmod 644 "$PUB/index.html.rb.tmp"; mv -f "$PUB/index.html.rb.tmp" "$PUB/index.html"
echo "index.html -> $(h16 "$PUB/index.html")… (P29)"
for f in src/Http/Controllers/ShopOrderReportController.php src/Domain/ShopOrderReportService.php; do cp "$BK/replaced_files/$f" "$APP_ROOT/$f.rb.tmp"; chmod 644 "$APP_ROOT/$f.rb.tmp"; php -l "$APP_ROOT/$f.rb.tmp" >/dev/null; mv -f "$APP_ROOT/$f.rb.tmp" "$APP_ROOT/$f"; echo "restored $f (P29)"; done
n=$(src_diff "$PKG/backend/EXPECTED_PRODUCTION_SRC.sha256"); [ "$n" = 0 ] || { echo "FAILED: src/ is not the P29 state ($n differences)" >&2; exit 5; }
t0=$(date +%s); streak=0
while :; do bad=""; for r in $P29_ROUTES; do c=$(http_code "$SITE_URL/api/v1$r"); [ "$c" = 401 ] || bad="$bad $r=$c"; done
  [ -z "$bad" ] && streak=$((streak+1)) || streak=0
  [ "$streak" -ge 3 ] && { echo "report routes answer 401 (3 consecutive rounds, $(( $(date +%s) - t0 )) s): P29 serving"; break; }
  [ $(( $(date +%s) - t0 )) -ge 120 ] && { echo "WARNING: report routes not consistently 401 after 120 s (last:$bad) — files are restored; check again"; for x in $bad; do http_diag "$SITE_URL/api/v1${x%%=*}"; done; break; }
  sleep 2; done
# This backup no longer stands for a live deployment: keep it, but move it out of the top level so that P29's own guarded
# rollback (which refuses while a newer top-level pre_* backup exists) is not blocked by a rolled-back P29a.
mkdir -p "$HOME/sadms_release_backups/rolled_back"; mv "$BK" "$HOME/sadms_release_backups/rolled_back/"
echo "backup kept, moved to $HOME/sadms_release_backups/rolled_back/$(basename "$BK")"
echo "Rolled back to P29 (src/ = P29, 104 files; index.html $(h16 "$PUB/index.html")…). No data to undo. New assets stay (unreferenced)."
