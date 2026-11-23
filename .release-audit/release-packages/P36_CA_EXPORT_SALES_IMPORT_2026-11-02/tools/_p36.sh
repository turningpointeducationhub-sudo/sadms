# P36 shared helpers (sourced by the tools; never run on its own). P36 = CA / Tally sales export laid out exactly like the
# CA's "SALES IMPORT (3).csv" (profile ca-sales-v5, 44 columns A–AR: 35 named + 9 unnamed, headers in row 1, data from row 2)
# — on top of the deployed P28d + P29 + P29a + P29b + P32 + P30 + P33 + P34 + P35. Replaces the three P33 CA export files only.
APP_ROOT="${APP_ROOT:-$HOME/domains/sadms.shop}"
PKG="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
PUB="$APP_ROOT/public_html"
SITE_URL="${SITE_URL:-https://sadms.shop}"
fail=0
ok() { if [ "$2" = "yes" ]; then echo "PASS  $1"; else echo "FAIL  $1"; fail=1; fi; }
h16() { sha256sum "$1" | cut -c1-16; }
# Install order: Workbook, then Service, then Profile (which carries the version label). Every intermediate state either
# behaves exactly as before or fails a CA export request before anything is saved — it can never save a batch labelled
# v5 with v4 content (the workbook is built before the batch transaction; a missing constant/method throws first).
MODIFIED="src/Domain/CaSalesExportWorkbook.php src/Domain/CaSalesExportService.php src/Domain/CaSalesExportProfile.php"
# rollback order (reverse): index.html first, then Profile, Service, Workbook
RESTORE_ORDER="src/Domain/CaSalesExportProfile.php src/Domain/CaSalesExportService.php src/Domain/CaSalesExportWorkbook.php"
ROUTES_SHA=bd196252fff9e83a744602c708634e12c9102707de461a5cc0557c2aefd64ed7
INDEXPHP16=52bb17d4e96d2faf
LEDGER=34
SRC_COUNT=107
NEW_INDEX="$(grep '  \./index.html$' "$PKG/frontend/UPLOAD_FILES.sha256" | cut -c1-16)"
# the one live frontend P36 is built on: P35 (056f2734…)
OLD_INDEX="$(cut -c1-16 "$PKG/frontend/LIVE_INDEX_BEFORE_REQUIRED.txt")"
# the newest release backup before P36: P35's ("no later deployment" reference)
PREV_BACKUP_NAME=pre_p35_20261029_092757Z
# CA export routes (P36 changes what they return) and existing routes that must keep answering: signed out, each 401
CHECK_ROUTES="/ca-export/sales/profile /ca-export/sales/preview /ca-export/sales/batches /dashboard/summary /orders /vehicle-plans"
ROUTE_ROUNDS="${ROUTE_ROUNDS:-5}"; ROUTE_INTERVAL="${ROUTE_INTERVAL:-2}"; ROUTE_TIMEOUT="${ROUTE_TIMEOUT:-180}"
# business tables; P36 never writes — counts may only grow through normal use
COUNTS_SQL="SELECT 'orders',COUNT(*) FROM orders UNION ALL SELECT 'order_items',COUNT(*) FROM order_items UNION ALL SELECT 'invoices',COUNT(*) FROM invoices UNION ALL SELECT 'payments',COUNT(*) FROM payments UNION ALL SELECT 'stock_movements',COUNT(*) FROM stock_movements UNION ALL SELECT 'ca_export_batches',COUNT(*) FROM ca_export_batches UNION ALL SELECT 'schema_migrations',COUNT(*) FROM schema_migrations"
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
# READ-ONLY functional check of the INSTALLED code (PHP CLI on the live src/, READ ONLY transaction, tools/p36_check.php) for
# every company: profile, headers, layout, values/sums, saved batches byte-identical, nothing written. Optional $1 = the
# backup's batch list (tool 2), so saved batches are also compared with their state before the deployment.
code_check() { local rc=0 t name list out np nf nc=0
  # No process substitution: the hosting shell has no /dev/fd (P32 attempt 1, 2026-10-24).
  list="$(mktemp)"; out="$(mktemp)"
  php "$PKG/tools/p36_check.php" "$APP_ROOT" tenants > "$list" || rc=1
  while IFS=$'\t' read -r t name; do
    [ -n "$t" ] || continue; nc=$((nc+1))
    php "$PKG/tools/p36_check.php" "$APP_ROOT" export "$t" ${1:+"$1"} >> "$out" 2>&1 || rc=1
  done < "$list"
  cat "$out"; np=$(grep -c '^PASS' "$out" || true); nf=$(grep -c '^FAIL' "$out" || true); rm -f "$list" "$out"
  # Fail closed: at least one company, exactly 6 PASS lines per company, no FAIL, every exit code 0.
  if [ "$rc" = 0 ] && [ "$nc" -ge 1 ] && [ "$nf" = 0 ] && [ "$np" = $((nc*6)) ]; then
    echo "PASS  functional check ran for $nc company(ies): $np/$((nc*6)) checks passed"; return 0; fi
  echo "FAIL  functional check incomplete or failed: companies $nc, passed $np (need $((nc*6)), at least 1 company), failed $nf, exit codes $rc"; return 1; }
