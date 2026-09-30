#!/usr/bin/env bash
# Uploaded-images backup + retention. Complements backup_pod.sh (which covers the database and POD evidence but NOT
# public_html/uploads — product and retailer photos, ~290 MB at 2026-09-21).
#
#   scripts/backup_uploads.sh [APP_ROOT]        # default APP_ROOT=$HOME/domains/sadms.shop
#   KEEP_WEEKS=8 UPLOADS_DIR=... BACKUP_ROOT=... scripts/backup_uploads.sh
#
# Writes ~/backups/uploads_automated/YYYY-MM-DD/uploads_<ts>.tar.gz + manifest (sha256, file count, bytes), chmod 600,
# outside public_html. Verifies (tar -tzf + count match) before reporting success. flock prevents overlap.
# Retention: deletes uploads_automated day-directories older than KEEP_WEEKS weeks (default 8); never touches anything else.
# Reads uploads/, writes only under BACKUP_ROOT. Schedule weekly (hPanel cron), e.g.:  0 3 * * 0  /path/backup_uploads.sh
set -uo pipefail
APP_ROOT="${1:-$HOME/domains/sadms.shop}"
UPLOADS_DIR="${UPLOADS_DIR:-$APP_ROOT/public_html/uploads}"
BACKUP_ROOT="${BACKUP_ROOT:-$HOME/backups/uploads_automated}"
KEEP_WEEKS="${KEEP_WEEKS:-8}"
TS=$(date +%Y%m%d_%H%M%S); DAY=$(date +%Y-%m-%d); OUTDIR="$BACKUP_ROOT/$DAY"
LOCK="$BACKUP_ROOT/.lock"
mkdir -p "$BACKUP_ROOT" && chmod 700 "$BACKUP_ROOT"
exec 9>"$LOCK"; if command -v flock >/dev/null && ! flock -n 9; then echo "another run holds the lock; exiting"; exit 0; fi
fail() { echo "UPLOADS BACKUP FAILED: $*" >&2; rm -f "$OUTDIR/uploads_$TS.tar.gz" "$OUTDIR/manifest_uploads_$TS.txt"; rmdir "$OUTDIR" 2>/dev/null; exit 1; }
sha256() { if command -v sha256sum >/dev/null; then sha256sum "$1" | cut -d' ' -f1; else shasum -a 256 "$1" | cut -d' ' -f1; fi; }
[ -d "$UPLOADS_DIR" ] || fail "uploads dir not found: $UPLOADS_DIR"
mkdir -p "$OUTDIR"; chmod 700 "$OUTDIR"
ARCHIVE="$OUTDIR/uploads_$TS.tar.gz"
src_count=$(find "$UPLOADS_DIR" -type f | wc -l | tr -d ' ')
tar czf "$ARCHIVE" -C "$(dirname "$UPLOADS_DIR")" "$(basename "$UPLOADS_DIR")" || fail "tar failed"
gzip -t "$ARCHIVE" || fail "gzip integrity"
arch_count=$(tar -tzf "$ARCHIVE" | grep -vc '/$'); [ "$arch_count" = "$src_count" ] || fail "file count mismatch (source $src_count, archive $arch_count)"
chmod 600 "$ARCHIVE"
{ echo "# SADMS uploads backup manifest"; echo "timestamp=$TS"; echo "hostname=$(hostname)"; echo "archive=$(basename "$ARCHIVE")";
  echo "archive_sha256=$(sha256 "$ARCHIVE")"; echo "file_count=$src_count"; echo "archive_bytes=$(wc -c < "$ARCHIVE" | tr -d ' ')"; echo "status=SUCCESS"; } > "$OUTDIR/manifest_uploads_$TS.txt"
chmod 600 "$OUTDIR/manifest_uploads_$TS.txt"
echo "OK  $ARCHIVE ($src_count files)"
# retention: only date-named directories directly under BACKUP_ROOT older than KEEP_WEEKS weeks
find "$BACKUP_ROOT" -mindepth 1 -maxdepth 1 -type d -name '20[0-9][0-9]-[0-9][0-9]-[0-9][0-9]' -mtime +$((KEEP_WEEKS * 7)) -print -exec rm -rf {} + | sed 's/^/pruned /'
