#!/usr/bin/env bash
# P28d STEP 6 — POST-DEPLOY SERVER CHECK, READ-ONLY: files, modes, M14, loading gate live, no bypass window, data unchanged,
# HTTP with the package's bytes, new routes protected.
#   bash tools/6_post_deploy_server_check.sh <backup-dir>      (SITE_URL defaults to https://sadms.shop)
set -u
. "$(dirname "$0")/_p28d.sh"
BK="${1:?usage: 6_post_deploy_server_check.sh <backup dir>}"
(cd "$APP_ROOT" && sed 's#  \./#  #' "$PKG/backend/DEPLOY_FILES.sha256" > "$HOME/.p28d_df" && sha256sum -c --quiet "$HOME/.p28d_df" >/dev/null 2>&1) && ok "installed backend files = package (8)" yes || ok "installed backend files = package (8)" no; rm -f "${HOME:?}/.p28d_df"
n=$(src_diff "$PKG/backend/EXPECTED_SRC_AFTER_P28D.sha256"); ok "whole live src/ = expected after P28d (102 files; differences: $n)" "$([ "$n" = 0 ] && echo yes || echo no)"
unreadable=0
for f in $(cut -c67- "$PKG/backend/DEPLOY_FILES.sha256" | sed 's#^\./##'); do [ $(( $(stat -c %a "$APP_ROOT/$f") % 10 & 4 )) -ne 0 ] || unreadable=$((unreadable+1)); done
for f in $(cut -c67- "$PKG/frontend/UPLOAD_FILES.sha256" | sed 's#^\./##'); do [ $(( $(stat -c %a "$PUB/$f") % 10 & 4 )) -ne 0 ] || unreadable=$((unreadable+1)); done
ok "installed files readable by the web server (mode o+r; unreadable: $unreadable)" "$([ "$unreadable" = 0 ] && echo yes || echo no)"
echo "INFO  modes of the installed files: $( { for f in $(cut -c67- "$PKG/backend/DEPLOY_FILES.sha256" | sed 's#^\./##'); do stat -c %a "$APP_ROOT/$f"; done; for f in $(cut -c67- "$PKG/frontend/UPLOAD_FILES.sha256" | sed 's#^\./##'); do stat -c %a "$PUB/$f"; done; } | sort | uniq -c | tr -s ' ' | tr '\n' ';')"
leftover=$(find "$APP_ROOT/src" "$PUB" -maxdepth 3 -name '*.p28d.tmp' | wc -l); ok "no staging leftovers (*.p28d.tmp: $leftover)" "$([ "$leftover" = 0 ] && echo yes || echo no)"
[ "$(h16 "$PUB/index.php")" = "52bb17d4e96d2faf" ] && ok "public_html/index.php unchanged (52bb17d4…)" yes || ok "public_html/index.php unchanged (52bb17d4…)" no
[ "$(h16 "$PUB/index.html")" = "$NEW_INDEX" ] && ok "live index.html = P28d $NEW_INDEX…" yes || ok "live index.html = P28d $NEW_INDEX…" no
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
    $p(sprintf('%-28s before %d, now %d (%s)', $t, $n, $now, $t === 'schema_migrations' ? 'must be before + 1 (M14)' : 'may only grow through normal use'), $t === 'schema_migrations' ? $now === (int) $n + 1 : $now >= (int) $n);
}
$p('M14 present: 3 tables, 7 columns, LOADED_CONFIRMED basis, ledger row',
    (int) $one("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name IN ('vehicle_plan_loading_checks','vehicle_plan_loading_check_lines','loading_gate_bypass_windows')") === 3
    && (int) $one("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND ((table_name = 'vehicle_plans' AND column_name IN ('content_version','loading_evidence','dispatch_loading_check_id','dispatch_bypass_window_id','dispatch_idempotency_key','dispatch_request_fingerprint')) OR (table_name = 'trip_reconciliation_control' AND column_name = 'loading_gate_go_live_at'))") === 7
    && str_contains((string) $one("SELECT column_type FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'trip_return_expectations' AND column_name = 'quantity_basis'"), "'LOADED_CONFIRMED'")
    && (int) $one("SELECT COUNT(*) FROM schema_migrations WHERE filename = '2026_10_22_trip_loading_confirmation.sql'") === 1);
$gate = $one('SELECT loading_gate_go_live_at FROM trip_reconciliation_control WHERE id = 1');
$last = $one("SELECT new_value FROM trip_reconciliation_control_log WHERE field = 'loading_gate_go_live_at' ORDER BY id DESC LIMIT 1");
$p('loading gate is live (go-live ' . ($gate ?: '-') . ' UTC; latest control-log entry records it)', $gate !== null && $gate !== false
    && $last !== false && $last !== null && str_starts_with((string) $last, substr((string) $gate, 0, 19)));
$p('database-level loading gate in place: trg_vp_loading_gate + trg_orders_loading_gate', $one("SELECT GROUP_CONCAT(trigger_name ORDER BY trigger_name) FROM information_schema.triggers WHERE trigger_schema = DATABASE() AND event_object_table IN ('vehicle_plans','orders')") === 'trg_orders_loading_gate,trg_vp_loading_gate');
$p('no emergency bypass window exists (the deployment never enables it)', (int) $one('SELECT COUNT(*) FROM loading_gate_bypass_windows') === 0);
$ctl = implode("\t", $db->query("SELECT COALESCE(go_live_at,''), writes_mode, legacy_cancel_exception FROM trip_reconciliation_control WHERE id = 1")->fetch(PDO::FETCH_NUM));
$p('P28b/P28c control values unchanged (' . str_replace("\t", ' / ', $ctl) . ')', $ctl === trim((string) file_get_contents("$bk/control_row_before.tsv")));
$now = [];
foreach ($db->query("SELECT id, status, COALESCE(dispatched_at,''), COALESCE(completed_at,'') FROM vehicle_plans ORDER BY id")->fetchAll(PDO::FETCH_NUM) as $r) { $now[$r[0]] = implode("\t", $r); }
$old = array_filter(file("$bk/vehicle_plans_before.tsv", FILE_IGNORE_NEW_LINES), 'strlen');
$same = count(array_filter($old, fn ($l) => ($now[explode("\t", $l)[0]] ?? null) === $l));
$p(sprintf('existing plans unchanged by the deployment (%d of %d); none dispatched before go-live has loading evidence (no backfill)', $same, count($old)),
    $same === count($old) && (int) $one("SELECT COUNT(*) FROM vehicle_plans WHERE loading_evidence IS NOT NULL AND dispatched_at <= (SELECT loading_gate_go_live_at FROM trip_reconciliation_control WHERE id = 1)") === 0);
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
c=$(curl -s -o /dev/null -w '%{http_code}' "$SITE_URL/api/v1/vehicle-plans/00000000-0000-4000-8000-000000000000/loading-checks")
ok "HTTP new P28d route without sign-in -> 401 (registered, protected) [$c]" "$([ "$c" = 401 ] && echo yes || echo no)"
c=$(curl -s -o /dev/null -w '%{http_code}' -X POST -H 'Content-Type: application/json' -d '{}' "$SITE_URL/api/v1/vehicle-plans/00000000-0000-4000-8000-000000000000/dispatch")
ok "HTTP dispatch without sign-in -> 401 [$c]" "$([ "$c" = 401 ] && echo yes || echo no)"
planned_plans_report
echo "INFO  $(bash "$PKG/tools/8_retire_superseded_rollback_tools.sh" | tail -1) — retire in step 8"
echo "----"; [ $fail = 0 ] && echo "SERVER CHECK: ALL PASS" || { echo "SERVER CHECK: FAILED — see RECOVERY.md (tools/9_rollback.sh only while no P28d record exists)"; exit 1; }
