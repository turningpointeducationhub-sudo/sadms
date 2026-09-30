#!/usr/bin/env bash
# Restore DRILL — proves a backup can actually be restored, without ever touching the live database.
#
#   scripts/restore_drill.sh /path/to/sadms_db_<ts>.sql.gz [--manifest manifest_<ts>.txt] [--host H] [--port P] [--user U] [--keep]
#
# Restores into a NEW scratch database (sadms_drill_<timestamp>) on the server you point it at — NEVER point it at the
# production server's live schema; run it on a workstation/container (e.g. `docker run mariadb:11.8`), or on the host
# against a scratch DB name. Steps: verify SHA-256 vs manifest (if given) -> gzip -t -> restore -> table/row sanity ->
# FK integrity -> print a row-count table -> drop the scratch DB (unless --keep).
# Exit 0 only if EVERY step passed. Password via MYSQL_PWD (never on the command line). MYSQL_CMD overrides the client.
set -uo pipefail
DUMP="${1:-}"; shift || true
MANIFEST=""; HOST="127.0.0.1"; PORT="3306"; USER_="root"; KEEP=0
while [ $# -gt 0 ]; do case "$1" in
  --manifest) MANIFEST="$2"; shift 2;; --host) HOST="$2"; shift 2;; --port) PORT="$2"; shift 2;;
  --user) USER_="$2"; shift 2;; --keep) KEEP=1; shift;; *) echo "unknown arg $1"; exit 2;; esac; done
[ -f "$DUMP" ] || { echo "usage: $0 dump.sql.gz [--manifest f] [--host H --port P --user U] [--keep]"; exit 2; }
# MYSQL_CMD overrides the client entirely, e.g. MYSQL_CMD="docker exec -i my-mariadb mariadb -uroot" (used when the local
# client cannot authenticate to the target server). Otherwise the mysql client with --host/--port/--user is used.
if [ -n "${MYSQL_CMD:-}" ]; then read -r -a CLIENT <<< "$MYSQL_CMD"; else CLIENT=(mysql -h "$HOST" -P "$PORT" -u "$USER_"); fi
DB="sadms_drill_$(date +%Y%m%d_%H%M%S)"
fail() { echo "DRILL FAILED: $*"; [ "$KEEP" = 1 ] || "${CLIENT[@]}" -e "DROP DATABASE IF EXISTS \`$DB\`" 2>/dev/null; exit 1; }
sha256() { if command -v sha256sum >/dev/null; then sha256sum "$1" | cut -d' ' -f1; else shasum -a 256 "$1" | cut -d' ' -f1; fi; }

if [ -n "$MANIFEST" ]; then
  want=$(grep '^db_backup_sha256=' "$MANIFEST" | cut -d= -f2); have=$(sha256 "$DUMP")
  [ "$want" = "$have" ] || fail "checksum mismatch (manifest $want, file $have)"; echo "ok  checksum matches manifest"
fi
gzip -t "$DUMP" || fail "gzip integrity"; echo "ok  gzip integrity"
"${CLIENT[@]}" -e "CREATE DATABASE \`$DB\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci" || fail "cannot create scratch database"
start=$(date +%s)
gunzip -c "$DUMP" | "${CLIENT[@]}" "$DB" || fail "restore statements failed"; echo "ok  restored in $(( $(date +%s) - start ))s into $DB"

tables=$("${CLIENT[@]}" -N -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='$DB' AND table_type='BASE TABLE'")
[ "$tables" -ge 50 ] || fail "only $tables tables restored (expected >= 50)"; echo "ok  $tables tables"
for t in tenants users orders order_items invoices payments retailers products stock_movements vehicle_plans audit_logs; do
  "${CLIENT[@]}" -N -e "SELECT 1 FROM \`$DB\`.\`$t\` LIMIT 1" >/dev/null 2>&1 || fail "table $t missing or unreadable"; done; echo "ok  core tables readable"
orphans=$("${CLIENT[@]}" -N -e "SELECT COUNT(*) FROM \`$DB\`.order_items oi LEFT JOIN \`$DB\`.orders o ON o.id=oi.order_id WHERE o.id IS NULL")
[ "$orphans" = 0 ] || fail "$orphans order_items without an order"; echo "ok  no orphaned order_items"
echo "-- row counts (compare with the manifest date's expectations):"
for t in orders order_items invoices payments retailers products stock_movements users vehicle_plans delivery_events audit_logs credit_notes; do
  printf '   %-20s %s\n' "$t" "$("${CLIENT[@]}" -N -e "SELECT COUNT(*) FROM \`$DB\`.\`$t\`" 2>/dev/null || echo n/a)"; done
if [ "$KEEP" = 1 ]; then echo "kept scratch database: $DB"; else "${CLIENT[@]}" -e "DROP DATABASE \`$DB\`" && echo "ok  scratch database dropped"; fi
echo "DRILL PASSED"
