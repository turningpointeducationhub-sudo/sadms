#!/usr/bin/env bash
# P28b1 STEP 2 — BACKUP (frontend-only release): live index.html, a hash list of public_html and src/, and a read-only
# snapshot of P28b's database state (to prove later that nothing of it changed). Prints the backup directory.
#   bash tools/2_backup_before_release.sh
set -euo pipefail
. "$(dirname "$0")/_common.sh"
DIR="$HOME/sadms_release_backups/pre_p28b1_$(date -u +%Y%m%d_%H%M%SZ)"
umask 077; mkdir -p "$DIR"; chmod 700 "$DIR"
cp -p "$PUB/index.html" "$DIR/index.html.bak_before_p28b1"
[ "$(h16 "$DIR/index.html.bak_before_p28b1")" = "$OLD_INDEX" ] || { echo "REFUSED: live index.html is not the P28b build" >&2; exit 2; }
( cd "$PUB" && find . -type f | sort | xargs sha256sum ) > "$DIR/public_html_sha256_before.txt"
( cd "$APP_ROOT" && find src -type f | sort | xargs sha256sum ) > "$DIR/src_sha256_before.txt"
db_snapshot > "$DIR/p28b_db_snapshot_before.tsv"
grep -q '^return_records_fp' "$DIR/p28b_db_snapshot_before.tsv" || { echo "REFUSED: database snapshot failed" >&2; exit 2; }
(cd "$DIR" && find . -type f ! -name BACKUP_SHA256SUMS -print0 | sort -z | xargs -0 sha256sum) > "$DIR/BACKUP_SHA256SUMS"
(cd "$DIR" && sha256sum -c --quiet BACKUP_SHA256SUMS) || { echo "REFUSED: backup does not verify" >&2; exit 2; }
echo "$DIR"
