#!/usr/bin/env bash
# P28c STEP 2 — BACKUP. Writes only into a new mode-700 directory (full DB dump in one consistent read, src/, index.html,
# hash lists, the files P28c replaces). Prints the backup directory; BACKUP_SHA256SUMS is verified before it does.
#   bash tools/2_backup_before_release.sh
set -euo pipefail
. "$(dirname "$0")/_p28c.sh"
DIR="$HOME/sadms_release_backups/pre_p28c_$(date -u +%Y%m%d_%H%M%SZ)"
umask 077; mkdir -p "$DIR"; chmod 700 "$DIR"
CNF="$(dbcnf)"; trap 'rm -f "$CNF"' EXIT
DUMP="$(command -v mariadb-dump || command -v mysqldump)"; CLIENT="$(command -v mariadb || command -v mysql)"
"$DUMP" --defaults-extra-file="$CNF" --single-transaction --routines --triggers --hex-blob "$(envval DB_NAME)" | gzip > "$DIR/db_full.sql.gz"
gzip -t "$DIR/db_full.sql.gz"
"$CLIENT" --defaults-extra-file="$CNF" -N "$(envval DB_NAME)" -e "SELECT 'orders',COUNT(*) FROM orders UNION ALL SELECT 'invoices',COUNT(*) FROM invoices UNION ALL SELECT 'order_items',COUNT(*) FROM order_items UNION ALL SELECT 'payments',COUNT(*) FROM payments UNION ALL SELECT 'credit_notes',COUNT(*) FROM credit_notes UNION ALL SELECT 'stock_movements',COUNT(*) FROM stock_movements UNION ALL SELECT 'delivery_rejection_returns',COUNT(*) FROM delivery_rejection_returns UNION ALL SELECT 'trip_return_expectations',COUNT(*) FROM trip_return_expectations UNION ALL SELECT 'schema_migrations',COUNT(*) FROM schema_migrations" > "$DIR/business_counts_before.tsv"
"$CLIENT" --defaults-extra-file="$CNF" -N "$(envval DB_NAME)" -e "SELECT id, returned_qty, disposition, COALESCE(reversed_at,''), COALESCE(stock_movement_id,'') FROM delivery_rejection_returns ORDER BY id" > "$DIR/return_records_before.tsv"
"$CLIENT" --defaults-extra-file="$CNF" -N "$(envval DB_NAME)" -e "SELECT COALESCE(go_live_at,''), writes_mode, legacy_cancel_exception FROM trip_reconciliation_control WHERE id = 1" > "$DIR/control_row_before.tsv"
"$DUMP" --defaults-extra-file="$CNF" --no-data --skip-dump-date --triggers "$(envval DB_NAME)" | sed 's/ AUTO_INCREMENT=[0-9]*//' > "$DIR/schema_before_m13.sql"
tar -C "$APP_ROOT" -czf "$DIR/src.tar.gz" src
cp -p "$PUB/index.html" "$DIR/index.html.bak_before_p28c"
[ "$(h16 "$DIR/index.html.bak_before_p28c")" = "$OLD_INDEX" ] || { echo "REFUSED: live index.html is not the P28b1 build" >&2; exit 2; }
(cd "$PUB" && find . -path ./uploads -prune -o -type f -print0 | sort -z | xargs -0 sha256sum) > "$DIR/public_html_sha256_before.txt"
while read -r sum file; do f="${file#./}"; mkdir -p "$DIR/replaced_files/$(dirname "$f")"; cp -p "$APP_ROOT/$f" "$DIR/replaced_files/$f"; done < "$PKG/backend/BASELINE_FILES.sha256"
(cd "$DIR/replaced_files" && sed 's#  \./#  #' "$PKG/backend/BASELINE_FILES.sha256" > ../.bl && sha256sum -c --quiet ../.bl && rm -f ../.bl) || { echo "backup copy is not the expected baseline" >&2; exit 3; }
(cd "$DIR" && find . -type f ! -name BACKUP_SHA256SUMS -print0 | sort -z | xargs -0 sha256sum) > "$DIR/BACKUP_SHA256SUMS"
(cd "$DIR" && sha256sum -c --quiet BACKUP_SHA256SUMS) || { echo "backup does not verify" >&2; exit 3; }
echo "$DIR"
