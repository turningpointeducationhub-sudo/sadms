#!/usr/bin/env bash
# P29a STEP 1 — PREFLIGHT, READ-ONLY. Fresh comparison of the server with the deployed P28d + P29 state (src/ 104 files,
# routes.php 05dd55a2…, ShopOrderReportService 99783de9…, ShopOrderReportController 7b55a36f…, index.html 97b00049…, ledger 33).
# Changes nothing. If it fails: STOP — no backup, no rollback.
#   cd ~/release_staging/P29A_SHOP_SELECTOR_ALL_RETAILERS_2026-10-23 && bash tools/1_preflight_readonly.sh
set -u
. "$(dirname "$0")/_p29a.sh"
( cd "$PKG" && sha256sum -c --quiet SHA256SUMS >/dev/null 2>&1 ) && ok "package checksums (SHA256SUMS)" yes || ok "package checksums (SHA256SUMS)" no
n=$(src_diff "$PKG/backend/EXPECTED_PRODUCTION_SRC.sha256"); ok "live src/ = deployed P28d + P29 state (104 files; differences: $n)" "$([ "$n" = 0 ] && echo yes || echo no)"
while read -r sum file; do f="${file#./}"
  [ "$(sha256sum "$APP_ROOT/$f" | cut -d' ' -f1)" = "$sum" ] && ok "live $f = P29 baseline ${sum:0:16}…" yes || ok "live $f = P29 baseline ${sum:0:16}…" no
done < "$PKG/backend/BASELINE_FILES.sha256"
[ "$(sha256sum "$APP_ROOT/src/routes.php" | cut -d' ' -f1)" = "$ROUTES_SHA" ] && ok "live src/routes.php = P29 05dd55a2… (P29a does not change it)" yes || ok "live src/routes.php = P29 05dd55a2…" no
[ "$(h16 "$PUB/index.php")" = "52bb17d4e96d2faf" ] && ok "live public_html/index.php = P25 52bb17d4… (not touched)" yes || ok "live public_html/index.php = P25 52bb17d4… (not touched)" no
live="$(h16 "$PUB/index.html")"; ok "live index.html = P29 $OLD_INDEX… (found $live…)" "$([ "$live" = "$OLD_INDEX" ] && echo yes || echo no)"
new=0; clash=0
while read -r sum file; do f="${file#./}"; [ "$f" = index.html ] && continue
  if [ -e "$PUB/$f" ]; then [ "$(sha256sum "$PUB/$f" | cut -d' ' -f1)" = "$sum" ] || clash=$((clash+1)); else new=$((new+1)); fi
done < "$PKG/frontend/UPLOAD_FILES.sha256"
ok "frontend assets: $new to add, $clash name clashes with different content" "$([ "$clash" = 0 ] && echo yes || echo no)"
PHPV="$(php -r 'echo PHP_VERSION;')"; [ "${PHPV%.*}" = "8.2" ] && ok "PHP 8.2.x CLI ($PHPV; local tests 8.2.33 and 8.5.9)" yes || ok "PHP 8.2.x CLI ($PHPV)" no
for f in $(cut -c67- "$PKG/backend/DEPLOY_FILES.sha256" | sed 's#^\./##'); do php -l "$PKG/backend/files/$f" >/dev/null 2>&1 && ok "php -l $f (package)" yes || ok "php -l $f (package)" no; done
free=$(df -Pm "$HOME" | awk 'NR==2{print $4}'); ok "free disk > 1 GB ($free MB)" "$([ "${free:-0}" -gt 1024 ] && echo yes || echo no)"
for r in $P29_ROUTES; do c=$(http_code "$SITE_URL/api/v1$r"); ok "P29 route $r live and protected (HTTP $c, expect 401)" "$([ "$c" = 401 ] && echo yes || echo no)"; [ "$c" = 401 ] || http_diag "$SITE_URL/api/v1$r"; done
php -- "$APP_ROOT" <<'PHP'
<?php
$e = []; foreach (file($argv[1] . '/.env', FILE_IGNORE_NEW_LINES) as $l) { if (preg_match('/^\s*([A-Z0-9_]+)\s*=\s*(.*)$/', $l, $m)) { $e[$m[1]] = trim($m[2], " \t\"'"); } }
$db = new PDO('mysql:host=' . ($e['DB_HOST'] ?? '127.0.0.1') . ';port=' . ($e['DB_PORT'] ?? '3306') . ';dbname=' . $e['DB_NAME'] . ';charset=utf8mb4', $e['DB_USER'], $e['DB_PASS'] ?? '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->exec('SET SESSION TRANSACTION READ ONLY'); $db->beginTransaction();
$one = fn ($s) => $db->query($s)->fetchColumn(); $bad = 0;
$p = function ($l, $ok) use (&$bad) { print(($ok ? 'PASS  ' : 'FAIL  ') . $l . "\n"); $bad += $ok ? 0 : 1; };
$p('migration ledger has 33 rows (M14 applied) — P29a adds no migration', (int) $one('SELECT COUNT(*) FROM schema_migrations') === 33);
$missing = array_diff(['id', 'tenant_id', 'shop_name', 'code', 'owner_name', 'is_active', 'deleted_at'], $db->query("SELECT column_name FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'retailers'")->fetchAll(PDO::FETCH_COLUMN));
$p('every retailers column the selector reads exists', $missing === []);
foreach ($db->query('SELECT t.name, COUNT(r.id) n, SUM(r.deleted_at IS NULL AND r.is_active = 1) a, SUM(r.deleted_at IS NULL AND r.is_active = 0) i, SUM(r.deleted_at IS NOT NULL) d FROM tenants t LEFT JOIN retailers r ON r.tenant_id = t.id GROUP BY t.id, t.name')->fetchAll(PDO::FETCH_NUM) as [$t, $n, $a, $i, $d]) {
    print("INFO  company '$t': $n retailers (active $a, inactive $i, deleted $d) — the selector must list all $n after P29a\n"); }
$db->rollBack(); exit($bad > 0 ? 1 : 0);
PHP
[ $? -eq 0 ] || fail=1
echo "----"; [ $fail = 0 ] && echo "PREFLIGHT: ALL PASS" || { echo "PREFLIGHT: FAILED — do not continue (no backup, no rollback)"; exit 1; }
