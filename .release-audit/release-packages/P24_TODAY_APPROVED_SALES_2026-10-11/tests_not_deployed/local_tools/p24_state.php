<?php declare(strict_types=1);
/**
 * P24 browser-check states — LOCAL ONLY, synthetic DB sadms_p24 (127.0.0.1:3324), through the real API on $port.
 *
 *   php p24_state.php <apiPort> <apiTree> day|night       reseed; se1 places 4 orders (+ noise); admin approves 2 of them
 *   php p24_state.php <apiPort> <apiTree> approve <id>... admin approves the given orders
 *
 * "night" moves se1's four orders to 00:40–00:55 IST today (the reported symptom). Prints JSON.
 */
[, $port, $tree, $cmd] = $argv + [null, null, null, null];
$base = "http://127.0.0.1:$port/api/v1";
putenv('APP_ENV=testing'); putenv('DB_HOST=127.0.0.1'); putenv('DB_PORT=3324'); putenv('DB_NAME=sadms_p24'); putenv('DB_USER=root'); putenv('DB_PASS=');
require $tree . '/src/autoload.php';

use App\Core\Database as DB;

function call(string $method, string $url, ?string $token, ?array $body = null): array
{
    $ch = curl_init($url);
    $h = ['Accept: application/json', 'Content-Type: application/json'];
    if ($token) $h[] = "Authorization: Bearer $token";
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $h,
        CURLOPT_POSTFIELDS => $body === null ? null : json_encode($body)]);
    $j = json_decode((string) curl_exec($ch), true);
    $c = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    if ($c >= 300) throw new RuntimeException("$method $url: $c " . json_encode($j));

    return $j['data'];
}

function login(string $who): string
{
    global $base;
    return call('POST', "$base/auth/login", null, ['identifier' => "$who@synthetic.test", 'password' => 'Synthetic-Pass-1'])['accessToken'];
}

if ($cmd === 'approve') {
    $admin = login('admin');
    foreach (array_slice($argv, 4) as $id) call('POST', "$base/orders/$id/status", $admin, ['status' => 'APPROVED']);
    echo json_encode(['approved' => array_slice($argv, 4)]) . "\n";
    exit;
}

$ids = json_decode(shell_exec('php ' . escapeshellarg(__DIR__ . '/seed_p24.php') . ' ' . escapeshellarg($tree)), true);
$se1 = login('se1');
$admin = login('admin');
$place = function (string $tok, string $shop, array $lines) use ($base, $ids): string {
    $items = [];
    foreach ($lines as $p => $q) $items[] = ['productId' => $ids[$p], 'quantity' => (string) $q];
    return call('POST', "$base/orders", $tok, ['retailerId' => $ids[$shop], 'items' => $items])['id'];
};
$four = [
    $place($se1, 'shopA1', ['P1' => 2]), $place($se1, 'shopA1', ['P2' => 1]),
    $place($se1, 'shopA2', ['P1' => 3]), $place($se1, 'shopA2', ['P1' => 1, 'P2' => 1]),
];
$pending = $place($se1, 'shopA1', ['P1' => 5]);
$rejected = $place($se1, 'shopA1', ['P1' => 6]);
call('POST', "$base/orders/$rejected/status", $admin, ['status' => 'REJECTED']);
$adminMade = $place($admin, 'shopA1', ['P2' => 2]);
call('POST', "$base/orders/$adminMade/status", $admin, ['status' => 'APPROVED']);

if ($cmd === 'night') {
    $start = (new DateTimeImmutable('today', new DateTimeZone('Asia/Kolkata')))->setTimezone(new DateTimeZone('UTC'));
    foreach ([...$four, $pending, $rejected, $adminMade] as $i => $id) {
        $at = $start->modify('+' . (40 + 2 * $i) . ' minutes')->format('Y-m-d H:i:s');
        DB::run('UPDATE orders SET order_date = :d, created_at = :c WHERE id = :id', ['d' => $at, 'c' => $at, 'id' => $id]);
    }
}
foreach ([$four[0], $four[1]] as $id) call('POST', "$base/orders/$id/status", $admin, ['status' => 'APPROVED']);

$sum = static fn (array $o) => (float) DB::scalar('SELECT SUM(total_amount) FROM orders WHERE id IN (' . implode(',', array_fill(0, count($o), '?')) . ')', $o);
echo json_encode(['four' => $four, 'pending' => $pending, 'rejected' => $rejected, 'adminMade' => $adminMade,
    'approvedSoFarValue' => $sum([$four[0], $four[1]]), 'allFourValue' => $sum($four)]) . "\n";
