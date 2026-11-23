#!/usr/bin/env bash
# P24 STEP 2 — BACKUP (same shape as the P22+P23 backup). Writes ONLY into a new mode-700 directory;
# changes nothing in the app or the database (mariadb-dump --single-transaction = one consistent read).
#   bash tools/2_backup_before_release.sh      -> prints the backup directory on success
set -euo pipefail
APP_ROOT="${APP_ROOT:-$HOME/domains/sadms.shop}"
STAMP="$(date -u +%Y%m%d_%H%M%SZ)"
DIR="$HOME/sadms_release_backups/pre_p24_$STAMP"
umask 077; mkdir -p "$DIR"; chmod 700 "$DIR"
envval() { grep -E "^$1=" "$APP_ROOT/.env" | tail -1 | cut -d= -f2- | sed -e 's/^[[:space:]]*//' -e 's/[[:space:]]*$//' -e "s/^[\"']//" -e "s/[\"']\$//"; }
CNF="$(mktemp)"; trap 'rm -f "$CNF"' EXIT
{ echo "[client]"; echo "host=$(envval DB_HOST)"; p="$(envval DB_PORT)"; [ -n "$p" ] && echo "port=$p"; echo "user=$(envval DB_USER)"; echo "password=$(envval DB_PASS)"; [ "${SIM_SKIP_SSL:-0}" = 1 ] && echo "skip-ssl"; } > "$CNF"   # SIM_SKIP_SSL: local rehearsal only, never set on the server
DUMP="$(command -v mariadb-dump || command -v mysqldump)"; CLIENT="$(command -v mariadb || command -v mysql)"
"$DUMP" --defaults-extra-file="$CNF" --single-transaction --routines --triggers --hex-blob "$(envval DB_NAME)" | gzip > "$DIR/db_full.sql.gz"
gzip -t "$DIR/db_full.sql.gz"
# Row counts of business tables (compared after deployment: they may only grow through normal use, never drop).
"$CLIENT" --defaults-extra-file="$CNF" -N "$(envval DB_NAME)" -e "SELECT 'orders',COUNT(*) FROM orders UNION ALL SELECT 'order_items',COUNT(*) FROM order_items UNION ALL SELECT 'payments',COUNT(*) FROM payments UNION ALL SELECT 'invoices',COUNT(*) FROM invoices UNION ALL SELECT 'delivery_collections',COUNT(*) FROM delivery_collections UNION ALL SELECT 'delivery_events',COUNT(*) FROM delivery_events UNION ALL SELECT 'credit_notes',COUNT(*) FROM credit_notes UNION ALL SELECT 'refunds',COUNT(*) FROM refunds UNION ALL SELECT 'retailers',COUNT(*) FROM retailers UNION ALL SELECT 'users',COUNT(*) FROM users UNION ALL SELECT 'schema_migrations',COUNT(*) FROM schema_migrations" > "$DIR/business_counts_before.tsv"
tar -C "$APP_ROOT" -czf "$DIR/src.tar.gz" src
mkdir -p "$DIR/replaced_files/src/Http/Controllers"
cp -p "$APP_ROOT/src/Http/Controllers/DashboardController.php" "$DIR/replaced_files/src/Http/Controllers/DashboardController.php"
cp -p "$APP_ROOT/public_html/index.html" "$DIR/index.html.bak_before_p24"
(cd "$APP_ROOT/public_html" && find . -path ./uploads -prune -o -type f -print0 | sort -z | xargs -0 sha256sum) > "$DIR/public_html_sha256_before.txt"
(cd "$DIR" && find . -type f ! -name BACKUP_SHA256SUMS -print0 | sort -z | xargs -0 sha256sum) > "$DIR/BACKUP_SHA256SUMS"
echo "$DIR"
