<?php declare(strict_types=1);

/**
 * Invoice snapshot safety — the prerequisite for the historical round-off
 * backfill. DocumentBuilder::taxInvoice() must render its financial totals
 * from the frozen $invoice row (invoices.taxable_amount/cgst_amount/.../
 * total_amount, written once by OrderService::raiseInvoice() at dispatch
 * time), never from the live, mutable $order row — otherwise correcting
 * orders.total_amount for a historical order would silently change what an
 * already-issued invoice number displays the next time someone reprints it.
 *
 * mPDF is not installed in this local dev environment (staged separately on
 * production, outside this repo's composer.json — see DocumentBuilder.php's
 * docblock), so no PDF is rendered here. Coverage is two-fold:
 *  - a source-contract assertion that taxInvoice() reads every financial
 *    total-row field from $invoice, never $order, while purchaseOrder()
 *    (the Approved Bill, which has no frozen document to stay faithful to)
 *    still reads $order directly, and deliveryChallan() references neither;
 *  - a DB-level test proving an UPDATE to orders.total_amount/round_off —
 *    exactly what the historical backfill is about to do — never touches
 *    the invoices row, so a caller reading $invoice sees the original
 *    figures regardless of what happens to the order afterward.
 *
 * Run: php test_invoice_snapshot_safety.php
 */

require __DIR__ . '/test_order_summary_bootstrap.php';

use App\Core\Database;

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

function assertSame(mixed $expected, mixed $actual, string $context): void
{
    if ($expected !== $actual) {
        throw new \RuntimeException("$context: expected " . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

function functionBody(string $src, string $needle): string
{
    $start = strpos($src, $needle);
    if ($start === false) throw new \RuntimeException("function not found: $needle");
    // Next "public static function" (or EOF) closes the window — generous
    // enough to contain the whole function body without needing a real parser.
    $next = strpos($src, 'public static function', $start + 10);
    return $next === false ? substr($src, $start) : substr($src, $start, $next - $start);
}

$src = file_get_contents(__DIR__ . '/src/Domain/DocumentBuilder.php');

check('taxInvoice() reads every total-row financial field from $invoice, never $order', function () use ($src) {
    $body = functionBody($src, 'public static function taxInvoice(');

    foreach (['taxable_amount', 'cgst_amount', 'sgst_amount', 'igst_amount', 'cess_amount', 'round_off', 'total_amount'] as $field) {
        if (str_contains($body, "\$order['$field']")) {
            throw new \RuntimeException("taxInvoice() must not read \$order['$field'] — an already-issued invoice must stay faithful to its own snapshot");
        }
        if (!str_contains($body, "\$invoice['$field']")) {
            throw new \RuntimeException("taxInvoice() must read \$invoice['$field']");
        }
    }
});

check('purchaseOrder() (Approved Bill) still reads total_amount from the live $order — intentional, no frozen document to protect', function () use ($src) {
    $body = functionBody($src, 'public static function purchaseOrder(');
    if (!str_contains($body, "\$order['total_amount']")) {
        throw new \RuntimeException('purchaseOrder() must still read the live order.total_amount, so a reprint after correction shows the corrected figure');
    }
});

check('deliveryChallan() remains non-financial: no round_off or total_amount reference', function () use ($src) {
    $body = functionBody($src, 'public static function deliveryChallan(');
    if (stripos($body, 'round_off') !== false || stripos($body, 'total_amount') !== false) {
        throw new \RuntimeException('deliveryChallan() must remain non-financial');
    }
});

check('An UPDATE to orders.total_amount/round_off never touches the invoices snapshot row', function () {
    seedExactTotal();

    // Simulate a fully-populated invoice snapshot the way raiseInvoice()
    // writes one, frozen at whatever the order's totals were at dispatch —
    // here deliberately the OLD, whole-rupee-rounded shape, standing in for
    // one of the 35 real historical invoices about to be backfilled.
    Database::run(
        'INSERT INTO invoices (id, order_id, invoice_number, subtotal, taxable_amount, cgst_amount, sgst_amount, igst_amount, cess_amount, round_off, total_amount)
         VALUES (:id, :order_id, :inv, :subtotal, :taxable, :cgst, :sgst, :igst, :cess, :roundoff, :total)',
        [
            'id' => 'invsnap1-0000-0000-0000-000000000001', 'order_id' => EX_ORDER_A, 'inv' => 'INV/TEST/SNAP001',
            'subtotal' => '2490.40', 'taxable' => '2490.40', 'cgst' => '0.00', 'sgst' => '0.00',
            'igst' => '0.00', 'cess' => '0.00', 'roundoff' => '-0.40', 'total' => '2490.00',
        ]
    );

    // Exactly what the historical backfill's UPDATE does to orders — never
    // touches invoices.
    Database::run(
        'UPDATE orders SET total_amount = :t, round_off = :r WHERE id = :id',
        ['t' => '2490.40', 'r' => '0.00', 'id' => EX_ORDER_A]
    );

    $invoice = Database::selectOne('SELECT * FROM invoices WHERE order_id = :id', ['id' => EX_ORDER_A]);
    assertSame('2490.00', (string) $invoice['total_amount'], 'the invoice snapshot total must stay exactly what it was at raise time');
    assertSame('-0.40', (string) $invoice['round_off'], 'the invoice snapshot round_off must stay exactly what it was at raise time');

    $order = Database::selectOne('SELECT total_amount, round_off FROM orders WHERE id = :id', ['id' => EX_ORDER_A]);
    assertSame('2490.40', (string) $order['total_amount'], 'the order itself must reflect the correction');
    assertSame('0.00', (string) $order['round_off'], 'the order itself must reflect the correction');
});

check('invoices table has the financial snapshot columns DocumentBuilder now depends on', function () {
    $cols = Database::select('SHOW COLUMNS FROM invoices');
    $names = array_column($cols, 'Field');
    foreach (['subtotal', 'taxable_amount', 'cgst_amount', 'sgst_amount', 'igst_amount', 'cess_amount', 'round_off', 'total_amount'] as $need) {
        if (!in_array($need, $names, true)) {
            throw new \RuntimeException("invoices table missing column: $need (production already has it — this is a test-schema-only check)");
        }
    }
});

echo "\n$pass passed, $fail failed\n";
if ($fail > 0) exit(1);
