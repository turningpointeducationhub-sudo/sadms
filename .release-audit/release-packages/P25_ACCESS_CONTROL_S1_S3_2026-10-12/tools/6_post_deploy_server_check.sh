#!/usr/bin/env bash
# P25 STEP 6 — POST-DEPLOY SERVER CHECK, READ-ONLY. One DB connection; hashes/counts only.
#   bash tools/6_post_deploy_server_check.sh <backup-dir-from-step-2>
set -u
APP_ROOT="${APP_ROOT:-$HOME/domains/sadms.shop}"
PKG="$(cd "$(dirname "$0")/.." && pwd)"
BK="${1:?usage: 6_post_deploy_server_check.sh <backup dir>}"
SITE="${SITE:-https://sadms.shop}"   # overridden only by the local rehearsal
fail=0
ok() { if [ "$2" = "yes" ]; then echo "PASS  $1"; else echo "FAIL  $1"; fail=1; fi; }
(cd "$APP_ROOT" && sed 's#  \./#  #' "$PKG/backend/DEPLOY_FILES.sha256" | sha256sum -c --quiet >/dev/null 2>&1) && ok "installed backend files = package (3)" yes || ok "installed backend files = package (3)" no
T1="$(mktemp)"; T2="$(mktemp)"
(cd "$APP_ROOT" && find src -type f -name '*.php' ! -path src/Http/Controllers/AuthController.php ! -path src/Http/Controllers/RetailerController.php | sort | xargs sha256sum) | sort -k2 > "$T1"
grep -v -e ' src/Http/Controllers/AuthController.php$' -e ' src/Http/Controllers/RetailerController.php$' "$PKG/backend/EXPECTED_PRODUCTION_SRC.sha256" | sort -k2 > "$T2"
# P26 (the companion remediation package) may already be live. Its src files are accepted only in exactly their
# packaged form (P26's DEPLOY hashes, backend/COMPANION_DEPLOYED_SRC.sha256) and only all together; any other
# difference — including a half-installed P26 — still fails. Normalised to the P24 hash before comparing.
COMP="$PKG/backend/COMPANION_DEPLOYED_SRC.sha256"
comp_live=$(awk 'NR==FNR{c[$2]=$1;n++;next} ($2 in c)&&$1==c[$2]{m++} END{print m+0 "/" n}' "$COMP" "$T1")
awk 'NR==FNR{c[$2]=$1;next} FILENAME==ARGV[2]{e[$2]=$1;next} {s=$1; if(($2 in c)&&s==c[$2])s=e[$2]; print s "  " $2}' "$COMP" "$PKG/backend/EXPECTED_PRODUCTION_SRC.sha256" "$T1" > "$T1.n"; mv -f "$T1.n" "$T1"
case "$comp_live" in
  0/*) echo "INFO  P26 not installed (its files are the P24 baseline)";;
  "${comp_live#*/}/${comp_live#*/}") echo "INFO  P26 installed in exactly its packaged form ($comp_live files) — accepted";;
  *) ok "P26 files either all P24 or all P26 (found $comp_live installed)" no;;
esac
changed=$(diff "$T1" "$T2" | grep -c '^[<>]'); rm -f "$T1" "$T2"
ok "all other src files unchanged (differences: $changed)" "$([ "$changed" = 0 ] && echo yes || echo no)"
code=$(curl -s -o /dev/null -w '%{http_code}' "$SITE/api/v1/auth/me")
ok "anonymous GET /auth/me answers 401 (front controller loads; got $code)" "$([ "$code" = 401 ] && echo yes || echo no)"
php -- "$APP_ROOT" "$BK/business_counts_before.tsv" <<'PHP'
<?php
[$_, $root, $before] = $argv; $env = [];
foreach (file("$root/.env", FILE_IGNORE_NEW_LINES) as $l) { if (preg_match('/^\s*([A-Z0-9_]+)\s*=\s*(.*)$/', $l, $m)) { $env[$m[1]] = trim($m[2], " \t\"'"); } }
$db = new PDO('mysql:host=' . ($env['DB_HOST'] ?? '127.0.0.1') . ';port=' . ($env['DB_PORT'] ?? '3306') . ';dbname=' . $env['DB_NAME'] . ';charset=utf8mb4', $env['DB_USER'], $env['DB_PASS'] ?? '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$p = fn ($l, $ok) => print(($ok ? 'PASS  ' : 'FAIL  ') . $l . "\n");
foreach (file($before, FILE_IGNORE_NEW_LINES) as $line) {
    [$t, $n] = explode("\t", $line);
    $now = (int) $db->query("SELECT COUNT(*) FROM `$t`")->fetchColumn();
    $p(sprintf('%-18s before %d, now %d (%s)', $t, $n, $now, $t === 'schema_migrations' ? 'must be unchanged' : 'may only grow through normal use'),
        $t === 'schema_migrations' ? $now === (int) $n : $now >= (int) $n);
}
PHP
[ $? -eq 0 ] || fail=1
echo "----"; [ $fail -eq 0 ] && echo "SERVER CHECK: ALL PASS" || { echo "SERVER CHECK: FAILED — consider rollback (tools/9_rollback.sh)"; exit 1; }
