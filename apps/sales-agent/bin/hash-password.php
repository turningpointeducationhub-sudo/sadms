<?php

declare(strict_types=1);

/* Prints a hash for ADMIN_PASSWORD_HASH:  php bin/hash-password.php  (asks for the password) */

if (PHP_SAPI !== 'cli') {
    exit("CLI only\n");
}

$password = $argv[1] ?? null;
if ($password === null) {
    echo 'Admin password (12+ characters): ';
    system('stty -echo 2>/dev/null');
    $password = trim((string) fgets(STDIN));
    system('stty echo 2>/dev/null');
    echo "\n";
}
if (strlen($password) < 12) {
    fwrite(STDERR, "Use at least 12 characters.\n");
    exit(1);
}
echo 'ADMIN_PASSWORD_HASH=\'' . password_hash($password, PASSWORD_DEFAULT) . "'\n";
