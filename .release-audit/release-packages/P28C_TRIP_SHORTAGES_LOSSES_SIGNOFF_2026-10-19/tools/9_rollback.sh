#!/usr/bin/env bash
# P28c CODE ROLLBACK — ONLY with writes ALL_PAUSED (tools/7) and ZERO P28c records; no override. Restores the P28b files and
# the P28b1 index.html from the step-2 backup and removes the one new file. M13 stays (tools/9b_rollback_m13.sh).
# Once a P28c record exists (shortage, approved loss, recovery, decision, correction, sign-off): recovery mode + fix forward.
#   bash tools/9_rollback.sh <backup-dir>
set -euo pipefail
. "$(dirname "$0")/_p28c.sh"
BK="${1:?usage: 9_rollback.sh <backup dir>}"
CNF="$(dbcnf)"; trap 'rm -f "$CNF"' EXIT; CLIENT="$(command -v mariadb || command -v mysql)"; DB="$(envval DB_NAME)"
mode="$("$CLIENT" --defaults-extra-file="$CNF" -N "$DB" -e "SELECT writes_mode FROM trip_reconciliation_control WHERE id = 1")"
[ "$mode" = "ALL_PAUSED" ] || { echo "REFUSED: run tools/7_reconciliation_mode.sh pause-all \"<why>\" first (writes are $mode)" >&2; exit 3; }
recs="$("$CLIENT" --defaults-extra-file="$CNF" -N "$DB" -e "$P28C_RECORDS_SQL")"
echo "P28c records: $recs"
[ "$recs" = 0 ] || { echo "REFUSED: P28c records exist. Stay on P28c in recovery mode and fix forward." >&2; exit 4; }
(cd "$BK" && sha256sum -c --quiet BACKUP_SHA256SUMS) || { echo "REFUSED: backup checksum mismatch" >&2; exit 2; }
[ "$(h16 "$BK/index.html.bak_before_p28c")" = "$OLD_INDEX" ] || { echo "REFUSED: backup index is not the P28b1 build" >&2; exit 2; }
cp "$BK/index.html.bak_before_p28c" "$PUB/index.html.rb.tmp"; chmod 644 "$PUB/index.html.rb.tmp"; mv -f "$PUB/index.html.rb.tmp" "$PUB/index.html"
echo "index.html -> $(h16 "$PUB/index.html")… (P28b1)"
for f in src/routes.php src/Http/Controllers/TripStockReconciliationController.php src/Domain/TripStockReconciliationService.php src/Domain/OrderService.php src/Domain/DeliveryReturnService.php; do
  cp "$BK/replaced_files/$f" "$APP_ROOT/$f.rb.tmp"; chmod 644 "$APP_ROOT/$f.rb.tmp"; php -l "$APP_ROOT/$f.rb.tmp" >/dev/null; mv -f "$APP_ROOT/$f.rb.tmp" "$APP_ROOT/$f"; echo "restored $f"
done
for f in $NEW_FILES; do mkdir -p "$BK/removed_by_rollback/$(dirname "$f")"; mv -f "$APP_ROOT/$f" "$BK/removed_by_rollback/$f"; echo "removed $f (kept in the backup directory)"; done
n=$(src_diff "$PKG/backend/EXPECTED_PRODUCTION_SRC.sha256"); [ "$n" = 0 ] || { echo "FAILED: src/ is not the P28b state ($n differences)" >&2; exit 5; }
echo "Rolled back to P28b + P28b1 (src/ = P28b, 99 files). Writes stay ALL_PAUSED until resumed with tools/7. M13 left in place."
