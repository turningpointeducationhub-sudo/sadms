# P28b1 shared helpers (sourced by the tools; not run on its own).
APP_ROOT="${APP_ROOT:-$HOME/domains/sadms.shop}"
PKG="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
PUB="$APP_ROOT/public_html"
fail=0
ok() { if [ "$2" = "yes" ]; then echo "PASS  $1"; else echo "FAIL  $1"; fail=1; fi; }
h16() { sha256sum "$1" | cut -c1-16; }
NEW_INDEX="$(grep '  \./index.html$' "$PKG/frontend/UPLOAD_FILES.sha256" | cut -c1-16)"
OLD_INDEX="$(cut -c1-16 "$PKG/frontend/LIVE_INDEX_BEFORE.txt")"
# whole live src/ against the deployed P28b state (99 files) — P28b1 never changes the backend
src_diff() { local a b n; a="$(mktemp)"; b="$(mktemp)"
  ( cd "$APP_ROOT" && find src -type f -name '*.php' | sort | xargs sha256sum ) | sed 's#  \./#  #' | sort -k2 > "$a"
  sed 's#  \./#  #' "$PKG/backend/EXPECTED_SRC_P28B.sha256" | sort -k2 > "$b"
  n=$(diff "$a" "$b" | grep -c '^[<>]'); rm -f "$a" "$b"; echo "$n"; }
# Read-only database snapshot of what P28b owns: ledger, M12 objects, control row + log, P28b records (fingerprints).
db_snapshot() {
php -- "$APP_ROOT" <<'PHP'
<?php
$root = $argv[1]; $e = [];
foreach (file("$root/.env", FILE_IGNORE_NEW_LINES) as $l) { if (preg_match('/^\s*([A-Z0-9_]+)\s*=\s*(.*)$/', $l, $m)) { $e[$m[1]] = trim($m[2], " \t\"'"); } }
$db = new PDO('mysql:host=' . ($e['DB_HOST'] ?? '127.0.0.1') . ';port=' . ($e['DB_PORT'] ?? '3306') . ';dbname=' . $e['DB_NAME'] . ';charset=utf8mb4', $e['DB_USER'], $e['DB_PASS'] ?? '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->exec('SET SESSION max_statement_time = 30'); $db->exec('SET SESSION TRANSACTION READ ONLY'); $db->beginTransaction();
$one = fn (string $q) => $db->query($q)->fetchColumn();
$fp = fn (string $q) => md5(json_encode($db->query($q)->fetchAll(PDO::FETCH_NUM)));
$out = [
  'schema_migrations' => $one('SELECT COUNT(*) FROM schema_migrations'),
  'm12_ledger_row' => $one("SELECT COUNT(*) FROM schema_migrations WHERE filename LIKE '%2026_10_13_trip_return_expectations%'"),
  'm12_trigger' => $one("SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE() AND TRIGGER_NAME = 'trg_drr_source_id'"),
  'm12_tables' => $one("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('trip_return_expectations','trip_reconciliation_control','trip_reconciliation_control_log')"),
  'control_row' => $fp('SELECT go_live_at, writes_mode, legacy_cancel_exception FROM trip_reconciliation_control ORDER BY id'),
  'control_desc' => implode(' / ', $db->query('SELECT COALESCE(go_live_at, "-"), writes_mode, legacy_cancel_exception FROM trip_reconciliation_control WHERE id = 1')->fetch(PDO::FETCH_NUM) ?: ['missing']),
  'control_log' => $fp('SELECT * FROM trip_reconciliation_control_log ORDER BY 1'),
  'return_records' => $one('SELECT COUNT(*) FROM delivery_rejection_returns'),
  'return_records_fp' => $fp('SELECT * FROM delivery_rejection_returns ORDER BY id'),
  'expectations' => $one('SELECT COUNT(*) FROM trip_return_expectations'),
  'expectations_fp' => $fp('SELECT * FROM trip_return_expectations ORDER BY id'),
];
foreach ($out as $k => $v) { echo "$k\t$v\n"; }
$db->rollBack();
PHP
}
# HTTP: GET a URL, print the status code and the sha256 of the body.
http_get() { local tmp code; tmp="$(mktemp)"; code=$(curl -s -o "$tmp" -w '%{http_code}' --max-time 20 "$1"); echo "$code $(sha256sum "$tmp" | cut -d' ' -f1)"; rm -f "$tmp"; }
SITE_URL="${SITE_URL:-https://sadms.shop}"
