<?php declare(strict_types=1);

/**
 * php -S entrypoint: TsFakeTally (test_tally_sync_bootstrap.php) behind an HTTP port, for the agent end-to-end test.
 * Behaves like TallyPrime's XML port: GET answers with the server banner; the agent's read-only "open companies"
 * export gets the company list; every Import Data request goes to TsFakeTally. State (masters, vouchers) persists
 * between requests in the JSON file named by FAKE_TALLY_STATE.
 */

require __DIR__ . '/test_tally_sync_bootstrap.php';

$stateFile = (string) getenv('FAKE_TALLY_STATE');
$tally = new TsFakeTally((string) (getenv('FAKE_TALLY_COMPANY') ?: TS_COMPANY));
if (is_file($stateFile)) {
    foreach (json_decode((string) file_get_contents($stateFile), true) ?: [] as $key => $value) {
        $tally->{$key} = $value;
    }
}

header('Content-Type: text/xml; charset=utf-8');
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    echo '<RESPONSE>TallyPrime Server is Running</RESPONSE>';
    exit;
}
$body = (string) file_get_contents('php://input');
if (str_starts_with($body, "\xFF\xFE")) {
    $body = mb_convert_encoding(substr($body, 2), 'UTF-8', 'UTF-16LE');
}
if (str_contains($body, '<TALLYREQUEST>Export</TALLYREQUEST>') && str_contains($body, 'SADMS Open Companies')) {
    echo '<ENVELOPE><BODY><DATA><COLLECTION><COMPANY NAME="' . htmlspecialchars($tally->company, ENT_XML1 | ENT_QUOTES) . '"/></COLLECTION></DATA></BODY></ENVELOPE>';
    exit;
}
echo $tally->handle($body);
file_put_contents($stateFile, json_encode(['ledgers' => $tally->ledgers, 'items' => $tally->items, 'units' => $tally->units,
    'vouchers' => $tally->vouchers], JSON_UNESCAPED_UNICODE), LOCK_EX);
