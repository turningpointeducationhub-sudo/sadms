#!/usr/bin/env bash
# P28b STEP 2 — BACKUP (same shape as P27). Writes ONLY into a new mode-700 directory; changes nothing in the app or
# the database (mariadb-dump --single-transaction = one consistent read).
#   bash tools/2_backup_before_release.sh      -> prints the backup directory on success
set -euo pipefail
APP_ROOT="${APP_ROOT:-$HOME/domains/sadms.shop}"
PKG="$(cd "$(dirname "$0")/.." && pwd)"
STAMP="$(date -u +%Y%m%d_%H%M%SZ)"
DIR="$HOME/sadms_release_backups/pre_p28b_$STAMP"
umask 077; mkdir -p "$DIR"; chmod 700 "$DIR"
envval() { grep -E "^$1=" "$APP_ROOT/.env" | tail -1 | cut -d= -f2- | sed -e 's/^[[:space:]]*//' -e 's/[[:space:]]*$//' -e "s/^[\"']//" -e "s/[\"']\$//"; }
CNF="$(mktemp)"; trap 'rm -f "$CNF"' EXIT
{ echo "[client]"; echo "host=$(envval DB_HOST)"; p="$(envval DB_PORT)"; [ -n "$p" ] && echo "port=$p"; echo "user=$(envval DB_USER)"; echo "password=$(envval DB_PASS)"; [ "${SIM_SKIP_SSL:-0}" = 1 ] && echo "skip-ssl"; } > "$CNF"   # SIM_SKIP_SSL: local rehearsal only
DUMP="$(command -v mariadb-dump || command -v mysqldump)"; CLIENT="$(command -v mariadb || command -v mysql)"
"$DUMP" --defaults-extra-file="$CNF" --single-transaction --routines --triggers --hex-blob "$(envval DB_NAME)" | gzip > "$DIR/db_full.sql.gz"
gzip -t "$DIR/db_full.sql.gz"
"$CLIENT" --defaults-extra-file="$CNF" -N "$(envval DB_NAME)" -e "SELECT 'orders',COUNT(*) FROM orders UNION ALL SELECT 'invoices',COUNT(*) FROM invoices UNION ALL SELECT 'order_items',COUNT(*) FROM order_items UNION ALL SELECT 'payments',COUNT(*) FROM payments UNION ALL SELECT 'credit_notes',COUNT(*) FROM credit_notes UNION ALL SELECT 'stock_movements',COUNT(*) FROM stock_movements UNION ALL SELECT 'delivery_rejection_returns',COUNT(*) FROM delivery_rejection_returns UNION ALL SELECT 'delivery_events',COUNT(*) FROM delivery_events UNION ALL SELECT 'schema_migrations',COUNT(*) FROM schema_migrations" > "$DIR/business_counts_before.tsv"
# Existing return records (ids and quantities only, no names) — step 6 proves every one is unchanged.
"$CLIENT" --defaults-extra-file="$CNF" -N "$(envval DB_NAME)" -e "SELECT id, returned_qty, disposition, COALESCE(reversed_at,''), COALESCE(stock_movement_id,'') FROM delivery_rejection_returns ORDER BY id" > "$DIR/return_records_before.tsv"
"$DUMP" --defaults-extra-file="$CNF" --no-data --skip-triggers "$(envval DB_NAME)" delivery_rejection_returns vehicle_plans > "$DIR/schema_before_m12.sql"
tar -C "$APP_ROOT" -czf "$DIR/src.tar.gz" src
cp -p "$APP_ROOT/public_html/index.html" "$DIR/index.html.bak_before_p28b"
(cd "$APP_ROOT/public_html" && find . -path ./uploads -prune -o -type f -print0 | sort -z | xargs -0 sha256sum) > "$DIR/public_html_sha256_before.txt"
while read -r sum file; do f="${file#./}"; mkdir -p "$DIR/replaced_files/$(dirname "$f")"; cp -p "$APP_ROOT/$f" "$DIR/replaced_files/$f"; done < "$PKG/backend/BASELINE_FILES.sha256"
(cd "$DIR/replaced_files" && sed 's#  \./#  #' "$PKG/backend/BASELINE_FILES.sha256" | sha256sum -c --quiet) || { echo "backup copy is not the expected baseline" >&2; exit 3; }
(cd "$DIR" && find . -type f ! -name BACKUP_SHA256SUMS -print0 | sort -z | xargs -0 sha256sum) > "$DIR/BACKUP_SHA256SUMS"
echo "$DIR"
