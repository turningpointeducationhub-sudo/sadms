#!/usr/bin/env bash
# P28b RECOVERY MODE and the legacy-exception decision — the only writer of trip_reconciliation_control (M12).
#   bash tools/7_reconciliation_mode.sh status
#   bash tools/7_reconciliation_mode.sh pause-receipts "<why, 10+ chars>"   Record Receipt + Receive Rejected Return refuse
#   bash tools/7_reconciliation_mode.sh pause-all      "<why, 10+ chars>"   also Complete Plan, the legacy cancellation and
#                                                                           Close/Release that rely on an expected return
#   bash tools/7_reconciliation_mode.sh resume         "<why, 10+ chars>"
# P28c (unchanged values, wider meaning — DESIGN_P28c.md §12): RECEIPTS_PAUSED also refuses recoveries after loss,
#   damaged decisions that return goods to stock, stock-reducing corrections and sign-off; ALL_PAUSED refuses every P28b
#   and P28c write (shortage, loss, decisions, corrections, sign-off, reopen). Reads, print and Excel never pause.
#   bash tools/7_reconciliation_mode.sh legacy-exception enable|disable "<owner approval reference, 10+ chars>"
# Reads never pause: every P28b record stays visible with its label, the cancellation guard and the duplicate-receipt
# protections keep working, and nothing already recorded (returns, stock movements, history) is changed. A pause waits
# for receipts already in flight (row lock) and applies to every write that starts after it returns.
# Every change is appended to trip_reconciliation_control_log (old value, new value, note, server user).
set -euo pipefail
APP_ROOT="${APP_ROOT:-$HOME/domains/sadms.shop}"
CMD="${1:?usage: 7_reconciliation_mode.sh status|pause-receipts|pause-all|resume|legacy-exception ...}"
php -- "$APP_ROOT" "$@" "${USER:-unknown}" <<'PHP'
<?php
$args = array_slice($argv, 1);
$root = array_shift($args); $user = array_pop($args); $cmd = $args[0] ?? '';
$e = [];
foreach (file("$root/.env", FILE_IGNORE_NEW_LINES) as $l) { if (preg_match('/^\s*([A-Z0-9_]+)\s*=\s*(.*)$/', $l, $m)) { $e[$m[1]] = trim($m[2], " \t\"'"); } }
$db = new PDO('mysql:host=' . ($e['DB_HOST'] ?? '127.0.0.1') . ';port=' . ($e['DB_PORT'] ?? '3306') . ';dbname=' . $e['DB_NAME'] . ';charset=utf8mb4', $e['DB_USER'], $e['DB_PASS'] ?? '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$show = function () use ($db): void {
    $c = $db->query('SELECT go_live_at, writes_mode, legacy_cancel_exception, note, updated_at FROM trip_reconciliation_control WHERE id = 1')->fetch(PDO::FETCH_ASSOC);
    if ($c === false) { echo "control row missing (M12 not applied?)\n"; return; }
    printf("go-live (UTC): %s\nwrites:        %s%s\nlegacy cancellation exception: %s\nchanged:       %s\n", $c['go_live_at'] ?? 'NOT RECORDED',
        $c['writes_mode'], $c['note'] ? '  (' . $c['note'] . ')' : '', $c['legacy_cancel_exception'], $c['updated_at']);
    foreach ($db->query('SELECT changed_at, field, old_value, new_value, note, changed_via FROM trip_reconciliation_control_log ORDER BY id DESC LIMIT 5') as $r) {
        printf("  log %s  %s: %s -> %s  \"%s\"  (%s)\n", $r['changed_at'], $r['field'], $r['old_value'] ?? '-', $r['new_value'] ?? '-', $r['note'], $r['changed_via']);
    }
};
if ($cmd === 'status') { $show(); exit(0); }
[$field, $value, $note] = match ($cmd) {
    'pause-receipts' => ['writes_mode', 'RECEIPTS_PAUSED', $args[1] ?? ''],
    'pause-all' => ['writes_mode', 'ALL_PAUSED', $args[1] ?? ''],
    'resume' => ['writes_mode', 'ACTIVE', $args[1] ?? ''],
    'legacy-exception' => ['legacy_cancel_exception', match ($args[1] ?? '') { 'enable' => 'ENABLED', 'disable' => 'DISABLED', default => '' }, $args[2] ?? ''],
    default => [null, null, null],
};
if ($field === null || $value === '') { fwrite(fopen('php://stderr', 'w'), "REFUSED: unknown command\n"); exit(2); }
$note = trim((string) $note);
if (mb_strlen($note) < 10) { fwrite(fopen('php://stderr', 'w'), "REFUSED: give the reason (at least 10 characters)\n"); exit(2); }
$db->exec('SET SESSION innodb_lock_wait_timeout = 30');
$db->beginTransaction();
$c = $db->query('SELECT * FROM trip_reconciliation_control WHERE id = 1 FOR UPDATE')->fetch(PDO::FETCH_ASSOC); // waits for in-flight writes
if ($c === false) { fwrite(fopen('php://stderr', 'w'), "REFUSED: control row missing (apply M12 first)\n"); exit(2); }
if ($field === 'legacy_cancel_exception' && $value === 'ENABLED' && $c['go_live_at'] === null) {
    fwrite(fopen('php://stderr', 'w'), "REFUSED: go-live is not recorded yet (tools/4_install_backend.sh records it)\n"); exit(2);
}
if ($c[$field] === $value) { $db->rollBack(); echo "unchanged: $field is already $value\n"; $show(); exit(0); }
$db->prepare("UPDATE trip_reconciliation_control SET `$field` = :v" . ($field === 'writes_mode' ? ', note = :n' : '') . ' WHERE id = 1')
   ->execute($field === 'writes_mode' ? ['v' => $value, 'n' => $value === 'ACTIVE' ? null : mb_substr($note, 0, 200)] : ['v' => $value]);
$db->prepare('INSERT INTO trip_reconciliation_control_log (field, old_value, new_value, note, changed_via) VALUES (:f, :o, :n, :t, :v)')
   ->execute(['f' => $field, 'o' => $c[$field], 'n' => $value, 't' => mb_substr($note, 0, 500), 'v' => 'tools/7_reconciliation_mode.sh by ' . $user]);
$db->commit();
echo "changed: $field {$c[$field]} -> $value\n";
$show();
PHP
