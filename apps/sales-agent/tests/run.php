<?php

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

echo "SADMS sales agent tests\n";
foreach (glob(__DIR__ . '/*Test.php') ?: [] as $file) {
    require $file;
}

$results = $GLOBALS['__results'];
$failed = count($results['failed']);
echo "\n{$results['passed']} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
