#!/usr/bin/env bash
# P24 STEP 4 — INSTALL BACKEND (no step 3: this release has no migration).
#   bash tools/4_install_backend.sh
# One file: src/Http/Controllers/DashboardController.php, verified and installed by atomic rename. It ADDS the
# `todayApproved` key and moves today / Monthly Sale / Approved Bills / both MoM bases / the sales trend to IST
# boundaries; the response shape is otherwise unchanged and the live (old) frontend ignores the new key, so the
# backend must go BEFORE the frontend (a new frontend on the old backend would show ₹0 on the executive card).
set -euo pipefail
APP_ROOT="${APP_ROOT:-$HOME/domains/sadms.shop}"
PKG="$(cd "$(dirname "$0")/.." && pwd)"
SRC="$PKG/backend/files"
(cd "$SRC" && sha256sum -c --quiet ../DEPLOY_FILES.sha256) || { echo "REFUSED: package backend checksum mismatch" >&2; exit 2; }
rel="src/Http/Controllers/DashboardController.php"; dst="$APP_ROOT/$rel"
[ "$(sha256sum "$dst" | cut -c1-16)" = "ab02c1ebbd27c06e" ] || { echo "REFUSED: live $rel is not the expected ab02c1eb…" >&2; exit 2; }
cp -p "$SRC/$rel" "$dst.p24.tmp"
[ "$(sha256sum "$dst.p24.tmp" | cut -d' ' -f1)" = "$(sha256sum "$SRC/$rel" | cut -d' ' -f1)" ] || { echo "copy mismatch: $rel" >&2; rm -f "$dst.p24.tmp"; exit 3; }
php -l "$dst.p24.tmp" >/dev/null || { echo "php -l failed: $rel" >&2; rm -f "$dst.p24.tmp"; exit 3; }
mv -f "$dst.p24.tmp" "$dst"; echo "installed $rel $(date -u +%H:%M:%SZ)"
echo "verify:"; (cd "$APP_ROOT" && sed 's#  \./#  #' "$SRC/../DEPLOY_FILES.sha256" | sha256sum -c --quiet) && echo "installed file = package ($(sha256sum "$dst" | cut -c1-16)…)"
