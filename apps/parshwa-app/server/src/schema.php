<?php
declare(strict_types=1);

/**
 * Creates any missing tables. Safe to run again: existing tables and data are left alone.
 * Works on MySQL/MariaDB (live) and SQLite (local testing).
 */
function schema_install(): array
{
    $sqlite = is_sqlite();
    $ID = $sqlite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY';
    $REF = $sqlite ? 'INTEGER' : 'INT UNSIGNED';
    $END = $sqlite ? '' : ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

    $tables = [
        'settings' => [
            "CREATE TABLE settings (
                skey VARCHAR(64) NOT NULL PRIMARY KEY,
                svalue TEXT NOT NULL
            )$END",
        ],
        'admins' => [
            "CREATE TABLE admins (
                id $ID,
                username VARCHAR(60) NOT NULL,
                name VARCHAR(100) NOT NULL,
                password_hash VARCHAR(255) NOT NULL,
                failed_attempts INT NOT NULL DEFAULT 0,
                locked_until DATETIME NULL,
                created_at DATETIME NOT NULL,
                UNIQUE (username)
            )$END",
        ],
        'customers' => [
            "CREATE TABLE customers (
                id $ID,
                phone VARCHAR(15) NOT NULL,
                name VARCHAR(100) NULL,
                blocked TINYINT NOT NULL DEFAULT 0,
                created_at DATETIME NOT NULL,
                last_login_at DATETIME NULL,
                UNIQUE (phone)
            )$END",
        ],
        'otp_codes' => [
            "CREATE TABLE otp_codes (
                id $ID,
                phone VARCHAR(15) NOT NULL,
                code_hash VARCHAR(64) NOT NULL,
                attempts INT NOT NULL DEFAULT 0,
                used TINYINT NOT NULL DEFAULT 0,
                ip VARCHAR(45) NOT NULL DEFAULT '',
                expires_at DATETIME NOT NULL,
                created_at DATETIME NOT NULL
            )$END",
            'CREATE INDEX otp_phone ON otp_codes (phone, created_at)',
        ],
        'tokens' => [
            "CREATE TABLE tokens (
                id $ID,
                token_hash VARCHAR(64) NOT NULL,
                kind VARCHAR(10) NOT NULL,
                subject_id $REF NOT NULL,
                expires_at DATETIME NOT NULL,
                created_at DATETIME NOT NULL,
                UNIQUE (token_hash)
            )$END",
        ],
        'addresses' => [
            "CREATE TABLE addresses (
                id $ID,
                customer_id $REF NOT NULL,
                label VARCHAR(30) NOT NULL,
                line VARCHAR(200) NOT NULL,
                deleted TINYINT NOT NULL DEFAULT 0,
                created_at DATETIME NOT NULL,
                FOREIGN KEY (customer_id) REFERENCES customers(id)
            )$END",
            'CREATE INDEX addresses_customer ON addresses (customer_id)',
        ],
        'categories' => [
            "CREATE TABLE categories (
                id $ID,
                name VARCHAR(80) NOT NULL,
                emoji VARCHAR(16) NOT NULL DEFAULT '📦',
                tint VARCHAR(16) NOT NULL DEFAULT '#eef3fc',
                image VARCHAR(200) NULL,
                sort_order INT NOT NULL DEFAULT 0,
                active TINYINT NOT NULL DEFAULT 1,
                UNIQUE (name)
            )$END",
        ],
        'products' => [
            "CREATE TABLE products (
                id $ID,
                sku VARCHAR(40) NOT NULL,
                category_id $REF NOT NULL,
                name VARCHAR(150) NOT NULL,
                brand VARCHAR(80) NOT NULL DEFAULT '',
                size VARCHAR(40) NOT NULL DEFAULT '',
                price_paise INT NOT NULL,
                mrp_paise INT NOT NULL,
                stock INT NOT NULL DEFAULT 0,
                active TINYINT NOT NULL DEFAULT 1,
                emoji VARCHAR(16) NOT NULL DEFAULT '📦',
                image VARCHAR(200) NULL,
                sort_order INT NOT NULL DEFAULT 0,
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL,
                UNIQUE (sku),
                FOREIGN KEY (category_id) REFERENCES categories(id)
            )$END",
            'CREATE INDEX products_category ON products (category_id)',
        ],
        'orders' => [
            "CREATE TABLE orders (
                id $ID,
                number VARCHAR(20) NULL,
                customer_id $REF NOT NULL,
                status VARCHAR(20) NOT NULL,
                payment_method VARCHAR(20) NOT NULL,
                payment_status VARCHAR(10) NOT NULL DEFAULT 'pending',
                contact_name VARCHAR(100) NOT NULL DEFAULT '',
                contact_phone VARCHAR(15) NOT NULL,
                address_label VARCHAR(30) NOT NULL,
                address_line VARCHAR(200) NOT NULL,
                slot_date VARCHAR(10) NOT NULL,
                slot_start INT NOT NULL,
                slot_end INT NOT NULL,
                note VARCHAR(200) NOT NULL DEFAULT '',
                items_paise INT NOT NULL,
                mrp_paise INT NOT NULL,
                delivery_paise INT NOT NULL,
                handling_paise INT NOT NULL,
                small_cart_paise INT NOT NULL,
                tip_paise INT NOT NULL,
                total_paise INT NOT NULL,
                delivery_partner VARCHAR(100) NOT NULL DEFAULT '',
                admin_note VARCHAR(500) NOT NULL DEFAULT '',
                cancel_reason VARCHAR(200) NOT NULL DEFAULT '',
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL,
                UNIQUE (number),
                FOREIGN KEY (customer_id) REFERENCES customers(id)
            )$END",
            'CREATE INDEX orders_customer ON orders (customer_id)',
            'CREATE INDEX orders_status ON orders (status)',
            'CREATE INDEX orders_slot ON orders (slot_date, slot_start)',
            'CREATE INDEX orders_created ON orders (created_at)',
        ],
        'order_items' => [
            "CREATE TABLE order_items (
                id $ID,
                order_id $REF NOT NULL,
                product_id $REF NOT NULL,
                sku VARCHAR(40) NOT NULL,
                name VARCHAR(150) NOT NULL,
                size VARCHAR(40) NOT NULL DEFAULT '',
                emoji VARCHAR(16) NOT NULL DEFAULT '📦',
                price_paise INT NOT NULL,
                mrp_paise INT NOT NULL,
                qty INT NOT NULL,
                FOREIGN KEY (order_id) REFERENCES orders(id),
                FOREIGN KEY (product_id) REFERENCES products(id)
            )$END",
            'CREATE INDEX order_items_order ON order_items (order_id)',
        ],
        'product_ratings' => [
            "CREATE TABLE product_ratings (
                id $ID,
                product_id $REF NOT NULL,
                customer_id $REF NOT NULL,
                order_id $REF NOT NULL,
                stars INT NOT NULL,
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL,
                UNIQUE (product_id, customer_id),
                FOREIGN KEY (product_id) REFERENCES products(id),
                FOREIGN KEY (customer_id) REFERENCES customers(id)
            )$END",
        ],
        'stock_moves' => [
            "CREATE TABLE stock_moves (
                id $ID,
                product_id $REF NOT NULL,
                change_qty INT NOT NULL,
                reason VARCHAR(20) NOT NULL,
                note VARCHAR(200) NOT NULL DEFAULT '',
                ref VARCHAR(40) NOT NULL DEFAULT '',
                balance_after INT NOT NULL,
                admin_name VARCHAR(120) NOT NULL DEFAULT '',
                created_at DATETIME NOT NULL
            )$END",
            'CREATE INDEX stock_moves_product ON stock_moves (product_id, id)',
        ],
        'brands' => [
            "CREATE TABLE brands (
                id $ID,
                name VARCHAR(80) NOT NULL,
                active TINYINT NOT NULL DEFAULT 1,
                UNIQUE (name)
            )$END",
        ],
        'units' => [
            "CREATE TABLE units (
                id $ID,
                code VARCHAR(10) NOT NULL,
                name VARCHAR(40) NOT NULL,
                sort_order INT NOT NULL DEFAULT 0,
                UNIQUE (code)
            )$END",
        ],
        'delivery_areas' => [
            "CREATE TABLE delivery_areas (
                id $ID,
                name VARCHAR(80) NOT NULL,
                pincodes TEXT NOT NULL,
                delivery_fee_paise INT NULL,
                min_order_paise INT NULL,
                active TINYINT NOT NULL DEFAULT 1
            )$END",
        ],
        'coupons' => [
            "CREATE TABLE coupons (
                id $ID,
                code VARCHAR(20) NOT NULL,
                title VARCHAR(100) NOT NULL DEFAULT '',
                kind VARCHAR(15) NOT NULL,
                value INT NOT NULL DEFAULT 0,
                max_discount_paise INT NOT NULL DEFAULT 0,
                min_order_paise INT NOT NULL DEFAULT 0,
                starts_on VARCHAR(10) NOT NULL DEFAULT '',
                ends_on VARCHAR(10) NOT NULL DEFAULT '',
                usage_limit INT NOT NULL DEFAULT 0,
                per_customer INT NOT NULL DEFAULT 1,
                first_order_only TINYINT NOT NULL DEFAULT 0,
                show_in_app TINYINT NOT NULL DEFAULT 1,
                active TINYINT NOT NULL DEFAULT 1,
                created_at DATETIME NOT NULL,
                UNIQUE (code)
            )$END",
        ],
        'banners' => [
            "CREATE TABLE banners (
                id $ID,
                title VARCHAR(80) NOT NULL DEFAULT '',
                subtitle VARCHAR(120) NOT NULL DEFAULT '',
                image VARCHAR(200) NULL,
                tint VARCHAR(16) NOT NULL DEFAULT '#efeafd',
                link_type VARCHAR(15) NOT NULL DEFAULT 'none',
                link_value VARCHAR(100) NOT NULL DEFAULT '',
                starts_on VARCHAR(10) NOT NULL DEFAULT '',
                ends_on VARCHAR(10) NOT NULL DEFAULT '',
                sort_order INT NOT NULL DEFAULT 0,
                active TINYINT NOT NULL DEFAULT 1,
                created_at DATETIME NOT NULL
            )$END",
        ],
        'returns' => [
            "CREATE TABLE returns (
                id $ID,
                number VARCHAR(20) NULL,
                order_id $REF NOT NULL,
                customer_id $REF NOT NULL,
                kind VARCHAR(10) NOT NULL,
                status VARCHAR(15) NOT NULL,
                reason VARCHAR(20) NOT NULL,
                note VARCHAR(300) NOT NULL DEFAULT '',
                partner_id INT NULL,
                refund_paise INT NOT NULL DEFAULT 0,
                refund_method VARCHAR(10) NOT NULL DEFAULT '',
                refund_ref VARCHAR(40) NOT NULL DEFAULT '',
                requested_by VARCHAR(60) NOT NULL DEFAULT '',
                reject_reason VARCHAR(200) NOT NULL DEFAULT '',
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL,
                completed_at DATETIME NULL,
                UNIQUE (number),
                FOREIGN KEY (order_id) REFERENCES orders(id)
            )$END",
            'CREATE INDEX returns_order ON returns (order_id)',
            'CREATE INDEX returns_status ON returns (status)',
        ],
        'return_items' => [
            "CREATE TABLE return_items (
                id $ID,
                return_id $REF NOT NULL,
                order_item_id $REF NOT NULL,
                product_id $REF NOT NULL,
                name VARCHAR(150) NOT NULL,
                size VARCHAR(40) NOT NULL DEFAULT '',
                qty INT NOT NULL,
                price_paise INT NOT NULL,
                amount_paise INT NOT NULL,
                item_condition VARCHAR(10) NOT NULL DEFAULT '',
                FOREIGN KEY (return_id) REFERENCES returns(id)
            )$END",
            'CREATE INDEX return_items_return ON return_items (return_id)',
        ],
        'push_tokens' => [
            "CREATE TABLE push_tokens (
                id $ID,
                customer_id $REF NOT NULL,
                token VARCHAR(400) NOT NULL,
                platform VARCHAR(10) NOT NULL DEFAULT 'android',
                created_at DATETIME NOT NULL,
                last_seen DATETIME NOT NULL
            )$END",
            'CREATE INDEX push_tokens_customer ON push_tokens (customer_id)',
        ],
        'activity_log' => [
            "CREATE TABLE activity_log (
                id $ID,
                admin_id $REF NULL,
                admin_name VARCHAR(120) NOT NULL DEFAULT '',
                action VARCHAR(40) NOT NULL,
                entity VARCHAR(40) NOT NULL,
                entity_id $REF NULL,
                summary VARCHAR(300) NOT NULL,
                created_at DATETIME NOT NULL
            )$END",
            'CREATE INDEX activity_created ON activity_log (created_at)',
        ],
        'order_events' => [
            "CREATE TABLE order_events (
                id $ID,
                order_id $REF NOT NULL,
                status VARCHAR(20) NOT NULL,
                note VARCHAR(200) NOT NULL DEFAULT '',
                actor VARCHAR(60) NOT NULL DEFAULT '',
                created_at DATETIME NOT NULL,
                FOREIGN KEY (order_id) REFERENCES orders(id)
            )$END",
            'CREATE INDEX order_events_order ON order_events (order_id)',
        ],
    ];

    $created = [];
    foreach ($tables as $name => $statements) {
        if (table_exists($name)) {
            continue;
        }
        foreach ($statements as $sql) {
            db()->exec($sql);
        }
        $created[] = $name;
    }
    return $created;
}

/** Changes for databases created by an earlier version. Safe to run again. */
function schema_upgrade(): array
{
    $done = [];
    $columns = [
        ['categories', 'image', 'VARCHAR(200) NULL'],
        ['products', 'note', "VARCHAR(150) NOT NULL DEFAULT ''"],
        ['products', 'rating_sum', 'INT NOT NULL DEFAULT 0'],
        ['products', 'rating_count', 'INT NOT NULL DEFAULT 0'],
        ['addresses', 'lat', 'DECIMAL(10,7) NULL'],
        ['addresses', 'lng', 'DECIMAL(10,7) NULL'],
        ['orders', 'address_lat', 'DECIMAL(10,7) NULL'],
        ['orders', 'address_lng', 'DECIMAL(10,7) NULL'],
        ['orders', 'payment_ref', "VARCHAR(40) NOT NULL DEFAULT ''"],
        ['admins', 'role', "VARCHAR(20) NOT NULL DEFAULT 'owner'"],
        ['admins', 'phone', "VARCHAR(15) NOT NULL DEFAULT ''"],
        ['admins', 'vehicle', "VARCHAR(60) NOT NULL DEFAULT ''"],
        ['admins', 'active', 'TINYINT NOT NULL DEFAULT 1'],
        ['orders', 'partner_id', 'INT NULL'],
        ['orders', 'collected_method', "VARCHAR(10) NOT NULL DEFAULT ''"],
        ['orders', 'collected_paise', 'INT NOT NULL DEFAULT 0'],
        ['orders', 'collected_at', 'DATETIME NULL'],
        ['orders', 'cash_settled', 'TINYINT NOT NULL DEFAULT 0'],
        ['products', 'hsn', "VARCHAR(10) NOT NULL DEFAULT ''"],
        ['products', 'gst_rate', 'DECIMAL(5,2) NOT NULL DEFAULT 0'],
        ['addresses', 'pincode', "VARCHAR(6) NOT NULL DEFAULT ''"],
        ['orders', 'address_pin', "VARCHAR(6) NOT NULL DEFAULT ''"],
        ['customers', 'note', "VARCHAR(500) NOT NULL DEFAULT ''"],
        ['orders', 'coupon_code', "VARCHAR(20) NOT NULL DEFAULT ''"],
        ['orders', 'coupon_kind', "VARCHAR(15) NOT NULL DEFAULT ''"],
        ['orders', 'discount_paise', 'INT NOT NULL DEFAULT 0'],
        ['orders', 'route_seq', 'INT NULL'],
        ['customers', 'deleted_at', 'DATETIME NULL'],
    ];
    foreach ($columns as [$table, $column, $type]) {
        if (!column_exists($table, $column)) {
            db()->exec("ALTER TABLE $table ADD COLUMN $column $type");
            $done[] = "$table.$column";
        }
    }
    return $done;
}

function column_exists(string $table, string $column): bool
{
    if (is_sqlite()) {
        foreach (all("PRAGMA table_info($table)") as $c) {
            if ($c['name'] === $column) {
                return true;
            }
        }
        return false;
    }
    return (bool) scalar('SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?', [$table, $column]);
}

function table_exists(string $name): bool
{
    if (is_sqlite()) {
        return (bool) scalar("SELECT name FROM sqlite_master WHERE type = 'table' AND name = ?", [$name]);
    }
    return (bool) scalar('SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$name]);
}
