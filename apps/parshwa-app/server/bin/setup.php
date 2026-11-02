<?php
/**
 * Sets up the database. Safe to run more than once.
 *
 *   php server/bin/setup.php                       create tables; add sample products if there are none
 *   php server/bin/setup.php --admin=owner         also create an admin login (asks for the password)
 *   php server/bin/setup.php --admin=owner --password=secret123 --name="Owner"
 *   php server/bin/setup.php --no-sample           do not add the sample products
 *
 * Run it on the server over SSH (Hostinger: hPanel > Advanced > SSH Access). There is deliberately
 * no web page that runs setup, so nobody else can trigger it.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require dirname(__DIR__) . '/bootstrap.php';

$opts = getopt('', ['admin:', 'password:', 'name:', 'no-sample']);

$created = schema_install();
echo $created ? 'Created tables: ' . implode(', ', $created) . "\n" : "Tables already exist.\n";
$upgraded = schema_upgrade();
if ($upgraded) {
    echo 'Updated database: added ' . implode(', ', $upgraded) . "\n";
}
units_seed();
$newBrands = brands_fill_from_products();
if ($newBrands) {
    echo "Brands list: added $newBrands brand(s) from products.\n";
}

$uploads = (string) cfg('uploads_dir', '');
if ($uploads !== '') {
    if (!is_dir($uploads)) {
        mkdir($uploads, 0775, true);
    }
    protect_uploads_dir($uploads);
}

if (!isset($opts['no-sample']) && (int) scalar('SELECT COUNT(*) FROM products') === 0) {
    $seed = json_decode(file_get_contents(dirname(__DIR__) . '/seed/catalog.json'), true);
    tx(function () use ($seed) {
        $catIds = [];
        foreach ($seed['categories'] as $c) {
            $existing = one('SELECT id FROM categories WHERE name = ?', [$c['name']]);
            $catIds[$c['name']] = $existing ? (int) $existing['id'] : insert('categories', $c);
        }
        foreach ($seed['products'] as $p) {
            insert('products', [
                'sku' => $p['sku'], 'category_id' => $catIds[$p['category']], 'name' => $p['name'],
                'brand' => $p['brand'], 'size' => $p['size'], 'price_paise' => paise($p['price']),
                'mrp_paise' => paise($p['mrp']), 'stock' => $p['stock'], 'emoji' => $p['emoji'],
                'sort_order' => $p['sort_order'], 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    });
    echo 'Added ' . count($seed['products']) . " sample products.\n";
}

if (!empty($opts['admin'])) {
    $username = (string) $opts['admin'];
    if (one('SELECT id FROM admins WHERE username = ?', [$username])) {
        echo "Admin \"$username\" already exists. Change the password from the admin panel.\n";
    } else {
        $password = $opts['password'] ?? null;
        if ($password === null) {
            echo "Password for $username (at least 8 characters): ";
            system('stty -echo 2>/dev/null');
            $password = trim((string) fgets(STDIN));
            system('stty echo 2>/dev/null');
            echo "\n";
        }
        try {
            admin_create($username, (string) ($opts['name'] ?? $username), (string) $password);
            echo "Admin \"$username\" created.\n";
        } catch (InvalidArgumentException $e) {
            fwrite(STDERR, $e->getMessage() . "\n");
            exit(1);
        }
    }
}
if ((int) scalar('SELECT COUNT(*) FROM admins') === 0) {
    echo "No admin login yet. Run again with --admin=yourname to create one.\n";
}
echo "Done.\n";
