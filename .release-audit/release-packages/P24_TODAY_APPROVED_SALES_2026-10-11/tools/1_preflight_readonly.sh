#!/usr/bin/env bash
# P24 STEP 1 — PREFLIGHT, READ-ONLY. Run on the server from the uploaded staging copy of this package:
#   cd ~/release_staging/P24_TODAY_APPROVED_SALES_2026-10-11 && bash tools/1_preflight_readonly.sh
# Writes nothing. One DB connection. Prints PASS/FAIL lines only (hashes and counts, no secrets or business values).
# Every line must be PASS before going on. Any FAIL = stop (production changed since the package was built).
set -u
APP_ROOT="${APP_ROOT:-$HOME/domains/sadms.shop}"
PKG="$(cd "$(dirname "$0")/.." && pwd)"
fail=0
ok() { if [ "$2" = "yes" ]; then echo "PASS  $1"; else echo "FAIL  $1"; fail=1; fi; }

# 1. Package integrity
( cd "$PKG" && sha256sum -c --quiet SHA256SUMS >/dev/null 2>&1 ) && ok "package checksums (SHA256SUMS)" yes || ok "package checksums (SHA256SUMS)" no

# 2. Live backend = the P22+P23 production state this package was built from (all 97 src files)
# (temporary files, not <(...): this host has no /dev/fd, so process substitution always fails there)
T1="$(mktemp)"; T2="$(mktemp)"
( cd "$APP_ROOT" && find src -type f -name '*.php' | sort | xargs sha256sum ) | sort -k2 > "$T1"
sort -k2 "$PKG/backend/EXPECTED_PRODUCTION_SRC.sha256" > "$T2"
cmp -s "$T1" "$T2" && ok "live src/ = expected baseline (97 files)" yes || ok "live src/ = expected baseline (97 files)" no
rm -f "$T1" "$T2"
[ "$(sha256sum "$APP_ROOT/src/Http/Controllers/DashboardController.php" | cut -c1-16)" = "ab02c1ebbd27c06e" ] && ok "live DashboardController.php = ab02c1eb…" yes || ok "live DashboardController.php = ab02c1eb…" no
[ "$(sha256sum "$APP_ROOT/src/routes.php" | cut -c1-16)" = "976d7b7318ae2927" ] && ok "live routes.php = 976d7b73… (unchanged by P24)" yes || ok "live routes.php = 976d7b73…" no

# 3. Live frontend = P22+P23 cd58d40b…
[ "$(sha256sum "$APP_ROOT/public_html/index.html" | cut -c1-16)" = "cd58d40b97eea253" ] && ok "live index.html = cd58d40b…" yes || ok "live index.html = cd58d40b…" no
new_assets=0; clash=0
while read -r sum file; do
  f="${file#./}"; [ "$f" = "index.html" ] && continue
  if [ -e "$APP_ROOT/public_html/$f" ]; then
    [ "$(sha256sum "$APP_ROOT/public_html/$f" | cut -d' ' -f1)" = "$sum" ] || clash=$((clash+1))
  else new_assets=$((new_assets+1)); fi
done < "$PKG/frontend/UPLOAD_FILES.sha256"
ok "frontend assets: $new_assets new (expected 60), 0 name clashes with different content" "$([ $clash -eq 0 ] && [ $new_assets -eq 60 ] && echo yes || echo no)"

# 4. PHP and disk
php -v | head -1 | grep -q 'PHP 8\.2\.' && ok "PHP 8.2 CLI" yes || ok "PHP 8.2 CLI" no
php -l "$PKG/backend/files/src/Http/Controllers/DashboardController.php" >/dev/null 2>&1 && ok "php -l DashboardController.php (package)" yes || ok "php -l DashboardController.php (package)" no
free_mb=$(df -Pm "$HOME" | awk 'NR==2{print $4}'); [ "${free_mb:-0}" -gt 1024 ] && ok "free disk > 1 GB (${free_mb} MB)" yes || ok "free disk > 1 GB (${free_mb} MB)" no

# 5. Database (one connection, read-only). The metric relies on orders.order_date being stored in UTC.
php -- "$APP_ROOT" <<'PHP'
<?php
$root = $argv[1]; $env = [];
foreach (file("$root/.env", FILE_IGNORE_NEW_LINES) as $l) { if (preg_match('/^\s*([A-Z0-9_]+)\s*=\s*(.*)$/', $l, $m)) { $env[$m[1]] = trim($m[2], " \t\"'"); } }
$db = new PDO('mysql:host=' . ($env['DB_HOST'] ?? '127.0.0.1') . ';port=' . ($env['DB_PORT'] ?? '3306') . ';dbname=' . $env['DB_NAME'] . ';charset=utf8mb4', $env['DB_USER'], $env['DB_PASS'] ?? '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$one = fn ($s) => $db->query($s)->fetchColumn();
$p = fn ($label, $ok) => print(($ok ? 'PASS  ' : 'FAIL  ') . $label . "\n");
$p('MariaDB 11.8, READ-COMMITTED', str_starts_with($one('SELECT VERSION()'), '11.8') && $one('SELECT @@transaction_isolation') === 'READ-COMMITTED');
$p('application connection time zone is UTC (NOW() = UTC_TIMESTAMP())', (int) $one('SELECT TIMESTAMPDIFF(MINUTE, UTC_TIMESTAMP(), NOW())') === 0);
$p('orders has placed_by_user_id, order_date, status, total_amount', (int) $one("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'orders' AND column_name IN ('placed_by_user_id','order_date','status','total_amount')") === 4);
$p('index ix_orders_exec (tenant_id, sales_executive_id, order_date) present', (int) $one("SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'orders' AND index_name = 'ix_orders_exec'") === 3);
$p('migration ledger has 30 rows (no migration in this release)', (int) $one('SELECT COUNT(*) FROM schema_migrations') === 30);
PHP
[ $? -eq 0 ] || fail=1
echo "----"; [ $fail -eq 0 ] && echo "PREFLIGHT: ALL PASS" || { echo "PREFLIGHT: FAILED — do not continue"; exit 1; }
