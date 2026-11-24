# P29a shared helpers (sourced by the tools; never run on its own). P29a = shop selector over ALL retailers + pending-filter
# notice, on top of the deployed P28d + P29.
APP_ROOT="${APP_ROOT:-$HOME/domains/sadms.shop}"
PKG="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
PUB="$APP_ROOT/public_html"
SITE_URL="${SITE_URL:-https://sadms.shop}"
fail=0
ok() { if [ "$2" = "yes" ]; then echo "PASS  $1"; else echo "FAIL  $1"; fail=1; fi; }
h16() { sha256sum "$1" | cut -c1-16; }
NEW_FILES=""
# install order: the service first (the P29 controller keeps working with it), then the controller. routes.php is NOT touched.
MODIFIED="src/Domain/ShopOrderReportService.php src/Http/Controllers/ShopOrderReportController.php"
ROUTES_SHA=05dd55a220d8fd9131d2c8bc98a00de50bc014cfdca79be9be86c3c1f9f18b81
NEW_INDEX="$(grep '  \./index.html$' "$PKG/frontend/UPLOAD_FILES.sha256" | cut -c1-16)"
# the one live frontend P29a is built on: P29 (97b00049…)
OLD_INDEX="$(cut -c1-16 "$PKG/frontend/LIVE_INDEX_BEFORE_REQUIRED.txt")"
# the four P29 routes (GET, Super Admin only); signed out each answers 401 before, during and after P29a
P29_ROUTES="/reports/shop-orders/shops /reports/shop-orders /reports/shop-orders/summary.xlsx /reports/shop-orders/details.xlsx"
# whole live src/ (PHP files) against an expected list; prints the number of differences
src_diff() { local a b n; a="$(mktemp)"; b="$(mktemp)"
  ( cd "$APP_ROOT" && find src -type f -name '*.php' | sort | xargs sha256sum ) | sed 's#  \./#  #' | sort -k2 > "$a"
  sed 's#  \./#  #' "$1" | sort -k2 > "$b"; n=$(diff "$a" "$b" | grep -c '^[<>]'); rm -f "$a" "$b"; echo "$n"; }
envval() { grep -E "^$1=" "$APP_ROOT/.env" | tail -1 | cut -d= -f2- | sed -e 's/^[[:space:]]*//' -e 's/[[:space:]]*$//' -e "s/^[\"']//" -e "s/[\"']\$//"; }
dbcnf() { local c; c="$(mktemp)"; { echo "[client]"; echo "host=$(envval DB_HOST)"; p="$(envval DB_PORT)"; [ -n "$p" ] && echo "port=$p"; echo "user=$(envval DB_USER)"; echo "password=$(envval DB_PASS)"; [ "${SIM_SKIP_SSL:-0}" = 1 ] && echo "skip-ssl"; } > "$c"; chmod 600 "$c"; echo "$c"; }
# The Hostinger CDN (server: hcdn) intermittently answers with a 307 redirect to the SAME URL (seen 2026-10-22 on unknown
# paths). Such a self-redirect is retried (at most 3 times, 1 s apart) and the final answer is judged; a redirect anywhere
# else is never followed and is reported as it is.
http_get() { local tmp code red n=0; tmp="$(mktemp)"
  while :; do read -r code red <<<"$(curl -s -o "$tmp" -w '%{http_code} %{redirect_url}' --max-time 20 "$1")"
    if [ "$code" = 307 ] && [ "$red" = "$1" ] && [ $n -lt 3 ]; then n=$((n+1)); sleep 1; continue; fi; break; done
  echo "$code $(sha256sum "$tmp" | cut -d' ' -f1)"; rm -f "$tmp"; }
http_code() { http_get "$1" | cut -d' ' -f1; }
# Evidence for an unexpected answer (one line): status, whether PHP answered (x-powered-by), CDN/cache headers, body start.
http_diag() { local h b n=0 code red; h="$(mktemp)"; b="$(mktemp)"
  while :; do read -r code red <<<"$(curl -s -D "$h" -o "$b" -w '%{http_code} %{redirect_url}' --max-time 20 "$1")"
    if [ "$code" = 307 ] && [ "$red" = "$1" ] && [ $n -lt 3 ]; then n=$((n+1)); sleep 1; continue; fi; break; done
  printf 'DIAG  %s %s | status %s (after %s self-redirect(s)) | php %s | %s | body: %s\n' "$(date -u +%H:%M:%SZ)" "${1#"$SITE_URL"}" \
    "$code" "$n" "$(grep -qi '^x-powered-by:' "$h" && echo yes || echo no)" \
    "$(grep -iE '^(age|cache-control|x-hcdn-cache[^:]*|x-cache[^:]*|x-hcdn-request-id|location):' "$h" | tr -d '\r' | tr '\n' ' ')" \
    "$(head -c 160 "$b" | tr -d '\r\n')"; rm -f "$h" "$b"; }
# Step 3 readiness rule (owner, 2026-10-23): ALL FOUR P29 routes must answer 401 (signed out) in ROUTE_ROUNDS consecutive rounds,
# ROUTE_INTERVAL s apart; any other answer from any route resets the count; give up after ROUTE_TIMEOUT s (= deployment failure).
ROUTE_ROUNDS="${ROUTE_ROUNDS:-5}"; ROUTE_INTERVAL="${ROUTE_INTERVAL:-2}"; ROUTE_TIMEOUT="${ROUTE_TIMEOUT:-180}"
# business tables P29 reads; P29 never writes — counts may only grow through normal use
COUNTS_SQL="SELECT 'orders',COUNT(*) FROM orders UNION ALL SELECT 'order_items',COUNT(*) FROM order_items UNION ALL SELECT 'retailers',COUNT(*) FROM retailers UNION ALL SELECT 'invoices',COUNT(*) FROM invoices UNION ALL SELECT 'payments',COUNT(*) FROM payments UNION ALL SELECT 'stock_movements',COUNT(*) FROM stock_movements UNION ALL SELECT 'schema_migrations',COUNT(*) FROM schema_migrations"
# READ-ONLY, server-side functional check of the INSTALLED selector code (PHP CLI on the live src/, read-only transaction):
# for every company, as a Super Admin, page through ALL shops with ShopOrderReportService::shopsPage() (100 per page) and
# compare the total, the ids and their order with an authoritative SQL list (same rules: the company's shops incl. inactive
# and deleted, ORDER BY shop_name, code, id); search for the alphabetically last shop. Exit 0 only if all match.
selector_check() {
php -- "$APP_ROOT" <<'PHP'
<?php
$root = $argv[1];
require "$root/src/autoload.php";
use App\Core\Auth; use App\Core\Database; use App\Domain\ShopOrderReportService as R;
Database::run('SET SESSION TRANSACTION READ ONLY'); Database::connection()->beginTransaction(); $bad = 0;
if (!method_exists(R::class, 'shopsPage')) { print("FAIL  installed ShopOrderReportService has no shopsPage() — not the P29a code\n"); exit(1); }
foreach (Database::select('SELECT id, name FROM tenants ORDER BY name') as $t) {
    Auth::set(['id' => 'p29a-selector-check', 'tenant_id' => $t['id'], 'role' => 'SUPER_ADMIN']);
    $sql = array_column(Database::select('SELECT id FROM retailers WHERE tenant_id = :t ORDER BY shop_name, code, id', ['t' => $t['id']]), 'id');
    $ids = []; $page = 1; $flags = ['active' => 0, 'inactive' => 0, 'deleted' => 0];
    do { $r = R::shopsPage('', $page++, 100); foreach ($r['items'] as $it) { $ids[] = $it['id']; $flags[$it['isDeleted'] ? 'deleted' : ($it['isActive'] ? 'active' : 'inactive')]++; } } while ($page <= $r['totalPages']);
    $ok = $r['total'] === count($sql) && $ids === $sql;
    printf("%s  selector for company '%s': total %d = SQL %d; all %d shops in alphabetical order, none missing or repeated (active %d, inactive %d, deleted %d)\n",
        $ok ? 'PASS' : 'FAIL', $t['name'], $r['total'], count($sql), count($ids), $flags['active'], $flags['inactive'], $flags['deleted']);
    $bad += $ok ? 0 : 1;
    if ($sql !== []) {
        $last = Database::selectOne('SELECT shop_name, code FROM retailers WHERE id = :id', ['id' => end($sql)]);
        $hit = in_array(end($sql), array_column(R::shopsPage((string) $last['code'], 1, 100)['items'], 'id'), true);
        printf("%s  search reaches the alphabetically last shop (by its code)\n", $hit ? 'PASS' : 'FAIL'); $bad += $hit ? 0 : 1;
    }
}
Database::connection()->rollBack(); exit($bad > 0 ? 1 : 0);
PHP
}
