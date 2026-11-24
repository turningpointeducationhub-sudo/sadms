#!/usr/bin/env bash
# Backend install for the Tally sync release. Run ON THE SERVER, from the package folder, after the migration and the
# --phase=post deploy check (README §3 step 7):
#
#   bash tools/install_backend.sh [APP_ROOT]        (default ~/domains/sadms.shop)
#
# Refuses, changing nothing, unless each of the 3 files it replaces is exactly the expected production baseline and none
# of the 11 new files exists — or, on a re-run after an interruption, is already this release's version (then it is left
# as it is). Each file goes in as a staged copy (sha256 + php -l) renamed into place atomically: the 10 new
# classes and the deploy check first, then CaSalesExportService.php, CaSalesExportController.php and routes.php LAST,
# 5 s apart (opcache revalidates every 2 s), so no request can reach a new route before its classes exist. Files get
# mode 644. Prints the UTC time of each file — record them.
set -euo pipefail
export LC_ALL=C

HERE="$(cd "$(dirname "$0")" && pwd)"
PKG="$(cd "$HERE/.." && pwd)"
APP_ROOT="${1:-$HOME/domains/sadms.shop}"
FILES="$PKG/backend/files"
SUMS="$PKG/backend/DEPLOY_FILES.sha256"
CHANGED=(src/Domain/CaSalesExportService.php src/Http/Controllers/CaSalesExportController.php src/routes.php)

[ -r "$APP_ROOT/src/autoload.php" ] && [ -r "$APP_ROOT/src/routes.php" ] || { echo "Not an app root: $APP_ROOT" >&2; exit 1; }
( cd "$FILES" && sha256sum -c --quiet "$SUMS" ) || { echo "The staged files do not match DEPLOY_FILES.sha256 — stop." >&2; exit 1; }
mapfile -t ALL < <(awk '{print $2}' "$SUMS")
NEW=()
for f in "${ALL[@]}"; do
  case " ${CHANGED[*]} " in *" $f "*) ;; *) NEW+=("$f") ;; esac
done
[ "${#ALL[@]}" = 14 ] && [ "${#NEW[@]}" = 11 ] || { echo "Unexpected file list in DEPLOY_FILES.sha256 — stop." >&2; exit 1; }

release_sum() { awk -v f="$1" '$2 == f {print $1}' "$SUMS"; }
baseline_sum() { awk -v f="$1" '$2 == f {print $1}' "$PKG/backend/EXPECTED_PRODUCTION_BASELINE.sha256"; }
live_sum() { if [ -e "$APP_ROOT/$1" ]; then sha256sum "$APP_ROOT/$1" | cut -c1-64; else echo absent; fi; }
bad=0
for f in "${NEW[@]}"; do
  case "$(live_sum "$f")" in absent | "$(release_sum "$f")") ;; *) echo "Exists on the server with other content: $f" >&2; bad=1 ;; esac
done
for f in "${CHANGED[@]}"; do
  case "$(live_sum "$f")" in "$(baseline_sum "$f")" | "$(release_sum "$f")") ;; *) echo "Not the expected baseline: $f" >&2; bad=1 ;; esac
done
[ "$bad" = 0 ] || { echo "Production differs from what this package expects — nothing changed; stop (README §3 step 3)." >&2; exit 1; }
echo "$(php -v | head -n 1)"
for f in "${ALL[@]}"; do php -l "$FILES/$f" > /dev/null || { echo "php -l failed: $f — stop." >&2; exit 1; }; done

put() {
  local f="$1" want staged
  want="$(release_sum "$f")"
  if [ "$(live_sum "$f")" = "$want" ]; then echo "already in place    $f"; return; fi
  staged="$APP_ROOT/$f.new_tallysync"
  [ -d "$(dirname "$APP_ROOT/$f")" ] || install -d -m 755 "$(dirname "$APP_ROOT/$f")"
  install -m 644 "$FILES/$f" "$staged"
  if [ "$(sha256sum "$staged" | cut -c1-64)" != "$want" ] || ! php -l "$staged" > /dev/null; then
    rm -f "$staged"
    echo "Staged copy of $f failed its checks — stopped here; see README §5 to roll back what is already in." >&2
    exit 1
  fi
  mv -f "$staged" "$APP_ROOT/$f"
  echo "$(date -u +%Y-%m-%dT%H:%M:%SZ)  $f"
}

for f in "${NEW[@]}"; do put "$f"; done
for f in "${CHANGED[@]}"; do sleep 5; put "$f"; done
( cd "$APP_ROOT" && sha256sum -c --quiet "$SUMS" )
echo "All 14 backend files installed and verified (routes.php last)."
