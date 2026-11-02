<?php
declare(strict_types=1);

/*
 * Copying the catalogue from SADMS. SADMS is only READ: its database is opened in a read-only
 * transaction and photos are copied, never moved. Used by bin/import-sadms.php and the admin
 * "Re-sync from SADMS" button.
 */

/** Paths from config.php: 'sadms' => ['env' => '/home/.../sadms.shop/.env', 'public' => '/home/.../sadms.shop/public_html']. */
function sadms_paths(): ?array
{
    $env = (string) cfg('sadms.env', '');
    $public = (string) cfg('sadms.public', '');
    return $env !== '' && is_file($env) ? ['env' => $env, 'public' => $public] : null;
}

function sadms_num($x): string
{
    return rtrim(rtrim(number_format((float) $x, 3, '.', ''), '0'), '.');
}

function shop_category(array $r): string
{
    $c = trim((string) ($r['category'] ?? ''));
    if ($c !== '') {
        $top = trim(preg_split('#\s*/\s*#', $c)[0]);
        return mb_convert_case(mb_strtolower($top), MB_CASE_TITLE) ?: 'Other';
    }
    return preg_match('/\bbag\b/i', $r['name']) ? 'Kirana Bags' : 'Other';
}
function shop_sku(array $r, array &$used): string
{
    $name = (string) $r['name'];
    $base = preg_match('/\(([^()]*[A-Za-z][^()]*)\)\s*$/u', $name, $m) ? $m[1] : $name;
    $code = strtoupper(trim(preg_replace('/[^A-Za-z0-9]+/', '-', $base), '-'));
    if ($code === '') {
        $code = 'P-' . strtoupper(substr(preg_replace('/[^a-f0-9]/i', '', (string) $r['id']), 0, 8));
    }
    $code = substr($code, 0, 36);
    $try = $code;
    for ($i = 2; isset($used[$try]); $i++) {
        $try = $code . '-' . $i;
    }
    $used[$try] = true;
    return $try;
}
function shop_size(array $r, string $cat, callable $num): string
{
    if ($cat === 'Kirana Bags') {
        return (int) $r['pack_size'] > 1 ? ((int) $r['pack_size']) . ' pcs' : '1 pack';
    }
    // The SADMS rate is for the selling unit (weight_kg, usually 1 kg). bag_size_kg is only the wholesale
    // bag the shop buys in, so it is never used as the pack size.
    if ((float) $r['weight_kg'] > 0) {
        $kg = (float) $r['weight_kg'];
        return $kg >= 1 ? $num($kg) . ' kg' : $num($kg * 1000) . ' g';
    }
    if ((float) $r['volume_ltr'] > 0) {
        $l = (float) $r['volume_ltr'];
        return $l >= 1 ? $num($l) . ' L' : $num($l * 1000) . ' ml';
    }
    if (preg_match('/(\d+(?:\.\d+)?)\s*(kg|gm|g|ml|ltr|l)\b/i', (string) $r['name'], $m)) {
        $u = strtolower($m[2]);
        return $num($m[1]) . ' ' . ($u === 'gm' ? 'g' : ($u === 'ltr' ? 'L' : $u));
    }
    $unit = strtoupper((string) $r['unit']);
    if ($unit === 'KG') {
        return '1 kg';
    }
    return $unit === 'LTR' ? '1 L' : '1 pc';
}

function find_photo(string $ref, $sadmsUploads): ?string
{
    if ($ref === '' || str_starts_with($ref, 'data:')) {
        return null;
    }
    $path = parse_url($ref, PHP_URL_PATH) ?: '';
    $pos = strpos($path, '/uploads/');
    if ($pos !== false && $sadmsUploads) {
        $rel = substr($path, $pos + strlen('/uploads/'));
        $file = realpath($sadmsUploads . '/' . $rel);
        if ($file && str_starts_with($file, $sadmsUploads . '/') && is_file($file)) {
            return $file;
        }
    }
    if (preg_match('#^https?://#i', $ref)) {
        return $ref; // downloaded later
    }
    return null;
}

/** Copies (never moves) a photo, shrinking big ones to 1000px JPEG when GD is available. Returns the new file name. */
function copy_photo(string $from, string $uploads, string $prefix): ?string
{
    $data = null;
    if (preg_match('#^https?://#i', $from)) {
        $ctx = stream_context_create(['http' => ['timeout' => 15]]);
        $data = @file_get_contents($from, false, $ctx);
    } else {
        $data = @file_get_contents($from);
    }
    if (!$data || strlen($data) > 20 * 1024 * 1024) {
        return null;
    }
    $info = @getimagesizefromstring($data);
    $types = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp'];
    $isAvif = defined('IMAGETYPE_AVIF') && $info && $info[2] === IMAGETYPE_AVIF;
    if (!$info || (!isset($types[$info[2]]) && !$isAvif)) {
        return null;
    }
    $name = $prefix . '-' . bin2hex(random_bytes(6));
    // AVIF photos are converted to JPG (browsers and the admin panel handle JPG everywhere).
    if ($isAvif) {
        $img = function_exists('imagecreatefromstring') ? @imagecreatefromstring($data) : false;
        if (!$img) {
            return null;
        }
        $scale = min(1, 1000 / max($info[0], $info[1]));
        $w = (int) round($info[0] * $scale);
        $h = (int) round($info[1] * $scale);
        $dst = imagecreatetruecolor($w, $h);
        imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255));
        imagecopyresampled($dst, $img, 0, 0, 0, 0, $w, $h, $info[0], $info[1]);
        return imagejpeg($dst, "$uploads/$name.jpg", 85) ? "$name.jpg" : null;
    }
    if (function_exists('imagecreatefromstring') && max($info[0], $info[1]) > 1000 && ($img = @imagecreatefromstring($data))) {
        $scale = 1000 / max($info[0], $info[1]);
        $w = (int) round($info[0] * $scale);
        $h = (int) round($info[1] * $scale);
        $dst = imagecreatetruecolor($w, $h);
        imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255));
        imagecopyresampled($dst, $img, 0, 0, 0, 0, $w, $h, $info[0], $info[1]);
        $ok = imagejpeg($dst, "$uploads/$name.jpg", 85);
        return $ok ? "$name.jpg" : null;
    }
    return file_put_contents("$uploads/$name." . $types[$info[2]], $data) ? "$name." . $types[$info[2]] : null;
}


/** Reads active SADMS products and maps them to this shop. Throws RuntimeException on problems. */
function sadms_read(string $envFile, string $publicDir = '', ?string $tenant = null): array
{
    if (!is_file($envFile)) {
        throw new RuntimeException('SADMS .env file not found.');
    }
    $env = [];
    foreach (file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        if (preg_match('/^\s*([A-Z0-9_]+)\s*=\s*(.*)$/', $line, $m)) {
            $v = trim($m[2]);
            if (strlen($v) >= 2 && ($v[0] === '"' || $v[0] === "'") && substr($v, -1) === $v[0]) {
                $v = substr($v, 1, -1);
            }
            $env[$m[1]] = $v;
        }
    }
    $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $env['DB_HOST'] ?? '127.0.0.1', (int) ($env['DB_PORT'] ?? 3306), $env['DB_NAME'] ?? '');
    $src = new PDO($dsn, $env['DB_USER'] ?? $env['DB_USERNAME'] ?? '', $env['DB_PASS'] ?? $env['DB_PASSWORD'] ?? '', [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $src->exec('SET SESSION TRANSACTION READ ONLY');
    $src->beginTransaction(); // read-only: any write would be refused by the database
    $tenants = $src->query('SELECT tenant_id, COUNT(*) n FROM products WHERE deleted_at IS NULL GROUP BY tenant_id ORDER BY n DESC')->fetchAll();
    if (!$tenants) {
        throw new RuntimeException('No products found in SADMS.');
    }
    if ($tenant === null) {
        if (count($tenants) > 1) {
            throw new RuntimeException('SADMS has more than one company (' . implode(', ', array_column($tenants, 'tenant_id')) . '). Choose one with --tenant=ID');
        }
        $tenant = $tenants[0]['tenant_id'];
    }
    $st = $src->prepare("SELECT p.id, p.sku, p.name, p.description, p.image_url, p.mrp, p.retailer_price, p.weight_kg, p.volume_ltr,
            p.pack_size, p.bag_size_kg, p.bag_size_pieces, p.stock_qty, p.hsn_code, t.rate AS gst_rate,
            c.name AS category, b.name AS brand, u.code AS unit
        FROM products p
        LEFT JOIN tax_rates t ON t.id = p.tax_rate_id
        LEFT JOIN categories c ON c.id = p.category_id AND c.deleted_at IS NULL
        LEFT JOIN brands b ON b.id = p.brand_id AND b.deleted_at IS NULL
        LEFT JOIN units u ON u.id = p.unit_id
        WHERE p.tenant_id = ? AND p.deleted_at IS NULL AND p.is_active = 1
        ORDER BY c.sort_order IS NULL, c.sort_order, p.name");
    $st->execute([$tenant]);
    $rows = $st->fetchAll();
    $src->rollBack();

    $num = fn($x) => sadms_num($x);
    $uploadsDir = $publicDir !== '' ? realpath(rtrim($publicDir, '/') . '/uploads') : false;
    $used = [];
    $items = [];
    foreach ($rows as $r) {
        $cat = shop_category($r);
        $price = (float) $r['retailer_price'] > 0 ? (float) $r['retailer_price'] : (float) $r['mrp'];
        if ($price <= 0) {
            continue;
        }
        $image = trim((string) ($r['image_url'] ?? ''));
        $items[] = [
            'sku' => shop_sku($r, $used),
            'name' => mb_substr(trim((string) $r['name']), 0, 150),
            'category' => $cat,
            'brand' => mb_substr(trim((string) ($r['brand'] ?? '')), 0, 80),
            'size' => shop_size($r, $cat, $num),
            'price' => round($price, 2),
            'mrp' => round(max((float) $r['mrp'], $price), 2),
            'stock' => max(0, (int) floor((float) $r['stock_qty'])),
            'note' => mb_substr(trim(preg_replace('/\s+/', ' ', (string) ($r['description'] ?? ''))), 0, 150),
            'hsn' => preg_match('/^\d{4,8}$/', $h = preg_replace('/\D/', '', (string) ($r['hsn_code'] ?? ''))) ? $h : '',
            'gst_rate' => in_array((float) ($r['gst_rate'] ?? 0), [0.0, 0.25, 3.0, 5.0, 12.0, 18.0, 28.0], true) ? (float) $r['gst_rate'] : 0.0,
            'image' => $image,
            'photo' => find_photo($image, $uploadsDir),
        ];
    }
    return $items;
}

function sadms_uploads_dir(?string $given = null): string
{
    $uploads = (string) ($given ?? cfg('uploads_dir', ''));
    if ($uploads === '') {
        $guess = dirname(__DIR__, 2) . '/public_html/uploads/products';
        $uploads = is_dir(dirname($guess, 2)) ? $guess : '';
    }
    if ($uploads === '') {
        throw new RuntimeException('Could not find the shop photo folder.');
    }
    if (!is_dir($uploads) && !mkdir($uploads, 0755, true)) {
        throw new RuntimeException("Cannot create $uploads");
    }
    protect_uploads_dir($uploads);
    return $uploads;
}

const SADMS_FIELDS = ['name', 'category', 'brand', 'size', 'price', 'mrp', 'stock', 'note', 'hsn', 'gst_rate'];

/**
 * Applies SADMS items to the shop.
 *  fields:      which fields to overwrite on existing products (null = all)
 *  photos:      'all' (replace), 'missing' (only products without a photo) or 'none'
 *  add_new:     add products that are not in the shop yet
 *  replace:     remove shop products that are not in SADMS (hidden if they have orders)
 *  wipe_orders: delete the shop's (test) orders first
 */
function sadms_apply(array $items, array $opt): array
{
    $uploads = sadms_uploads_dir($opt['uploads'] ?? null);
    $fields = $opt['fields'] ?? null;
    $photos = $opt['photos'] ?? 'all';
    $addNew = $opt['add_new'] ?? true;
    $o = [];
    if (!empty($opt['replace'])) {
        $o['replace'] = true;
    }
    if (!empty($opt['wipe_orders'])) {
        $o['wipe-orders'] = true;
    }
    $tints = ['#fdf1e6', '#fbece8', '#f8f4e3', '#fceef3', '#eef3fc', '#f4effc', '#e8f6f7', '#eef6e6'];
    $stats = tx(function () use ($items, $uploads, $o, $tints, $fields, $photos, $addNew) {
        $s = ['orders_deleted' => 0, 'created' => 0, 'updated' => 0, 'photos' => 0, 'removed' => 0, 'hidden' => 0, 'cats_removed' => 0, 'stock_changes' => 0];
        if (isset($o['wipe-orders'])) {
            $s['orders_deleted'] = (int) scalar('SELECT COUNT(*) FROM orders');
            q('DELETE FROM product_ratings');
            q('DELETE FROM order_events');
            q('DELETE FROM order_items');
            q('DELETE FROM orders');
            q('UPDATE products SET rating_sum = 0, rating_count = 0');
        }
        $catIds = [];
        $order = 10;
        foreach ($items as $it) {
            if (!isset($catIds[$it['category']])) {
                $c = one('SELECT id FROM categories WHERE name = ?', [$it['category']]);
                $catIds[$it['category']] = $c ? (int) $c['id'] : insert('categories', [
                    'name' => $it['category'], 'emoji' => '📦', 'tint' => $tints[count($catIds) % count($tints)], 'sort_order' => $order,
                ]);
                if ($fields === null) {
                    q('UPDATE categories SET active = 1, sort_order = ? WHERE id = ?', [$order, $catIds[$it['category']]]);
                }
                $order += 10;
            }
        }
        $keep = [];
        $sort = 10;
        foreach ($items as $it) {
            $existing = one('SELECT * FROM products WHERE sku = ?', [$it['sku']]);
            $full = [
                'sku' => $it['sku'], 'category_id' => $catIds[$it['category']], 'name' => $it['name'], 'brand' => $it['brand'],
                'size' => $it['size'], 'price_paise' => paise($it['price']), 'mrp_paise' => paise($it['mrp']), 'stock' => $it['stock'],
                'note' => $it['note'], 'hsn' => $it['hsn'], 'gst_rate' => $it['gst_rate'],
                'active' => 1, 'emoji' => '📦', 'sort_order' => $sort, 'updated_at' => now(),
            ];
            $sort += 10;
            if ($existing) {
                $id = (int) $existing['id'];
                if ($fields === null) {
                    $data = $full;
                } else {
                    $map = ['name' => 'name', 'category' => 'category_id', 'brand' => 'brand', 'size' => 'size', 'price' => 'price_paise',
                        'mrp' => 'mrp_paise', 'stock' => 'stock', 'note' => 'note', 'hsn' => 'hsn', 'gst_rate' => 'gst_rate'];
                    $data = ['updated_at' => now()];
                    foreach ($fields as $f) {
                        if (isset($map[$f])) {
                            $data[$map[$f]] = $full[$map[$f]];
                        }
                    }
                    if (isset($data['price_paise']) && !isset($data['mrp_paise']) && $data['price_paise'] > (int) $existing['mrp_paise']) {
                        $data['mrp_paise'] = $full['mrp_paise'];
                    }
                    if (isset($data['mrp_paise']) && !isset($data['price_paise']) && $data['mrp_paise'] < (int) $existing['price_paise']) {
                        unset($data['mrp_paise']);
                    }
                }
                update('products', $id, $data);
                if (isset($data['stock']) && (int) $data['stock'] !== (int) $existing['stock']) {
                    stock_move($id, (int) $data['stock'] - (int) $existing['stock'], 'sync', 'Stock from SADMS');
                    $s['stock_changes']++;
                }
                $s['updated']++;
            } elseif ($addNew) {
                $full['created_at'] = now();
                $id = insert('products', $full);
                stock_move($id, (int) $full['stock'], 'sync', 'New product from SADMS');
                $s['created']++;
            } else {
                continue;
            }
            $keep[$id] = true;
            $hasPhoto = (bool) scalar('SELECT image FROM products WHERE id = ?', [$id]);
            if ($it['photo'] && ($photos === 'all' || ($photos === 'missing' && !$hasPhoto))) {
                $file = copy_photo($it['photo'], $uploads, 'p' . $id);
                if ($file) {
                    $old = one('SELECT image FROM products WHERE id = ?', [$id]);
                    product_image_delete_file($old['image'] ?? null);
                    q('UPDATE products SET image = ? WHERE id = ?', [$file, $id]);
                    $s['photos']++;
                }
            }
        }
    if (isset($o['replace'])) {
            foreach (all('SELECT id, image FROM products') as $p) {
                if (isset($keep[(int) $p['id']])) {
                    continue;
                }
                if ((int) scalar('SELECT COUNT(*) FROM order_items WHERE product_id = ?', [$p['id']])) {
                    q('UPDATE products SET active = 0 WHERE id = ?', [$p['id']]);
                    $s['hidden']++;
                } else {
                    q('DELETE FROM product_ratings WHERE product_id = ?', [$p['id']]);
                    q('DELETE FROM products WHERE id = ?', [$p['id']]);
                    product_image_delete_file($p['image']);
                    $s['removed']++;
                }
            }
            foreach (all('SELECT c.id, c.image FROM categories c WHERE NOT EXISTS (SELECT 1 FROM products p WHERE p.category_id = c.id)') as $c) {
                q('DELETE FROM categories WHERE id = ?', [$c['id']]);
                product_image_delete_file($c['image'] ?? null);
                $s['cats_removed']++;
            }
        }
        // Category photo: the first product photo in that category, if the category has none yet.
        foreach (all('SELECT id FROM categories WHERE image IS NULL') as $c) {
            $p = one('SELECT image FROM products WHERE category_id = ? AND image IS NOT NULL AND active = 1 ORDER BY sort_order LIMIT 1', [$c['id']]);
            if ($p) {
                $src = rtrim($uploads, '/') . '/' . $p['image'];
                $name = 'c' . $c['id'] . '-' . bin2hex(random_bytes(6)) . '.' . pathinfo($p['image'], PATHINFO_EXTENSION);
                if (@copy($src, rtrim($uploads, '/') . '/' . $name)) {
                    q('UPDATE categories SET image = ? WHERE id = ?', [$name, $c['id']]);
                }
            }
        }
        return $s;
    });
    brands_fill_from_products();
    return $stats;
}

/** Preview of what a sync would change, for the admin button. */
function sadms_preview(array $items, array $fields): array
{
    $new = [];
    $changes = [];
    foreach ($items as $it) {
        $p = one('SELECT * FROM products WHERE sku = ?', [$it['sku']]);
        if (!$p) {
            $new[] = ['name' => $it['name'], 'size' => $it['size'], 'price' => $it['price'], 'stock' => $it['stock'], 'photo' => (bool) $it['photo']];
            continue;
        }
        $diff = [];
        $cmp = [
            'name' => [$p['name'], $it['name']], 'brand' => [$p['brand'], $it['brand']], 'size' => [$p['size'], $it['size']],
            'price' => [rupees((int) $p['price_paise']), $it['price']], 'mrp' => [rupees((int) $p['mrp_paise']), $it['mrp']],
            'stock' => [(int) $p['stock'], $it['stock']], 'note' => [$p['note'], $it['note']], 'hsn' => [$p['hsn'], $it['hsn']],
            'gst_rate' => [(float) $p['gst_rate'], (float) $it['gst_rate']],
        ];
        foreach ($fields as $f) {
            if (isset($cmp[$f]) && (string) $cmp[$f][0] !== (string) $cmp[$f][1]) {
                $diff[] = ['field' => $f, 'from' => $cmp[$f][0], 'to' => $cmp[$f][1]];
            }
        }
        if ($diff) {
            $changes[] = ['name' => $p['name'], 'changes' => $diff];
        }
    }
    $noPhoto = (int) scalar('SELECT COUNT(*) FROM products WHERE image IS NULL');
    return ['total' => count($items), 'new' => $new, 'changes' => $changes, 'products_without_photo' => $noPhoto];
}

/** The admin "Re-sync from SADMS" button. Never removes products or orders. */
function sadms_sync_from_admin(array $b): array
{
    $paths = sadms_paths();
    if (!$paths) {
        fail(409, 'not_configured', 'SADMS is not connected yet. Ask your developer to add the SADMS paths to config.php.');
    }
    $fields = array_values(array_intersect((array) ($b['fields'] ?? ['stock', 'hsn', 'gst_rate']), SADMS_FIELDS));
    try {
        $items = sadms_read($paths['env'], $paths['public']);
    } catch (Throwable $e) {
        error_log('[parshwa-api] sadms read: ' . $e->getMessage());
        fail(502, 'sadms_error', 'Could not read SADMS: ' . $e->getMessage());
    }
    if (!empty($b['dry_run'])) {
        return ['preview' => sadms_preview($items, $fields), 'fields' => $fields];
    }
    $stats = sadms_apply($items, ['fields' => $fields, 'photos' => 'missing', 'add_new' => !isset($b['add_new']) || $b['add_new']]);
    log_activity('sadms.sync', 'product', null, "SADMS sync: {$stats['created']} added, {$stats['updated']} checked, {$stats['stock_changes']} stock changes, {$stats['photos']} photos (fields: " . implode(', ', $fields) . ')');
    return ['stats' => $stats, 'fields' => $fields];
}
