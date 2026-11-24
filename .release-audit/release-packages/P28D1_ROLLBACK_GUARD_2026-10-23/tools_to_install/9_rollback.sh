#!/usr/bin/env bash
# P28d CODE ROLLBACK — ONLY while ZERO P28d records exist (no loading check, no bypass window, no confirmed or bypassed
# dispatch, no expected return recorded on confirmed loading); no override. Switches the loading gate off (logged), then
# restores the six P28c files and the previous index.html from the step-2 backup and removes the two new files. M14 stays
# (tools/9b_rollback_m14.sh). Once any P28d record exists: keep P28d and fix forward — see RECOVERY.md (the emergency
# bypass, tools/7_loading_bypass.sh, is the owner-authorised way to keep dispatching meanwhile).
# P28D1 GUARD (2026-10-23): before ANY change, refuses — changing nothing — unless the live server is P28d (or a partial
# P28d install) on P28c and nothing else: every live src/ file is the P28c (backup) or the P28d version, no P28c file is
# missing, index.html is P28d's or the P28c/P28c1 build, public_html/index.php is as at the backup, and the migration ledger
# is the backup's plus M14 only. So it refuses while P29 or any later release is installed: roll that release back first
# (P29: its own tools/9_rollback.sh). A release backup newer than <backup-dir> (a later release was deployed, even if since
# rolled back) also refuses unless --later-releases-rolled-back is given; that option never skips any other check.
#   bash tools/9_rollback.sh <backup-dir> --check     # read-only: would the rollback be allowed?
#   bash tools/9_rollback.sh <backup-dir> [--later-releases-rolled-back]
set -euo pipefail
. "$(dirname "$0")/_p28d.sh"
BK="${1:?usage: 9_rollback.sh <backup dir> [--check] [--later-releases-rolled-back]}"; shift
CHECK=0; LATER_OK=0
for a in "$@"; do case "$a" in --check) CHECK=1;; --later-releases-rolled-back) LATER_OK=1;; *) echo "REFUSED: unknown option $a" >&2; exit 1;; esac; done
CNF="$(dbcnf)"; trap 'rm -f "${CNF:?}"' EXIT; CLIENT="$(command -v mariadb || command -v mysql)"; DB="$(envval DB_NAME)"
recs="$("$CLIENT" --defaults-extra-file="$CNF" -N "$DB" -e "$P28D_RECORDS_SQL")"
echo "P28d records: $recs"
[ "$recs" = 0 ] || { echo "REFUSED: P28d records exist (loading checks, bypass windows or confirmed dispatches). Keep P28d and fix forward (RECOVERY.md)." >&2; exit 4; }
(cd "$BK" && sha256sum -c --quiet BACKUP_SHA256SUMS) || { echo "REFUSED: backup checksum mismatch" >&2; exit 2; }
is_old_index "$(h16 "$BK/index.html.bak_before_p28d")" || { echo "REFUSED: backup index is neither the P28c nor the P28c1 build" >&2; exit 2; }
# ---- P28D1 guard: never overwrite P29 or any later release (read-only; nothing above or here changes anything) -------------
G="$(mktemp -d)"; trap 'rm -f "${CNF:?}"; rm -rf "${G:?}"' EXIT
later=$(find "$HOME/sadms_release_backups" -mindepth 1 -maxdepth 1 -type d -name 'pre_*' -newer "$BK/BACKUP_SHA256SUMS" ! -path "$BK" 2>/dev/null | sort | tr '\n' ' ')
if [ -n "$later" ] && [ "$LATER_OK" = 0 ]; then echo "REFUSED: release backup(s) newer than $BK exist — a later release (e.g. P29) was deployed after P28d: $later
  Roll that release back with ITS OWN rollback first; only when it has been rolled back, rerun with --later-releases-rolled-back (every other check still applies)." >&2; exit 7; fi
[ -z "$later" ] || echo "note: newer release backup(s) acknowledged as rolled back: $later"
mkdir -p "$G/p28c" && tar -C "$G/p28c" -xzf "$BK/src.tar.gz"
[ -d "$G/p28c/src" ] || { echo "REFUSED: the backup's src.tar.gz has no src/ directory" >&2; exit 2; }
( cd "$G/p28c" && find src -type f | sort | xargs sha256sum ) | sed 's#  \./#  #' > "$G/allowed"
( cd "$PKG/backend/files" && find src -type f | sort | xargs sha256sum ) | sed 's#  \./#  #' >> "$G/allowed"
( cd "$APP_ROOT" && find src -type f | sort | xargs sha256sum ) | sed 's#  \./#  #' > "$G/live"
unexpected=$(grep -v -x -F -f "$G/allowed" "$G/live" || true)
[ -z "$unexpected" ] || { echo "REFUSED: live src/ files that are neither the P28c (backup) nor the P28d version — P29 or a later release is installed; roll it back first, nothing was changed:" >&2; echo "$unexpected" | cut -c1-16,65- | sed 's/^/  /' >&2; exit 7; }
missing=0; while read -r _ f; do [ -e "$APP_ROOT/$f" ] || { echo "  missing: $f" >&2; missing=$((missing+1)); }; done < <(cd "$G/p28c" && find src -type f | sort | sed 's/^/x /')
[ "$missing" = 0 ] || { echo "REFUSED: $missing P28c src file(s) missing — not P28d on P28c; nothing was changed" >&2; exit 7; }
li="$(h16 "$PUB/index.html")"; { [ "$li" = "$NEW_INDEX" ] || is_old_index "$li"; } || { echo "REFUSED: live index.html $li… is neither P28d $NEW_INDEX… nor P28c/P28c1 — another frontend (P29 or later) is installed; nothing was changed" >&2; exit 7; }
ip_live="$(sha256sum "$PUB/index.php" | cut -d' ' -f1)"; ip_bk="$(grep -E '  (\./)?index\.php$' "$BK/public_html_sha256_before.txt" | head -1 | cut -d' ' -f1 || true)"
[ -n "$ip_bk" ] && [ "$ip_live" = "$ip_bk" ] || { echo "REFUSED: public_html/index.php differs from the backup (${ip_live:0:16}… vs ${ip_bk:0:16}…) — not P28d alone; nothing was changed" >&2; exit 7; }
led_bk="$(awk -F'\t' '$1=="schema_migrations"{print $2}' "$BK/business_counts_before.tsv")"
led_now="$("$CLIENT" --defaults-extra-file="$CNF" -N "$DB" -e "SELECT COUNT(*) FROM schema_migrations")"
m14="$("$CLIENT" --defaults-extra-file="$CNF" -N "$DB" -e "SELECT COUNT(*) FROM schema_migrations WHERE filename = '$M14.sql'")"
[ -n "$led_bk" ] && [ "$led_now" = "$((led_bk + 1))" ] && [ "$m14" = 1 ] || { echo "REFUSED: migration ledger is $led_now (backup $led_bk + M14 expected, M14 rows $m14) — a later migration exists or M14 is missing; nothing was changed" >&2; exit 7; }
echo "guard: live = P28d on P28c only — src/ $(wc -l < "$G/live" | tr -d ' ') files all P28c or P28d, $( (cd "$APP_ROOT" && for f in $NEW_FILES; do [ -e "$f" ] && echo x; done) | wc -l | tr -d ' ')/2 P28d new files, routes.php $(h16 "$APP_ROOT/src/routes.php")…, index.html $li…, index.php unchanged, ledger $led_now (backup $led_bk + M14) — rollback allowed"
[ "$CHECK" = 1 ] && { echo "CHECK ONLY: nothing changed"; exit 0; }
# ---- unchanged P28d rollback from here -------------------------------------------------------------------------------------
"$CLIENT" --defaults-extra-file="$CNF" "$DB" -e "
  INSERT INTO trip_reconciliation_control_log (field, old_value, new_value, note, changed_via)
    SELECT 'loading_gate_go_live_at', DATE_FORMAT(loading_gate_go_live_at, '%Y-%m-%d %H:%i:%s.%f'), NULL, 'P28d rolled back (no P28d records): loading gate off', 'tools/9_rollback.sh (P28d)'
      FROM trip_reconciliation_control WHERE id = 1 AND loading_gate_go_live_at IS NOT NULL;
  UPDATE trip_reconciliation_control SET loading_gate_go_live_at = NULL WHERE id = 1;"
echo "loading gate off"
cp "$BK/index.html.bak_before_p28d" "$PUB/index.html.rb.tmp"; chmod 644 "$PUB/index.html.rb.tmp"; mv -f "$PUB/index.html.rb.tmp" "$PUB/index.html"
echo "index.html -> $(h16 "$PUB/index.html")… (as before P28d)"
for f in src/routes.php src/Http/Controllers/VehiclePlanController.php src/Http/Controllers/TripStockReconciliationController.php src/Domain/TripStockReconciliationService.php src/Domain/VehiclePlanService.php src/Domain/OrderService.php; do
  cp "$BK/replaced_files/$f" "$APP_ROOT/$f.rb.tmp"; chmod 644 "$APP_ROOT/$f.rb.tmp"; php -l "$APP_ROOT/$f.rb.tmp" >/dev/null; mv -f "$APP_ROOT/$f.rb.tmp" "$APP_ROOT/$f"; echo "restored $f"
done
for f in $NEW_FILES; do mkdir -p "$BK/removed_by_rollback/$(dirname "$f")"; mv -f "$APP_ROOT/$f" "$BK/removed_by_rollback/$f"; echo "removed $f (kept in the backup directory)"; done
n=$(src_diff "$PKG/backend/EXPECTED_PRODUCTION_SRC.sha256"); [ "$n" = 0 ] || { echo "FAILED: src/ is not the P28c state ($n differences)" >&2; exit 5; }
c=000; for i in $(seq 1 60); do c=$(curl -s -o /dev/null -w '%{http_code}' --max-time 10 "$SITE_URL/api/v1/vehicle-plans/00000000-0000-4000-8000-000000000000/loading-checks"); [ "$c" = 404 ] && break; sleep 1; done
[ "$c" = 404 ] && { echo "web server answering with the P28c code after ${i} s; waiting 10 s more for every restored file"; sleep 10; } || echo "WARNING: the P28d route still answers (HTTP $c) — check again in a minute"
echo "Rolled back to P28c (src/ = P28c, 100 files; frontend as before P28d). M14 left in place (tools/9b_rollback_m14.sh)."
