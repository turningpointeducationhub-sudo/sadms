#!/usr/bin/env bash
# P36 STEP 2 — BACKUP (verified). Writes only into a new mode-700 directory: full DB dump (one consistent read; P36 never
# writes to the database, the dump is insurance), business counts, the saved CA export batch list (id, number, profile
# version, stored and actual sha256 — steps 3/5 prove every saved file is unchanged), src/, index.html (P35), the three P33
# files P36 replaces, the public_html hash list. Prints the backup directory only after BACKUP_SHA256SUMS verifies.
#   BK=$(bash tools/2_backup_before_release.sh)
set -euo pipefail
. "$(dirname "$0")/_p36.sh"
DIR="$HOME/sadms_release_backups/pre_p36_$(date -u +%Y%m%d_%H%M%SZ)"
umask 077; mkdir -p "$DIR"; chmod 700 "$DIR"
CNF="$(dbcnf)"; trap 'rm -f "$CNF"' EXIT
DUMP="$(command -v mariadb-dump || command -v mysqldump)"; CLIENT="$(command -v mariadb || command -v mysql)"; DB="$(envval DB_NAME)"
"$DUMP" --defaults-extra-file="$CNF" --single-transaction --routines --triggers --hex-blob "$DB" | gzip > "$DIR/db_full.sql.gz"
gzip -t "$DIR/db_full.sql.gz"
"$CLIENT" --defaults-extra-file="$CNF" -N "$DB" -e "$COUNTS_SQL" > "$DIR/business_counts_before.tsv"
php "$PKG/tools/p36_check.php" "$APP_ROOT" batches > "$DIR/ca_export_batches_before.tsv"
awk -F'\t' '$5 != $6 { bad = 1 } END { exit bad }' "$DIR/ca_export_batches_before.tsv" || { echo "REFUSED: a saved CA export file does not match its stored sha256 (before any change)" >&2; exit 3; }
tar -C "$APP_ROOT" -czf "$DIR/src.tar.gz" src
cp -p "$PUB/index.html" "$DIR/index.html.bak_before_p36"
[ "$(h16 "$DIR/index.html.bak_before_p36")" = "$OLD_INDEX" ] || { echo "REFUSED: live index.html is not the P35 build $OLD_INDEX…" >&2; exit 2; }
(cd "$PUB" && find . -path ./uploads -prune -o -type f -print0 | sort -z | xargs -0 sha256sum) > "$DIR/public_html_sha256_before.txt"
while read -r sum file; do f="${file#./}"; mkdir -p "$DIR/replaced_files/$(dirname "$f")"; cp -p "$APP_ROOT/$f" "$DIR/replaced_files/$f"; done < "$PKG/backend/BASELINE_FILES.sha256"
(cd "$DIR/replaced_files" && sed 's#  \./#  #' "$PKG/backend/BASELINE_FILES.sha256" > ../.bl && sha256sum -c --quiet ../.bl && rm -f ../.bl) || { echo "backup copy is not the expected P33 baseline" >&2; exit 3; }
(cd "$DIR" && find . -type f ! -name BACKUP_SHA256SUMS -print0 | sort -z | xargs -0 sha256sum) > "$DIR/BACKUP_SHA256SUMS"
(cd "$DIR" && sha256sum -c --quiet BACKUP_SHA256SUMS) || { echo "backup does not verify" >&2; exit 3; }
echo "$DIR"
