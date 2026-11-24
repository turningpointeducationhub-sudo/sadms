#!/usr/bin/env bash
# P28c STEP 4 — INSTALL BACKEND, only after STEP 3 (M13). One new file first, then the five replaced files, routes.php LAST,
# each staged, checksum-verified, syntax-checked and set to mode 644 before its atomic rename.
#   bash tools/4_install_backend.sh
set -euo pipefail
. "$(dirname "$0")/_p28c.sh"
SRC="$PKG/backend/files"
ORDER="$NEW_FILES src/Domain/DeliveryReturnService.php src/Domain/OrderService.php src/Domain/TripStockReconciliationService.php src/Http/Controllers/TripStockReconciliationController.php src/routes.php"
cleanup() { for f in $ORDER; do rm -f "$APP_ROOT/$f.p28c.tmp"; done; }
(cd "$SRC" && sha256sum -c --quiet ../DEPLOY_FILES.sha256) || { echo "REFUSED: package backend checksum mismatch" >&2; exit 2; }
php -- "$APP_ROOT" <<'PHP' || { echo "REFUSED: run tools/3_apply_m13.sh first (M13 not found)" >&2; exit 2; }
<?php
$e = []; foreach (file($argv[1] . '/.env', FILE_IGNORE_NEW_LINES) as $l) { if (preg_match('/^\s*([A-Z0-9_]+)\s*=\s*(.*)$/', $l, $m)) { $e[$m[1]] = trim($m[2], " \t\"'"); } }
$db = new PDO('mysql:host=' . ($e['DB_HOST'] ?? '127.0.0.1') . ';port=' . ($e['DB_PORT'] ?? '3306') . ';dbname=' . $e['DB_NAME'], $e['DB_USER'], $e['DB_PASS'] ?? '');
exit((int) $db->query("SELECT COUNT(*) FROM schema_migrations WHERE filename = '2026_10_19_trip_shortages_losses_signoff.sql'")->fetchColumn() === 1 ? 0 : 1);
PHP
while read -r want file; do f="${file#./}"; [ "$(sha256sum "$APP_ROOT/$f" | cut -d' ' -f1)" = "$want" ] || { echo "REFUSED: live $f is not the expected baseline" >&2; exit 2; }; done < "$PKG/backend/BASELINE_FILES.sha256"
for f in $NEW_FILES; do [ ! -e "$APP_ROOT/$f" ] || { echo "REFUSED: $f already exists" >&2; exit 2; }; done
for f in $ORDER; do
  dst="$APP_ROOT/$f"; cp "$SRC/$f" "$dst.p28c.tmp"; chmod 644 "$dst.p28c.tmp"
  [ "$(sha256sum "$dst.p28c.tmp" | cut -d' ' -f1)" = "$(sha256sum "$SRC/$f" | cut -d' ' -f1)" ] || { echo "copy mismatch: $f" >&2; cleanup; exit 3; }
  php -l "$dst.p28c.tmp" >/dev/null || { echo "php -l failed: $f" >&2; cleanup; exit 3; }
done
for f in $ORDER; do mv -f "$APP_ROOT/$f.p28c.tmp" "$APP_ROOT/$f"; echo "installed $f $(date -u +%H:%M:%SZ)"; done
echo "verify:"; (cd "$APP_ROOT" && sed 's#  \./#  #' "$PKG/backend/DEPLOY_FILES.sha256" > "$HOME/.p28c_df" && sha256sum -c --quiet "$HOME/.p28c_df" && rm -f "$HOME/.p28c_df") && echo "installed files = package (mode 644)"
