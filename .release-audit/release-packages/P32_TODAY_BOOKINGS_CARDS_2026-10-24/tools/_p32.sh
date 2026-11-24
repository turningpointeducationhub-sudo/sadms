# P32 shared helpers (sourced by the tools; never run on its own). P32 = Admin dashboard "Today's Bookings" + "Today's
# Booking Amount" (orders booked by sales personnel today, IST, every status, saved order total) and their drill-down
# (Orders ?bookedOn=&bookedBy=SALES_EXECUTIVE with full-list totals) — on top of the deployed P28d + P29 + P29a + P29b.
APP_ROOT="${APP_ROOT:-$HOME/domains/sadms.shop}"
PKG="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
PUB="$APP_ROOT/public_html"
SITE_URL="${SITE_URL:-https://sadms.shop}"
fail=0
ok() { if [ "$2" = "yes" ]; then echo "PASS  $1"; else echo "FAIL  $1"; fail=1; fi; }
h16() { sha256sum "$1" | cut -c1-16; }
# install order: Clock first (only a method is added), then OrderController (uses it), then DashboardController (uses both).
# Every intermediate state works with the P29b files and the P29b page. routes.php is NOT touched.
MODIFIED="src/Support/Clock.php src/Http/Controllers/OrderController.php src/Http/Controllers/DashboardController.php"
# rollback order (reverse): index.html first, then DashboardController, OrderController, Clock
RESTORE_ORDER="src/Http/Controllers/DashboardController.php src/Http/Controllers/OrderController.php src/Support/Clock.php"
ROUTES_SHA=05dd55a220d8fd9131d2c8bc98a00de50bc014cfdca79be9be86c3c1f9f18b81
INDEXPHP16=52bb17d4e96d2faf
LEDGER=34
NEW_INDEX="$(grep '  \./index.html$' "$PKG/frontend/UPLOAD_FILES.sha256" | cut -c1-16)"
# the one live frontend P32 is built on: P29b (f6589dba…)
OLD_INDEX="$(cut -c1-16 "$PKG/frontend/LIVE_INDEX_BEFORE_REQUIRED.txt")"
# routes P32 changes (dashboard summary, orders list) and existing routes that must keep answering: signed out, each 401
CHECK_ROUTES="/dashboard/summary /orders /reports/shop-orders/shops /vehicle-plans/00000000-0000-4000-8000-000000000000/loading-checks"
ROUTE_ROUNDS="${ROUTE_ROUNDS:-5}"; ROUTE_INTERVAL="${ROUTE_INTERVAL:-2}"; ROUTE_TIMEOUT="${ROUTE_TIMEOUT:-180}"
# business tables; P32 never writes — counts may only grow through normal use
COUNTS_SQL="SELECT 'orders',COUNT(*) FROM orders UNION ALL SELECT 'order_items',COUNT(*) FROM order_items UNION ALL SELECT 'retailers',COUNT(*) FROM retailers UNION ALL SELECT 'users',COUNT(*) FROM users UNION ALL SELECT 'invoices',COUNT(*) FROM invoices UNION ALL SELECT 'payments',COUNT(*) FROM payments UNION ALL SELECT 'stock_movements',COUNT(*) FROM stock_movements UNION ALL SELECT 'schema_migrations',COUNT(*) FROM schema_migrations"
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
# every CHECK_ROUTE answers 401 signed out (GET)
routes_401() { local bad="" r c; for r in $CHECK_ROUTES; do c=$(http_code "$SITE_URL/api/v1$r"); [ "$c" = 401 ] || bad="$bad $r=$c"; done; echo "$bad"; }
# READ-ONLY functional check of the INSTALLED code (PHP CLI on the live src/, READ ONLY transaction, tools/p32_check.php):
# for every company, the installed DashboardController::summary() and OrderController::index(?bookedOn=today IST&
# bookedBy=SALES_EXECUTIVE) must equal an independent SQL statement of the P32 rule. Signed-out HTTP cannot see this code.
code_check() { local rc=0 today t name list out np nf nc=0; today="$(TZ=Asia/Kolkata date +%Y-%m-%d)"
  # No process substitution: the hosting shell has no /dev/fd (2026-10-24 attempt 1 — the loop silently ran zero times).
  list="$(mktemp)"; out="$(mktemp)"
  php "$PKG/tools/p32_check.php" "$APP_ROOT" tenants > "$list" || rc=1
  while IFS=$'\t' read -r t name; do
    [ -n "$t" ] || continue; nc=$((nc+1))
    php "$PKG/tools/p32_check.php" "$APP_ROOT" dashboard "$t" >> "$out" 2>&1 || rc=1
    php "$PKG/tools/p32_check.php" "$APP_ROOT" list "$t" "$today" >> "$out" 2>&1 || rc=1
  done < "$list"
  cat "$out"; np=$(grep -c '^PASS' "$out" || true); nf=$(grep -c '^FAIL' "$out" || true); rm -f "$list" "$out"
  # Fail closed: at least one company, exactly 5 PASS lines per company (3 dashboard + 2 list), no FAIL.
  if [ "$rc" = 0 ] && [ "$nc" -ge 1 ] && [ "$nf" = 0 ] && [ "$np" = $((nc*5)) ]; then
    echo "PASS  functional check ran for $nc company(ies): $np/$((nc*5)) checks passed"; return 0; fi
  echo "FAIL  functional check incomplete or failed: companies $nc, passed $np (need $((nc*5)), at least 1 company), failed $nf, exit codes $rc"; return 1; }
