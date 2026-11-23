#!/usr/bin/env bash
# P28c STEP 6 — POST-DEPLOY SERVER CHECK, READ-ONLY: files, modes, M13, data unchanged, HTTP with the package's bytes.
#   bash tools/6_post_deploy_server_check.sh <backup-dir>      (SITE_URL defaults to https://sadms.shop)
set -u
. "$(dirname "$0")/_p28c.sh"
BK="${1:?usage: 6_post_deploy_server_check.sh <backup dir>}"
(cd "$APP_ROOT" && sed 's#  \./#  #' "$PKG/backend/DEPLOY_FILES.sha256" > "$HOME/.p28c_df" && sha256sum -c --quiet "$HOME/.p28c_df" >/dev/null 2>&1) && ok "installed backend files = package (6)" yes || ok "installed backend files = package (6)" no; rm -f "$HOME/.p28c_df"
n=$(src_diff "$PKG/backend/EXPECTED_SRC_AFTER_P28C.sha256"); ok "whole live src/ = expected after P28c (100 files; differences: $n)" "$([ "$n" = 0 ] && echo yes || echo no)"
unreadable=0
for f in $(cut -c67- "$PKG/backend/DEPLOY_FILES.sha256" | sed 's#^\./##'); do [ $(( $(stat -c %a "$APP_ROOT/$f") % 10 & 4 )) -ne 0 ] || unreadable=$((unreadable+1)); done
for f in $(cut -c67- "$PKG/frontend/UPLOAD_FILES.sha256" | sed 's#^\./##'); do [ $(( $(stat -c %a "$PUB/$f") % 10 & 4 )) -ne 0 ] || unreadable=$((unreadable+1)); done
ok "installed files readable by the web server (mode o+r; unreadable: $unreadable)" "$([ "$unreadable" = 0 ] && echo yes || echo no)"
echo "INFO  modes of the installed files: $( { for f in $(cut -c67- "$PKG/backend/DEPLOY_FILES.sha256" | sed 's#^\./##'); do stat -c %a "$APP_ROOT/$f"; done; for f in $(cut -c67- "$PKG/frontend/UPLOAD_FILES.sha256" | sed 's#^\./##'); do stat -c %a "$PUB/$f"; done; } | sort | uniq -c | tr -s ' ' | tr '\n' ';')"
leftover=$(find "$APP_ROOT/src" "$PUB" -maxdepth 3 -name '*.p28c.tmp' | wc -l); ok "no staging leftovers (*.p28c.tmp: $leftover)" "$([ "$leftover" = 0 ] && echo yes || echo no)"
[ "$(h16 "$PUB/index.php")" = "52bb17d4e96d2faf" ] && ok "public_html/index.php unchanged (52bb17d4…)" yes || ok "public_html/index.php unchanged (52bb17d4…)" no
[ "$(h16 "$PUB/index.html")" = "$NEW_INDEX" ] && ok "live index.html = P28c $NEW_INDEX…" yes || ok "live index.html = P28c $NEW_INDEX…" no
removed=$(cd "$PUB" && cut -c67- "$BK/public_html_sha256_before.txt" | while read -r f; do [ -e "$f" ] || echo x; done | wc -l); ok "no previously deployed public_html file removed ($removed)" "$([ "$removed" = 0 ] && echo yes || echo no)"
php -- "$APP_ROOT" "$BK" <<'PHP'
<?php
[$_, $root, $bk] = $argv; $e = [];
foreach (file("$root/.env", FILE_IGNORE_NEW_LINES) as $l) { if (preg_match('/^\s*([A-Z0-9_]+)\s*=\s*(.*)$/', $l, $m)) { $e[$m[1]] = trim($m[2], " \t\"'"); } }
$db = new PDO('mysql:host=' . ($e['DB_HOST'] ?? '127.0.0.1') . ';port=' . ($e['DB_PORT'] ?? '3306') . ';dbname=' . $e['DB_NAME'] . ';charset=utf8mb4', $e['DB_USER'], $e['DB_PASS'] ?? '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->exec('SET SESSION TRANSACTION READ ONLY'); $db->beginTransaction();
$one = fn ($q) => $db->query($q)->fetchColumn(); $bad = 0;
$p = function ($l, $ok) use (&$bad) { print(($ok ? 'PASS  ' : 'FAIL  ') . $l . "\n"); $bad += $ok ? 0 : 1; };
foreach (file("$bk/business_counts_before.tsv", FILE_IGNORE_NEW_LINES) as $line) {
    [$t, $n] = explode("\t", $line); $now = (int) $one("SELECT COUNT(*) FROM `$t`");
    $p(sprintf('%-28s before %d, now %d (%s)', $t, $n, $now, $t === 'schema_migrations' ? 'must be before + 1 (M13)' : 'may only grow through normal use'), $t === 'schema_migrations' ? $now === (int) $n + 1 : $now >= (int) $n);
}
$p('M13 present: 6 tables, trigger after trg_drr_source_id, RETURN_CORRECTION type, ledger row',
    (int) $one("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name IN ('trip_return_shortages','trip_shortage_withdrawals','trip_loss_recoveries','damaged_goods_decisions','trip_reconciliation_signoffs','trip_reconciliation_corrections')") === 6
    && $one("SELECT GROUP_CONCAT(trigger_name ORDER BY action_order) FROM information_schema.triggers WHERE trigger_schema = DATABASE() AND event_object_table = 'delivery_rejection_returns'") === 'trg_drr_source_id,trg_drr_loss_needs_shortage'
    && str_contains((string) $one("SELECT column_type FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'stock_movements' AND column_name = 'type'"), "'RETURN_CORRECTION'")
    && (int) $one("SELECT COUNT(*) FROM schema_migrations WHERE filename = '2026_10_19_trip_shortages_losses_signoff.sql'") === 1);
$ctl = implode("\t", $db->query("SELECT COALESCE(go_live_at,''), writes_mode, legacy_cancel_exception FROM trip_reconciliation_control WHERE id = 1")->fetch(PDO::FETCH_NUM));
$p('P28b control row unchanged (' . str_replace("\t", ' / ', $ctl) . ')', $ctl === trim((string) file_get_contents("$bk/control_row_before.tsv")));
$now = [];
foreach ($db->query("SELECT id, returned_qty, disposition, COALESCE(reversed_at,''), COALESCE(stock_movement_id,'') FROM delivery_rejection_returns ORDER BY id")->fetchAll(PDO::FETCH_NUM) as $r) { $now[$r[0]] = implode("\t", $r); }
$old = array_filter(file("$bk/return_records_before.tsv", FILE_IGNORE_NEW_LINES), 'strlen');
$same = count(array_filter($old, fn ($l) => ($now[explode("\t", $l)[0]] ?? null) === $l));
$p(sprintf('existing return records unchanged (%d of %d), none given a shortage', $same, count($old)), $same === count($old) && (int) $one('SELECT COUNT(*) FROM delivery_rejection_returns WHERE shortage_id IS NOT NULL') === 0);
$db->rollBack(); exit($bad > 0 ? 1 : 0);
PHP
[ $? -eq 0 ] || fail=1
read -r c s <<<"$(http_get "$SITE_URL/")"; ok "HTTP GET / -> $c, body = index.html $NEW_INDEX…" "$([ "$c" = 200 ] && [ "${s:0:16}" = "$NEW_INDEX" ] && echo yes || echo no)"
hb=0; hn=0
for a in $( { grep -oE 'assets/[^"]+\.(js|css)' "$PKG/frontend/dist/index.html"; cat "$PKG/frontend/NEW_ASSETS.txt"; } | sort -u); do
  hn=$((hn+1)); want=$(grep "  \./$a\$" "$PKG/frontend/UPLOAD_FILES.sha256" | cut -d' ' -f1)
  read -r c s <<<"$(http_get "$SITE_URL/$a")"; { [ "$c" = 200 ] && [ "$s" = "$want" ]; } || { hb=$((hb+1)); echo "      $a -> $c"; }
done
ok "HTTP GET of entry files + every new asset ($hn): 200 with the package's bytes (failures: $hb)" "$([ $hb = 0 ] && echo yes || echo no)"
c=$(curl -s -o /dev/null -w '%{http_code}' -X POST -H 'Content-Type: application/json' -d '{}' "$SITE_URL/api/v1/vehicle-plans/00000000-0000-4000-8000-000000000000/stock-reconciliation/sign-off")
ok "HTTP new P28c route without sign-in -> 401 (registered, protected) [$c]" "$([ "$c" = 401 ] && echo yes || echo no)"
echo "INFO  $(bash "$PKG/tools/8_retire_superseded_rollback_tools.sh" | tail -1) — retire in step 8"
echo "----"; [ $fail = 0 ] && echo "SERVER CHECK: ALL PASS" || { echo "SERVER CHECK: FAILED — pause with tools/7 and consider tools/9_rollback.sh (only while no P28c record exists)"; exit 1; }
