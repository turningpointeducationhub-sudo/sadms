#!/usr/bin/env bash
# LOCAL ONLY: runs test_trip_p28d.php from a temporary copy of the P28d tree against the local test container
# (port 3325, database sadms_p28d_trip_test = M12 + M13 + M14 structure). One suite at a time; never in parallel.
set -u
SRC="$(cd "$(dirname "$0")/../tree/apps/api-php" && pwd)"
TREE="$(mktemp -d)/api-php"; rsync -a --exclude storage "$SRC/" "$TREE/"
sed -i '' "s/putenv('DB_PORT=3306')/putenv('DB_PORT=${PORT:-3325}')/" "$TREE/test_trip_p28d.php" "$TREE/test_trip_p28d_router.php" "$TREE/test_trip_p28d_oldcode_router.php"
cd "$TREE" && perl -e 'alarm 600; exec @ARGV' php test_trip_p28d.php; rc=$?
pkill -f 'php -S 127.0.0.1:8986' >/dev/null 2>&1 || true
exit $rc
