#!/usr/bin/env bash
# P24 STEP 6 — POST-DEPLOY SERVER CHECK, READ-ONLY. One DB connection; hashes/counts only.
#   bash tools/6_post_deploy_server_check.sh <backup-dir-from-step-2>
set -u
APP_ROOT="${APP_ROOT:-$HOME/domains/sadms.shop}"
PKG="$(cd "$(dirname "$0")/.." && pwd)"
BK="${1:?usage: 6_post_deploy_server_check.sh <backup dir>}"
fail=0
ok() { if [ "$2" = "yes" ]; then echo "PASS  $1"; else echo "FAIL  $1"; fail=1; fi; }
(cd "$APP_ROOT" && sed 's#  \./#  #' "$PKG/backend/DEPLOY_FILES.sha256" | sha256sum -c --quiet >/dev/null 2>&1) && ok "installed backend file = package" yes || ok "installed backend file = package" no
# every other src file must be unchanged (temporary files, not <(...): this host has no /dev/fd)
T1="$(mktemp)"; T2="$(mktemp)"
(cd "$APP_ROOT" && find src -type f -name '*.php' ! -path src/Http/Controllers/DashboardController.php | sort | xargs sha256sum) | sort -k2 > "$T1"
grep -v ' src/Http/Controllers/DashboardController.php$' "$PKG/backend/EXPECTED_PRODUCTION_SRC.sha256" | sort -k2 > "$T2"
changed=$(diff "$T1" "$T2" | grep -c '^[<>]'); rm -f "$T1" "$T2"
ok "all other src files unchanged (differences: $changed)" "$([ "$changed" = 0 ] && echo yes || echo no)"
[ "$(sha256sum "$APP_ROOT/public_html/index.html" | cut -c1-16)" = "77d24c99ee5b8b1b" ] && ok "live index.html = P24 77d24c99…" yes || ok "live index.html = P24 77d24c99…" no
miss=0; while read -r a; do [ -s "$APP_ROOT/public_html/$a" ] || miss=$((miss+1)); done < "$PKG/frontend/INDEX_REFERENCED_ASSETS.txt"
ok "entry assets present on disk (missing: $miss)" "$([ $miss = 0 ] && echo yes || echo no)"
removed=$(cd "$APP_ROOT/public_html" && cut -c67- "$BK/public_html_sha256_before.txt" | while read -r f; do [ -e "$f" ] || echo x; done | wc -l)
ok "no previously deployed public_html file removed ($removed)" "$([ "$removed" = 0 ] && echo yes || echo no)"
php -- "$APP_ROOT" "$BK/business_counts_before.tsv" <<'PHP'
<?php
[$_, $root, $before] = $argv; $env = [];
foreach (file("$root/.env", FILE_IGNORE_NEW_LINES) as $l) { if (preg_match('/^\s*([A-Z0-9_]+)\s*=\s*(.*)$/', $l, $m)) { $env[$m[1]] = trim($m[2], " \t\"'"); } }
$db = new PDO('mysql:host=' . ($env['DB_HOST'] ?? '127.0.0.1') . ';port=' . ($env['DB_PORT'] ?? '3306') . ';dbname=' . $env['DB_NAME'] . ';charset=utf8mb4', $env['DB_USER'], $env['DB_PASS'] ?? '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$p = fn ($l, $ok) => print(($ok ? 'PASS  ' : 'FAIL  ') . $l . "\n");
$one = fn ($s) => $db->query($s)->fetchColumn();
foreach (file($before, FILE_IGNORE_NEW_LINES) as $line) {
    [$t, $n] = explode("\t", $line);
    $now = (int) $one("SELECT COUNT(*) FROM `$t`");
    $p(sprintf('%-20s before %d, now %d (%s)', $t, $n, $now, $t === 'schema_migrations' ? 'must be unchanged' : 'may only grow through normal use'),
        $t === 'schema_migrations' ? $now === (int) $n : $now >= (int) $n);
}
PHP
[ $? -eq 0 ] || fail=1
echo "----"; [ $fail -eq 0 ] && echo "SERVER CHECK: ALL PASS" || { echo "SERVER CHECK: FAILED — consider rollback (tools/9_rollback.sh)"; exit 1; }
