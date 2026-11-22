#!/usr/bin/env bash
# Builds this release's deployable package from the repository — run on a developer machine, NOT on the server.
#
#   bash .release-audit/release-packages/TALLY_SYNC_AGENT_2026-11-21/build_package.sh <out-dir> [--write-record]
#
# Produces, in <out-dir>:
#   TALLY_SYNC_AGENT_2026-11-21/          the package folder to copy to the server (README.md there is the procedure)
#   TALLY_SYNC_AGENT_2026-11-21.tar.gz    the same folder as one archive
#   SADMS-Tally-Agent-1.0.0.zip           the agent alone, for the office Tally PC (unzips to one folder)
#
# Needs: git, node + the repo's npm dependencies (npm ci), php, zip. Uses the commit checked out (must be clean).
# The production baseline is commit a7c1a7b (= production after the CA / Tally export release; its three files that
# this release changes match that release's deployed hashes).
#
# Without --write-record the derived record files committed in this folder (hash lists, diffs, frontend lists) are
# regenerated and must match exactly — the build refuses if anything drifted. --write-record (re)writes them.
set -euo pipefail
export LC_ALL=C   # byte order for every sorted list, on any machine

NAME="TALLY_SYNC_AGENT_2026-11-21"
BASELINE="a7c1a7b"
EXPECTED_LIVE_INDEX="67e03b42dd85f440074f52addb4c5d72ce2b102912ea0302324c4545752cb0c7"
# The last deployment's own record of every file of its frontend build: what public_html/assets holds now.
CA_SUMS=".release-audit/release-packages/CA_TALLY_EXPORT_RELEASE_2026-10-05/SHA256SUMS"
REC=".release-audit/release-packages/$NAME"
[ -d "$REC" ] && [ -d apps/api-php ] || { echo "Run from the repository root." >&2; exit 1; }
[ -z "$(git status --porcelain)" ] || { echo "Working tree not clean — commit or stash first." >&2; exit 1; }
OUT_BASE="$(mkdir -p "${1:?usage: build_package.sh <out-dir> [--write-record]}" && cd "$1" && pwd)"
WRITE="${2:-}"
OUT="$OUT_BASE/$NAME"
DERIVED="$(mktemp -d)"
trap 'rm -rf "$DERIVED"' EXIT
rm -rf "$OUT" "$OUT_BASE/$NAME.tar.gz" "$OUT_BASE/SADMS-Tally-Agent-1.0.0.zip"
mkdir -p "$OUT"

NEW_FILES=(
  src/Domain/TallyBlocked.php src/Domain/TallyDocuments.php src/Domain/TallyEntries.php src/Domain/TallyXml.php
  src/Domain/TallySyncSettings.php src/Domain/TallySyncPlanner.php src/Domain/TallySyncQueue.php src/Domain/TallyAgentTokens.php
  src/Http/Controllers/TallyAgentController.php src/Http/Controllers/TallySyncController.php
  scripts/tally_sync_deploy_check.php
)
CHANGED_FILES=(src/Domain/CaSalesExportService.php src/Http/Controllers/CaSalesExportController.php src/routes.php)

echo "== backend"
for f in "${NEW_FILES[@]}" "${CHANGED_FILES[@]}"; do
  install -D -m 644 "apps/api-php/$f" "$OUT/backend/files/$f"
  php -l "$OUT/backend/files/$f" >/dev/null
done
mkdir -p "$DERIVED/backend/patches"
( cd "$OUT/backend/files" && sha256sum "${NEW_FILES[@]}" "${CHANGED_FILES[@]}" ) > "$DERIVED/backend/DEPLOY_FILES.sha256"
for f in "${CHANGED_FILES[@]}"; do
  printf '%s  %s\n' "$(git show "$BASELINE:apps/api-php/$f" | sha256sum | cut -d' ' -f1)" "$f"
  git diff "$BASELINE" HEAD -- "apps/api-php/$f" > "$DERIVED/backend/patches/$(echo "$f" | tr '/' '_').diff"
done > "$DERIVED/backend/EXPECTED_PRODUCTION_BASELINE.sha256"

echo "== migration"
install -D -m 644 apps/api-php/database/migrations/2026_11_21_tally_sync.sql "$OUT/migrations/1_2026_11_21_tally_sync.sql"
install -D -m 644 apps/api-php/database/migrations/2026_11_21_tally_sync.ROLLBACK.sql "$OUT/migrations/1_2026_11_21_tally_sync.ROLLBACK.sql"

echo "== frontend (VITE_API_URL=https://sadms.shop/api/v1)"
[ ! -e apps/web/.env ] || { echo "apps/web/.env exists — it could leak a dev API URL into the build; move it away." >&2; exit 1; }
( cd apps/web && VITE_API_URL=https://sadms.shop/api/v1 npx vite build --outDir "$OUT/frontend/dist" --emptyOutDir --logLevel warn )
if grep -rl "localhost:4000" "$OUT/frontend/dist" --include='*.js' --include='*.html' >/dev/null; then
  echo "Dev API address found in the build — refusing." >&2; exit 1
fi
mkdir -p "$DERIVED/frontend"
( cd "$OUT/frontend/dist" && find . -type f -print0 | sort -z | xargs -0 sha256sum | sed 's#  \./#  #' ) > "$DERIVED/frontend/DIST_FILES.sha256"
INDEX_SHA="$(sha256sum "$OUT/frontend/dist/index.html" | cut -d' ' -f1)"
printf 'release index.html  %s\nexpected live index.html before this release (CA / Tally export, 2026-10-04)  %s\n' "$INDEX_SHA" "$EXPECTED_LIVE_INDEX" > "$DERIVED/frontend/INDEX_HTML.txt"
git diff "$BASELINE" HEAD -- apps/web/src > "$DERIVED/frontend/release_source_vs_baseline_source.diff"
# Upload = asset names the CA release did not deploy (rsync --ignore-existing uploads exactly those). Names it did deploy
# stay as they are; "bytes differ" lists the ones whose bytes are not this build's (source maps embed build paths).
: > "$DERIVED/frontend/EXPECTED_ON_SERVER_bytes_differ.txt"   # always present, possibly empty
awk -v ON="$DERIVED/frontend/EXPECTED_ON_SERVER_not_uploaded.txt" -v DIFF="$DERIVED/frontend/EXPECTED_ON_SERVER_bytes_differ.txt" \
    -v UP="$DERIVED/frontend/UPLOAD_LIST_new_assets.txt" '
  NR == FNR { if (sub(/^\.\/frontend\/dist\//, "", $2)) ca[$2] = $1; next }
  $2 ~ /^assets\// { if ($2 in ca) { print $2 > ON; if (ca[$2] != $1) print $2 > DIFF } else print $2 > UP }
' "$CA_SUMS" "$DERIVED/frontend/DIST_FILES.sha256"

echo "== agent (office PC)"
AG="$OUT/agent/sadms-tally-agent"
mkdir -p "$AG"
( cd tools/tally-agent && git ls-files | grep -vE '^test/' ) | while read -r f; do install -D -m 644 "tools/tally-agent/$f" "$AG/$f"; done
for f in "$AG"/*.cmd "$AG"/*.ps1 "$AG"/*.vbs; do sed -i 's/\r$//; s/$/\r/' "$f"; done   # Windows line endings
mkdir -p "$DERIVED/agent"
( cd "$AG" && find . -type f -print0 | sort -z | xargs -0 sha256sum | sed 's#  \./#  #' ) > "$DERIVED/agent/AGENT_FILES.sha256"

echo "== record files"
if [ "$WRITE" = "--write-record" ]; then
  cp -r "$DERIVED/." "$REC/"
  echo "   derived record files written to $REC"
else
  ( cd "$DERIVED" && find . -type f ) | while read -r f; do
    cmp -s "$DERIVED/$f" "$REC/$f" || { echo "Record file differs from this build: $REC/${f#./} — the source changed since the package was recorded." >&2; exit 1; }
  done
  echo "   derived record files match the committed record"
fi
cp -r "$REC/README.md" "$REC/RELEASE_STATUS.md" "$REC/tools" "$REC/checks" "$OUT/"
cp -r "$REC/backend/." "$OUT/backend/"
cp -r "$REC/frontend/." "$OUT/frontend/"
cp -r "$REC/agent/." "$OUT/agent/"
chmod 755 "$OUT/tools/"*.sh

echo "== checksums and archives"
( cd "$OUT" && find . -type f ! -name SHA256SUMS -print0 | sort -z | xargs -0 sha256sum > SHA256SUMS )
[ "$WRITE" = "--write-record" ] && cp "$OUT/SHA256SUMS" "$REC/SHA256SUMS"
cmp -s "$OUT/SHA256SUMS" "$REC/SHA256SUMS" || { echo "SHA256SUMS differs from the committed record." >&2; exit 1; }
tar --sort=name --owner=0 --group=0 --numeric-owner --mtime='2026-11-22 00:00:00Z' -czf "$OUT_BASE/$NAME.tar.gz" -C "$OUT_BASE" "$NAME"
# The zip is reproducible too: fixed file times (zip stores local time, so TZ=UTC) and a sorted entry list.
( cd "$OUT/agent" && find sadms-tally-agent -exec touch -d '2026-11-22T00:00:00Z' {} + \
    && find sadms-tally-agent | sort | TZ=UTC zip -qX -@ "$OUT_BASE/SADMS-Tally-Agent-1.0.0.zip" )
echo "Done: $OUT_BASE/$NAME.tar.gz ($(du -h "$OUT_BASE/$NAME.tar.gz" | cut -f1)), $OUT_BASE/SADMS-Tally-Agent-1.0.0.zip; index.html $INDEX_SHA"
