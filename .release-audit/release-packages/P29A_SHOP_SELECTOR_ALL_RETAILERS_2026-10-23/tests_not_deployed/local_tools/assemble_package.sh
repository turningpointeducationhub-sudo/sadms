#!/usr/bin/env bash
# Assembles release-packages/P29A_SHOP_SELECTOR_ALL_RETAILERS_2026-10-23 (LOCAL ONLY) on top of the DEPLOYED P28d + P29
# (src/ 104 files: routes.php 05dd55a2…, ShopOrderReportService 99783de9…, ShopOrderReportController 7b55a36f…; index.html
# 97b00049…). Refuses to overwrite a deployed package, and refuses if anything but the two backend files and the report page
# (+ tests) differs from P29 — routes.php must be byte-identical.
set -euo pipefail
RA="$HOME/Downloads/sfa-oms/.release-audit"
W="$RA/work/P29a_shop_selector_all_retailers"
B="$RA/work/P29_shop_order_report"                               # P29 tree (= deployed P29, verified below)
BP="$RA/release-packages/P29_SHOP_ORDER_REPORT_2026-10-23"      # deployed 2026-10-22 20:49:40–20:50:19 UTC
DP="$RA/release-packages/P28D_LOADING_CONFIRMATION_2026-10-22"
C1P="$RA/release-packages/P28C1_RECEIPT_WORDING_PRODUCT_NAME_2026-10-22"
CP="$RA/release-packages/P28C_TRIP_SHORTAGES_LOSSES_SIGNOFF_2026-10-19"
B1P="$RA/release-packages/P28B1_TRIP_PRODUCT_STATUS_LABEL_2026-10-19"
BBP="$RA/release-packages/P28B_TRIP_RETURNS_RECEIPTS_2026-10-14"
AP="$RA/release-packages/P28A_TRIP_RECONCILIATION_VIEW_2026-10-13"
BASEDIST="$RA/work/P27_ca_export_template_layout/candidate_dist"
PKG="$RA/release-packages/P29A_SHOP_SELECTOR_ALL_RETAILERS_2026-10-23"
P29_INDEX=97b00049dde9889f55399d9d0fd719554043b92f833af3fb090306096f6ff12e
P29_ROUTES=05dd55a220d8fd9131d2c8bc98a00de50bc014cfdca79be9be86c3c1f9f18b81
if [ -e "$PKG" ]; then [ ! -e "$PKG/DEPLOYMENT_LOG.md" ] || { echo "REFUSED: $PKG was deployed" >&2; exit 1; }; rm -rf "${PKG:?}"; fi
[ -e "$BP/DEPLOYMENT_LOG.md" ] || { echo "REFUSED: P29 is not recorded as deployed" >&2; exit 2; }
(cd "$BP" && sha256sum -c --quiet SHA256SUMS) || { echo "REFUSED: P29 package checksums" >&2; exit 2; }
[ "$(sha256sum "$BP/frontend/dist/index.html" | cut -d' ' -f1)" = "$P29_INDEX" ] || { echo "REFUSED: P29 package is not index 97b00049" >&2; exit 2; }
[ "$(grep '  ./src/routes.php$' "$BP/backend/DEPLOY_FILES.sha256" | cut -d' ' -f1)" = "$P29_ROUTES" ] || { echo "REFUSED: P29 routes.php is not 05dd55a2" >&2; exit 2; }
MODIFIED="src/Domain/ShopOrderReportService.php src/Http/Controllers/ShopOrderReportController.php"
WEB_CHANGED="src/pages/ShopOrderReportPage.tsx"
mkdir -p "$PKG"/{backend/{baseline,files,patches},frontend/{dist,sourcemaps_not_uploaded,src_patches},tools,evidence,tests_not_deployed/{backend,frontend,local_tools,preview}}

# ---- backend: the deployed P29 src/ is the baseline; only the two files may differ, routes.php identical
sed 's#  \./#  #' "$BP/backend/EXPECTED_SRC_AFTER_P29.sha256" | sort -k2 > "$PKG/backend/EXPECTED_PRODUCTION_SRC.sha256"
[ "$(wc -l < "$PKG/backend/EXPECTED_PRODUCTION_SRC.sha256" | tr -d ' ')" = 104 ] || { echo "REFUSED: expected 104 src hashes after P29" >&2; exit 2; }
T="$(mktemp)"; sed 's#  #  ./#' "$PKG/backend/EXPECTED_PRODUCTION_SRC.sha256" > "$T"
( cd "$B/tree/apps/api-php" && sha256sum -c --quiet "$T" ) || { echo "REFUSED: P29 tree is not the deployed P29" >&2; exit 2; }
grep -v -F -f <(for f in $MODIFIED; do echo "  ./$f"; done) "$T" > "$T.unchanged"
( cd "$W/tree/apps/api-php" && sha256sum -c --quiet "$T.unchanged" ) || { echo "REFUSED: a file P29a must not change differs (routes.php or another)" >&2; exit 2; }
extra=$( cd "$W/tree/apps/api-php" && find src -type f -name '*.php' | sort | while read -r f; do grep -q "  $f\$" "$PKG/backend/EXPECTED_PRODUCTION_SRC.sha256" || echo "$f"; done | tr -d '\n')
[ -z "$extra" ] || { echo "REFUSED: unexpected new src files: $extra" >&2; exit 2; }
( cd "$B/tree/apps/api-php" && find src -type f ! -name '*.php' | sort ) | while read -r f; do cmp -s "$B/tree/apps/api-php/$f" "$W/tree/apps/api-php/$f" || { echo "REFUSED: non-PHP $f differs" >&2; exit 2; }; done
[ "$(sha256sum "$W/tree/apps/api-php/src/routes.php" | cut -d' ' -f1)" = "$P29_ROUTES" ] || { echo "REFUSED: routes.php changed" >&2; exit 2; }
rm -f "${T:?}" "${T:?}.unchanged"
( cd "$B/tree/apps/api-php" && for f in $MODIFIED; do mkdir -p "$PKG/backend/baseline/$(dirname "$f")"; cp -p "$f" "$PKG/backend/baseline/$f"; done; for f in $MODIFIED; do sha256sum "./$f"; done ) > "$PKG/backend/BASELINE_FILES.sha256"
( cd "$W/tree/apps/api-php" && for f in $MODIFIED; do mkdir -p "$PKG/backend/files/$(dirname "$f")"; cp -p "$f" "$PKG/backend/files/$f"; done; for f in $MODIFIED; do sha256sum "./$f"; done ) > "$PKG/backend/DEPLOY_FILES.sha256"
for f in $MODIFIED; do diff -u "$B/tree/apps/api-php/$f" "$W/tree/apps/api-php/$f" > "$PKG/backend/patches/$(basename "$f").diff" || true
  if grep -q '^-[^-]' "$PKG/backend/patches/$(basename "$f").diff"; then echo "REFUSED: $f patch removes P29 lines" >&2; exit 2; fi; done
{ grep -v -F -f <(for f in $MODIFIED; do echo "  $f"; done) "$PKG/backend/EXPECTED_PRODUCTION_SRC.sha256"; ( cd "$W/tree/apps/api-php" && for f in $MODIFIED; do sha256sum "$f"; done ); } | sort -k2 > "$PKG/backend/EXPECTED_SRC_AFTER_P29A.sha256"
[ "$(wc -l < "$PKG/backend/EXPECTED_SRC_AFTER_P29A.sha256" | tr -d ' ')" = 104 ] || { echo "REFUSED: expected 104 src hashes after P29a" >&2; exit 2; }

# ---- frontend: P29a web = P29 web + the report page only
for f in $(cd "$B/tree/apps/web" && find src -type f | sort); do
  case " $WEB_CHANGED " in *" $f "*) continue;; esac
  cmp -s "$B/tree/apps/web/$f" "$W/tree/apps/web/$f" || { echo "REFUSED: $f differs from P29" >&2; exit 2; }
done
extra=$( cd "$W/tree/apps/web" && find src -type f | sort | while read -r f; do [ -e "$B/tree/apps/web/$f" ] || echo "$f"; done | tr -d '\n')
[ -z "$extra" ] || { echo "REFUSED: unexpected new web src files: $extra" >&2; exit 2; }
diff -rq "$B/tree/packages" "$W/tree/packages" >/dev/null || { echo "REFUSED: packages/shared differs from P29" >&2; exit 2; }
( cd "$W/tree/apps/web" && VITE_API_URL=https://sadms.shop/api/v1 ../../node_modules/.bin/vite build --outDir "$PKG/frontend/_build" --emptyOutDir ) > "$PKG/evidence/frontend_build_package.log" 2>&1
grep -q 'sadms.shop/api/v1' "$PKG/frontend/_build/assets/"index-*.js || { echo "REFUSED: not the production configuration" >&2; exit 2; }
( cd "$PKG/frontend/_build" && find . -name '*.map' -print0 | xargs -0 -I{} sh -c 'mkdir -p "$1/$(dirname "{}")" && mv "{}" "$1/{}"' _ "$PKG/frontend/sourcemaps_not_uploaded" )
( cd "$PKG/frontend/_build" && find . -type f | sort | while read -r f; do cmp -s "$f" "$W/candidate_dist/$f" || { echo "REFUSED: $f differs from the tested candidate" >&2; exit 2; }; done )
mv "$PKG/frontend/_build"/* "$PKG/frontend/dist/" && rmdir "$PKG/frontend/_build"
( cd "$PKG/frontend/dist" && find . -type f | sort | xargs sha256sum ) > "$PKG/frontend/UPLOAD_FILES.sha256"
echo "$P29_INDEX" > "$PKG/frontend/LIVE_INDEX_BEFORE_REQUIRED.txt"
live() { for d in "$BP/frontend/dist" "$DP/frontend/dist" "$C1P/frontend/dist" "$CP/frontend/dist" "$B1P/frontend/dist" "$BBP/frontend/dist" "$AP/frontend/dist" "$BASEDIST"; do [ -e "$d/$1" ] && { echo "$d/$1"; return; }; done; }
( cd "$PKG/frontend/dist" && find . -type f ! -name index.html | sort | while read -r f; do [ -n "$(live "$f")" ] || echo "${f#./}"; done ) > "$PKG/frontend/NEW_ASSETS.txt"
( cd "$PKG/frontend/dist" && find . -type f ! -name index.html | sort | while read -r f; do l="$(live "$f")"; [ -n "$l" ] && ! cmp -s "$f" "$l" && echo "CLASH ${f#./}"; done ) > "$PKG/evidence/frontend_asset_clashes.txt" || true
[ ! -s "$PKG/evidence/frontend_asset_clashes.txt" ] || { echo "REFUSED: asset name clashes" >&2; exit 2; }
for f in $WEB_CHANGED; do diff -u "$B/tree/apps/web/$f" "$W/tree/apps/web/$f" > "$PKG/frontend/src_patches/$(basename "$f").diff" || true; done

# ---- tests, tools, docs, evidence
( cd "$W/tree/apps/api-php" && cp -p test_shop_order_report.php test_shop_order_report_router.php "$PKG/tests_not_deployed/backend/" )
( cd "$W/tree/apps/web/test" && for f in *; do
    if [ ! -e "$B/tree/apps/web/test/$f" ]; then cp -p "$f" "$PKG/tests_not_deployed/frontend/"
    elif ! cmp -s "$f" "$B/tree/apps/web/test/$f"; then cp -p "$f" "$PKG/tests_not_deployed/frontend/"; diff -u "$B/tree/apps/web/test/$f" "$f" > "$PKG/tests_not_deployed/frontend/$f.vs_P29.diff" || true; fi; done )
cp -p "$W/package_tools/"*.sh "$PKG/tools/"; chmod 755 "$PKG/tools/"*.sh
cp -p "$W/package_tools_local/"* "$W/tools/assemble_package.sh" "$PKG/tests_not_deployed/local_tools/"
cp -pR "$W/preview_local/screenshots" "$PKG/tests_not_deployed/preview/" 2>/dev/null || true
cp -p "$W/preview_local/"*.php "$W/preview_local/"*.cjs "$W/preview_local/"*.mjs "$W/preview_local/"*.sh "$PKG/tests_not_deployed/preview/" 2>/dev/null || true
find "$W/evidence" -maxdepth 1 -type f -exec cp -p {} "$PKG/evidence/" \;
cp -p "$W/README.md" "$PKG/evidence/WORK_README.md"
cp -p "$W/package_docs/"*.md "$PKG/"
( cd "$PKG" && find . -type f ! -name SHA256SUMS | sort | xargs sha256sum ) > "$PKG/SHA256SUMS"
echo "assembled $PKG"
echo "index.html $(sha256sum "$PKG/frontend/dist/index.html" | cut -c1-16)  files $(grep -c . "$PKG/frontend/UPLOAD_FILES.sha256")  new assets $(grep -c . "$PKG/frontend/NEW_ASSETS.txt")  clashes $(grep -c . "$PKG/evidence/frontend_asset_clashes.txt" || true)"
echo "backend: $(cut -c1-8,65- "$PKG/backend/DEPLOY_FILES.sha256" | tr '\n' ' ')"
