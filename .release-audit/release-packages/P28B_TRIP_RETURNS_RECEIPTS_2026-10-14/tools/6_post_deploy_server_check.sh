#!/usr/bin/env bash
# P28b STEP 6 — POST-DEPLOY SERVER CHECK, READ-ONLY. One DB connection (read-only transaction); hashes/counts only.
#   bash tools/6_post_deploy_server_check.sh <backup-dir-from-step-2>
set -u
APP_ROOT="${APP_ROOT:-$HOME/domains/sadms.shop}"
PKG="$(cd "$(dirname "$0")/.." && pwd)"
BK="${1:?usage: 6_post_deploy_server_check.sh <backup dir>}"
fail=0
ok() { if [ "$2" = "yes" ]; then echo "PASS  $1"; else echo "FAIL  $1"; fail=1; fi; }
(cd "$APP_ROOT" && sed 's#  \./#  #' "$PKG/backend/DEPLOY_FILES.sha256" | sha256sum -c --quiet >/dev/null 2>&1) && ok "installed backend files = package (9)" yes || ok "installed backend files = package (9)" no
T1="$(mktemp)"; T2="$(mktemp)"
( cd "$APP_ROOT" && find src -type f -name '*.php' | sort | xargs sha256sum ) | sed 's#  \./#  #' | sort -k2 > "$T1"
sed 's#  \./#  #' "$PKG/backend/EXPECTED_SRC_AFTER_P28B.sha256" | sort -k2 > "$T2"
changed=$(diff "$T1" "$T2" | grep -c '^[<>]'); rm -f "$T1" "$T2"
ok "whole live src/ = expected after P28b (99 files; differences: $changed)" "$([ "$changed" = 0 ] && echo yes || echo no)"
# Every installed file must be readable by the web server (P28a incident 2026-10-15: owner-only files gave a 403).
unreadable=0
for f in $(cut -c67- "$PKG/backend/DEPLOY_FILES.sha256" | sed 's#^\./##'); do [ $(( $(stat -c %a "$APP_ROOT/$f") % 10 & 4 )) -ne 0 ] || unreadable=$((unreadable+1)); done
for f in $(cut -c67- "$PKG/frontend/UPLOAD_FILES.sha256" | sed 's#^\./##'); do [ $(( $(stat -c %a "$APP_ROOT/public_html/$f") % 10 & 4 )) -ne 0 ] || unreadable=$((unreadable+1)); done
ok "installed files readable by the web server (mode o+r; unreadable: $unreadable)" "$([ "$unreadable" = 0 ] && echo yes || echo no)"
leftover=$(find "$APP_ROOT/src" "$APP_ROOT/public_html" -maxdepth 3 -name '*.p28b.tmp' | wc -l)
ok "no staging leftovers (*.p28b.tmp: $leftover)" "$([ "$leftover" = 0 ] && echo yes || echo no)"
[ "$(sha256sum "$APP_ROOT/public_html/index.php" | cut -c1-16)" = "52bb17d4e96d2faf" ] && ok "public_html/index.php unchanged (52bb17d4…)" yes || ok "public_html/index.php unchanged (52bb17d4…)" no
want="$(grep '  \./index.html$' "$PKG/frontend/UPLOAD_FILES.sha256" | cut -c1-16)"
[ "$(sha256sum "$APP_ROOT/public_html/index.html" | cut -c1-16)" = "$want" ] && ok "live index.html = P28b $want…" yes || ok "live index.html = P28b $want…" no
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
    $p(sprintf('%-28s before %d, now %d (%s)', $t, $n, $now, $t === 'schema_migrations' ? 'must be before + 1 (M12)' : 'may only grow through normal use'),
        $t === 'schema_migrations' ? $now === (int) $n + 1 : $now >= (int) $n);
}
// Every return record that existed before the release is unchanged (new receipts after deployment are new rows).
$p('M12 present: table, trigger, unique key, ledger row', (int) $db->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'trip_return_expectations'")->fetchColumn() === 1
    && (int) $db->query("SELECT COUNT(*) FROM information_schema.triggers WHERE trigger_schema = DATABASE() AND trigger_name = 'trg_drr_source_id'")->fetchColumn() === 1
    && (int) $db->query("SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'delivery_rejection_returns' AND index_name = 'uq_drr_idem_source'")->fetchColumn() === 4
    && (int) $db->query("SELECT COUNT(*) FROM schema_migrations WHERE filename = '2026_10_13_trip_return_expectations.sql'")->fetchColumn() === 1);
$c = $db->query('SELECT go_live_at, writes_mode, legacy_cancel_exception FROM trip_reconciliation_control WHERE id = 1')->fetch(PDO::FETCH_ASSOC);
$p('control row: go-live recorded (' . ($c['go_live_at'] ?? 'NONE') . '), writes ACTIVE', $c !== false && $c['go_live_at'] !== null && $c['writes_mode'] === 'ACTIVE');
print('INFO  legacy cancellation exception: ' . ($c['legacy_cancel_exception'] ?? '?') . " (stays DISABLED unless the owner approved it — step 7)\n");
$p('every return record has its source_id', (int) $db->query('SELECT COUNT(*) FROM delivery_rejection_returns WHERE source_id IS NULL OR source_id <> COALESCE(delivery_event_item_id, trip_return_expectation_id)')->fetchColumn() === 0);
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
# Legacy never-attempted goods (tools/0, read-only): category A = goods of a pre-P28b trip with no receipt path in P28b.
# A > 0 stops the deployment until the owner has decided how those orders are handled (LEGACY_CANCELLATION_EXCEPTION.md
# §6); proceed only with LEGACY_OPEN_ACKNOWLEDGED=<the number of A orders> once that decision is recorded.
LEG="$(bash "$PKG/tools/0_legacy_unattempted_report_readonly.sh" 2>&1)"; echo "$LEG" | sed 's/^/INFO  legacy report: /'
A_ORDERS="$(echo "$LEG" | sed -n 's/^A  OPEN.*orders \([0-9]*\),.*/\1/p')"
if [ -z "$A_ORDERS" ]; then ok "legacy never-attempted report readable" no
elif [ "$A_ORDERS" = 0 ] || [ "${LEGACY_OPEN_ACKNOWLEDGED:-}" = "$A_ORDERS" ]; then ok "open legacy never-attempted orders: $A_ORDERS$([ "$A_ORDERS" != 0 ] && echo ' (acknowledged per owner decision)')" yes
else ok "open legacy never-attempted orders: $A_ORDERS — owner handling decision required before go-live" no; fi
echo "INFO  $(bash "$PKG/tools/8_retire_superseded_rollback_tools.sh" | tail -1) — retire them in step 8"
echo "----"; [ $fail -eq 0 ] && echo "SERVER CHECK: ALL PASS" || { echo "SERVER CHECK: FAILED — consider rollback (tools/9_rollback.sh)"; exit 1; }
