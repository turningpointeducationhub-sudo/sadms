#!/usr/bin/env bash
# Tally sync release (TALLY_SYNC_AGENT_2026-11-21), README §3 steps 4 and 5: the release's only migration.
#
#   bash tools/apply_migration.sh [--app=<application root>]                  apply migrations/2026_11_21_tally_sync.sql
#   bash tools/apply_migration.sh [--app=<application root>] --record-ledger  afterwards: run the deploy check
#                                                                             (--phase=post) and, only if it passes,
#                                                                             record the migration in schema_migrations
# (default application root: ~/domains/sadms.shop)
#
# - Takes no file name: it applies exactly that file, and only if its sha256 is the one this release was tested with.
# - The migration is additive and re-runnable (three CREATE TABLE IF NOT EXISTS): running it again changes nothing
#   and keeps every row.
# - The database settings come from <app>/.env, read by the application's own Config class, and reach mysql in a
#   mode-600 file that is deleted on exit. The password is never printed and never put on a command line.
set -euo pipefail
umask 077

HERE="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd)"
MIGRATION="2026_11_21_tally_sync.sql"
FILE="$HERE/migrations/$MIGRATION"
WANT_SHA256="11686aa028d7096297d8f6a4dd30576ea1955715e834892eca2fe1bd86321d81"
TABLES="'tally_sync_jobs', 'tally_sync_job_deps', 'tally_agent_tokens'"

APP="${HOME}/domains/sadms.shop"
RECORD=0
for arg in "$@"; do
  case "$arg" in
    --app=*) APP="${arg#--app=}" ;;
    --record-ledger) RECORD=1 ;;
    *) echo "usage: bash tools/apply_migration.sh [--app=<application root>] [--record-ledger]" >&2; exit 2 ;;
  esac
done
APP="${APP%/}"

CREDS=""
cleanup() { if [ -n "$CREDS" ]; then rm -f -- "$CREDS"; fi; }
trap cleanup EXIT
fail() { echo "FAILED: $1" >&2; exit 1; }
utc() { date -u '+%Y-%m-%d %H:%M:%S'; }

[ -f "$APP/.env" ] && [ -f "$APP/src/autoload.php" ] || fail "--app must be the folder that holds src/ and .env (got $APP)"
[ -f "$FILE" ] || fail "$FILE not found"
HAVE_SHA256="$(sha256sum "$FILE" | cut -d' ' -f1)"
[ "$HAVE_SHA256" = "$WANT_SHA256" ] || fail "$FILE has sha256 $HAVE_SHA256, not this release's $WANT_SHA256"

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
sql() { mysql --defaults-extra-file="$CREDS" -N -B "$DB_NAME" "$@"; }

if [ "$RECORD" -eq 1 ]; then
  php "$HERE/tools/tally_sync_deploy_check.php" --app="$APP" --phase=post \
    || fail "the deploy check reports FAIL: the ledger was NOT written. Fix the FAIL lines first."
  [ "$(sql -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'schema_migrations'")" = 1 ] \
    || fail "schema_migrations does not exist in $DB_NAME"
  sql -e "INSERT IGNORE INTO schema_migrations (filename, applied_at, verified_at, verified_via, notes)
          VALUES ('$MIGRATION', UTC_TIMESTAMP(3), UTC_TIMESTAMP(3), 'tally_sync_deploy_check.php --phase=post',
                  'TALLY_SYNC_AGENT_2026-11-21 release; sha256 $WANT_SHA256')"
  echo "ledger: $(sql -e "SELECT CONCAT(filename, ' recorded, applied_at ', applied_at, ' UTC') FROM schema_migrations WHERE filename = '$MIGRATION'")"
  exit 0
fi

BEFORE="$(sql -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name IN ($TABLES)")"
echo "database $DB_NAME: $BEFORE of the 3 Tally sync tables exist before applying"
echo "applying $MIGRATION (sha256 $WANT_SHA256) at $(utc) UTC"
sql < "$FILE" || fail "mysql reported an error while applying $MIGRATION"
echo "applied at $(utc) UTC"
sql -e "SELECT table_name, engine, table_collation, table_rows FROM information_schema.tables
        WHERE table_schema = DATABASE() AND table_name IN ($TABLES) ORDER BY table_name" | sed 's/^/  /'
AFTER="$(sql -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name IN ($TABLES)")"
[ "$AFTER" = 3 ] || fail "only $AFTER of the 3 tables exist after applying"
echo "OK: 3 of 3 tables present. Next: php tools/tally_sync_deploy_check.php --app=$APP --phase=post"
