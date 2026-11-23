#!/usr/bin/env bash
# READ-ONLY: orders on a dispatched vehicle trip that are DELIVERED but have no per-line delivery record (older
# whole-order delivery route). One READ ONLY transaction; order/trip numbers and counts only.
php -- "$HOME/domains/sadms.shop" <<'PHP'
<?php
[$_, $root] = $argv; $e = [];
foreach (file("$root/.env", FILE_IGNORE_NEW_LINES) as $l) { if (preg_match('/^\s*([A-Z0-9_]+)\s*=\s*(.*)$/', $l, $m)) { $e[$m[1]] = trim($m[2], " \t\"'"); } }
$db = new PDO('mysql:host=' . ($e['DB_HOST'] ?? '127.0.0.1') . ';port=' . ($e['DB_PORT'] ?? '3306') . ';dbname=' . $e['DB_NAME'] . ';charset=utf8mb4', $e['DB_USER'], $e['DB_PASS'] ?? '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->exec('SET SESSION max_statement_time = 30'); $db->exec('SET SESSION TRANSACTION READ ONLY'); $db->beginTransaction();
$rows = $db->query("SELECT o.order_number, vp.plan_number, vp.status AS plan_status,
        (SELECT COUNT(*) FROM delivery_events de WHERE de.order_id = o.id AND de.vehicle_plan_id = vp.id AND de.event_type = 'DELIVERED') AS delivered_events_on_trip,
        (SELECT COUNT(*) FROM vehicle_plan_orders x JOIN vehicle_plans y ON y.id = x.vehicle_plan_id WHERE x.order_id = o.id AND x.removed_at IS NULL AND y.dispatched_at IS NOT NULL) AS dispatched_trips
   FROM orders o JOIN vehicle_plan_orders vpo ON vpo.order_id = o.id AND vpo.removed_at IS NULL JOIN vehicle_plans vp ON vp.id = vpo.vehicle_plan_id AND vp.dispatched_at IS NOT NULL
  WHERE o.status = 'DELIVERED' AND o.deleted_at IS NULL
    AND NOT EXISTS (SELECT 1 FROM delivery_event_items dei JOIN delivery_events de ON de.id = dei.delivery_event_id WHERE de.order_id = o.id)
  ORDER BY vp.plan_number, o.order_number")->fetchAll(PDO::FETCH_ASSOC);
echo 'orders DELIVERED by the whole-order route on a dispatched vehicle trip (no per-line delivery record): ' . count($rows) . "\n";
foreach ($rows as $r) { echo "   {$r['order_number']} on {$r['plan_number']} ({$r['plan_status']}) — DELIVERED events on that trip: {$r['delivered_events_on_trip']}, dispatched trips for the order: {$r['dispatched_trips']}\n"; }
$db->rollBack();
PHP
