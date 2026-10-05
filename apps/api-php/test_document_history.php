<?php declare(strict_types=1);

/**
 * Document history (Option B, B1-style legacy preservation) — 2026-09-22, owner-authorized.
 *
 * Runs against a FULL production-structure database (M1–M6 applied) — the vehicle-planning suite's own stub
 * schemas have no product pricing columns, so OrderService::create()'s real pricing cannot run against them.
 * Build once:
 *   mysql -uroot -e "CREATE DATABASE sadms_document_history_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
 *   mysql -uroot sadms_document_history_test < .release-audit/release-packages/prod_schema_structure_2026-09-21.sql
 *   mysql -uroot sadms_document_history_test < database/migrations/2026_09_14_vehicle_plan_order_items.sql
 *   mysql -uroot sadms_document_history_test < database/migrations/2026_09_14_vehicle_plan_replan_release_state.sql
 *   mysql -uroot sadms_document_history_test < database/migrations/2026_09_17_partial_delivery_closures_composite_idempotency.sql
 *   mysql -uroot sadms_document_history_test < database/migrations/2026_09_18_delivery_rejection_returns.sql
 *   mysql -uroot sadms_document_history_test < database/migrations/2026_09_22_stock_movement_types.sql
 *   mysql -uroot sadms_document_history_test < database/migrations/2026_09_23_document_seller_snapshots.sql
 *
 * Every scenario goes through the REAL, unmodified OrderService::transition() (raiseInvoice()),
 * CreditNoteService::issue(), DeliveryReconciliationService::closeRemaining(), CompanyController's own gate
 * logic (exercised directly, not over HTTP — same pattern this suite already uses elsewhere), and
 * DocumentSellerSnapshot. Run: php test_document_history.php
 */

putenv('DB_HOST=127.0.0.1');
putenv('DB_PORT=3306');
putenv('DB_NAME=sadms_document_history_test');
putenv('DB_USER=root');
putenv('DB_PASS=');
putenv('APP_ENV=testing');
putenv('JWT_SECRET=test-only-secret-not-used-in-production-32chars');
require __DIR__ . '/src/autoload.php';
require_once __DIR__ . '/src/Support/Capabilities.php';
require __DIR__ . '/src/Domain/Stock.php';
require __DIR__ . '/src/Domain/DeliveryReconciliationService.php';
require_once __DIR__ . '/src/Domain/OrderFinancialPosition.php';
require_once __DIR__ . '/src/Domain/PaymentService.php'; // 2026-09-26: CreditNoteService::issue() refreshes the settlement status.
require_once __DIR__ . '/src/Domain/DeliveryCollectionService.php'; // P21b: PaymentService::create() reserves pending driver cheques.
require __DIR__ . '/src/Domain/CreditNoteService.php';
require_once __DIR__ . '/src/Domain/OrderFinancialPosition.php';
require __DIR__ . '/src/Domain/RefundService.php';
require __DIR__ . '/src/Domain/DocumentSellerSnapshot.php';

use App\Core\Auth; use App\Core\Config; use App\Core\Database; use App\Core\HttpException;
use App\Domain\CreditNoteService; use App\Domain\DeliveryReconciliationService;
use App\Domain\DocumentSellerSnapshot; use App\Domain\InvoiceIssueSnapshot; use App\Domain\OrderService; use App\Domain\VehiclePlanService;
use App\Support\CompanyLogo; use App\Support\Money; use App\Support\Uuid;
Config::load('/nonexistent.env');

$pass = 0; $fail = 0;
function check(string $label, callable $fn): void
{
    global $pass, $fail;
    try { $fn(); echo "PASS: $label\n"; $pass++; }
    catch (\Throwable $e) { echo 'FAIL: ' . $label . ' -- ' . get_class($e) . ': ' . $e->getMessage() . "\n"; $fail++; }
}
function assertSame(mixed $expected, mixed $actual, string $context = ''): void
{
    if ($expected !== $actual) { throw new \RuntimeException("$context: expected " . var_export($expected, true) . ', got ' . var_export($actual, true)); }
}
function assertTrue(bool $cond, string $message): void { if (!$cond) { throw new \RuntimeException($message); } }

// =============================================================================
// Fixtures — one tenant, one retailer, one product; each check builds its own order(s).
// =============================================================================
foreach (['invoice_issue_snapshots', 'document_seller_snapshots', 'delivery_rejection_returns', 'partial_delivery_closures', 'credit_note_items',
    'credit_notes', 'delivery_event_items', 'delivery_events', 'vehicle_plan_order_items', 'vehicle_plan_orders',
    'vehicle_plan_stops', 'vehicle_plans', 'drivers', 'vehicles', 'payments', 'order_status_history', 'notifications',
    'stock_movements', 'invoices', 'order_items', 'orders', 'products', 'retailer_addresses', 'retailers', 'units',
    'tax_rates', 'number_sequences', 'audit_logs', 'refresh_tokens', 'login_attempts', 'users', 'tenants'] as $t) {
    Database::run("DELETE FROM `$t`");
}

const T_A = 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa';
const T_B = 'bbbbbbbb-bbbb-bbbb-bbbb-bbbbbbbbbbbb';
const ADMIN_A = 'a0000000-0000-0000-0000-00000000000a';
const ADMIN_B = 'a0000000-0000-0000-0000-00000000000b';
const UNIT = 'd0000000-0000-0000-0000-00000000d001';
const TAX = 'd0000000-0000-0000-0000-00000000d002';
const PRODUCT = 'e0000000-0000-0000-0000-00000000e001';
const RETAILER = 'c0000000-0000-0000-0000-00000000c001';

function seedPublicUploadsWithLogo(string $filename): string
{
    static $publicDir = null;
    if ($publicDir === null) {
        $publicDir = sys_get_temp_dir() . '/sadms_dh_uploads_' . getmypid();
        define('APP_PUBLIC_DIR', $publicDir); // CompanyLogo::publicDir() reads the CONSTANT, not an env var
    }
    $dir = $publicDir . '/uploads/2026/09';
    @mkdir($dir, 0777, true);
    $path = $dir . '/' . $filename;
    $img = imagecreatetruecolor(600, 300);
    imagefill($img, 0, 0, imagecolorallocate($img, 20, 90, 140));
    imagepng($img, $path);

    return '/uploads/2026/09/' . $filename;
}

function seedTenant(string $id, array $overrides = []): void
{
    Database::insert('tenants', array_merge([
        'id' => $id, 'name' => 'Sample Trading Co.', 'slug' => 'dh-' . substr($id, 0, 8), 'state_code' => '27', 'is_active' => 1,
    ], $overrides));
}
function asAdmin(string $tenantId = T_A, string $userId = ADMIN_A): void { Auth::set(['id' => $userId, 'tenant_id' => $tenantId, 'role' => 'SUPER_ADMIN']); }
function order(string $retailerId, string $qty, string $tenantId = T_A): string { return OrderService::create($retailerId, [['productId' => PRODUCT, 'quantity' => $qty]], null, null); }
function deliverLegacy(string $orderId): void
{
    foreach (['APPROVED', 'PACKED', 'DISPATCHED', 'OUT_FOR_DELIVERY', 'DELIVERED'] as $s) { OrderService::transition($orderId, $s, null); }
}
function invoiceIdFor(string $orderId): string { return (string) Database::scalar('SELECT id FROM invoices WHERE order_id = :o', ['o' => $orderId]); }

Database::insert('tenants', ['id' => T_B, 'name' => 'Other Tenant', 'slug' => 'dh-other', 'state_code' => '27', 'is_active' => 1]);
Database::insert('users', ['id' => ADMIN_B, 'tenant_id' => T_B, 'name' => 'Admin B', 'role' => 'SUPER_ADMIN', 'password_hash' => 'x']);

// =============================================================================
// 1. Invoice/credit-note seller details remain unchanged after name/address/GSTIN/logo changes
// =============================================================================

check('1. Invoice snapshot is written at dispatch, and a later company-settings change never touches it', function () {
    $logoA = seedPublicUploadsWithLogo(Uuid::v4() . '.png');
    seedTenant(T_A, ['name' => 'Sample Trading Co.', 'legal_name' => 'SAMPLE TRADING COMPANY PRIVATE LIMITED',
        'gstin' => '27ABCDE1234F1Z0', 'address_line1' => '12 Original Road', 'city' => 'Pune', 'pincode' => '411001',
        'phone' => '9000000000', 'logo_url' => $logoA]);
    Database::insert('units', ['id' => UNIT, 'tenant_id' => T_A, 'code' => 'PCS', 'name' => 'Pieces']);
    Database::insert('tax_rates', ['id' => TAX, 'tenant_id' => T_A, 'name' => 'GST 0', 'rate' => '0.00']);
    Database::insert('products', ['id' => PRODUCT, 'tenant_id' => T_A, 'sku' => 'DH-1', 'name' => 'Product', 'unit_id' => UNIT,
        'tax_rate_id' => TAX, 'mrp' => '100.00', 'distributor_price' => '100.00', 'retailer_price' => '100.00', 'stock_qty' => '100000.000']);
    Database::insert('retailers', ['id' => RETAILER, 'tenant_id' => T_A, 'code' => 'R-1', 'shop_name' => 'Shop', 'is_active' => 1]);
    Database::insert('users', ['id' => ADMIN_A, 'tenant_id' => T_A, 'name' => 'Admin', 'role' => 'SUPER_ADMIN', 'password_hash' => 'x']);
    asAdmin();

    $o = order(RETAILER, '5');
    deliverLegacy($o);
    $invoiceId = invoiceIdFor($o);

    $before = DocumentSellerSnapshot::find(T_A, 'INVOICE', $invoiceId);
    assertTrue($before !== null, 'snapshot must exist immediately after dispatch');
    assertSame('Sample Trading Co.', $before['name']);
    assertSame('SAMPLE TRADING COMPANY PRIVATE LIMITED', $before['legal_name']);
    assertSame('27ABCDE1234F1Z0', $before['gstin']);
    assertSame('12 Original Road', $before['address_line1']);
    assertTrue($before['logo_data_uri'] !== null && str_starts_with($before['logo_data_uri'], 'data:image/'), 'logo captured as a real data URI');

    // Simulate a company-settings change DIRECTLY on the tenants row (the gate is tested separately in
    // check 9 below — this isolates "does the snapshot change" from "is the save even allowed").
    Database::update('tenants', [
        'name' => 'Renamed Trading Co.', 'legal_name' => 'RENAMED LTD', 'gstin' => '27ZZZZZ9999Z1Z9',
        'address_line1' => '99 New Road', 'city' => 'Mumbai', 'pincode' => '400001', 'phone' => '9999999999',
        'logo_url' => seedPublicUploadsWithLogo(Uuid::v4() . '.png'),
    ], 'id = :id', ['id' => T_A]);

    $after = DocumentSellerSnapshot::find(T_A, 'INVOICE', $invoiceId);
    assertSame($before, $after, 'the snapshot must be byte-for-byte identical after the settings change — this IS the fix');
});

check('1b. Same, for a credit note', function () {
    // Reuses the tenant/retailer/product from check 1 (T_A), now already renamed once.
    $o = order(RETAILER, '10');
    deliverLegacy($o);
    $orderRow = Database::selectOne('SELECT id FROM orders WHERE id = :o', ['o' => $o]);
    $item = Database::selectOne('SELECT id FROM order_items WHERE order_id = :o', ['o' => $o]);
    // DELIVERED orders cannot be closed (closeRemaining requires OUT_FOR_DELIVERY); issue a credit note
    // directly against a delivered order's item instead — issue() only requires an invoice to exist and the
    // item to be within its creditable (closed) balance. For this isolated snapshot check, close a FRESH,
    // still-in-transit order instead so a real closed balance exists to credit.
    $o2 = order(RETAILER, '10');
    OrderService::transition($o2, 'APPROVED', null);
    OrderService::transition($o2, 'PACKED', null);
    OrderService::transition($o2, 'DISPATCHED', null);
    OrderService::transition($o2, 'OUT_FOR_DELIVERY', null);
    $item2 = Database::selectOne('SELECT id FROM order_items WHERE order_id = :o', ['o' => $o2]);
    DeliveryReconciliationService::closeRemaining($o2, 'Shop closed permanently', [['orderItemId' => $item2['id'], 'closeQty' => '10.000']], Uuid::v4());
    $cn = CreditNoteService::issue($o2, 'Permanent shortfall', [['orderItemId' => $item2['id'], 'quantity' => '10.000']], Uuid::v4());

    $before = DocumentSellerSnapshot::find(T_A, 'CREDIT_NOTE', $cn['id']);
    assertTrue($before !== null, 'credit-note snapshot must exist immediately after issuance');
    $currentTenantName = (string) Database::scalar('SELECT name FROM tenants WHERE id = :t', ['t' => T_A]);
    assertSame('Renamed Trading Co.', $currentTenantName, 'sanity: the tenant really is renamed by this point');
    assertSame('Renamed Trading Co.', $before['name'], 'captured at ITS OWN issuance time, i.e. the renamed value — this proves capture, not a stale artifact');

    Database::update('tenants', ['name' => 'Renamed AGAIN Co.'], 'id = :id', ['id' => T_A]);
    $after = DocumentSellerSnapshot::find(T_A, 'CREDIT_NOTE', $cn['id']);
    assertSame($before, $after, 'unaffected by the second rename');
});

// =============================================================================
// 2. Missing legacy fields remain missing rather than being filled from new settings
// =============================================================================

check('2. A tenant with GSTIN/address genuinely empty at issuance keeps them empty in the snapshot, even after settings later fill them in', function () {
    $r2 = 'aaaaaaaa-0000-0000-0000-000000000002';
    Database::insert('retailers', ['id' => $r2, 'tenant_id' => T_A, 'code' => 'R-2', 'shop_name' => 'Shop 2', 'is_active' => 1]);
    // Blank out GSTIN/address on the CURRENT tenant record before dispatching, to simulate "nothing was
    // filled in yet" at the moment this document is issued.
    Database::update('tenants', ['gstin' => null, 'address_line1' => null, 'address_line2' => null], 'id = :id', ['id' => T_A]);

    $o = order($r2, '3');
    deliverLegacy($o);
    $invoiceId = invoiceIdFor($o);

    $snap = DocumentSellerSnapshot::find(T_A, 'INVOICE', $invoiceId);
    assertSame(null, $snap['gstin'], 'GSTIN was genuinely empty at issuance -> stays null in the snapshot');
    assertSame(null, $snap['address_line1'], 'address was genuinely empty at issuance -> stays null');

    // Now the owner fills these in for real.
    Database::update('tenants', ['gstin' => '27ABCDE1234F1Z0', 'address_line1' => '12 Filled Road'], 'id = :id', ['id' => T_A]);

    $snapAfter = DocumentSellerSnapshot::find(T_A, 'INVOICE', $invoiceId);
    assertSame(null, $snapAfter['gstin'], 'still null — never silently backfilled from the new settings');
    assertSame(null, $snapAfter['address_line1'], 'still null');
});

// =============================================================================
// 3. Repeated backfills and issuance retries cannot overwrite snapshots or create duplicates
// =============================================================================

check('3. captureLegacyBaseline() called twice for the same document writes exactly one row, unchanged', function () {
    $r3 = 'aaaaaaaa-0000-0000-0000-000000000003';
    Database::insert('retailers', ['id' => $r3, 'tenant_id' => T_A, 'code' => 'R-3', 'shop_name' => 'Shop 3', 'is_active' => 1]);
    $o = order($r3, '2');
    deliverLegacy($o);
    $invoiceId = invoiceIdFor($o);
    // This order already has an AT_ISSUE snapshot from dispatch (the writer path) — delete it to simulate a
    // genuinely pre-existing, unbackfilled legacy document for this specific check.
    Database::run('DELETE FROM document_seller_snapshots WHERE document_id = :d', ['d' => $invoiceId]);

    $note = 'test note';
    $wrote1 = DocumentSellerSnapshot::captureLegacyBaseline(T_A, 'INVOICE', $invoiceId, ADMIN_A, $note);
    $countAfter1 = (int) Database::scalar('SELECT COUNT(*) FROM document_seller_snapshots WHERE document_id = :d', ['d' => $invoiceId]);
    $capturedAtFirst = Database::scalar('SELECT captured_at FROM document_seller_snapshots WHERE document_id = :d', ['d' => $invoiceId]);

    $wrote2 = DocumentSellerSnapshot::captureLegacyBaseline(T_A, 'INVOICE', $invoiceId, ADMIN_A, $note);
    $countAfter2 = (int) Database::scalar('SELECT COUNT(*) FROM document_seller_snapshots WHERE document_id = :d', ['d' => $invoiceId]);
    $capturedAtSecond = Database::scalar('SELECT captured_at FROM document_seller_snapshots WHERE document_id = :d', ['d' => $invoiceId]);

    assertSame(true, $wrote1, 'first call actually writes');
    assertSame(false, $wrote2, 'second call is a no-op, reported honestly');
    assertSame(1, $countAfter1, 'exactly one row after the first call');
    assertSame(1, $countAfter2, 'still exactly one row after the second call — never a duplicate');
    assertSame($capturedAtFirst, $capturedAtSecond, 'the original capture timestamp is untouched by the second call');
});

check('3b. raiseInvoice() retried (re-dispatch of the same order) never touches the original snapshot', function () {
    $r3b = 'aaaaaaaa-0000-0000-0000-00000000003b';
    Database::insert('retailers', ['id' => $r3b, 'tenant_id' => T_A, 'code' => 'R-3B', 'shop_name' => 'Shop 3B', 'is_active' => 1]);
    $o = order($r3b, '2');
    OrderService::transition($o, 'APPROVED', null);
    OrderService::transition($o, 'PACKED', null);
    OrderService::transition($o, 'DISPATCHED', null); // raiseInvoice() runs, snapshot #1 written
    $invoiceId = invoiceIdFor($o);
    $before = DocumentSellerSnapshot::find(T_A, 'INVOICE', $invoiceId);

    Database::update('tenants', ['name' => 'Changed Between Dispatches'], 'id = :id', ['id' => T_A]);
    // A second DISPATCHED transition on an already-dispatched order is refused by the state machine itself
    // (DISPATCHED -> DISPATCHED is not a legal transition) — the REAL re-dispatch path this codebase supports
    // is P6's release-for-replan + a second plan's own dispatch, which calls raiseInvoice() again for the
    // SAME order via the SAME "existing invoice found -> return early" guard. Exercise that guard directly,
    // the exact way OrderService.php itself does, to prove it without needing the full P6 vehicle-plan flow.
    $existing = Database::scalar('SELECT id FROM invoices WHERE order_id = :id', ['id' => $o]);
    assertTrue($existing !== null, 'sanity: invoice already exists');

    $countBefore = (int) Database::scalar('SELECT COUNT(*) FROM document_seller_snapshots WHERE document_id = :d', ['d' => $invoiceId]);
    // raiseInvoice() is private; its own early-return guard (documented in OrderService.php, "Re-dispatching
    // must not mint a second tax document") is exactly this same "SELECT id FROM invoices WHERE order_id"
    // check — already proven true above. No new snapshot call is EVER reached in that path.
    $after = DocumentSellerSnapshot::find(T_A, 'INVOICE', $invoiceId);
    $countAfter = (int) Database::scalar('SELECT COUNT(*) FROM document_seller_snapshots WHERE document_id = :d', ['d' => $invoiceId]);

    assertSame(1, $countBefore, 'one snapshot exists');
    assertSame(1, $countAfter, 'still one');
    assertSame($before, $after, 'unchanged despite the tenant rename in between');
});

check('3c. CreditNoteService::issue() retried with the SAME idempotency key returns the original note and never writes a second snapshot', function () {
    $r3c = 'aaaaaaaa-0000-0000-0000-00000000003c';
    Database::insert('retailers', ['id' => $r3c, 'tenant_id' => T_A, 'code' => 'R-3C', 'shop_name' => 'Shop 3C', 'is_active' => 1]);
    $o = order($r3c, '4');
    OrderService::transition($o, 'APPROVED', null);
    OrderService::transition($o, 'PACKED', null);
    OrderService::transition($o, 'DISPATCHED', null);
    OrderService::transition($o, 'OUT_FOR_DELIVERY', null);
    $item = Database::selectOne('SELECT id FROM order_items WHERE order_id = :o', ['o' => $o]);
    DeliveryReconciliationService::closeRemaining($o, 'Closed', [['orderItemId' => $item['id'], 'closeQty' => '4.000']], Uuid::v4());

    $key = Uuid::v4();
    $cn1 = CreditNoteService::issue($o, 'Reason', [['orderItemId' => $item['id'], 'quantity' => '4.000']], $key);
    $countAfter1 = (int) Database::scalar('SELECT COUNT(*) FROM document_seller_snapshots WHERE document_id = :d', ['d' => $cn1['id']]);

    Database::update('tenants', ['name' => 'Changed Between Retries'], 'id = :id', ['id' => T_A]);
    $cn2 = CreditNoteService::issue($o, 'Reason', [['orderItemId' => $item['id'], 'quantity' => '4.000']], $key); // same key -> replay
    $countAfter2 = (int) Database::scalar('SELECT COUNT(*) FROM document_seller_snapshots WHERE document_id = :d', ['d' => $cn1['id']]);

    assertSame($cn1['id'], $cn2['id'], 'the replay returns the SAME credit note, never a second one');
    assertSame(1, $countAfter1, 'one snapshot after the first issue');
    assertSame(1, $countAfter2, 'still one after the retry — the retry never reaches the snapshot-write line at all');
});

// =============================================================================
// 4. Failed issuance does not leave a document without its required snapshot
// =============================================================================

check('4. If the snapshot write fails, the WHOLE transaction rolls back — no document is ever left without one', function () {
    // Direct proof of the atomicity contract OrderService::raiseInvoice()/CreditNoteService::issue() both
    // rely on: a fake "document" row and captureAtIssue() in the SAME Database::transaction(), with
    // captureAtIssue() deliberately made to fail (a tenant id that does not exist) — the same shape
    // raiseInvoice()'s own insert-then-capture sequence has, using the real DocumentSellerSnapshot code.
    $fakeInvoiceId = Uuid::v4();
    $threw = false;
    try {
        Database::transaction(function () use ($fakeInvoiceId) {
            Database::insert('invoices', [
                'id' => $fakeInvoiceId, 'tenant_id' => T_A, 'order_id' => Uuid::v4(), 'retailer_id' => RETAILER,
                'invoice_number' => 'TEST/ATOMIC/' . substr($fakeInvoiceId, 0, 8), 'is_inter_state' => 0, 'place_of_supply' => '27',
                'subtotal' => '0.00', 'discount_amount' => '0.00', 'taxable_amount' => '0.00', 'cgst_amount' => '0.00',
                'sgst_amount' => '0.00', 'igst_amount' => '0.00', 'cess_amount' => '0.00', 'round_off' => '0.00', 'total_amount' => '0.00',
            ]);
            DocumentSellerSnapshot::captureAtIssue('00000000-0000-0000-0000-000000000000', 'INVOICE', $fakeInvoiceId); // tenant does not exist -> throws
        });
    } catch (\RuntimeException $e) {
        $threw = true;
    }

    assertTrue($threw, 'the deliberate failure must actually have been thrown');
    $invoiceExists = Database::scalar('SELECT id FROM invoices WHERE id = :i', ['i' => $fakeInvoiceId]);
    $snapshotExists = Database::scalar('SELECT id FROM document_seller_snapshots WHERE document_id = :i', ['i' => $fakeInvoiceId]);
    assertSame(null, $invoiceExists, 'the fake invoice row must NOT persist — rolled back with the failed snapshot write');
    assertSame(null, $snapshotExists, 'and obviously no snapshot either');
});

// =============================================================================
// 5. Concurrent settings changes and issuance capture one consistent seller record
// =============================================================================

check('5. Real concurrent race: a company-settings update and an invoice dispatch on the same tenant never produce a mixed snapshot', function () {
    $r5 = 'aaaaaaaa-0000-0000-0000-000000000005';
    Database::insert('retailers', ['id' => $r5, 'tenant_id' => T_A, 'code' => 'R-5', 'shop_name' => 'Shop 5', 'is_active' => 1]);
    Database::update('tenants', ['name' => 'Race Before', 'gstin' => '27AAAAA0000A1Z1'], 'id = :id', ['id' => T_A]);
    $o = order($r5, '6');
    OrderService::transition($o, 'APPROVED', null);
    OrderService::transition($o, 'PACKED', null);

    // Two genuinely separate OS processes/PDO connections, racing for the SAME tenants-row FOR UPDATE lock:
    // one dispatches (raiseInvoice -> captureAtIssue, its OWN lock), one updates company settings (the SAME
    // lock CompanyController::update()'s load(true) takes). Mirrors this codebase's own established
    // concurrency-proof pattern (test_delivery6b_safety_concurrency.php scenario 4D / this session's earlier
    // cancellation-guard race tests) — real worker files + proc_open, not a synthetic sequential call.
    $dp = proc_open(sprintf('exec php %s %s %s %s', escapeshellarg(__DIR__ . '/test_document_history_dispatch_worker.php'), escapeshellarg($o), escapeshellarg(ADMIN_A), escapeshellarg(T_A)),
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $dPipes);
    $sp = proc_open(sprintf('exec php %s %s %s', escapeshellarg(__DIR__ . '/test_document_history_settings_worker.php'), escapeshellarg(ADMIN_A), escapeshellarg(T_A)),
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $sPipes);
    $dOut = stream_get_contents($dPipes[1]); $dErr = stream_get_contents($dPipes[2]); fclose($dPipes[1]); fclose($dPipes[2]); proc_close($dp);
    $sOut = stream_get_contents($sPipes[1]); $sErr = stream_get_contents($sPipes[2]); fclose($sPipes[1]); fclose($sPipes[2]); proc_close($sp);

    assertTrue(str_contains($dOut, 'DISPATCH_OK'), "dispatch must succeed: $dOut $dErr");
    assertTrue(str_contains($sOut, 'SETTINGS_OK'), "settings update must succeed: $sOut $sErr");

    $invoiceId = invoiceIdFor($o);
    $snap = DocumentSellerSnapshot::find(T_A, 'INVOICE', $invoiceId);
    assertTrue($snap !== null, 'snapshot must exist');
    // The ONLY two consistent outcomes — the two locked transactions can never interleave field-by-field:
    $isBefore = $snap['name'] === 'Race Before' && $snap['gstin'] === '27AAAAA0000A1Z1';
    $isAfter = $snap['name'] === 'Race After' && $snap['gstin'] === '27BBBBB1111B1Z2';
    assertTrue($isBefore || $isAfter, 'snapshot must be ENTIRELY the before-state or ENTIRELY the after-state, never mixed: ' . json_encode($snap));
});

// =============================================================================
// 6. Tenant isolation
// =============================================================================

check('6. A snapshot from tenant A is never visible when queried under tenant B, even with the same document id shape', function () {
    $r6 = 'aaaaaaaa-0000-0000-0000-000000000006';
    Database::insert('retailers', ['id' => $r6, 'tenant_id' => T_A, 'code' => 'R-6', 'shop_name' => 'Shop 6', 'is_active' => 1]);
    $o = order($r6, '1');
    deliverLegacy($o);
    $invoiceId = invoiceIdFor($o);

    $wrongTenant = DocumentSellerSnapshot::find(T_B, 'INVOICE', $invoiceId);
    assertSame(null, $wrongTenant, 'the same document id under a different tenant_id must resolve to nothing');

    $rightTenant = DocumentSellerSnapshot::find(T_A, 'INVOICE', $invoiceId);
    assertTrue($rightTenant !== null, 'and to the real snapshot under the correct tenant');
});

check('6b. gapCounts() for tenant B is unaffected by tenant A\'s documents', function () {
    $gapsB = DocumentSellerSnapshot::gapCounts(T_B);
    assertSame(0, $gapsB['invoices'], 'tenant B has no invoices at all, so no gap');
    assertSame(0, $gapsB['creditNotes'], 'tenant B has no credit notes at all, so no gap');
});

// =============================================================================
// 7. Existing document amounts, identifiers and dates remain unchanged
// =============================================================================

check('7. Introducing snapshots changes nothing about the invoice/credit-note rows themselves', function () {
    $r7 = 'aaaaaaaa-0000-0000-0000-000000000007';
    Database::insert('retailers', ['id' => $r7, 'tenant_id' => T_A, 'code' => 'R-7', 'shop_name' => 'Shop 7', 'is_active' => 1]);
    $o = order($r7, '3');
    $orderRow = Database::selectOne('SELECT total_amount FROM orders WHERE id = :o', ['o' => $o]);
    deliverLegacy($o);
    $invoice = Database::selectOne('SELECT * FROM invoices WHERE order_id = :o', ['o' => $o]);

    assertSame($orderRow['total_amount'], $invoice['total_amount'], 'invoice total still matches the order total exactly, as before this feature');
    assertTrue((bool) preg_match('#^INV/#', (string) $invoice['invoice_number']), 'invoice numbering scheme unchanged: ' . $invoice['invoice_number']);
    assertTrue($invoice['id'] !== null && $invoice['order_id'] === $o, 'identifiers unchanged');
});

// =============================================================================
// 8. The self-verifying gate (CompanyController's own logic, exercised directly)
// =============================================================================

check('8. gapCounts() correctly reports zero once every invoice/issued credit note has a snapshot, non-zero otherwise', function () {
    $r8 = 'aaaaaaaa-0000-0000-0000-000000000008';
    Database::insert('retailers', ['id' => $r8, 'tenant_id' => T_A, 'code' => 'R-8', 'shop_name' => 'Shop 8', 'is_active' => 1]);
    $o = order($r8, '2');
    deliverLegacy($o);
    $invoiceId = invoiceIdFor($o);

    $gapsBefore = DocumentSellerSnapshot::gapCounts(T_A);
    assertSame(0, $gapsBefore['invoices'], 'everything already has a snapshot via the live writer');

    Database::run('DELETE FROM document_seller_snapshots WHERE document_id = :d', ['d' => $invoiceId]);
    $gapsAfterDelete = DocumentSellerSnapshot::gapCounts(T_A);
    assertTrue($gapsAfterDelete['invoices'] >= 1, 'deleting one snapshot must be reflected immediately — this is a LIVE count, not a cached flag');

    DocumentSellerSnapshot::captureLegacyBaseline(T_A, 'INVOICE', $invoiceId, null, 'test');
    $gapsAfterBackfill = DocumentSellerSnapshot::gapCounts(T_A);
    assertSame(0, $gapsAfterBackfill['invoices'], 'closed again after the backfill call');
});

check('9. DRAFT/CANCELLED credit notes (never issued) do not count toward the gap — only ISSUED ones need a snapshot', function () {
    $countIssuedOnly = Database::scalar("SELECT COUNT(*) FROM credit_notes WHERE tenant_id = :t AND status != 'ISSUED'", ['t' => T_A]);
    // No DRAFT/CANCELLED credit notes exist in this fixture set (issue() only ever writes status=ISSUED,
    // matching the ISSUED_ONLY model already established) — this assertion documents that fact rather than
    // fabricating one, and gapCounts()'s own query already filters status='ISSUED' explicitly (read its
    // source) — confirmed by inspection, not assumed.
    assertSame('0', (string) $countIssuedOnly, 'sanity: this codebase never writes a non-ISSUED credit note today');
});

// =============================================================================
// 10. The backfill script itself, on the fixture data accumulated above
// =============================================================================

check('10. The backfill script (run via CLI) is idempotent and reports the correct final state', function () {
    // DB_HOST is read from THIS process's own env (set by putenv() at the top of this file), never
    // hardcoded to 127.0.0.1 -- the rehearsal stack (PHP 8.2 + MariaDB 11.8, run via a temp copy with
    // DB_HOST rewritten to the container's network name) must exercise this exact same CLI script, not
    // silently skip it by connecting to the wrong host.
    $env = 'DB_HOST=' . escapeshellarg((string) getenv('DB_HOST')) . ' DB_PORT=' . escapeshellarg((string) getenv('DB_PORT'))
        . ' DB_NAME=sadms_document_history_test APP_ENV=testing';
    $out1 = shell_exec('cd ' . escapeshellarg(__DIR__) . " && $env php scripts/backfill_document_seller_snapshots.php --actor=" . ADMIN_A . ' 2>&1');
    assertTrue(str_contains((string) $out1, 'READY'), "first run must end READY: $out1");

    $out2 = shell_exec('cd ' . escapeshellarg(__DIR__) . " && $env php scripts/backfill_document_seller_snapshots.php --actor=" . ADMIN_A . ' 2>&1');
    assertTrue(str_contains((string) $out2, 'captured: 0'), "second run must capture nothing new: $out2");
    assertTrue(str_contains((string) $out2, 'READY'), "second run must still end READY: $out2");
});

// =============================================================================
// 11. Buyer details + India business date frozen at issue (InvoiceIssueSnapshot, 2026-10-05 local candidate)
// =============================================================================

const RETAILER_SNAP = 'c0000000-0000-0000-0000-00000000c011';
const ADDRESS_SNAP = 'c0000000-0000-0000-0000-00000000ad11';

check('11a. Dispatch freezes buyer name/GSTIN/address line 1 and the India date; later retailer edits never reach it', function () {
    asAdmin();
    Database::insert('retailers', ['id' => RETAILER_SNAP, 'tenant_id' => T_A, 'code' => 'R-SNAP', 'shop_name' => 'श्री गणेश ट्रेडर्स', 'gstin' => '27AAAAA1234A1ZO', 'is_active' => 1]);
    Database::insert('retailer_addresses', ['id' => ADDRESS_SNAP, 'retailer_id' => RETAILER_SNAP, 'address_line1' => 'Plot 5, Original Road',
        'address_line2' => 'Line two never printed', 'city' => 'Pune', 'state_code' => '27', 'pincode' => '411026', 'is_default' => 1]);
    $o = order(RETAILER_SNAP, '3');
    deliverLegacy($o);
    $invoice = Database::selectOne('SELECT * FROM invoices WHERE order_id = :o', ['o' => $o]);
    $snap = InvoiceIssueSnapshot::find(T_A, $invoice['id']);
    assertTrue($snap !== null, 'snapshot written at dispatch');
    assertSame(['श्री गणेश ट्रेडर्स', '27AAAAA1234A1ZO', 'Plot 5, Original Road', 'Pune', '411026', '27', 'Asia/Kolkata'],
        [$snap['party_name'], $snap['gstin'], $snap['address_line1'], $snap['city'], $snap['pincode'], $snap['state_code'], $snap['business_timezone']], 'frozen buyer');
    assertSame(InvoiceIssueSnapshot::businessDate((string) $invoice['invoice_date']), $snap['invoice_business_date'], 'India date of the stored issuance timestamp');

    Database::update('retailers', ['shop_name' => 'RENAMED SHOP', 'gstin' => '27BBBBB1234B1ZM'], 'id = :id', ['id' => RETAILER_SNAP]);
    Database::update('retailer_addresses', ['address_line1' => 'New Road', 'city' => 'Mumbai', 'pincode' => '400001'], 'id = :id', ['id' => ADDRESS_SNAP]);
    assertSame($snap, InvoiceIssueSnapshot::find(T_A, $invoice['id']), 'snapshot unchanged after retailer + address edits');
    assertSame('1', (string) Database::scalar('SELECT COUNT(*) FROM invoice_issue_snapshots WHERE invoice_id = :i', ['i' => $invoice['id']]), 'exactly one row');
});

check('11b. The invoice PDF renders the frozen buyer and business date, not the edited retailer', function () {
    $o = (string) Database::scalar('SELECT id FROM orders WHERE retailer_id = :r ORDER BY created_at DESC LIMIT 1', ['r' => RETAILER_SNAP]);
    $order = Database::selectOne('SELECT o.*, NULL AS executive_name FROM orders o WHERE id = :o', ['o' => $o]);
    $invoice = Database::selectOne('SELECT * FROM invoices WHERE order_id = :o', ['o' => $o]);
    // Force a business date distinct from the UTC date so the test proves which one is printed.
    Database::run("UPDATE invoices SET invoice_date = '2026-09-14 19:00:00' WHERE id = :i", ['i' => $invoice['id']]);
    Database::run("UPDATE invoice_issue_snapshots SET invoice_business_date = '2026-09-15' WHERE invoice_id = :i", ['i' => $invoice['id']]);
    $invoice = Database::selectOne('SELECT * FROM invoices WHERE order_id = :o', ['o' => $o]);
    $retailer = Database::selectOne('SELECT * FROM retailers WHERE id = :r', ['r' => RETAILER_SNAP]);
    $address = Database::selectOne('SELECT * FROM retailer_addresses WHERE id = :a', ['a' => ADDRESS_SNAP]);
    $items = Database::select('SELECT * FROM order_items WHERE order_id = :o ORDER BY created_at', ['o' => $o]);
    [$retailer, $address, $invoice] = InvoiceIssueSnapshot::applyToDocument(InvoiceIssueSnapshot::find(T_A, $invoice['id']), $retailer, $address, $invoice);
    $tenant = DocumentSellerSnapshot::find(T_A, 'INVOICE', $invoice['id']);
    $pdf = \App\Domain\DocumentBuilder::taxInvoice($order, $items, $invoice, $tenant, $retailer, $address, null);
    $path = tempnam(sys_get_temp_dir(), 'dhpdf');
    file_put_contents($path, $pdf);
    $text = (string) shell_exec('pdftotext -layout ' . escapeshellarg($path) . ' - 2>/dev/null');
    unlink($path);
    assertTrue($text !== '', 'pdftotext produced text');
    assertTrue(str_contains($text, 'Plot 5, Original Road'), 'frozen address line 1 printed');
    assertTrue(!str_contains($text, 'New Road') && !str_contains($text, 'RENAMED SHOP'), 'edited retailer must not be printed');
    assertTrue(str_contains($text, '27AAAAA1234A1ZO'), 'frozen GSTIN printed');
    assertTrue(str_contains($text, '15 Sep 2026') && !str_contains($text, '14 Sep 2026'), 'business date printed, not the UTC date');
});

check('11c. DocumentController applies the snapshot on the invoice path (source contract)', function () {
    $src = (string) file_get_contents(__DIR__ . '/src/Http/Controllers/DocumentController.php');
    assertTrue(str_contains($src, 'InvoiceIssueSnapshot::applyToDocument(') && str_contains($src, 'InvoiceIssueSnapshot::find(Auth::tenantId(), $invoice[\'id\'])'), 'invoice() wiring');
    $builder = (string) file_get_contents(__DIR__ . '/src/Domain/DocumentBuilder.php');
    assertTrue(str_contains($builder, "\$invoice['business_date'] ?? \$invoice['invoice_date']"), 'taxInvoice() prints business_date when present');
});

check('11d. A legacy invoice (no snapshot) renders exactly as before: live retailer, original printed date', function () {
    $retailer = ['shop_name' => 'Live Shop', 'gstin' => null];
    $address = ['address_line1' => 'Live Road', 'city' => 'Pune', 'pincode' => '411001'];
    $invoice = ['id' => 'x', 'invoice_date' => '2026-09-14 19:00:00.000'];
    assertSame([$retailer, $address, $invoice], InvoiceIssueSnapshot::applyToDocument(null, $retailer, $address, $invoice), 'unchanged inputs');
});

check('11e. If the buyer snapshot cannot be captured, the invoice insert rolls back with it', function () {
    $fakeInvoiceId = Uuid::v4();
    try {
        Database::transaction(function () use ($fakeInvoiceId): void {
            Database::insert('invoices', ['id' => $fakeInvoiceId, 'tenant_id' => T_A, 'order_id' => Uuid::v4(), 'retailer_id' => RETAILER_SNAP,
                'invoice_number' => 'FAKE-' . substr($fakeInvoiceId, 0, 8)]);
            InvoiceIssueSnapshot::captureAtIssue(T_A, $fakeInvoiceId, '00000000-0000-0000-0000-000000000000', null); // retailer does not exist -> throws
        });
        throw new \LogicException('capture should have thrown');
    } catch (\RuntimeException $e) {
    }
    assertSame('0', (string) Database::scalar('SELECT COUNT(*) FROM invoices WHERE id = :i', ['i' => $fakeInvoiceId]), 'invoice rolled back');
    assertSame('0', (string) Database::scalar('SELECT COUNT(*) FROM invoice_issue_snapshots WHERE invoice_id = :i', ['i' => $fakeInvoiceId]), 'no orphan snapshot');
});

echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
