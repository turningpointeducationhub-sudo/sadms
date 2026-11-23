#!/usr/bin/env bash
# P22+P23 ROLLBACK — restores the pre-release frontend entry point and routes.php from the STEP 2 backup.
#   bash tools/9_rollback.sh <backup-dir-from-step-2>
# Order: frontend index.html first (users get the previous app), then routes.php (all /assistant/* endpoints gone).
# The new src/Assistant/* files are left in place (nothing references them once routes.php is restored).
# The M11 tables are LEFT IN PLACE (recommended): unused after rollback, no business data. No business table is touched.
set -euo pipefail
APP_ROOT="${APP_ROOT:-$HOME/domains/sadms.shop}"
BK="${1:?usage: 9_rollback.sh <backup dir>}"
(cd "$BK" && sha256sum -c --quiet BACKUP_SHA256SUMS) || { echo "REFUSED: backup checksum mismatch" >&2; exit 2; }
[ "$(sha256sum "$BK/index.html.bak_before_p22p23" | cut -c1-16)" = "67e03b42dd85f440" ] || { echo "REFUSED: backup index is not 67e03b42…" >&2; exit 2; }
cp -p "$BK/index.html.bak_before_p22p23" "$APP_ROOT/public_html/index.html.rb.tmp"; mv -f "$APP_ROOT/public_html/index.html.rb.tmp" "$APP_ROOT/public_html/index.html"
echo "index.html -> $(sha256sum "$APP_ROOT/public_html/index.html" | cut -c1-16)… (expected 67e03b42dd85f440)"
cp -p "$BK/replaced_files/src/routes.php" "$APP_ROOT/src/routes.php.rb.tmp"; php -l "$APP_ROOT/src/routes.php.rb.tmp" >/dev/null
mv -f "$APP_ROOT/src/routes.php.rb.tmp" "$APP_ROOT/src/routes.php"
echo "routes.php -> $(sha256sum "$APP_ROOT/src/routes.php" | cut -c1-16)… (expected 9836e93c91eef6a6)"
echo "Rolled back. M11 tables kept (see migrations/2026_10_07_ask_sadms_assistant.ROLLBACK.sql for counts; DROP is commented out)."
