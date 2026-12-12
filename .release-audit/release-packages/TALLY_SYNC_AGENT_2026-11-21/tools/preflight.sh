#!/usr/bin/env bash
# Tally sync release (TALLY_SYNC_AGENT_2026-11-21), README §3 step 2: read-only preflight on the server.
#
#   bash tools/preflight.sh [--app=<application root>]        (default: ~/domains/sadms.shop)
#
# Checks, without changing anything:
#   1. this package is intact (SHA256SUMS);
#   2. the 3 backend files the release replaces are still the 2026-10-05 production baseline, and the 10 new backend
#      files are not on the server yet;
#   3. public_html/index.html is still the live entry point recorded at packaging, every asset this release uploads
#      is absent from the server (or already byte-identical), and every asset it reuses is there unchanged;
#   4. the database and PHP are ready (tools/tally_sync_deploy_check.php --phase=pre).
# Exit code 0 only if every check passed. On any FAIL: stop. Production changed since packaging, or the package is
# damaged; the package must be re-checked or rebuilt.
set -uo pipefail

HERE="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd)"
APP="${HOME}/domains/sadms.shop"
for arg in "$@"; do
  case "$arg" in
    --app=*) APP="${arg#--app=}" ;;
    *) echo "usage: bash tools/preflight.sh [--app=<application root>]" >&2; exit 2 ;;
  esac
done
APP="${APP%/}"
FAILS=0
pass() { printf 'PASS  %s\n' "$1"; }
info() { printf 'INFO  %s\n' "$1"; }
fail() { printf 'FAIL  %s\n' "$1"; FAILS=$((FAILS + 1)); }
sha() { sha256sum -- "$1" | cut -d' ' -f1; }

echo "package: $HERE"
echo "application: $APP   $(date -u '+%Y-%m-%d %H:%M:%S') UTC"
[ -d "$APP/src" ] && [ -d "$APP/public_html" ] || { echo "FAIL  $APP has no src/ or public_html/ (wrong --app?)"; exit 1; }

# 1. Package integrity.
if (cd "$HERE" && sha256sum -c --quiet SHA256SUMS > /dev/null 2>&1); then
  pass "package intact: $(wc -l < "$HERE/SHA256SUMS") files match SHA256SUMS"
else
  fail "package damaged: run (cd $HERE && sha256sum -c SHA256SUMS) to see which files"
fi

# 2. Backend: baseline of the replaced files; new files absent.
while read -r want path; do
  if [ ! -f "$APP/$path" ]; then fail "baseline $path missing on the server"
  elif [ "$(sha "$APP/$path")" = "$want" ]; then pass "baseline $path = ${want:0:12}..."
  else fail "baseline $path is $(sha "$APP/$path" | cut -c1-12)..., expected ${want:0:12}... (production changed since 2026-10-05)"; fi
done < "$HERE/backend/EXPECTED_PRODUCTION_BASELINE.sha256"
NEW=0
while read -r want path; do
  grep -q " $path\$" "$HERE/backend/EXPECTED_PRODUCTION_BASELINE.sha256" && continue
  NEW=$((NEW + 1))
  if [ ! -e "$APP/$path" ]; then :
  elif [ "$(sha "$APP/$path")" = "$want" ]; then info "new file $path is already on the server, identical to the package (earlier attempt?)"
  else fail "new file $path already exists on the server with different content"; fi
done < "$HERE/backend/DEPLOY_FILES.sha256"
pass "the $NEW new backend files are not on the server with other content"

# 3. Frontend: live entry point, assets to upload, assets reused.
while read -r want path; do
  if [ -f "$APP/$path" ] && [ "$(sha "$APP/$path")" = "$want" ]; then pass "live $path = ${want:0:12}..."
  else fail "live $path is not ${want:0:12}... (the live frontend changed since packaging)"; fi
done < "$HERE/frontend/EXPECTED_PRODUCTION_INDEX.sha256"
ABSENT=0; SAME=0
while read -r path; do
  local_file="$HERE/frontend/dist/$path"; server_file="$APP/public_html/$path"
  if [ ! -e "$server_file" ]; then ABSENT=$((ABSENT + 1))
  elif [ "$(sha "$server_file")" = "$(sha "$local_file")" ]; then SAME=$((SAME + 1))
  elif [[ "$path" == *.map ]]; then info "$path exists on the server with different content: keep the server's copy (never overwrite)"
  else fail "$path exists on the server with DIFFERENT content"; fi
done < "$HERE/frontend/UPLOAD_LIST_new_assets.txt"
pass "upload list: $ABSENT of $(wc -l < "$HERE/frontend/UPLOAD_LIST_new_assets.txt") absent on the server, $SAME already identical"
REUSED=0
while read -r path; do
  server_file="$APP/public_html/$path"
  if [ ! -f "$server_file" ]; then fail "$path is expected on the server (reused, not uploaded) but is missing"
  elif [[ "$path" == *.map ]] || [ "$(sha "$server_file")" = "$(sha "$HERE/frontend/dist/$path")" ]; then REUSED=$((REUSED + 1))
  else fail "$path on the server differs from the build"; fi
done < "$HERE/frontend/ALREADY_ON_SERVER_not_uploaded.txt"
pass "$REUSED reused assets present on the server (JS/CSS byte-identical to the build)"

# 4. Database and PHP.
echo "---- tools/tally_sync_deploy_check.php --phase=pre"
if php "$HERE/tools/tally_sync_deploy_check.php" --app="$APP" --phase=pre; then
  pass "deploy check (pre)"
else
  fail "deploy check (pre): see the FAIL lines above"
fi

echo "----"
if [ "$FAILS" -eq 0 ]; then echo "PREFLIGHT OK"; exit 0; fi
echo "PREFLIGHT FAILED: $FAILS check(s). Stop: nothing has been changed."
exit 1
