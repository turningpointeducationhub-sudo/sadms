#!/usr/bin/env bash
# Backup before the Tally sync release. Run ON THE SERVER, from the package folder:
#
#   bash tools/backup_before_release.sh [APP_ROOT]        (default APP_ROOT: ~/domains/sadms.shop)
#
# Creates ~/sadms_release_backups/pre_tallysync_<UTC>/ (mode 700) containing:
#   db_<database>_<UTC>.sql.gz     full database dump (--single-transaction), checked with gzip -t and for its completion line
#   src_<UTC>.tar.gz               the whole src/ tree as it is now
#   replaced/                      the 3 files this release replaces + public_html/index.html, with their paths
#   public_html_manifest.sha256    sha256 of every file under public_html (uploads/ excluded)
#   BACKUP_SHA256SUMS              sha256 of everything above
# Database credentials are read from APP_ROOT/.env by the app's own Config class into a mode-600 temporary option file
# that is deleted on exit. Nothing prints a credential. Keep a copy of the dump OFF the server afterwards.
set -euo pipefail
umask 077

HERE="$(cd "$(dirname "$0")" && pwd)"
APP_ROOT="${1:-$HOME/domains/sadms.shop}"
[ -r "$APP_ROOT/.env" ] && [ -r "$APP_ROOT/src/autoload.php" ] || { echo "Not an app root: $APP_ROOT (needs .env and src/)" >&2; exit 1; }

TS="$(date -u +%Y%m%d_%H%M%SZ)"
OUT="${BACKUP_BASE:-$HOME/sadms_release_backups}/pre_tallysync_$TS"
mkdir -p "$(dirname "$OUT")"
mkdir -m 700 "$OUT"

OPT="$(mktemp)"
trap 'rm -f "$OPT"' EXIT
chmod 600 "$OPT"
php "$HERE/dbconf.php" "$APP_ROOT" option-file > "$OPT"
DB="$(php "$HERE/dbconf.php" "$APP_ROOT" db-name)"

echo "Backing up to $OUT"

# 1. Database
DUMP="$OUT/db_${DB}_$TS.sql.gz"
mysqldump --defaults-extra-file="$OPT" --single-transaction --routines --triggers --hex-blob --no-tablespaces "$DB" | gzip -9 > "$DUMP"
gzip -t "$DUMP"
zcat "$DUMP" | tail -n 1 | grep -q 'Dump completed' || { echo "Dump did not complete: $DUMP" >&2; exit 1; }
TABLES="$(zcat "$DUMP" | grep -c '^CREATE TABLE' || true)"
echo "  database dump OK ($TABLES tables, $(du -h "$DUMP" | cut -f1))"

# 2. Code
tar -czf "$OUT/src_$TS.tar.gz" -C "$APP_ROOT" src
echo "  src/ archived ($(tar -tzf "$OUT/src_$TS.tar.gz" | grep -vc '/$') files)"

# 3. The files this release replaces
for f in src/routes.php src/Domain/CaSalesExportService.php src/Http/Controllers/CaSalesExportController.php public_html/index.html; do
  mkdir -p "$OUT/replaced/$(dirname "$f")"
  cp -p "$APP_ROOT/$f" "$OUT/replaced/$f"
done
echo "  replaced files copied: $(find "$OUT/replaced" -type f | wc -l)"

# 4. What public_html holds now (so the frontend upload can be proved additive)
( cd "$APP_ROOT/public_html" && find . -type f -not -path './uploads/*' -print0 | sort -z | xargs -0 sha256sum ) > "$OUT/public_html_manifest.sha256"
echo "  public_html manifest: $(wc -l < "$OUT/public_html_manifest.sha256") files"

# 5. Checksums of the backup itself
( cd "$OUT" && find . -type f ! -name BACKUP_SHA256SUMS -print0 | sort -z | xargs -0 sha256sum > BACKUP_SHA256SUMS && sha256sum -c --quiet BACKUP_SHA256SUMS )
echo "  BACKUP_SHA256SUMS written and verified"
echo "BACKUP COMPLETE: $OUT"
