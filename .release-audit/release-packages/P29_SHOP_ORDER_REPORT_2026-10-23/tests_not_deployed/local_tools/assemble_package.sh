#!/usr/bin/env bash
# Assembles release-packages/P29_SHOP_ORDER_REPORT_2026-10-23 (LOCAL ONLY) on top of the DEPLOYED P28d state
# (src/ 102 files incl. routes.php 6f0b080e…, frontend index.html a8335be9…). Refuses to overwrite a package that has a
# DEPLOYMENT_LOG.md, and refuses if anything other than the intended P29 files differs from P28d.
set -euo pipefail
RA="$HOME/Downloads/sfa-oms/.release-audit"
W="$RA/work/P29_shop_order_report"
D="$RA/work/P28d_loading_confirmation"                          # P28d tree (= P28d package, verified below)
DP="$RA/release-packages/P28D_LOADING_CONFIRMATION_2026-10-22"  # deployed 2026-10-22 19:18–19:20 UTC
C1P="$RA/release-packages/P28C1_RECEIPT_WORDING_PRODUCT_NAME_2026-10-22"
CP="$RA/release-packages/P28C_TRIP_SHORTAGES_LOSSES_SIGNOFF_2026-10-19"
B1P="$RA/release-packages/P28B1_TRIP_PRODUCT_STATUS_LABEL_2026-10-19"
BP="$RA/release-packages/P28B_TRIP_RETURNS_RECEIPTS_2026-10-14"
AP="$RA/release-packages/P28A_TRIP_RECONCILIATION_VIEW_2026-10-13"
BASEDIST="$RA/work/P27_ca_export_template_layout/candidate_dist"
PKG="$RA/release-packages/P29_SHOP_ORDER_REPORT_2026-10-23"
P28D_INDEX=a8335be9e7b9ebefe18adc7f92686d2b8de7e8dd2194c3f22c07d16b9e6a3eaf
P28D_ROUTES=6f0b080e0b4c5ed0d29da79a89db5fbfb6315a4be8c772490adac37bc064b0ed
if [ -e "$PKG" ]; then [ ! -e "$PKG/DEPLOYMENT_LOG.md" ] || { echo "REFUSED: $PKG was deployed" >&2; exit 1; }; rm -rf "${PKG:?}"; fi
[ "$(sha256sum "$DP/frontend/dist/index.html" | cut -d' ' -f1)" = "$P28D_INDEX" ] || { echo "REFUSED: P28d package is not index a8335be9" >&2; exit 2; }
[ "$(grep '  ./src/routes.php$' "$DP/backend/DEPLOY_FILES.sha256" | cut -d' ' -f1)" = "$P28D_ROUTES" ] || { echo "REFUSED: P28d routes.php is not 6f0b080e" >&2; exit 2; }
(cd "$DP" && sha256sum -c --quiet SHA256SUMS) || { echo "REFUSED: P28d package checksums" >&2; exit 2; }
NEW="src/Domain/ShopOrderReportService.php src/Http/Controllers/ShopOrderReportController.php"
MODIFIED="src/routes.php"
WEB_CHANGED="src/App.tsx src/components/layout/AppShell.tsx src/pages/RetailersPage.tsx"
WEB_NEW="src/pages/ShopOrderReportPage.tsx"
mkdir -p "$PKG"/{backend/{baseline,files,patches},frontend/{dist,sourcemaps_not_uploaded,src_patches},tools,evidence,tests_not_deployed/{backend,frontend,local_tools,preview}}

# ---- backend: the deployed P28d src/ is the baseline; only the P29 files may differ
sed 's#  \./#  #' "$DP/backend/EXPECTED_SRC_AFTER_P28D.sha256" | sort -k2 > "$PKG/backend/EXPECTED_PRODUCTION_SRC.sha256"
[ "$(wc -l < "$PKG/backend/EXPECTED_PRODUCTION_SRC.sha256" | tr -d ' ')" = 102 ] || { echo "REFUSED: expected 102 src hashes after P28d" >&2; exit 2; }
T="$(mktemp)"; sed 's#  #  ./#' "$PKG/backend/EXPECTED_PRODUCTION_SRC.sha256" > "$T"
( cd "$D/tree/apps/api-php" && sha256sum -c --quiet "$T" ) || { echo "REFUSED: P28d tree is not the deployed P28d" >&2; exit 2; }
grep -v -F -f <(for f in $MODIFIED; do echo "  ./$f"; done) "$T" > "$T.unchanged"
( cd "$W/tree/apps/api-php" && sha256sum -c --quiet "$T.unchanged" ) || { echo "REFUSED: a file P29 must not change differs in the P29 tree" >&2; exit 2; }
extra=$( cd "$W/tree/apps/api-php" && find src -type f -name '*.php' | sort | while read -r f; do grep -q "  $f\$" "$PKG/backend/EXPECTED_PRODUCTION_SRC.sha256" || echo "$f"; done | tr '\n' ' ')
[ "$extra" = "$NEW " ] || { echo "REFUSED: unexpected new src files: $extra" >&2; exit 2; }
( cd "$D/tree/apps/api-php" && find src -type f ! -name '*.php' | sort ) | while read -r f; do cmp -s "$D/tree/apps/api-php/$f" "$W/tree/apps/api-php/$f" || { echo "REFUSED: non-PHP $f differs" >&2; exit 2; }; done
[ "$(cd "$W/tree/apps/api-php" && find src -type f ! -name '*.php' | wc -l)" = "$(cd "$D/tree/apps/api-php" && find src -type f ! -name '*.php' | wc -l)" ] || { echo "REFUSED: extra non-PHP src files" >&2; exit 2; }
rm -f "${T:?}" "${T:?}.unchanged"
( cd "$D/tree/apps/api-php" && for f in $MODIFIED; do mkdir -p "$PKG/backend/baseline/$(dirname "$f")"; cp -p "$f" "$PKG/backend/baseline/$f"; done; for f in $MODIFIED; do sha256sum "./$f"; done ) > "$PKG/backend/BASELINE_FILES.sha256"
( cd "$W/tree/apps/api-php" && for f in $NEW $MODIFIED; do mkdir -p "$PKG/backend/files/$(dirname "$f")"; cp -p "$f" "$PKG/backend/files/$f"; done; for f in $NEW $MODIFIED; do sha256sum "./$f"; done ) > "$PKG/backend/DEPLOY_FILES.sha256"
for f in $MODIFIED; do diff -u "$D/tree/apps/api-php/$f" "$W/tree/apps/api-php/$f" > "$PKG/backend/patches/$(basename "$f").diff" || true; done
for f in $NEW; do diff -u /dev/null "$W/tree/apps/api-php/$f" > "$PKG/backend/patches/$(basename "$f").new.diff" || true; done
# routes.php may only gain lines (the P29 block + one use statement)
grep -q '^-[^-]' "$PKG/backend/patches/routes.php.diff" && { echo "REFUSED: routes.php patch removes P28d lines" >&2; exit 2; }
{ grep -v -F -f <(for f in $MODIFIED; do echo "  $f"; done) "$PKG/backend/EXPECTED_PRODUCTION_SRC.sha256"; ( cd "$W/tree/apps/api-php" && for f in $NEW $MODIFIED; do sha256sum "$f"; done ); } | sort -k2 > "$PKG/backend/EXPECTED_SRC_AFTER_P29.sha256"
[ "$(wc -l < "$PKG/backend/EXPECTED_SRC_AFTER_P29.sha256" | tr -d ' ')" = 104 ] || { echo "REFUSED: expected 104 src hashes after P29" >&2; exit 2; }

# ---- frontend: P29 web = P28d web + the P29 files only
for f in $(cd "$D/tree/apps/web" && find src -type f | sort); do
  case " $WEB_CHANGED " in *" $f "*) continue;; esac
  cmp -s "$D/tree/apps/web/$f" "$W/tree/apps/web/$f" || { echo "REFUSED: $f differs from P28d" >&2; exit 2; }
done
extra=$( cd "$W/tree/apps/web" && find src -type f | sort | while read -r f; do [ -e "$D/tree/apps/web/$f" ] || echo "$f"; done | tr '\n' ' ')
[ "$extra" = "$WEB_NEW " ] || { echo "REFUSED: unexpected new web src files: $extra" >&2; exit 2; }
diff -rq "$D/tree/packages" "$W/tree/packages" >/dev/null || { echo "REFUSED: packages/shared differs from P28d" >&2; exit 2; }
( cd "$W/tree/apps/web" && VITE_API_URL=https://sadms.shop/api/v1 ../../node_modules/.bin/vite build --outDir "$PKG/frontend/_build" --emptyOutDir ) > "$PKG/evidence/frontend_build_package.log" 2>&1
[ "$(sha256sum "$PKG/frontend/_build/index.html" | cut -d' ' -f1)" = "$(sha256sum "$W/candidate_dist/index.html" | cut -d' ' -f1)" ] || { echo "REFUSED: package build differs from the tested candidate" >&2; exit 2; }
grep -q 'sadms.shop/api/v1' "$PKG/frontend/_build/assets/"index-*.js || { echo "REFUSED: not the production configuration" >&2; exit 2; }
( cd "$PKG/frontend/_build" && find . -name '*.map' -print0 | xargs -0 -I{} sh -c 'mkdir -p "$1/$(dirname "{}")" && mv "{}" "$1/{}"' _ "$PKG/frontend/sourcemaps_not_uploaded" )
( cd "$PKG/frontend/_build" && find . -type f | sort | while read -r f; do cmp -s "$f" "$W/candidate_dist/$f" || { echo "REFUSED: $f differs from candidate" >&2; exit 2; }; done )
mv "$PKG/frontend/_build"/* "$PKG/frontend/dist/" && rmdir "$PKG/frontend/_build"
( cd "$PKG/frontend/dist" && find . -type f | sort | xargs sha256sum ) > "$PKG/frontend/UPLOAD_FILES.sha256"
echo "$P28D_INDEX" > "$PKG/frontend/LIVE_INDEX_BEFORE_REQUIRED.txt"
live() { for d in "$DP/frontend/dist" "$C1P/frontend/dist" "$CP/frontend/dist" "$B1P/frontend/dist" "$BP/frontend/dist" "$AP/frontend/dist" "$BASEDIST"; do [ -e "$d/$1" ] && { echo "$d/$1"; return; }; done; }
( cd "$PKG/frontend/dist" && find . -type f ! -name index.html | sort | while read -r f; do [ -n "$(live "$f")" ] || echo "${f#./}"; done ) > "$PKG/frontend/NEW_ASSETS.txt"
( cd "$PKG/frontend/dist" && find . -type f ! -name index.html | sort | while read -r f; do l="$(live "$f")"; [ -n "$l" ] && ! cmp -s "$f" "$l" && echo "CLASH ${f#./}"; done ) > "$PKG/evidence/frontend_asset_clashes.txt" || true
[ ! -s "$PKG/evidence/frontend_asset_clashes.txt" ] || { echo "REFUSED: asset name clashes" >&2; exit 2; }
for f in $WEB_CHANGED; do diff -u "$D/tree/apps/web/$f" "$W/tree/apps/web/$f" > "$PKG/frontend/src_patches/$(basename "$f").diff" || true; done
for f in $WEB_NEW; do diff -u /dev/null "$W/tree/apps/web/$f" > "$PKG/frontend/src_patches/$(basename "$f").new.diff" || true; done

# ---- tests, tools, docs, evidence
( cd "$W/tree/apps/api-php" && for f in test_shop_order_report*.php; do cp -p "$f" "$PKG/tests_not_deployed/backend/"; done )
( cd "$W/tree/apps/web/test" && for f in *; do
    if [ ! -e "$D/tree/apps/web/test/$f" ]; then cp -p "$f" "$PKG/tests_not_deployed/frontend/"
    elif ! cmp -s "$f" "$D/tree/apps/web/test/$f"; then echo "REFUSED: P28d test $f changed" >&2; exit 2; fi; done )
cp -p "$W/package_tools/"*.sh "$PKG/tools/"; chmod 755 "$PKG/tools/"*.sh
cp -p "$W/package_tools_local/"* "$PKG/tests_not_deployed/local_tools/" 2>/dev/null || true
cp -p "$W/tools/assemble_package.sh" "$PKG/tests_not_deployed/local_tools/"
cp -pR "$W/preview_local/screenshots" "$PKG/tests_not_deployed/preview/" 2>/dev/null || true
cp -p "$W/preview_local/"*.php "$W/preview_local/"*.cjs "$W/preview_local/"*.mjs "$W/preview_local/"*.sh "$PKG/tests_not_deployed/preview/" 2>/dev/null || true
find "$W/evidence" -maxdepth 1 -type f -exec cp -p {} "$PKG/evidence/" \;
cp -pR "$W/evidence/xlsx" "$PKG/evidence/xlsx_from_tests" 2>/dev/null || true
cp -pR "$W/evidence/xlsx_ui" "$PKG/evidence/xlsx_downloaded_in_preview" 2>/dev/null || true
cp -pR "$W/evidence/rebase_onto_final_P28d" "$PKG/evidence/" 2>/dev/null || true
cp -p "$W/package_docs/"*.md "$PKG/"
cp -p "$RA/release-packages/ISSUE_ORDER_DATE_FILTER_TIMEZONE_2026-10-23.md" "$PKG/evidence/"
( cd "$PKG" && find . -type f ! -name SHA256SUMS | sort | xargs sha256sum ) > "$PKG/SHA256SUMS"
echo "assembled $PKG"
echo "index.html $(sha256sum "$PKG/frontend/dist/index.html" | cut -c1-16)  files $(grep -c . "$PKG/frontend/UPLOAD_FILES.sha256")  new assets $(grep -c . "$PKG/frontend/NEW_ASSETS.txt")  clashes $(grep -c . "$PKG/evidence/frontend_asset_clashes.txt" || true)"
echo "backend: $(cut -c1-8,65- "$PKG/backend/DEPLOY_FILES.sha256" | tr '\n' ' ')"
