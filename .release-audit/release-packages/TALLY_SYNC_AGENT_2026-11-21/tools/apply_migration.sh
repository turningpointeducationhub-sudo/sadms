#!/usr/bin/env bash
# Apply THIS release's migration, and nothing else. Run ON THE SERVER, from the package folder, AFTER the backup:
#
#   bash tools/apply_migration.sh migrations/1_2026_11_21_tally_sync.sql [APP_ROOT]   (default: ~/domains/sadms.shop)
#
# Refuses any other file, and refuses the file unless its sha256 matches this package's SHA256SUMS. The migration is
# additive and re-runnable (CREATE TABLE IF NOT EXISTS only): running it again changes nothing. Credentials come from
# APP_ROOT/.env through the app's own Config class into a mode-600 temporary option file deleted on exit; never printed.
set -euo pipefail
umask 077

HERE="$(cd "$(dirname "$0")" && pwd)"
PKG="$(cd "$HERE/.." && pwd)"
FILE="${1:-}"
APP_ROOT="${2:-$HOME/domains/sadms.shop}"

[ "$(basename "$FILE")" = "1_2026_11_21_tally_sync.sql" ] || { echo "Refusing: this tool applies only migrations/1_2026_11_21_tally_sync.sql" >&2; exit 2; }
[ -r "$FILE" ] || { echo "Cannot read $FILE" >&2; exit 2; }
WANT="$(grep -E '  \./migrations/1_2026_11_21_tally_sync\.sql$' "$PKG/SHA256SUMS" | cut -d' ' -f1)"
GOT="$(sha256sum "$FILE" | cut -d' ' -f1)"
[ -n "$WANT" ] && [ "$WANT" = "$GOT" ] || { echo "Refusing: $FILE does not match SHA256SUMS (want ${WANT:-none}, got $GOT)" >&2; exit 2; }
[ -r "$APP_ROOT/.env" ] && [ -r "$APP_ROOT/src/autoload.php" ] || { echo "Not an app root: $APP_ROOT" >&2; exit 1; }

OPT="$(mktemp)"
trap 'rm -f "$OPT"' EXIT
chmod 600 "$OPT"
php "$HERE/dbconf.php" "$APP_ROOT" option-file > "$OPT"
DB="$(php "$HERE/dbconf.php" "$APP_ROOT" db-name)"

mysql --defaults-extra-file="$OPT" "$DB" < "$FILE"
FOUND="$(mysql --defaults-extra-file="$OPT" -N -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name IN ('tally_sync_jobs','tally_sync_job_deps','tally_agent_tokens')" "$DB")"
[ "$FOUND" = "3" ] || { echo "Migration ran but only $FOUND of 3 tables exist — stop and investigate" >&2; exit 1; }
echo "Applied $(basename "$FILE") to $DB: 3 of 3 tables present."
echo "Next: the --phase=post deploy check, then record the ledger (checks/DEPLOY_CHECKS.sql section B3)."
