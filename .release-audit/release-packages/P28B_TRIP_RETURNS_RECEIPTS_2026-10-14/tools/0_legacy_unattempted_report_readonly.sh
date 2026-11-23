#!/usr/bin/env bash
# P28b STEP 0 — LEGACY NEVER-ATTEMPTED GOODS REPORT, READ-ONLY. Run only with the owner's authorisation (it reads business
# data). Works on the current production state (P27 or P28a; M12 not needed) and again as part of step 1.
#   bash tools/0_legacy_unattempted_report_readonly.sh            summary only
#   bash tools/0_legacy_unattempted_report_readonly.sh --detail   + up to 100 lines (order/plan numbers, SKU, quantities)
# One connection, SET SESSION TRANSACTION READ ONLY, every statement capped at 30 s; writes nothing, prints no retailer,
# customer or person names. Same formula P28b's Complete Plan uses: per trip membership and order line,
#   never-attempted U = planned on that trip (snapshot, else order quantity) − delivered − not accepted on that trip.
# Categories (orders DELIVERED or CANCELLED are skipped, like Complete Plan):
#   A  OPEN       U > 0 on a completed pre-P28b trip, order still DISPATCHED / OUT_FOR_DELIVERY, not released, not closed
#                 → the gap: P28b gives these no receipt path. Needs an owner decision before go-live if A > 0.
#   B  RELEASED   U > 0, membership released for re-planning (pre-P28b carry-over: re-dispatch without a second deduction)
#   C  CLOSED     U > 0, but the line has an active closure covering it (shortfall recorded; nothing restocked)
#   INFO          not-accepted quantity still pending on attempt lines (these DO have a receipt path), and manual stock
#                 adjustments (no order) on the affected products since the oldest affected dispatch (double-credit risk)
# Exit 0 = report printed (A may be > 0); exit 1 = could not read.
set -u
APP_ROOT="${APP_ROOT:-$HOME/domains/sadms.shop}"
php -- "$APP_ROOT" "${1:-}" <<'PHP'
<?php
[$_, $root, $mode] = $argv; $e = [];
foreach (file("$root/.env", FILE_IGNORE_NEW_LINES) as $l) { if (preg_match('/^\s*([A-Z0-9_]+)\s*=\s*(.*)$/', $l, $m)) { $e[$m[1]] = trim($m[2], " \t\"'"); } }
try {
    $db = new PDO('mysql:host=' . ($e['DB_HOST'] ?? '127.0.0.1') . ';port=' . ($e['DB_PORT'] ?? '3306') . ';dbname=' . $e['DB_NAME'] . ';charset=utf8mb4', $e['DB_USER'], $e['DB_PASS'] ?? '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $db->exec('SET SESSION max_statement_time = 30'); $db->exec('SET SESSION TRANSACTION READ ONLY'); $db->beginTransaction();
    $col = (int) $db->query("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'vehicle_plans' AND column_name = 'trip_returns_recorded_at'")->fetchColumn();
    $pre = $col === 1 ? 'vp.trip_returns_recorded_at IS NULL' : '1 = 1';   // before M12 every completed trip is pre-P28b
    $rows = $db->query("
      SELECT o.order_number, o.status AS order_status, vp.plan_number, DATE(vp.completed_at) AS completed_on, vp.dispatched_at,
             vpo.released_for_replan_at IS NOT NULL AS released, p.id AS product_id, p.sku, oi.unit_code,
             COALESCE(vpoi.planned_qty, oi.quantity) AS planned,
             COALESCE(t.d, 0) AS delivered, COALESCE(t.a, 0) AS not_accepted,
             COALESCE(vpoi.planned_qty, oi.quantity) - COALESCE(t.d, 0) - COALESCE(t.a, 0) AS u,
             COALESCE((SELECT SUM(c.qty) FROM partial_delivery_closures c WHERE c.order_item_id = oi.id AND c.reversed_at IS NULL), 0) AS closed
        FROM vehicle_plan_orders vpo
        JOIN vehicle_plans vp ON vp.id = vpo.vehicle_plan_id AND vp.status = 'COMPLETED' AND $pre
        JOIN orders o ON o.id = vpo.order_id AND o.deleted_at IS NULL AND o.status NOT IN ('DELIVERED', 'CANCELLED')
        JOIN order_items oi ON oi.order_id = o.id
        JOIN products p ON p.id = oi.product_id
        LEFT JOIN vehicle_plan_order_items vpoi ON vpoi.vehicle_plan_order_id = vpo.id AND vpoi.order_item_id = oi.id
        LEFT JOIN (SELECT de.vehicle_plan_id, dei.order_item_id, SUM(dei.delivered_qty) AS d, SUM(dei.rejected_qty) AS a
                     FROM delivery_event_items dei JOIN delivery_events de ON de.id = dei.delivery_event_id
                    GROUP BY de.vehicle_plan_id, dei.order_item_id) t ON t.vehicle_plan_id = vp.id AND t.order_item_id = oi.id
       WHERE vpo.removed_at IS NULL
         AND (vpoi.vehicle_plan_order_id IS NOT NULL OR NOT EXISTS (SELECT 1 FROM vehicle_plan_order_items x WHERE x.vehicle_plan_order_id = vpo.id))
      HAVING u > 0
       ORDER BY vp.completed_at, o.order_number, p.sku")->fetchAll(PDO::FETCH_ASSOC);
    $cat = ['A' => [], 'B' => [], 'C' => []];
    foreach ($rows as $r) {
        $k = $r['released'] ? 'B' : ((float) $r['closed'] >= (float) $r['u'] ? 'C' : 'A');
        $cat[$k][] = $r;
    }
    $sum = function (array $list): string {
        $by = [];
        foreach ($list as $r) { $by[$r['unit_code']] = ($by[$r['unit_code']] ?? 0) + (float) $r['u']; }
        return $by === [] ? '-' : implode(', ', array_map(fn ($u, $q) => rtrim(rtrim(number_format($q, 3, '.', ''), '0'), '.') . " $u", array_keys($by), $by));
    };
    $orders = fn (array $list): int => count(array_unique(array_column($list, 'order_number')));
    printf("schema: %s\n", $col === 1 ? 'M12 present (pre-P28b = completed without a P28b record)' : 'before M12 (every completed trip is pre-P28b)');
    foreach (['A' => 'OPEN — no receipt path in P28b', 'B' => 'RELEASED for re-planning (carry-over)', 'C' => 'CLOSED (shortfall recorded)'] as $k => $label) {
        printf("%s  %-40s orders %d, lines %d, never-attempted quantity %s\n", $k, $label, $orders($cat[$k]), count($cat[$k]), $sum($cat[$k]));
    }
    $pending = (int) $db->query("SELECT COUNT(*) FROM delivery_event_items dei JOIN delivery_events de ON de.id = dei.delivery_event_id
        JOIN orders o ON o.id = de.order_id AND o.status NOT IN ('CANCELLED') WHERE dei.rejected_qty > 0 AND dei.return_status = 'PENDING_RETURN'")->fetchColumn();
    printf("INFO  attempt lines with not-accepted goods still pending return (receivable with Receive Rejected Return): %d\n", $pending);
    $aff = array_values(array_unique(array_column(array_merge($cat['A'], $cat['B']), 'product_id')));
    if ($aff !== []) {
        $since = min(array_column(array_merge($cat['A'], $cat['B']), 'dispatched_at'));
        $in = implode(',', array_fill(0, count($aff), '?'));
        $st = $db->prepare("SELECT COUNT(*) FROM stock_movements WHERE order_id IS NULL AND type IN ('ADJUSTMENT', 'RETURN') AND product_id IN ($in) AND created_at >= ?");
        $st->execute([...$aff, $since]);
        printf("INFO  manual stock adjustments / returns without an order on those products since %s: %d (check none of them re-credited these goods)\n", $since, (int) $st->fetchColumn());
    }
    if ($mode === '--detail') {
        echo "detail (max 100 lines; no names):\ncat order_number          status            trip                completed   sku           unit planned delivered not_acc never_att closed\n";
        $n = 0;
        foreach (['A', 'B', 'C'] as $k) { foreach ($cat[$k] as $r) { if (++$n > 100) { break 2; }
            printf("%-3s %-20s %-17s %-19s %-11s %-13s %-4s %7s %9s %7s %9s %6s\n", $k, $r['order_number'], $r['order_status'], $r['plan_number'], $r['completed_on'],
                $r['sku'], $r['unit_code'], (float) $r['planned'], (float) $r['delivered'], (float) $r['not_accepted'], (float) $r['u'], (float) $r['closed']); } }
    }
    $db->rollBack();
    echo 'RESULT: ' . (count($cat['A']) === 0 ? 'no open legacy never-attempted goods (A = 0)' : 'A = ' . $orders($cat['A']) . ' order(s) need the owner\'s handling decision before P28b go-live') . "\n";
} catch (Throwable $t) {
    fwrite(fopen('php://stderr', 'w'), 'could not read: ' . $t->getMessage() . "\n"); exit(1);
}
PHP
