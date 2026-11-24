# P35 shared helpers (sourced by the tools; never run on its own). P35 = vehicle assignment before dispatch: only Packed,
# unassigned orders are new-plan candidates (one shared rule for list and save), order-date filters separate from the plan
# date (India days), all-or-nothing save, Start Delivery Run (Dispatch Vehicle) needs a vehicle + driver, and a PER-COMPANY
# switch "dispatch only through a vehicle plan" (settings key vehicle_planning.required, OFF for every company until its
# administrator turns it on). On top of the deployed P28d + P29 + P29a + P29b + P32 + P30 + P33 + P34. NO migration.
APP_ROOT="${APP_ROOT:-$HOME/domains/sadms.shop}"
PKG="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
PUB="$APP_ROOT/public_html"
SITE_URL="${SITE_URL:-https://sadms.shop}"
fail=0
ok() { if [ "$2" = "yes" ]; then echo "PASS  $1"; else echo "FAIL  $1"; fail=1; fi; }
h16() { sha256sum "$1" | cut -c1-16; }
# Install order: the NEW controller first (nothing routes to it yet), then the services before the controllers that call
# their new methods (OrderService before OrderController, VehiclePlanService before VehiclePlanController), routes.php LAST
# (it switches the two new routes on). Rollback order is the reverse; the new controller is removed last.
NEW_FILES="src/Http/Controllers/VehiclePlanningSettingsController.php"
REPLACED_FILES="src/Domain/OrderService.php src/Domain/VehiclePlanService.php src/Http/Controllers/VehiclePlanController.php src/Http/Controllers/OrderController.php src/routes.php"
INSTALL_ORDER="$NEW_FILES $REPLACED_FILES"
ROLLBACK_ORDER="src/routes.php src/Http/Controllers/OrderController.php src/Http/Controllers/VehiclePlanController.php src/Domain/VehiclePlanService.php src/Domain/OrderService.php"
ROUTES_SHA=d128ec861acc964ee337abfe8469bfebd12741fe5c583693143056c2679334fc
NEW_ROUTES_SHA="$(grep '  \./src/routes.php$' "$PKG/backend/DEPLOY_FILES.sha256" | cut -d' ' -f1)"
INDEXPHP16=52bb17d4e96d2faf
LEDGER=34
NEW_INDEX="$(grep '  \./index.html$' "$PKG/frontend/UPLOAD_FILES.sha256" | cut -c1-16)"
# the one live frontend P35 is built on: P34 (cc3f0626…)
OLD_INDEX="$(cut -c1-16 "$PKG/frontend/LIVE_INDEX_BEFORE_REQUIRED.txt")"
PREV_BACKUP_NAME=pre_p34_20261028_072732Z
# existing routes that must keep answering, and the new one: signed out, 401
CHECK_ROUTES="/vehicle-plans /vehicle-plans/eligible-orders /orders /dashboard/summary /reports/sales-report /payment-settings"
NEW_ROUTES="/vehicle-planning-settings"
ROUTE_ROUNDS="${ROUTE_ROUNDS:-5}"; ROUTE_INTERVAL="${ROUTE_INTERVAL:-2}"; ROUTE_TIMEOUT="${ROUTE_TIMEOUT:-180}"
# business tables; installing P35 writes nothing — counts may only grow through normal use; the ledger must stay equal
COUNTS_SQL="SELECT 'orders',COUNT(*) FROM orders UNION ALL SELECT 'order_status_history',COUNT(*) FROM order_status_history UNION ALL SELECT 'stock_movements',COUNT(*) FROM stock_movements UNION ALL SELECT 'invoices',COUNT(*) FROM invoices UNION ALL SELECT 'vehicle_plans',COUNT(*) FROM vehicle_plans UNION ALL SELECT 'vehicle_plan_orders',COUNT(*) FROM vehicle_plan_orders UNION ALL SELECT 'settings',COUNT(*) FROM settings UNION ALL SELECT 'audit_logs',COUNT(*) FROM audit_logs UNION ALL SELECT 'schema_migrations',COUNT(*) FROM schema_migrations"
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
# READ-ONLY functional check (tools/p35_check.php: READ ONLY transaction, plain reads, no locks) for every company: 7 checks
# each, fail-closed. Optional $1 = a staging code root (tool 1, before install); default = the installed files.
code_check() { local rc=0 t name list out np nf nc=0
  # No process substitution: the hosting shell has no /dev/fd (P32 attempt 1, 2026-10-24).
  list="$(mktemp)"; out="$(mktemp)"
  php "$PKG/tools/p35_check.php" "$APP_ROOT" tenants > "$list" || rc=1
  while IFS=$'\t' read -r t name; do
    [ -n "$t" ] || continue; nc=$((nc+1))
    php "$PKG/tools/p35_check.php" "$APP_ROOT" check "$t" ${1:+"$1"} >> "$out" 2>&1 || rc=1
  done < "$list"
  cat "$out"; np=$(grep -c '^PASS' "$out" || true); nf=$(grep -c '^FAIL' "$out" || true); rm -f "$list" "$out"
  if [ "$rc" = 0 ] && [ "$nc" -ge 1 ] && [ "$nf" = 0 ] && [ "$np" = $((nc*7)) ]; then
    echo "PASS  functional check ran for $nc company(ies): $np/$((nc*7)) checks passed"; return 0; fi
  echo "FAIL  functional check incomplete or failed: companies $nc, passed $np (need $((nc*7)), at least 1 company), failed $nf, exit codes $rc"; return 1; }
# SADMS's own DB connections must run at READ COMMITTED (production's level; nothing may change it). Read-only; I1 and I3 must
# PASS, I2 PASSes or is INFO (not visible to this user); any FAIL stops. $1 = code root to scan (tool 1: the package overlay).
iso_check() { local out rc=0
  out="$(php "$PKG/tools/p35_check.php" "$APP_ROOT" isolation ${1:+"$1"} 2>&1)" || rc=1; echo "$out"
  if [ $rc = 0 ] && ! echo "$out" | grep -q '^FAIL' && [ "$(echo "$out" | grep -cE '^PASS  I[13] ')" = 2 ]; then
    echo "PASS  SADMS database connections run at READ COMMITTED (application connection, transaction, no override in the code)"; return 0; fi
  echo "FAIL  SADMS database connections are not verifiably READ COMMITTED (above) — do not change the database setting from here; stop and report"; return 1; }
# a mode-700 staging code root = a copy of the live src/ with the PACKAGE's six files laid over it, vendor/ linked (tool 1)
pkg_code_root() { local d f; d="$(mktemp -d)"; chmod 700 "$d"; cp -R "$APP_ROOT/src" "$d/src"
  for f in $INSTALL_ORDER; do mkdir -p "$d/$(dirname "$f")"; cp "$PKG/backend/files/$f" "$d/$f"; done; ln -s "$APP_ROOT/vendor" "$d/vendor"; echo "$d"; }
# the installed backend = package (all 6 files)
backend_installed() { (cd "$APP_ROOT" && sed 's#  \./#  #' "$PKG/backend/DEPLOY_FILES.sha256" > "$HOME/.p35_df" && sha256sum -c --quiet "$HOME/.p35_df" >/dev/null 2>&1); local r=$?; rm -f "${HOME:?}/.p35_df"; return $r; }
