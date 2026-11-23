#!/usr/bin/env bash
# usage: run_supp.sh <api-php tree> <log>   — runs the P26 review supplement from a temporary copy against DB port 3324
set -euo pipefail
T="$(mktemp -d)"; cp -R "$1" "$T/api-php"
cp "$(dirname "$0")/test_p26_review_supplement.php" "$T/api-php/"
cp "$1/test_stock_delivery_remediation_router.php" "$T/api-php/test_stock_delivery_remediation_router.php"
sed -i '' "s/putenv('DB_PORT=3306');/putenv('DB_PORT=3324');/" "$T/api-php/test_stock_delivery_remediation_router.php"
cd "$T/api-php" && { echo "# tree: $1"; P26_DB_PORT=3324 php test_p26_review_supplement.php; } > "$2" 2>&1 && rc=0 || rc=$?
pkill -f "php -S 127.0.0.1:8993" || true; rm -rf "$T"; exit $rc
