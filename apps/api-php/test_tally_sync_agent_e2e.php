<?php declare(strict_types=1);

/**
 * Tally sync END TO END: the real production front controller (public_html/index.php) under php -S, the real Windows
 * agent (tools/tally-agent/agent.mjs, run with Node.js) and TsFakeTally behind an HTTP port
 * (test_tally_sync_fake_tally_router.php) standing in for TallyPrime. Nothing is mocked between them: the agent
 * authenticates with a real token, collects real XML, posts it over HTTP, and SADMS reads the real answers.
 *
 * Needs Node.js 18+ on PATH; prints SKIP otherwise. Run: php test_tally_sync_agent_e2e.php
 * To test a built office package instead of the source folder, and a particular Node.js:
 *   TALLY_E2E_AGENT=<unzipped>/SADMS-Tally-Agent/agent.mjs TALLY_E2E_NODE=<path to node> php test_tally_sync_agent_e2e.php
 */

require __DIR__ . '/test_tally_sync_bootstrap.php';

use App\Core\Database;
use App\Domain\TallyAgentTokens;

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

function same(mixed $expected, mixed $actual, string $context = ''): void
{
    if ($expected !== $actual) {
        throw new \RuntimeException("$context: expected " . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

function ok(bool $condition, string $message): void
{
    if (!$condition) {
        throw new \RuntimeException($message);
    }
}

$node = (string) getenv('TALLY_E2E_NODE') ?: trim((string) shell_exec('command -v node 2>/dev/null'));
if ($node === '') {
    echo "SKIP: Node.js not found — the agent end-to-end test needs Node.js 18+ on PATH.\n\n0 passed, 0 failed\n";
    exit(0);
}
$agentScript = (string) realpath((string) getenv('TALLY_E2E_AGENT') ?: __DIR__ . '/../../tools/tally-agent/agent.mjs');
if ($agentScript === '') {
    echo "FAIL: agent.mjs not found (TALLY_E2E_AGENT=" . getenv('TALLY_E2E_AGENT') . ")\n\n0 passed, 1 failed\n";
    exit(1);
}
echo "Agent: $agentScript\nNode.js: " . trim((string) shell_exec(escapeshellarg($node) . ' --version')) . " ($node)\n\n";

const E2E_API_PORT = 8161;
const E2E_TALLY_PORT = 8162;

$inv = tsSeed();
tsSettings();
$token = TallyAgentTokens::create(TS_TENANT_A, 'E2E PC', TS_ADMIN_A)['token'];

$dir = sys_get_temp_dir() . '/tally_e2e_' . bin2hex(random_bytes(4));
mkdir($dir);
$stateFile = "$dir/fake_tally.json";
$env = ['DB_HOST' => '127.0.0.1', 'DB_PORT' => '3306', 'DB_NAME' => 'sadms_tally_sync_test', 'DB_USER' => 'root', 'DB_PASS' => '',
    'APP_ENV' => 'testing', 'PATH' => (string) getenv('PATH')];
$quiet = [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']];
$api = proc_open(['php', '-S', '127.0.0.1:' . E2E_API_PORT, '-t', __DIR__ . '/public_html', __DIR__ . '/public_html/index.php'], $quiet, $p1, null, $env);
$fake = proc_open(['php', '-S', '127.0.0.1:' . E2E_TALLY_PORT, __DIR__ . '/test_tally_sync_fake_tally_router.php'], $quiet, $p2, null,
    $env + ['FAKE_TALLY_STATE' => $stateFile]);
foreach ([E2E_API_PORT, E2E_TALLY_PORT] as $port) {
    for ($i = 0; $i < 50 && @fsockopen('127.0.0.1', $port) === false; $i++) {
        usleep(100000);
    }
}

$config = "$dir/config.json";
file_put_contents($config, json_encode(['sadmsUrl' => 'http://127.0.0.1:' . E2E_API_PORT . '/api/v1', 'agentToken' => $token,
    'tallyUrl' => 'http://127.0.0.1:' . E2E_TALLY_PORT, 'batchSize' => 25]));

/** @return array{0:int,1:string} exit code, output */
function runAgent(string $node, string $script, array $args): array
{
    exec(implode(' ', array_map('escapeshellarg', array_merge([$node, $script], $args))) . ' 2>&1', $out, $rc);

    return [$rc, implode("\n", $out)];
}

function statusCounts(): array
{
    $counts = array_column(Database::select('SELECT status, COUNT(*) AS n FROM tally_sync_jobs WHERE tenant_id = :t GROUP BY status', ['t' => TS_TENANT_A]), 'n', 'status');
    ksort($counts);

    return array_map('intval', $counts);
}

function fakeTally(string $file): array
{
    return json_decode((string) file_get_contents($file), true) ?: [];
}

check('agent --check: configuration, TallyPrime, open company and the SADMS token all pass (nothing sent)', function () use ($node, $agentScript, $config) {
    [$rc, $out] = runAgent($node, $agentScript, ['--check', '--config', $config]);
    same(0, $rc, "exit code; output:\n$out");
    ok(str_contains($out, 'TallyPrime answers at') && str_contains($out, 'Company "' . TS_COMPANY . '" is open in TallyPrime'), "check output:\n$out");
    same(0, (int) Database::scalar('SELECT COUNT(*) FROM tally_sync_jobs'), 'a check plans nothing');
});

// The agent as it runs on the office PC: continuously, until the queue is empty.
$agent = proc_open([$node, $agentScript, '--config', $config], $quiet, $p3);
$deadline = microtime(true) + 90;
do {
    usleep(500000);
    $open = (int) Database::scalar("SELECT COUNT(*) FROM tally_sync_jobs WHERE tenant_id = :t AND status IN ('PENDING', 'IN_FLIGHT')", ['t' => TS_TENANT_A]);
    $total = (int) Database::scalar('SELECT COUNT(*) FROM tally_sync_jobs WHERE tenant_id = :t', ['t' => TS_TENANT_A]);
} while (($total === 0 || $open > 0) && microtime(true) < $deadline);
proc_terminate($agent);
for ($i = 0; $i < 50 && proc_get_status($agent)['running']; $i++) {
    usleep(100000);
}

check('end to end: everything reaches Tally through the real agent, except the one invoice SADMS blocks', function () {
    same(['FAILED' => 1, 'SKIPPED' => 3, 'SYNCED' => 28], statusCounts(), 'job statuses');
});
check('end to end: TallyPrime holds the vouchers, each once, with the right types and numbers', function () use ($stateFile, $inv) {
    $vouchers = fakeTally($stateFile)['vouchers'] ?? [];
    $byType = array_count_values(array_column($vouchers, 'type'));
    ksort($byType);
    same(['Credit Note' => 1, 'Payment' => 1, 'Receipt' => 3, 'Sales' => 5], $byType, 'vouchers by type');
    same(['INV-0', 'INV-1', 'INV-2', 'INV-4', 'INV-6'], (function () use ($vouchers) {
        $n = array_column(array_filter($vouchers, fn (array $v): bool => $v['type'] === 'Sales'), 'number');
        sort($n);
        return $n;
    })(), 'sales voucher numbers');
    ok(isset($vouchers['SADMS-INV-' . $inv['INV-1']['invoiceId']]), 'keyed by REMOTEID');
    ok(isset(fakeTally($stateFile)['ledgers']['sample ganesh traders (g2)']), 'second same-name party kept apart');
});
check('end to end: heartbeat shows the agent and TallyPrime; the agent log has the results and never the token', function () use ($dir, $token) {
    $row = Database::selectOne("SELECT agent_version, tally_status_json, last_seen_at FROM tally_agent_tokens WHERE name = 'E2E PC'");
    same('1.0.0', $row['agent_version'], 'agent version');
    $tally = json_decode((string) $row['tally_status_json'], true);
    same([true, [TS_COMPANY]], [$tally['reachable'], $tally['companies']], 'Tally status');
    $logs = glob("$dir/logs/agent-*.log") ?: [];
    $text = implode("\n", array_map('file_get_contents', $logs));
    ok(str_contains($text, '[SYNCED] Invoice INV-1') && str_contains($text, '[SYNCED] Cash receipt · order SO/INV-1'), "log lines:\n$text");
    ok(!str_contains($text, 'INV-7'), 'the blocked invoice is stopped in SADMS and never handed to the agent');
    ok(!str_contains($text, $token), 'token in the log');
    ok(!is_file("$dir/state/agent.lock"), 'lock released on stop');
});
check('end to end: an order cancelled after its invoice reached Tally is cancelled there on the next round', function () use ($node, $agentScript, $config, $stateFile, $inv) {
    Database::run("UPDATE orders SET status = 'CANCELLED', cancel_reason = 'Customer refused at the door' WHERE id = :id", ['id' => $inv['INV-2']['orderId']]);
    [$rc, $out] = runAgent($node, $agentScript, ['--once', '--config', $config]);
    same(0, $rc, "exit code; output:\n$out");
    ok(str_contains($out, '[SYNCED] Cancel invoice INV-2'), "agent output:\n$out");
    same(true, fakeTally($stateFile)['vouchers']['SADMS-INV-' . $inv['INV-2']['invoiceId']]['cancelled'] ?? null, 'cancelled in Tally');
});
check('end to end: a revoked token stops the agent at once', function () use ($node, $agentScript, $config) {
    $id = (string) Database::scalar("SELECT id FROM tally_agent_tokens WHERE name = 'E2E PC'");
    tsSetAdmin();
    TallyAgentTokens::revoke(TS_TENANT_A, $id, TS_ADMIN_A);
    [$rc, $out] = runAgent($node, $agentScript, ['--check', '--config', $config]);
    same(1, $rc, 'check fails');
    ok(str_contains($out, 'revoked'), "check output:\n$out");
});

proc_terminate($api);
proc_terminate($fake);
exec('rm -rf ' . escapeshellarg($dir));
echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
