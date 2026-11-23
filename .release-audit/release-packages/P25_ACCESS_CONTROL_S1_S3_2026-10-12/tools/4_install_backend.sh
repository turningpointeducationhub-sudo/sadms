#!/usr/bin/env bash
# P25 STEP 4 — INSTALL BACKEND (no step 3: no migration; no frontend change).
#   bash tools/4_install_backend.sh
# Three files, each verified against its baseline and installed by atomic rename, in dependency order:
#   1. AuthController.php       adds AuthController::retailerPortalOpen() (+ refresh check)
#   2. RetailerController.php   S1 terms guard; S3 session revocation on portal-off / delete
#   3. public_html/index.php    per-request portal check — calls (1), so it must come last
set -euo pipefail
APP_ROOT="${APP_ROOT:-$HOME/domains/sadms.shop}"
PKG="$(cd "$(dirname "$0")/.." && pwd)"
SRC="$PKG/backend/files"
(cd "$SRC" && sha256sum -c --quiet ../DEPLOY_FILES.sha256) || { echo "REFUSED: package backend checksum mismatch" >&2; exit 2; }
for f in src/Http/Controllers/AuthController.php src/Http/Controllers/RetailerController.php public_html/index.php; do
  want="$(grep "  \./$f\$" "$PKG/backend/BASELINE_FILES.sha256" | cut -d' ' -f1)"
  [ "$(sha256sum "$APP_ROOT/$f" | cut -d' ' -f1)" = "$want" ] || { echo "REFUSED: live $f is not the expected baseline" >&2; exit 2; }
done
for f in src/Http/Controllers/AuthController.php src/Http/Controllers/RetailerController.php public_html/index.php; do
  dst="$APP_ROOT/$f"
  cp -p "$SRC/$f" "$dst.p25.tmp"
  [ "$(sha256sum "$dst.p25.tmp" | cut -d' ' -f1)" = "$(sha256sum "$SRC/$f" | cut -d' ' -f1)" ] || { echo "copy mismatch: $f" >&2; rm -f "$dst.p25.tmp"; exit 3; }
  php -l "$dst.p25.tmp" >/dev/null || { echo "php -l failed: $f" >&2; rm -f "$dst.p25.tmp"; exit 3; }
  mv -f "$dst.p25.tmp" "$dst"; echo "installed $f $(date -u +%H:%M:%SZ)"
done
echo "verify:"; (cd "$APP_ROOT" && sed 's#  \./#  #' "$PKG/backend/DEPLOY_FILES.sha256" | sha256sum -c --quiet) && echo "installed files = package"
