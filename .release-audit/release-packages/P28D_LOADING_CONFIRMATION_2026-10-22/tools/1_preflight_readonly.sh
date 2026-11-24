#!/usr/bin/env bash
# P28d STEP 1 — PREFLIGHT, READ-ONLY. Fresh comparison of the server with the deployed P28c state (frontend P28c or P28c1).
# Lists the PLANNED plans that will need a loading check before dispatch once P28d is live. Changes nothing.
#   cd ~/release_staging/P28D_LOADING_CONFIRMATION_2026-10-22 && bash tools/1_preflight_readonly.sh
set -u
. "$(dirname "$0")/_p28d.sh"
( cd "$PKG" && sha256sum -c --quiet SHA256SUMS >/dev/null 2>&1 ) && ok "package checksums (SHA256SUMS)" yes || ok "package checksums (SHA256SUMS)" no
n=$(src_diff "$PKG/backend/EXPECTED_PRODUCTION_SRC.sha256"); ok "live src/ = deployed P28c state (100 files; differences: $n)" "$([ "$n" = 0 ] && echo yes || echo no)"
while read -r sum file; do f="${file#./}"
  [ "$(sha256sum "$APP_ROOT/$f" | cut -d' ' -f1)" = "$sum" ] && ok "live $f = baseline ${sum:0:16}…" yes || ok "live $f = baseline ${sum:0:16}…" no
done < "$PKG/backend/BASELINE_FILES.sha256"
for f in $NEW_FILES; do [ ! -e "$APP_ROOT/$f" ] && ok "new file $f not present yet" yes || ok "new file $f not present yet" no; done
[ "$(h16 "$PUB/index.php")" = "52bb17d4e96d2faf" ] && ok "live public_html/index.php = P25 52bb17d4… (not touched)" yes || ok "live public_html/index.php = P25 52bb17d4… (not touched)" no
live="$(h16 "$PUB/index.html")"
is_old_index "$live" && ok "live index.html = P28c or P28c1 ($live…)" yes || ok "live index.html = P28c 107f28e4… or P28c1 1fa2c789… (found $live…)" no
new=0; clash=0
while read -r sum file; do f="${file#./}"; [ "$f" = index.html ] && continue
  if [ -e "$PUB/$f" ]; then [ "$(sha256sum "$PUB/$f" | cut -d' ' -f1)" = "$sum" ] || clash=$((clash+1)); else new=$((new+1)); fi
done < "$PKG/frontend/UPLOAD_FILES.sha256"
ok "frontend assets: $new to add, $clash name clashes with different content" "$([ "$clash" = 0 ] && echo yes || echo no)"
PHPV="$(php -r 'echo PHP_VERSION;')"; echo "INFO  PHP on this server: $PHPV (local tests: 8.2.33 and 8.5.9; production last observed 8.2.34)"
[ "${PHPV%.*}" = "8.2" ] && ok "PHP 8.2.x CLI ($PHPV)" yes || ok "PHP 8.2.x CLI ($PHPV)" no
for f in $(cut -c67- "$PKG/backend/DEPLOY_FILES.sha256" | sed 's#^\./##'); do php -l "$PKG/backend/files/$f" >/dev/null 2>&1 && ok "php -l $f (package)" yes || ok "php -l $f (package)" no; done
free=$(df -Pm "$HOME" | awk 'NR==2{print $4}'); ok "free disk > 1 GB ($free MB)" "$([ "${free:-0}" -gt 1024 ] && echo yes || echo no)"
php -- "$APP_ROOT" <<'PHP'
<?php
$e = []; foreach (file($argv[1] . '/.env', FILE_IGNORE_NEW_LINES) as $l) { if (preg_match('/^\s*([A-Z0-9_]+)\s*=\s*(.*)$/', $l, $m)) { $e[$m[1]] = trim($m[2], " \t\"'"); } }
$db = new PDO('mysql:host=' . ($e['DB_HOST'] ?? '127.0.0.1') . ';port=' . ($e['DB_PORT'] ?? '3306') . ';dbname=' . $e['DB_NAME'] . ';charset=utf8mb4', $e['DB_USER'], $e['DB_PASS'] ?? '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->exec('SET SESSION TRANSACTION READ ONLY'); $db->beginTransaction();
$one = fn ($s) => $db->query($s)->fetchColumn(); $bad = 0;
$p = function ($l, $ok) use (&$bad) { print(($ok ? 'PASS  ' : 'FAIL  ') . $l . "\n"); $bad += $ok ? 0 : 1; };
$p('migration ledger has 32 rows: M13 applied, M14 not yet', (int) $one('SELECT COUNT(*) FROM schema_migrations') === 32
    && (int) $one("SELECT COUNT(*) FROM schema_migrations WHERE filename = '2026_10_19_trip_shortages_losses_signoff.sql'") === 1
    && (int) $one("SELECT COUNT(*) FROM schema_migrations WHERE filename = '2026_10_22_trip_loading_confirmation.sql'") === 0);
$p('P28d tables not present yet', (int) $one("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name IN ('vehicle_plan_loading_checks','vehicle_plan_loading_check_lines','loading_gate_bypass_windows')") === 0);
$p("trip_return_expectations.quantity_basis has the expected single value (M14 appends LOADED_CONFIRMED)",
    $one("SELECT column_type FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'trip_return_expectations' AND column_name = 'quantity_basis'") === "enum('PLANNED_LOADING_NOT_RECORDED')");
$p('vehicle_plans has no P28d column yet', (int) $one("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'vehicle_plans' AND column_name IN ('content_version','loading_evidence')") === 0);
$grants = implode("\n", array_map(fn ($r) => (string) $r[0], $db->query('SHOW GRANTS FOR CURRENT_USER()')->fetchAll(PDO::FETCH_NUM)));
$p('database account may alter tables, create procedures and triggers', str_contains($grants, 'ALL PRIVILEGES') || (str_contains($grants, 'ALTER') && str_contains($grants, 'CREATE ROUTINE') && str_contains($grants, 'TRIGGER')));
$p('no trigger on vehicle_plans / orders yet (M14 adds the two loading-gate triggers)', (int) $one("SELECT COUNT(*) FROM information_schema.triggers WHERE trigger_schema = DATABASE() AND event_object_table IN ('vehicle_plans','orders')") === 0);
$c = $db->query('SELECT go_live_at, writes_mode, legacy_cancel_exception FROM trip_reconciliation_control WHERE id = 1')->fetch(PDO::FETCH_ASSOC);
$p('P28b/P28c control row: go-live ' . ($c['go_live_at'] ?? '-') . ', writes ' . ($c['writes_mode'] ?? '-') . ', legacy exception ' . ($c['legacy_cancel_exception'] ?? '-') . ' (P28d does not change it)',
    $c !== false && $c['go_live_at'] !== null && $c['writes_mode'] === 'ACTIVE' && $c['legacy_cancel_exception'] === 'DISABLED');
$db->rollBack(); exit($bad > 0 ? 1 : 0);
PHP
[ $? -eq 0 ] || fail=1
planned_plans_report
echo "----"; [ $fail = 0 ] && echo "PREFLIGHT: ALL PASS" || { echo "PREFLIGHT: FAILED — do not continue"; exit 1; }
