<?php declare(strict_types=1);

namespace App\Domain;

use App\Core\Database;
use App\Support\Gst;
use App\Support\Money;

/**
 * Builds the TallyPrime XML for one sync job, from what SADMS stored — READ-ONLY.
 *
 * Values are the frozen ones: invoice header and order_items as issued (OrderService::raiseInvoice()), credit notes and
 * their lines as issued (CreditNoteService::issue()), payments and refunds as recorded. Buyer details and the invoice
 * date come from the issue-time snapshot when the invoice has one (InvoiceIssueSnapshot), exactly as the PDF and the
 * CA export use them; a legacy invoice falls back to the current retailer record. Nothing is recalculated: a document
 * whose lines do not add up to its stored header is blocked (TallyBlocked), never "corrected".
 *
 * Every voucher is checked to balance (Tally rejects one whose debits and credits differ by a paisa) before it can be
 * sent. Masters are create-if-missing (ACTION="Create" + IMPORTDUPS=@@DUPIGNORE): a party ledger or stock item the CA
 * already keeps in Tally is never overwritten.
 *
 * Idempotency: every voucher carries REMOTEID="SADMS-<kind>-<sadms id>". TallyPrime keys the voucher by it, so sending
 * the same voucher again (an answer lost on the way back) updates the one it has instead of creating a duplicate.
 */
final class TallyDocuments
{
    private const INVOICE_VIEW = 'Invoice Voucher View';
    private const ACCOUNTING_VIEW = 'Accounting Voucher View';

    /** Voucher jobs whose cancellation is a separate job: base type => cancel type. */
    public const CANCEL_OF = [
        'SALES_INVOICE' => 'SALES_INVOICE_CANCEL',
        'CREDIT_NOTE' => 'CREDIT_NOTE_CANCEL',
        'RECEIPT' => 'RECEIPT_CANCEL',
        'REFUND' => 'REFUND_CANCEL',
    ];

    /**
     * The Tally objects for one job (without the envelope), which import report they belong to, and details to keep
     * with the job (the voucher type used, for a later cancellation).
     *
     * @return array{report:'All Masters'|'Vouchers',objects:string,category:'MASTER'|'VOUCHER'|'CANCEL',meta:array<string,mixed>}
     * @throws TallyBlocked when the stored data cannot be sent as it stands
     */
    public static function build(array $job, array $settings): array
    {
        return match ((string) $job['entity_type']) {
            'UNIT' => self::unit($job, $settings),
            'LEDGER' => self::ledger($job, $settings),
            'PARTY' => self::party($job, $settings),
            'STOCK_ITEM' => self::stockItem($job, $settings),
            'SALES_INVOICE' => self::salesInvoice($job, $settings),
            'CREDIT_NOTE' => self::creditNote($job, $settings),
            'RECEIPT' => self::receipt($job, $settings),
            'REFUND' => self::refund($job, $settings),
            'SALES_INVOICE_CANCEL', 'CREDIT_NOTE_CANCEL', 'RECEIPT_CANCEL', 'REFUND_CANCEL' => self::cancel($job, $settings),
            default => throw new TallyBlocked('UNKNOWN_JOB', 'Unknown sync job type ' . $job['entity_type'] . '.'),
        };
    }

    /** The complete request TallyPrime receives for built objects (one job's, or several of the same report). */
    public static function envelope(string $report, string $objects, array $settings): string
    {
        return TallyXml::importEnvelope($report, (string) $settings['companyName'], $objects, $report === 'All Masters');
    }

    // ---- Masters -------------------------------------------------------------------------------------------------

    private static function unit(array $job, array $settings): array
    {
        $code = (string) $job['entity_key'];
        $meta = self::meta($job);
        $object = '<UNIT NAME="' . TallyXml::esc($code) . '" ACTION="Create">'
            . '<NAME>' . TallyXml::esc($code) . '</NAME>'
            . TallyXml::tag('ORIGINALNAME', (string) ($meta['formalName'] ?? $code))
            . '<ISSIMPLEUNIT>Yes</ISSIMPLEUNIT>'
            . '<DECIMALPLACES>' . max(0, min(4, (int) ($meta['decimals'] ?? 0))) . '</DECIMALPLACES>'
            . '</UNIT>';

        return self::master($settings, $object);
    }

    private static function ledger(array $job, array $settings): array
    {
        $name = (string) $job['tally_name'];
        $role = (string) (self::meta($job)['role'] ?? '');
        $body = match ($role) {
            'SALES' => '<PARENT>Sales Accounts</PARENT><AFFECTSSTOCK>' . ($settings['invoiceMode'] === 'ITEM' ? 'Yes' : 'No') . '</AFFECTSSTOCK>',
            'CGST' => '<PARENT>Duties &amp; Taxes</PARENT><TAXTYPE>GST</TAXTYPE><GSTDUTYHEAD>Central Tax</GSTDUTYHEAD>',
            'SGST' => '<PARENT>Duties &amp; Taxes</PARENT><TAXTYPE>GST</TAXTYPE><GSTDUTYHEAD>State Tax</GSTDUTYHEAD>',
            'IGST' => '<PARENT>Duties &amp; Taxes</PARENT><TAXTYPE>GST</TAXTYPE><GSTDUTYHEAD>Integrated Tax</GSTDUTYHEAD>',
            'CESS' => '<PARENT>Duties &amp; Taxes</PARENT><TAXTYPE>GST</TAXTYPE><GSTDUTYHEAD>Cess</GSTDUTYHEAD>',
            'ROUND_OFF' => '<PARENT>Indirect Expenses</PARENT>',
            'CASH' => '<PARENT>Cash-in-Hand</PARENT>',
            'BANK' => '<PARENT>Bank Accounts</PARENT>',
            default => throw new TallyBlocked('UNKNOWN_LEDGER_ROLE', "Ledger \"$name\" has no known role."),
        };
        $object = '<LEDGER NAME="' . TallyXml::esc($name) . '" ACTION="Create">'
            . '<NAME.LIST TYPE="String"><NAME>' . TallyXml::esc($name) . '</NAME></NAME.LIST>'
            . $body . '<ISBILLWISEON>No</ISBILLWISEON></LEDGER>';

        return self::master($settings, $object);
    }

    private static function party(array $job, array $settings): array
    {
        $tenantId = (string) $job['tenant_id'];
        $r = Database::selectOne(
            'SELECT id, code, shop_name, owner_name, phone, email, gstin, pan FROM retailers WHERE id = :id AND tenant_id = :t',
            ['id' => $job['entity_key'], 't' => $tenantId]);
        if ($r === null) {
            throw new TallyBlocked('PARTY_NOT_FOUND', 'The retailer behind this party is not in this company\'s retailer list.');
        }
        $a = Database::selectOne(
            'SELECT address_line1, address_line2, city, state_code, pincode FROM retailer_addresses
              WHERE retailer_id = :r ORDER BY is_default DESC, created_at ASC, id ASC LIMIT 1', ['r' => $r['id']]);

        $name = (string) $job['tally_name'];
        $gstin = strtoupper(trim((string) $r['gstin']));
        $gstin = $gstin !== '' && Gst::isValidGstin($gstin) ? $gstin : '';
        $state = TallyXml::stateName($gstin !== '' ? substr($gstin, 0, 2) : ($a['state_code'] ?? null));
        $addressLines = array_values(array_filter(array_map(static fn ($v): string => trim((string) $v),
            [$a['address_line1'] ?? null, $a['address_line2'] ?? null, $a['city'] ?? null])));

        $object = '<LEDGER NAME="' . TallyXml::esc($name) . '" ACTION="Create">'
            . '<NAME.LIST TYPE="String"><NAME>' . TallyXml::esc($name) . '</NAME></NAME.LIST>'
            . TallyXml::tag('PARENT', (string) $settings['partyGroup'])
            . '<ISBILLWISEON>Yes</ISBILLWISEON>'
            . '<MAILINGNAME.LIST TYPE="String">' . TallyXml::tag('MAILINGNAME', (string) $r['shop_name']) . '</MAILINGNAME.LIST>'
            . self::addressList('ADDRESS.LIST', 'ADDRESS', $addressLines)
            . '<COUNTRYNAME>India</COUNTRYNAME>'
            . TallyXml::tag('LEDSTATENAME', $state)
            . TallyXml::tag('PINCODE', $a['pincode'] ?? null)
            . ($gstin !== '' ? '<GSTREGISTRATIONTYPE>Regular</GSTREGISTRATIONTYPE>' . TallyXml::tag('PARTYGSTIN', $gstin) : '')
            . TallyXml::tag('INCOMETAXNUMBER', $r['pan'])
            . TallyXml::tag('LEDGERCONTACT', $r['owner_name'])
            . TallyXml::tag('LEDGERPHONE', $r['phone'])
            . TallyXml::tag('EMAIL', $r['email'])
            . '</LEDGER>';

        return self::master($settings, $object);
    }

    private static function stockItem(array $job, array $settings): array
    {
        $p = Database::selectOne(
            'SELECT p.id, p.name, p.sku, p.hsn_code, tr.rate AS tax_rate, tr.cess_rate
               FROM products p LEFT JOIN tax_rates tr ON tr.id = p.tax_rate_id
              WHERE p.id = :id AND p.tenant_id = :t',
            ['id' => $job['entity_key'], 't' => $job['tenant_id']]);
        if ($p === null) {
            throw new TallyBlocked('PRODUCT_NOT_FOUND', 'The product behind this stock item is not in this company\'s product list.');
        }
        $name = (string) $job['tally_name'];
        $unit = (string) (self::meta($job)['unit'] ?? '');
        if ($unit === '') {
            throw new TallyBlocked('UNIT_MISSING', "Stock item \"$name\" has no unit.");
        }

        $gst = '';
        $rate = (string) ($p['tax_rate'] ?? '0');
        if ($settings['itemGstDetails'] === true && Money::compare($rate, '0') > 0) {
            $half = TallySyncSettings::rateLabel(Money::round(Money::div($rate, '2'), 3));
            $full = TallySyncSettings::rateLabel($rate);
            $cess = (string) ($p['cess_rate'] ?? '0');
            $rateRow = static fn (string $head, string $value): string => '<RATEDETAILS.LIST><GSTRATEDUTYHEAD>' . TallyXml::esc($head)
                . '</GSTRATEDUTYHEAD><GSTRATEVALUATIONTYPE>Based on Value</GSTRATEVALUATIONTYPE><GSTRATE>' . $value . '</GSTRATE></RATEDETAILS.LIST>';
            $gst = '<GSTAPPLICABLE>&#4; Applicable</GSTAPPLICABLE><GSTTYPEOFSUPPLY>Goods</GSTTYPEOFSUPPLY>'
                . '<GSTDETAILS.LIST><APPLICABLEFROM>20170701</APPLICABLEFROM><CALCULATIONTYPE>On Value</CALCULATIONTYPE>'
                . TallyXml::tag('HSNCODE', $p['hsn_code'])
                . '<TAXABILITY>Taxable</TAXABILITY>'
                . '<STATEWISEDETAILS.LIST><STATENAME>&#4; Any</STATENAME>'
                . $rateRow('CGST', $half) . $rateRow('SGST/UTGST', $half) . $rateRow('IGST', $full)
                . (Money::compare($cess, '0') > 0 ? $rateRow('Cess', TallySyncSettings::rateLabel($cess)) : '')
                . '</STATEWISEDETAILS.LIST></GSTDETAILS.LIST>';
        }

        $object = '<STOCKITEM NAME="' . TallyXml::esc($name) . '" ACTION="Create">'
            . '<NAME.LIST TYPE="String"><NAME>' . TallyXml::esc($name) . '</NAME></NAME.LIST>'
            . TallyXml::tag('PARENT', (string) $settings['stockGroup'])
            . TallyXml::tag('BASEUNITS', $unit)
            . $gst
            . '</STOCKITEM>';

        return self::master($settings, $object);
    }

    // ---- Vouchers ------------------------------------------------------------------------------------------------

    private static function salesInvoice(array $job, array $settings): array
    {
        $tenantId = (string) $job['tenant_id'];
        $inv = self::loadInvoice($tenantId, (string) $job['entity_key']);
        if ($inv === null) {
            throw new TallyBlocked('INVOICE_NOT_FOUND', 'The invoice is no longer in this company.');
        }
        if ($inv['order_deleted_at'] !== null || in_array($inv['order_status'], ['CANCELLED', 'REJECTED'], true)) {
            throw new TallyBlocked('INVOICE_CANCELLED', 'The order behind this invoice was cancelled before it reached Tally — it is not sent.');
        }
        $lines = Database::select(
            'SELECT oi.id, oi.product_id, oi.product_name, oi.unit_code, oi.quantity, oi.tax_rate, oi.taxable_amount,
                    oi.cgst_amount, oi.sgst_amount, oi.igst_amount, oi.cess_amount
               FROM order_items oi WHERE oi.order_id = :o ORDER BY oi.created_at ASC, oi.id ASC', ['o' => $inv['order_id']]);
        self::checkDocument('invoice', $inv, $lines);

        $buyer = self::buyer($inv);
        $party = self::partyName($tenantId, (string) $inv['retailer_id']);
        $vchType = (string) $settings['salesVoucherType'];
        $number = (string) $inv['invoice_number'];
        $total = (string) $inv['total_amount'];

        $entries = new TallyEntries();
        $entries->ledger('LEDGERENTRIES.LIST', $party, TallyXml::neg($total), true, self::bill('New Ref', $number, TallyXml::neg($total)), debit: true);
        self::itemsOrSalesLedgers($entries, $tenantId, $settings, $lines, false);
        self::taxEntries($entries, $settings, $inv, false);

        $objects = self::voucherObject('SADMS-INV-' . $inv['id'], $vchType, self::INVOICE_VIEW, $entries,
            date: $buyer['date'], number: $number, reference: (string) $inv['order_number'], referenceDate: null,
            header: self::buyerBlock($buyer, $party),
            narration: sprintf('SADMS invoice %s for order %s.', $number, $inv['order_number']),
            invoiceMode: $settings['invoiceMode']);

        return ['report' => 'Vouchers', 'objects' => $objects, 'category' => 'VOUCHER', 'meta' => ['voucherType' => $vchType]];
    }

    private static function creditNote(array $job, array $settings): array
    {
        $tenantId = (string) $job['tenant_id'];
        $cn = Database::selectOne(
            'SELECT cn.id, cn.credit_note_number, cn.status, cn.reason, cn.invoice_id, cn.retailer_id, cn.is_inter_state,
                    cn.taxable_amount, cn.cgst_amount, cn.sgst_amount, cn.igst_amount, cn.cess_amount, cn.round_off,
                    cn.total_amount, cn.finalized_at, cn.created_at
               FROM credit_notes cn WHERE cn.id = :id AND cn.tenant_id = :t', ['id' => $job['entity_key'], 't' => $tenantId]);
        if ($cn === null) {
            throw new TallyBlocked('CREDIT_NOTE_NOT_FOUND', 'The credit note is no longer in this company.');
        }
        if ($cn['status'] !== 'ISSUED') {
            throw new TallyBlocked('CREDIT_NOTE_NOT_ISSUED', 'Only issued credit notes are sent to Tally.');
        }
        $inv = self::loadInvoice($tenantId, (string) $cn['invoice_id']);
        if ($inv === null) {
            throw new TallyBlocked('INVOICE_NOT_FOUND', 'The invoice this credit note is against is not in this company.');
        }
        $lines = Database::select(
            'SELECT cni.id, oi.product_id, oi.product_name, oi.unit_code, cni.quantity, cni.tax_rate, cni.taxable_amount,
                    cni.cgst_amount, cni.sgst_amount, cni.igst_amount, cni.cess_amount
               FROM credit_note_items cni JOIN order_items oi ON oi.id = cni.order_item_id
              WHERE cni.credit_note_id = :id ORDER BY cni.created_at ASC, cni.id ASC', ['id' => $cn['id']]);
        self::checkDocument('credit note', $cn, $lines);

        $buyer = self::buyer($inv);
        $party = self::partyName($tenantId, (string) $cn['retailer_id']);
        $vchType = (string) $settings['creditNoteVoucherType'];
        $number = (string) $cn['credit_note_number'];
        $total = (string) $cn['total_amount'];
        $againstInvoice = self::isSynced($tenantId, 'SALES_INVOICE', (string) $cn['invoice_id']);
        $bill = $againstInvoice ? self::bill('Agst Ref', (string) $inv['invoice_number'], TallyXml::amount($total)) : self::bill('On Account', null, TallyXml::amount($total));

        $entries = new TallyEntries();
        $entries->ledger('LEDGERENTRIES.LIST', $party, TallyXml::amount($total), true, $bill, debit: false);
        self::itemsOrSalesLedgers($entries, $tenantId, $settings, $lines, true);
        self::taxEntries($entries, $settings, $cn, true);

        $objects = self::voucherObject('SADMS-CN-' . $cn['id'], $vchType, self::INVOICE_VIEW, $entries,
            date: InvoiceIssueSnapshot::businessDate((string) ($cn['finalized_at'] ?? $cn['created_at'])),
            number: $number, reference: (string) $inv['invoice_number'], referenceDate: $buyer['date'],
            header: self::buyerBlock($buyer, $party),
            narration: sprintf('SADMS credit note %s against invoice %s.%s', $number, $inv['invoice_number'],
                trim((string) $cn['reason']) !== '' ? ' Reason: ' . trim((string) $cn['reason']) : ''),
            invoiceMode: $settings['invoiceMode']);

        return ['report' => 'Vouchers', 'objects' => $objects, 'category' => 'VOUCHER', 'meta' => ['voucherType' => $vchType, 'againstInvoice' => $againstInvoice]];
    }

    private static function receipt(array $job, array $settings): array
    {
        $tenantId = (string) $job['tenant_id'];
        $p = Database::selectOne(
            'SELECT p.id, p.retailer_id, p.order_id, p.amount, p.method, p.reference, p.paid_on, p.reversed_at,
                    o.order_number, i.id AS invoice_id, i.invoice_number
               FROM payments p
               LEFT JOIN orders o ON o.id = p.order_id AND o.tenant_id = p.tenant_id
               LEFT JOIN invoices i ON i.order_id = p.order_id AND i.tenant_id = p.tenant_id
              WHERE p.id = :id AND p.tenant_id = :t', ['id' => $job['entity_key'], 't' => $tenantId]);
        if ($p === null) {
            throw new TallyBlocked('PAYMENT_NOT_FOUND', 'The payment is no longer in this company.');
        }
        if ($p['reversed_at'] !== null) {
            throw new TallyBlocked('PAYMENT_REVERSED', 'The payment was reversed before it reached Tally — it is not sent.');
        }

        $party = self::partyName($tenantId, (string) $p['retailer_id']);
        $money = TallySyncSettings::moneyLedgerFor($settings, (string) $p['method']);
        $amount = (string) $p['amount'];
        $againstInvoice = $p['invoice_id'] !== null && self::isSynced($tenantId, 'SALES_INVOICE', (string) $p['invoice_id']);
        $bill = $againstInvoice ? self::bill('Agst Ref', (string) $p['invoice_number'], TallyXml::amount($amount)) : self::bill('On Account', null, TallyXml::amount($amount));
        $vchType = (string) $settings['receiptVoucherType'];

        $entries = new TallyEntries();
        $entries->ledger('ALLLEDGERENTRIES.LIST', $party, TallyXml::amount($amount), true, $bill, debit: false);
        $entries->ledger('ALLLEDGERENTRIES.LIST', $money, TallyXml::neg($amount), debit: true);

        $objects = self::voucherObject('SADMS-RCT-' . $p['id'], $vchType, self::ACCOUNTING_VIEW, $entries,
            date: substr((string) $p['paid_on'], 0, 10), number: (string) $job['voucher_number'],
            reference: $p['invoice_number'] !== null ? (string) $p['invoice_number'] : (string) ($p['order_number'] ?? ''), referenceDate: null,
            header: TallyXml::tag('PARTYLEDGERNAME', $party),
            narration: self::moneyNarration('Receipt', $p),
            invoiceMode: null);

        return ['report' => 'Vouchers', 'objects' => $objects, 'category' => 'VOUCHER', 'meta' => ['voucherType' => $vchType, 'againstInvoice' => $againstInvoice]];
    }

    private static function refund(array $job, array $settings): array
    {
        $tenantId = (string) $job['tenant_id'];
        $r = Database::selectOne(
            'SELECT f.id, f.retailer_id, f.order_id, f.amount, f.method, f.reference, f.payout_date, f.corrected_at,
                    o.order_number, i.id AS invoice_id, i.invoice_number
               FROM refunds f
               LEFT JOIN orders o ON o.id = f.order_id AND o.tenant_id = f.tenant_id
               LEFT JOIN invoices i ON i.order_id = f.order_id AND i.tenant_id = f.tenant_id
              WHERE f.id = :id AND f.tenant_id = :t', ['id' => $job['entity_key'], 't' => $tenantId]);
        if ($r === null) {
            throw new TallyBlocked('REFUND_NOT_FOUND', 'The refund is no longer in this company.');
        }
        if ($r['corrected_at'] !== null) {
            throw new TallyBlocked('REFUND_CORRECTED', 'The refund was corrected before it reached Tally — it is not sent.');
        }

        $party = self::partyName($tenantId, (string) $r['retailer_id']);
        $money = TallySyncSettings::moneyLedgerFor($settings, (string) $r['method']);
        $amount = (string) $r['amount'];
        $againstInvoice = $r['invoice_id'] !== null && self::isSynced($tenantId, 'SALES_INVOICE', (string) $r['invoice_id']);
        $bill = $againstInvoice ? self::bill('Agst Ref', (string) $r['invoice_number'], TallyXml::neg($amount)) : self::bill('On Account', null, TallyXml::neg($amount));
        $vchType = (string) $settings['paymentVoucherType'];

        $entries = new TallyEntries();
        $entries->ledger('ALLLEDGERENTRIES.LIST', $party, TallyXml::neg($amount), true, $bill, debit: true);
        $entries->ledger('ALLLEDGERENTRIES.LIST', $money, TallyXml::amount($amount), debit: false);

        $objects = self::voucherObject('SADMS-RFD-' . $r['id'], $vchType, self::ACCOUNTING_VIEW, $entries,
            date: (string) $r['payout_date'], number: (string) $job['voucher_number'],
            reference: $r['invoice_number'] !== null ? (string) $r['invoice_number'] : (string) ($r['order_number'] ?? ''), referenceDate: null,
            header: TallyXml::tag('PARTYLEDGERNAME', $party),
            narration: sprintf('SADMS refund paid to the retailer (%s%s) for order %s.', str_replace('_', ' ', strtolower((string) $r['method'])),
                trim((string) $r['reference']) !== '' ? ', ref ' . trim((string) $r['reference']) : '', $r['order_number'] ?? '—'),
            invoiceMode: null);

        return ['report' => 'Vouchers', 'objects' => $objects, 'category' => 'VOUCHER', 'meta' => ['voucherType' => $vchType, 'againstInvoice' => $againstInvoice]];
    }

    /** Cancel a voucher this sync already created, found by its voucher type, number and date. */
    private static function cancel(array $job, array $settings): array
    {
        $baseType = (string) array_search($job['entity_type'], self::CANCEL_OF, true);
        $original = Database::selectOne(
            'SELECT voucher_number, document_date, meta_json, status FROM tally_sync_jobs
              WHERE tenant_id = :t AND entity_type = :type AND entity_key = :k',
            ['t' => $job['tenant_id'], 'type' => $baseType, 'k' => $job['entity_key']]);
        if ($original === null || $original['status'] !== 'SYNCED') {
            throw new TallyBlocked('NOTHING_TO_CANCEL', 'The original voucher was never created in Tally by this sync.');
        }
        $vchType = self::voucherTypeOf($baseType, $original, $settings);
        $reason = trim((string) (self::meta($job)['reason'] ?? 'Cancelled in SADMS.'));

        $object = '<VOUCHER DATE="' . TallyXml::attrDate((string) $original['document_date']) . '" TAGNAME="Voucher Number" TAGVALUE="'
            . TallyXml::esc((string) $original['voucher_number']) . '" VCHTYPE="' . TallyXml::esc($vchType) . '" ACTION="Cancel">'
            . TallyXml::tag('NARRATION', 'Cancelled by SADMS: ' . $reason)
            . '</VOUCHER>';

        return ['report' => 'Vouchers', 'objects' => $object, 'category' => 'CANCEL', 'meta' => ['voucherType' => $vchType]];
    }

    // ---- Shared pieces -------------------------------------------------------------------------------------------

    /** @return array{report:'All Masters',objects:string,category:'MASTER',meta:array} */
    private static function master(array $settings, string $object): array
    {
        return ['report' => 'All Masters', 'objects' => $object, 'category' => 'MASTER', 'meta' => []];
    }

    /** The invoice with its order, current retailer/address and issue-time snapshot. */
    public static function loadInvoice(string $tenantId, string $invoiceId): ?array
    {
        return Database::selectOne(
            'SELECT i.id, i.order_id, i.retailer_id, i.invoice_number, i.invoice_date, i.is_inter_state, i.place_of_supply,
                    i.taxable_amount, i.cgst_amount, i.sgst_amount, i.igst_amount, i.cess_amount, i.round_off, i.total_amount,
                    o.order_number, o.status AS order_status, o.deleted_at AS order_deleted_at, o.cancel_reason,
                    r.shop_name, r.gstin, ra.address_line1, ra.city, ra.pincode, ra.state_code AS address_state,
                    s.invoice_id AS snap_id, s.party_name AS snap_party_name, s.gstin AS snap_gstin, s.address_line1 AS snap_address_line1,
                    s.city AS snap_city, s.pincode AS snap_pincode, s.state_code AS snap_state, s.invoice_business_date AS snap_date
               FROM invoices i
               JOIN orders o ON o.id = i.order_id AND o.tenant_id = i.tenant_id
               LEFT JOIN retailers r ON r.id = i.retailer_id AND r.tenant_id = i.tenant_id
               LEFT JOIN retailer_addresses ra ON ra.id = o.delivery_address_id AND ra.retailer_id = i.retailer_id
               LEFT JOIN invoice_issue_snapshots s ON s.invoice_id = i.id AND s.tenant_id = i.tenant_id
              WHERE i.id = :id AND i.tenant_id = :t',
            ['id' => $invoiceId, 't' => $tenantId]);
    }

    /** Buyer and invoice date: frozen at issue when a snapshot exists, otherwise (legacy) the current record. */
    public static function buyer(array $inv): array
    {
        $snap = $inv['snap_id'] !== null;
        $gstin = strtoupper(trim((string) ($snap ? $inv['snap_gstin'] : $inv['gstin'])));
        $gstin = $gstin !== '' && Gst::isValidGstin($gstin) ? $gstin : '';
        $stateCode = $snap ? $inv['snap_state'] : $inv['address_state'];
        if (($stateCode === null || trim((string) $stateCode) === '') && $gstin !== '') {
            $stateCode = substr($gstin, 0, 2);
        }

        return [
            'name' => trim((string) ($snap ? $inv['snap_party_name'] : $inv['shop_name'])),
            'gstin' => $gstin,
            'address1' => trim((string) ($snap ? $inv['snap_address_line1'] : $inv['address_line1'])),
            'city' => trim((string) ($snap ? $inv['snap_city'] : $inv['city'])),
            'pincode' => trim((string) ($snap ? $inv['snap_pincode'] : $inv['pincode'])),
            'state' => TallyXml::stateName($stateCode === null ? null : (string) $stateCode),
            'placeOfSupply' => TallyXml::stateName($inv['place_of_supply'] === null ? null : (string) $inv['place_of_supply']),
            'date' => $snap ? (string) $inv['snap_date'] : InvoiceIssueSnapshot::businessDate((string) $inv['invoice_date']),
        ];
    }

    /**
     * Lines must add up to the stored header and the header to its total — the same checks the CA export blocks on.
     *
     * @param list<array<string,mixed>> $lines
     */
    private static function checkDocument(string $what, array $header, array $lines): void
    {
        if ($lines === []) {
            throw new TallyBlocked('NO_LINES', "The $what has no item lines.");
        }
        $interState = (int) $header['is_inter_state'] === 1;
        $sum = ['taxable_amount' => '0', 'cgst_amount' => '0', 'sgst_amount' => '0', 'igst_amount' => '0', 'cess_amount' => '0'];
        foreach ($lines as $line) {
            foreach ($sum as $col => $value) {
                $sum[$col] = Money::add($value, (string) $line[$col]);
            }
            $hasLocal = !Money::isZero((string) $line['cgst_amount']) || !Money::isZero((string) $line['sgst_amount']);
            if (($interState && $hasLocal) || (!$interState && !Money::isZero((string) $line['igst_amount']))) {
                throw new TallyBlocked('TAX_SPLIT_INCONSISTENT', $interState
                    ? "This inter-state $what has CGST/SGST on its lines." : "This intra-state $what has IGST on its lines.");
            }
            if (Money::compare((string) $line['quantity'], '0') <= 0) {
                throw new TallyBlocked('QUANTITY_INVALID', "A line of this $what has no quantity.");
            }
        }
        $mismatched = [];
        foreach ($sum as $col => $value) {
            if (Money::compare(Money::money($value), Money::money((string) $header[$col])) !== 0) {
                $mismatched[] = sprintf('%s lines %s vs header %s', strtoupper(strtok($col, '_')), Money::money($value), Money::money((string) $header[$col]));
            }
        }
        if ($mismatched !== []) {
            throw new TallyBlocked('LINES_DIFFER_FROM_HEADER', "The $what's lines no longer add up to it as issued: " . implode('; ', $mismatched) . '.');
        }
        $headerTotal = Money::money(Money::add((string) $header['taxable_amount'], (string) $header['cgst_amount'], (string) $header['sgst_amount'],
            (string) $header['igst_amount'], (string) $header['cess_amount'], (string) $header['round_off']));
        if (Money::compare($headerTotal, Money::money((string) $header['total_amount'])) !== 0) {
            throw new TallyBlocked('TOTAL_INCONSISTENT', sprintf('Taxable + taxes + round-off = %s, but the %s total is %s.',
                $headerTotal, $what, Money::money((string) $header['total_amount'])));
        }
    }

    /** Item invoices: one inventory line per document line. Accounting invoices: one sales-ledger line per ledger. */
    private static function itemsOrSalesLedgers(TallyEntries $entries, string $tenantId, array $settings, array $lines, bool $isReturn): void
    {
        if ($settings['invoiceMode'] === 'ITEM') {
            foreach ($lines as $line) {
                [$item, $unit] = self::stockItemFor($tenantId, (string) $line['product_id'], (string) $line['product_name']);
                if (strcasecmp(trim((string) $line['unit_code']), $unit) !== 0) {
                    throw new TallyBlocked('UNIT_DIFFERS', sprintf('Line "%s" is in %s but its Tally stock item "%s" was created in %s.',
                        $line['product_name'], $line['unit_code'], $item, $unit));
                }
                $entries->inventory($item, $unit, (string) $line['quantity'], (string) $line['taxable_amount'],
                    TallySyncSettings::salesLedgerFor($settings, (string) $line['tax_rate'], $isReturn), $isReturn);
            }

            return;
        }

        $byLedger = [];
        foreach ($lines as $line) {
            $ledger = TallySyncSettings::salesLedgerFor($settings, (string) $line['tax_rate'], $isReturn);
            $byLedger[$ledger] = Money::add($byLedger[$ledger] ?? '0', (string) $line['taxable_amount']);
        }
        foreach ($byLedger as $ledger => $taxable) {
            if (!Money::isZero($taxable)) {
                $entries->ledger('LEDGERENTRIES.LIST', (string) $ledger, $isReturn ? TallyXml::neg($taxable) : TallyXml::amount($taxable));
            }
        }
    }

    /** CGST/SGST/IGST/cess and round-off from the stored header (credit side for a sale, debit side for a return). */
    private static function taxEntries(TallyEntries $entries, array $settings, array $header, bool $isReturn): void
    {
        foreach (['cgst_amount' => 'cgstLedger', 'sgst_amount' => 'sgstLedger', 'igst_amount' => 'igstLedger', 'cess_amount' => 'cessLedger'] as $col => $key) {
            $value = (string) $header[$col];
            if (!Money::isZero($value)) {
                $entries->ledger('LEDGERENTRIES.LIST', (string) $settings[$key], $isReturn ? TallyXml::neg($value) : TallyXml::amount($value));
            }
        }
        $roundOff = (string) $header['round_off'];
        if (!Money::isZero($roundOff)) {
            $entries->ledger('LEDGERENTRIES.LIST', (string) $settings['roundOffLedger'], $isReturn ? TallyXml::neg($roundOff) : TallyXml::amount($roundOff));
        }
    }

    private static function voucherObject(string $remoteId, string $vchType, string $view, TallyEntries $entries,
        string $date, string $number, string $reference, ?string $referenceDate, string $header, string $narration, ?string $invoiceMode): string
    {
        if (!$entries->balances()) {
            throw new TallyBlocked('UNBALANCED', sprintf('The voucher does not balance (difference %s) — not sent.', $entries->difference()));
        }
        $invoiceTags = $invoiceMode === null ? ''
            : '<ISINVOICE>Yes</ISINVOICE><VCHENTRYMODE>' . ($invoiceMode === 'ITEM' ? 'Item Invoice' : 'Accounting Invoice') . '</VCHENTRYMODE>';

        return '<VOUCHER REMOTEID="' . TallyXml::esc($remoteId) . '" VCHTYPE="' . TallyXml::esc($vchType) . '" ACTION="Create" OBJVIEW="' . $view . '">'
            . '<DATE>' . TallyXml::date($date) . '</DATE>'
            . '<EFFECTIVEDATE>' . TallyXml::date($date) . '</EFFECTIVEDATE>'
            . TallyXml::tag('VOUCHERTYPENAME', $vchType)
            . TallyXml::tag('VOUCHERNUMBER', $number)
            . TallyXml::tag('REFERENCE', $reference)
            . ($referenceDate !== null ? '<REFERENCEDATE>' . TallyXml::date($referenceDate) . '</REFERENCEDATE>' : '')
            . $header
            . TallyXml::tag('NARRATION', $narration)
            . '<PERSISTEDVIEW>' . $view . '</PERSISTEDVIEW>'
            . $invoiceTags
            . "\n" . $entries->xml()
            . '</VOUCHER>';
    }

    private static function buyerBlock(array $buyer, string $partyLedger): string
    {
        $cityLine = trim($buyer['city'] . ($buyer['pincode'] !== '' ? ' - ' . $buyer['pincode'] : ''), ' -');

        return TallyXml::tag('PARTYLEDGERNAME', $partyLedger)
            . TallyXml::tag('PARTYNAME', $buyer['name'] !== '' ? $buyer['name'] : $partyLedger)
            . TallyXml::tag('BASICBUYERNAME', $buyer['name'] !== '' ? $buyer['name'] : $partyLedger)
            . self::addressList('ADDRESS.LIST', 'ADDRESS', array_values(array_filter([$buyer['address1'], $cityLine])))
            . ($buyer['gstin'] !== '' ? '<GSTREGISTRATIONTYPE>Regular</GSTREGISTRATIONTYPE>' . TallyXml::tag('PARTYGSTIN', $buyer['gstin']) : '')
            . TallyXml::tag('PARTYPINCODE', $buyer['pincode'])
            . TallyXml::tag('STATENAME', $buyer['state'])
            . '<COUNTRYOFRESIDENCE>India</COUNTRYOFRESIDENCE>'
            . TallyXml::tag('PLACEOFSUPPLY', $buyer['placeOfSupply']);
    }

    /** @param list<string> $lines */
    private static function addressList(string $listTag, string $lineTag, array $lines): string
    {
        if ($lines === []) {
            return '';
        }

        return "<$listTag TYPE=\"String\">" . implode('', array_map(static fn (string $l): string => "<$lineTag>" . TallyXml::esc($l) . "</$lineTag>", $lines)) . "</$listTag>";
    }

    private static function bill(string $type, ?string $name, string $amount): string
    {
        return '<BILLALLOCATIONS.LIST>' . ($name !== null ? TallyXml::tag('NAME', $name) : '')
            . '<BILLTYPE>' . $type . '</BILLTYPE><AMOUNT>' . $amount . '</AMOUNT></BILLALLOCATIONS.LIST>';
    }

    private static function moneyNarration(string $what, array $p): string
    {
        $method = str_replace('_', ' ', strtolower((string) $p['method']));
        $ref = trim((string) ($p['reference'] ?? ''));

        return sprintf('SADMS %s (%s%s) for order %s%s.', strtolower($what), $method, $ref !== '' ? ', ref ' . $ref : '',
            $p['order_number'] ?? '—', $p['invoice_number'] !== null ? ', invoice ' . $p['invoice_number'] : '');
    }

    private static function partyName(string $tenantId, string $retailerId): string
    {
        $name = Database::scalar("SELECT tally_name FROM tally_sync_jobs WHERE tenant_id = :t AND entity_type = 'PARTY' AND entity_key = :k",
            ['t' => $tenantId, 'k' => $retailerId]);
        if (!is_string($name) || $name === '') {
            throw new TallyBlocked('PARTY_NOT_QUEUED', 'The party ledger for this retailer has not been set up for Tally yet.');
        }

        return $name;
    }

    /** @return array{0:string,1:string} [stock item name, unit] */
    private static function stockItemFor(string $tenantId, string $productId, string $lineName): array
    {
        $row = Database::selectOne("SELECT tally_name, meta_json FROM tally_sync_jobs WHERE tenant_id = :t AND entity_type = 'STOCK_ITEM' AND entity_key = :k",
            ['t' => $tenantId, 'k' => $productId]);
        if ($row === null || (string) $row['tally_name'] === '') {
            throw new TallyBlocked('ITEM_NOT_QUEUED', "The stock item for \"$lineName\" has not been set up for Tally yet.");
        }
        $unit = (string) ((json_decode((string) $row['meta_json'], true) ?: [])['unit'] ?? '');

        return [(string) $row['tally_name'], $unit];
    }

    /** The Tally voucher type a voucher job was sent as (recorded at hand-out), else the one the settings name. */
    public static function voucherTypeOf(string $baseType, array $job, array $settings): string
    {
        return (string) (self::meta($job)['voucherType'] ?? match ($baseType) {
            'SALES_INVOICE' => $settings['salesVoucherType'],
            'CREDIT_NOTE' => $settings['creditNoteVoucherType'],
            'RECEIPT' => $settings['receiptVoucherType'],
            default => $settings['paymentVoucherType'],
        });
    }

    public static function isSynced(string $tenantId, string $type, string $key): bool
    {
        return Database::scalar("SELECT 1 FROM tally_sync_jobs WHERE tenant_id = :t AND entity_type = :type AND entity_key = :k AND status = 'SYNCED'",
            ['t' => $tenantId, 'type' => $type, 'k' => $key]) !== null;
    }

    private static function meta(array $job): array
    {
        return json_decode((string) ($job['meta_json'] ?? ''), true) ?: [];
    }
}
