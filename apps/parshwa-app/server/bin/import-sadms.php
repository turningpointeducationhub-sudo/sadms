<?php
/**
 * Copies the product catalogue from SADMS into this shop: names, rates, MRP, categories, brands,
 * pack sizes, descriptions, stock, HSN, GST and the real product photos.
 *
 * SADMS is only READ: its database is opened in a read-only transaction and photos are copied, never moved.
 *
 *   php bin/import-sadms.php --sadms-env=PATH/.env --sadms-public=PATH/public_html --dry-run
 *   php bin/import-sadms.php --sadms-env=PATH/.env --sadms-public=PATH/public_html --replace [--wipe-orders]
 *
 * --sadms-env      the SADMS .env file (DB_HOST, DB_PORT, DB_NAME, DB_USER, DB_PASS)
 * --sadms-public   the SADMS folder that contains uploads/ (where its product photos are)
 * --dry-run        show what would be imported; change nothing
 * --replace        remove this shop's products and categories that are not in SADMS (sample data)
 * --wipe-orders    also delete this shop's TEST orders and ratings, so sample products can be removed
 * --uploads=DIR    where this shop keeps photos (default: public_html/uploads/products next to this server folder)
 * --tenant=ID      only needed if the SADMS database holds more than one company
 *
 * Everyday syncing is easier from the admin panel: Settings > Re-sync from SADMS.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require dirname(__DIR__) . '/bootstrap.php';

$o = getopt('', ['sadms-env:', 'sadms-public:', 'dry-run', 'replace', 'wipe-orders', 'uploads:', 'tenant:']);
function out(string $s): void { echo $s, "\n"; }
function stop(string $s): void { fwrite(STDERR, "ERROR: $s\n"); exit(1); }

$paths = sadms_paths();
$env = $o['sadms-env'] ?? ($paths['env'] ?? '');
$public = $o['sadms-public'] ?? ($paths['public'] ?? '');
if ($env === '') {
    stop('Give the SADMS .env file with --sadms-env=PATH');
}
try {
    $items = sadms_read($env, $public, $o['tenant'] ?? null);
} catch (Throwable $e) {
    stop($e->getMessage());
}
$photos = count(array_filter($items, fn($it) => $it['photo']));
$cats = [];
foreach ($items as $it) {
    $cats[$it['category']] = ($cats[$it['category']] ?? 0) + 1;
}
out(count($items) . ' products to import, ' . $photos . ' with a photo found.');
out('Categories: ' . implode(', ', array_map(fn($k, $v) => "$k ($v)", array_keys($cats), $cats)));
foreach ($items as $it) {
    out(sprintf('  %-28s %-40s %-12s ₹%-8s MRP ₹%-8s GST %-5s HSN %-8s stock %-8d %s', $it['sku'], mb_strimwidth($it['name'], 0, 40, '…'), $it['size'], $it['price'], $it['mrp'], $it['gst_rate'] . '%', $it['hsn'] ?: '-', $it['stock'], $it['photo'] ? 'photo' : 'NO PHOTO'));
}
if (isset($o['dry-run'])) {
    out('Dry run: nothing was changed.');
    exit(0);
}
try {
    $stats = sadms_apply($items, ['uploads' => $o['uploads'] ?? null, 'replace' => isset($o['replace']), 'wipe_orders' => isset($o['wipe-orders'])]);
} catch (Throwable $e) {
    stop($e->getMessage());
}
out(sprintf('Done: %d added, %d updated, %d photos copied.', $stats['created'], $stats['updated'], $stats['photos']));
if (isset($o['wipe-orders'])) {
    out("Test orders deleted: {$stats['orders_deleted']}.");
}
if (isset($o['replace'])) {
    out("Sample products removed: {$stats['removed']}, hidden (had orders): {$stats['hidden']}, empty categories removed: {$stats['cats_removed']}.");
}
