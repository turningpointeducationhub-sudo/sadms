#!/usr/bin/env bash
# P27 STEP 6 — POST-DEPLOY SERVER CHECK, READ-ONLY. One DB connection; hashes/counts only.
#   bash tools/6_post_deploy_server_check.sh <backup-dir-from-step-2>
set -u
APP_ROOT="${APP_ROOT:-$HOME/domains/sadms.shop}"
PKG="$(cd "$(dirname "$0")/.." && pwd)"
BK="${1:?usage: 6_post_deploy_server_check.sh <backup dir>}"
fail=0
ok() { if [ "$2" = "yes" ]; then echo "PASS  $1"; else echo "FAIL  $1"; fail=1; fi; }
(cd "$APP_ROOT" && sed 's#  \./#  #' "$PKG/backend/DEPLOY_FILES.sha256" | sha256sum -c --quiet >/dev/null 2>&1) && ok "installed backend files = package (3)" yes || ok "installed backend files = package (3)" no
T1="$(mktemp)"; T2="$(mktemp)"; X="$(mktemp)"
cut -c67- "$PKG/backend/DEPLOY_FILES.sha256" | sed 's#^\./##' > "$X"
(cd "$APP_ROOT" && find src -type f -name '*.php' | sort | grep -v -x -F -f "$X" | xargs sha256sum) | sort -k2 > "$T1"
grep -v -F -f "$X" "$PKG/backend/EXPECTED_PRODUCTION_SRC.sha256" | sort -k2 > "$T2"
changed=$(diff "$T1" "$T2" | grep -c '^[<>]'); rm -f "$T1" "$T2" "$X"
ok "all other src files unchanged (differences: $changed)" "$([ "$changed" = 0 ] && echo yes || echo no)"
leftover=$(find "$APP_ROOT/src" "$APP_ROOT/public_html" -maxdepth 3 -name '*.p27.tmp' | wc -l)
ok "no staging leftovers (*.p27.tmp: $leftover)" "$([ "$leftover" = 0 ] && echo yes || echo no)"
want="$(grep '  \./index.html$' "$PKG/frontend/UPLOAD_FILES.sha256" | cut -c1-16)"
[ "$(sha256sum "$APP_ROOT/public_html/index.html" | cut -c1-16)" = "$want" ] && ok "live index.html = P27 $want…" yes || ok "live index.html = P27 $want…" no
miss=0; for a in $(grep -oE 'assets/[^"]+\.(js|css)' "$APP_ROOT/public_html/index.html" | sort -u); do [ -s "$APP_ROOT/public_html/$a" ] || miss=$((miss+1)); done
ok "entry assets present on disk (missing: $miss)" "$([ $miss = 0 ] && echo yes || echo no)"
removed=$(cd "$APP_ROOT/public_html" && cut -c67- "$BK/public_html_sha256_before.txt" | while read -r f; do [ -e "$f" ] || echo x; done | wc -l)
ok "no previously deployed public_html file removed ($removed)" "$([ "$removed" = 0 ] && echo yes || echo no)"
php -- "$APP_ROOT" "$BK/business_counts_before.tsv" "$BK/ca_batches_before.tsv" <<'PHP'
<?php
[$_, $root, $before, $batchesBefore] = $argv; $env = [];
foreach (file("$root/.env", FILE_IGNORE_NEW_LINES) as $l) { if (preg_match('/^\s*([A-Z0-9_]+)\s*=\s*(.*)$/', $l, $m)) { $env[$m[1]] = trim($m[2], " \t\"'"); } }
$db = new PDO('mysql:host=' . ($env['DB_HOST'] ?? '127.0.0.1') . ';port=' . ($env['DB_PORT'] ?? '3306') . ';dbname=' . $env['DB_NAME'] . ';charset=utf8mb4', $env['DB_USER'], $env['DB_PASS'] ?? '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$bad = 0; // any FAIL line makes this block exit 1, so the summary below cannot say ALL PASS
$p = function ($l, $ok) use (&$bad) { print(($ok ? 'PASS  ' : 'FAIL  ') . $l . "\n"); $bad += $ok ? 0 : 1; };
foreach (file($before, FILE_IGNORE_NEW_LINES) as $line) {
    [$t, $n] = explode("\t", $line);
    $now = (int) $db->query("SELECT COUNT(*) FROM `$t`")->fetchColumn();
    $p(sprintf('%-24s before %d, now %d (%s)', $t, $n, $now, $t === 'schema_migrations' ? 'must be unchanged' : 'may only grow through normal use'),
        $t === 'schema_migrations' ? $now === (int) $n : $now >= (int) $n);
}
// Every batch saved before the release: identical row fingerprint and identical stored file.
$now = [];
foreach ($db->query('SELECT id, batch_number, profile_version, file_sha256, SHA2(file_content,256), file_bytes, invoice_count, line_count, total_invoice_value, total_taxable_value FROM ca_export_batches ORDER BY id')->fetchAll(PDO::FETCH_NUM) as $r) {
    $now[$r[0]] = implode("\t", $r);
}
$old = array_filter(file($batchesBefore, FILE_IGNORE_NEW_LINES), 'strlen');
$same = count(array_filter($old, fn ($l) => ($now[explode("\t", $l)[0]] ?? null) === $l));
$p(sprintf('saved CA export batches unchanged, files byte-identical (%d of %d)', $same, count($old)), $same === count($old));
exit($bad > 0 ? 1 : 0);
PHP
[ $? -eq 0 ] || fail=1
echo "----"; [ $fail -eq 0 ] && echo "SERVER CHECK: ALL PASS" || { echo "SERVER CHECK: FAILED — consider rollback (tools/9_rollback.sh)"; exit 1; }
