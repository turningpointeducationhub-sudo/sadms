#!/usr/bin/env bash
# P29 STEP 1 — PREFLIGHT, READ-ONLY. Fresh comparison of the server with the deployed P28d state (src/ 102 files, routes.php
# 6f0b080e…, index.html a8335be9…, M14 / ledger 33). Changes nothing.
#   cd ~/release_staging/P29_SHOP_ORDER_REPORT_2026-10-23 && bash tools/1_preflight_readonly.sh
set -u
. "$(dirname "$0")/_p29.sh"
( cd "$PKG" && sha256sum -c --quiet SHA256SUMS >/dev/null 2>&1 ) && ok "package checksums (SHA256SUMS)" yes || ok "package checksums (SHA256SUMS)" no
n=$(src_diff "$PKG/backend/EXPECTED_PRODUCTION_SRC.sha256"); ok "live src/ = deployed P28d state (102 files; differences: $n)" "$([ "$n" = 0 ] && echo yes || echo no)"
while read -r sum file; do f="${file#./}"
  [ "$(sha256sum "$APP_ROOT/$f" | cut -d' ' -f1)" = "$sum" ] && ok "live $f = P28d baseline ${sum:0:16}…" yes || ok "live $f = P28d baseline ${sum:0:16}…" no
done < "$PKG/backend/BASELINE_FILES.sha256"
for f in $NEW_FILES; do [ ! -e "$APP_ROOT/$f" ] && ok "new file $f not present yet" yes || ok "new file $f not present yet" no; done
[ "$(h16 "$PUB/index.php")" = "52bb17d4e96d2faf" ] && ok "live public_html/index.php = P25 52bb17d4… (not touched)" yes || ok "live public_html/index.php = P25 52bb17d4… (not touched)" no
live="$(h16 "$PUB/index.html")"; ok "live index.html = P28d $OLD_INDEX… (found $live…)" "$([ "$live" = "$OLD_INDEX" ] && echo yes || echo no)"
new=0; clash=0
while read -r sum file; do f="${file#./}"; [ "$f" = index.html ] && continue
  if [ -e "$PUB/$f" ]; then [ "$(sha256sum "$PUB/$f" | cut -d' ' -f1)" = "$sum" ] || clash=$((clash+1)); else new=$((new+1)); fi
done < "$PKG/frontend/UPLOAD_FILES.sha256"
ok "frontend assets: $new to add, $clash name clashes with different content" "$([ "$clash" = 0 ] && echo yes || echo no)"
PHPV="$(php -r 'echo PHP_VERSION;')"; [ "${PHPV%.*}" = "8.2" ] && ok "PHP 8.2.x CLI ($PHPV; local tests 8.2.33 and 8.5.9)" yes || ok "PHP 8.2.x CLI ($PHPV)" no
for f in $(cut -c67- "$PKG/backend/DEPLOY_FILES.sha256" | sed 's#^\./##'); do php -l "$PKG/backend/files/$f" >/dev/null 2>&1 && ok "php -l $f (package)" yes || ok "php -l $f (package)" no; done
[ -f "$APP_ROOT/vendor/autoload.php" ] && [ -d "$APP_ROOT/vendor/phpoffice/phpspreadsheet" ] && ok "PhpSpreadsheet present in vendor/ (Excel downloads; no new dependency)" yes || ok "PhpSpreadsheet present in vendor/" no
free=$(df -Pm "$HOME" | awk 'NR==2{print $4}'); ok "free disk > 1 GB ($free MB)" "$([ "${free:-0}" -gt 1024 ] && echo yes || echo no)"
for r in $P29_ROUTES; do c=$(http_code "$SITE_URL/api/v1$r"); ok "P29 route $r not live yet (HTTP $c, expect 404)" "$([ "$c" = 404 ] && echo yes || echo no)"; done
php -- "$APP_ROOT" <<'PHP'
<?php
$e = []; foreach (file($argv[1] . '/.env', FILE_IGNORE_NEW_LINES) as $l) { if (preg_match('/^\s*([A-Z0-9_]+)\s*=\s*(.*)$/', $l, $m)) { $e[$m[1]] = trim($m[2], " \t\"'"); } }
$db = new PDO('mysql:host=' . ($e['DB_HOST'] ?? '127.0.0.1') . ';port=' . ($e['DB_PORT'] ?? '3306') . ';dbname=' . $e['DB_NAME'] . ';charset=utf8mb4', $e['DB_USER'], $e['DB_PASS'] ?? '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->exec('SET SESSION TRANSACTION READ ONLY'); $db->beginTransaction();
$one = fn ($s) => $db->query($s)->fetchColumn(); $bad = 0;
$p = function ($l, $ok) use (&$bad) { print(($ok ? 'PASS  ' : 'FAIL  ') . $l . "\n"); $bad += $ok ? 0 : 1; };
$p('migration ledger has 33 rows with M14 (P28d) applied — P29 adds no migration', (int) $one('SELECT COUNT(*) FROM schema_migrations') === 33
    && (int) $one("SELECT COUNT(*) FROM schema_migrations WHERE filename = '2026_10_22_trip_loading_confirmation.sql'") === 1);
$need = ['orders' => ['id','tenant_id','retailer_id','sales_executive_id','placed_by_user_id','order_number','status','source','order_date','subtotal','discount_amount','taxable_amount','cgst_amount','sgst_amount','igst_amount','cess_amount','round_off','total_amount','item_count','cancelled_at','deleted_at'],
    'order_items' => ['id','order_id','product_name','sku','hsn_code','unit_code','quantity','unit_price','mrp','discount_percent','discount_amount','taxable_amount','tax_rate','cess_rate','cgst_amount','sgst_amount','igst_amount','cess_amount','line_total','is_free_item','created_at'],
    'retailers' => ['id','tenant_id','shop_name','code','owner_name','is_active','deleted_at'], 'sales_executives' => ['id','user_id','employee_code'],
    'users' => ['id','name'], 'tenants' => ['id','name','legal_name']];
$missing = [];
foreach ($need as $t => $cols) { $have = $db->query("SELECT column_name FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = '$t'")->fetchAll(PDO::FETCH_COLUMN);
    foreach ($cols as $c) { if (!in_array($c, $have, true)) { $missing[] = "$t.$c"; } } }
$p('every column the report reads exists (' . ($missing === [] ? 'none missing' : implode(', ', $missing)) . ')', $missing === []);
$p("orders.status values = the 8 the report lists", $one("SELECT column_type FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'orders' AND column_name = 'status'") === "enum('PENDING','APPROVED','PACKED','DISPATCHED','OUT_FOR_DELIVERY','DELIVERED','CANCELLED','REJECTED')");
$p('index ix_orders_retailer (tenant_id, retailer_id, order_date) present — no new index needed', $one("SELECT GROUP_CONCAT(column_name ORDER BY seq_in_index) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'orders' AND index_name = 'ix_orders_retailer'") === 'tenant_id,retailer_id,order_date');
$p("users.role has no separate Admin role (report = SUPER_ADMIN only)", $one("SELECT column_type FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'users' AND column_name = 'role'") === "enum('SUPER_ADMIN','SALES_EXECUTIVE','RETAILER','DRIVER')");
$db->rollBack(); exit($bad > 0 ? 1 : 0);
PHP
[ $? -eq 0 ] || fail=1
echo "----"; [ $fail = 0 ] && echo "PREFLIGHT: ALL PASS" || { echo "PREFLIGHT: FAILED — do not continue"; exit 1; }
