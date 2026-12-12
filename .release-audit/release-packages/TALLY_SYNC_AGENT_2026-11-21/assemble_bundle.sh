#!/usr/bin/env bash
# Assembles the deployment bundle for TALLY_SYNC_AGENT_2026-11-21 (README §7). Run from anywhere inside the repository:
#
#   bash .release-audit/release-packages/TALLY_SYNC_AGENT_2026-11-21/assemble_bundle.sh \
#        --dist=<apps/web/dist built from a clean checkout of the release commit> \
#        --agent-zip=<SADMS-Tally-Agent-1.0.0-win-x64.zip built by `npm run package`> \
#        --out=<empty or new folder> [--evidence=<folder of test logs>]
#
# Backend files and migrations come from git at HEAD (the release commit), the production baseline of the 3 changed
# backend files from a7c1a7b (= production on 2026-10-05, cross-checked here against the hashes the CA / Tally export
# release deployed), everything else from this folder. It (re)writes this folder's build-dependent records (deploy and
# baseline checksums, patches, upload lists, the frontend source diff, the agent record) and finally SHA256SUMS over the
# whole bundle, so the repository keeps the checksums of a bundle that is not stored in it.
set -euo pipefail

BASE=a7c1a7b
NAME=TALLY_SYNC_AGENT_2026-11-21
AGENT_ZIP_NAME=SADMS-Tally-Agent-1.0.0-win-x64.zip
DIST="" ZIP="" OUTROOT="" EVIDENCE=""
for arg in "$@"; do
  case "$arg" in
    --dist=*) DIST="${arg#--dist=}" ;;
    --agent-zip=*) ZIP="${arg#--agent-zip=}" ;;
    --out=*) OUTROOT="${arg#--out=}" ;;
    --evidence=*) EVIDENCE="${arg#--evidence=}" ;;
    *) echo "unknown argument $arg" >&2; exit 2 ;;
  esac
done
[ -n "$DIST" ] && [ -n "$ZIP" ] && [ -n "$OUTROOT" ] || { echo "need --dist, --agent-zip and --out" >&2; exit 2; }
die() { echo "FAILED: $1" >&2; exit 1; }

REPO="$(git rev-parse --show-toplevel)"
REL="$REPO/.release-audit/release-packages/$NAME"
CA="$REPO/.release-audit/release-packages/CA_TALLY_EXPORT_RELEASE_2026-10-05/SHA256SUMS"
cd "$REPO"
[ -z "$(git status --porcelain -- apps tools/tally-agent packages)" ] || die "uncommitted changes under apps/, packages/ or tools/tally-agent/"
[ -f "$DIST/index.html" ] || die "$DIST/index.html not found"
[ -f "$ZIP" ] || die "$ZIP not found"
OUT="$OUTROOT/$NAME"
[ ! -e "$OUT" ] || die "$OUT already exists"
mkdir -p "$OUT"/{backend/files,backend/baseline,migrations,frontend,agent,evidence} "$REL"/{backend/patches,frontend,agent}

# ---- Backend: the 13 deployable files, in install order (new classes, CA export service then controller, routes.php last)
mapfile -t CHANGED < <(git diff --relative=apps/api-php --name-only "$BASE" HEAD -- apps/api-php/src apps/api-php/public_html \
                        apps/api-php/bin apps/api-php/scripts)
ORDER=()
for f in "${CHANGED[@]}"; do git cat-file -e "$BASE:apps/api-php/$f" 2>/dev/null || ORDER+=("$f"); done   # new files first
for f in src/Domain/CaSalesExportService.php src/Http/Controllers/CaSalesExportController.php src/routes.php; do ORDER+=("$f"); done
[ "${#ORDER[@]}" -eq "${#CHANGED[@]}" ] || die "unexpected backend change set: ${CHANGED[*]}"
for f in "${ORDER[@]}"; do
  mkdir -p "$OUT/backend/files/$(dirname "$f")"
  git show "HEAD:apps/api-php/$f" > "$OUT/backend/files/$f"
done
(cd "$OUT/backend/files" && sha256sum "${ORDER[@]}") > "$REL/backend/DEPLOY_FILES.sha256"

REPLACED=()
for f in "${ORDER[@]}"; do git cat-file -e "$BASE:apps/api-php/$f" 2>/dev/null && REPLACED+=("$f"); done
rm -f "$REL"/backend/patches/*.diff
mkdir -p "$REL/backend/patches"
for f in "${REPLACED[@]}"; do
  mkdir -p "$OUT/backend/baseline/$(dirname "$f")"
  git show "$BASE:apps/api-php/$f" > "$OUT/backend/baseline/$f"
  want="$(grep " \./backend/files/$f\$" "$CA" | cut -d' ' -f1)"
  have="$(sha256sum "$OUT/backend/baseline/$f" | cut -d' ' -f1)"
  [ -n "$want" ] && [ "$want" = "$have" ] || die "baseline $f ($have) is not the file the CA release deployed ($want)"
  git diff --relative=apps/api-php "$BASE" HEAD -- "apps/api-php/$f" > "$REL/backend/patches/$(echo "$f" | tr '/' '_').diff"
done
(cd "$OUT/backend/baseline" && sha256sum "${REPLACED[@]}") > "$REL/backend/EXPECTED_PRODUCTION_BASELINE.sha256"

# ---- Migrations
for f in 2026_11_21_tally_sync.sql 2026_11_21_tally_sync.ROLLBACK.sql; do
  git show "HEAD:apps/api-php/database/migrations/$f" > "$OUT/migrations/$f"
done
[ "$(git diff --name-only "$BASE" HEAD -- apps/api-php/database/migrations | wc -l)" -eq 2 ] || die "unexpected migration change set"

# ---- Frontend: the build, the live entry point it replaces, what to upload and what is already on the server
cp -a "$DIST" "$OUT/frontend/dist"
LIVE_INDEX="$(grep ' \./frontend/dist/index.html$' "$CA" | cut -d' ' -f1)"
printf '%s  public_html/index.html\n' "$LIVE_INDEX" > "$REL/frontend/EXPECTED_PRODUCTION_INDEX.sha256"
grep ' \./frontend/dist/assets/' "$CA" | sed 's#.* \./frontend/dist/##' | LC_ALL=C sort > "$OUT/.live_assets"
(cd "$DIST" && find assets -type f | LC_ALL=C sort) > "$OUT/.build_assets"
LC_ALL=C comm -23 "$OUT/.build_assets" "$OUT/.live_assets" > "$REL/frontend/UPLOAD_LIST_new_assets.txt"
LC_ALL=C comm -12 "$OUT/.build_assets" "$OUT/.live_assets" > "$REL/frontend/ALREADY_ON_SERVER_not_uploaded.txt"
rm -f "$OUT/.live_assets" "$OUT/.build_assets"
while read -r p; do
  [[ "$p" == *.map ]] && continue
  want="$(grep " \./frontend/dist/$p\$" "$CA" | cut -d' ' -f1)"
  [ "$want" = "$(sha256sum "$DIST/$p" | cut -d' ' -f1)" ] || die "reused asset $p differs from the live one"
done < "$REL/frontend/ALREADY_ON_SERVER_not_uploaded.txt"
for ref in $(grep -oE '/assets/[^"]+' "$DIST/index.html" | sed 's#^/##'); do [ -f "$DIST/$ref" ] || die "index.html references missing $ref"; done
git diff "$BASE" HEAD -- apps/web/src packages/shared > "$REL/frontend/release_source_vs_repo_baseline.diff"

# ---- Agent: the office zip, verified with the package's own checker; its inner records kept in the repository
node tools/tally-agent/packaging/build-package.mjs --verify "$ZIP" > /dev/null || die "agent zip does not verify"
cp "$ZIP" "$OUT/agent/$AGENT_ZIP_NAME"
(cd "$OUT/agent" && sha256sum "$AGENT_ZIP_NAME") > "$REL/agent/$AGENT_ZIP_NAME.sha256"
unzip -p "$ZIP" SADMS-Tally-Agent/BUILD-INFO.txt > "$REL/agent/BUILD-INFO.txt"
unzip -p "$ZIP" SADMS-Tally-Agent/SHA256SUMS.txt > "$REL/agent/SHA256SUMS.txt"

# ---- Evidence logs (optional)
if [ -n "$EVIDENCE" ]; then cp -a "$EVIDENCE"/. "$OUT/evidence/"; fi
rmdir "$OUT/evidence" 2>/dev/null || true

# ---- The records kept in the repository, then SHA256SUMS over everything
(cd "$REL" && find . -type f ! -name SHA256SUMS ! -name assemble_bundle.sh -print0 | LC_ALL=C sort -z \
  | while IFS= read -r -d '' f; do mkdir -p "$OUT/$(dirname "$f")"; cp -p "$f" "$OUT/$f"; done)
(cd "$OUT" && find . -type f ! -name SHA256SUMS -print0 | LC_ALL=C sort -z | xargs -0 sha256sum) > "$OUT/SHA256SUMS"
cp "$OUT/SHA256SUMS" "$REL/SHA256SUMS"
(cd "$OUT" && sha256sum -c --quiet SHA256SUMS) || die "SHA256SUMS does not verify"
echo "bundle: $OUT ($(wc -l < "$OUT/SHA256SUMS") files)"
echo "  backend ${#ORDER[@]} files (${#REPLACED[@]} replace live files), frontend $(find "$OUT/frontend/dist" -type f | wc -l) files" \
     "($(wc -l < "$REL/frontend/UPLOAD_LIST_new_assets.txt") to upload), agent $(cut -d' ' -f1 "$REL/agent/$AGENT_ZIP_NAME.sha256")"
