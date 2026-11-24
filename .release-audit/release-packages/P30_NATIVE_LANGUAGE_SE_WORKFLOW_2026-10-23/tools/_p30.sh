# P30 shared helpers (sourced by the tools; never run on its own). P30 = SADMS's own English / हिंदी / मराठी for the Sales
# Executive workflow — FRONTEND ONLY, on top of the deployed P28d + P29 + P29a + P29b + P32. No backend file, no migration.
APP_ROOT="${APP_ROOT:-$HOME/domains/sadms.shop}"
PKG="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
PUB="$APP_ROOT/public_html"
SITE_URL="${SITE_URL:-https://sadms.shop}"
fail=0
ok() { if [ "$2" = "yes" ]; then echo "PASS  $1"; else echo "FAIL  $1"; fail=1; fi; }
h16() { sha256sum "$1" | cut -c1-16; }
NEW_INDEX="$(grep '  \./index.html$' "$PKG/frontend/UPLOAD_FILES.sha256" | cut -c1-16)"
OLD_INDEX="$(cut -c1-16 "$PKG/frontend/LIVE_INDEX_BEFORE_REQUIRED.txt")"   # the P32 build
src_diff() { local a b n; a="$(mktemp)"; b="$(mktemp)"
  ( cd "$APP_ROOT" && find src -type f -name '*.php' | sort | xargs sha256sum ) | sed 's#  \./#  #' | sort -k2 > "$a"
  sed 's#  \./#  #' "$1" | sort -k2 > "$b"; n=$(diff "$a" "$b" | grep -c '^[<>]'); rm -f "$a" "$b"; echo "$n"; }
http_get() { local tmp code red n=0; tmp="$(mktemp)"
  while :; do read -r code red <<<"$(curl -s -o "$tmp" -w '%{http_code} %{redirect_url}' --max-time 20 "$1")"
    if [ "$code" = 307 ] && [ "$red" = "$1" ] && [ $n -lt 3 ]; then n=$((n+1)); sleep 1; continue; fi; break; done
  echo "$code $(sha256sum "$tmp" | cut -d' ' -f1)"; rm -f "$tmp"; }
