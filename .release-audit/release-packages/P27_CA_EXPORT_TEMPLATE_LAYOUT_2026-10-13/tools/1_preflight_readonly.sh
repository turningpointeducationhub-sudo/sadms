#!/usr/bin/env bash
# P27 STEP 1 — PREFLIGHT, READ-ONLY. Run on the server from the uploaded staging copy of this package:
#   cd ~/release_staging/P27_CA_EXPORT_TEMPLATE_LAYOUT_2026-10-13 && bash tools/1_preflight_readonly.sh
# Writes nothing. One DB connection. Prints PASS/FAIL/INFO lines only (hashes and counts, no secrets, no names).
# Every PASS/FAIL line must be PASS before going on. Any FAIL = stop (production changed since the package was built).
set -u
APP_ROOT="${APP_ROOT:-$HOME/domains/sadms.shop}"
PKG="$(cd "$(dirname "$0")/.." && pwd)"
fail=0
ok() { if [ "$2" = "yes" ]; then echo "PASS  $1"; else echo "FAIL  $1"; fail=1; fi; }

( cd "$PKG" && sha256sum -c --quiet SHA256SUMS >/dev/null 2>&1 ) && ok "package checksums (SHA256SUMS)" yes || ok "package checksums (SHA256SUMS)" no

# Live backend = the deployed state after P26 (P24's 97 src files with P25's 2 and P26's 5 replaced). Temporary files,
# not <(...): no /dev/fd on this host.
T1="$(mktemp)"; T2="$(mktemp)"
( cd "$APP_ROOT" && find src -type f -name '*.php' | sort | xargs sha256sum ) | sort -k2 > "$T1"
sort -k2 "$PKG/backend/EXPECTED_PRODUCTION_SRC.sha256" > "$T2"
cmp -s "$T1" "$T2" && ok "live src/ = deployed P26 state (97 files)" yes || ok "live src/ = deployed P26 state (97 files)" no
rm -f "$T1" "$T2"
# The three files this package replaces
while read -r sum file; do
  f="${file#./}"
  [ "$(sha256sum "$APP_ROOT/$f" | cut -d' ' -f1)" = "$sum" ] && ok "live $f = baseline ${sum:0:16}…" yes || ok "live $f = baseline ${sum:0:16}…" no
done < "$PKG/backend/BASELINE_FILES.sha256"
[ "$(sha256sum "$APP_ROOT/public_html/index.php" | cut -c1-16)" = "52bb17d4e96d2faf" ] && ok "live public_html/index.php = P25 52bb17d4… (not touched by P27)" yes || ok "live public_html/index.php = P25 52bb17d4… (not touched by P27)" no

# Live frontend = deployed P26 build 8d4902b0…; new assets must not clash with any existing file of a different content
[ "$(sha256sum "$APP_ROOT/public_html/index.html" | cut -c1-16)" = "8d4902b0f8dbc67b" ] && ok "live index.html = P26 8d4902b0…" yes || ok "live index.html = P26 8d4902b0…" no
expect_new=$(grep -c . "$PKG/frontend/NEW_ASSETS.txt"); new_assets=0; clash=0
while read -r sum file; do
  f="${file#./}"; [ "$f" = "index.html" ] && continue
  if [ -e "$APP_ROOT/public_html/$f" ]; then
    [ "$(sha256sum "$APP_ROOT/public_html/$f" | cut -d' ' -f1)" = "$sum" ] || clash=$((clash+1))
  else new_assets=$((new_assets+1)); fi
done < "$PKG/frontend/UPLOAD_FILES.sha256"
ok "frontend assets: $new_assets new (expected $expect_new), 0 name clashes with different content" "$([ $clash -eq 0 ] && [ $new_assets -eq $expect_new ] && echo yes || echo no)"

php -v | head -1 | grep -q 'PHP 8\.2\.' && ok "PHP 8.2 CLI" yes || ok "PHP 8.2 CLI" no
for f in $(cut -c67- "$PKG/backend/DEPLOY_FILES.sha256" | sed 's#^\./##'); do
  php -l "$PKG/backend/files/$f" >/dev/null 2>&1 && ok "php -l $f (package)" yes || ok "php -l $f (package)" no
done
[ -f "$APP_ROOT/vendor/phpoffice/phpspreadsheet/src/PhpSpreadsheet/Worksheet/ColumnDimension.php" ] && ok "PhpSpreadsheet present in vendor/ (column widths)" yes || ok "PhpSpreadsheet present in vendor/ (column widths)" no
free_mb=$(df -Pm "$HOME" | awk 'NR==2{print $4}'); [ "${free_mb:-0}" -gt 1024 ] && ok "free disk > 1 GB (${free_mb} MB)" yes || ok "free disk > 1 GB (${free_mb} MB)" no

php -- "$APP_ROOT" <<'PHP'
<?php
$root = $argv[1]; $env = [];
foreach (file("$root/.env", FILE_IGNORE_NEW_LINES) as $l) { if (preg_match('/^\s*([A-Z0-9_]+)\s*=\s*(.*)$/', $l, $m)) { $env[$m[1]] = trim($m[2], " \t\"'"); } }
$db = new PDO('mysql:host=' . ($env['DB_HOST'] ?? '127.0.0.1') . ';port=' . ($env['DB_PORT'] ?? '3306') . ';dbname=' . $env['DB_NAME'] . ';charset=utf8mb4', $env['DB_USER'], $env['DB_PASS'] ?? '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$one = fn ($s) => $db->query($s)->fetchColumn();
$bad = 0; // any FAIL line makes this block exit 1, so the summary below cannot say ALL PASS
$p = function ($label, $ok) use (&$bad) { print(($ok ? 'PASS  ' : 'FAIL  ') . $label . "\n"); $bad += $ok ? 0 : 1; };
$p('ca_export_batches and ca_export_batch_invoices present',
   (int) $one("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name IN ('ca_export_batches','ca_export_batch_invoices')") === 2);
$len = (int) $one("SELECT character_maximum_length FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'ca_export_batches' AND column_name = 'profile_version'");
$p("ca_export_batches.profile_version holds the new version string (52 chars; column $len)", $len >= 52);
$p('migration ledger has 30 rows (no migration in this release)', (int) $one('SELECT COUNT(*) FROM schema_migrations') === 30);
$n = (int) $one('SELECT COUNT(*) FROM ca_export_batches');
$intact = (int) $one('SELECT COUNT(*) FROM ca_export_batches WHERE file_sha256 = SHA2(file_content, 256) AND file_bytes = LENGTH(file_content)');
$p("every saved batch file matches its stored checksum ($intact of $n)", $intact === $n);
foreach ($db->query('SELECT profile_version, COUNT(*) FROM ca_export_batches GROUP BY profile_version ORDER BY profile_version')->fetchAll(PDO::FETCH_NUM) as [$v, $c]) {
    print("INFO  saved batches with profile $v: $c (kept byte-for-byte)\n");
}
exit($bad > 0 ? 1 : 0);
PHP
[ $? -eq 0 ] || fail=1
echo "----"; [ $fail -eq 0 ] && echo "PREFLIGHT: ALL PASS" || { echo "PREFLIGHT: FAILED — do not continue"; exit 1; }
