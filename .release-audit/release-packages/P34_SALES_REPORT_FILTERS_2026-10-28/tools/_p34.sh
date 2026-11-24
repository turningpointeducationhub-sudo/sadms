# P34 shared helpers (sourced by the tools; never run on its own). P34 = Sales Reports (/reports) with separate multi-select
# filters, India-time periods, Apply/Reset, full CSV + Excel export — on top of the deployed P28d + P29 + P29a + P29b + P32
# + P30 + P33. Adds two backend files and four read-only routes; the legacy /reports/sales route stays (Order Summary uses it).
APP_ROOT="${APP_ROOT:-$HOME/domains/sadms.shop}"
PKG="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
PUB="$APP_ROOT/public_html"
SITE_URL="${SITE_URL:-https://sadms.shop}"
fail=0
ok() { if [ "$2" = "yes" ]; then echo "PASS  $1"; else echo "FAIL  $1"; fail=1; fi; }
h16() { sha256sum "$1" | cut -c1-16; }
# Install order: the two NEW files first (nothing references them yet — no behaviour change), routes.php LAST (it switches
# the four new routes on). Rollback order (reverse): index.html, routes.php, then the two new files are removed.
NEW_FILES="src/Domain/SalesReportService.php src/Http/Controllers/SalesReportController.php"
INSTALL_ORDER="$NEW_FILES src/routes.php"
ROUTES_SHA=05dd55a220d8fd9131d2c8bc98a00de50bc014cfdca79be9be86c3c1f9f18b81
NEW_ROUTES_SHA="$(grep '  \./src/routes.php$' "$PKG/backend/DEPLOY_FILES.sha256" | cut -d' ' -f1)"
INDEXPHP16=52bb17d4e96d2faf
LEDGER=34
NEW_INDEX="$(grep '  \./index.html$' "$PKG/frontend/UPLOAD_FILES.sha256" | cut -c1-16)"
# the one live frontend P34 is built on: P33 (fd701dcc…)
OLD_INDEX="$(cut -c1-16 "$PKG/frontend/LIVE_INDEX_BEFORE_REQUIRED.txt")"
# existing routes that must keep answering (incl. the legacy report Order Summary uses), and the four new ones: signed out, 401
CHECK_ROUTES="/reports/sales /reports/shop-orders /dashboard/summary /orders /ca-export/sales/profile"
NEW_ROUTES="/reports/sales-report /reports/sales-report/options /reports/sales-report/export.csv /reports/sales-report/export.xlsx"
ROUTE_ROUNDS="${ROUTE_ROUNDS:-5}"; ROUTE_INTERVAL="${ROUTE_INTERVAL:-2}"; ROUTE_TIMEOUT="${ROUTE_TIMEOUT:-180}"
# business tables; P34 never writes — counts may only grow through normal use
COUNTS_SQL="SELECT 'orders',COUNT(*) FROM orders UNION ALL SELECT 'order_items',COUNT(*) FROM order_items UNION ALL SELECT 'invoices',COUNT(*) FROM invoices UNION ALL SELECT 'payments',COUNT(*) FROM payments UNION ALL SELECT 'retailers',COUNT(*) FROM retailers UNION ALL SELECT 'audit_logs',COUNT(*) FROM audit_logs UNION ALL SELECT 'schema_migrations',COUNT(*) FROM schema_migrations"
# whole live src/ (PHP files) against an expected list; prints the number of differences
src_diff() { local a b n; a="$(mktemp)"; b="$(mktemp)"
  ( cd "$APP_ROOT" && find src -type f -name '*.php' | sort | xargs sha256sum ) | sed 's#  \./#  #' | sort -k2 > "$a"
  sed 's#  \./#  #' "$1" | sort -k2 > "$b"; n=$(diff "$a" "$b" | grep -c '^[<>]'); rm -f "$a" "$b"; echo "$n"; }
envval() { grep -E "^$1=" "$APP_ROOT/.env" | tail -1 | cut -d= -f2- | sed -e 's/^[[:space:]]*//' -e 's/[[:space:]]*$//' -e "s/^[\"']//" -e "s/[\"']\$//"; }
dbcnf() { local c; c="$(mktemp)"; { echo "[client]"; echo "host=$(envval DB_HOST)"; p="$(envval DB_PORT)"; [ -n "$p" ] && echo "port=$p"; echo "user=$(envval DB_USER)"; echo "password=$(envval DB_PASS)"; [ "${SIM_SKIP_SSL:-0}" = 1 ] && echo "skip-ssl"; } > "$c"; chmod 600 "$c"; echo "$c"; }
# The Hostinger CDN (hcdn) intermittently answers with a 307 redirect to the SAME URL; such a self-redirect is retried
# (at most 3 times, 1 s apart). A redirect anywhere else is never followed and is reported as it is.
http_get() { local tmp code red n=0; tmp="$(mktemp)"
  while :; do read -r code red <<<"$(curl -s -o "$tmp" -w '%{http_code} %{redirect_url}' --max-time 20 "$1")"
    if [ "$code" = 307 ] && [ "$red" = "$1" ] && [ $n -lt 3 ]; then n=$((n+1)); sleep 1; continue; fi; break; done
  echo "$code $(sha256sum "$tmp" | cut -d' ' -f1)"; rm -f "$tmp"; }
http_code() { http_get "$1" | cut -d' ' -f1; }
http_diag() { local h b n=0 code red; h="$(mktemp)"; b="$(mktemp)"
  while :; do read -r code red <<<"$(curl -s -D "$h" -o "$b" -w '%{http_code} %{redirect_url}' --max-time 20 "$1")"
    if [ "$code" = 307 ] && [ "$red" = "$1" ] && [ $n -lt 3 ]; then n=$((n+1)); sleep 1; continue; fi; break; done
  printf 'DIAG  %s %s | status %s (after %s self-redirect(s)) | php %s | %s | body: %s\n' "$(date -u +%H:%M:%SZ)" "${1#"$SITE_URL"}" \
    "$code" "$n" "$(grep -qi '^x-powered-by:' "$h" && echo yes || echo no)" \
    "$(grep -iE '^(age|cache-control|x-hcdn-cache[^:]*|x-cache[^:]*|x-hcdn-request-id|location):' "$h" | tr -d '\r' | tr '\n' ' ')" \
    "$(head -c 160 "$b" | tr -d '\r\n')"; rm -f "$h" "$b"; }
# every route of the list ($1, default CHECK_ROUTES) answers 401 signed out (GET); prints the ones that do not
routes_401() { local bad="" r c; for r in ${1:-$CHECK_ROUTES}; do c=$(http_code "$SITE_URL/api/v1$r"); [ "$c" = 401 ] || bad="$bad $r=$c"; done; echo "$bad"; }
# READ-ONLY functional check (tools/p34_check.php, READ ONLY transaction) for every company: 11 checks each, fail-closed.
# Optional $1 = a code root holding the package's two new files (tool 1, before install); default = the installed files.
code_check() { local rc=0 t name list out np nf nc=0
  # No process substitution: the hosting shell has no /dev/fd (P32 attempt 1, 2026-10-24).
  list="$(mktemp)"; out="$(mktemp)"
  php "$PKG/tools/p34_check.php" "$APP_ROOT" tenants > "$list" || rc=1
  while IFS=$'\t' read -r t name; do
    [ -n "$t" ] || continue; nc=$((nc+1))
    php "$PKG/tools/p34_check.php" "$APP_ROOT" check "$t" ${1:+"$1"} >> "$out" 2>&1 || rc=1
  done < "$list"
  cat "$out"; np=$(grep -c '^PASS' "$out" || true); nf=$(grep -c '^FAIL' "$out" || true); rm -f "$list" "$out"
  if [ "$rc" = 0 ] && [ "$nc" -ge 1 ] && [ "$nf" = 0 ] && [ "$np" = $((nc*11)) ]; then
    echo "PASS  functional check ran for $nc company(ies): $np/$((nc*11)) checks passed"; return 0; fi
  echo "FAIL  functional check incomplete or failed: companies $nc, passed $np (need $((nc*11)), at least 1 company), failed $nf, exit codes $rc"; return 1; }
# a staging code root with the PACKAGE's two new files and vendor/ linked (tool 1); prints its path
pkg_code_root() { local d; d="$(mktemp -d)"; mkdir -p "$d/src/Domain" "$d/src/Http/Controllers"
  for f in $NEW_FILES; do cp "$PKG/backend/files/$f" "$d/$f"; done; ln -s "$APP_ROOT/vendor" "$d/vendor"; echo "$d"; }
# the installed backend = package (all 3 files)
backend_installed() { (cd "$APP_ROOT" && sed 's#  \./#  #' "$PKG/backend/DEPLOY_FILES.sha256" > "$HOME/.p34_df" && sha256sum -c --quiet "$HOME/.p34_df" >/dev/null 2>&1); local r=$?; rm -f "${HOME:?}/.p34_df"; return $r; }
# INFO only (never fails): per company, where the old report's figures differ from P34's (UTC vs India days, the old default
# start, shops with two default addresses) — for the owner's comparison after deployment.
old_report_info() { local list t name; list="$(mktemp)"
  php "$PKG/tools/p34_check.php" "$APP_ROOT" tenants > "$list" 2>/dev/null
  while IFS=$'\t' read -r t name; do [ -n "$t" ] && php "$PKG/tools/p34_check.php" "$APP_ROOT" info "$t" 2>&1; done < "$list"; rm -f "$list"; }
