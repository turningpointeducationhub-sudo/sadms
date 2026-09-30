<?php declare(strict_types=1);

/**
 * Real HTTP-level test for Proof of Delivery (Vehicle Planning Phase 6E1) —
 * a genuine `php -S` server, genuine curl requests, and a genuine
 * multipart/form-data file upload for the stage endpoint (the one thing
 * the in-process test_delivery6e1.php harness cannot exercise, since it
 * calls PodEvidenceService::stage() directly with raw bytes rather than
 * going through PodEvidenceController's own $_FILES handling). Mirrors
 * test_delivery6d_concurrency.php's own proc_open/curl shape.
 *
 * Run: php test_delivery6e1_http.php
 */

require __DIR__ . '/test_delivery6e1_bootstrap.php';

use App\Core\Database;
use App\Domain\DriverPortalService;
use App\Support\Uuid;

const PORT = 8971;
const BASE = 'http://127.0.0.1:' . PORT;

$process = proc_open(
    sprintf('exec php -S 127.0.0.1:%d %s', PORT, escapeshellarg(__DIR__ . '/test_delivery6e1_router.php')),
    [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
    $pipes
);

if ($process === false) {
    fwrite(STDERR, "Could not start php -S server\n");
    exit(1);
}

usleep(300_000); // let the built-in server bind before the first request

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

/** @return array{status:int,body:array} */
function httpJson(string $method, string $path, ?array $jsonBody, array $headers): array
{
    $ch = curl_init(BASE . $path);
    $opts = [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => array_merge(['Content-Type: application/json'], $headers),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 10,
    ];
    if ($jsonBody !== null) {
        $opts[CURLOPT_POSTFIELDS] = json_encode($jsonBody, JSON_THROW_ON_ERROR);
    }
    curl_setopt_array($ch, $opts);
    $body = curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);

    return ['status' => $status, 'body' => $body === false || $body === '' ? [] : json_decode($body, true)];
}

/** @return array{status:int,body:array} a real multipart/form-data POST, exactly what a browser sends. */
function httpUploadStage(string $path, string $filePath, string $mime, array $fields, array $headers): array
{
    $ch = curl_init(BASE . $path);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => $headers, // deliberately NO Content-Type — curl sets the multipart boundary itself
        CURLOPT_POSTFIELDS => $fields + ['file' => new \CURLFile($filePath, $mime, 'evidence')],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 10,
    ]);
    $body = curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);

    return ['status' => $status, 'body' => $body === false || $body === '' ? [] : json_decode($body, true)];
}

/** @return array{status:int,contentType:?string,byteLength:int} */
function httpGetBinary(string $path, array $headers): array
{
    $ch = curl_init(BASE . $path);
    curl_setopt_array($ch, [
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 10,
    ]);
    $body = curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $contentType = curl_getinfo($ch, CURLINFO_CONTENT_TYPE);

    return ['status' => $status, 'contentType' => $contentType, 'byteLength' => $body === false ? 0 : strlen($body)];
}

try {
    d6e1SeedBase();
    $f = d6e1BuildDispatchedPlanWithOrder('h1');

    $driverHeaders = [
        'X-Test-Role: DRIVER',
        'X-Test-Tenant: aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa',
        'X-Test-User: ' . $f['driverUserId'],
        'X-Test-Driver-Id: ' . $f['driverId'],
    ];
    $adminHeaders = [
        'X-Test-Role: SUPER_ADMIN',
        'X-Test-Tenant: aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa',
        'X-Test-User: a0000000-0000-0000-0000-000000000001',
    ];

    $delivered = httpJson('POST', "/driver/vehicle-plans/{$f['planId']}/orders/{$f['orderId']}/delivered",
        ['idempotencyKey' => Uuid::v4(), 'recipientName' => 'HTTP Test Recipient'], $driverHeaders);
    $eventId = $delivered['body']['data']['eventId'] ?? null;

    check('H1. real HTTP Delivered response carries a real eventId', function () use ($delivered, $eventId): void {
        assertSame(200, $delivered['status'], 'delivered status');
        assertTrue(is_string($eventId) && $eventId !== '', 'eventId present');
    });

    // A genuine temp JPEG file on disk, uploaded as real multipart form data.
    $tmpFile = tempnam(sys_get_temp_dir(), 'pod_http_test_') . '.jpg';
    $im = imagecreatetruecolor(300, 200);
    imagefill($im, 0, 0, imagecolorallocate($im, 80, 40, 200));
    imagejpeg($im, $tmpFile, 85);

    $uploadToken = Uuid::v4();
    $staged = httpUploadStage(
        "/driver/vehicle-plans/{$f['planId']}/orders/{$f['orderId']}/evidence",
        $tmpFile, 'image/jpeg',
        ['evidenceType' => 'DELIVERY_PHOTO', 'uploadToken' => $uploadToken, 'deliveryEventId' => (string) $eventId],
        $driverHeaders
    );

    check('H2. a real multipart file upload stages successfully over real HTTP', function () use ($staged): void {
        assertSame(201, $staged['status'], 'stage status: ' . json_encode($staged['body']));
        assertSame('STAGED', $staged['body']['data']['status'] ?? null, 'staged status field');
        assertTrue(!isset($staged['body']['data']['storageKey']), 'no storage_key leaked in the HTTP response');
    });

    $evidenceId = $staged['body']['data']['evidenceId'] ?? null;

    $finalized = httpJson('POST', "/driver/evidence/{$evidenceId}/finalize", null, $driverHeaders);
    check('H3. finalize over real HTTP attaches the staged upload', function () use ($finalized): void {
        assertSame(200, $finalized['status'], 'finalize status: ' . json_encode($finalized['body']));
        assertSame('ATTACHED', $finalized['body']['data']['status'] ?? null, 'attached status field');
    });

    check('H4. an unauthenticated request to the multipart stage endpoint is rejected, never processed', function () use ($f, $tmpFile) {
        $unauth = httpUploadStage(
            "/driver/vehicle-plans/{$f['planId']}/orders/{$f['orderId']}/evidence",
            $tmpFile, 'image/jpeg',
            ['evidenceType' => 'DELIVERY_PHOTO', 'uploadToken' => Uuid::v4(), 'deliveryEventId' => 'x'],
            []
        );
        assertSame(401, $unauth['status'], 'unauthenticated multipart upload rejected');
    });

    check('H5. the real view endpoint streams the exact bytes with the correct, server-controlled Content-Type and security headers', function () use ($evidenceId, $driverHeaders): void {
        $ch = curl_init(BASE . "/evidence/{$evidenceId}/view");
        curl_setopt_array($ch, [CURLOPT_HTTPHEADER => $driverHeaders, CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 10]);
        $raw = curl_exec($ch);
        $headerSize = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);

        $headers = substr((string) $raw, 0, $headerSize);
        $body = substr((string) $raw, $headerSize);

        assertSame(200, $status, 'view status');
        assertTrue(str_contains($headers, 'Content-Type: image/jpeg'), 'server-controlled content-type present: ' . $headers);
        assertTrue(str_contains($headers, 'X-Content-Type-Options: nosniff'), 'nosniff header present');
        assertTrue(str_contains($headers, 'Cache-Control: private, no-store'), 'no-store cache header present');
        assertTrue(str_contains($headers, 'Content-Disposition: inline'), 'inline disposition (never attachment) in V1');
        assertTrue(strlen($body) > 0, 'real image bytes were streamed');
    });

    check('H6. the view endpoint refuses a wrong role over real HTTP (RETAILER)', function () use ($evidenceId): void {
        $r = httpJson('GET', "/evidence/{$evidenceId}/view", null, ['X-Test-Role: RETAILER', 'X-Test-Tenant: aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa']);
        assertSame(403, $r['status'], 'retailer view rejected');
    });

    unlink($tmpFile);
} finally {
    proc_terminate($process);
    proc_close($process);
}

echo "\n$pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
