#!/usr/bin/env bash
# usage: run_p25_review_supplement.sh <api-php tree> <log> — runs the P25 review supplement from a temporary copy (DB port 3324)
set -euo pipefail
T="$(mktemp -d)"; cp -R "$1" "$T/api-php"
cp "$(dirname "$0")/test_p25_review_supplement.php" "$T/api-php/"
cp "$(dirname "$0")/test_retailer_terms_and_portal_access_router.php" "$T/api-php/" 2>/dev/null || cp "$1/test_retailer_terms_and_portal_access_router.php" "$T/api-php/" 2>/dev/null || true
sed -i '' "s/putenv('DB_PORT=3306');/putenv('DB_PORT=3324');/" "$T/api-php/test_p25_review_supplement.php" "$T/api-php/test_retailer_terms_and_portal_access_router.php"
cd "$T/api-php" && { echo "# tree: $1"; php test_p25_review_supplement.php; } > "$2" 2>&1 && rc=0 || rc=$?
pkill -f "php -S 127.0.0.1:8994" || true; rm -rf "$T"; exit $rc
