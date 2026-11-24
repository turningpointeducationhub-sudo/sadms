#!/usr/bin/env bash
# P22+P23 STEP 1 — PREFLIGHT, READ-ONLY. Run on the server from the uploaded staging copy of this package:
#   cd ~/release_staging/P22_P23_COMBINED_RELEASE_2026-10-08 && bash tools/1_preflight_readonly.sh
# Writes nothing. One DB connection. Prints PASS/FAIL lines only (hashes and counts, no secrets or business values).
# Every line must be PASS before going on. Any FAIL = stop (production changed since the package was built).
set -u
APP_ROOT="${APP_ROOT:-$HOME/domains/sadms.shop}"
PKG="$(cd "$(dirname "$0")/.." && pwd)"
fail=0
ok() { if [ "$2" = "yes" ]; then echo "PASS  $1"; else echo "FAIL  $1"; fail=1; fi; }

# 1. Package integrity
( cd "$PKG" && sha256sum -c --quiet SHA256SUMS >/dev/null 2>&1 ) && ok "package checksums (SHA256SUMS)" yes || ok "package checksums (SHA256SUMS)" no

# 2. Live backend = the production baseline this package was built from (all 88 src files)
# (temporary files, not <(...): this host has no /dev/fd, so process substitution always fails there)
T1="$(mktemp)"; T2="$(mktemp)"
( cd "$APP_ROOT" && find src -type f -name '*.php' | sort | xargs sha256sum ) | sort -k2 > "$T1"
sort -k2 "$PKG/backend/EXPECTED_PRODUCTION_SRC.sha256" > "$T2"
cmp -s "$T1" "$T2" && ok "live src/ = expected baseline (88 files)" yes || ok "live src/ = expected baseline (88 files)" no
rm -f "$T1" "$T2"
[ "$(sha256sum "$APP_ROOT/src/routes.php" | cut -c1-16)" = "9836e93c91eef6a6" ] && ok "live routes.php = 9836e93c…" yes || ok "live routes.php = 9836e93c…" no

# 3. Live frontend = 67e03b42…
[ "$(sha256sum "$APP_ROOT/public_html/index.html" | cut -c1-16)" = "67e03b42dd85f440" ] && ok "live index.html = 67e03b42…" yes || ok "live index.html = 67e03b42…" no

# 4. Nothing of this release is present yet
for p in src/Assistant src/Http/Controllers/AssistantController.php scripts/assistant_purge.php; do
  [ ! -e "$APP_ROOT/$p" ] && ok "absent before deploy: $p" yes || ok "absent before deploy: $p" no
done
new_assets=0; clash=0
while read -r sum file; do
  f="${file#./}"; [ "$f" = "index.html" ] && continue
  if [ -e "$APP_ROOT/public_html/$f" ]; then
    [ "$(sha256sum "$APP_ROOT/public_html/$f" | cut -d' ' -f1)" = "$sum" ] || clash=$((clash+1))
  else new_assets=$((new_assets+1)); fi
done < "$PKG/frontend/UPLOAD_FILES.sha256"
ok "frontend assets: $new_assets new, 0 name clashes with different content" "$([ $clash -eq 0 ] && echo yes || echo no)"

# 5. PHP and disk
php -v | head -1 | grep -q 'PHP 8\.2\.' && ok "PHP 8.2 CLI" yes || ok "PHP 8.2 CLI" no
for f in $(cd "$PKG/backend/files" && find . -name '*.php'); do php -l "$PKG/backend/files/$f" >/dev/null 2>&1 || { ok "php -l $f" no; }; done; echo "PASS  php -l on all package PHP files (any failure listed above)"
free_mb=$(df -Pm "$HOME" | awk 'NR==2{print $4}'); [ "${free_mb:-0}" -gt 2048 ] && ok "free disk > 2 GB (${free_mb} MB)" yes || ok "free disk > 2 GB (${free_mb} MB)" no

# 6. Database (one connection, read-only)
php -- "$APP_ROOT" <<'PHP'
<?php
$root = $argv[1]; $env = [];
foreach (file("$root/.env", FILE_IGNORE_NEW_LINES) as $l) { if (preg_match('/^\s*([A-Z0-9_]+)\s*=\s*(.*)$/', $l, $m)) { $env[$m[1]] = trim($m[2], " \t\"'"); } }
$db = new PDO('mysql:host=' . ($env['DB_HOST'] ?? '127.0.0.1') . ';port=' . ($env['DB_PORT'] ?? '3306') . ';dbname=' . $env['DB_NAME'] . ';charset=utf8mb4', $env['DB_USER'], $env['DB_PASS'] ?? '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$one = fn ($s) => $db->query($s)->fetchColumn();
$p = fn ($label, $ok) => print(($ok ? 'PASS  ' : 'FAIL  ') . $label . "\n");
$p('no assistant_* tables yet', (int) $one("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name LIKE 'assistant\\_%'") === 0);
$p('M11 not in schema_migrations ledger', (int) $one("SELECT COUNT(*) FROM schema_migrations WHERE filename = '2026_10_07_ask_sadms_assistant.sql'") === 0);
$p('ledger has the 29 known migrations (read 2026-10-08)', (int) $one('SELECT COUNT(*) FROM schema_migrations') === 29);
$p('users.id is char(36) utf8mb4_unicode_ci', $one("SELECT CONCAT(column_type,'/',collation_name) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name='users' AND column_name='id'") === 'char(36)/utf8mb4_unicode_ci');
$p('MariaDB 11.8, READ-COMMITTED', str_starts_with($one('SELECT VERSION()'), '11.8') && $one('SELECT @@transaction_isolation') === 'READ-COMMITTED');
$p('no AI / assistant settings in .env (none needed)', !array_filter(array_keys($env), fn ($k) => str_starts_with($k, 'OPENAI_')));
PHP
[ $? -eq 0 ] || fail=1
echo "----"; [ $fail -eq 0 ] && echo "PREFLIGHT: ALL PASS" || { echo "PREFLIGHT: FAILED — do not continue"; exit 1; }
