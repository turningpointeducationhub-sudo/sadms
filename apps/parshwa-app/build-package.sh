#!/usr/bin/env bash
# Builds the zip to upload to shared hosting:
#   bash build-package.sh            -> dist/parshwa-upload-YYYYMMDD.zip
# Inside the zip:
#   public_html/      upload the CONTENTS into your domain's public_html folder
#   parshwa-server/   upload this folder NEXT TO public_html (not inside it)
#   INSTALL.txt       the steps
set -euo pipefail
cd "$(dirname "$0")"
stage="$(mktemp -d)"
trap 'rm -rf "$stage"' EXIT
pkg="$stage/parshwa-upload"
mkdir -p "$pkg/public_html" "$pkg/parshwa-server"

# website: everything in public/ except uploaded photos
(cd public && tar cf - --exclude='./uploads' .) | (cd "$pkg/public_html" && tar xf -)
# server code: no local settings, data, tests or dev tools
(cd server && tar cf - --exclude='./config.php' --exclude='./config.test.php' --exclude='./data' \
  --exclude='./tests' --exclude='./dev-router.php' .) | (cd "$pkg/parshwa-server" && tar xf -)
cp INSTALL.txt "$pkg/INSTALL.txt"

# Stamp a new version on CSS/JS links so browsers and caches load the new files after an update.
version="$(date +%Y%m%d%H%M%S)"
sed -i.bak "s/__V__/$version/g" "$pkg/public_html/index.html" "$pkg/public_html/admin/index.html"
rm -f "$pkg/public_html/index.html.bak" "$pkg/public_html/admin/index.html.bak"

mkdir -p dist
out="dist/parshwa-upload-$(date +%Y%m%d).zip"
rm -f "$out"
(cd "$stage" && zip -qr - parshwa-upload) > "$out"
echo "Built $out"
