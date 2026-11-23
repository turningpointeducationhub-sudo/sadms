# P29b shared helpers (sourced by the tools; never run on its own). P29b = mobile save safety: submission keys on
# "Place order" / "Create retailer" (M15 + 3 backend files), clear messages for an uncertain outcome, error screen wording
# — on top of the deployed P28d + P29 + P29a. Browser translation is NOT blocked (see MANIFEST §7).
APP_ROOT="${APP_ROOT:-$HOME/domains/sadms.shop}"
PKG="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
PUB="$APP_ROOT/public_html"
SITE_URL="${SITE_URL:-https://sadms.shop}"
fail=0
ok() { if [ "$2" = "yes" ]; then echo "PASS  $1"; else echo "FAIL  $1"; fail=1; fi; }
h16() { sha256sum "$1" | cut -c1-16; }
# install order: OrderService first (the P29a controller keeps working with it: create() only gained an optional last
# parameter, findSubmission() is new), then OrderController, then RetailerController. routes.php is NOT touched.
MODIFIED="src/Domain/OrderService.php src/Http/Controllers/OrderController.php src/Http/Controllers/RetailerController.php"
ROUTES_SHA=05dd55a220d8fd9131d2c8bc98a00de50bc014cfdca79be9be86c3c1f9f18b81
M15=2026_10_23_submission_keys
LEDGER_BEFORE=33
NEW_INDEX="$(grep '  \./index.html$' "$PKG/frontend/UPLOAD_FILES.sha256" | cut -c1-16)"
# the one live frontend P29b is built on: P29a (18aa5353…)
OLD_INDEX="$(cut -c1-16 "$PKG/frontend/LIVE_INDEX_BEFORE_REQUIRED.txt")"
# write routes P29b changes, and existing routes that must keep answering: signed out, each answers 401
CHECK_ROUTES="/orders /retailers /reports/shop-orders/shops /vehicle-plans/00000000-0000-4000-8000-000000000000/loading-checks"
ROUTE_ROUNDS="${ROUTE_ROUNDS:-5}"; ROUTE_INTERVAL="${ROUTE_INTERVAL:-2}"; ROUTE_TIMEOUT="${ROUTE_TIMEOUT:-180}"
COUNTS_SQL="SELECT 'orders',COUNT(*) FROM orders UNION ALL SELECT 'order_items',COUNT(*) FROM order_items UNION ALL SELECT 'retailers',COUNT(*) FROM retailers UNION ALL SELECT 'retailer_addresses',COUNT(*) FROM retailer_addresses UNION ALL SELECT 'invoices',COUNT(*) FROM invoices UNION ALL SELECT 'payments',COUNT(*) FROM payments UNION ALL SELECT 'stock_movements',COUNT(*) FROM stock_movements UNION ALL SELECT 'schema_migrations',COUNT(*) FROM schema_migrations"
# whole live src/ (PHP files) against an expected list; prints the number of differences
src_diff() { local a b n; a="$(mktemp)"; b="$(mktemp)"
  ( cd "$APP_ROOT" && find src -type f -name '*.php' | sort | xargs sha256sum ) | sed 's#  \./#  #' | sort -k2 > "$a"
  sed 's#  \./#  #' "$1" | sort -k2 > "$b"; n=$(diff "$a" "$b" | grep -c '^[<>]'); rm -f "$a" "$b"; echo "$n"; }
envval() { grep -E "^$1=" "$APP_ROOT/.env" | tail -1 | cut -d= -f2- | sed -e 's/^[[:space:]]*//' -e 's/[[:space:]]*$//' -e "s/^[\"']//" -e "s/[\"']\$//"; }
dbcnf() { local c; c="$(mktemp)"; { echo "[client]"; echo "host=$(envval DB_HOST)"; p="$(envval DB_PORT)"; [ -n "$p" ] && echo "port=$p"; echo "user=$(envval DB_USER)"; echo "password=$(envval DB_PASS)"; [ "${SIM_SKIP_SSL:-0}" = 1 ] && echo "skip-ssl"; } > "$c"; chmod 600 "$c"; echo "$c"; }
# The Hostinger CDN (hcdn) intermittently answers with a 307 redirect to the SAME URL; such a self-redirect is retried
# (at most 3 times, 1 s apart). A redirect anywhere else is never followed and is reported as it is.
http_get() { local tmp code red n=0 method="${2:-GET}"; tmp="$(mktemp)"
  while :; do read -r code red <<<"$(curl -s -X "$method" -o "$tmp" -w '%{http_code} %{redirect_url}' --max-time 20 -H 'Content-Type: application/json' $( [ "$method" = POST ] && echo "--data {}" ) "$1")"
    if [ "$code" = 307 ] && [ "$red" = "$1" ] && [ $n -lt 3 ]; then n=$((n+1)); sleep 1; continue; fi; break; done
  echo "$code $(sha256sum "$tmp" | cut -d' ' -f1)"; rm -f "$tmp"; }
http_code() { http_get "$1" "${2:-GET}" | cut -d' ' -f1; }
http_diag() { local h b n=0 code red; h="$(mktemp)"; b="$(mktemp)"
  while :; do read -r code red <<<"$(curl -s -D "$h" -o "$b" -w '%{http_code} %{redirect_url}' --max-time 20 "$1")"
    if [ "$code" = 307 ] && [ "$red" = "$1" ] && [ $n -lt 3 ]; then n=$((n+1)); sleep 1; continue; fi; break; done
  printf 'DIAG  %s %s | status %s (after %s self-redirect(s)) | php %s | %s | body: %s\n' "$(date -u +%H:%M:%SZ)" "${1#"$SITE_URL"}" \
    "$code" "$n" "$(grep -qi '^x-powered-by:' "$h" && echo yes || echo no)" \
    "$(grep -iE '^(age|cache-control|x-hcdn-cache[^:]*|x-cache[^:]*|x-hcdn-request-id|location):' "$h" | tr -d '\r' | tr '\n' ' ')" \
    "$(head -c 160 "$b" | tr -d '\r\n')"; rm -f "$h" "$b"; }
# every CHECK_ROUTE answers 401 signed out (GET for the report/loading routes, POST for /orders and /retailers)
routes_401() { local bad="" r m c; for r in $CHECK_ROUTES; do m=GET; case "$r" in /orders|/retailers) m=POST;; esac
  c=$(http_code "$SITE_URL/api/v1$r" "$m"); [ "$c" = 401 ] || bad="$bad $m:$r=$c"; done; echo "$bad"; }
# READ-ONLY server-side check of the INSTALLED code + schema (PHP CLI on the live src/, READ ONLY transaction): the P29b
# methods exist with the expected signatures, M15 columns + unique indexes exist, and a lookup of an unused key through the
# installed OrderService::findSubmission() answers null for every company (the code path runs against the live schema).
code_check() {
php -- "$APP_ROOT" <<'PHP'
<?php
$root = $argv[1];
require "$root/src/autoload.php";
use App\Core\Auth; use App\Core\Database; use App\Domain\OrderService;
Database::run('SET SESSION TRANSACTION READ ONLY'); Database::connection()->beginTransaction(); $bad = 0;
$p = function (string $l, bool $ok) use (&$bad): void { print(($ok ? 'PASS  ' : 'FAIL  ') . $l . "\n"); $bad += $ok ? 0 : 1; };
$p('installed OrderService has findSubmission()', method_exists(OrderService::class, 'findSubmission'));
$create = new ReflectionMethod(OrderService::class, 'create');
$p('installed OrderService::create() takes the optional submission key (5 parameters, last optional)', $create->getNumberOfParameters() === 5 && $create->getNumberOfRequiredParameters() === 4);
$p('installed RetailerController has findSubmission()', method_exists(\App\Http\Controllers\RetailerController::class, 'findSubmission'));
$cols = (int) Database::scalar("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND COLUMN_NAME = 'submission_key' AND TABLE_NAME IN ('orders','retailers') AND IS_NULLABLE = 'YES'");
$p("M15 columns orders/retailers.submission_key present ($cols/2)", $cols === 2);
$idx = (int) Database::scalar("SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND NON_UNIQUE = 0 AND INDEX_NAME IN ('uq_orders_submission','uq_retailers_submission')");
$p("M15 unique indexes (tenant_id, submission_key) present ($idx/4 index columns)", $idx === 4);
foreach (Database::select('SELECT id, name FROM tenants ORDER BY name') as $t) {
    Auth::set(['id' => 'p29b-code-check', 'tenant_id' => $t['id'], 'role' => 'SUPER_ADMIN']);
    $r = OrderService::findSubmission('00000000-0000-4000-8000-000000000000', '00000000-0000-4000-8000-000000000000', []);
    $p("company '{$t['name']}': an unused key finds nothing (installed code runs on the live schema)", $r === null);
}
$k = (int) Database::scalar('SELECT (SELECT COUNT(*) FROM orders WHERE submission_key IS NOT NULL) + (SELECT COUNT(*) FROM retailers WHERE submission_key IS NOT NULL)');
print("INFO  orders/retailers saved with a submission key so far: $k (0 until a P29b page is used)\n");
Database::connection()->rollBack(); exit($bad > 0 ? 1 : 0);
PHP
}
