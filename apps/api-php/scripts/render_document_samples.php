<?php declare(strict_types=1);

/**
 * Dev tool (never run in production): renders representative PDFs through the REAL DocumentBuilder + mPDF for visual
 * inspection. Builds a genuine order through the real services against the isolated local test database, then renders
 * with SYNTHETIC, obviously-fake company details and a generated logo — no real legal details are used or invented.
 *
 * Needs mPDF (vendor/mpdf_staging, as on production) and GD. Run inside the PHP 8.2 rehearsal image:
 *   php scripts/render_document_samples.php <outputDir>
 */

require __DIR__ . '/../test_vehicle_plan_release_bootstrap.php';
require_once __DIR__ . '/../src/Support/Capabilities.php';
require __DIR__ . '/../src/Domain/Stock.php';
require __DIR__ . '/../src/Domain/DeliveryReturnService.php';
require __DIR__ . '/../src/Domain/CreditNoteService.php';
require_once __DIR__ . '/../src/Support/CompanyLogo.php';
require __DIR__ . '/../src/Domain/DocumentBuilder.php';

use App\Core\Database;
use App\Domain\CreditNoteService;
use App\Domain\DeliveryReconciliationService;
use App\Domain\DeliveryReturnService;
use App\Domain\DocumentBuilder;
use App\Support\Uuid;

$out = $argv[1] ?? '/tmp/pdf_samples';
@mkdir($out, 0777, true);

// ---- synthetic public dir with a generated logo (uploader-shaped path) ----
$public = sys_get_temp_dir() . '/sadms_render_public_' . getmypid();
$dir = $public . '/uploads/2026/09';
mkdir($dir, 0777, true);
$logoName = Uuid::v4() . '.png';
$img = imagecreatetruecolor(600, 300);
imagealphablending($img, false); imagesavealpha($img, true);
imagefill($img, 0, 0, imagecolorallocatealpha($img, 0, 0, 0, 127));
imagefilledellipse($img, 150, 150, 260, 260, imagecolorallocate($img, 30, 95, 142));
imagefilledrectangle($img, 300, 90, 570, 210, imagecolorallocate($img, 230, 140, 30));
imagestring($img, 5, 340, 140, 'SYNTHETIC LOGO', imagecolorallocate($img, 255, 255, 255));
imagepng($img, "$dir/$logoName");
define('APP_PUBLIC_DIR', $public);
$logoUrl = '/uploads/2026/09/' . $logoName;

// ---- a genuine order: partial delivery -> write-off -> closure -> credit note ----
drcSeedBase(); drcSetAdmin();
$f = drcSeedOrderWithItems('pdf', [
    ['productName' => 'आटा (Atta) 10 kg', 'quantity' => '10.000', 'weightPerUnit' => '1.000'],
    ['productName' => 'Basmati Rice Premium', 'quantity' => '5.000', 'weightPerUnit' => '1.000'],
]);
$itemA = $f['itemIds']['आटा (Atta) 10 kg']; $itemB = $f['itemIds']['Basmati Rice Premium'];
$d = rfrRealDispatch($f['orderId'], 'pdf'); drcAsDriver($d);
drcDeliverAttempt($d['planId'], $f['orderId'], [$itemA => ['delivered' => '6.000', 'rejected' => '4.000'], $itemB => ['delivered' => '5.000', 'rejected' => '0.000']]);
drcSetAdmin(); rfrCompletePlan($d['planId']);
DeliveryReturnService::receiveReturn($f['orderId'], 'returned', [['deliveryEventItemId' => drcLatestEventItemId($itemA), 'returnQty' => '4', 'disposition' => 'WRITTEN_OFF']], Uuid::v4());
DeliveryReconciliationService::closeRemaining($f['orderId'], 'permanent', [['orderItemId' => $itemA, 'closeQty' => '4']], Uuid::v4());
$cn = CreditNoteService::issue($f['orderId'], 'Permanent shortfall', [['orderItemId' => $itemA, 'quantity' => '4']], Uuid::v4());

$order = Database::selectOne('SELECT o.*, NULL AS executive_name FROM orders o WHERE o.id = :id', ['id' => $f['orderId']]);
$items = Database::select('SELECT * FROM order_items WHERE order_id = :id ORDER BY created_at ASC', ['id' => $f['orderId']]);
$invoice = Database::selectOne('SELECT * FROM invoices WHERE order_id = :id', ['id' => $f['orderId']]);
$retailer = Database::selectOne('SELECT * FROM retailers WHERE id = :id', ['id' => $order['retailer_id']]) ?? [];
$address = $order['delivery_address_id'] ? Database::selectOne('SELECT * FROM retailer_addresses WHERE id = :id', ['id' => $order['delivery_address_id']]) : null;
$cnId = $cn['id'] ?? Database::scalar("SELECT id FROM credit_notes WHERE order_id = :o AND status = 'ISSUED' LIMIT 1", ['o' => $f['orderId']]);
$creditNote = Database::selectOne("SELECT cn.*, 'Admin' AS created_by_name, i.invoice_number, o.order_number, o.delivery_address_id FROM credit_notes cn JOIN orders o ON o.id = cn.order_id LEFT JOIN invoices i ON i.id = cn.invoice_id WHERE cn.id = :c", ['c' => $cnId]);
$cnItems = Database::select('SELECT ci.*, oi.product_name, oi.sku, oi.unit_code FROM credit_note_items ci JOIN order_items oi ON oi.id = ci.order_item_id WHERE ci.credit_note_id = :c ORDER BY ci.created_at ASC', ['c' => $cnId]);

// SYNTHETIC seller details (valid-format GSTIN built for rendering only; not a real registration).
$gstin = coGstinLocal('27ABCDE1234F1Z');
function coGstinLocal(string $b): string { $a = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ'; $s = 0; for ($i = 0; $i < 14; $i++) { $p = strpos($a, $b[$i]) * (($i % 2 === 0) ? 1 : 2); $s += intdiv($p, 36) + ($p % 36); } return $b . $a[(36 - ($s % 36)) % 36]; }
$full = ['name' => 'Sample Trading Co.', 'legal_name' => 'SAMPLE TRADING COMPANY PRIVATE LIMITED', 'gstin' => $gstin, 'pan' => 'ABCDE1234F', 'state_code' => '27',
         'address_line1' => '12 Synthetic Market Road, Sample Nagar', 'city' => 'Pune', 'pincode' => '411001', 'phone' => '+91 90000 00000', 'logo_url' => $logoUrl];
$variants = [
    'A_full_details_with_logo' => $full,
    'B_no_logo_no_legal_name_empty_settings' => ['name' => 'Tenant Trading', 'legal_name' => 'Tenant Trading', 'state_code' => '27'],
    'C_logo_file_missing_still_renders' => array_merge($full, ['logo_url' => '/uploads/2026/09/' . Uuid::v4() . '.png']),
    'D_hostile_logo_path_ignored' => array_merge($full, ['logo_url' => '/uploads/../../etc/passwd']),
    'E_legal_name_equals_name_not_repeated' => array_merge($full, ['legal_name' => 'Sample Trading Co.']),
];
foreach ($variants as $label => $tenant) {
    file_put_contents("$out/{$label}__invoice.pdf", DocumentBuilder::taxInvoice($order, $items, $invoice, $tenant, $retailer, $address));
    file_put_contents("$out/{$label}__credit_note.pdf", DocumentBuilder::creditNote($creditNote, $cnItems, $tenant, $retailer, $address));
    echo "rendered $label\n";
}
file_put_contents("$out/A_full_details_with_logo__purchase_order.pdf", DocumentBuilder::purchaseOrder($order, $items, $full, $retailer, $address));
file_put_contents("$out/A_full_details_with_logo__challan.pdf", DocumentBuilder::deliveryChallan($order, $items, $full, $retailer, $address));
// Tax figures, for the "calculations unchanged" comparison
file_put_contents("$out/_tax_figures.json", json_encode(['invoice' => array_intersect_key($invoice, array_flip(['subtotal', 'discount_amount', 'taxable_amount', 'cgst_amount', 'sgst_amount', 'igst_amount', 'cess_amount', 'round_off', 'total_amount'])),
    'credit_note' => array_intersect_key($creditNote, array_flip(['subtotal', 'discount_amount', 'taxable_amount', 'cgst_amount', 'sgst_amount', 'igst_amount', 'cess_amount', 'round_off', 'total_amount']))], JSON_PRETTY_PRINT));
echo "done\n";
