#!/usr/bin/env bash
# P29b STEP 1 — PREFLIGHT, READ-ONLY. Fresh comparison of the server with the deployed P28d + P29 + P29a state (src/ 104 files,
# routes.php 05dd55a2…, OrderService / OrderController / RetailerController as deployed, index.html 18aa5353…, ledger 33, no
# M15 yet). Changes nothing. If it fails: STOP — no backup, no rollback.
#   cd ~/release_staging/P29B_MOBILE_SUBMISSION_SAFETY_2026-10-23 && bash tools/1_preflight_readonly.sh
set -u
. "$(dirname "$0")/_p29b.sh"
( cd "$PKG" && sha256sum -c --quiet SHA256SUMS >/dev/null 2>&1 ) && ok "package checksums (SHA256SUMS)" yes || ok "package checksums (SHA256SUMS)" no
n=$(src_diff "$PKG/backend/EXPECTED_PRODUCTION_SRC.sha256"); ok "live src/ = deployed P28d + P29 + P29a state (104 files; differences: $n)" "$([ "$n" = 0 ] && echo yes || echo no)"
while read -r sum file; do f="${file#./}"
  [ "$(sha256sum "$APP_ROOT/$f" | cut -d' ' -f1)" = "$sum" ] && ok "live $f = baseline ${sum:0:16}…" yes || ok "live $f = baseline ${sum:0:16}…" no
done < "$PKG/backend/BASELINE_FILES.sha256"
[ "$(sha256sum "$APP_ROOT/src/routes.php" | cut -d' ' -f1)" = "$ROUTES_SHA" ] && ok "live src/routes.php = 05dd55a2… (P29b does not change it)" yes || ok "live src/routes.php = 05dd55a2…" no
[ "$(h16 "$PUB/index.php")" = "52bb17d4e96d2faf" ] && ok "live public_html/index.php = P25 52bb17d4… (not touched)" yes || ok "live public_html/index.php = P25 52bb17d4… (not touched)" no
live="$(h16 "$PUB/index.html")"; ok "live index.html = P29a $OLD_INDEX… (found $live…)" "$([ "$live" = "$OLD_INDEX" ] && echo yes || echo no)"
new=0; clash=0
while read -r sum file; do f="${file#./}"; [ "$f" = index.html ] && continue
  if [ -e "$PUB/$f" ]; then [ "$(sha256sum "$PUB/$f" | cut -d' ' -f1)" = "$sum" ] || clash=$((clash+1)); else new=$((new+1)); fi
done < "$PKG/frontend/UPLOAD_FILES.sha256"
ok "frontend assets: $new to add, $clash name clashes with different content" "$([ "$clash" = 0 ] && echo yes || echo no)"
PHPV="$(php -r 'echo PHP_VERSION;')"; [ "${PHPV%.*}" = "8.2" ] && ok "PHP 8.2.x CLI ($PHPV; local tests 8.2.33 and 8.5.9)" yes || ok "PHP 8.2.x CLI ($PHPV)" no
for f in $(cut -c67- "$PKG/backend/DEPLOY_FILES.sha256" | sed 's#^\./##'); do php -l "$PKG/backend/files/$f" >/dev/null 2>&1 && ok "php -l $f (package)" yes || ok "php -l $f (package)" no; done
[ "$(sha256sum "$PKG/migrations/$M15.sql" | cut -d' ' -f1)" = "$(cut -d' ' -f1 "$PKG/migrations/M15.sha256")" ] && ok "M15 file = package checksum" yes || ok "M15 file = package checksum" no
free=$(df -Pm "$HOME" | awk 'NR==2{print $4}'); ok "free disk > 1 GB ($free MB)" "$([ "${free:-0}" -gt 1024 ] && echo yes || echo no)"
bad=$(routes_401); ok "signed-out answers: POST /orders, POST /retailers, P29 report, P28d loading-check route = 401 (bad:${bad:- none})" "$([ -z "$bad" ] && echo yes || echo no)"
php -- "$APP_ROOT" "$LEDGER_BEFORE" <<'PHP'
<?php
$e = []; foreach (file($argv[1] . '/.env', FILE_IGNORE_NEW_LINES) as $l) { if (preg_match('/^\s*([A-Z0-9_]+)\s*=\s*(.*)$/', $l, $m)) { $e[$m[1]] = trim($m[2], " \t\"'"); } }
$db = new PDO('mysql:host=' . ($e['DB_HOST'] ?? '127.0.0.1') . ';port=' . ($e['DB_PORT'] ?? '3306') . ';dbname=' . $e['DB_NAME'] . ';charset=utf8mb4', $e['DB_USER'], $e['DB_PASS'] ?? '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->exec('SET SESSION TRANSACTION READ ONLY'); $db->beginTransaction();
$one = fn ($s) => $db->query($s)->fetchColumn(); $bad = 0;
$p = function ($l, $ok) use (&$bad) { print(($ok ? 'PASS  ' : 'FAIL  ') . $l . "\n"); $bad += $ok ? 0 : 1; };
// Either M15 not applied yet (ledger 33, no column/index), or — after an earlier attempt that was rolled back with
// tools/9_rollback.sh, which keeps M15 — M15 complete (ledger 34, both columns + both unique indexes). Anything else refuses.
$m15 = (int) $one("SELECT COUNT(*) FROM schema_migrations WHERE filename = '2026_10_23_submission_keys.sql'");
$cols = (int) $one("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND column_name = 'submission_key' AND table_name IN ('orders','retailers')");
$idx = (int) $one("SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND non_unique = 0 AND index_name IN ('uq_orders_submission','uq_retailers_submission')");
$ledger = (int) $one('SELECT COUNT(*) FROM schema_migrations');
$p("migration ledger: M14 applied; ledger {$argv[2]} without M15, or " . ((int) $argv[2] + 1) . " with M15 from a rolled-back attempt (found $ledger, M15 rows $m15)",
    (int) $one("SELECT COUNT(*) FROM schema_migrations WHERE filename = '2026_10_22_trip_loading_confirmation.sql'") === 1
    && (($m15 === 0 && $ledger === (int) $argv[2]) || ($m15 === 1 && $ledger === (int) $argv[2] + 1)));
$p("submission_key schema consistent with the ledger (columns $cols/2, unique index columns $idx/4)", $m15 === 0 ? ($cols === 0 && $idx === 0) : ($cols === 2 && $idx === 4));
if ($m15 === 1) { print("INFO  M15 is already applied (kept by an earlier rolled-back P29b attempt); step 3 will verify it and add nothing\n"); }
$p('P28d loading-gate triggers present (must survive M15)', (int) $one("SELECT COUNT(*) FROM information_schema.triggers WHERE trigger_schema = DATABASE() AND trigger_name IN ('trg_orders_loading_gate','trg_vp_loading_gate')") === 2);
print('INFO  database server ' . $one('SELECT VERSION()') . '; orders ' . $one('SELECT COUNT(*) FROM orders') . ', retailers ' . $one('SELECT COUNT(*) FROM retailers') . "\n");
$db->rollBack(); exit($bad > 0 ? 1 : 0);
PHP
[ $? -eq 0 ] || fail=1
echo "----"; [ $fail = 0 ] && echo "PREFLIGHT: ALL PASS" || { echo "PREFLIGHT: FAILED — do not continue (no backup, no rollback)"; exit 1; }
