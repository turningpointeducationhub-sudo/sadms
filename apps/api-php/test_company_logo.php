<?php declare(strict_types=1);

/**
 * CompanyLogo + PDF header. Pure (no database). Run: php test_company_logo.php
 * The mPDF render block runs only where mPDF is present (vendor/mpdf_staging, as on production / the rehearsal image).
 */

require __DIR__ . '/src/Support/CompanyLogo.php';

use App\Support\CompanyLogo;

$pass = 0; $fail = 0;
function check(string $label, callable $fn): void
{
    global $pass, $fail;
    try { $fn(); echo "PASS: $label\n"; $pass++; } catch (\Throwable $e) { echo "FAIL: $label -- " . $e->getMessage() . "\n"; $fail++; }
}
function same(mixed $e, mixed $a, string $c): void { if ($e !== $a) { throw new \RuntimeException("$c: expected " . var_export($e, true) . ', got ' . var_export($a, true)); } }
function truthy(bool $c, string $m): void { if (!$c) { throw new \RuntimeException($m); } }

$public = sys_get_temp_dir() . '/sadms_logo_test_' . getmypid();
$dir = $public . '/uploads/2026/09';
mkdir($dir, 0777, true);
function uuid(): string { return sprintf('%08x-%04x-4%03x-8%03x-%012x', random_int(0, 0xffffffff), random_int(0, 0xffff), random_int(0, 0xfff), random_int(0, 0xfff), random_int(0, 0xffffffffffff)); }
function makeImage(string $path, int $w, int $h, string $fmt = 'png'): string
{
    $img = imagecreatetruecolor($w, $h); imagefill($img, 0, 0, imagecolorallocate($img, 20, 90, 140));
    $fmt === 'jpg' ? imagejpeg($img, $path) : imagepng($img, $path);

    return $path;
}
function urlFor(string $uuid, string $ext): string { return "/uploads/2026/09/$uuid.$ext"; }

check('1. a valid uploaded PNG becomes an inline PNG data URI', function () use ($public, $dir) {
    $u = uuid(); makeImage("$dir/$u.png", 300, 100);
    $uri = CompanyLogo::dataUri(urlFor($u, 'png'), $public);
    truthy($uri !== null && str_starts_with($uri, 'data:image/png;base64,'), 'data uri');
    $bin = base64_decode(substr($uri, strlen('data:image/png;base64,')), true);
    truthy($bin !== false && str_starts_with($bin, "\x89PNG"), 'decodes to a real PNG');
});
check('2. a JPEG upload is accepted and re-encoded as PNG (what reaches the PDF is freshly encoded, not the uploaded bytes)', function () use ($public, $dir) {
    $u = uuid(); makeImage("$dir/$u.jpg", 200, 200, 'jpg');
    $uri = CompanyLogo::dataUri(urlFor($u, 'jpg'), $public);
    truthy($uri !== null && str_starts_with($uri, 'data:image/png;base64,'), 're-encoded to png');
});
check('3. a large image is downscaled to the print bound (480x160 max), keeping aspect ratio', function () use ($public, $dir) {
    $u = uuid(); makeImage("$dir/$u.png", 3000, 1000);
    $uri = CompanyLogo::dataUri(urlFor($u, 'png'), $public);
    [$w, $h] = getimagesizefromstring(base64_decode(substr($uri, strlen('data:image/png;base64,'))));
    truthy($w <= 480 && $h <= 160, "size $w x $h within bound"); same(3, (int) round($w / $h), 'aspect ratio 3:1 kept');
});
check('4. a small image is not upscaled', function () use ($public, $dir) {
    $u = uuid(); makeImage("$dir/$u.png", 60, 20);
    [$w, $h] = getimagesizefromstring(base64_decode(substr(CompanyLogo::dataUri(urlFor($u, 'png'), $public), 22)));
    same([60, 20], [$w, $h], 'unchanged size');
});
check('5. null, empty and non-uploader strings are refused', function () use ($public) {
    foreach ([null, '', 'https://evil.example/x.png', '/uploads/x.png', '/uploads/2026/09/not-a-uuid.png', 'javascript:alert(1)', 'data:image/png;base64,AAAA'] as $bad) {
        same(null, CompanyLogo::dataUri($bad, $public), var_export($bad, true));
    }
});
check('6. path traversal is refused, including a shape-valid path whose realpath escapes uploads/', function () use ($public, $dir) {
    same(null, CompanyLogo::dataUri('/uploads/../../etc/passwd', $public), 'dotdot');
    // a symlink inside uploads/ pointing outside must not be followed out of the uploads root
    $secret = $public . '/secret.png'; makeImage($secret, 50, 50);
    $u = uuid(); symlink($secret, "$dir/$u.png");
    same(null, CompanyLogo::dataUri(urlFor($u, 'png'), $public), 'symlink escaping uploads');
});
check('7. a missing file, an empty file and a non-image renamed .png all return null (document still prints)', function () use ($public, $dir) {
    same(null, CompanyLogo::dataUri(urlFor(uuid(), 'png'), $public), 'missing');
    $e = uuid(); file_put_contents("$dir/$e.png", ''); same(null, CompanyLogo::dataUri(urlFor($e, 'png'), $public), 'empty');
    $h = uuid(); file_put_contents("$dir/$h.png", '<html><script>alert(1)</script></html>'); same(null, CompanyLogo::dataUri(urlFor($h, 'png'), $public), 'html renamed png');
});
check('8. an unsupported upload format (e.g. HEIC/AVIF bytes) returns null rather than failing', function () use ($public, $dir) {
    $u = uuid(); file_put_contents("$dir/$u.heic", "\0\0\0\x18ftypheic" . str_repeat("\0", 64)); same(null, CompanyLogo::dataUri(urlFor($u, 'heic'), $public), 'heic');
});
check('9. the controller and the renderer share ONE definition of a valid logo path', function () {
    $src = (string) file_get_contents(__DIR__ . '/src/Http/Controllers/CompanyController.php');
    truthy(str_contains($src, 'CompanyLogo::PATTERN'), 'CompanyController references CompanyLogo::PATTERN');
});
check('10b. the printed address includes address line 2 (previously collected but never printed)', function () {
    truthy(str_contains((string) file_get_contents(__DIR__ . '/src/Domain/DocumentBuilder.php'), "\$this->tenant['address_line2']"), 'address_line2 is printed');
});
check('10. DocumentBuilder obtains the logo only through CompanyLogo and prints legal name only when it differs from the name', function () {
    $src = (string) file_get_contents(__DIR__ . '/src/Domain/DocumentBuilder.php');
    truthy(str_contains($src, 'CompanyLogo::dataUri('), 'uses CompanyLogo'); truthy(!str_contains($src, "file_get_contents(\$this->tenant"), 'never reads a stored path directly');
    truthy(str_contains($src, 'strcasecmp($legalName'), 'legal name suppressed when equal to the name');
});

$mpdf = __DIR__ . '/vendor/mpdf_staging/vendor/autoload.php';
if (is_readable($mpdf)) {
    require_once __DIR__ . '/src/Support/Gst.php'; require_once __DIR__ . '/src/Support/Money.php';
    require __DIR__ . '/src/Domain/DocumentBuilder.php';
    define('APP_PUBLIC_DIR', $public);
    check('11. [mPDF] a PDF with a logo embeds an image; without a logo it embeds none; both are valid PDFs of the same page count', function () use ($dir) {
        $u = uuid(); makeImage("$dir/$u.png", 400, 130);
        $mk = fn (array $tenant) => \App\Domain\DocumentBuilder::deliveryChallan(
            ['id' => 'o1', 'order_number' => 'SO/1', 'order_date' => '2026-09-01 10:00:00', 'status' => 'DISPATCHED', 'total_amount' => '100.00', 'total_quantity' => '1', 'total_weight_kg' => '1', 'notes' => null, 'executive_name' => null, 'delivery_address_id' => null, 'created_at' => '2026-09-01 10:00:00'],
            [['product_name' => 'Item', 'sku' => 'S', 'unit_code' => 'PCS', 'quantity' => '1.000', 'unit_price' => '100.00', 'line_total' => '100.00', 'weight_kg' => '1.000', 'hsn_code' => null, 'tax_rate' => '0.00', 'taxable_amount' => '100.00', 'discount_amount' => '0.00', 'cgst_amount' => '0.00', 'sgst_amount' => '0.00', 'igst_amount' => '0.00', 'cess_amount' => '0.00']],
            $tenant, ['shop_name' => 'Shop', 'code' => 'R1'], null);
        $with = $mk(['name' => 'Co', 'state_code' => '27', 'logo_url' => urlFor($u, 'png')]); $without = $mk(['name' => 'Co', 'state_code' => '27']);
        truthy(str_starts_with($with, '%PDF') && str_starts_with($without, '%PDF'), 'valid PDFs');
        truthy(substr_count($with, '/Subtype /Image') >= 1, 'logo embedded'); same(0, substr_count($without, '/Subtype /Image'), 'no image without a logo');
        same(preg_match_all('/\/Type \/Page\b/', $with), preg_match_all('/\/Type \/Page\b/', $without), 'same page count');
    });
} else {
    echo "SKIP: mPDF render block (vendor/mpdf_staging not installed locally, as on production only)\n";
}

echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
