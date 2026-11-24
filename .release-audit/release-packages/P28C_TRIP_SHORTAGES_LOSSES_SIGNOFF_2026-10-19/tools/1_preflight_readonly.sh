#!/usr/bin/env bash
# P28c STEP 1 — PREFLIGHT, READ-ONLY. Fresh comparison of the server with the deployed P28b + P28b1 state. Changes nothing.
#   cd ~/release_staging/P28C_TRIP_SHORTAGES_LOSSES_SIGNOFF_2026-10-19 && bash tools/1_preflight_readonly.sh
set -u
. "$(dirname "$0")/_p28c.sh"
( cd "$PKG" && sha256sum -c --quiet SHA256SUMS >/dev/null 2>&1 ) && ok "package checksums (SHA256SUMS)" yes || ok "package checksums (SHA256SUMS)" no
n=$(src_diff "$PKG/backend/EXPECTED_PRODUCTION_SRC.sha256"); ok "live src/ = deployed P28b state (99 files; differences: $n)" "$([ "$n" = 0 ] && echo yes || echo no)"
while read -r sum file; do f="${file#./}"
  [ "$(sha256sum "$APP_ROOT/$f" | cut -d' ' -f1)" = "$sum" ] && ok "live $f = baseline ${sum:0:16}…" yes || ok "live $f = baseline ${sum:0:16}…" no
done < "$PKG/backend/BASELINE_FILES.sha256"
for f in $NEW_FILES; do [ ! -e "$APP_ROOT/$f" ] && ok "new file $f not present yet" yes || ok "new file $f not present yet" no; done
[ "$(h16 "$PUB/index.php")" = "52bb17d4e96d2faf" ] && ok "live public_html/index.php = P25 52bb17d4… (not touched)" yes || ok "live public_html/index.php = P25 52bb17d4… (not touched)" no
[ "$(h16 "$PUB/index.html")" = "$OLD_INDEX" ] && ok "live index.html = P28b1 $OLD_INDEX…" yes || ok "live index.html = P28b1 $OLD_INDEX… (found $(h16 "$PUB/index.html")…)" no
new=0; clash=0
while read -r sum file; do f="${file#./}"; [ "$f" = index.html ] && continue
  if [ -e "$PUB/$f" ]; then [ "$(sha256sum "$PUB/$f" | cut -d' ' -f1)" = "$sum" ] || clash=$((clash+1)); else new=$((new+1)); fi
done < "$PKG/frontend/UPLOAD_FILES.sha256"
want=$(grep -c . "$PKG/frontend/NEW_ASSETS.txt"); ok "frontend assets: $new new (expected $want), $clash name clashes with different content" "$([ "$new" = "$want" ] && [ "$clash" = 0 ] && echo yes || echo no)"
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
$p('migration ledger has 31 rows: M12 applied, M13 not yet', (int) $one('SELECT COUNT(*) FROM schema_migrations') === 31
    && (int) $one("SELECT COUNT(*) FROM schema_migrations WHERE filename = '2026_10_13_trip_return_expectations.sql'") === 1
    && (int) $one("SELECT COUNT(*) FROM schema_migrations WHERE filename = '2026_10_19_trip_shortages_losses_signoff.sql'") === 0);
$p('P28c tables not present yet', (int) $one("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name IN ('trip_return_shortages','trip_loss_recoveries','damaged_goods_decisions','trip_reconciliation_signoffs','trip_reconciliation_corrections','trip_shortage_withdrawals')") === 0);
$p("stock_movements.type has the expected 7 values (M13 appends RETURN_CORRECTION)", $one("SELECT column_type FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'stock_movements' AND column_name = 'type'")
    === "enum('PURCHASE','SALE','RETURN','ADJUSTMENT','DAMAGE','REJECTED_RETURN','RETURN_REDISPATCH')");
$p('M12 trigger trg_drr_source_id present (M13 adds its trigger after it)', (int) $one("SELECT COUNT(*) FROM information_schema.triggers WHERE trigger_schema = DATABASE() AND trigger_name = 'trg_drr_source_id'") === 1);
$grants = implode("\n", array_map(fn ($r) => (string) $r[0], $db->query('SHOW GRANTS FOR CURRENT_USER()')->fetchAll(PDO::FETCH_NUM)));
$p('database account may create triggers and procedures', str_contains($grants, 'ALL PRIVILEGES') || (str_contains($grants, 'TRIGGER') && str_contains($grants, 'CREATE ROUTINE')));
$c = $db->query('SELECT go_live_at, writes_mode, legacy_cancel_exception FROM trip_reconciliation_control WHERE id = 1')->fetch(PDO::FETCH_ASSOC);
$p('P28b control row: go-live ' . ($c['go_live_at'] ?? '-') . ', writes ' . ($c['writes_mode'] ?? '-') . ', legacy exception ' . ($c['legacy_cancel_exception'] ?? '-'),
    $c !== false && $c['go_live_at'] !== null && $c['writes_mode'] === 'ACTIVE' && $c['legacy_cancel_exception'] === 'DISABLED');
foreach (['WRITTEN_OFF return records (historical, kept as recorded)' => "SELECT COUNT(*) FROM delivery_rejection_returns WHERE disposition = 'WRITTEN_OFF'",
          'P28b return records' => 'SELECT COUNT(*) FROM delivery_rejection_returns', 'expected-back rows' => 'SELECT COUNT(*) FROM trip_return_expectations',
          'trips completed under P28b' => 'SELECT COUNT(*) FROM vehicle_plans WHERE trip_returns_recorded_at IS NOT NULL'] as $l => $q) { print("INFO  $l: " . (int) $one($q) . "\n"); }
$db->rollBack(); exit($bad > 0 ? 1 : 0);
PHP
[ $? -eq 0 ] || fail=1
echo "----"; [ $fail = 0 ] && echo "PREFLIGHT: ALL PASS" || { echo "PREFLIGHT: FAILED — do not continue"; exit 1; }
