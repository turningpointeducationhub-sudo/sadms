#!/usr/bin/env bash
# P25 STEP 1 — PREFLIGHT, READ-ONLY. Run on the server from the uploaded staging copy of this package:
#   cd ~/release_staging/P25_ACCESS_CONTROL_S1_S3_2026-10-12 && bash tools/1_preflight_readonly.sh
# Writes nothing. One DB connection. Prints PASS/FAIL/INFO lines only (hashes and counts, no secrets, no names).
# Every PASS/FAIL line must be PASS before going on. Any FAIL = stop (production changed since the package was built).
set -u
APP_ROOT="${APP_ROOT:-$HOME/domains/sadms.shop}"
PKG="$(cd "$(dirname "$0")/.." && pwd)"
fail=0
ok() { if [ "$2" = "yes" ]; then echo "PASS  $1"; else echo "FAIL  $1"; fail=1; fi; }

( cd "$PKG" && sha256sum -c --quiet SHA256SUMS >/dev/null 2>&1 ) && ok "package checksums (SHA256SUMS)" yes || ok "package checksums (SHA256SUMS)" no

# Live backend = the deployed P24 state (all 97 src files; temporary files, not <(...): no /dev/fd on this host)
T1="$(mktemp)"; T2="$(mktemp)"
( cd "$APP_ROOT" && find src -type f -name '*.php' | sort | xargs sha256sum ) | sort -k2 > "$T1"
sort -k2 "$PKG/backend/EXPECTED_PRODUCTION_SRC.sha256" > "$T2"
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
cmp -s "$T1" "$T2" && ok "live src/ = deployed P24 baseline (97 files; P26 accepted)" yes || ok "live src/ = deployed P24 baseline (97 files; P26 accepted)" no
rm -f "$T1" "$T2"
# The three files this package replaces, including the front controller (outside src/; last read live 2026-09-30)
while read -r sum file; do
  f="${file#./}"
  [ "$(sha256sum "$APP_ROOT/$f" | cut -d' ' -f1)" = "$sum" ] && ok "live $f = baseline ${sum:0:16}…" yes || ok "live $f = baseline ${sum:0:16}…" no
done < "$PKG/backend/BASELINE_FILES.sha256"

php -v | head -1 | grep -q 'PHP 8\.2\.' && ok "PHP 8.2 CLI" yes || ok "PHP 8.2 CLI" no
for f in $(cut -c67- "$PKG/backend/DEPLOY_FILES.sha256" | sed 's#^\./##'); do
  php -l "$PKG/backend/files/$f" >/dev/null 2>&1 && ok "php -l $f (package)" yes || ok "php -l $f (package)" no
done
free_mb=$(df -Pm "$HOME" | awk 'NR==2{print $4}'); [ "${free_mb:-0}" -gt 1024 ] && ok "free disk > 1 GB (${free_mb} MB)" yes || ok "free disk > 1 GB (${free_mb} MB)" no

php -- "$APP_ROOT" <<'PHP'
<?php
$root = $argv[1]; $env = [];
foreach (file("$root/.env", FILE_IGNORE_NEW_LINES) as $l) { if (preg_match('/^\s*([A-Z0-9_]+)\s*=\s*(.*)$/', $l, $m)) { $env[$m[1]] = trim($m[2], " \t\"'"); } }
$db = new PDO('mysql:host=' . ($env['DB_HOST'] ?? '127.0.0.1') . ';port=' . ($env['DB_PORT'] ?? '3306') . ';dbname=' . $env['DB_NAME'] . ';charset=utf8mb4', $env['DB_USER'], $env['DB_PASS'] ?? '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$one = fn ($s) => $db->query($s)->fetchColumn();
$p = fn ($label, $ok) => print(($ok ? 'PASS  ' : 'FAIL  ') . $label . "\n");
$p('retailers has credit_limit, credit_days, payment_terms, price_list_id, allow_direct_ordering, user_id, deleted_at',
   (int) $one("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'retailers' AND column_name IN ('credit_limit','credit_days','payment_terms','price_list_id','allow_direct_ordering','user_id','deleted_at')") === 7);
$p('refresh_tokens has user_id, session_id, revoked_at, expires_at',
   (int) $one("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'refresh_tokens' AND column_name IN ('user_id','session_id','revoked_at','expires_at')") === 4);
$p('migration ledger has 30 rows (no migration in this release)', (int) $one('SELECT COUNT(*) FROM schema_migrations') === 30);
// Counts only: retailer logins that this release will sign out on their next request (portal off or shop deleted,
// yet holding a live session). Expected small; recorded so the owner is not surprised by the sign-outs.
$n = (int) $one("SELECT COUNT(DISTINCT u.id) FROM users u JOIN refresh_tokens rt ON rt.user_id = u.id AND rt.revoked_at IS NULL AND rt.expires_at > NOW()
                  LEFT JOIN retailers r ON r.user_id = u.id AND r.deleted_at IS NULL
                 WHERE u.role = 'RETAILER' AND u.deleted_at IS NULL AND COALESCE(r.allow_direct_ordering, 0) <> 1");
print("INFO  retailer logins with a live session but portal off / shop deleted (will be signed out): $n\n");
PHP
[ $? -eq 0 ] || fail=1
echo "----"; [ $fail -eq 0 ] && echo "PREFLIGHT: ALL PASS" || { echo "PREFLIGHT: FAILED — do not continue"; exit 1; }
