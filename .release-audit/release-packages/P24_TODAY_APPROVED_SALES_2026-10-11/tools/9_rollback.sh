#!/usr/bin/env bash
# P24 ROLLBACK — restores the pre-release frontend entry point and DashboardController.php from the STEP 2 backup.
#   bash tools/9_rollback.sh <backup-dir-from-step-2>
# Order: frontend index.html first (users get the P22+P23 app, which ignores todayApproved), THEN the backend file —
# never the reverse, or the new card would read ₹0 against the old backend. No database change is involved at all:
# P24 has no migration and writes nothing; the database dump in the backup is NEVER restored for this rollback.
set -euo pipefail
APP_ROOT="${APP_ROOT:-$HOME/domains/sadms.shop}"
BK="${1:?usage: 9_rollback.sh <backup dir>}"
(cd "$BK" && sha256sum -c --quiet BACKUP_SHA256SUMS) || { echo "REFUSED: backup checksum mismatch" >&2; exit 2; }
[ "$(sha256sum "$BK/index.html.bak_before_p24" | cut -c1-16)" = "cd58d40b97eea253" ] || { echo "REFUSED: backup index is not cd58d40b…" >&2; exit 2; }
F="src/Http/Controllers/DashboardController.php"
[ "$(sha256sum "$BK/replaced_files/$F" | cut -c1-16)" = "ab02c1ebbd27c06e" ] || { echo "REFUSED: backup DashboardController is not ab02c1eb…" >&2; exit 2; }
cp -p "$BK/index.html.bak_before_p24" "$APP_ROOT/public_html/index.html.rb.tmp"; mv -f "$APP_ROOT/public_html/index.html.rb.tmp" "$APP_ROOT/public_html/index.html"
echo "index.html -> $(sha256sum "$APP_ROOT/public_html/index.html" | cut -c1-16)… (expected cd58d40b97eea253)"
cp -p "$BK/replaced_files/$F" "$APP_ROOT/$F.rb.tmp"; php -l "$APP_ROOT/$F.rb.tmp" >/dev/null
mv -f "$APP_ROOT/$F.rb.tmp" "$APP_ROOT/$F"
echo "DashboardController.php -> $(sha256sum "$APP_ROOT/$F" | cut -c1-16)… (expected ab02c1ebbd27c06e)"
echo "Rolled back. The 60 new P24 assets stay on disk, unreferenced and harmless. No database change was made or undone."
