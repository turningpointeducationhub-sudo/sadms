#!/usr/bin/env bash
# Builds build/sadms-sales-agent.zip: the app with production dependencies, without tests,
# secrets or runtime data. Upload and unzip it on the server (see README "Deploy").
set -euo pipefail
cd "$(dirname "$0")/.."

out=build/sadms-sales-agent
rm -rf build
mkdir -p "$out"
tar --exclude=./build --exclude=./tests --exclude=./vendor --exclude=./storage --exclude=./.env -cf - . | tar -xf - -C "$out"
mkdir -p "$out/storage"
printf 'Require all denied\n' > "$out/storage/.htaccess"
composer install --no-dev --optimize-autoloader --no-interaction --quiet --working-dir="$out"
(cd build && zip -qr sadms-sales-agent.zip sadms-sales-agent -x '*/.git/*')
echo "Built build/sadms-sales-agent.zip"
