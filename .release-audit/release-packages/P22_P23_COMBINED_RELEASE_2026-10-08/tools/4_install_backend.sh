#!/usr/bin/env bash
# P22+P23 STEP 4 — INSTALL BACKEND (after STEP 3 reported 4 tables / 3 FKs / ledger 30).
#   bash tools/4_install_backend.sh
# Copies ONLY the files listed in backend/DEPLOY_FILES.sha256 (all new except src/routes.php), each verified and
# installed by atomic rename; src/routes.php goes LAST so the new routes appear only once their classes exist.
set -euo pipefail
APP_ROOT="${APP_ROOT:-$HOME/domains/sadms.shop}"
PKG="$(cd "$(dirname "$0")/.." && pwd)"
SRC="$PKG/backend/files"
(cd "$SRC" && sha256sum -c --quiet ../DEPLOY_FILES.sha256) || { echo "REFUSED: package backend checksum mismatch" >&2; exit 2; }
install_one() {
  local rel="$1"; local dst="$APP_ROOT/$rel"
  mkdir -p "$(dirname "$dst")"
  cp -p "$SRC/$rel" "$dst.p22p23.tmp"
  [ "$(sha256sum "$dst.p22p23.tmp" | cut -d' ' -f1)" = "$(sha256sum "$SRC/$rel" | cut -d' ' -f1)" ] || { echo "copy mismatch: $rel" >&2; exit 3; }
  case "$rel" in *.php) php -l "$dst.p22p23.tmp" >/dev/null || { echo "php -l failed: $rel" >&2; rm -f "$dst.p22p23.tmp"; exit 3; } ;; esac
  mv -f "$dst.p22p23.tmp" "$dst"; echo "installed $rel $(date -u +%H:%M:%SZ)"
}
for rel in $(cd "$SRC" && find . -type f ! -path './src/routes.php' | sed 's#^\./##' | sort); do install_one "$rel"; done
install_one "src/routes.php"
echo "verify:"; (cd "$APP_ROOT" && sed 's#  \./#  #' "$SRC/../DEPLOY_FILES.sha256" | sha256sum -c --quiet) && echo "all installed files = package"
