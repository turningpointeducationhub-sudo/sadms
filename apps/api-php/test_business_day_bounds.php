<?php declare(strict_types=1);

/**
 * 2026-12-14 (doc review point 8) — report and dashboard date filters compare the UTC-stored order_date against
 * the UTC moment each India (IST) business day starts and ends. Pure helper checks; no database needed.
 */

require __DIR__ . '/src/Support/Clock.php';

use App\Support\Clock;

$pass = 0;
$fail = 0;

function check(string $label, callable $fn): void
{
    global $pass, $fail;

    try {
        $fn();
        echo "PASS: $label\n";
        $pass++;
    } catch (\Throwable $e) {
        echo "FAIL: $label -- " . $e->getMessage() . "\n";
        $fail++;
    }
}

function same(string $expected, string $actual): void
{
    if ($expected !== $actual) {
        throw new \RuntimeException("expected '$expected', got '$actual'");
    }
}

check('IST day start is 18:30 UTC the previous day', function (): void {
    same('2026-11-30 18:30:00', Clock::businessDayStartUtc('2026-12-01'));
});

check('IST day end is 18:29:59 UTC the same day', function (): void {
    same('2026-12-14 18:29:59', Clock::businessDayEndUtc('2026-12-14'));
});

check('a time part on the input is ignored', function (): void {
    same('2026-12-14 18:30:00', Clock::businessDayStartUtc('2026-12-15 00:00:00'));
    same('2026-12-15 18:29:59', Clock::businessDayEndUtc('2026-12-15 13:00:00'));
});

check('an order at 01:00 IST on 1 Dec (19:30 UTC on 30 Nov) falls inside 1 Dec', function (): void {
    $orderUtc = '2026-11-30 19:30:00';
    if (!($orderUtc >= Clock::businessDayStartUtc('2026-12-01') && $orderUtc <= Clock::businessDayEndUtc('2026-12-01'))) {
        throw new \RuntimeException('order fell outside its own IST day');
    }
    if ($orderUtc <= Clock::businessDayEndUtc('2026-11-30')) {
        throw new \RuntimeException('order was still counted on 30 Nov');
    }
});

check('year end crosses correctly', function (): void {
    same('2026-12-31 18:30:00', Clock::businessDayStartUtc('2027-01-01'));
});

check('SQL helper converts a UTC column to IST', function (): void {
    same("CONVERT_TZ(o.order_date, '+00:00', '+05:30')", Clock::sqlBusinessTime('o.order_date'));
});

echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
