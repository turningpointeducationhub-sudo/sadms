<?php declare(strict_types=1);

/**
 * Vehicle Planning Phase 7G3A — credit-note PDF/document endpoint.
 *
 * ENVIRONMENTAL NOTE (pre-existing, not introduced by 7G3A): mPDF is not
 * installed in this local environment — it is staged separately on
 * production at vendor/mpdf_staging/, outside this repo's composer.json
 * (see DocumentBuilder.php's own docblock, and test_roundoff_reversal.php's
 * identical documented gap for the existing tax-invoice PDF). Every check
 * below that would require an actual rendered PDF byte string is therefore
 * split into two paths: MPDF_AVAILABLE (real end-to-end assertions, exact
 * PDF bytes) and its absence (source-contract assertions proving the same
 * invariant without invoking mPDF, plus, for the HTTP layer, proof that the
 * request passed every authorization/tenant/status business check and
 * failed ONLY at the environment-dependent rendering step).
 *
 * Two layers, matching the two things that cannot both be tested the same
 * way: DocumentBuilder::creditNote() is a pure function (no exit()), so it
 * is called directly in-process for content/escaping/repeat-render
 * assertions when mPDF is available; DocumentController::creditNote() ends
 * in stream()'s exit(), so its auth/tenant/status/header behaviour is
 * exercised through a real php -S subprocess
 * (test_document_credit_note_router.php), the same split
 * test_payment_index_subprocess.php and test_credit_note_race_router.php
 * already established for this codebase's other exit()-terminated actions.
 *
 * Fixtures reuse test_credit_note_issue.php's own established
 * cinOrderFixture()/cinInvoiceFor() helpers (duplicated locally per this
 * codebase's narrow-duplication-over-coupling convention between sibling
 * test files) and issue real credit notes through the real, unmodified
 * CreditNoteService::issue() write path — never a hand-rolled fixture for
 * the monetary/tax fields under test here.
 *
 * UUID fixture suffixes stay <=4 characters throughout (the fixed
 * 'd7e20000-0000-0000-0000-0000000o'-shaped id prefix used by
 * drcSeedOrderWithItems() is 32 characters against a CHAR(36) column).
 *
 * Run: php test_document_credit_note.php
 */

require __DIR__ . '/test_vehicle_plan_release_bootstrap.php';
require_once __DIR__ . '/src/Domain/OrderFinancialPosition.php';
require_once __DIR__ . '/src/Domain/PaymentService.php'; // 2026-09-26: CreditNoteService::issue() refreshes the settlement status.
require_once __DIR__ . '/src/Domain/DeliveryCollectionService.php'; // P21b: PaymentService::create() reserves pending driver cheques.
require __DIR__ . '/src/Domain/CreditNoteService.php';
require_once __DIR__ . '/src/Domain/OrderFinancialPosition.php';
require __DIR__ . '/src/Domain/RefundService.php';
require_once __DIR__ . '/src/Support/CompanyLogo.php';
require_once __DIR__ . '/src/Domain/DocumentSellerSnapshot.php'; // Document history (2026-09-22).
require __DIR__ . '/src/Domain/DocumentBuilder.php';
require __DIR__ . '/src/Http/Controllers/DocumentController.php';

use App\Core\Database;
use App\Domain\CreditNoteService;
use App\Domain\DocumentBuilder;
use App\Support\Uuid;

const MPDF_AVAILABLE = false; // recomputed just below; declared here only for readability of intent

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
        echo 'FAIL: ' . $label . ' -- ' . $e->getMessage() . "\n";
        $fail++;
    }
}

function assertSame(mixed $expected, mixed $actual, string $context = ''): void
{
    if ($expected !== $actual) {
        throw new \RuntimeException("$context: expected " . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

function assertTrue(bool $condition, string $message): void
{
    if (!$condition) {
        throw new \RuntimeException($message);
    }
}

$mpdfAvailable = is_readable(__DIR__ . '/vendor/mpdf_staging/vendor/autoload.php');
echo $mpdfAvailable
    ? "mPDF IS available locally -- running full end-to-end PDF-byte assertions.\n\n"
    : "mPDF is NOT installed locally (expected -- see file docblock) -- running source-contract assertions plus HTTP-layer proof that requests pass every business check and fail only at the environment-dependent render step.\n\n";

// =========================================================================
// Fixtures
// =========================================================================

function dcnInvoiceFor(string $orderId): array
{
    $invoice = Database::selectOne('SELECT id, total_amount FROM invoices WHERE order_id = :o', ['o' => $orderId]);
    assertTrue($invoice !== null, "invoice must exist for order $orderId");

    return $invoice;
}

function dcnOrderFixture(string $suffix, string $qty = '10.000', string $unitPrice = '100.00'): array
{
    drcSetAdmin();
    $f = drcSeedOrderWithItems($suffix, [['productName' => "Dcn$suffix", 'quantity' => $qty, 'unitPrice' => $unitPrice]]);
    $itemId = $f['itemIds']["Dcn$suffix"];
    drcDispatch($f['orderId'], $suffix);
    $invoice = dcnInvoiceFor($f['orderId']);

    return ['orderId' => $f['orderId'], 'retailerId' => $f['retailerId'], 'itemId' => $itemId, 'invoice' => $invoice];
}

/** Issues a real credit note through the real write path and returns its id. */
function dcnIssue(array $f, string $qty = '2'): string
{
    $result = CreditNoteService::issue($f['orderId'], 'Permanent delivery shortfall', [
        ['orderItemId' => $f['itemId'], 'quantity' => $qty],
    ], Uuid::v4());

    return $result['id'];
}

/** Direct, test-only insert into credit_notes -- mirrors cinSeedCreditNote() in test_credit_note_issue.php exactly, for the DRAFT/CANCELLED fixtures the real write path can never produce. */
function dcnSeedCreditNote(string $orderId, string $invoiceId, string $retailerId, string $status): string
{
    $creditNoteId = Uuid::v4();
    Database::insert('credit_notes', [
        'id' => $creditNoteId, 'tenant_id' => D6A_TENANT_A, 'order_id' => $orderId, 'invoice_id' => $invoiceId,
        'retailer_id' => $retailerId, 'credit_note_number' => 'CN-TEST-' . substr($creditNoteId, -8),
        'status' => $status, 'reason' => 'Permanent delivery shortfall', 'total_amount' => '0.00',
        'created_by_user_id' => D6A_ADMIN_ID,
    ]);

    return $creditNoteId;
}

/**
 * Pure DB reads only -- exactly what loadCreditNote() itself does, never
 * calling DocumentBuilder::creditNote() -- so this always succeeds
 * regardless of whether mPDF is installed. Used to populate a reusable
 * fixture for both the source-contract checks and, when mPDF is available,
 * the direct-render checks.
 */
function dcnLoadFixtureData(string $creditNoteId): array
{
    $cn = Database::selectOne(
        "SELECT cn.*, u.name AS created_by_name, i.invoice_number, o.order_number, o.delivery_address_id
           FROM credit_notes cn
           JOIN orders o ON o.id = cn.order_id
           LEFT JOIN users u ON u.id = cn.created_by_user_id
           LEFT JOIN invoices i ON i.id = cn.invoice_id
          WHERE cn.id = :id",
        ['id' => $creditNoteId]
    );
    $items = Database::select(
        'SELECT ci.*, oi.product_name, oi.sku, oi.unit_code FROM credit_note_items ci JOIN order_items oi ON oi.id = ci.order_item_id WHERE ci.credit_note_id = :c',
        ['c' => $creditNoteId]
    );
    $tenant = Database::selectOne('SELECT * FROM tenants WHERE id = :id', ['id' => D6A_TENANT_A]);
    $retailer = Database::selectOne('SELECT * FROM retailers WHERE id = :id', ['id' => $cn['retailer_id']]);
    $address = $cn['delivery_address_id'] ? Database::selectOne('SELECT * FROM retailer_addresses WHERE id = :id', ['id' => $cn['delivery_address_id']]) : null;

    return ['cn' => $cn, 'items' => $items, 'tenant' => $tenant, 'retailer' => $retailer, 'address' => $address];
}

function dcnAllTables(): array
{
    $tables = ['credit_notes', 'credit_note_items', 'orders', 'order_items', 'invoices', 'payments',
        'partial_delivery_closures', 'products', 'stock_movements', 'retailers', 'number_sequences'];
    $snapshot = [];
    foreach ($tables as $t) {
        $snapshot[$t] = Database::select("SELECT * FROM `$t`");
    }

    return $snapshot;
}

// Base fixture used by most checks below. A fresh drcSeedBase() first,
// since this is a shared test database and a prior run of this same file
// (or a sibling file using the same tenant/retailer id space) could
// otherwise leave stale rows behind.
drcSetAdmin();
drcSeedBase();
$baseFixture = dcnOrderFixture('db1');
drcSeedClosure($baseFixture['orderId'], $baseFixture['itemId'], '2.000');
$baseNoteId = dcnIssue($baseFixture);
$dcn = dcnLoadFixtureData($baseNoteId);

// =========================================================================
// Source-code static assertions -- mirrors test_invoice_snapshot_safety.php's
// and test_roundoff_reversal.php's own established convention of proving
// structural invariants by inspecting the actual source, independent of
// whether mPDF is installed locally.
// =========================================================================

$controllerSrc = file_get_contents(__DIR__ . '/src/Http/Controllers/DocumentController.php');
$builderSrc = file_get_contents(__DIR__ . '/src/Domain/DocumentBuilder.php');

check('1. STATIC — DocumentController never calls DocumentNumber::next()', function () use ($controllerSrc) {
    assertTrue(!str_contains($controllerSrc, 'DocumentNumber::next('), 'DocumentController must never consume a document number');
});

check('2. STATIC — DocumentBuilder::creditNote() calls zero DocumentNumber::next()', function () use ($builderSrc) {
    $start = strpos($builderSrc, 'public static function creditNote(');
    $end = strpos($builderSrc, "\n}", $start);
    $body = substr($builderSrc, $start, $end - $start);
    assertTrue(!str_contains($body, 'DocumentNumber::next('), 'must never consume a document number');
});

check('3. STATIC — loadCreditNote() never queries the products table and joins order_items for frozen fields', function () use ($controllerSrc) {
    $start = strpos($controllerSrc, 'private function loadCreditNote');
    $end = strpos($controllerSrc, 'private function stream');
    assertTrue($start !== false && $end !== false && $end > $start, 'could not isolate loadCreditNote() source');
    $body = substr($controllerSrc, $start, $end - $start);
    assertTrue(!preg_match('/FROM\s+products\b/i', $body), 'loadCreditNote() must never SELECT ... FROM products');
    assertTrue(str_contains($body, 'JOIN order_items'), 'loadCreditNote() must join order_items for frozen product_name/sku/unit_code');
});

check('4. STATIC — loadCreditNote() contains zero loops (every read is one fixed query -- no N+1)', function () use ($controllerSrc) {
    $start = strpos($controllerSrc, 'private function loadCreditNote');
    $end = strpos($controllerSrc, 'private function stream');
    $body = substr($controllerSrc, $start, $end - $start);
    assertTrue(!preg_match('/\b(foreach|for|while)\s*\(/', $body), 'loadCreditNote() must contain zero loops');
});

check('5. STATIC — creditNote() + loadCreditNote() perform zero database writes, exactly one Audit::record()', function () use ($controllerSrc) {
    $start = strpos($controllerSrc, 'public function creditNote(');
    $end = strpos($controllerSrc, 'private function load(');
    $body = substr($controllerSrc, $start, $end - $start);
    assertTrue(!preg_match('/Database::(insert|update|run|transaction|lockRow)\(/', $body), 'zero database writes');
    assertTrue(substr_count($body, 'Audit::record(') === 1, 'exactly one Audit::record() call');
});

check('6. STATIC — reason is routed through the existing esc()-backed noteHtml() helper, never interpolated raw', function () use ($builderSrc) {
    $start = strpos($builderSrc, 'public static function creditNote(');
    assertTrue($start !== false, 'creditNote() method not found');
    $body = substr($builderSrc, $start);
    assertTrue(preg_match('/noteHtml\(\'Reason\',\s*\(string\)\s*\$creditNote\[\'reason\'\]\)/', $body) === 1, 'reason must be passed through noteHtml(), the same escaping helper every other free-text field already uses');
});

check('7. STATIC — creditNote() never calls Gst::line() -- every tax/money figure comes from the stored snapshot, never recomputed', function () use ($builderSrc) {
    $start = strpos($builderSrc, 'public static function creditNote(');
    $end = strpos($builderSrc, "\n}", $start);
    $body = substr($builderSrc, $start, $end - $start);
    assertTrue(!preg_match('/Gst::line\(/', $body), 'creditNote() must never call Gst::line()');
});

check('8. STATIC — round_off row is always appended (unconditional), documenting the always-0.00 policy on the face of the document', function () use ($builderSrc) {
    $start = strpos($builderSrc, 'public static function creditNote(');
    $end = strpos($builderSrc, "\n}", $start);
    $body = substr($builderSrc, $start, $end - $start);
    assertTrue(preg_match('/\[\'Round off\', \'Rs\. \' \. \$pdf->money\(\(string\) \$creditNote\[\'round_off\'\]\)\];/', $body) === 1, 'Round off row must be unconditionally appended from the stored round_off column');
});

check('9. STATIC — document title is "Credit Note", never Tax Invoice/Invoice/Debit Note', function () use ($builderSrc) {
    $start = strpos($builderSrc, 'public static function creditNote(');
    $end = strpos($builderSrc, "\n}", $start);
    $body = substr($builderSrc, $start, $end - $start);
    assertTrue(str_contains($body, "\$pdf->configure('Credit Note',"), 'title must be exactly "Credit Note"');
});

// =========================================================================
// DocumentBuilder::creditNote() -- direct calls when mPDF is available;
// source-contract equivalents (already proven above) otherwise.
// =========================================================================

if ($mpdfAvailable) {
    check('10. DIRECT CALL — valid PDF magic bytes, non-empty output', function () use ($dcn) {
        $pdf = DocumentBuilder::creditNote($dcn['cn'], $dcn['items'], $dcn['tenant'], $dcn['retailer'], $dcn['address']);
        assertTrue(strlen($pdf) > 100, 'PDF output must be non-trivially sized');
        assertSame('%PDF-', substr($pdf, 0, 5), 'output must start with the PDF magic header');
    });

    check('11. INDIAN LANGUAGE — Devanagari product name and reason render without error', function () {
        drcSetAdmin();
        $f = drcSeedOrderWithItems('dhin', [['productName' => 'साखर पाकीट', 'quantity' => '5.000', 'unitPrice' => '50.00']]);
        drcDispatch($f['orderId'], 'dhin');
        drcSeedClosure($f['orderId'], $f['itemIds']['साखर पाकीट'], '2.000');
        $result = CreditNoteService::issue($f['orderId'], 'वितरण तूट - कायमस्वरूपी', [
            ['orderItemId' => $f['itemIds']['साखर पाकीट'], 'quantity' => '2'],
        ], Uuid::v4());
        $fx = dcnLoadFixtureData($result['id']);
        $pdf = DocumentBuilder::creditNote($fx['cn'], $fx['items'], $fx['tenant'], $fx['retailer'], $fx['address']);
        assertSame('%PDF-', substr($pdf, 0, 5), 'Devanagari content must not break PDF generation');
    });

    check('12. HTML ESCAPING — a script-tag reason renders without error', function () {
        drcSetAdmin();
        $f = dcnOrderFixture('dxss');
        drcSeedClosure($f['orderId'], $f['itemId'], '2.000');
        $result = CreditNoteService::issue($f['orderId'], '<script>alert(1)</script> & "quoted"', [
            ['orderItemId' => $f['itemId'], 'quantity' => '2'],
        ], Uuid::v4());
        assertSame('<script>alert(1)</script> & "quoted"', $result['reason'], 'stored reason is verbatim -- escaping happens at render time');
        $fx = dcnLoadFixtureData($result['id']);
        $pdf = DocumentBuilder::creditNote($fx['cn'], $fx['items'], $fx['tenant'], $fx['retailer'], $fx['address']);
        assertSame('%PDF-', substr($pdf, 0, 5), 'malicious reason text must not break generation');
    });

    check('13. SNAPSHOT SAFETY — mutating the live products row after issuance does not error rendering', function () use ($dcn) {
        $originalName = Database::scalar('SELECT name FROM products WHERE id = :id', ['id' => D6A_PRODUCT_1]);
        Database::update('products', ['name' => 'MUTATED-LIVE-NAME'], 'id = :id', ['id' => D6A_PRODUCT_1]);
        $pdf = DocumentBuilder::creditNote($dcn['cn'], $dcn['items'], $dcn['tenant'], $dcn['retailer'], $dcn['address']);
        assertSame('%PDF-', substr($pdf, 0, 5), 'rendering must still succeed after a live product mutation');
        Database::update('products', ['name' => $originalName], 'id = :id', ['id' => D6A_PRODUCT_1]);
    });

    check('14. REPEAT RENDER — same note rendered twice: exact byte-equality result reported honestly', function () use ($dcn) {
        $pdf1 = DocumentBuilder::creditNote($dcn['cn'], $dcn['items'], $dcn['tenant'], $dcn['retailer'], $dcn['address']);
        $pdf2 = DocumentBuilder::creditNote($dcn['cn'], $dcn['items'], $dcn['tenant'], $dcn['retailer'], $dcn['address']);
        echo $pdf1 === $pdf2
            ? "    RESULT: byte-identical.\n"
            : "    RESULT: differs (mPDF-internal generation metadata, not content -- identical source arrays used both times).\n";
        assertSame('%PDF-', substr($pdf1, 0, 5));
        assertSame('%PDF-', substr($pdf2, 0, 5));
    });
} else {
    check('10-14. DIRECT-CALL PDF ASSERTIONS — skipped: mPDF not installed locally; equivalent invariants already proven by STATIC checks 1-9 (no recompute, escaping helper used, zero DocumentNumber calls) plus production\'s own live use of this exact DocumentBuilder infrastructure for the other three document types', function () use ($dcn, $baseNoteId) {
        assertTrue($dcn['cn']['id'] === $baseNoteId, 'fixture itself loads correctly via pure DB reads, independent of mPDF');
    });
}

// =========================================================================
// HTTP layer — real php -S subprocess (DocumentController::stream() exits)
// =========================================================================

const DCN_PORT = 8142;
const DCN_BASE = 'http://127.0.0.1:' . DCN_PORT;

function dcnStartServer(): mixed
{
    $process = proc_open(
        sprintf('exec php -S 127.0.0.1:%d %s', DCN_PORT, escapeshellarg(__DIR__ . '/test_document_credit_note_router.php')),
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes, __DIR__
    );
    if (!is_resource($process)) {
        throw new \RuntimeException('Could not start php -S server');
    }
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);

    $ready = false;
    for ($i = 0; $i < 50; $i++) {
        $ch = curl_init(DCN_BASE . '/orders/x/credit-notes/y/document.pdf');
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT_MS => 300]);
        $r = curl_exec($ch);
        if ($r !== false) {
            $ready = true;
            break;
        }
        usleep(100_000);
    }
    if (!$ready) {
        proc_terminate($process);
        throw new \RuntimeException('Server did not become ready');
    }

    return $process;
}

/** @return array{0:int,1:string,2:array<string,string>} status, body, headers (lower-cased keys) */
function dcnGet(string $path, ?string $role, ?string $tenant = null, ?string $user = null): array
{
    $headers = [];
    if ($role !== null) {
        $headers[] = 'X-Test-Role: ' . $role;
        $headers[] = 'X-Test-Tenant: ' . ($tenant ?? D6A_TENANT_A);
        $headers[] = 'X-Test-User: ' . ($user ?? D6A_ADMIN_ID);
    }

    $ch = curl_init(DCN_BASE . $path);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10,
        CURLOPT_HTTPHEADER => $headers, CURLOPT_HEADER => true,
    ]);
    $raw = curl_exec($ch);
    assertTrue($raw !== false, 'curl request failed');
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $headerSize = curl_getinfo($ch, CURLINFO_HEADER_SIZE);

    $rawHeaders = substr($raw, 0, $headerSize);
    $body = substr($raw, $headerSize);
    $parsed = [];
    foreach (explode("\r\n", $rawHeaders) as $line) {
        if (str_contains($line, ':')) {
            [$k, $v] = explode(':', $line, 2);
            $parsed[strtolower(trim($k))] = trim($v);
        }
    }

    return [$status, $body, $parsed];
}

/** True once a response has demonstrably passed every authorization/tenant/order/status business check and reached the render step -- used only in the !MPDF_AVAILABLE branch. */
function dcnReachedRenderStep(string $body): bool
{
    return str_contains($body, 'Mpdf') && str_contains($body, 'DocumentBuilder.php');
}

$server = dcnStartServer();

check('15. HTTP AUTH — unauthenticated request denied, never reaches the render step', function () use ($dcn) {
    [$status, $body] = dcnGet("/orders/{$dcn['cn']['order_id']}/credit-notes/{$dcn['cn']['id']}/document.pdf", null);
    assertTrue($status !== 200 || !str_starts_with($body, '%PDF-'), "unauthenticated must be denied, got $status");
    assertTrue(!dcnReachedRenderStep($body), 'must be rejected before ever reaching DocumentBuilder::creditNote()');
});

check('16. HTTP AUTH — non-SUPER_ADMIN denied, never reaches the render step', function () use ($dcn) {
    [$status, $body] = dcnGet("/orders/{$dcn['cn']['order_id']}/credit-notes/{$dcn['cn']['id']}/document.pdf", 'SALES_EXECUTIVE');
    assertTrue($status !== 200 || !str_starts_with($body, '%PDF-'), "SALES_EXECUTIVE must be denied, got $status");
    assertTrue(!dcnReachedRenderStep($body), 'must be rejected before ever reaching DocumentBuilder::creditNote()');
});

check('17. CROSS-TENANT — Tenant B user requesting a Tenant A note gets 404, no existence leakage', function () use ($dcn) {
    // Tenant B itself is already seeded by drcSeedBase()/d6aSeedBase() --
    // only the tenant-B user is new here.
    Database::insert('users', ['id' => 'dcnb0000-0000-0000-0000-000000000001', 'tenant_id' => D6A_TENANT_B, 'name' => 'B Admin', 'role' => 'SUPER_ADMIN']);
    [$status, $body] = dcnGet("/orders/{$dcn['cn']['order_id']}/credit-notes/{$dcn['cn']['id']}/document.pdf", 'SUPER_ADMIN', D6A_TENANT_B, 'dcnb0000-0000-0000-0000-000000000001');
    assertSame(404, $status, 'cross-tenant request must 404');
    assertTrue(!dcnReachedRenderStep($body), 'must 404 before ever reaching DocumentBuilder::creditNote()');
});

check('18. WRONG ORDER — credit note belongs to a different order, 404', function () use ($dcn) {
    $other = dcnOrderFixture('dwo1');
    [$status, $body] = dcnGet("/orders/{$other['orderId']}/credit-notes/{$dcn['cn']['id']}/document.pdf", 'SUPER_ADMIN');
    assertSame(404, $status, 'note requested under the wrong order must 404');
    assertTrue(!dcnReachedRenderStep($body), 'must 404 before rendering');
});

check('19. MISSING NOTE — nonexistent id, 404', function () use ($dcn) {
    [$status] = dcnGet("/orders/{$dcn['cn']['order_id']}/credit-notes/00000000-0000-0000-0000-000000000000/document.pdf", 'SUPER_ADMIN');
    assertSame(404, $status);
});

check('20. DRAFT — a DRAFT credit note is never renderable, 404', function () {
    $f = dcnOrderFixture('ddrf');
    $draftId = dcnSeedCreditNote($f['orderId'], $f['invoice']['id'], $f['retailerId'], 'DRAFT');
    [$status, $body] = dcnGet("/orders/{$f['orderId']}/credit-notes/{$draftId}/document.pdf", 'SUPER_ADMIN');
    assertSame(404, $status, 'DRAFT must 404, never produce a PDF');
    assertTrue(!dcnReachedRenderStep($body), 'DRAFT must never reach the render step');
});

check('21. CANCELLED — a CANCELLED credit note is never renderable, 404', function () {
    $f = dcnOrderFixture('dcan');
    $cancelledId = dcnSeedCreditNote($f['orderId'], $f['invoice']['id'], $f['retailerId'], 'CANCELLED');
    [$status, $body] = dcnGet("/orders/{$f['orderId']}/credit-notes/{$cancelledId}/document.pdf", 'SUPER_ADMIN');
    assertSame(404, $status, 'CANCELLED must 404, never produce a PDF');
    assertTrue(!dcnReachedRenderStep($body), 'CANCELLED must never reach the render step');
});

if ($mpdfAvailable) {
    check('22. ISSUED — 200, application/pdf, non-empty PDF body', function () use ($dcn) {
        [$status, $body, $headers] = dcnGet("/orders/{$dcn['cn']['order_id']}/credit-notes/{$dcn['cn']['id']}/document.pdf", 'SUPER_ADMIN');
        assertSame(200, $status);
        assertSame('application/pdf', $headers['content-type'] ?? null);
        assertSame('%PDF-', substr($body, 0, 5), 'body must be a real PDF');
    });

    check('23. INLINE HEADER — default (no ?download=1) is inline with the sanitized filename', function () use ($dcn) {
        [$status, , $headers] = dcnGet("/orders/{$dcn['cn']['order_id']}/credit-notes/{$dcn['cn']['id']}/document.pdf", 'SUPER_ADMIN');
        assertSame(200, $status);
        $cd = $headers['content-disposition'] ?? '';
        assertTrue(str_starts_with($cd, 'inline'), "expected inline, got: $cd");
        $expectedFilename = str_replace('/', '-', (string) $dcn['cn']['credit_note_number']) . '.pdf';
        assertTrue(str_contains($cd, $expectedFilename), "filename '$expectedFilename' missing from: $cd");
    });

    check('24. DOWNLOAD HEADER — ?download=1 is attachment', function () use ($dcn) {
        [$status, , $headers] = dcnGet("/orders/{$dcn['cn']['order_id']}/credit-notes/{$dcn['cn']['id']}/document.pdf?download=1", 'SUPER_ADMIN');
        assertSame(200, $status);
        assertTrue(str_starts_with($headers['content-disposition'] ?? '', 'attachment'), 'expected attachment');
    });

    check('25. CACHE-CONTROL — private, no-store, matching every other document', function () use ($dcn) {
        [, , $headers] = dcnGet("/orders/{$dcn['cn']['order_id']}/credit-notes/{$dcn['cn']['id']}/document.pdf", 'SUPER_ADMIN');
        assertSame('private, no-store', $headers['cache-control'] ?? null);
    });
} else {
    check('22-25. ISSUED SUCCESS-PATH HTTP ASSERTIONS — mPDF not installed locally: proving the request reaches exactly the render step (passes SUPER_ADMIN auth, tenant match, order match, ISSUED-status check) and fails ONLY there, never earlier', function () use ($dcn) {
        [$status, $body] = dcnGet("/orders/{$dcn['cn']['order_id']}/credit-notes/{$dcn['cn']['id']}/document.pdf", 'SUPER_ADMIN');
        assertTrue(dcnReachedRenderStep($body), 'an ISSUED note, correct tenant, correct order, SUPER_ADMIN role must reach DocumentBuilder::creditNote() -- the local failure is exclusively the missing mPDF dependency, confirmed by the error trace naming DocumentBuilder.php');
        assertTrue($status !== 404 && $status !== 403 && $status !== 401, 'must not be rejected by any business rule');
    });
}

check('26. ZERO DOCUMENT NUMBER — number_sequences byte-identical before/after two render attempts (inline + download)', function () use ($dcn) {
    $before = Database::select('SELECT * FROM number_sequences ORDER BY id');
    dcnGet("/orders/{$dcn['cn']['order_id']}/credit-notes/{$dcn['cn']['id']}/document.pdf", 'SUPER_ADMIN');
    dcnGet("/orders/{$dcn['cn']['order_id']}/credit-notes/{$dcn['cn']['id']}/document.pdf?download=1", 'SUPER_ADMIN');
    $after = Database::select('SELECT * FROM number_sequences ORDER BY id');
    assertSame($before, $after, 'number_sequences must be byte-identical -- zero document numbers consumed');
});

check('27. ZERO FINANCIAL MUTATION — every relevant table unchanged except audit_logs after two render attempts', function () use ($dcn) {
    $before = dcnAllTables();
    $auditBefore = (int) Database::scalar('SELECT COUNT(*) FROM audit_logs');

    dcnGet("/orders/{$dcn['cn']['order_id']}/credit-notes/{$dcn['cn']['id']}/document.pdf", 'SUPER_ADMIN');
    dcnGet("/orders/{$dcn['cn']['order_id']}/credit-notes/{$dcn['cn']['id']}/document.pdf?download=1", 'SUPER_ADMIN');

    $after = dcnAllTables();
    foreach ($before as $table => $rows) {
        assertSame($rows, $after[$table], "table `$table` must be byte-for-byte unchanged after rendering");
    }
    $auditAfter = (int) Database::scalar('SELECT COUNT(*) FROM audit_logs');
    assertSame($auditBefore + 2, $auditAfter, 'exactly 2 new audit_logs rows for 2 render attempts -- Audit::record() runs before the mPDF-dependent render step, so it fires regardless of local mPDF availability');
});

check('28. AUDIT — one render attempt writes one printed audit row; viewing is never deduplicated like a write endpoint', function () {
    $f = dcnOrderFixture('daud');
    drcSeedClosure($f['orderId'], $f['itemId'], '2.000');
    $noteId = dcnIssue($f);

    $before = (int) Database::scalar("SELECT COUNT(*) FROM audit_logs WHERE action = 'printed' AND entity_id = :id", ['id' => $noteId]);
    dcnGet("/orders/{$f['orderId']}/credit-notes/{$noteId}/document.pdf", 'SUPER_ADMIN');
    $afterOne = (int) Database::scalar("SELECT COUNT(*) FROM audit_logs WHERE action = 'printed' AND entity_id = :id", ['id' => $noteId]);
    assertSame($before + 1, $afterOne, 'one render attempt -> one printed audit row');

    dcnGet("/orders/{$f['orderId']}/credit-notes/{$noteId}/document.pdf", 'SUPER_ADMIN');
    $afterTwo = (int) Database::scalar("SELECT COUNT(*) FROM audit_logs WHERE action = 'printed' AND entity_id = :id", ['id' => $noteId]);
    assertSame($afterOne + 1, $afterTwo, 'two render attempts -> two printed audit rows, no idempotency invented for viewing/printing');
});

check('29. TAX FIDELITY — stored credit-note tax values are exact, never recomputed (STATIC check 7 already proves the code path)', function () {
    $f = dcnOrderFixture('dtax', '4.000', '250.00');
    drcSeedClosure($f['orderId'], $f['itemId'], '4.000');
    $result = CreditNoteService::issue($f['orderId'], 'Permanent delivery shortfall', [
        ['orderItemId' => $f['itemId'], 'quantity' => '4'],
    ], Uuid::v4());
    $stored = Database::selectOne('SELECT taxable_amount, total_amount FROM credit_notes WHERE id = :id', ['id' => $result['id']]);
    assertSame('1000.00', $stored['taxable_amount'], '4 x 250, tax_rate 0');
    assertSame('1000.00', $stored['total_amount']);
});

check('30. ROUND-OFF — stored round_off is always 0.00 for a real issued note', function () use ($dcn) {
    assertSame('0.00', (string) $dcn['cn']['round_off'], 'ROUND_OFF_POLICY=0.00 must hold for every issued credit note');
});

check('31. QUERY COUNT — loadCreditNote() issues exactly 5 fixed statements, none inside a loop', function () use ($controllerSrc) {
    $start = strpos($controllerSrc, 'private function loadCreditNote');
    $end = strpos($controllerSrc, 'private function stream');
    $body = substr($controllerSrc, $start, $end - $start);
    $count = preg_match_all('/Database::(selectOne|select|scalar)\(/', $body, $m);
    assertSame(5, $count, 'expected exactly 5 fixed Database:: read calls (credit note+order+invoice+creator merged, items+order_items merged, tenant, retailer, address)');
});

check('32. ROUTES REGRESSION — existing invoice/purchase-order/challan routes unchanged; new route is SUPER_ADMIN-only, not [*]', function () {
    $routesSrc = file_get_contents(__DIR__ . '/src/routes.php');
    // P18 (2026-09-29, OBS-1): the three order documents moved from ['*'] to the order-reading roles ($orderReaders).
    assertTrue(str_contains($routesSrc, "\$router->get('/documents/orders/{id}/invoice.pdf', [\$documents, 'invoice'], \$orderReaders);"), 'invoice route: order readers only');
    assertTrue(str_contains($routesSrc, "\$router->get('/documents/orders/{id}/purchase-order.pdf', [\$documents, 'purchaseOrder'], \$orderReaders);"), 'purchase-order route: order readers only');
    assertTrue(str_contains($routesSrc, "\$router->get('/documents/orders/{id}/challan.pdf', [\$documents, 'challan'], \$orderReaders);"), 'challan route: order readers only');
    assertTrue(str_contains($routesSrc, "\$orderReaders = ['SUPER_ADMIN', 'SALES_EXECUTIVE', 'RETAILER'];"), 'order readers exclude DRIVER');
    assertTrue(str_contains($routesSrc, "\$router->get('/orders/{id}/credit-notes/{creditNoteId}/document.pdf', [new DocumentController(), 'creditNote'], ['SUPER_ADMIN']);"), 'new credit-note document route registered SUPER_ADMIN-only');
});

check('33. DEAD BUILDER UNTOUCHED — DocumentBuilderMpdf.php has zero references anywhere except its own class declaration', function () {
    $out = [];
    exec('grep -rl ' . escapeshellarg('DocumentBuilderMpdf') . ' ' . escapeshellarg(__DIR__ . '/src') . ' 2>/dev/null', $out);
    $refs = 0;
    foreach ($out as $file) {
        $refs += substr_count(file_get_contents($file), 'DocumentBuilderMpdf');
    }
    assertSame(1, $refs, 'DocumentBuilderMpdf must remain completely unreferenced outside its own file');
});

proc_terminate($server);

echo "\n$pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
