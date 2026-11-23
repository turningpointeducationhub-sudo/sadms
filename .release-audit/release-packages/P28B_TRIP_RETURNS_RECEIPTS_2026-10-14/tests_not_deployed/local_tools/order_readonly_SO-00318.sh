#!/usr/bin/env bash
# READ-ONLY look at one order (owner request 2026-10-15). One connection, READ ONLY transaction, 30 s per statement.
# Prints no retailer/customer/driver/recipient names, phones or addresses, and no free-text remarks.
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
$o = $q('SELECT id, order_number, status, source, order_date, approved_at, dispatched_at, delivered_at, cancelled_at, subtotal, taxable_amount, cgst_amount, sgst_amount, igst_amount, round_off, total_amount, total_weight_kg, item_count, payment_status, paid_amount, created_at, deleted_at FROM orders WHERE order_number = :n', ['n' => $num]);
$show('order', $o); if ($o === []) { exit(0); } $id = $o[0]['id'];
$show('order lines', $q('SELECT id, sku, unit_code, quantity, unit_price, tax_rate, taxable_amount, cgst_amount, sgst_amount, igst_amount, line_total, weight_kg FROM order_items WHERE order_id = :o ORDER BY id', ['o' => $id]));
$show('status history (no remarks)', $q("SELECT h.from_status, h.to_status, h.created_at, u.role AS by_role, h.remarks IS NOT NULL AND h.remarks <> '' AS has_remarks FROM order_status_history h LEFT JOIN users u ON u.id = h.changed_by_user_id WHERE h.order_id = :o ORDER BY h.created_at", ['o' => $id]));
$show('stock movements', $q('SELECT m.id, p.sku, m.type, m.quantity, m.balance_after, m.reference, m.created_at FROM stock_movements m JOIN products p ON p.id = m.product_id WHERE m.order_id = :o ORDER BY m.created_at', ['o' => $id]));
$show('current stock of those products', $q('SELECT p.sku, p.stock_qty FROM products p WHERE p.id IN (SELECT product_id FROM order_items WHERE order_id = :o)', ['o' => $id]));
$inv = $q('SELECT id, invoice_number, invoice_date, due_date, is_inter_state, subtotal, taxable_amount, cgst_amount, sgst_amount, igst_amount, round_off, total_amount, created_at FROM invoices WHERE order_id = :o', ['o' => $id]);
$show('invoice', $inv);
if ($inv !== []) {
    $show('invoice issue snapshot (exists / business date only)', $q('SELECT invoice_business_date, business_timezone, captured_at FROM invoice_issue_snapshots WHERE invoice_id = :i', ['i' => $inv[0]['id']]));
    $show('CA / Tally export batches containing this invoice', $q('SELECT b.batch_number, b.profile_version, b.date_from, b.date_to, b.generated_at, b.import_status, b.ca_confirmed_at FROM ca_export_batch_invoices bi JOIN ca_export_batches b ON b.id = bi.batch_id WHERE bi.invoice_id = :i ORDER BY b.generated_at', ['i' => $inv[0]['id']]));
}
$show('payments', $q('SELECT id, amount, method, paid_on, reversed_at, created_at FROM payments WHERE order_id = :o', ['o' => $id]));
$show('credit notes', $q('SELECT id, credit_note_number, status, total_amount, created_at, finalized_at FROM credit_notes WHERE order_id = :o', ['o' => $id]));
$show('refunds', $q('SELECT id, amount, payout_date, corrected_at, created_at FROM refunds WHERE order_id = :o', ['o' => $id]));
$show('delivery events (no recipient/notes)', $q('SELECT de.id, vp.plan_number, de.event_type, de.delivery_outcome, de.failure_reason, de.created_at FROM delivery_events de LEFT JOIN vehicle_plans vp ON vp.id = de.vehicle_plan_id WHERE de.order_id = :o ORDER BY de.created_at', ['o' => $id]));
$show('delivery event items', $q('SELECT dei.id, dei.order_item_id, dei.ordered_qty, dei.delivered_qty, dei.rejected_qty, dei.return_status FROM delivery_event_items dei JOIN delivery_events de ON de.id = dei.delivery_event_id WHERE de.order_id = :o', ['o' => $id]));
$show('physical return records', $q('SELECT id, order_item_id, returned_qty, disposition, stock_movement_id, reversed_at, created_at FROM delivery_rejection_returns WHERE order_id = :o', ['o' => $id]));
$show('closures', $q('SELECT id, order_item_id, qty, reversed_at, created_at FROM partial_delivery_closures WHERE order_id = :o', ['o' => $id]));
$show('vehicle trip memberships', $q('SELECT vpo.id, vp.plan_number, vp.status AS plan_status, vp.planned_at, vp.dispatched_at, vp.completed_at, vpo.removed_at, vpo.released_for_replan_at, vpo.active_order_id IS NOT NULL AS active FROM vehicle_plan_orders vpo JOIN vehicle_plans vp ON vp.id = vpo.vehicle_plan_id WHERE vpo.order_id = :o', ['o' => $id]));
$show('planned on the trip', $q('SELECT vpoi.order_item_id, vpoi.planned_qty, vpoi.planned_weight_kg FROM vehicle_plan_order_items vpoi WHERE vpoi.order_id = :o', ['o' => $id]));
$show('other orders on the same trip(s)', $q('SELECT vp.plan_number, o.order_number, o.status FROM vehicle_plan_orders x JOIN vehicle_plans vp ON vp.id = x.vehicle_plan_id JOIN orders o ON o.id = x.order_id WHERE x.removed_at IS NULL AND x.vehicle_plan_id IN (SELECT vehicle_plan_id FROM vehicle_plan_orders WHERE order_id = :o) AND x.order_id <> :o2 ORDER BY o.order_number', ['o' => $id, 'o2' => $id]));
$show('audit log entries for the order (action names only)', $q("SELECT action, created_at FROM audit_logs WHERE entity_id = :o ORDER BY created_at", ['o' => $id]));
$db->rollBack();
PHP
