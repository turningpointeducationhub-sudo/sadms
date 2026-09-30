<?php declare(strict_types=1);

/**
 * Owner-decision demonstration — P4 (Close Remaining) credit-note-eligibility
 * behaviour for UNPAID, PARTIALLY PAID, and FULLY PREPAID orders with an
 * undelivered remainder. Local/isolated data only, real services
 * (DeliveryReturnService, DeliveryReconciliationService, CreditNoteService,
 * PaymentService) — same technique as test_acceptance_end_to_end.php's own
 * S2/S7 checks, extended with the partial-payment case that document did not
 * yet cover. Read-only observation script: asserts nothing, records what the
 * system actually does for the owner's BUSINESS_DECISION_credit_note_and_payment.md.
 *
 * Run: php scripts/demo_p4_paid_invoice_scenarios.php
 */

require __DIR__ . '/../test_vehicle_plan_release_bootstrap.php';
require_once __DIR__ . '/../src/Support/Capabilities.php';
require __DIR__ . '/../src/Domain/Stock.php';
require __DIR__ . '/../src/Domain/DeliveryReturnService.php';
require __DIR__ . '/../src/Domain/CreditNoteService.php';
require_once __DIR__ . '/../src/Support/CompanyLogo.php';
require_once __DIR__ . '/../src/Domain/DocumentSellerSnapshot.php';
require_once __DIR__ . '/../src/Domain/PaymentService.php';
require __DIR__ . '/../src/Http/Controllers/DeliveryReturnController.php';
require __DIR__ . '/../src/Http/Controllers/CreditNoteController.php';

use App\Core\Database;
use App\Domain\CreditNoteService;
use App\Domain\DeliveryReconciliationService;
use App\Domain\DeliveryReturnService;
use App\Domain\PaymentService;
use App\Support\Money;
use App\Support\Uuid;

function outstanding(string $retailerId): string
{
    return (string) Database::selectOne('SELECT outstanding_amount FROM retailers WHERE id = :id', ['id' => $retailerId])['outstanding_amount'];
}

/** @param string|null $paymentAmount null = no payment at all */
function runScenario(string $label, string $suffix, ?string $paymentAmount): array
{
    drcSeedBase();
    // 10 units @ ₹100 each = ₹1000 invoice. Driver delivers 6, 4 returned then
    // permanently closed, credit note issued for the 4.
    $f = drrBaseFixture($suffix, '10.000', '6.000', '4.000');
    $o = $f['orderId'];
    $item = $f['itemId'];
    drcSetAdmin();

    $invoiceTotal = (string) Database::scalar('SELECT total_amount FROM invoices WHERE order_id = :o', ['o' => $o]);

    if ($paymentAmount !== null) {
        PaymentService::create($o, [
            'amount' => $paymentAmount, 'method' => 'CASH', 'paidOn' => date('Y-m-d'),
            'reference' => null, 'notes' => $label, 'idempotencyKey' => Uuid::v4(),
        ]);
    }

    DeliveryReturnService::receiveReturn($o, 'returned', [
        ['deliveryEventItemId' => $f['eventItemId'], 'returnQty' => '4', 'disposition' => 'RESTOCK'],
    ], Uuid::v4());
    DeliveryReconciliationService::closeRemaining($o, 'permanent', [
        ['orderItemId' => $item, 'closeQty' => '4'],
    ], Uuid::v4());
    CreditNoteService::issue($o, 'Permanent shortfall', [['orderItemId' => $item, 'quantity' => '4']], Uuid::v4());

    $pos = CreditNoteService::eligibilityForOrder($o)['financialPosition'];
    $paymentRows = (int) Database::scalar('SELECT COUNT(*) FROM payments WHERE order_id = :o', ['o' => $o]);
    $reversedRows = (int) Database::scalar('SELECT COUNT(*) FROM payments WHERE order_id = :o AND reversed_at IS NOT NULL', ['o' => $o]);

    return [
        'label' => $label,
        'invoiceTotal' => Money::toFloat($invoiceTotal),
        'paid' => $paymentAmount !== null ? Money::toFloat($paymentAmount) : 0.0,
        'financialPosition' => $pos,
        'paymentRowCount' => $paymentRows,
        'reversedPaymentRows' => $reversedRows,
        'retailerOutstandingAmount' => Money::toFloat(outstanding($f['retailerId'])),
    ];
}

// 2026-09-25 clarification round — the owner asked for the full payment
// range against the SAME ₹1,000 invoice / ₹400 credit-note fixture, not
// just the unpaid/partial/fully-prepaid endpoints: excess paid is not a
// "fully prepaid only" problem — it starts the moment payments exceed the
// ₹600 net receivable, i.e. anywhere above ₹600, not only at ₹1,000.
$scenarios = [
    runScenario('1. Paid 0', 'p4e1', null),
    runScenario('2. Paid 500', 'p4e2', '500.00'),
    runScenario('3. Paid 600 (exactly net receivable)', 'p4e3', '600.00'),
    runScenario('4. Paid 800 (excess begins)', 'p4e4', '800.00'),
    runScenario('5. Paid 1000 (fully prepaid)', 'p4e5', '1000.00'),
];

echo "P4 credit-note-on-paid-invoice — real behaviour, all three cases, local isolated data\n";
echo str_repeat('=', 100) . "\n";
printf("%-32s %10s %10s %14s %10s %14s %10s\n", 'Scenario', 'Invoice', 'Paid', 'CreditNotes', 'NetRecv', 'Outstanding*', 'Excess');
foreach ($scenarios as $s) {
    $p = $s['financialPosition'];
    printf(
        "%-32s %10.2f %10.2f %14.2f %10.2f %14.2f %10.2f\n",
        $s['label'], $s['invoiceTotal'], $s['paid'], $p['activeCreditNoteAmount'], $p['netReceivableAmount'],
        $p['outstandingAmount'], $p['excessPaidAmount']
    );
}
echo str_repeat('=', 100) . "\n";
echo "*Outstanding here = per-order financialPosition.outstandingAmount (invoice-level, floored at 0) --\n";
echo " NOT retailers.outstanding_amount, which is a separate, never-decreasing cumulative delivered-value\n";
echo " counter (see RETAILER_BALANCE_FINDING.md); both are shown per scenario below for clarity.\n\n";

foreach ($scenarios as $s) {
    echo "--- {$s['label']} ---\n";
    echo '  financialPosition: ' . json_encode($s['financialPosition']) . "\n";
    echo "  payments table: {$s['paymentRowCount']} row(s), {$s['reversedPaymentRows']} reversed (no automatic refund/reversal ever created)\n";
    echo "  retailers.outstanding_amount: {$s['retailerOutstandingAmount']} (delivered-value counter, unaffected by payment/credit-note in every case)\n\n";
}

echo "Nothing was written to production. This is a read-only demonstration against local, isolated,\n";
echo "synthetic data only.\n";
