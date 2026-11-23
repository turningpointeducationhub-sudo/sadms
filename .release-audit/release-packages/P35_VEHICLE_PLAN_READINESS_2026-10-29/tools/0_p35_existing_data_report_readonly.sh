#!/usr/bin/env bash
# P35 STEP 0 — EXISTING PLANS / DISPATCHED / OUT FOR DELIVERY REPORT, READ-ONLY. Run before P35's restrictions are switched
# on (and again as part of preflight). Works on the current production state (P34) and after P35 (no migration).
#   bash tools/0_p35_existing_data_report_readonly.sh            summary only
#   bash tools/0_p35_existing_data_report_readonly.sh --detail   + up to 100 order/plan numbers per section (no names)
# One connection, SET SESSION TRANSACTION READ ONLY, every statement capped at 30 s; writes nothing, prints no retailer,
# customer or person names. Sections:
#   1  plans by status; DRAFT/PLANNED plans holding a member that is not PACKED (still allowed — P35 keeps them, but they
#      cannot start until packed); DRAFT/PLANNED plans without a driver name/phone or whose vehicle/driver was deleted
#   1b every plan waiting to start: each reason Start Delivery Run would refuse it after P35 (NEW = P35 crew check,
#      OLD = already refused before P35), the admin-screen fix, and its active loading check (stale after Reopen)
#   2  DISPATCHED / OUT_FOR_DELIVERY orders by plan situation:
#        ON_RUNNING_PLAN   active member of a DISPATCHED plan (normal)
#        RELEASED          released for re-planning from a completed trip (existing re-plan path)
#        AFTER_TRIP        went out on a trip that is over, not released (existing Delivery Reconciliation path)
#        NO_PLAN (LEGACY)  never on any vehicle plan (generic Dispatched button) — the legacy set P35 must not strand
#   3  the P35 candidate pool: PACKED orders with no active plan, by India order date; APPROVED orders (not candidates)
#   4  orders sent out with the generic Dispatched button (no plan) since the P28d loading gate went live
#   5  per company: the P35 switch "dispatch only through a vehicle plan" (settings key vehicle_planning.required)
# Exit 0 = report printed; exit 1 = could not read.
set -u
APP_ROOT="${APP_ROOT:-$HOME/domains/sadms.shop}"
php -- "$APP_ROOT" "${1:-}" <<'PHP'
<?php
[$_, $root, $mode] = $argv; $e = [];
foreach (file("$root/.env", FILE_IGNORE_NEW_LINES) as $l) { if (preg_match('/^\s*([A-Z0-9_]+)\s*=\s*(.*)$/', $l, $m)) { $e[$m[1]] = trim($m[2], " \t\"'"); } }
try {
    $db = new PDO('mysql:host=' . ($e['DB_HOST'] ?? '127.0.0.1') . ';port=' . ($e['DB_PORT'] ?? '3306') . ';dbname=' . $e['DB_NAME'] . ';charset=utf8mb4', $e['DB_USER'], $e['DB_PASS'] ?? '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $db->exec('SET SESSION max_statement_time = 30'); $db->exec('SET SESSION TRANSACTION READ ONLY'); $db->beginTransaction();
    $q = fn (string $sql): array => $db->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    $detail = $mode === '--detail';
    $show = function (string $title, array $rows) use ($detail): void {
        printf("    %-60s %d\n", $title, count($rows));
        if ($detail) { foreach (array_slice($rows, 0, 100) as $r) { echo '      ' . implode('  ', array_map('strval', $r)) . "\n"; } }
    };
    $iso = $q('SELECT @@tx_isolation AS i, VERSION() AS v')[0];
    printf("database: %s, isolation %s\n", $iso['v'], $iso['i']);

    echo "1 VEHICLE PLANS\n";
    foreach ($q("SELECT status, COUNT(*) n FROM vehicle_plans GROUP BY status ORDER BY status") as $r) { printf("    %-60s %d\n", $r['status'], $r['n']); }
    $show('DRAFT/PLANNED plans with a member that is not PACKED', $q("
        SELECT vp.plan_number, vp.status, o.order_number, o.status AS order_status FROM vehicle_plans vp
          JOIN vehicle_plan_orders vpo ON vpo.vehicle_plan_id = vp.id AND vpo.active_order_id = vpo.order_id
          JOIN orders o ON o.id = vpo.order_id
         WHERE vp.status IN ('DRAFT','PLANNED') AND o.status <> 'PACKED' ORDER BY vp.plan_number, o.order_number"));
    $show('DRAFT/PLANNED plans missing driver name/phone, or deleted vehicle/driver', $q("
        SELECT vp.plan_number, vp.status,
               IF(TRIM(COALESCE(vp.driver_name,'')) = '' OR TRIM(COALESCE(vp.driver_phone,'')) = '', 'no driver name/phone', '') AS d,
               IF(v.id IS NULL OR v.deleted_at IS NOT NULL, 'vehicle deleted', '') AS v,
               IF(vp.driver_id IS NOT NULL AND (dr.id IS NULL OR dr.deleted_at IS NOT NULL), 'driver deleted', '') AS dd
          FROM vehicle_plans vp LEFT JOIN vehicles v ON v.id = vp.vehicle_id LEFT JOIN drivers dr ON dr.id = vp.driver_id
         WHERE vp.status IN ('DRAFT','PLANNED')
           AND (TRIM(COALESCE(vp.driver_name,'')) = '' OR TRIM(COALESCE(vp.driver_phone,'')) = '' OR v.id IS NULL OR v.deleted_at IS NOT NULL
                OR (vp.driver_id IS NOT NULL AND (dr.id IS NULL OR dr.deleted_at IS NOT NULL)))"));

    // 1b — every plan waiting to start, with each reason Start Delivery Run (Dispatch Vehicle) would refuse it after P35.
    // NEW = refused only from P35 (crew check); OLD = already refused before P35 (member not PACKED / gone).
    // Loading check: P28d's rule — only the active, unsuperseded check taken on the plan's current content_version can be
    // used; Reopen to Draft supersedes it (PLAN_REOPENED), so any correction below needs a new loading check once replanned.
    $gate = $db->query("SELECT loading_gate_go_live_at FROM trip_reconciliation_control WHERE id = 1")->fetchColumn();
    echo "1b PLANS WAITING TO START (DRAFT/PLANNED) — loading gate " . ($gate ? "live since $gate UTC" : 'NOT live') . "\n";
    $plans = $q("
        SELECT vp.id, vp.plan_number, vp.status, LEFT(vp.tenant_id, 8) AS company, vp.content_version,
               DATE(vp.plan_date) AS plan_date,
               TRIM(COALESCE(vp.driver_name,'')) = '' AS no_name, TRIM(COALESCE(vp.driver_phone,'')) = '' AS no_phone,
               (v.id IS NULL OR v.deleted_at IS NOT NULL) AS vehicle_deleted, COALESCE(v.is_active, 0) = 0 AS vehicle_inactive,
               (vp.driver_id IS NOT NULL AND (dr.id IS NULL OR dr.deleted_at IS NOT NULL)) AS driver_deleted,
               (vp.driver_id IS NOT NULL AND dr.id IS NOT NULL AND dr.deleted_at IS NULL AND dr.is_active = 0) AS driver_inactive,
               (SELECT COUNT(*) FROM vehicle_plan_orders x WHERE x.vehicle_plan_id = vp.id AND x.active_order_id = x.order_id) AS members,
               (SELECT GROUP_CONCAT(CONCAT(o.order_number, ' ', o.status) ORDER BY o.order_number SEPARATOR ', ')
                  FROM vehicle_plan_orders x JOIN orders o ON o.id = x.order_id
                 WHERE x.vehicle_plan_id = vp.id AND x.active_order_id = x.order_id AND (o.status <> 'PACKED' OR o.deleted_at IS NOT NULL)) AS not_packed,
               (SELECT CONCAT('#', c.check_no, ' ', c.result, IF(c.plan_content_version = vp.content_version, ' (current version)', ' (OLD version - stale)'))
                  FROM vehicle_plan_loading_checks c WHERE c.vehicle_plan_id = vp.id AND c.active_marker = 1 LIMIT 1) AS active_check
          FROM vehicle_plans vp LEFT JOIN vehicles v ON v.id = vp.vehicle_id LEFT JOIN drivers dr ON dr.id = vp.driver_id
         WHERE vp.status IN ('DRAFT','PLANNED') ORDER BY vp.status DESC, vp.plan_number");
    $blocked = 0;
    foreach (['PLANNED', 'DRAFT'] as $st) {
        printf("    %-60s %d\n", "$st plans", count(array_filter($plans, fn ($p) => $p['status'] === $st)));
    }
    foreach ($plans as $p) {
        $why = [];
        if ($p['vehicle_deleted']) { $why[] = 'NEW: vehicle deleted -> UI: Reopen to Draft, Edit, choose an active vehicle'; }
        if ($p['driver_deleted']) { $why[] = 'NEW: Driver Master record deleted -> UI: Reopen to Draft, Edit, choose another driver (or "No driver selected" + name/phone)'; }
        if ($p['no_name'] || $p['no_phone']) { $why[] = 'NEW: driver ' . ($p['no_name'] ? 'name' : '') . ($p['no_name'] && $p['no_phone'] ? '+' : '') . ($p['no_phone'] ? 'phone' : '') . ' empty -> UI: Reopen to Draft, Edit, choose a driver or type name and phone'; }
        if ($p['not_packed'] !== null) { $why[] = 'OLD: members not Packed: ' . $p['not_packed'] . ' -> UI: pack them (godown) or Reopen to Draft and remove them'; }
        $info = [];
        if ($p['vehicle_inactive'] && !$p['vehicle_deleted']) { $info[] = 'vehicle inactive (not a block; it cannot be re-chosen after a change)'; }
        if ($p['driver_inactive']) { $info[] = 'driver inactive (not a block; it cannot be re-chosen after a change)'; }
        if ($why !== []) { $blocked++; }
        $check = $p['active_check'] ?? 'none';
        echo sprintf("    %s %s [id %s.. company %s.. plan date %s, %d order(s)] loading check: %s%s\n", $p['plan_number'], $p['status'], substr($p['id'], 0, 8),
            $p['company'], $p['plan_date'], $p['members'], $check,
            ($why !== [] && $check !== 'none') ? ' -> superseded by Reopen; a NEW loading check is required after replanning' : '');
        foreach ($why as $w) { echo "        BLOCKED  $w\n"; }
        foreach ($info as $w) { echo "        note     $w\n"; }
        if ($why === []) { echo "        ready    (crew and member status OK" . ($gate ? '; still needs a current MATCHED loading check' : '') . ")\n"; }
    }
    printf("    %-60s %d\n", 'plans that would be refused at Start Delivery Run', $blocked);

    echo "2 DISPATCHED / OUT_FOR_DELIVERY ORDERS\n";
    $rows = $q("
        SELECT o.order_number, o.status, DATE(CONVERT_TZ(o.dispatched_at, '+00:00', '+05:30')) AS dispatched_ist,
               (SELECT vp.plan_number FROM vehicle_plan_orders x JOIN vehicle_plans vp ON vp.id = x.vehicle_plan_id
                 WHERE x.order_id = o.id AND x.active_order_id = x.order_id AND vp.status = 'DISPATCHED' LIMIT 1) AS running_plan,
               EXISTS (SELECT 1 FROM vehicle_plan_orders x WHERE x.order_id = o.id AND x.active_order_id IS NULL AND x.released_for_replan_at IS NOT NULL
                        AND NOT EXISTS (SELECT 1 FROM vehicle_plan_orders y WHERE y.order_id = o.id AND y.active_order_id = y.order_id)) AS released,
               EXISTS (SELECT 1 FROM vehicle_plan_orders x JOIN vehicle_plans vp ON vp.id = x.vehicle_plan_id
                        WHERE x.order_id = o.id AND x.removed_at IS NULL AND vp.dispatched_at IS NOT NULL) AS went_out,
               EXISTS (SELECT 1 FROM vehicle_plan_orders x WHERE x.order_id = o.id) AS ever_planned
          FROM orders o WHERE o.deleted_at IS NULL AND o.status IN ('DISPATCHED','OUT_FOR_DELIVERY') ORDER BY o.dispatched_at");
    $cls = ['ON_RUNNING_PLAN' => [], 'RELEASED' => [], 'AFTER_TRIP' => [], 'NO_PLAN (LEGACY)' => [], 'OTHER (removed/cancelled plan only)' => []];
    foreach ($rows as $r) {
        $k = $r['running_plan'] !== null ? 'ON_RUNNING_PLAN' : ($r['released'] ? 'RELEASED' : ($r['went_out'] ? 'AFTER_TRIP' : ($r['ever_planned'] ? 'OTHER (removed/cancelled plan only)' : 'NO_PLAN (LEGACY)')));
        $cls[$k][] = [$r['order_number'], $r['status'], 'dispatched ' . ($r['dispatched_ist'] ?? '?'), $r['running_plan'] ?? ''];
    }
    foreach (['DISPATCHED', 'OUT_FOR_DELIVERY'] as $st) {
        printf("  %s: %d\n", $st, count(array_filter($rows, fn ($r) => $r['status'] === $st)));
    }
    foreach ($cls as $k => $list) { $show($k, $list); }

    echo "3 P35 CANDIDATE POOL (PACKED, no active plan) BY INDIA ORDER DATE\n";
    foreach ($q("SELECT DATE(CONVERT_TZ(o.order_date, '+00:00', '+05:30')) d, COUNT(*) n FROM orders o
                  WHERE o.deleted_at IS NULL AND o.status = 'PACKED'
                    AND NOT EXISTS (SELECT 1 FROM vehicle_plan_orders x WHERE x.order_id = o.id AND x.tenant_id = o.tenant_id AND x.active_order_id = o.id)
                  GROUP BY d ORDER BY d DESC LIMIT 60") as $r) { printf("    %-60s %d\n", $r['d'], $r['n']); }
    printf("    %-60s %d\n", 'PACKED orders already on an active plan', (int) $db->query("SELECT COUNT(*) FROM orders o WHERE o.deleted_at IS NULL AND o.status = 'PACKED'
        AND EXISTS (SELECT 1 FROM vehicle_plan_orders x WHERE x.order_id = o.id AND x.active_order_id = o.id)")->fetchColumn());
    printf("    %-60s %d\n", 'APPROVED orders (not candidates until packed)', (int) $db->query("SELECT COUNT(*) FROM orders WHERE deleted_at IS NULL AND status = 'APPROVED'")->fetchColumn());

    echo "4 GENERIC DISPATCHED (NO PLAN) SINCE THE P28d LOADING GATE\n";
    if ($gate) {
        $st = $db->prepare("SELECT o.order_number, o.status, h.created_at FROM order_status_history h JOIN orders o ON o.id = h.order_id
             WHERE h.to_status = 'DISPATCHED' AND h.created_at >= ? AND NOT EXISTS (SELECT 1 FROM vehicle_plan_orders x JOIN vehicle_plans vp ON vp.id = x.vehicle_plan_id
                   WHERE x.order_id = o.id AND vp.dispatched_at IS NOT NULL AND ABS(TIMESTAMPDIFF(SECOND, vp.dispatched_at, h.created_at)) < 120)
             ORDER BY h.created_at");
        $st->execute([$gate]);
        $show("since $gate UTC", $st->fetchAll(PDO::FETCH_NUM));
    } else { echo "    loading gate not live on this database\n"; }
    echo "5 PER-COMPANY SWITCH: DISPATCH ONLY THROUGH A VEHICLE PLAN (default off)\n";
    foreach ($q("SELECT LEFT(t.id, 8) AS company, t.is_active, COALESCE(s.value, '(none)') AS value, s.updated_at
                   FROM tenants t LEFT JOIN settings s ON s.tenant_id = t.id AND s.`key` = 'vehicle_planning.required' ORDER BY t.created_at") as $r) {
        printf("    company %s.. %-8s %s%s\n", $r['company'], $r['is_active'] ? 'active' : 'inactive', $r['value'] === '1' ? 'ON' : 'off',
            $r['updated_at'] ? ' (changed ' . $r['updated_at'] . ' UTC)' : '');
    }
    $db->rollBack();
    exit(0);
} catch (Throwable $t) {
    fwrite(STDOUT, 'COULD NOT READ: ' . $t->getMessage() . "\n");
    exit(1);
}
PHP
