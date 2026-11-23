<?php declare(strict_types=1);
/**
 * P24 — the dashboard test clock cannot be driven from outside. LOCAL ONLY, synthetic DB sadms_p24.
 *
 *   php p24_clock_override_check.php <apiPort> <apiTree>
 *
 * Talks to the REAL front controller (public_html/index.php + src/routes.php via tools/api_router.php) with a normal
 * sign-in, and tries to move "now" to 1 Jan 2030 through every ordinary input: the test router's X-Test-Now header,
 * query parameters, cookies and a request body. Every response must equal the plain request, and the trend must end
 * on today's real IST date.
 */
[, $port, $tree] = $argv + [null, null, null];
$base = "http://127.0.0.1:$port/api/v1";
$ids = json_decode(shell_exec('php ' . escapeshellarg(__DIR__ . '/seed_p24.php') . ' ' . escapeshellarg($tree)), true);

function call(string $method, string $url, array $headers = [], ?string $body = null): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => array_merge(['Accept: application/json', 'Content-Type: application/json'], $headers), CURLOPT_POSTFIELDS => $body]);
    $raw = (string) curl_exec($ch);
    return [(int) curl_getinfo($ch, CURLINFO_HTTP_CODE), json_decode($raw, true)];
}
$fails = 0;
$ok = function (string $label, bool $cond) use (&$fails): void { echo ($cond ? 'PASS' : 'FAIL') . "  $label\n"; if (!$cond) $fails++; };

$today = (new DateTimeImmutable('now', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d');
$fake = '2030-01-01T00:00:00+05:30';
$paths = ['admin' => ['/dashboard/summary', '/dashboard/sales-trend?days=30', '/dashboard/top-performers'],
          'se1' => ['/dashboard/summary', '/dashboard/sales-trend?days=30', '/dashboard/top-performers'],
          'ret1' => ['/dashboard/my-orders']];
foreach ($paths as $who => $whoPaths) {
    [, $j] = call('POST', "$base/auth/login", [], json_encode(['identifier' => "$who@synthetic.test", 'password' => 'Synthetic-Pass-1']));
    $auth = 'Authorization: Bearer ' . $j['data']['accessToken'];
    foreach ($whoPaths as $path) {
        [$c0, $plain] = call('GET', $base . $path, [$auth]);
        $sep = str_contains($path, '?') ? '&' : '?';
        $attempts = [
            'X-Test-Now header' => ['GET', $base . $path, [$auth, "X-Test-Now: $fake"], null],
            'X-Test-Role/Tenant/Db/Retailer/SE headers' => ['GET', $base . $path, [$auth, 'X-Test-Role: SUPER_ADMIN', 'X-Test-Tenant: other', 'X-Test-Db: sadms_dashboard_month_test',
                'X-Test-Retailer: d2000000-0000-0000-0000-0000000000e1', 'X-Test-SE: c2000000-0000-0000-0000-0000000000e2', 'X-Test-User: someone-else'], null],
            '?now= / ?X-Test-Now= / ?date= / ?month=' => ['GET', $base . $path . $sep . 'now=' . urlencode($fake) . '&X-Test-Now=' . urlencode($fake) . '&date=2030-01-01&month=2030-01', [$auth], null],
            'cookies now / X-Test-Now' => ['GET', $base . $path, [$auth, 'Cookie: now=' . urlencode($fake) . '; X-Test-Now=' . urlencode($fake)], null],
            'JSON body {"now": …}' => ['GET', $base . $path, [$auth], json_encode(['now' => $fake, 'X-Test-Now' => $fake])],
        ];
        foreach ($attempts as $label => [$m, $url, $h, $body]) {
            [$c, $resp] = call($m, $url, $h, $body);
            $ok("$who $path — $label ignored (identical response)", $c === $c0 && $resp === $plain);
        }
        if (str_contains($path, 'sales-trend')) $ok("$who trend ends on today's real IST date ($today)", end($plain['data'])['date'] === $today);
    }
}
echo $fails === 0 ? "ALL PASS\n" : "$fails FAILED\n";
exit($fails > 0 ? 1 : 0);
