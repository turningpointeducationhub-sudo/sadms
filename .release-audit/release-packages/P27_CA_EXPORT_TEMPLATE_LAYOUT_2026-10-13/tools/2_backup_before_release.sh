#!/usr/bin/env bash
# P27 STEP 2 — BACKUP (same shape as P26). Writes ONLY into a new mode-700 directory; changes nothing in the app or
# the database (mariadb-dump --single-transaction = one consistent read).
#   bash tools/2_backup_before_release.sh      -> prints the backup directory on success
# Also records a fingerprint of every saved CA export batch (ids, versions, checksums of the stored files — no
# names, no file contents) so step 6 can prove no existing batch changed.
set -euo pipefail
APP_ROOT="${APP_ROOT:-$HOME/domains/sadms.shop}"
PKG="$(cd "$(dirname "$0")/.." && pwd)"
STAMP="$(date -u +%Y%m%d_%H%M%SZ)"
DIR="$HOME/sadms_release_backups/pre_p27_$STAMP"
umask 077; mkdir -p "$DIR"; chmod 700 "$DIR"
envval() { grep -E "^$1=" "$APP_ROOT/.env" | tail -1 | cut -d= -f2- | sed -e 's/^[[:space:]]*//' -e 's/[[:space:]]*$//' -e "s/^[\"']//" -e "s/[\"']\$//"; }
CNF="$(mktemp)"; trap 'rm -f "$CNF"' EXIT
{ echo "[client]"; echo "host=$(envval DB_HOST)"; p="$(envval DB_PORT)"; [ -n "$p" ] && echo "port=$p"; echo "user=$(envval DB_USER)"; echo "password=$(envval DB_PASS)"; [ "${SIM_SKIP_SSL:-0}" = 1 ] && echo "skip-ssl"; } > "$CNF"   # SIM_SKIP_SSL: local rehearsal only
DUMP="$(command -v mariadb-dump || command -v mysqldump)"; CLIENT="$(command -v mariadb || command -v mysql)"
"$DUMP" --defaults-extra-file="$CNF" --single-transaction --routines --triggers --hex-blob "$(envval DB_NAME)" | gzip > "$DIR/db_full.sql.gz"
gzip -t "$DIR/db_full.sql.gz"
"$CLIENT" --defaults-extra-file="$CNF" -N "$(envval DB_NAME)" -e "SELECT 'orders',COUNT(*) FROM orders UNION ALL SELECT 'invoices',COUNT(*) FROM invoices UNION ALL SELECT 'order_items',COUNT(*) FROM order_items UNION ALL SELECT 'payments',COUNT(*) FROM payments UNION ALL SELECT 'credit_notes',COUNT(*) FROM credit_notes UNION ALL SELECT 'ca_export_batches',COUNT(*) FROM ca_export_batches UNION ALL SELECT 'ca_export_batch_invoices',COUNT(*) FROM ca_export_batch_invoices UNION ALL SELECT 'schema_migrations',COUNT(*) FROM schema_migrations" > "$DIR/business_counts_before.tsv"
"$CLIENT" --defaults-extra-file="$CNF" -N "$(envval DB_NAME)" -e "SELECT id, batch_number, profile_version, file_sha256, SHA2(file_content,256), file_bytes, invoice_count, line_count, total_invoice_value, total_taxable_value FROM ca_export_batches ORDER BY id" > "$DIR/ca_batches_before.tsv"
tar -C "$APP_ROOT" -czf "$DIR/src.tar.gz" src
cp -p "$APP_ROOT/public_html/index.html" "$DIR/index.html.bak_before_p27"
(cd "$APP_ROOT/public_html" && find . -path ./uploads -prune -o -type f -print0 | sort -z | xargs -0 sha256sum) > "$DIR/public_html_sha256_before.txt"
while read -r sum file; do f="${file#./}"; mkdir -p "$DIR/replaced_files/$(dirname "$f")"; cp -p "$APP_ROOT/$f" "$DIR/replaced_files/$f"; done < "$PKG/backend/BASELINE_FILES.sha256"
(cd "$DIR/replaced_files" && sed 's#  \./#  #' "$PKG/backend/BASELINE_FILES.sha256" | sha256sum -c --quiet) || { echo "backup copy is not the expected baseline" >&2; exit 3; }
(cd "$DIR" && find . -type f ! -name BACKUP_SHA256SUMS -print0 | sort -z | xargs -0 sha256sum) > "$DIR/BACKUP_SHA256SUMS"
echo "$DIR"
