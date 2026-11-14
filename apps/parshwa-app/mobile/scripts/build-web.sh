#!/usr/bin/env bash
# Copies the customer shop (not the admin panel) into www/ for the phone apps,
# and points it at the live website's API.
#   PTC_SITE=https://jspaccounts.online bash scripts/build-web.sh
set -euo pipefail
cd "$(dirname "$0")/.."
SITE="${PTC_SITE:-$(cat site.txt 2>/dev/null || true)}"
SITE="${SITE%/}"
if [[ ! "$SITE" =~ ^https://[a-z0-9.-]+$ ]]; then
  echo "Set the live website first, e.g.  echo https://yourshop.in > site.txt   (must start with https://)" >&2
  exit 1
fi
SRC=../public
rm -rf www && mkdir -p www
cp "$SRC"/index.html "$SRC"/app.js "$SRC"/fx.js "$SRC"/native.js "$SRC"/styles.css \
   "$SRC"/privacy.html "$SRC"/terms.html "$SRC"/delete-account.html "$SRC"/legal.css "$SRC"/legal.js \
   "$SRC"/manifest.webmanifest www/
cp -R "$SRC"/vendor "$SRC"/icons www/
VERSION=$(node -p "require('./package.json').version")
STAMP=$(date +%Y%m%d%H%M%S)
cat > www/app-config.js <<CFG
/* Phone app build $VERSION ($STAMP): the shop's files are inside the app; data and photos come from $SITE. */
window.PTC_APP = { apiBase: "$SITE/api", origin: "$SITE", native: true, version: "$VERSION" };
CFG
# Cache-busting stamps, as on the website.
sed -i.bak "s/__V__/$STAMP/g" www/index.html && rm -f www/index.html.bak
# The website's manifest is not needed inside the app.
sed -i.bak '/rel="manifest"/d' www/index.html && rm -f www/index.html.bak
echo "Built www/ for $SITE (app $VERSION)"
