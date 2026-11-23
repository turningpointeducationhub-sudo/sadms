#!/usr/bin/env bash
# READ-ONLY supplement for SO/2026-27/00318 (owner request 2026-10-15): its trip, every stock credit on its two products
# since its dispatch, and anything else that mentions the order. READ ONLY transaction, 30 s per statement; no names,
# phones, addresses or free text are printed (remarks/descriptions are only searched, never shown).
set -u
APP_ROOT="${APP_ROOT:-$HOME/domains/sadms.shop}"
php -- "$APP_ROOT" "SO/2026-27/00318" <<'PHP'
<?php
[$_, $root, $num] = $argv; $e = [];
foreach (file("$root/.env", FILE_IGNORE_NEW_LINES) as $l) { if (preg_match('/^\s*([A-Z0-9_]+)\s*=\s*(.*)$/', $l, $m)) { $e[$m[1]] = trim($m[2], " \t\"'"); } }
$db = new PDO('mysql:host=' . ($e['DB_HOST'] ?? '127.0.0.1') . ';port=' . ($e['DB_PORT'] ?? '3306') . ';dbname=' . $e['DB_NAME'] . ';charset=utf8mb4', $e['DB_USER'], $e['DB_PASS'] ?? '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->exec('SET SESSION max_statement_time = 30'); $db->exec('SET SESSION TRANSACTION READ ONLY'); $db->beginTransaction();
$q = function (string $sql, array $p = []) use ($db): array { $s = $db->prepare($sql); $s->execute($p); return $s->fetchAll(PDO::FETCH_ASSOC); };
$show = function (string $title, array $rows): void { echo "== $title (" . count($rows) . ")\n"; foreach ($rows as $r) { echo '   ' . implode(' | ', array_map(fn ($k, $v) => "$k=" . ($v ?? 'NULL'), array_keys($r), $r)) . "\n"; } };
$o = $q('SELECT id, dispatched_at, tenant_id FROM orders WHERE order_number = :n', ['n' => $num])[0];
$show('trip VP/2026-27/00008', $q("SELECT vp.id, vp.plan_number, vp.plan_date, vp.status, vp.planned_at, vp.dispatched_at, vp.completed_at, cu.role AS completed_by_role, cr.role AS created_by_role,
    vp.completion_notes IS NOT NULL AND vp.completion_notes <> '' AS has_completion_notes, vp.notes IS NOT NULL AND vp.notes <> '' AS has_notes, vp.godown_id IS NOT NULL AS has_godown, vp.deleted_at
    FROM vehicle_plans vp LEFT JOIN users cu ON cu.id = vp.completed_by_user_id LEFT JOIN users cr ON cr.id = vp.created_by_user_id WHERE vp.plan_number = 'VP/2026-27/00008'"));
$show('trip stops', $q("SELECT s.id, s.sequence_no, s.created_at FROM vehicle_plan_stops s JOIN vehicle_plans vp ON vp.id = s.vehicle_plan_id WHERE vp.plan_number = 'VP/2026-27/00008'"));
$show('delivery events on the trip (any order, no recipient/notes)', $q("SELECT de.event_type, de.delivery_outcome, de.stop_arrival_flag, de.created_at FROM delivery_events de JOIN vehicle_plans vp ON vp.id = de.vehicle_plan_id WHERE vp.plan_number = 'VP/2026-27/00008'"));
$show('trip-plan audit entries (action names only)', $q("SELECT a.action, a.created_at FROM audit_logs a JOIN vehicle_plans vp ON vp.id = a.entity_id WHERE vp.plan_number = 'VP/2026-27/00008' ORDER BY a.created_at"));
$pids = array_column($q('SELECT product_id FROM order_items WHERE order_id = :o', ['o' => $o['id']]), 'product_id');
$in = implode(',', array_fill(0, count($pids), '?'));
$st = $db->prepare("SELECT p.sku, m.type, m.order_id IS NULL AS no_order, COUNT(*) AS movements, SUM(m.quantity) AS total_qty, MIN(m.created_at) AS first, MAX(m.created_at) AS last
    FROM stock_movements m JOIN products p ON p.id = m.product_id WHERE m.product_id IN ($in) AND m.created_at >= ? GROUP BY p.sku, m.type, m.order_id IS NULL ORDER BY p.sku, m.type");
$st->execute([...$pids, $o['dispatched_at']]); $show('all stock movements on Atta / Udid Dal since that dispatch, by type', $st->fetchAll(PDO::FETCH_ASSOC));
$st = $db->prepare("SELECT m.id, p.sku, m.type, m.quantity, m.balance_after, m.created_at FROM stock_movements m JOIN products p ON p.id = m.product_id
    WHERE m.product_id IN ($in) AND m.created_at >= ? AND m.order_id IS NULL AND m.quantity > 0 ORDER BY m.created_at");
$st->execute([...$pids, $o['dispatched_at']]); $show('every stock CREDIT not tied to an order on those products since then (opening stock, purchases, adjustments)', $st->fetchAll(PDO::FETCH_ASSOC));
$show('stock movements of OTHER orders / no order whose reference or remarks mention the order number',
    $q("SELECT m.id, m.type, m.quantity, m.created_at, m.order_id IS NULL AS no_order FROM stock_movements m WHERE (m.reference LIKE :n OR m.remarks LIKE :n2) AND (m.order_id IS NULL OR m.order_id <> :o)", ['n' => "%$num%", 'n2' => "%$num%", 'o' => $o['id']]));
$show('audit entries elsewhere whose description mentions the order number (action/entity only)',
    $q("SELECT action, entity_type, created_at FROM audit_logs WHERE description LIKE :n AND (entity_id IS NULL OR entity_id <> :o)", ['n' => "%$num%", 'o' => $o['id']]));
$show('re-planning: release / later memberships', $q('SELECT vp.plan_number, vpo.released_for_replan_at, vpo.removed_at FROM vehicle_plan_orders vpo JOIN vehicle_plans vp ON vp.id = vpo.vehicle_plan_id WHERE vpo.order_id = :o', ['o' => $o['id']]));
$db->rollBack();
PHP
