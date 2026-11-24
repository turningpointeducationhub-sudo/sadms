#!/usr/bin/env bash
# READ-ONLY (owner request 2026-10-15): Atta unit/weight on SO/2026-27/00318 and CA batch 6 history. One READ ONLY
# transaction, 30 s per statement; no names, phones, addresses, IPs or free text. Access logs: only file names, a count
# and the timestamps of requests for batch 6's download URL (never the IP or user agent).
set -u
APP_ROOT="${APP_ROOT:-$HOME/domains/sadms.shop}"
OUT="$(php -- "$APP_ROOT" <<'PHP'
<?php
[$_, $root] = $argv; $e = [];
foreach (file("$root/.env", FILE_IGNORE_NEW_LINES) as $l) { if (preg_match('/^\s*([A-Z0-9_]+)\s*=\s*(.*)$/', $l, $m)) { $e[$m[1]] = trim($m[2], " \t\"'"); } }
$db = new PDO('mysql:host=' . ($e['DB_HOST'] ?? '127.0.0.1') . ';port=' . ($e['DB_PORT'] ?? '3306') . ';dbname=' . $e['DB_NAME'] . ';charset=utf8mb4', $e['DB_USER'], $e['DB_PASS'] ?? '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->exec('SET SESSION max_statement_time = 30'); $db->exec('SET SESSION TRANSACTION READ ONLY'); $db->beginTransaction();
$q = function (string $sql, array $p = []) use ($db): array { $s = $db->prepare($sql); $s->execute($p); return $s->fetchAll(PDO::FETCH_ASSOC); };
$show = function (string $t, array $rows): void { echo "== $t (" . count($rows) . ")\n"; foreach ($rows as $r) { echo '   ' . implode(' | ', array_map(fn ($k, $v) => "$k=" . ($v ?? 'NULL'), array_keys($r), $r)) . "\n"; } };
$show('SO/2026-27/00318 lines as saved (order-time snapshot)', $q("SELECT oi.sku, oi.unit_code, oi.quantity, oi.weight_kg, oi.bag_size_kg, oi.bag_size_pieces, oi.unit_price, oi.mrp
    FROM order_items oi JOIN orders o ON o.id = oi.order_id WHERE o.order_number = 'SO/2026-27/00318' ORDER BY oi.sku"));
$pid = $q("SELECT oi.product_id FROM order_items oi JOIN orders o ON o.id = oi.order_id JOIN products pp ON pp.id = oi.product_id WHERE o.order_number = 'SO/2026-27/00318' AND pp.sku LIKE '%ATTA%'")[0]['product_id'] ?? '';
$show('Atta product settings now (read only, not changed)', $q('SELECT p.sku, u.code AS stock_unit, u.decimal_places, p.weight_kg AS weight_per_unit_kg, p.bag_size_kg, p.bag_size_pieces, p.retailer_price, p.mrp, p.updated_at FROM products p LEFT JOIN units u ON u.id = p.unit_id WHERE p.id = :p', ['p' => $pid]));
$show('Atta product audit entries (action names/dates only)', $q('SELECT action, created_at FROM audit_logs WHERE entity_id = :p ORDER BY created_at', ['p' => $pid]));
$show('all Atta order lines by saved unit and kg per unit', $q("SELECT oi.unit_code, ROUND(oi.weight_kg / NULLIF(oi.quantity, 0), 3) AS kg_per_unit, oi.bag_size_kg, COUNT(*) AS line_count, MIN(o.order_date) AS first_order, MAX(o.order_date) AS last_order
    FROM order_items oi JOIN orders o ON o.id = oi.order_id WHERE oi.product_id = :p GROUP BY oi.unit_code, kg_per_unit, oi.bag_size_kg ORDER BY first_order", ['p' => $pid]));
$b = $q("SELECT id, batch_number, profile_version, date_from, date_to, invoice_count, total_invoice_value, file_sha256, file_bytes, generated_at, import_status, ca_confirmed_at,
    (SELECT role FROM users WHERE id = generated_by_user_id) AS generated_by_role FROM ca_export_batches WHERE batch_number = 6");
$show('CA batch 6', $b);
$show('CA batch 6 audit entries (action names/dates only)', $q('SELECT action, created_at FROM audit_logs WHERE entity_id = :b ORDER BY created_at', ['b' => $b[0]['id'] ?? '']));
$show('later CA batches overlapping September', $q("SELECT batch_number, profile_version, date_from, date_to, generated_at, import_status FROM ca_export_batches WHERE batch_number > 6 AND date_from <= '2026-09-30' AND date_to >= '2026-09-01' ORDER BY batch_number"));
$db->rollBack();
echo 'BATCH6_ID=' . ($b[0]['id'] ?? '') . "\n";
PHP
)"
echo "$OUT" | grep -v '^BATCH6_ID='
ID="$(echo "$OUT" | sed -n 's/^BATCH6_ID=//p')"
echo "== web access logs: requests for batch 6's download URL (count and timestamps only)"
FILES="$(ls -1 "$HOME"/logs/*access* "$HOME"/domains/sadms.shop/logs/*access* "$HOME"/domains/sadms.shop/access-logs/* 2>/dev/null | head -50)"
if [ -z "$FILES" ] || [ -z "$ID" ]; then echo "   no access log readable from this account (or no batch id) — download history: UNKNOWN"; else
  echo "   log files searched: $(echo "$FILES" | wc -l | tr -d ' ') (oldest entry per file is the limit of what can be known)"
  for f in $FILES; do first="$( (zcat -f "$f" 2>/dev/null | head -1 | grep -oE '\[[^]]+\]' | head -1) )"; echo "   $(basename "$f") starts $first"; done
  echo "   matches: $( (for f in $FILES; do zcat -f "$f" 2>/dev/null; done) | grep -c "/ca-export/sales/batches/$ID/download")"
  (for f in $FILES; do zcat -f "$f" 2>/dev/null; done) | grep "/ca-export/sales/batches/$ID/download" | grep -oE '\[[^]]+\] "[A-Z]+ [^ ]+' | sed -E 's#(\[[^]]+\]) "([A-Z]+) .*#   \1 \2 download.xlsx#' | head -20
fi
