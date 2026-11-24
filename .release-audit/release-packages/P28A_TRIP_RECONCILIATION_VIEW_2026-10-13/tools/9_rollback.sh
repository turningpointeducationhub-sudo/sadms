#!/usr/bin/env bash
# P28a ROLLBACK — frontend entry point first, then routes.php (so no route points at the new controller), then the
# three other replaced files, then the two new files are moved into the backup directory (never deleted).
#   bash tools/9_rollback.sh <backup-dir-from-step-2>
# No database change is involved: P28a has no migration and its new endpoints only read. Return records made while
# P28a was live stay as recorded (they are ordinary rows the P27 code reads the same way). The new assets stay on
# disk, unreferenced and harmless.
set -euo pipefail
APP_ROOT="${APP_ROOT:-$HOME/domains/sadms.shop}"
PKG="$(cd "$(dirname "$0")/.." && pwd)"
BK="${1:?usage: 9_rollback.sh <backup dir>}"
# Only from the P28a state itself. After a later release (P28b) the live files are no longer P28a's and M12 exists:
# copying the P27 files back would remove that release's protections. Use the latest package's tools instead.
T1="$(mktemp)"; T2="$(mktemp)"
( cd "$APP_ROOT" && find src -type f -name '*.php' | sort | xargs sha256sum ) | sed 's#  \./#  #' | sort -k2 > "$T1"
sed 's#  \./#  #' "$PKG/backend/EXPECTED_SRC_AFTER_P28A.sha256" | sort -k2 > "$T2"
if ! cmp -s "$T1" "$T2"; then rm -f "$T1" "$T2"; echo "REFUSED: live src/ is not the P28a state (a later release is installed) — use the latest package's tools" >&2; exit 2; fi
rm -f "$T1" "$T2"
php -- "$APP_ROOT" <<'PHP' || { echo "REFUSED: migration M12 (P28b) is present — use the P28b package's tools (its RECOVERY.md)" >&2; exit 2; }
<?php
$e = [];
foreach (file($argv[1] . '/.env', FILE_IGNORE_NEW_LINES) as $l) { if (preg_match('/^\s*([A-Z0-9_]+)\s*=\s*(.*)$/', $l, $m)) { $e[$m[1]] = trim($m[2], " \t\"'"); } }
$db = new PDO('mysql:host=' . ($e['DB_HOST'] ?? '127.0.0.1') . ';port=' . ($e['DB_PORT'] ?? '3306') . ';dbname=' . $e['DB_NAME'], $e['DB_USER'], $e['DB_PASS'] ?? '');
exit((int) $db->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'trip_return_expectations'")->fetchColumn() === 0 ? 0 : 1);
PHP
(cd "$BK" && sha256sum -c --quiet BACKUP_SHA256SUMS) || { echo "REFUSED: backup checksum mismatch" >&2; exit 2; }
[ "$(sha256sum "$BK/index.html.bak_before_p28a" | cut -c1-16)" = "0d0b13e447054eed" ] || { echo "REFUSED: backup index is not 0d0b13e4…" >&2; exit 2; }
(cd "$BK/replaced_files" && sed 's#  \./#  #' "$PKG/backend/BASELINE_FILES.sha256" | sha256sum -c --quiet) || { echo "REFUSED: backup files are not the P27 baseline" >&2; exit 2; }
cp -p "$BK/index.html.bak_before_p28a" "$APP_ROOT/public_html/index.html.rb.tmp"; mv -f "$APP_ROOT/public_html/index.html.rb.tmp" "$APP_ROOT/public_html/index.html"
echo "index.html -> $(sha256sum "$APP_ROOT/public_html/index.html" | cut -c1-16)… (expected 0d0b13e447054eed)"
ORDER="src/routes.php src/Domain/VehiclePlanService.php src/Domain/DeliveryReturnService.php src/Domain/DeliveryReconciliationService.php"
for f in $ORDER; do cp -p "$BK/replaced_files/$f" "$APP_ROOT/$f.rb.tmp"; php -l "$APP_ROOT/$f.rb.tmp" >/dev/null; done
for f in $ORDER; do mv -f "$APP_ROOT/$f.rb.tmp" "$APP_ROOT/$f"; echo "restored $f -> $(sha256sum "$APP_ROOT/$f" | cut -c1-16)…"; done
mkdir -p "$BK/removed_new_files"
while read -r _ file; do
  f="${file#./}"
  if [ -e "$APP_ROOT/$f" ]; then mkdir -p "$BK/removed_new_files/$(dirname "$f")"; mv -f "$APP_ROOT/$f" "$BK/removed_new_files/$f"; echo "moved new file $f into the backup"; fi
done < "$PKG/backend/NEW_FILES.sha256"
(cd "$APP_ROOT" && sed 's#  \./#  #' "$PKG/backend/BASELINE_FILES.sha256" | sha256sum -c --quiet) && echo "Rolled back to the P27 files. No database change was made or undone."
