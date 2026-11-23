#!/usr/bin/env bash
# P28d STEP 2 — BACKUP. Writes only into a new mode-700 directory (full DB dump in one consistent read, src/, index.html,
# hash lists, the files P28d replaces, the schema before M14, the PLANNED plans list). Prints the backup directory;
# BACKUP_SHA256SUMS is verified before it does.
#   bash tools/2_backup_before_release.sh
set -euo pipefail
. "$(dirname "$0")/_p28d.sh"
DIR="$HOME/sadms_release_backups/pre_p28d_$(date -u +%Y%m%d_%H%M%SZ)"
umask 077; mkdir -p "$DIR"; chmod 700 "$DIR"
CNF="$(dbcnf)"; trap 'rm -f "$CNF"' EXIT
DUMP="$(command -v mariadb-dump || command -v mysqldump)"; CLIENT="$(command -v mariadb || command -v mysql)"; DB="$(envval DB_NAME)"
"$DUMP" --defaults-extra-file="$CNF" --single-transaction --routines --triggers --hex-blob "$DB" | gzip > "$DIR/db_full.sql.gz"
gzip -t "$DIR/db_full.sql.gz"
"$CLIENT" --defaults-extra-file="$CNF" -N "$DB" -e "SELECT 'orders',COUNT(*) FROM orders UNION ALL SELECT 'invoices',COUNT(*) FROM invoices UNION ALL SELECT 'order_items',COUNT(*) FROM order_items UNION ALL SELECT 'payments',COUNT(*) FROM payments UNION ALL SELECT 'credit_notes',COUNT(*) FROM credit_notes UNION ALL SELECT 'stock_movements',COUNT(*) FROM stock_movements UNION ALL SELECT 'delivery_rejection_returns',COUNT(*) FROM delivery_rejection_returns UNION ALL SELECT 'trip_return_expectations',COUNT(*) FROM trip_return_expectations UNION ALL SELECT 'vehicle_plans',COUNT(*) FROM vehicle_plans UNION ALL SELECT 'schema_migrations',COUNT(*) FROM schema_migrations" > "$DIR/business_counts_before.tsv"
"$CLIENT" --defaults-extra-file="$CNF" -N "$DB" -e "SELECT id, status, COALESCE(dispatched_at,''), COALESCE(completed_at,'') FROM vehicle_plans ORDER BY id" > "$DIR/vehicle_plans_before.tsv"
"$CLIENT" --defaults-extra-file="$CNF" -N "$DB" -e "SELECT COALESCE(go_live_at,''), writes_mode, legacy_cancel_exception FROM trip_reconciliation_control WHERE id = 1" > "$DIR/control_row_before.tsv"
"$DUMP" --defaults-extra-file="$CNF" --no-data --skip-dump-date --triggers "$DB" | sed 's/ AUTO_INCREMENT=[0-9]*//' > "$DIR/schema_before_m14.sql"
planned_plans_report > "$DIR/planned_plans_at_backup.txt"
tar -C "$APP_ROOT" -czf "$DIR/src.tar.gz" src
cp -p "$PUB/index.html" "$DIR/index.html.bak_before_p28d"
is_old_index "$(h16 "$DIR/index.html.bak_before_p28d")" || { echo "REFUSED: live index.html is neither the P28c nor the P28c1 build" >&2; exit 2; }
(cd "$PUB" && find . -path ./uploads -prune -o -type f -print0 | sort -z | xargs -0 sha256sum) > "$DIR/public_html_sha256_before.txt"
while read -r sum file; do f="${file#./}"; mkdir -p "$DIR/replaced_files/$(dirname "$f")"; cp -p "$APP_ROOT/$f" "$DIR/replaced_files/$f"; done < "$PKG/backend/BASELINE_FILES.sha256"
(cd "$DIR/replaced_files" && sed 's#  \./#  #' "$PKG/backend/BASELINE_FILES.sha256" > ../.bl && sha256sum -c --quiet ../.bl && rm -f ../.bl) || { echo "backup copy is not the expected baseline" >&2; exit 3; }
(cd "$DIR" && find . -type f ! -name BACKUP_SHA256SUMS -print0 | sort -z | xargs -0 sha256sum) > "$DIR/BACKUP_SHA256SUMS"
(cd "$DIR" && sha256sum -c --quiet BACKUP_SHA256SUMS) || { echo "backup does not verify" >&2; exit 3; }
echo "$DIR"
