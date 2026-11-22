<?php declare(strict_types=1);

/**
 * Reads the application's database settings exactly as the application does (App\Core\Config over APP_ROOT/.env,
 * same defaults as App\Core\Database) and prints, for the shell helpers in this folder:
 *
 *   php tools/dbconf.php <APP_ROOT> option-file   a [client] option file (host, port, user, password) for mysql/mysqldump
 *   php tools/dbconf.php <APP_ROOT> db-name       the database name
 *
 * The caller writes the option file to a mode-600 temporary file and deletes it; nothing here is logged.
 */

[$self, $root, $mode] = array_pad($argv, 3, '');
if ($root === '' || !is_readable("$root/src/autoload.php") || !is_readable("$root/.env")) {
    fwrite(STDERR, "dbconf: expected an app root containing src/autoload.php and .env\n");
    exit(2);
}
require "$root/src/autoload.php";
App\Core\Config::load("$root/.env");

// Option-file values: always in double quotes (so '#', ';', "'" and spaces survive), with backslash and double quote
// escaped. Tested with MariaDB clients on passwords mixing ' " # ; \ and spaces.
$quote = static function (?string $value): string {
    return '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], (string) $value) . '"';
};

if ($mode === 'option-file') {
    echo "[client]\n",
        'host=', $quote(App\Core\Config::get('DB_HOST', '127.0.0.1')), "\n",
        'port=', (int) App\Core\Config::get('DB_PORT', '3306'), "\n",
        'user=', $quote(App\Core\Config::get('DB_USER', 'root')), "\n",
        'password=', $quote(App\Core\Config::get('DB_PASS', '')), "\n";
} elseif ($mode === 'db-name') {
    echo App\Core\Config::get('DB_NAME', 'sfa');
} else {
    fwrite(STDERR, "dbconf: mode must be option-file or db-name\n");
    exit(2);
}
