<?php declare(strict_types=1);

/**
 * Every stock_movements.type the application can write must be a value of production's ENUM.
 * Pure (no database) — this exists because the DB test schemas declare the column VARCHAR(20), which hid that production's
 * ENUM('PURCHASE','SALE','RETURN','ADJUSTMENT','DAMAGE') rejected 'REJECTED_RETURN' and 'RETURN_REDISPATCH'
 * (found in the staged-rollout rehearsal, 2026-09-22; fixed by migration 2026_09_22_stock_movement_types.sql).
 * Run: php test_stock_movement_types.php
 */

$pass = 0; $fail = 0;
function check(string $label, callable $fn): void
{
    global $pass, $fail;
    try { $fn(); echo "PASS: $label\n"; $pass++; } catch (\Throwable $e) { echo "FAIL: $label -- " . $e->getMessage() . "\n"; $fail++; }
}
function truthy(bool $c, string $m): void { if (!$c) { throw new \RuntimeException($m); } }

$prodEnum = ['PURCHASE', 'SALE', 'RETURN', 'ADJUSTMENT', 'DAMAGE'];   // production DDL, 2026-09-21
$migration = (string) file_get_contents(__DIR__ . '/database/migrations/2026_09_22_stock_movement_types.sql');
preg_match("/MODIFY COLUMN `type` ENUM\\(([^)]*)\\)/", $migration, $m);
$migrated = $m ? array_map(fn ($v) => trim($v, "' "), explode(',', $m[1])) : [];
// P28c (M13) appends RETURN_CORRECTION (written only by corrections, negative only).
$m13 = (string) file_get_contents(__DIR__ . '/database/migrations/2026_10_19_trip_shortages_losses_signoff.sql');
preg_match("/MODIFY COLUMN `type` ENUM\\(([^)]*)\\)/", $m13, $m2);
$afterM13 = $m2 ? array_map(fn ($v) => trim($v, "' "), explode(',', $m2[1])) : [];

// every type literal the code can pass to a stock movement
$used = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__ . '/src', FilesystemIterator::SKIP_DOTS)) as $f) {
    if ($f->getExtension() !== 'php') { continue; }
    $src = (string) file_get_contents($f->getPathname());
    if (preg_match_all("/Stock::(?:increase|decrease)\\(\\s*[^,]+,\\s*[^,]+,\\s*[^,]+,\\s*'([A-Z_]+)'/", $src, $mm)) { foreach ($mm[1] as $t) { $used[$t] = $f->getFilename(); } }
    if (str_contains($src, "insert('stock_movements'") && preg_match_all("/'type' => '([A-Z_]+)'/", $src, $mm)) { foreach ($mm[1] as $t) { $used[$t] = $f->getFilename(); } }
}

check('the migration declares the widened enum', fn () => truthy(count($migrated) === 7 && array_slice($migrated, 0, 5) === $prodEnum, 'enum list: ' . json_encode($migrated)));
check('the two new values are appended (existing values keep their positions)', fn () => truthy(array_slice($migrated, 5) === ['REJECTED_RETURN', 'RETURN_REDISPATCH'], json_encode($migrated)));
check('the scan found the known writers', fn () => truthy(isset($used['REJECTED_RETURN'], $used['RETURN_REDISPATCH'], $used['RETURN']), json_encode($used)));
check('P28c M13 appends exactly RETURN_CORRECTION after the 2026-09-22 values (positions kept)', fn () => truthy($afterM13 === array_merge($migrated, ['RETURN_CORRECTION']), json_encode($afterM13)));
foreach ($used as $type => $file) {
    check("type $type (written by $file) is admitted by the production enum after the migrations", fn () => truthy(in_array($type, $afterM13, true), "$type is not in " . json_encode($afterM13)));
}
check('without the migrations, exactly the three new types would be rejected by production', function () use ($used, $prodEnum) {
    $rejected = array_values(array_diff(array_keys($used), $prodEnum)); sort($rejected);
    truthy($rejected === ['REJECTED_RETURN', 'RETURN_CORRECTION', 'RETURN_REDISPATCH'], json_encode($rejected));
});

echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
