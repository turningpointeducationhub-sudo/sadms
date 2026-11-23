#!/usr/bin/env bash
# LOCAL ONLY: runs test_shop_order_report.php from a temporary copy of the P29 tree (vendor dereferenced).
#   run_p29_suite.sh            -> host PHP, DB port 3325 (container sadms-p28b-db)
#   run_p29_suite.sh php82      -> PHP 8.2 container sharing sadms-p28b-db's network (DB port 3306 inside)
# Uses only DB sadms_p29_shop_report_test and HTTP port 9131. Never run while another suite uses the same container.
set -u
HERE="$(cd "$(dirname "$0")/.." && pwd)"
TMP="$(mktemp -d)"; rsync -aL --exclude storage "$HERE/tree/apps/api-php/" "$TMP/api-php/"
EVID="$HERE/evidence/xlsx"; mkdir -p "$EVID"
if [ "${1:-}" = "php82" ]; then
  docker run --rm --network container:sadms-p28b-db -v "$TMP/api-php:/app" -v "$EVID:/evid" -w /app \
    -e P29_DB_PORT=3306 -e P29_EVIDENCE_DIR=/evid sadms-php82-pdf:p22final \
    sh -c 'php -v | head -1; php test_shop_order_report.php'
else
  (cd "$TMP/api-php" && P29_DB_PORT=3325 P29_EVIDENCE_DIR="$EVID" perl -e 'alarm 300; exec @ARGV' php test_shop_order_report.php)
fi
rc=$?
rm -rf "${TMP:?}"
exit $rc
