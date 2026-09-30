<?php declare(strict_types=1);

/**
 * Document history (Option B) — PDF rendering evidence, 2026-09-22, owner-authorized.
 *
 * Dev tool (never run in production). Drives the REAL, unmodified end-to-end path —
 * OrderService::transition() -> raiseInvoice() -> DocumentSellerSnapshot::captureAtIssue(),
 * CreditNoteService::issue() -> captureAtIssue(), CompanyController-shaped settings updates,
 * DocumentController::invoice()/creditNote() -> DocumentSellerSnapshot::find() ->
 * DocumentBuilder::taxInvoice()/creditNote() — over REAL HTTP (php -S), exactly the way a
 * browser download does, because DocumentController::stream() calls exit() after writing the
 * PDF body and cannot be driven any other way (same reasoning test_document_credit_note.php's
 * own router half already documents).
 *
 * Produces THREE scenarios, each an invoice + a credit note:
 *   01_before_settings_change  — synthetic company A, captured AT_ISSUE.
 *   02_after_settings_change   — SAME documents, re-rendered after company settings changed to
 *                                 synthetic company B (name/address/GSTIN/logo all different).
 *                                 Must be seller-identical to (01) — proves the freeze.
 *   03_legacy_reconstructed    — a document backfilled via captureLegacyBaseline() with a
 *                                 deliberately MISSING gstin/address, rendered AFTER the same
 *                                 settings change. Missing fields must stay missing (never
 *                                 filled from the new live settings) and the footer must carry
 *                                 the "preserved on <date>" disclosure.
 *
 * Needs mPDF (vendor/mpdf_staging, as on production). Run inside the PHP 8.2 rehearsal image,
 * against a full production-structure database with M1-M6 applied (see test_document_history.php's
 * own docblock for the exact build steps) — set DB_NAME below to that database.
 *
 * Run: php scripts/render_document_history_samples.php <outputDir>
 */

putenv('DB_HOST=' . (getenv('DB_HOST') ?: '127.0.0.1'));
putenv('DB_PORT=' . (getenv('DB_PORT') ?: '3306'));
putenv('DB_NAME=sadms_document_history_test');
putenv('DB_USER=root');
putenv('DB_PASS=');
putenv('APP_ENV=testing');
putenv('JWT_SECRET=test-only-secret-not-used-in-production-32chars');

require __DIR__ . '/../src/autoload.php';
require_once __DIR__ . '/../src/Support/Capabilities.php';
require __DIR__ . '/../src/Domain/Stock.php';
require __DIR__ . '/../src/Domain/DeliveryReconciliationService.php';
require __DIR__ . '/../src/Domain/CreditNoteService.php';
require __DIR__ . '/../src/Domain/DocumentSellerSnapshot.php';

use App\Core\Auth;
use App\Core\Config;
use App\Core\Database;
use App\Domain\CreditNoteService;
use App\Domain\DeliveryReconciliationService;
use App\Domain\DocumentSellerSnapshot;
use App\Domain\OrderService;
use App\Support\Uuid;

Config::load('/nonexistent.env');

$out = $argv[1] ?? '/tmp/pdf_samples_document_history';
@mkdir($out, 0777, true);

// ---- synthetic public dir with two DIFFERENT generated logos (uploader-shaped paths) ----
$public = sys_get_temp_dir() . '/sadms_render_dh_public_' . getmypid();
$dir = $public . '/uploads/2026/09';
mkdir($dir, 0777, true);
function synthLogo(string $dir, string $label, array $rgb): string
{
    $name = Uuid::v4() . '.png';
    $img = imagecreatetruecolor(600, 300);
    imagealphablending($img, false); imagesavealpha($img, true);
    imagefill($img, 0, 0, imagecolorallocatealpha($img, 0, 0, 0, 127));
    imagefilledellipse($img, 150, 150, 260, 260, imagecolorallocate($img, ...$rgb));
    imagestring($img, 5, 260, 140, $label, imagecolorallocate($img, 255, 255, 255));
    imagepng($img, "$dir/$name");
    return '/uploads/2026/09/' . $name;
}
$logoA = synthLogo($dir, 'COMPANY A (SYNTHETIC)', [30, 95, 142]);
$logoB = synthLogo($dir, 'COMPANY B (SYNTHETIC)', [180, 40, 40]);
define('APP_PUBLIC_DIR', $public);

function gstinFor(string $base): string
{
    $alnum = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ';
    $sum = 0;
    for ($i = 0; $i < 14; $i++) {
        $p = strpos($alnum, $base[$i]) * (($i % 2 === 0) ? 1 : 2);
        $sum += intdiv($p, 36) + ($p % 36);
    }
    return $base . $alnum[(36 - ($sum % 36)) % 36];
}

// =============================================================================
// Fixtures
// =============================================================================
foreach (['document_seller_snapshots', 'credit_note_items', 'credit_notes', 'delivery_event_items', 'delivery_events',
    'payments', 'order_status_history', 'notifications', 'stock_movements', 'invoices', 'order_items', 'orders', 'products',
    'retailer_addresses', 'retailers', 'units', 'tax_rates', 'number_sequences', 'audit_logs', 'refresh_tokens',
    'login_attempts', 'users', 'tenants'] as $t) {
    Database::run("DELETE FROM `$t`");
}

const T = 'a0000000-0000-0000-0000-00000000dh01';
const ADMIN = 'a0000000-0000-0000-0000-00000000dh02';
const UNIT = 'a0000000-0000-0000-0000-00000000dh03';
const TAX = 'a0000000-0000-0000-0000-00000000dh04';
const PRODUCT = 'a0000000-0000-0000-0000-00000000dh05';
const RETAILER = 'a0000000-0000-0000-0000-00000000dh06';

$companyA = [
    'name' => 'Sample Trading Co.', 'legal_name' => 'SAMPLE TRADING COMPANY PRIVATE LIMITED',
    'gstin' => gstinFor('27ABCDE1234F1Z'), 'pan' => 'ABCDE1234F', 'state_code' => '27',
    'address_line1' => '12 Synthetic Market Road, Sample Nagar', 'city' => 'Pune', 'pincode' => '411001',
    'phone' => '+91 90000 00000', 'logo_url' => $logoA,
];
$companyB = [
    'name' => 'Renamed Traders LLP', 'legal_name' => 'RENAMED TRADERS LLP',
    'gstin' => gstinFor('29ZYXWV9876E1Z'), 'pan' => 'ZYXWV9876E', 'state_code' => '29',
    'address_line1' => '99 New Address Lane, Different City', 'city' => 'Bengaluru', 'pincode' => '560001',
    'phone' => '+91 80000 00000', 'logo_url' => $logoB,
];

Database::insert('tenants', array_merge(['id' => T, 'slug' => 'dh-render', 'is_active' => 1], $companyA));
Database::insert('users', ['id' => ADMIN, 'tenant_id' => T, 'name' => 'Admin', 'role' => 'SUPER_ADMIN', 'password_hash' => 'x']);
Auth::set(['id' => ADMIN, 'tenant_id' => T, 'role' => 'SUPER_ADMIN']);
Database::insert('units', ['id' => UNIT, 'tenant_id' => T, 'code' => 'PCS', 'name' => 'Pieces']);
Database::insert('tax_rates', ['id' => TAX, 'tenant_id' => T, 'name' => 'GST 5', 'rate' => '5.00']);
Database::insert('products', ['id' => PRODUCT, 'tenant_id' => T, 'sku' => 'ATTA-10', 'name' => 'आटा (Atta) 10 kg',
    'unit_id' => UNIT, 'tax_rate_id' => TAX, 'mrp' => '450.00', 'distributor_price' => '450.00', 'retailer_price' => '450.00', 'stock_qty' => '100000.000']);
Database::insert('retailers', ['id' => RETAILER, 'tenant_id' => T, 'code' => 'R-1', 'shop_name' => 'Ramesh General Store', 'is_active' => 1]);

/**
 * Real path to a creditable order, matching test_document_history.php's own established fixture pattern
 * exactly: DISPATCHED (raises the invoice) -> OUT_FOR_DELIVERY -> closeRemaining() (a real closed balance)
 * -> CreditNoteService::issue() against that closed quantity.
 */
function placeDispatchAndClose(string $retailerId, string $productId, string $qty, string $closeQty): array
{
    $orderId = OrderService::create($retailerId, [['productId' => $productId, 'quantity' => $qty]], null, null);
    foreach (['APPROVED', 'PACKED', 'DISPATCHED', 'OUT_FOR_DELIVERY'] as $status) {
        OrderService::transition($orderId, $status, null);
    }
    $item = Database::selectOne('SELECT id FROM order_items WHERE order_id = :o', ['o' => $orderId]);
    DeliveryReconciliationService::closeRemaining($orderId, 'Shop closed permanently', [['orderItemId' => $item['id'], 'closeQty' => $closeQty]], Uuid::v4());

    return ['orderId' => $orderId, 'itemId' => $item['id']];
}

// ---- Scenario 1/2: a real order, invoice + credit note, snapshotted AT_ISSUE under Company A ----
$built = placeDispatchAndClose(RETAILER, PRODUCT, '10.000', '2.000');
$orderId = $built['orderId'];
$cn = CreditNoteService::issue($orderId, 'Sample partial return', [['orderItemId' => $built['itemId'], 'quantity' => '2.000']], Uuid::v4());

echo "Fixture built: order=$orderId creditNote={$cn['id']}\n";
echo "Snapshot right after issuance (Company A, AT_ISSUE):\n";
print_r(DocumentSellerSnapshot::find(T, 'INVOICE', Database::scalar('SELECT id FROM invoices WHERE order_id = :o', ['o' => $orderId])));

// ---- Scenario 3: a LEGACY document — simulate one that existed before this feature shipped.
// A second order/invoice/credit-note, backfilled via captureLegacyBaseline() (never captureAtIssue()),
// with gstin/address_line1 deliberately blanked on the tenant row AT BACKFILL TIME so the backfill
// captures them as genuinely missing -- exactly what a real pre-migration tenant row with incomplete
// data would produce. The tenant's OWN gstin/address are restored immediately after, unrelated to
// scenario 1/2's already-captured snapshot (which is untouched by this).
$legacyBuilt = placeDispatchAndClose(RETAILER, PRODUCT, '5.000', '1.000');
$legacyOrderId = $legacyBuilt['orderId'];
$legacyCn = CreditNoteService::issue($legacyOrderId, 'Sample legacy-path return', [['orderItemId' => $legacyBuilt['itemId'], 'quantity' => '1.000']], Uuid::v4());
$legacyInvoiceId = Database::scalar('SELECT id FROM invoices WHERE order_id = :o', ['o' => $legacyOrderId]);
// Delete the AT_ISSUE snapshots raiseInvoice()/issue() just wrote, to simulate "issued before this feature existed".
Database::run('DELETE FROM document_seller_snapshots WHERE document_id IN (:i, :c)', ['i' => $legacyInvoiceId, 'c' => $legacyCn['id']]);
Database::update('tenants', ['gstin' => null, 'address_line1' => null], 'id = :id', ['id' => T]);
DocumentSellerSnapshot::captureLegacyBaseline(T, 'INVOICE', $legacyInvoiceId, ADMIN,
    'Seller details were preserved on the capture date shown; their original issuance-time values were not recorded and are not represented here.');
DocumentSellerSnapshot::captureLegacyBaseline(T, 'CREDIT_NOTE', $legacyCn['id'], ADMIN,
    'Seller details were preserved on the capture date shown; their original issuance-time values were not recorded and are not represented here.');
Database::update('tenants', array_intersect_key($companyA, array_flip(['gstin', 'address_line1'])), 'id = :id', ['id' => T]);
echo "\nLegacy snapshot (deliberately missing gstin/address_line1):\n";
print_r(DocumentSellerSnapshot::find(T, 'INVOICE', $legacyInvoiceId));

// =============================================================================
// Real HTTP server, real DocumentController, real mPDF -- render (01)
// =============================================================================
$port = 8098 + (getmypid() % 500);
$router = __DIR__ . '/render_document_history_router.php';

$proc = proc_open(sprintf('exec php -S 127.0.0.1:%d %s', $port, escapeshellarg($router)), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, __DIR__ . '/..');
stream_set_blocking($pipes[1], false); stream_set_blocking($pipes[2], false);
$ready = false;
for ($i = 0; $i < 50 && !$ready; $i++) {
    $ch = curl_init("http://127.0.0.1:$port/"); curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT_MS => 200]);
    $ready = curl_exec($ch) !== false; if (!$ready) { usleep(100_000); }
}
if (!$ready) { fwrite(STDERR, "server not ready\n"); exit(1); }

function fetchPdf(int $port, string $path, string $saveAs): void
{
    $ch = curl_init("http://127.0.0.1:$port$path");
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15]);
    $body = curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    if ($status !== 200) {
        fwrite(STDERR, "FAILED ($status) $path -> $saveAs\n$body\n");
        return;
    }
    file_put_contents($saveAs, $body);
    echo "rendered $saveAs (" . strlen((string) $body) . " bytes)\n";
}

fetchPdf($port, "/documents/orders/$orderId/invoice.pdf", "$out/01_before_settings_change__invoice.pdf");
fetchPdf($port, "/orders/$orderId/credit-notes/{$cn['id']}/document.pdf", "$out/01_before_settings_change__credit_note.pdf");

// ---- Change company settings (name/address/GSTIN/logo -- everything) to Company B ----
Database::update('tenants', $companyB, 'id = :id', ['id' => T]);
echo "\nCompany settings changed: A -> B (name/address/gstin/logo all different)\n";

fetchPdf($port, "/documents/orders/$orderId/invoice.pdf", "$out/02_after_settings_change__invoice.pdf");
fetchPdf($port, "/orders/$orderId/credit-notes/{$cn['id']}/document.pdf", "$out/02_after_settings_change__credit_note.pdf");

fetchPdf($port, "/documents/orders/$legacyOrderId/invoice.pdf", "$out/03_legacy_reconstructed__invoice.pdf");
fetchPdf($port, "/orders/$legacyOrderId/credit-notes/{$legacyCn['id']}/document.pdf", "$out/03_legacy_reconstructed__credit_note.pdf");

proc_terminate($proc);
usleep(300_000);
proc_close($proc);
echo "\ndone -- output in $out\n";
