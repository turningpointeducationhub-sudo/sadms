#!/usr/bin/env bash
# P28a STEP 6 — POST-DEPLOY SERVER CHECK, READ-ONLY. One DB connection (read-only transaction); hashes/counts only.
#   bash tools/6_post_deploy_server_check.sh <backup-dir-from-step-2>
set -u
APP_ROOT="${APP_ROOT:-$HOME/domains/sadms.shop}"
PKG="$(cd "$(dirname "$0")/.." && pwd)"
BK="${1:?usage: 6_post_deploy_server_check.sh <backup dir>}"
fail=0
ok() { if [ "$2" = "yes" ]; then echo "PASS  $1"; else echo "FAIL  $1"; fail=1; fi; }
(cd "$APP_ROOT" && sed 's#  \./#  #' "$PKG/backend/DEPLOY_FILES.sha256" | sha256sum -c --quiet >/dev/null 2>&1) && ok "installed backend files = package (6)" yes || ok "installed backend files = package (6)" no
T1="$(mktemp)"; T2="$(mktemp)"
( cd "$APP_ROOT" && find src -type f -name '*.php' | sort | xargs sha256sum ) | sed 's#  \./#  #' | sort -k2 > "$T1"
sed 's#  \./#  #' "$PKG/backend/EXPECTED_SRC_AFTER_P28A.sha256" | sort -k2 > "$T2"
changed=$(diff "$T1" "$T2" | grep -c '^[<>]'); rm -f "$T1" "$T2"
ok "whole live src/ = expected after P28a (99 files; differences: $changed)" "$([ "$changed" = 0 ] && echo yes || echo no)"
leftover=$(find "$APP_ROOT/src" "$APP_ROOT/public_html" -maxdepth 3 -name '*.p28a.tmp' | wc -l)
ok "no staging leftovers (*.p28a.tmp: $leftover)" "$([ "$leftover" = 0 ] && echo yes || echo no)"
[ "$(sha256sum "$APP_ROOT/public_html/index.php" | cut -c1-16)" = "52bb17d4e96d2faf" ] && ok "public_html/index.php unchanged (52bb17d4…)" yes || ok "public_html/index.php unchanged (52bb17d4…)" no
want="$(grep '  \./index.html$' "$PKG/frontend/UPLOAD_FILES.sha256" | cut -c1-16)"
[ "$(sha256sum "$APP_ROOT/public_html/index.html" | cut -c1-16)" = "$want" ] && ok "live index.html = P28a $want…" yes || ok "live index.html = P28a $want…" no
miss=0; for a in $(grep -oE 'assets/[^"]+\.(js|css)' "$APP_ROOT/public_html/index.html" | sort -u); do [ -s "$APP_ROOT/public_html/$a" ] || miss=$((miss+1)); done
ok "entry assets present on disk (missing: $miss)" "$([ $miss = 0 ] && echo yes || echo no)"
removed=$(cd "$APP_ROOT/public_html" && cut -c67- "$BK/public_html_sha256_before.txt" | while read -r f; do [ -e "$f" ] || echo x; done | wc -l)
ok "no previously deployed public_html file removed ($removed)" "$([ "$removed" = 0 ] && echo yes || echo no)"
php -- "$APP_ROOT" "$BK/business_counts_before.tsv" "$BK/return_records_before.tsv" <<'PHP'
<?php
[$_, $root, $before, $retBefore] = $argv; $env = [];
foreach (file("$root/.env", FILE_IGNORE_NEW_LINES) as $l) { if (preg_match('/^\s*([A-Z0-9_]+)\s*=\s*(.*)$/', $l, $m)) { $env[$m[1]] = trim($m[2], " \t\"'"); } }
$db = new PDO('mysql:host=' . ($env['DB_HOST'] ?? '127.0.0.1') . ';port=' . ($env['DB_PORT'] ?? '3306') . ';dbname=' . $env['DB_NAME'] . ';charset=utf8mb4', $env['DB_USER'], $env['DB_PASS'] ?? '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->exec('SET SESSION TRANSACTION READ ONLY'); $db->beginTransaction();
$bad = 0;
$p = function ($l, $ok) use (&$bad) { print(($ok ? 'PASS  ' : 'FAIL  ') . $l . "\n"); $bad += $ok ? 0 : 1; };
foreach (file($before, FILE_IGNORE_NEW_LINES) as $line) {
    [$t, $n] = explode("\t", $line);
    $now = (int) $db->query("SELECT COUNT(*) FROM `$t`")->fetchColumn();
    $p(sprintf('%-28s before %d, now %d (%s)', $t, $n, $now, $t === 'schema_migrations' ? 'must be unchanged' : 'may only grow through normal use'),
        $t === 'schema_migrations' ? $now === (int) $n : $now >= (int) $n);
}
// Every return record that existed before the release is unchanged (new receipts after deployment are new rows).
$now = [];
foreach ($db->query("SELECT id, returned_qty, disposition, COALESCE(reversed_at,''), COALESCE(stock_movement_id,'') FROM delivery_rejection_returns ORDER BY id")->fetchAll(PDO::FETCH_NUM) as $r) {
    $now[$r[0]] = implode("\t", $r);
}
$old = array_filter(file($retBefore, FILE_IGNORE_NEW_LINES), 'strlen');
$same = count(array_filter($old, fn ($l) => ($now[explode("\t", $l)[0]] ?? null) === $l));
$p(sprintf('existing return records unchanged (%d of %d)', $same, count($old)), $same === count($old));
$db->rollBack();
exit($bad > 0 ? 1 : 0);
PHP
[ $? -eq 0 ] || fail=1
echo "----"; [ $fail -eq 0 ] && echo "SERVER CHECK: ALL PASS" || { echo "SERVER CHECK: FAILED — consider rollback (tools/9_rollback.sh)"; exit 1; }
