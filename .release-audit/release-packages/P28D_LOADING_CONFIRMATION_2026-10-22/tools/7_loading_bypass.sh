#!/usr/bin/env bash
# P28d EMERGENCY BYPASS of the loading-check requirement — SERVER TOOL ONLY (the application can never switch it on).
# OFF by default; never used by the deployment. Use only with the owner's explicit authorisation, e.g. if a P28d defect
# blocks every dispatch. While a window is in force, Dispatch Vehicle may be chosen "under emergency bypass" for a plan
# without a current Matched check; that trip is recorded and shown as "Loading not verified — emergency bypass". Every
# other dispatch safeguard is unchanged (plan status, member orders, stock availability, invoices once, duplicate-dispatch
# protection, roles, company), and the bypass is refused over a counted shortage that still applies.
#
#   bash tools/7_loading_bypass.sh status                                   read only
#   bash tools/7_loading_bypass.sh enable --minutes <1..1440> --reason "<10+ chars>" \
#        --authorised-by "<owner name>" --ref "<authorisation reference, 10+ chars>" --i-have-owner-authorisation
#   bash tools/7_loading_bypass.sh disable "<why, 10+ chars>"                ends the window in force now
#   bash tools/7_loading_bypass.sh record-expiry                             records every lapsed window as EXPIRED
#
# Expiry is automatic: a window stops applying at expires_at (database clock) without any write. enable, disable and
# record-expiry also record lapsed windows (ended_reason EXPIRED, ended_at = expires_at). Every change, and every dispatch
# that uses a window (written by the application), is in trip_reconciliation_control_log.
set -euo pipefail
APP_ROOT="${APP_ROOT:-$HOME/domains/sadms.shop}"
CMD="${1:?usage: 7_loading_bypass.sh status|enable|disable|record-expiry ...}"
php -- "$APP_ROOT" "${USER:-unknown}" "$@" <<'PHP'
<?php
$root = $argv[1]; $who = $argv[2]; $cmd = $argv[3]; $args = array_slice($argv, 4);
$e = []; foreach (file("$root/.env", FILE_IGNORE_NEW_LINES) as $l) { if (preg_match('/^\s*([A-Z0-9_]+)\s*=\s*(.*)$/', $l, $m)) { $e[$m[1]] = trim($m[2], " \t\"'"); } }
$db = new PDO('mysql:host=' . ($e['DB_HOST'] ?? '127.0.0.1') . ';port=' . ($e['DB_PORT'] ?? '3306') . ';dbname=' . $e['DB_NAME'] . ';charset=utf8mb4', $e['DB_USER'], $e['DB_PASS'] ?? '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$via = substr("tools/7_loading_bypass.sh by $who", 0, 80);
$die = function (string $m, int $c = 2): never { print("REFUSED: $m\n"); exit($c); }; // php reading its code from stdin has no STDOUT/STDERR constants
$log = function (string $old, string $new, string $note) use ($db, $via): void {
    $db->prepare('INSERT INTO trip_reconciliation_control_log (field, old_value, new_value, note, changed_via) VALUES (?, ?, ?, ?, ?)')
       ->execute(['loading_bypass', substr($old, 0, 40), substr($new, 0, 40), mb_substr($note, 0, 500), $via]);
};
$recordExpired = function () use ($db, $log): int {
    $n = 0;
    foreach ($db->query("SELECT * FROM loading_gate_bypass_windows WHERE ended_at IS NULL AND expires_at <= UTC_TIMESTAMP(3) FOR UPDATE")->fetchAll(PDO::FETCH_ASSOC) as $w) {
        $db->prepare("UPDATE loading_gate_bypass_windows SET ended_at = expires_at, ended_reason = 'EXPIRED', ended_note = 'expired at its bounded time', ended_via = ? WHERE id = ?")
           ->execute([substr('tools/7_loading_bypass.sh', 0, 80), $w['id']]);
        $log('ON until ' . substr($w['expires_at'], 0, 19), 'EXPIRED', "Emergency bypass window {$w['id']} expired at {$w['expires_at']} UTC (enabled {$w['enabled_at']} UTC by {$w['authorised_by']}, ref {$w['authorisation_ref']}).");
        print("recorded expiry of window {$w['id']} (expired {$w['expires_at']} UTC)\n"); $n++;
    }
    return $n;
};
$opt = function (string $name) use ($args): ?string { $i = array_search("--$name", $args, true); return $i === false ? null : ($args[$i + 1] ?? null); };
$gate = $db->query('SELECT loading_gate_go_live_at FROM trip_reconciliation_control WHERE id = 1')->fetchColumn();
$now = $db->query('SELECT UTC_TIMESTAMP(3)')->fetchColumn();

if ($cmd === 'status') {
    print('database time (UTC): ' . $now . "\n");
    print('loading gate:        ' . ($gate ? "live since $gate UTC" : 'not live') . "\n");
    $open = $db->query('SELECT * FROM loading_gate_bypass_windows WHERE ended_at IS NULL ORDER BY enabled_at DESC')->fetchAll(PDO::FETCH_ASSOC);
    if ($open === []) { print("emergency bypass:    OFF\n"); }
    foreach ($open as $w) {
        $inForce = $w['expires_at'] > $now;
        printf("emergency bypass:    %s  window %s  enabled %s UTC  expires %s UTC  by %s (ref %s)  reason: %s\n", $inForce ? 'IN FORCE' : 'LAPSED (expiry not yet recorded: run record-expiry)',
            $w['id'], $w['enabled_at'], $w['expires_at'], $w['authorised_by'], $w['authorisation_ref'], $w['reason']);
    }
    printf("windows ever: %d · dispatches that used a window: %d\n", $db->query('SELECT COUNT(*) FROM loading_gate_bypass_windows')->fetchColumn(),
        $db->query("SELECT COUNT(*) FROM vehicle_plans WHERE loading_evidence = 'EMERGENCY_BYPASS'")->fetchColumn());
    foreach ($db->query("SELECT changed_at, field, old_value, new_value, note FROM trip_reconciliation_control_log WHERE field IN ('loading_bypass','loading_bypass_used','loading_gate_go_live_at') ORDER BY id DESC LIMIT 8")->fetchAll(PDO::FETCH_NUM) as $r) {
        print('log  ' . implode(' | ', array_map('strval', $r)) . "\n");
    }
    exit(0);
}

$db->beginTransaction();
$db->query('SELECT id FROM trip_reconciliation_control WHERE id = 1 FOR UPDATE'); // one tool run at a time
if ($cmd === 'record-expiry') {
    $n = $recordExpired(); $db->commit(); print("lapsed windows recorded: $n\n"); exit(0);
}
if ($cmd === 'disable') {
    $why = trim((string) ($args[0] ?? ''));
    if (mb_strlen($why) < 10) { $db->rollBack(); $die('give the reason for ending the bypass (10+ characters)'); }
    $recordExpired();
    $w = $db->query('SELECT * FROM loading_gate_bypass_windows WHERE ended_at IS NULL AND expires_at > UTC_TIMESTAMP(3) FOR UPDATE')->fetch(PDO::FETCH_ASSOC);
    if ($w === false) { $db->commit(); print("emergency bypass is already OFF (nothing to disable)\n"); exit(0); }
    $db->prepare("UPDATE loading_gate_bypass_windows SET ended_at = UTC_TIMESTAMP(3), ended_reason = 'DISABLED', ended_note = ?, ended_via = ? WHERE id = ?")->execute([mb_substr($why, 0, 500), $via, $w['id']]);
    $log('ON until ' . substr($w['expires_at'], 0, 19), 'OFF (disabled)', "Emergency bypass window {$w['id']} ended early: $why");
    $db->commit(); print("emergency bypass OFF (window {$w['id']} ended at " . $db->query('SELECT UTC_TIMESTAMP(3)')->fetchColumn() . " UTC)\n"); exit(0);
}
if ($cmd === 'enable') {
    $min = $opt('minutes'); $reason = trim((string) $opt('reason')); $by = trim((string) $opt('authorised-by')); $ref = trim((string) $opt('ref'));
    if (!in_array('--i-have-owner-authorisation', $args, true)) { $db->rollBack(); $die('the owner must authorise the bypass explicitly; add --i-have-owner-authorisation only when they have'); }
    if ($min === null || !ctype_digit($min) || (int) $min < 1 || (int) $min > 1440) { $db->rollBack(); $die('--minutes must be a whole number from 1 to 1440 (24 hours at most)'); }
    if (mb_strlen($reason) < 10 || mb_strlen($by) < 2 || mb_strlen($ref) < 10) { $db->rollBack(); $die('--reason (10+ chars), --authorised-by (owner name) and --ref (authorisation reference, 10+ chars) are required'); }
    if (!$gate) { $db->rollBack(); $die('the loading gate is not live; there is nothing to bypass'); }
    $recordExpired();
    if ($db->query('SELECT COUNT(*) FROM loading_gate_bypass_windows WHERE ended_at IS NULL AND expires_at > UTC_TIMESTAMP(3)')->fetchColumn() > 0) { $db->rollBack(); $die('a bypass window is already in force (disable it first)'); }
    $id = sprintf('%04x%04x-%04x-4%03x-%04x-%012x', random_int(0, 0xffff), random_int(0, 0xffff), random_int(0, 0xffff), random_int(0, 0xfff), random_int(0x8000, 0xbfff), random_int(0, 0xffffffffffff));
    $db->prepare('INSERT INTO loading_gate_bypass_windows (id, enabled_at, expires_at, reason, authorised_by, authorisation_ref, enabled_via)
                  VALUES (?, UTC_TIMESTAMP(3), UTC_TIMESTAMP(3) + INTERVAL ? MINUTE, ?, ?, ?, ?)')->execute([$id, (int) $min, mb_substr($reason, 0, 500), mb_substr($by, 0, 120), mb_substr($ref, 0, 200), $via]);
    $w = $db->query("SELECT * FROM loading_gate_bypass_windows WHERE id = " . $db->quote($id))->fetch(PDO::FETCH_ASSOC);
    $log('OFF', 'ON until ' . substr($w['expires_at'], 0, 19), "Emergency bypass window $id enabled for $min minute(s), authorised by $by (ref $ref): $reason");
    $db->commit();
    print("emergency bypass IN FORCE: window $id from {$w['enabled_at']} until {$w['expires_at']} UTC — it ends by itself then.\n");
    print("Trips dispatched under it are recorded as \"Loading not verified — emergency bypass\". End it early with: bash tools/7_loading_bypass.sh disable \"<why>\"\n");
    exit(0);
}
$db->rollBack(); $die("unknown command '$cmd' (status|enable|disable|record-expiry)", 1);
PHP
