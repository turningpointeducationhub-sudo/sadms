<?php declare(strict_types=1);

/**
 * Tally sync agent — settings, XML, planner, hand-out/answers, admin actions, tokens, tenant isolation and real-HTTP
 * access. Vouchers are posted to TsFakeTally, a strict stand-in for TallyPrime's XML port (test_tally_sync_bootstrap.php).
 * All data is synthetic.
 *
 * Run: php test_tally_sync.php
 */

require __DIR__ . '/test_tally_sync_bootstrap.php';

use App\Core\Database;
use App\Core\HttpException;
use App\Domain\TallyAgentTokens;
use App\Domain\TallyDocuments;
use App\Domain\TallySyncPlanner;
use App\Domain\TallySyncQueue;
use App\Domain\TallySyncSettings;
use App\Domain\TallyXml;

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
        echo 'FAIL: ' . $label . ' -- ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine() . "\n";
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

function throwsHttp(callable $fn, int $status): HttpException
{
    try {
        $fn();
    } catch (HttpException $e) {
        same($status, $e->status, 'HTTP status (' . $e->getMessage() . ')');

        return $e;
    }
    throw new \RuntimeException("expected HTTP $status, nothing thrown");
}

/** The job row for a source entity. */
function jobFor(string $type, string $key, string $tenant = TS_TENANT_A): ?array
{
    return Database::selectOne('SELECT * FROM tally_sync_jobs WHERE tenant_id = :t AND entity_type = :type AND entity_key = :k', ['t' => $tenant, 'type' => $type, 'k' => $key]);
}

function sentXml(array $job): string
{
    return (string) gzinflate((string) $job['request_gz']);
}

function dom(string $xml): DOMXPath
{
    $doc = new DOMDocument();
    ok(@$doc->loadXML(str_replace('&#4;', '', $xml)) === true, 'XML is not well-formed');

    return new DOMXPath($doc);
}

/** Sum of every voucher amount — Tally requires exactly zero. */
function voucherSum(DOMXPath $x): string
{
    $sum = '0';
    foreach ($x->query('//VOUCHER/LEDGERENTRIES.LIST/AMOUNT | //VOUCHER/ALLLEDGERENTRIES.LIST/AMOUNT | //VOUCHER/ALLINVENTORYENTRIES.LIST/AMOUNT') as $n) {
        $sum = bcadd($sum, $n->textContent, 2);
    }

    return $sum;
}

/** Ledger => amount for one voucher's ledger lines. */
function ledgerAmounts(DOMXPath $x): array
{
    $out = [];
    foreach ($x->query('//VOUCHER/LEDGERENTRIES.LIST | //VOUCHER/ALLLEDGERENTRIES.LIST') as $e) {
        $out[$x->evaluate('string(LEDGERNAME)', $e)] = $x->evaluate('string(AMOUNT)', $e);
    }

    return $out;
}

function businessChecksum(): string
{
    $parts = [];
    foreach (['invoices', 'order_items', 'orders', 'payments', 'credit_notes', 'credit_note_items', 'refunds', 'retailers', 'products', 'invoice_issue_snapshots'] as $t) {
        $parts[] = $t . ':' . md5(json_encode(Database::select("SELECT * FROM $t ORDER BY 1")));
    }

    return implode('|', $parts);
}

$inv = tsSeed();
tsSetAdmin();

// ---- Formats --------------------------------------------------------------------------------------------------------
check('xml: escaping keeps Devanagari, escapes & < " and drops characters XML cannot carry', function () {
    same('SAMPLE CASH &amp; CARRY &lt;STORE&gt; &quot;6&quot; साखर', TallyXml::esc("SAMPLE CASH & CARRY <STORE> \"6\"\x01 साखर"), 'escaped');
});
check('xml: amounts, dates, quantities and net rates in Tally form', function () {
    same('-1403.00', TallyXml::neg('1403'), 'neg');
    same('0.00', TallyXml::neg('0'), 'negative zero');
    same('20261102', TallyXml::date('2026-11-02'), 'date');
    same('02-Nov-2026', TallyXml::attrDate('2026-11-02'), 'attribute date');
    same('5 BAG', TallyXml::qty('5.000', 'BAG'), 'qty');
    same('2.5 KG', TallyXml::qty('2.500', 'KG'), 'fractional qty');
    same('180.00/BAG', TallyXml::rate('900.00', '5.000', 'BAG'), 'rate');
    same('232.375/NOS', TallyXml::rate('2323.75', '10.000', 'NOS'), 'rate kept to 3 dp');
    same(['Maharashtra', 'Karnataka', null], [TallyXml::stateName('27'), TallyXml::stateName('29'), TallyXml::stateName('99')], 'states');
    same(['18', '2.5', '0.25'], [TallySyncSettings::rateLabel('18.00'), TallySyncSettings::rateLabel('2.50'), TallySyncSettings::rateLabel('0.25')], 'rate labels');
});

// ---- Reading TallyPrime's answer ---------------------------------------------------------------------------------
check('answer: created voucher, re-sent voucher (altered, no duplicate), refused voucher', function () {
    $ok = TallyXml::classify('VOUCHER', '<RESPONSE><CREATED>1</CREATED><ALTERED>0</ALTERED><LASTVCHID>42</LASTVCHID><ERRORS>0</ERRORS><EXCEPTIONS>0</EXCEPTIONS></RESPONSE>');
    same('SYNCED', $ok['status'], 'created');
    $again = TallyXml::classify('VOUCHER', '<RESPONSE><CREATED>0</CREATED><ALTERED>1</ALTERED><ERRORS>0</ERRORS></RESPONSE>');
    same('SYNCED', $again['status'], 'altered');
    ok(str_contains($again['message'], 'no duplicate'), 'altered message');
    $bad = TallyXml::classify('VOUCHER', "<RESPONSE><CREATED>0</CREATED><ERRORS>1</ERRORS><LINEERROR>Ledger 'Sales GST' does not exist!</LINEERROR></RESPONSE>");
    same(['FAILED', "Ledger 'Sales GST' does not exist!", 'TALLY_ERROR'], [$bad['status'], $bad['message'], $bad['code']], 'refused');
    same('FAILED', TallyXml::classify('VOUCHER', '<RESPONSE><CREATED>0</CREATED><ERRORS>0</ERRORS></RESPONSE>')['status'], 'nothing created is not success');
});
check('answer: master already in Tally is success; company not open is retried; unknown answer fails', function () {
    same('SYNCED', TallyXml::classify('MASTER', '<RESPONSE><CREATED>0</CREATED><IGNORED>1</IGNORED><ERRORS>0</ERRORS></RESPONSE>')['status'], 'ignored');
    same('SYNCED', TallyXml::classify('MASTER', "<RESPONSE><CREATED>0</CREATED><ERRORS>1</ERRORS><LINEERROR>Ledger 'Cash' already exists!</LINEERROR></RESPONSE>")['status'], 'already exists');
    same('FAILED', TallyXml::classify('MASTER', "<RESPONSE><ERRORS>1</ERRORS><LINEERROR>Group 'Sundry Debtorz' does not exist!</LINEERROR></RESPONSE>")['status'], 'real master error');
    same('RETRY', TallyXml::classify('VOUCHER', "<RESPONSE>Could not set 'SVCurrentCompany' to 'X': company not loaded</RESPONSE>")['status'], 'company not open');
    same('FAILED', TallyXml::classify('VOUCHER', '<RESPONSE>Unknown Request, cannot be processed</RESPONSE>')['status'], 'unknown');
    $newer = TallyXml::classify('VOUCHER', '<ENVELOPE><HEADER><STATUS>1</STATUS></HEADER><BODY><DATA><IMPORTRESULT><CREATED>1</CREATED><ERRORS>0</ERRORS></IMPORTRESULT></DATA></BODY></ENVELOPE>');
    same('SYNCED', $newer['status'], 'newer envelope form');
    same('SYNCED', TallyXml::classify('CANCEL', '<RESPONSE><CANCELLED>1</CANCELLED><ERRORS>0</ERRORS></RESPONSE>')['status'], 'cancelled');
    same('FAILED', TallyXml::classify('CANCEL', '<RESPONSE><CANCELLED>0</CANCELLED><ERRORS>0</ERRORS></RESPONSE>')['status'], 'nothing cancelled');
});

// ---- Settings ---------------------------------------------------------------------------------------------------------
check('settings: off by default; turning on needs the Tally company and a start date', function () {
    $d = TallySyncSettings::forTenant(TS_TENANT_A);
    same([false, 'ITEM', 'Sales', 'CGST', true], [$d['enabled'], $d['invoiceMode'], $d['salesLedger'], $d['cgstLedger'], $d['skipCaExported']], 'defaults');
    $e = throwsHttp(fn () => TallySyncSettings::save(TS_TENANT_A, ['enabled' => true]), 422);
    ok(isset($e->details['companyName'], $e->details['syncFromDate']), 'both required');
    $e = throwsHttp(fn () => TallySyncSettings::save(TS_TENANT_A, ['cgstLedger' => 'GST', 'sgstLedger' => 'gst']), 422);
    ok(isset($e->details['sgstLedger']), 'distinct tax ledgers');
    throwsHttp(fn () => TallySyncSettings::save(TS_TENANT_A, ['salesLedger' => 'Sales {x}']), 422);
    throwsHttp(fn () => TallySyncSettings::save(TS_TENANT_A, ['syncFromDate' => '2026-02-30']), 422);
    throwsHttp(fn () => TallySyncSettings::save(TS_TENANT_A, ['salesVoucherType' => '  ']), 422);
    same(null, TallySyncSettings::blockedReason(tsSettings()) , 'complete settings run');
    same('Sales @ 18%', TallySyncSettings::salesLedgerFor(['salesLedger' => 'Sales @ {rate}%', 'salesReturnLedger' => ''], '18.00'), 'per-rate ledger');
    ok((int) Database::scalar("SELECT COUNT(*) FROM audit_logs WHERE entity_type = 'tally_sync_settings'") >= 1, 'settings change audited');
});

$agent = TallyAgentTokens::authenticate(TallyAgentTokens::create(TS_TENANT_A, 'Office Tally PC', TS_ADMIN_A)['token']);

// ---- Planning ---------------------------------------------------------------------------------------------------------
$plan = TallySyncQueue::planNow(TS_TENANT_A, TallySyncSettings::forTenant(TS_TENANT_A));

check('plan: invoices from the start date (India time), cancelled and CA-exported ones skipped with reasons', function () use ($inv) {
    ok(jobFor('SALES_INVOICE', $inv['INV-OLD']['invoiceId']) === null, '23:30 India time on 31 Oct must be outside');
    same('PENDING', jobFor('SALES_INVOICE', $inv['INV-0']['invoiceId'])['status'], '00:00 India time on 1 Nov is inside');
    foreach (['INV-1', 'INV-2', 'INV-4', 'INV-6', 'INV-7'] as $no) {
        same('PENDING', jobFor('SALES_INVOICE', $inv[$no]['invoiceId'])['status'], $no);
    }
    $cancelled = jobFor('SALES_INVOICE', $inv['INV-3']['invoiceId']);
    same('SKIPPED', $cancelled['status'], 'cancelled');
    $ca = jobFor('SALES_INVOICE', $inv['INV-5']['invoiceId']);
    same(['SKIPPED', 'IN_CA_EXPORT'], [$ca['status'], $ca['error_code']], 'CA-exported');
    ok(str_contains((string) $ca['status_reason'], 'B0001'), 'names the CA batch');
    same('2026-11-05', jobFor('SALES_INVOICE', $inv['INV-4']['invoiceId'])['document_date'], 'legacy invoice dated by India time');
});
check('plan: receipts numbered in date order, reversed one skipped, CREDIT and pre-start payments never queued', function () {
    same('SADMS/R/00001', jobFor('RECEIPT', tsUuid('pay-1'))['voucher_number'], 'first');
    same('SADMS/R/00002', jobFor('RECEIPT', tsUuid('pay-2'))['voucher_number'], 'second');
    same('SADMS/R/00003', jobFor('RECEIPT', tsUuid('pay-5'))['voucher_number'], 'third (reversed one takes no number)');
    same('SKIPPED', jobFor('RECEIPT', tsUuid('pay-REV'))['status'], 'reversed');
    ok(jobFor('RECEIPT', tsUuid('pay-CREDIT')) === null && jobFor('RECEIPT', tsUuid('pay-OLD')) === null, 'CREDIT / pre-start queued');
    same(['PENDING', 'SADMS/P/00001'], [jobFor('REFUND', tsUuid('refund-1'))['status'], jobFor('REFUND', tsUuid('refund-1'))['voucher_number']], 'refund');
    same('PENDING', jobFor('CREDIT_NOTE', tsUuid('cn-1'))['status'], 'credit note');
});
check('plan: masters — one party per retailer (same shop name kept apart), items with units, configured ledgers', function () {
    same('SAMPLE GANESH TRADERS', jobFor('PARTY', TS_R1)['tally_name'], 'R1');
    same('SAMPLE GANESH TRADERS (G2)', jobFor('PARTY', TS_R4)['tally_name'], 'R4 must not merge into R1');
    same('SAMPLE CASH & CARRY <STORE>', jobFor('PARTY', TS_R3)['tally_name'], 'R3 kept as typed');
    same(['BAG', 'NOS'], array_column(Database::select("SELECT entity_key FROM tally_sync_jobs WHERE tenant_id = :t AND entity_type = 'UNIT' ORDER BY entity_key", ['t' => TS_TENANT_A]), 'entity_key'), 'units');
    same('{"unit":"BAG"}', jobFor('STOCK_ITEM', tsProduct('SUGAR'))['meta_json'], 'stock item unit fixed at queue time');
    same(['Bank', 'CGST', 'Cash', 'IGST', 'Round Off', 'SGST', 'Sales'],
        array_column(Database::select("SELECT tally_name FROM tally_sync_jobs WHERE tenant_id = :t AND entity_type = 'LEDGER' ORDER BY tally_name COLLATE utf8mb4_bin", ['t' => TS_TENANT_A]), 'tally_name'), 'ledgers');
    same(18, (int) Database::scalar("SELECT COUNT(*) FROM tally_sync_jobs WHERE tenant_id = :t AND entity_type IN ('UNIT','LEDGER','STOCK_ITEM','PARTY')", ['t' => TS_TENANT_A]), 'master count');
});
check('plan: idempotent — a second run queues nothing new; other tenant untouched', function () {
    $before = (int) Database::scalar('SELECT COUNT(*) FROM tally_sync_jobs');
    $again = TallySyncQueue::planNow(TS_TENANT_A, TallySyncSettings::forTenant(TS_TENANT_A));
    same([0, 0], [$again['created'], $again['skipped']], 'second run');
    same($before, (int) Database::scalar('SELECT COUNT(*) FROM tally_sync_jobs'), 'no new rows');
    same(0, (int) Database::scalar('SELECT COUNT(*) FROM tally_sync_jobs WHERE tenant_id = :t', ['t' => TS_TENANT_B]), 'tenant B has no jobs');
});

check('test file: one masters import and one vouchers import, well-formed; a blocked invoice is listed, not included', function () {
    $settings = TallySyncSettings::forTenant(TS_TENANT_A);
    $masters = TallySyncQueue::testFile(TS_TENANT_A, $settings, 'masters');
    $x = dom($masters['xml']);
    same('All Masters', $x->evaluate('string(//REPORTNAME)'), 'report');
    same('@@DUPIGNORE', $x->evaluate('string(//IMPORTDUPS)'), 'never overwrite');
    same(18, $x->query('//TALLYMESSAGE/*')->length, 'all masters');
    $vouchers = TallySyncQueue::testFile(TS_TENANT_A, $settings, 'vouchers');
    same('Vouchers', dom($vouchers['xml'])->evaluate('string(//REPORTNAME)'), 'vouchers report');
    same(['Invoice INV-7'], array_column($vouchers['skipped'], 'label'), 'blocked invoice left out');
    same(0, (int) Database::scalar("SELECT COUNT(*) FROM tally_sync_jobs WHERE status = 'IN_FLIGHT'"), 'test file hands nothing out');
});
check('start date moved later (go-live after the CA test): waiting vouchers before it are skipped; moved back, queued again', function () use ($inv) {
    $st = static fn (string $type, string $key): array => [jobFor($type, $key)['status'], jobFor($type, $key)['error_code']];
    $earlier = [['SALES_INVOICE', $inv['INV-0']['invoiceId']], ['SALES_INVOICE', $inv['INV-1']['invoiceId']], ['SALES_INVOICE', $inv['INV-2']['invoiceId']],
        ['RECEIPT', tsUuid('pay-1')], ['RECEIPT', tsUuid('pay-2')]];
    $waitingMasters = static fn (): int => (int) Database::scalar("SELECT COUNT(*) FROM tally_sync_jobs WHERE tenant_id = :t AND status = 'PENDING'
        AND entity_type IN ('UNIT', 'LEDGER', 'STOCK_ITEM', 'PARTY')", ['t' => TS_TENANT_A]);
    $masters = $waitingMasters();

    TallySyncSettings::save(TS_TENANT_A, ['syncFromDate' => '2026-11-04']);
    TallySyncQueue::planNow(TS_TENANT_A, TallySyncSettings::forTenant(TS_TENANT_A));
    foreach ($earlier as [$type, $key]) {
        same(['SKIPPED', 'BEFORE_START_DATE'], $st($type, $key), "$type dated before 4 Nov");
    }
    ok(str_contains((string) jobFor('SALES_INVOICE', $inv['INV-1']['invoiceId'])['status_reason'], '(4 Nov 2026)'), 'reason names the start date');
    same(['PENDING', null], $st('SALES_INVOICE', $inv['INV-4']['invoiceId']), 'INV-4 (5 Nov, India time) still waiting');
    same(['PENDING', null], $st('RECEIPT', tsUuid('pay-5')), 'receipt of 6 Nov still waiting');
    same(['SKIPPED', 'IN_CA_EXPORT'], $st('SALES_INVOICE', $inv['INV-5']['invoiceId']), 'CA-exported keeps its reason');
    same(['SKIPPED', null], $st('SALES_INVOICE', $inv['INV-3']['invoiceId']), 'cancelled keeps its reason');
    same($masters, $waitingMasters(), 'masters untouched');
    $file = TallySyncQueue::testFile(TS_TENANT_A, TallySyncSettings::forTenant(TS_TENANT_A), 'vouchers')['xml'];
    ok(!str_contains($file, 'Invoice INV-1 -->') && str_contains($file, 'Invoice INV-4 -->'), 'the test file leaves them out');

    TallySyncQueue::retry(TS_TENANT_A, jobFor('SALES_INVOICE', $inv['INV-0']['invoiceId'])['id'], TS_ADMIN_A);
    TallySyncQueue::planNow(TS_TENANT_A, TallySyncSettings::forTenant(TS_TENANT_A));
    same(['PENDING', null], $st('SALES_INVOICE', $inv['INV-0']['invoiceId']), '"Send anyway" is respected');

    TallySyncSettings::save(TS_TENANT_A, ['syncFromDate' => '2026-11-01']);
    TallySyncQueue::planNow(TS_TENANT_A, TallySyncSettings::forTenant(TS_TENANT_A));
    foreach ($earlier as [$type, $key]) {
        same(['PENDING', null], $st($type, $key), "$type back in the queue");
    }
    same(['SADMS/R/00001', 'SADMS/R/00002'], [jobFor('RECEIPT', tsUuid('pay-1'))['voucher_number'], jobFor('RECEIPT', tsUuid('pay-2'))['voucher_number']],
        'receipts keep their numbers');
    same(['SKIPPED', 'IN_CA_EXPORT'], $st('SALES_INVOICE', $inv['INV-5']['invoiceId']), 'CA-exported still skipped');
});

// ---- Hand-out order ---------------------------------------------------------------------------------------------------
$checksumBefore = businessChecksum();
$tally = new TsFakeTally();

check('hand-out: first batch is only masters with nothing to wait for (units, ledgers, parties)', function () use ($agent, $tally) {
    $poll = TallySyncQueue::poll($agent, TallySyncSettings::forTenant(TS_TENANT_A), ['reachable' => true, 'companies' => [TS_COMPANY]], 25);
    $types = array_count_values(array_column($poll['jobs'], 'type'));
    ksort($types);
    same(['LEDGER' => 7, 'PARTY' => 4, 'UNIT' => 2], $types, 'first batch');
    $results = array_map(fn (array $j): array => ['jobId' => $j['id'], 'leaseToken' => $j['leaseToken'], 'transport' => 'OK', 'response' => $tally->handle($j['xml'])], $poll['jobs']);
    $outcomes = TallySyncQueue::recordResults($agent, $results);
    same(['SYNCED'], array_values(array_unique(array_column($outcomes, 'status'))), 'all accepted');
    same('Already in Tally (left unchanged).', jobFor('LEDGER', 'Cash')['status_reason'], 'Cash already existed in Tally');
});

$sent = tsDrain($agent, $tally);

check('hand-out: stock items after their units, invoices after their masters, each receipt after its own invoice', function () use ($sent, $inv) {
    $order = array_column($sent, 'type');
    $firstVoucher = array_search('SALES_INVOICE', $order, true);
    $lastItem = max(array_keys($order, 'STOCK_ITEM', true));
    ok($lastItem < $firstVoucher, 'stock items before invoices');
    $position = array_flip(array_column($sent, 'id'));
    foreach (['pay-1' => 'INV-1', 'pay-2' => 'INV-2'] as $payment => $invoice) {
        ok($position[jobFor('RECEIPT', tsUuid($payment))['id']] > $position[jobFor('SALES_INVOICE', $inv[$invoice]['invoiceId'])['id']], "$payment after $invoice");
    }
    ok($position[jobFor('REFUND', tsUuid('refund-1'))['id']] > $position[jobFor('SALES_INVOICE', $inv['INV-2']['invoiceId'])['id']], 'refund after INV-2');
    ok($position[jobFor('CREDIT_NOTE', tsUuid('cn-1'))['id']] > $position[jobFor('SALES_INVOICE', $inv['INV-1']['invoiceId'])['id']], 'credit note after INV-1');
});
check('result: everything synced except the blocked invoice; skipped stay skipped', function () use ($inv) {
    $counts = array_column(Database::select('SELECT status, COUNT(*) AS n FROM tally_sync_jobs WHERE tenant_id = :t GROUP BY status', ['t' => TS_TENANT_A]), 'n', 'status');
    ksort($counts);
    same(['FAILED' => '1', 'SKIPPED' => '3', 'SYNCED' => '28'], array_map('strval', $counts), 'status counts');
    $blocked = jobFor('SALES_INVOICE', $inv['INV-7']['invoiceId']);
    same(['FAILED', 'LINES_DIFFER_FROM_HEADER'], [$blocked['status'], $blocked['error_code']], 'blocked');
    ok(str_contains((string) $blocked['status_reason'], 'TAXABLE lines 400.00 vs header 500.00'), 'reason names the difference');
    same(null, $blocked['request_gz'], 'a blocked invoice is never sent');
    same(5, count(array_filter($GLOBALS['tally']->vouchers, fn (array $v): bool => $v['type'] === 'Sales')), 'five sales vouchers in Tally');
});
check('read-only: syncing changed no invoice, line, order, payment, credit note, refund, retailer or product', function () use ($checksumBefore) {
    same($checksumBefore, businessChecksum(), 'business tables');
});

// ---- Voucher contents -------------------------------------------------------------------------------------------------
check('sales invoice: number, date, party, GSTIN, three stock lines at net rates, CGST/SGST, New Ref bill, balanced', function () use ($inv) {
    $job = jobFor('SALES_INVOICE', $inv['INV-1']['invoiceId']);
    $x = dom(sentXml($job));
    $v = '//VOUCHER';
    same(['Sales', 'Create', 'Invoice Voucher View', 'SADMS-INV-' . $inv['INV-1']['invoiceId']],
        [$x->evaluate("string($v/@VCHTYPE)"), $x->evaluate("string($v/@ACTION)"), $x->evaluate("string($v/@OBJVIEW)"), $x->evaluate("string($v/@REMOTEID)")], 'voucher attributes');
    same(['20261102', 'INV-1', 'SO/INV-1', 'SAMPLE GANESH TRADERS', tsGstin('27', 'AAAAA1234A'), 'Maharashtra', 'Maharashtra', 'Item Invoice'],
        [$x->evaluate("string($v/DATE)"), $x->evaluate("string($v/VOUCHERNUMBER)"), $x->evaluate("string($v/REFERENCE)"), $x->evaluate("string($v/PARTYLEDGERNAME)"),
            $x->evaluate("string($v/PARTYGSTIN)"), $x->evaluate("string($v/STATENAME)"), $x->evaluate("string($v/PLACEOFSUPPLY)"), $x->evaluate("string($v/VCHENTRYMODE)")], 'header');
    same(TS_COMPANY, $x->evaluate('string(//SVCURRENTCOMPANY)'), 'company');
    $items = [];
    foreach ($x->query("$v/ALLINVENTORYENTRIES.LIST") as $e) {
        $items[] = [$x->evaluate('string(STOCKITEMNAME)', $e), $x->evaluate('string(ACTUALQTY)', $e), $x->evaluate('string(RATE)', $e), $x->evaluate('string(AMOUNT)', $e),
            $x->evaluate('string(ACCOUNTINGALLOCATIONS.LIST/LEDGERNAME)', $e)];
    }
    same([['साखर ५० किलो (SAMPLE)', '5 BAG', '180.00/BAG', '900.00', 'Sales'], ['शेंगदाणा तेल १ लिटर (SAMPLE)', '2 NOS', '100.00/NOS', '200.00', 'Sales'],
        ['SAMPLE ITEM D', '4 NOS', '25.00/NOS', '100.00', 'Sales']], $items, 'stock lines');
    same(['SAMPLE GANESH TRADERS' => '-1403.00', 'CGST' => '101.50', 'SGST' => '101.50'], ledgerAmounts($x), 'ledger lines');
    same(['New Ref', 'INV-1', '-1403.00'], [$x->evaluate("string($v/LEDGERENTRIES.LIST/BILLALLOCATIONS.LIST/BILLTYPE)"),
        $x->evaluate("string($v/LEDGERENTRIES.LIST/BILLALLOCATIONS.LIST/NAME)"), $x->evaluate("string($v/LEDGERENTRIES.LIST/BILLALLOCATIONS.LIST/AMOUNT)")], 'bill');
    same('0.00', voucherSum($x), 'balanced');
});
check('sales invoice: inter-state IGST, historical round-off as its own line, place of supply, quote in an item name', function () use ($inv) {
    $x = dom(sentXml(jobFor('SALES_INVOICE', $inv['INV-2']['invoiceId'])));
    same(['SAMPLE HUBLI CASTORS' => '-3993.00', 'IGST' => '609.08', 'Round Off' => '0.17'], ledgerAmounts($x), 'ledger lines');
    same('Karnataka', $x->evaluate('string(//VOUCHER/PLACEOFSUPPLY)'), 'place of supply');
    same('232.375/NOS', $x->evaluate('string(//VOUCHER/ALLINVENTORYENTRIES.LIST[1]/RATE)'), 'net rate');
    same('SAMPLE 6" PP FIX CASTOR', $x->evaluate('string(//VOUCHER/ALLINVENTORYENTRIES.LIST[2]/STOCKITEMNAME)'), 'quoted item name');
    same('0.00', voucherSum($x), 'balanced');
});
check('sales invoice: legacy unregistered party with no address — no GSTIN, no address, India date', function () use ($inv) {
    $x = dom(sentXml(jobFor('SALES_INVOICE', $inv['INV-4']['invoiceId'])));
    same(['20261105', 'SAMPLE CASH & CARRY <STORE>', '', '', 0], [$x->evaluate('string(//VOUCHER/DATE)'), $x->evaluate('string(//VOUCHER/PARTYLEDGERNAME)'),
        $x->evaluate('string(//VOUCHER/PARTYGSTIN)'), $x->evaluate('string(//VOUCHER/GSTREGISTRATIONTYPE)'), $x->query('//VOUCHER/ADDRESS.LIST')->length], 'unregistered');
});
check('receipt: cash, against the synced invoice; UPI to the bank ledger; cheque on an unsynced invoice goes On Account', function () {
    $x = dom(sentXml(jobFor('RECEIPT', tsUuid('pay-1'))));
    same(['Receipt', 'SADMS/R/00001', '20261102', 'Accounting Voucher View'], [$x->evaluate('string(//VOUCHER/@VCHTYPE)'), $x->evaluate('string(//VOUCHER/VOUCHERNUMBER)'),
        $x->evaluate('string(//VOUCHER/DATE)'), $x->evaluate('string(//VOUCHER/@OBJVIEW)')], 'header');
    same(['SAMPLE GANESH TRADERS' => '1403.00', 'Cash' => '-1403.00'], ledgerAmounts($x), 'cash receipt');
    same(['Agst Ref', 'INV-1'], [$x->evaluate('string(//BILLALLOCATIONS.LIST/BILLTYPE)'), $x->evaluate('string(//BILLALLOCATIONS.LIST/NAME)')], 'against invoice');
    $upi = dom(sentXml(jobFor('RECEIPT', tsUuid('pay-2'))));
    same(['SAMPLE HUBLI CASTORS' => '1000.00', 'Bank' => '-1000.00'], ledgerAmounts($upi), 'UPI to bank');
    ok(str_contains($upi->evaluate('string(//NARRATION)'), 'UPI-REF-77'), 'reference in narration');
    $cheque = dom(sentXml(jobFor('RECEIPT', tsUuid('pay-5'))));
    same(['On Account', ''], [$cheque->evaluate('string(//BILLALLOCATIONS.LIST/BILLTYPE)'), $cheque->evaluate('string(//BILLALLOCATIONS.LIST/NAME)')], 'on account');
});
check('credit note: against the invoice, goods back as a debit, taxes reversed, original invoice as reference', function () {
    $x = dom(sentXml(jobFor('CREDIT_NOTE', tsUuid('cn-1'))));
    same(['Credit Note', 'CN/2026-27/00001', '20261109', 'INV-1', '20261102'], [$x->evaluate('string(//VOUCHER/@VCHTYPE)'), $x->evaluate('string(//VOUCHER/VOUCHERNUMBER)'),
        $x->evaluate('string(//VOUCHER/DATE)'), $x->evaluate('string(//VOUCHER/REFERENCE)'), $x->evaluate('string(//VOUCHER/REFERENCEDATE)')], 'header');
    same(['SAMPLE GANESH TRADERS' => '26.25', 'CGST' => '-0.63', 'SGST' => '-0.62'], ledgerAmounts($x), 'ledger lines');
    same(['-25.00', 'Yes', '1 NOS'], [$x->evaluate('string(//ALLINVENTORYENTRIES.LIST/AMOUNT)'), $x->evaluate('string(//ALLINVENTORYENTRIES.LIST/ISDEEMEDPOSITIVE)'),
        $x->evaluate('string(//ALLINVENTORYENTRIES.LIST/ACTUALQTY)')], 'goods back');
    same('Agst Ref', $x->evaluate('string(//BILLALLOCATIONS.LIST/BILLTYPE)'), 'against invoice');
    same('0.00', voucherSum($x), 'balanced');
});
check('refund: Payment voucher debiting the party and crediting the bank, against the invoice', function () {
    $x = dom(sentXml(jobFor('REFUND', tsUuid('refund-1'))));
    same(['Payment', 'SADMS/P/00001', '20261110'], [$x->evaluate('string(//VOUCHER/@VCHTYPE)'), $x->evaluate('string(//VOUCHER/VOUCHERNUMBER)'), $x->evaluate('string(//VOUCHER/DATE)')], 'header');
    same(['SAMPLE HUBLI CASTORS' => '-100.00', 'Bank' => '100.00'], ledgerAmounts($x), 'lines');
    same(['Agst Ref', 'INV-2'], [$x->evaluate('string(//BILLALLOCATIONS.LIST/BILLTYPE)'), $x->evaluate('string(//BILLALLOCATIONS.LIST/NAME)')], 'bill');
});
check('masters: party ledger with group, state, GSTIN, address; stock item with unit, HSN and GST rates', function () {
    $party = dom(sentXml(jobFor('PARTY', TS_R1)));
    same(['SAMPLE GANESH TRADERS', 'Create', 'Sundry Debtors', 'Yes', 'Maharashtra', '411026', 'Regular', tsGstin('27', 'AAAAA1234A')],
        [$party->evaluate('string(//LEDGER/@NAME)'), $party->evaluate('string(//LEDGER/@ACTION)'), $party->evaluate('string(//LEDGER/PARENT)'), $party->evaluate('string(//LEDGER/ISBILLWISEON)'),
            $party->evaluate('string(//LEDGER/LEDSTATENAME)'), $party->evaluate('string(//LEDGER/PINCODE)'), $party->evaluate('string(//LEDGER/GSTREGISTRATIONTYPE)'),
            $party->evaluate('string(//LEDGER/PARTYGSTIN)')], 'party');
    $item = dom(sentXml(jobFor('STOCK_ITEM', tsProduct('SUGAR'))));
    same(['BAG', '17019990'], [$item->evaluate('string(//STOCKITEM/BASEUNITS)'), $item->evaluate('string(//GSTDETAILS.LIST/HSNCODE)')], 'item');
    same(['9', '9', '18'], array_map(fn ($n) => $n->textContent, iterator_to_array($item->query('//RATEDETAILS.LIST/GSTRATE'))), 'GST split');
    $cgst = dom(sentXml(jobFor('LEDGER', 'CGST')));
    same(['Duties & Taxes', 'GST', 'Central Tax'], [$cgst->evaluate('string(//LEDGER/PARENT)'), $cgst->evaluate('string(//LEDGER/TAXTYPE)'), $cgst->evaluate('string(//LEDGER/GSTDUTYHEAD)')], 'tax ledger');
});
check('accounting invoices: one sales ledger per GST rate, no stock lines, still balanced', function () use ($inv) {
    $settings = TallySyncSettings::forTenant(TS_TENANT_A);
    $settings['invoiceMode'] = 'ACCOUNTING';
    $settings['salesLedger'] = 'Sales @ {rate}%';
    $built = TallyDocuments::build(jobFor('SALES_INVOICE', $inv['INV-1']['invoiceId']), $settings);
    $x = dom(TallyDocuments::envelope($built['report'], $built['objects'], $settings));
    same(0, $x->query('//ALLINVENTORYENTRIES.LIST')->length, 'no stock lines');
    same(['SAMPLE GANESH TRADERS' => '-1403.00', 'Sales @ 18%' => '1100.00', 'Sales @ 5%' => '100.00', 'CGST' => '101.50', 'SGST' => '101.50'], ledgerAmounts($x), 'ledger lines');
    same('Accounting Invoice', $x->evaluate('string(//VCHENTRYMODE)'), 'mode');
    same('0.00', voucherSum($x), 'balanced');
});

// ---- After sync: cancellations, reversals, corrections -----------------------------------------------------------------
check('after sync: cancelled order, reversed payment, corrected refund and cancelled credit note are cancelled in Tally', function () use ($agent, $tally, $inv) {
    Database::run("UPDATE orders SET status = 'CANCELLED', cancel_reason = 'Customer refused' WHERE id = :id", ['id' => $inv['INV-1']['orderId']]);
    Database::run("UPDATE payments SET reversed_at = '2026-11-12 10:00:00', reversal_reason = 'Wrong order' WHERE id = :id", ['id' => tsUuid('pay-2')]);
    Database::run("UPDATE refunds SET corrected_at = '2026-11-12 10:00:00', correction_reason = 'Typed twice' WHERE id = :id", ['id' => tsUuid('refund-1')]);
    Database::run("UPDATE credit_notes SET status = 'CANCELLED' WHERE id = :id", ['id' => tsUuid('cn-1')]);
    $sent = tsDrain($agent, $tally);
    $types = array_column($sent, 'type');
    sort($types);
    same(['CREDIT_NOTE_CANCEL', 'RECEIPT_CANCEL', 'REFUND_CANCEL', 'SALES_INVOICE_CANCEL'], $types, 'cancellations sent');
    $x = dom(sentXml(jobFor('SALES_INVOICE_CANCEL', $inv['INV-1']['invoiceId'])));
    same(['Cancel', 'Voucher Number', 'INV-1', 'Sales', '02-Nov-2026'], [$x->evaluate('string(//VOUCHER/@ACTION)'), $x->evaluate('string(//VOUCHER/@TAGNAME)'),
        $x->evaluate('string(//VOUCHER/@TAGVALUE)'), $x->evaluate('string(//VOUCHER/@VCHTYPE)'), $x->evaluate('string(//VOUCHER/@DATE)')], 'cancel request');
    ok(str_contains($x->evaluate('string(//NARRATION)'), 'Customer refused'), 'reason in narration');
    ok($tally->vouchers['SADMS-INV-' . $inv['INV-1']['invoiceId']]['cancelled'], 'invoice cancelled in Tally');
    ok($tally->vouchers['SADMS-RCT-' . tsUuid('pay-2')]['cancelled'], 'receipt cancelled in Tally');
    same('SYNCED', jobFor('REFUND_CANCEL', tsUuid('refund-1'))['status'], 'refund cancel synced');
    same([], tsDrain($agent, $tally), 'nothing more to send');
});

check('overtaken: a receipt reversed before it was sent is skipped, not sent', function () use ($agent, $tally, $inv) {
    Database::insert('payments', ['id' => tsUuid('pay-6'), 'tenant_id' => TS_TENANT_A, 'order_id' => $inv['INV-0']['orderId'], 'retailer_id' => TS_R1,
        'amount' => '20.00', 'method' => 'CASH', 'paid_on' => '2026-11-11 09:00:00', 'created_at' => '2026-11-11 09:00:00']);
    TallySyncQueue::planNow(TS_TENANT_A, TallySyncSettings::forTenant(TS_TENANT_A));
    same('PENDING', jobFor('RECEIPT', tsUuid('pay-6'))['status'], 'queued');
    Database::run("UPDATE payments SET reversed_at = '2026-11-11 10:00:00' WHERE id = :id", ['id' => tsUuid('pay-6')]);
    same([], tsDrain($agent, $tally), 'nothing sent');
    same('SKIPPED', jobFor('RECEIPT', tsUuid('pay-6'))['status'], 'skipped');
});

check('Tally unreachable mid-batch: back in the queue with a wait, then sent again on a later poll', function () use ($agent, $tally, $inv) {
    Database::insert('payments', ['id' => tsUuid('pay-7'), 'tenant_id' => TS_TENANT_A, 'order_id' => $inv['INV-0']['orderId'], 'retailer_id' => TS_R1,
        'amount' => '30.00', 'method' => 'CASH', 'paid_on' => '2026-11-11 09:30:00', 'created_at' => '2026-11-11 09:30:00']);
    $settings = TallySyncSettings::forTenant(TS_TENANT_A);
    $poll = TallySyncQueue::poll($agent, $settings, ['reachable' => true], 25);
    same(1, count($poll['jobs']), 'handed out');
    $out = TallySyncQueue::recordResults($agent, [['jobId' => $poll['jobs'][0]['id'], 'leaseToken' => $poll['jobs'][0]['leaseToken'], 'transport' => 'ERROR', 'error' => 'ECONNREFUSED 127.0.0.1:9000']]);
    same('PENDING', $out[0]['status'], 'requeued');
    $job = jobFor('RECEIPT', tsUuid('pay-7'));
    same('TALLY_UNREACHABLE', $job['error_code'], 'code');
    ok($job['next_attempt_at'] > gmdate('Y-m-d H:i:s'), 'waits before the next try');
    same([], TallySyncQueue::poll($agent, $settings, ['reachable' => true], 25)['jobs'], 'not handed out again at once');
    Database::run("UPDATE tally_sync_jobs SET next_attempt_at = '2000-01-01 00:00:00' WHERE id = :id", ['id' => $job['id']]);
    tsDrain($agent, $tally);
    $job = jobFor('RECEIPT', tsUuid('pay-7'));
    same(['SYNCED', 2], [$job['status'], (int) $job['attempts']], 'synced on the second attempt');
});

check('lost answer: an expired hand-out is re-queued; the late answer still counts; a re-send updates, never duplicates', function () use ($agent, $tally, $inv) {
    Database::insert('payments', ['id' => tsUuid('pay-8'), 'tenant_id' => TS_TENANT_A, 'order_id' => $inv['INV-0']['orderId'], 'retailer_id' => TS_R1,
        'amount' => '40.00', 'method' => 'CASH', 'paid_on' => '2026-11-11 10:00:00', 'created_at' => '2026-11-11 10:00:00']);
    $settings = TallySyncSettings::forTenant(TS_TENANT_A);
    $first = TallySyncQueue::poll($agent, $settings, ['reachable' => true], 25)['jobs'][0];
    $answer = $tally->handle($first['xml']); // Tally created it; the answer never reached SADMS
    Database::run("UPDATE tally_sync_jobs SET lease_expires_at = '2000-01-01 00:00:00' WHERE id = :id", ['id' => $first['id']]);
    TallySyncQueue::planNow(TS_TENANT_A, $settings);
    same('PENDING', jobFor('RECEIPT', tsUuid('pay-8'))['status'], 'expired hand-out re-queued');
    same('SYNCED', TallySyncQueue::recordResults($agent, [['jobId' => $first['id'], 'leaseToken' => $first['leaseToken'], 'transport' => 'OK', 'response' => $answer]])[0]['status'], 'late answer accepted');
    same('IGNORED', TallySyncQueue::recordResults($agent, [['jobId' => $first['id'], 'leaseToken' => $first['leaseToken'], 'transport' => 'OK', 'response' => $answer]])[0]['status'], 'duplicate answer ignored');
    same('IGNORED', TallySyncQueue::recordResults($agent, [['jobId' => $first['id'], 'leaseToken' => str_repeat('0', 64), 'transport' => 'OK', 'response' => $answer]])[0]['status'], 'wrong token ignored');
    // Same XML again (e.g. a second hand-out after a crash): TallyPrime alters the voucher it has.
    same('SYNCED', TallyXml::classify('VOUCHER', $tally->handle($first['xml']))['status'], 'second copy accepted as an update');
    same(1, count(array_filter($tally->vouchers, fn (array $v): bool => $v['number'] === jobFor('RECEIPT', tsUuid('pay-8'))['voucher_number'])), 'one voucher in Tally');
});

/** A new invoice for 1 × SAMPLE ITEM D at 5 % on 11 Nov (India time), handed to the agent; TallyPrime takes it but its answer never reaches SADMS. */
function tsLostAnswerInvoice(array $agent, TsFakeTally $tally, string $number, string $issuedUtc): array
{
    $n = tsInvoice(TS_TENANT_A, $number, TS_R1, TS_A1, $issuedUtc, false,
        [['product' => 'ITEMD', 'quantity' => '1.000', 'unit_price' => '70.00', 'tax_rate' => '5.00', 'taxable_amount' => '70.00', 'cgst_amount' => '1.75', 'sgst_amount' => '1.75']]);
    $handed = TallySyncQueue::poll($agent, TallySyncSettings::forTenant(TS_TENANT_A), ['reachable' => true], 25)['jobs'];
    same(['SALES_INVOICE'], array_column($handed, 'type'), "$number handed to the agent");
    $answer = $tally->handle($handed[0]['xml']);
    ok(isset($tally->vouchers['SADMS-INV-' . $n['invoiceId']]), "$number is in Tally");
    Database::run("UPDATE tally_sync_jobs SET lease_expires_at = '2000-01-01 00:00:00' WHERE id = :id", ['id' => $handed[0]['id']]); // 15 minutes pass

    return $n + ['handed' => $handed[0], 'answer' => $answer];
}

check('lost answer, then the order cancelled before the re-send: never "not sent" — needs attention to check Tally; nothing guessed or sent', function () use ($agent, $tally) {
    $n = tsLostAnswerInvoice($agent, $tally, 'INV-21', '2026-11-11 06:00:00');
    Database::run("UPDATE orders SET status = 'CANCELLED', cancel_reason = 'Customer refused' WHERE id = :id", ['id' => $n['orderId']]);
    $settings = TallySyncSettings::forTenant(TS_TENANT_A);
    TallySyncQueue::planNow(TS_TENANT_A, $settings);
    $job = jobFor('SALES_INVOICE', $n['invoiceId']);
    same(['FAILED', 'CHECK_IN_TALLY', 1], [$job['status'], $job['error_code'], (int) $job['attempts']], 'needs attention, not skipped');
    ok(str_contains((string) $job['status_reason'], 'The order was cancelled in SADMS after this invoice was handed to the agent, so it may already be in Tally. '
        . 'Check whether Sales voucher INV-21 dated 11 Nov 2026 is in Tally; if it is, cancel it there.'), 'names the voucher: ' . $job['status_reason']);
    ok(str_contains((string) $job['status_reason'], 'handled outside the agent (Skip)'), 'says how to close it');
    same('CHECK_IN_TALLY', TallySyncQueue::list(TS_TENANT_A, 'FAILED', 'INVOICES', 'INV-21', 1)['items'][0]['errorCode'], 'listed under needs attention');

    same([], tsDrain($agent, $tally), 'later polls send nothing');
    same(['FAILED', 'CHECK_IN_TALLY'], [jobFor('SALES_INVOICE', $n['invoiceId'])['status'], jobFor('SALES_INVOICE', $n['invoiceId'])['error_code']], 'later plans do not skip it');
    ok(jobFor('SALES_INVOICE_CANCEL', $n['invoiceId']) === null, 'no cancellation for a voucher not known to be in Tally');
    TallySyncQueue::retry(TS_TENANT_A, $job['id'], TS_ADMIN_A);
    same([], tsDrain($agent, $tally), 'Retry cannot send it');
    same(['FAILED', 'CHECK_IN_TALLY'], [jobFor('SALES_INVOICE', $n['invoiceId'])['status'], jobFor('SALES_INVOICE', $n['invoiceId'])['error_code']], 'back to check in Tally');

    $tally->vouchers['SADMS-INV-' . $n['invoiceId']]['cancelled'] = true; // the admin finds it in Tally and cancels it there
    TallySyncQueue::skip(TS_TENANT_A, $job['id'], 'Found in Tally and cancelled there', TS_ADMIN_A);
    TallySyncQueue::planNow(TS_TENANT_A, $settings);
    same(['SKIPPED', 'SKIPPED_BY_ADMIN'], [jobFor('SALES_INVOICE', $n['invoiceId'])['status'], jobFor('SALES_INVOICE', $n['invoiceId'])['error_code']], 'closed by the admin');

    // Control: the same change to an invoice never handed to the agent is still "not sent", as before.
    $never = tsInvoice(TS_TENANT_A, 'INV-20', TS_R1, TS_A1, '2026-11-11 05:00:00', false,
        [['product' => 'ITEMD', 'quantity' => '1.000', 'unit_price' => '70.00', 'tax_rate' => '5.00', 'taxable_amount' => '70.00', 'cgst_amount' => '1.75', 'sgst_amount' => '1.75']]);
    TallySyncQueue::planNow(TS_TENANT_A, $settings);
    Database::run("UPDATE orders SET status = 'CANCELLED' WHERE id = :id", ['id' => $never['orderId']]);
    TallySyncQueue::planNow(TS_TENANT_A, $settings);
    $job = jobFor('SALES_INVOICE', $never['invoiceId']);
    same(['SKIPPED', null, 0, 'The order was cancelled before this invoice reached Tally — not sent.'],
        [$job['status'], $job['error_code'], (int) $job['attempts'], $job['status_reason']], 'never handed out: not sent');
});

check('may be in Tally, other ways: receipt connection broken after TallyPrime took it; re-send refused after a lost answer — reversed: check in Tally', function () use ($agent, $tally, $inv) {
    $settings = TallySyncSettings::forTenant(TS_TENANT_A);
    $receipt = static function (string $key, string $amount, string $at) use ($agent, $settings, $inv): array {
        Database::insert('payments', ['id' => tsUuid($key), 'tenant_id' => TS_TENANT_A, 'order_id' => $inv['INV-0']['orderId'], 'retailer_id' => TS_R1,
            'amount' => $amount, 'method' => 'CASH', 'paid_on' => $at, 'created_at' => $at]);
        $handed = TallySyncQueue::poll($agent, $settings, ['reachable' => true], 25)['jobs'];
        same(['RECEIPT'], array_column($handed, 'type'), "$key handed to the agent");

        return $handed[0];
    };
    $reverse = static fn (string $key) => Database::run("UPDATE payments SET reversed_at = '2026-11-11 15:00:00', reversal_reason = 'Wrong retailer' WHERE id = :id", ['id' => tsUuid($key)]);
    $state = static fn (string $key): array => [jobFor('RECEIPT', tsUuid($key))['status'], jobFor('RECEIPT', tsUuid($key))['error_code']];

    // TallyPrime took it, but the agent's connection gave up first: reported as a transport error, so waiting again.
    $handed = $receipt('pay-10', '60.00', '2026-11-11 12:00:00');
    $tally->handle($handed['xml']);
    TallySyncQueue::recordResults($agent, [['jobId' => $handed['id'], 'leaseToken' => $handed['leaseToken'], 'transport' => 'ERROR', 'error' => 'TallyPrime did not answer within 60 s']]);
    same(['PENDING', 'TALLY_UNREACHABLE'], $state('pay-10'), 'waiting to be sent again');
    $reverse('pay-10');
    TallySyncQueue::planNow(TS_TENANT_A, $settings);
    same(['FAILED', 'CHECK_IN_TALLY'], $state('pay-10'), 'reversed: check in Tally');
    $number = jobFor('RECEIPT', tsUuid('pay-10'))['voucher_number'];
    ok(str_contains((string) jobFor('RECEIPT', tsUuid('pay-10'))['status_reason'], "The payment was reversed in SADMS after this receipt was handed to the agent, so it may already be in Tally. Check whether Receipt voucher $number dated 11 Nov 2026"), 'names the receipt voucher');

    // The first answer lost; the re-send refused (the CA renamed the Cash ledger meanwhile): FAILED, though the first copy is in Tally.
    $handed = $receipt('pay-11', '70.00', '2026-11-11 13:00:00');
    $tally->handle($handed['xml']);
    Database::run("UPDATE tally_sync_jobs SET lease_expires_at = '2000-01-01 00:00:00' WHERE id = :id", ['id' => $handed['id']]);
    unset($tally->ledgers['cash']);
    same(['RECEIPT'], array_column(tsDrain($agent, $tally), 'type'), 'sent again');
    $tally->ledgers['cash'] = 'Cash';
    same(['FAILED', 'TALLY_ERROR', 2], [...$state('pay-11'), (int) jobFor('RECEIPT', tsUuid('pay-11'))['attempts']], 'refused the second time');
    ok(isset($tally->vouchers['SADMS-RCT-' . tsUuid('pay-11')]), 'the first copy is in Tally');
    $reverse('pay-11');
    TallySyncQueue::planNow(TS_TENANT_A, $settings);
    same(['FAILED', 'CHECK_IN_TALLY'], $state('pay-11'), 'reversed: check in Tally, not skipped');

    same([], tsDrain($agent, $tally), 'nothing sent for either');
    foreach (['pay-10', 'pay-11'] as $key) {
        TallySyncQueue::skip(TS_TENANT_A, jobFor('RECEIPT', tsUuid($key))['id'], 'Cancelled in Tally by the CA', TS_ADMIN_A);
    }
});

check('a late answer still settles it: TallyPrime did create it, so it is in Tally — and its cancellation is sent', function () use ($agent, $tally) {
    $n = tsLostAnswerInvoice($agent, $tally, 'INV-22', '2026-11-11 07:00:00'); // the answer waits in the agent's outbox
    Database::run("UPDATE orders SET status = 'CANCELLED', cancel_reason = 'Duplicate order' WHERE id = :id", ['id' => $n['orderId']]);
    TallySyncQueue::planNow(TS_TENANT_A, TallySyncSettings::forTenant(TS_TENANT_A)); // the admin's "Sync now" while the agent is offline
    same('CHECK_IN_TALLY', jobFor('SALES_INVOICE', $n['invoiceId'])['error_code'], 'check in Tally meanwhile');
    $late = ['jobId' => $n['handed']['id'], 'leaseToken' => $n['handed']['leaseToken'], 'transport' => 'OK', 'response' => $n['answer']];
    same('SYNCED', TallySyncQueue::recordResults($agent, [$late])[0]['status'], 'the late answer is accepted');
    same(['SALES_INVOICE_CANCEL'], array_column(tsDrain($agent, $tally), 'type'), 'its cancellation is sent');
    ok($tally->vouchers['SADMS-INV-' . $n['invoiceId']]['cancelled'], 'cancelled in Tally');
    ok(str_contains(sentXml(jobFor('SALES_INVOICE_CANCEL', $n['invoiceId'])), 'Duplicate order'), 'reason in the cancellation');
    same('IGNORED', TallySyncQueue::recordResults($agent, [$late])[0]['status'], 'the same answer again is ignored');
});

check('agent checks: sync off, TallyPrime closed, or the wrong company open — nothing is handed out', function () use ($agent) {
    $settings = TallySyncSettings::forTenant(TS_TENANT_A);
    $off = TallySyncQueue::poll($agent, ['enabled' => false] + $settings, ['reachable' => true], 25);
    same([false, []], [$off['enabled'], $off['jobs']], 'off');
    $closed = TallySyncQueue::poll($agent, $settings, ['reachable' => false], 25);
    ok($closed['jobs'] === [] && str_contains((string) $closed['message'], 'not reachable'), 'Tally closed');
    $wrong = TallySyncQueue::poll($agent, $settings, ['reachable' => true, 'companies' => ['SAMPLE Other Company']], 25);
    ok($wrong['jobs'] === [] && str_contains((string) $wrong['message'], TS_COMPANY), 'wrong company');
});

check('company not open in TallyPrime (refused by Tally): retried later, not failed', function () use ($agent, $inv) {
    Database::insert('payments', ['id' => tsUuid('pay-9'), 'tenant_id' => TS_TENANT_A, 'order_id' => $inv['INV-0']['orderId'], 'retailer_id' => TS_R1,
        'amount' => '50.00', 'method' => 'CASH', 'paid_on' => '2026-11-11 11:00:00', 'created_at' => '2026-11-11 11:00:00']);
    $job = TallySyncQueue::poll($agent, TallySyncSettings::forTenant(TS_TENANT_A), ['reachable' => true], 25)['jobs'][0];
    $other = new TsFakeTally('SAMPLE Another Company');
    $out = TallySyncQueue::recordResults($agent, [['jobId' => $job['id'], 'leaseToken' => $job['leaseToken'], 'transport' => 'OK', 'response' => $other->handle($job['xml'])]]);
    same('PENDING', $out[0]['status'], 'retry');
    same('COMPANY_NOT_OPEN', jobFor('RECEIPT', tsUuid('pay-9'))['error_code'], 'code');
    Database::run("UPDATE tally_sync_jobs SET next_attempt_at = NULL WHERE id = :id", ['id' => $job['id']]);
    tsDrain($agent, $GLOBALS['tally']);
    same('SYNCED', jobFor('RECEIPT', tsUuid('pay-9'))['status'], 'synced once the company is open');
});

// ---- Admin actions ---------------------------------------------------------------------------------------------------
check('admin: retry a blocked invoice (still blocked), then mark it handled outside the agent with a reason', function () use ($agent, $tally, $inv) {
    $id = jobFor('SALES_INVOICE', $inv['INV-7']['invoiceId'])['id'];
    same('PENDING', TallySyncQueue::retry(TS_TENANT_A, $id, TS_ADMIN_A)['status'], 'queued again');
    tsDrain($agent, $tally);
    same('FAILED', jobFor('SALES_INVOICE', $inv['INV-7']['invoiceId'])['status'], 'still blocked');
    throwsHttp(fn () => TallySyncQueue::skip(TS_TENANT_A, $id, 'x', TS_ADMIN_A), 422);
    $skipped = TallySyncQueue::skip(TS_TENANT_A, $id, 'Entered in Tally by the CA', TS_ADMIN_A);
    same('SKIPPED', $skipped['status'], 'skipped');
    ok(str_contains((string) $skipped['statusReason'], 'Entered in Tally by the CA'), 'reason kept');
    throwsHttp(fn () => TallySyncQueue::skip(TS_TENANT_A, $id, 'again please', TS_ADMIN_A), 409);
    ok((int) Database::scalar("SELECT COUNT(*) FROM audit_logs WHERE entity_type = 'tally_sync_job'") >= 2, 'audited');
});
check('admin: "send anyway" an invoice that was given to the CA; it then syncs', function () use ($agent, $tally, $inv) {
    $id = jobFor('SALES_INVOICE', $inv['INV-5']['invoiceId'])['id'];
    TallySyncQueue::retry(TS_TENANT_A, $id, TS_ADMIN_A);
    tsDrain($agent, $tally);
    same('SYNCED', jobFor('SALES_INVOICE', $inv['INV-5']['invoiceId'])['status'], 'synced');
});
check('admin: map a party to another Tally name; clashes refused; ledgers cannot be renamed here', function () use ($agent, $tally) {
    $settings = TallySyncSettings::forTenant(TS_TENANT_A);
    $party = jobFor('PARTY', TS_R3);
    throwsHttp(fn () => TallySyncQueue::rename(TS_TENANT_A, $party['id'], 'SAMPLE HUBLI CASTORS', TS_ADMIN_A, $settings), 422);
    throwsHttp(fn () => TallySyncQueue::rename(TS_TENANT_A, $party['id'], 'cash', TS_ADMIN_A, $settings), 422);
    throwsHttp(fn () => TallySyncQueue::rename(TS_TENANT_A, jobFor('LEDGER', 'CGST')['id'], 'Output CGST', TS_ADMIN_A, $settings), 422);
    $renamed = TallySyncQueue::rename(TS_TENANT_A, $party['id'], 'SAMPLE C&C STORE (PUNE)', TS_ADMIN_A, $settings);
    same(['SAMPLE C&C STORE (PUNE)', 'PENDING'], [$renamed['tallyName'], $renamed['status']], 'renamed');
    tsDrain($agent, $tally);
    ok(isset($tally->ledgers['sample c&c store (pune)']), 'new ledger created in Tally');
});
check('settings change: new ledger names are created before the next voucher uses them', function () use ($agent, $tally) {
    tsSettings(['cgstLedger' => 'Output CGST', 'sgstLedger' => 'Output SGST']);
    $n = tsInvoice(TS_TENANT_A, 'INV-8', TS_R1, TS_A1, '2026-11-12 06:00:00', false,
        [['product' => 'ITEMD', 'quantity' => '1.000', 'unit_price' => '60.00', 'tax_rate' => '5.00', 'taxable_amount' => '60.00', 'cgst_amount' => '1.50', 'sgst_amount' => '1.50']]);
    tsDrain($agent, $tally);
    same('SYNCED', jobFor('SALES_INVOICE', $n['invoiceId'])['status'], 'synced');
    same(['SAMPLE GANESH TRADERS' => '-63.00', 'Output CGST' => '1.50', 'Output SGST' => '1.50'], ledgerAmounts(dom(sentXml(jobFor('SALES_INVOICE', $n['invoiceId'])))), 'new names used');
    ok(isset($tally->ledgers['output cgst'], $tally->ledgers['output sgst']), 'created in Tally first');
});
check('settings: a ledger name already used by a party is refused', function () {
    $e = throwsHttp(fn () => TallySyncSettings::save(TS_TENANT_A, ['bankLedger' => 'SAMPLE HUBLI CASTORS']), 422);
    ok(isset($e->details['bankLedger']), 'bank ledger clash');
});

// ---- Masters not created by SADMS, tenant isolation -------------------------------------------------------------------
check('tenant B with "create masters" off: masters skipped, its invoice syncs against existing Tally masters; no tenant A data', function () use ($inv) {
    tsSetAdmin(TS_TENANT_B);
    TallySyncSettings::save(TS_TENANT_B, ['enabled' => true, 'companyName' => 'SAMPLE Distributor B', 'syncFromDate' => '2026-11-01', 'createMasters' => false]);
    $agentB = TallyAgentTokens::authenticate(TallyAgentTokens::create(TS_TENANT_B, 'B PC', TS_ADMIN_B)['token']);
    $tallyB = new TsFakeTally('SAMPLE Distributor B');
    $tallyB->ledgers += ['sample other tenant shop' => 'SAMPLE OTHER TENANT SHOP', 'sales' => 'Sales', 'cgst' => 'CGST', 'sgst' => 'SGST'];
    $tallyB->units['nos'] = 'NOS';
    $tallyB->items['sample b item'] = 'NOS';
    $sent = tsDrain($agentB, $tallyB);
    same(['SALES_INVOICE'], array_column($sent, 'type'), 'only the voucher is sent');
    same('SYNCED', jobFor('SALES_INVOICE', $inv['INV-B1']['invoiceId'], TS_TENANT_B)['status'], 'synced');
    same(['SKIPPED'], array_column(Database::select("SELECT DISTINCT status FROM tally_sync_jobs WHERE tenant_id = :t AND entity_type IN ('UNIT','LEDGER','STOCK_ITEM','PARTY')", ['t' => TS_TENANT_B]), 'status'), 'masters skipped');
    foreach ($sent as $job) {
        ok(!str_contains($job['xml'], 'SAMPLE GANESH') && !str_contains($job['xml'], TS_COMPANY), 'tenant A data leaked');
    }
    tsSetAdmin();
});
check('"create masters" switched off after a party was queued: the party is not sent; the invoice posts to the existing ledger', function () use ($agent, $tally) {
    $r5 = tsUuid('retailer-5');
    Database::insert('retailers', ['id' => $r5, 'tenant_id' => TS_TENANT_A, 'code' => 'R005', 'shop_name' => 'SAMPLE NEW PARTY', 'gstin' => null]);
    $n = tsInvoice(TS_TENANT_A, 'INV-9', $r5, null, '2026-11-13 06:00:00', false,
        [['product' => 'ITEMD', 'quantity' => '1.000', 'unit_price' => '40.00', 'tax_rate' => '5.00', 'taxable_amount' => '40.00', 'cgst_amount' => '1.00', 'sgst_amount' => '1.00']]);
    TallySyncQueue::planNow(TS_TENANT_A, TallySyncSettings::forTenant(TS_TENANT_A));
    same('PENDING', jobFor('PARTY', $r5)['status'], 'queued while on');
    tsSettings(['createMasters' => false]);
    $tally->ledgers['sample new party'] = 'SAMPLE NEW PARTY'; // the CA keeps this party in Tally already
    $sent = tsDrain($agent, $tally);
    same(['SALES_INVOICE'], array_column($sent, 'type'), 'only the invoice is sent');
    same('SKIPPED', jobFor('PARTY', $r5)['status'], 'party not sent');
    same('SYNCED', jobFor('SALES_INVOICE', $n['invoiceId'])['status'], 'invoice synced');
    tsSettings(['createMasters' => true]);
});
check('tenant isolation: a tenant B admin cannot see, retry or skip a tenant A job', function () use ($inv) {
    $id = jobFor('SALES_INVOICE', $inv['INV-2']['invoiceId'])['id'];
    throwsHttp(fn () => TallySyncQueue::detail(TS_TENANT_B, $id, null), 404);
    throwsHttp(fn () => TallySyncQueue::retry(TS_TENANT_B, $id, TS_ADMIN_B), 404);
    throwsHttp(fn () => TallySyncQueue::skip(TS_TENANT_B, $id, 'not mine', TS_ADMIN_B), 404);
    same(0, TallySyncQueue::list(TS_TENANT_B, null, 'INVOICES', 'INV-2', 1)['total'], 'list');
});

// ---- Tokens, status, list --------------------------------------------------------------------------------------------
check('tokens: shown once, stored hashed, revocable; malformed and revoked tokens refused', function () {
    $created = TallyAgentTokens::create(TS_TENANT_A, 'Spare PC', TS_ADMIN_A);
    ok(preg_match('/^tly_[0-9a-f]{40}$/', $created['token']) === 1, 'format');
    same(0, (int) Database::scalar('SELECT COUNT(*) FROM tally_agent_tokens WHERE token_sha256 = :t', ['t' => $created['token']]), 'raw token never stored');
    same('…' . substr($created['token'], -4), $created['agent']['tokenHint'], 'hint');
    same($created['agent']['id'], TallyAgentTokens::authenticate($created['token'])['id'], 'authenticates');
    TallyAgentTokens::revoke(TS_TENANT_A, $created['agent']['id'], TS_ADMIN_A);
    same('AGENT_TOKEN_INVALID', throwsHttp(fn () => TallyAgentTokens::authenticate($created['token']), 401)->errorCode, 'revoked');
    throwsHttp(fn () => TallyAgentTokens::authenticate('tly_nothex'), 401);
    throwsHttp(fn () => TallyAgentTokens::authenticate(null), 401);
    throwsHttp(fn () => TallyAgentTokens::revoke(TS_TENANT_B, $created['agent']['id'], TS_ADMIN_B), 404);
});
check('status: counts by type, last synced, agent heartbeat with Tally status', function () use ($agent) {
    TallyAgentTokens::heartbeat($agent, ['version' => '1.0.0', 'hostname' => 'OFFICE-PC'], ['reachable' => true, 'banner' => 'TallyPrime Server is Running', 'companies' => [TS_COMPANY]], '10.0.0.5');
    $s = TallySyncQueue::summary(TS_TENANT_A);
    ok($s['counts']['SYNCED'] > 30, 'synced count');
    same(0, $s['counts']['FAILED'], 'nothing failed');
    $office = array_values(array_filter($s['agents'], fn (array $a): bool => $a['name'] === 'Office Tally PC'))[0];
    same([true, '1.0.0', 'OFFICE-PC', true], [$office['online'], $office['agentVersion'], $office['agentHost'], $office['tally']['reachable']], 'heartbeat');
    ok($s['lastSynced'] !== null, 'last synced');
});
check('list: filter by status and type, search, waiting-for shown; detail includes what was sent and the answer', function () use ($inv) {
    $list = TallySyncQueue::list(TS_TENANT_A, 'SYNCED', 'RECEIPTS', null, 1);
    ok($list['total'] >= 5 && count(array_unique(array_column($list['items'], 'type'))) === 1, 'filtered');
    same(1, TallySyncQueue::list(TS_TENANT_A, null, null, 'INV-2', 1)['total'] >= 1 ? 1 : 0, 'search');
    $detail = TallySyncQueue::detail(TS_TENANT_A, jobFor('SALES_INVOICE', $inv['INV-2']['invoiceId'])['id'], TallySyncSettings::forTenant(TS_TENANT_A));
    ok(str_contains((string) $detail['request'], 'SADMS-INV-') && str_contains((string) $detail['response'], '<CREATED>1</CREATED>'), 'request and answer kept');
    ok(count($detail['dependsOn']) >= 3, 'dependencies listed');
    throwsHttp(fn () => TallySyncQueue::list(TS_TENANT_A, 'BOGUS', null, null, 1), 422);
});

check('start date: a voucher already handed to the agent is never skipped by it; one given to the CA meanwhile stays out when the date moves back', function () use ($agent, $tally) {
    $line = ['product' => 'ITEMD', 'quantity' => '1.000', 'unit_price' => '100.00', 'tax_rate' => '5.00', 'taxable_amount' => '100.00',
        'cgst_amount' => '2.50', 'sgst_amount' => '2.50'];
    $a = tsInvoice(TS_TENANT_A, 'INV-31', TS_R1, TS_A1, '2026-11-11 06:00:00', false, [$line]);
    $b = tsInvoice(TS_TENANT_A, 'INV-32', TS_R1, TS_A1, '2026-11-12 06:00:00', false, [$line]);
    TallySyncQueue::planNow(TS_TENANT_A, TallySyncSettings::forTenant(TS_TENANT_A));
    // INV-32 was handed to the agent once and the answer never came back: it may be in Tally already.
    Database::run('UPDATE tally_sync_jobs SET attempts = 1 WHERE id = :id', ['id' => jobFor('SALES_INVOICE', $b['invoiceId'])['id']]);

    TallySyncSettings::save(TS_TENANT_A, ['syncFromDate' => '2026-11-13']);
    TallySyncQueue::planNow(TS_TENANT_A, TallySyncSettings::forTenant(TS_TENANT_A));
    same('BEFORE_START_DATE', jobFor('SALES_INVOICE', $a['invoiceId'])['error_code'], 'never handed out: skipped');
    same('PENDING', jobFor('SALES_INVOICE', $b['invoiceId'])['status'], 'handed out before: left to finish');

    Database::insert('ca_export_batch_invoices', ['batch_id' => tsUuid('batch-1'), 'tenant_id' => TS_TENANT_A, 'invoice_id' => $a['invoiceId'], 'invoice_number' => 'INV-31']);
    tsSettings(); // start date back to 1 Nov
    TallySyncQueue::planNow(TS_TENANT_A, TallySyncSettings::forTenant(TS_TENANT_A));
    $job = jobFor('SALES_INVOICE', $a['invoiceId']);
    same(['SKIPPED', 'IN_CA_EXPORT'], [$job['status'], $job['error_code']], 'given to the CA while skipped: stays out');
    ok(str_contains((string) $job['status_reason'], 'B0001'), 'names the CA batch');
    tsDrain($agent, $tally);
    same('SYNCED', jobFor('SALES_INVOICE', $b['invoiceId'])['status'], 'the handed-out one completes');
});

// ---- Real HTTP ------------------------------------------------------------------------------------------------------
const TS_PORT = 8153;
$server = proc_open(sprintf('exec php -S 127.0.0.1:%d %s', TS_PORT, escapeshellarg(__DIR__ . '/test_tally_sync_router.php')),
    [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
for ($i = 0; $i < 50 && @fsockopen('127.0.0.1', TS_PORT) === false; $i++) {
    usleep(100000);
}

/** @return array{0:int,1:mixed,2:string} status, decoded JSON (or null), raw body */
function http(string $method, string $path, array $headers = [], ?array $body = null): array
{
    $ch = curl_init('http://127.0.0.1:' . TS_PORT . '/api/v1' . $path);
    $h = ['Content-Type: application/json'];
    foreach ($headers as $k => $v) {
        $h[] = "$k: $v";
    }
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $h, CURLOPT_TIMEOUT => 20]);
    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
    }
    $raw = (string) curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    return [$status, json_decode($raw, true), $raw];
}

$token = TallyAgentTokens::create(TS_TENANT_A, 'HTTP PC', TS_ADMIN_A)['token'];
$someJob = jobFor('SALES_INVOICE', $inv['INV-2']['invoiceId'])['id'];
$adminRoutes = [['GET', '/tally-sync/status'], ['PATCH', '/tally-sync/settings'], ['POST', '/tally-sync/plan'], ['GET', '/tally-sync/test-file.xml'],
    ['GET', '/tally-sync/jobs'], ['POST', '/tally-sync/jobs/retry-failed'], ['GET', "/tally-sync/jobs/$someJob"], ['POST', "/tally-sync/jobs/$someJob/retry"],
    ['POST', "/tally-sync/jobs/$someJob/skip"], ['PATCH', "/tally-sync/jobs/$someJob/tally-name"], ['POST', '/tally-sync/agent-tokens'],
    ['POST', '/tally-sync/agent-tokens/' . tsUuid('nope') . '/revoke']];

check('http: agent routes refuse a missing, malformed or revoked token (401) — and a user session is not a token', function () {
    same(401, http('POST', '/tally-agent/poll', [], ['tally' => ['reachable' => true]])[0], 'no token');
    same('AGENT_TOKEN_INVALID', http('POST', '/tally-agent/poll', ['Authorization' => 'Bearer tly_123'], [])[1]['error']['code'], 'malformed');
    same(401, http('POST', '/tally-agent/results', ['X-Test-Role' => 'SUPER_ADMIN', 'X-Test-Tenant' => TS_TENANT_A], ['results' => []])[0], 'admin session');
});
check('http: agent polls with its token and reports answers', function () use ($token) {
    [$status, $body] = http('POST', '/tally-agent/poll', ['Authorization' => "Bearer $token"],
        ['agent' => ['version' => '1.0.0', 'hostname' => 'HTTP-PC'], 'tally' => ['reachable' => true, 'companies' => [TS_COMPANY]], 'capacity' => 5]);
    same(200, $status, 'poll');
    same([TS_COMPANY, 60, '1.0.0', true], [$body['data']['companyName'], $body['data']['pollSeconds'], $body['data']['minAgentVersion'], $body['data']['enabled']], 'poll body');
    ok(is_array($body['data']['jobs']), 'jobs array');
    [$status, $body] = http('POST', '/tally-agent/results', ['Authorization' => "Bearer $token"],
        ['results' => [['jobId' => tsUuid('nope'), 'leaseToken' => 'x', 'transport' => 'OK', 'response' => '<RESPONSE/>']]]);
    same([200, 'IGNORED'], [$status, $body['data']['outcomes'][0]['status']], 'results');
    same(422, http('POST', '/tally-agent/results', ['Authorization' => "Bearer $token"], ['results' => 'nope'])[0], 'bad body');
    same('HTTP-PC', Database::scalar("SELECT agent_host FROM tally_agent_tokens WHERE name = 'HTTP PC'"), 'heartbeat recorded');
});
check('http: every admin route refuses an anonymous request (401) and Sales Executive / Retailer / Driver (403)', function () use ($adminRoutes) {
    foreach ($adminRoutes as [$m, $p]) {
        same(401, http($m, $p)[0], "$m $p anonymous");
        foreach (['SALES_EXECUTIVE', 'RETAILER', 'DRIVER'] as $role) {
            same(403, http($m, $p, ['X-Test-Role' => $role, 'X-Test-Tenant' => TS_TENANT_A], [])[0], "$m $p $role");
        }
    }
});
check('http: an agent token does not open admin routes', function () use ($token) {
    same(401, http('GET', '/tally-sync/status', ['Authorization' => "Bearer $token"])[0], 'status');
});
check('http: Super Admin reads status, a job, the test file; tenant B admin gets 404 for a tenant A job', function () use ($someJob) {
    $admin = ['X-Test-Role' => 'SUPER_ADMIN', 'X-Test-Tenant' => TS_TENANT_A, 'X-Test-User' => TS_ADMIN_A];
    [$status, $body] = http('GET', '/tally-sync/status', $admin);
    same(200, $status, 'status');
    ok(isset($body['data']['settings'], $body['data']['counts'], $body['data']['agents']), 'status body');
    same(200, http('GET', "/tally-sync/jobs/$someJob", $admin)[0], 'job');
    [$status, , $raw] = http('GET', '/tally-sync/test-file.xml?kind=vouchers', $admin);
    ok($status === 200 && str_contains($raw, '<REPORTNAME>Vouchers</REPORTNAME>'), 'test file');
    same(404, http('GET', "/tally-sync/jobs/$someJob", ['X-Test-Role' => 'SUPER_ADMIN', 'X-Test-Tenant' => TS_TENANT_B, 'X-Test-User' => TS_ADMIN_B])[0], 'other tenant');
    same(422, http('PATCH', '/tally-sync/settings', $admin, ['invoiceMode' => 'BOTH'])[0], 'validation');
    [$status, $body] = http('POST', '/tally-sync/agent-tokens', $admin, ['name' => 'Second PC']);
    ok($status === 201 && str_starts_with($body['data']['token'], 'tly_'), 'token created over HTTP');
});

proc_terminate($server);
echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
