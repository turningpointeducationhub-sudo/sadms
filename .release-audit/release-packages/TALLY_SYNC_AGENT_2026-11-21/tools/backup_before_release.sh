#!/usr/bin/env bash
# Tally sync release (TALLY_SYNC_AGENT_2026-11-21), README §3 step 3: backup before anything changes.
#
#   bash tools/backup_before_release.sh [--app=<application root>]        (default: ~/domains/sadms.shop)
#
# Creates ~/sadms_release_backups/pre_tallysync_<UTC>/ (mode 700) containing:
#   db_<database>_<UTC>.sql.gz  full database dump (mysqldump --single-transaction --routines --triggers --hex-blob),
#                               checked with gzip -t and for mysqldump's "Dump completed" last line
#   src.tar.gz                  the whole src/ folder
#   files/                      the 3 backend files this release replaces, and public_html/index.html
#   public_html.sha256          checksum of every file under public_html/, to prove afterwards what the release added
#   BACKUP_SHA256SUMS           checksums of all of the above, verified before the script reports success
#
# Reads only: nothing in the application or the database is changed. The database settings come from <app>/.env,
# read by the application's own Config class, and reach mysqldump in a mode-600 file that is deleted on exit. The
# password is never printed and never put on a command line.
set -euo pipefail
umask 077

APP="${HOME}/domains/sadms.shop"
for arg in "$@"; do
  case "$arg" in
    --app=*) APP="${arg#--app=}" ;;
    *) echo "usage: bash tools/backup_before_release.sh [--app=<application root>]" >&2; exit 2 ;;
  esac
done
APP="${APP%/}"

# The files this release replaces (paths relative to the application root).
REPLACED=(src/routes.php src/Domain/CaSalesExportService.php src/Http/Controllers/CaSalesExportController.php public_html/index.html)

log() { printf '[%s] %s\n' "$(date -u +%H:%M:%SZ)" "$1"; }
CREDS=""
OUT=""
cleanup() { if [ -n "$CREDS" ]; then rm -f -- "$CREDS"; fi; }
trap cleanup EXIT
fail() {
  echo "FAILED: $1" >&2
  if [ -n "$OUT" ]; then echo "The incomplete backup in $OUT must not be used; delete it once you have read this." >&2; fi
  exit 1
}

for need in .env src/autoload.php "${REPLACED[@]}"; do
  [ -f "$APP/$need" ] || fail "$APP/$need not found. --app must be the folder that holds src/, public_html/ and .env"
done
command -v mysqldump >/dev/null || fail "mysqldump not found"

STAMP="$(date -u +%Y%m%d_%H%M%SZ)"
mkdir -p -- "${HOME}/sadms_release_backups"
OUT="${HOME}/sadms_release_backups/pre_tallysync_${STAMP}"
mkdir -m 700 -- "$OUT" || fail "could not create $OUT"
log "Backup folder: $OUT"

# Client settings for mysqldump, written by PHP straight into a private temporary file.
CREDS="$(mktemp "${HOME}/.sadms_release_client.XXXXXX")"
DB_NAME="$(php -r '
  require $argv[1] . "/src/autoload.php";
  App\Core\Config::load($argv[1] . "/.env");
  $get = static fn (string $k): string => (string) App\Core\Config::get($k, "");
  foreach (["DB_HOST", "DB_NAME", "DB_USER"] as $k) {
      if ($get($k) === "") { fwrite(STDERR, "$k is empty in .env\n"); exit(1); }
  }
  $q = static fn (string $v): string => "\"" . addcslashes($v, "\\\"") . "\"";
  $ini = "[client]\nhost=" . $q($get("DB_HOST")) . "\n" . ($get("DB_PORT") !== "" ? "port=" . (int) $get("DB_PORT") . "\n" : "")
       . "user=" . $q($get("DB_USER")) . "\npassword=" . $q($get("DB_PASS")) . "\n";
  if (file_put_contents($argv[2], $ini) === false) { exit(1); }
  echo $get("DB_NAME");
' "$APP" "$CREDS")" || fail "could not read the database settings from $APP/.env"

# A. Full database dump.
DUMP="$OUT/db_${DB_NAME}_${STAMP}.sql.gz"
log "Dumping database $DB_NAME ..."
mysqldump --defaults-extra-file="$CREDS" --single-transaction --quick --routines --triggers --hex-blob "$DB_NAME" \
  | gzip -9 > "$DUMP" || fail "mysqldump (or gzip) failed"
gzip -t "$DUMP" || fail "the dump fails gzip -t"
gzip -dc "$DUMP" | tail -n 1 | grep -q '^-- Dump completed' || fail "the dump does not end with mysqldump's 'Dump completed' line"
TABLES_IN_DB="$(mysql --defaults-extra-file="$CREDS" -N -B "$DB_NAME" \
  -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE'")" \
  || fail "could not count the tables"
TABLES_IN_DUMP="$(gzip -dc "$DUMP" | grep -c '^CREATE TABLE' || true)"
log "Dump OK: $(du -h "$DUMP" | cut -f1), $TABLES_IN_DUMP CREATE TABLE statements; the database has $TABLES_IN_DB tables"

# B. src/ and the files this release replaces.
tar -czf "$OUT/src.tar.gz" -C "$APP" src || fail "tar of src/ failed"
tar -tzf "$OUT/src.tar.gz" > /dev/null || fail "src.tar.gz cannot be read back"
for f in "${REPLACED[@]}"; do
  mkdir -p -- "$OUT/files/$(dirname -- "$f")"
  cp -p -- "$APP/$f" "$OUT/files/$f" || fail "copy of $f failed"
done
log "src.tar.gz and the ${#REPLACED[@]} files to be replaced copied"

# C. Checksums of everything under public_html/.
(cd "$APP/public_html" && find . -type f -print0 | LC_ALL=C sort -z | xargs -0 -r sha256sum) > "$OUT/public_html.sha256" \
  || fail "public_html checksums failed"
log "public_html.sha256: $(wc -l < "$OUT/public_html.sha256") files"

# D. Checksums of the backup itself, verified.
(cd "$OUT" && find . -type f ! -name BACKUP_SHA256SUMS -print0 | LC_ALL=C sort -z | xargs -0 sha256sum) > "$OUT/BACKUP_SHA256SUMS"
(cd "$OUT" && sha256sum -c --quiet BACKUP_SHA256SUMS) || fail "BACKUP_SHA256SUMS does not verify"
chmod -R go-rwx -- "$OUT"

echo
echo "BACKUP OK: $OUT"
echo "  dump sha256: $(sha256sum "$DUMP" | cut -d' ' -f1)"
echo "Record this path in the deployment log. The dump holds real business data: keep it private."
