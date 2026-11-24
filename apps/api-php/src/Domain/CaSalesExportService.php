<?php declare(strict_types=1);

namespace App\Domain;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\Database;
use App\Core\HttpException;
use App\Support\Clock;
use App\Support\Gst;
use App\Support\Money;
use App\Support\Uuid;

/**
 * CA / Tally sales export — which invoices, which values, what is wrong with them, and the batch history.
 *
 * READ-ONLY against every accounting table. Values come from what was frozen when the invoice was issued:
 * the invoice header (invoices.*, written once by OrderService::raiseInvoice()) and the order lines
 * (order_items, a snapshot of name/rate/GST/discount taken when the order was placed and never edited after
 * dispatch — rate changes are only allowed while an order is PENDING). Nothing is recomputed from current
 * product prices or GST rates, and no accounting calculation is changed because some fields are not exported.
 *
 * What is included: every invoice of the signed-in tenant whose invoice date (India business date) falls in
 * the range, at its FULL issued value, whatever its payment status. Payments, pending driver cheques, credit
 * notes and refunds are never read — they cannot alter the sales figures. An invoice whose order was later
 * cancelled/rejected (or deleted) is excluded and listed as excluded. SADMS has no draft invoices: an invoice
 * row exists only once an order is dispatched.
 *
 * Party details and invoice date: an invoice issued since 2026-10-05 carries an issue-time snapshot
 * (InvoiceIssueSnapshot) — its frozen buyer name/GSTIN/address and India business date are exported, the same
 * values its PDF prints. An older (legacy) invoice has no snapshot: the current retailer record and the
 * Asia/Kolkata date of its issuance timestamp are used, and every such invoice is flagged as legacy, plus any
 * demonstrable change since issue. Legacy invoices are never backfilled and never excluded for being legacy.
 */
final class CaSalesExportService
{
    /** Rejected outright above this, never truncated — a silently cut file looks complete. */
    public const MAX_LINES = 20000;

    /** Rows returned for the on-screen preview; the generated file always has every row. */
    public const PREVIEW_ROWS = 300;

    private const MAX_RANGE_DAYS = 366;

    /**
     * Everything the preview screen and the generator need, from one read.
     *
     * @return array<string,mixed>
     */
    public static function prepare(string $from, string $to, ?string $retailerId): array
    {
        $tenantId = Auth::tenantId();
        [$fromUtc, $toUtc] = self::range($from, $to);

        if ($retailerId !== null) {
            $exists = Database::scalar('SELECT COUNT(*) FROM retailers WHERE id = :id AND tenant_id = :t',
                ['id' => $retailerId, 't' => $tenantId]);
            if ((int) $exists === 0) {
                throw HttpException::validation(['retailerId' => ['Choose a retailer from the list.']]);
            }
        }

        $where = 'i.tenant_id = :t AND i.invoice_date >= :from_utc AND i.invoice_date < :to_utc';
        $params = ['t' => $tenantId, 'from_utc' => $fromUtc, 'to_utc' => $toUtc];
        if ($retailerId !== null) {
            $where .= ' AND i.retailer_id = :rid';
            $params['rid'] = $retailerId;
        }

        $lineCount = (int) Database::scalar(
            "SELECT COUNT(*) FROM order_items oi JOIN invoices i ON i.order_id = oi.order_id WHERE $where", $params);
        if ($lineCount > self::MAX_LINES) {
            throw HttpException::businessRule('to', sprintf(
                'This range has %s invoice lines, above the %s-line export limit. Narrow the date range and try again.',
                number_format($lineCount), number_format(self::MAX_LINES)));
        }

        // Tenant is checked on every joined row, not only on invoices — a mis-linked row from another
        // organisation must surface as a missing mapping, never as exported data.
        $invoices = Database::select(
            "SELECT i.id, i.invoice_number, i.invoice_date, i.is_inter_state, i.place_of_supply,
                    i.discount_amount, i.taxable_amount, i.cgst_amount, i.sgst_amount, i.igst_amount, i.cess_amount,
                    i.round_off, i.total_amount,
                    o.id AS order_id, o.order_number, o.status AS order_status, o.deleted_at AS order_deleted_at, o.dispatched_at,
                    o.delivery_address_id,
                    i.retailer_id AS invoice_retailer_id,
                    r.id AS retailer_id, r.shop_name, r.gstin, r.deleted_at AS retailer_deleted_at,
                    ra.id AS address_id, ra.address_line1, ra.city, ra.pincode,
                    ra.created_at AS address_created_at, ra.updated_at AS address_updated_at,
                    s.invoice_id AS snap_invoice_id, s.retailer_id AS snap_retailer_id, s.party_name AS snap_party_name,
                    s.gstin AS snap_gstin, s.address_line1 AS snap_address_line1, s.city AS snap_city, s.pincode AS snap_pincode,
                    s.invoice_business_date AS snap_business_date
               FROM invoices i
               JOIN orders o ON o.id = i.order_id AND o.tenant_id = i.tenant_id
               LEFT JOIN retailers r ON r.id = i.retailer_id AND r.tenant_id = i.tenant_id
               LEFT JOIN retailer_addresses ra ON ra.id = o.delivery_address_id AND ra.retailer_id = i.retailer_id
               LEFT JOIN invoice_issue_snapshots s ON s.invoice_id = i.id AND s.tenant_id = i.tenant_id
              WHERE $where
              ORDER BY i.invoice_date ASC, i.invoice_number ASC",
            $params
        );

        $lines = Database::select(
            "SELECT oi.id, oi.order_id, oi.product_name, oi.hsn_code, oi.unit_code, oi.quantity, oi.unit_price,
                    oi.discount_percent, oi.discount_amount, oi.tax_rate, oi.taxable_amount, oi.cgst_amount, oi.sgst_amount,
                    oi.igst_amount, oi.cess_amount, oi.is_free_item
               FROM order_items oi
               JOIN invoices i ON i.order_id = oi.order_id
              WHERE $where
              ORDER BY oi.order_id, oi.created_at ASC, oi.id ASC",
            $params
        );
        $invoices = array_map([self::class, 'withBuyer'], $invoices);

        $linesByOrder = [];
        foreach ($lines as $line) {
            $linesByOrder[$line['order_id']][] = $line;
        }

        $partyChanges = self::partyChangesById($tenantId, array_values(array_unique(array_filter(array_column($invoices, 'retailer_id')))));

        $included = [];
        $excluded = [];
        $issues = [];

        foreach ($invoices as $invoice) {
            if ($invoice['order_deleted_at'] !== null) {
                $excluded[] = self::exclusion($invoice, 'ORDER_DELETED', 'The order behind this invoice was deleted.');
                continue;
            }
            if (in_array($invoice['order_status'], ['CANCELLED', 'REJECTED'], true)) {
                $excluded[] = self::exclusion($invoice, 'ORDER_' . $invoice['order_status'],
                    'The order behind this invoice was ' . strtolower($invoice['order_status']) . ' — treated as a cancelled invoice.');
                continue;
            }

            $invoiceLines = $linesByOrder[$invoice['order_id']] ?? [];
            foreach (self::validate($invoice, $invoiceLines, $partyChanges[$invoice['retailer_id'] ?? ''] ?? null) as $issue) {
                $issues[] = $issue;
            }
            $included[] = ['invoice' => $invoice, 'lines' => $invoiceLines];
        }

        $rows = [];
        $totals = ['totalInvoiceValue' => '0', 'taxable' => '0', 'cgst' => '0', 'sgst' => '0', 'igst' => '0', 'roundOff' => '0'];
        foreach ($included as $entry) {
            foreach (self::rowsFor($entry['invoice'], $entry['lines']) as $row) {
                $rows[] = $row;
            }
            $inv = $entry['invoice'];
            $totals['totalInvoiceValue'] = Money::add($totals['totalInvoiceValue'], (string) $inv['total_amount']);
            $totals['taxable'] = Money::add($totals['taxable'], (string) $inv['taxable_amount']);
            $totals['cgst'] = Money::add($totals['cgst'], (string) $inv['cgst_amount']);
            $totals['sgst'] = Money::add($totals['sgst'], (string) $inv['sgst_amount']);
            $totals['igst'] = Money::add($totals['igst'], (string) $inv['igst_amount']);
            $totals['roundOff'] = Money::add($totals['roundOff'], (string) $inv['round_off']);
        }
        $totals = array_map(static fn (string $v): string => Money::money($v), $totals);

        return [
            'from' => $from,
            'to' => $to,
            'retailerId' => $retailerId,
            'invoices' => array_map(static fn (array $e): array => [
                'id' => $e['invoice']['id'],
                'invoiceNumber' => $e['invoice']['invoice_number'],
                'totalAmount' => (string) $e['invoice']['total_amount'],
                'taxableAmount' => (string) $e['invoice']['taxable_amount'],
            ], $included),
            'rows' => $rows,
            'issues' => $issues,
            'excluded' => $excluded,
            'overlaps' => self::overlaps($tenantId, array_map(static fn (array $e): string => $e['invoice']['id'], $included)),
            'tallyAgent' => self::tallyAgent($tenantId, array_column(array_column($included, 'invoice'), 'invoice_number', 'id')),
            'totals' => $totals,
        ];
    }

    /** The preview response: the prepared data, trimmed for the screen, plus the column profile. */
    public static function preview(string $from, string $to, ?string $retailerId): array
    {
        $data = self::prepare($from, $to, $retailerId);

        return [
            'profile' => self::profile(),
            'summary' => [
                'invoiceCount' => count($data['invoices']),
                'lineCount' => count($data['rows']),
                'excludedCount' => count($data['excluded']),
                'errorCount' => count(array_filter($data['issues'], static fn (array $i): bool => $i['severity'] === 'error')),
                'warningCount' => count(array_filter($data['issues'], static fn (array $i): bool => $i['severity'] === 'warning')),
                'blockedInvoiceCount' => count(self::blockedInvoiceIds($data['issues'])),
                'totals' => $data['totals'],
            ],
            'rows' => array_map(static fn (array $r): array => $r['cells'], array_slice($data['rows'], 0, self::PREVIEW_ROWS)),
            'rowsTruncated' => count($data['rows']) > self::PREVIEW_ROWS,
            'issues' => $data['issues'],
            'excluded' => $data['excluded'],
            'overlaps' => $data['overlaps'],
            'tallyAgent' => $data['tallyAgent'],
            'notices' => self::notices(),
        ];
    }

    /**
     * Generate a batch: validate, write the workbook, store its exact bytes and the invoice list.
     *
     * Invoices with blocking errors stop generation unless $excludeBlocked is true, in which case they are
     * left out of the file and recorded as excluded in the batch. Overlap with earlier batches is a warning
     * the admin must acknowledge — it is never silently allowed, and never blocked either. The same holds,
     * separately acknowledged, for invoices the Tally agent has already posted into Tally or has queued.
     *
     * @return array<string,mixed> the stored batch, as listed in history
     */
    public static function generate(string $from, string $to, ?string $retailerId, bool $excludeBlocked, bool $acknowledgeOverlap,
        bool $acknowledgeTallyAgent = false): array
    {
        $data = self::prepare($from, $to, $retailerId);

        $blocked = self::blockedInvoiceIds($data['issues']);
        if ($blocked !== [] && !$excludeBlocked) {
            throw HttpException::businessRule('invoices', sprintf(
                '%d invoice(s) have errors that must be resolved before export, or choose to leave them out of this file.', count($blocked)));
        }

        $excluded = $data['excluded'];
        if ($blocked !== []) {
            $blockedSet = array_flip($blocked);
            foreach ($data['invoices'] as $inv) {
                if (isset($blockedSet[$inv['id']])) {
                    $reasons = array_values(array_map(static fn (array $i): string => $i['message'],
                        array_filter($data['issues'], static fn (array $i): bool => $i['invoiceId'] === $inv['id'] && $i['severity'] === 'error')));
                    $excluded[] = ['invoiceId' => $inv['id'], 'invoiceNumber' => $inv['invoiceNumber'], 'code' => 'BLOCKING_ERRORS',
                        'reason' => 'Left out by the admin because of errors: ' . implode(' ', $reasons)];
                }
            }
            $data['invoices'] = array_values(array_filter($data['invoices'], static fn (array $i): bool => !isset($blockedSet[$i['id']])));
            $data['rows'] = array_values(array_filter($data['rows'], static fn (array $r): bool => !isset($blockedSet[$r['invoiceId']])));
            $data['issues'] = array_values(array_filter($data['issues'], static fn (array $i): bool => !isset($blockedSet[$i['invoiceId']])));
            $data['overlaps'] = array_values(array_filter($data['overlaps'], static fn (array $o): bool => !isset($blockedSet[$o['invoiceId']])));
            $data['tallyAgent'] = array_values(array_filter($data['tallyAgent'], static fn (array $t): bool => !isset($blockedSet[$t['invoiceId']])));
        }

        if ($data['invoices'] === []) {
            throw HttpException::businessRule('invoices', 'There are no invoices to export for this selection.');
        }

        if ($data['overlaps'] !== [] && !$acknowledgeOverlap) {
            throw HttpException::businessRule('acknowledgeOverlap', sprintf(
                '%d invoice(s) were already included in an earlier export. Confirm you want them in this file too — downloading does not stop the same invoice being imported into Tally twice.',
                count(array_unique(array_column($data['overlaps'], 'invoiceId')))));
        }

        if ($data['tallyAgent'] !== [] && !$acknowledgeTallyAgent) {
            throw HttpException::businessRule('acknowledgeTallyAgent', sprintf(
                '%d invoice(s) are already in Tally through the Tally agent, or queued for it. Confirm you want them in this file too — if the CA imports them from this file, Tally will have them twice.',
                count($data['tallyAgent'])));
        }

        $totalValue = '0';
        $totalTaxable = '0';
        foreach ($data['invoices'] as $inv) {
            $totalValue = Money::add($totalValue, $inv['totalAmount']);
            $totalTaxable = Money::add($totalTaxable, $inv['taxableAmount']);
        }

        $bytes = CaSalesExportWorkbook::build(CaSalesExportProfile::columns(), $data['rows']);
        $tenantId = Auth::tenantId();

        return Database::transaction(static function () use ($data, $excluded, $bytes, $totalValue, $totalTaxable, $tenantId, $from, $to, $retailerId): array {
            // Serialises batch numbering per tenant.
            Database::run('SELECT id FROM tenants WHERE id = :t FOR UPDATE', ['t' => $tenantId]);
            $number = 1 + (int) Database::scalar('SELECT COALESCE(MAX(batch_number), 0) FROM ca_export_batches WHERE tenant_id = :t', ['t' => $tenantId]);

            $id = Uuid::v4();
            $fileName = sprintf('CA_Sales_Export_B%04d_%s_to_%s.xlsx', $number, $from, $to);

            Database::insert('ca_export_batches', [
                'id' => $id,
                'tenant_id' => $tenantId,
                'batch_number' => $number,
                'profile_version' => CaSalesExportProfile::version(),
                'date_from' => $from,
                'date_to' => $to,
                'retailer_id' => $retailerId,
                'invoice_count' => count($data['invoices']),
                'line_count' => count($data['rows']),
                'total_invoice_value' => Money::money($totalValue),
                'total_taxable_value' => Money::money($totalTaxable),
                'file_name' => $fileName,
                'file_sha256' => hash('sha256', $bytes),
                'file_bytes' => strlen($bytes),
                'file_content' => $bytes,
                'issues_json' => json_encode(['issues' => $data['issues'], 'excluded' => $excluded]
                    + ($data['tallyAgent'] === [] ? [] : ['tallyAgent' => $data['tallyAgent']]), JSON_UNESCAPED_UNICODE),
                'overlap_json' => $data['overlaps'] === [] ? null : json_encode($data['overlaps'], JSON_UNESCAPED_UNICODE),
                'generated_by_user_id' => Auth::id(),
                'generated_at' => gmdate('Y-m-d H:i:s'),
            ]);

            foreach ($data['invoices'] as $inv) {
                Database::insert('ca_export_batch_invoices', [
                    'batch_id' => $id,
                    'tenant_id' => $tenantId,
                    'invoice_id' => $inv['id'],
                    'invoice_number' => $inv['invoiceNumber'],
                ]);
            }

            Audit::record('generated', 'ca_export_batch', $id, sprintf('CA sales export batch B%04d generated (%d invoices, %s to %s)%s',
                $number, count($data['invoices']), $from, $to, $data['tallyAgent'] === [] ? ''
                    : sprintf(' — %d already in Tally or queued for the Tally agent, acknowledged', count($data['tallyAgent']))));

            return self::findBatch($id);
        });
    }

    /** @return list<array<string,mixed>> */
    public static function history(): array
    {
        $rows = Database::select(
            'SELECT b.id FROM ca_export_batches b WHERE b.tenant_id = :t ORDER BY b.batch_number DESC LIMIT 200',
            ['t' => Auth::tenantId()]
        );

        return array_map(static fn (array $r): array => self::findBatch($r['id']), $rows);
    }

    /** @return array{fileName:string,sha256:string,content:string} */
    public static function file(string $batchId): array
    {
        $row = Database::selectOne(
            'SELECT file_name, file_sha256, file_content FROM ca_export_batches WHERE id = :id AND tenant_id = :t',
            ['id' => $batchId, 't' => Auth::tenantId()]
        );
        if ($row === null) {
            throw HttpException::notFound('Export batch');
        }
        // Integrity check on the stored bytes — a re-download must be exactly the original file.
        if (!hash_equals((string) $row['file_sha256'], hash('sha256', (string) $row['file_content']))) {
            throw new HttpException('INTEGRITY_ERROR', 'The stored export file failed its integrity check. It has not been sent.', 500);
        }

        return ['fileName' => (string) $row['file_name'], 'sha256' => (string) $row['file_sha256'], 'content' => (string) $row['file_content']];
    }

    /** Records that the CA confirmed importing this batch. Separate from, and never implied by, generating or downloading. */
    public static function confirmImported(string $batchId, ?string $note): array
    {
        $tenantId = Auth::tenantId();

        return Database::transaction(static function () use ($batchId, $note, $tenantId): array {
            $row = Database::selectOne('SELECT id, batch_number, import_status FROM ca_export_batches WHERE id = :id AND tenant_id = :t FOR UPDATE',
                ['id' => $batchId, 't' => $tenantId]);
            if ($row === null) {
                throw HttpException::notFound('Export batch');
            }
            if ($row['import_status'] === 'CA_CONFIRMED_IMPORTED') {
                throw HttpException::conflict('This batch is already marked as imported by the CA.');
            }

            Database::update('ca_export_batches', [
                'import_status' => 'CA_CONFIRMED_IMPORTED',
                'ca_confirmed_by_user_id' => Auth::id(),
                'ca_confirmed_at' => gmdate('Y-m-d H:i:s'),
                'ca_confirmation_note' => $note === null || trim($note) === '' ? null : mb_substr(trim($note), 0, 500),
            ], 'id = :id AND tenant_id = :t', ['id' => $batchId, 't' => $tenantId]);

            Audit::record('ca_confirmed_imported', 'ca_export_batch', $batchId,
                sprintf('CA sales export batch B%04d marked as imported by the CA', (int) $row['batch_number']));

            return self::findBatch($batchId);
        });
    }

    /** @return array<string,mixed> */
    public static function profile(): array
    {
        return [
            'version' => CaSalesExportProfile::version(),
            'sheetName' => CaSalesExportProfile::SHEET_NAME,
            'invoiceLevelValues' => CaSalesExportProfile::INVOICE_LEVEL_VALUES,
            'columns' => CaSalesExportProfile::columns(),
            'openDecisions' => CaSalesExportProfile::openDecisions(),
        ];
    }

    // -----------------------------------------------------------------

    /** @return array{0:string,1:string} UTC bounds [from 00:00 IST, day after to 00:00 IST) */
    private static function range(string $from, string $to): array
    {
        $errors = [];
        foreach (['from' => $from, 'to' => $to] as $key => $value) {
            $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
            if ($d === false || $d->format('Y-m-d') !== $value) {
                $errors[$key] = ['Choose a valid date.'];
            }
        }
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        if ($from > $to) {
            throw HttpException::validation(['to' => ['The end date must be on or after the start date.']]);
        }

        $tz = new \DateTimeZone(Clock::BUSINESS_TZ);
        $utc = new \DateTimeZone('UTC');
        $start = new \DateTimeImmutable("$from 00:00:00", $tz);
        $end = (new \DateTimeImmutable("$to 00:00:00", $tz))->modify('+1 day');

        if ($start->diff($end)->days > self::MAX_RANGE_DAYS) {
            throw HttpException::validation(['to' => ['Choose a range of at most one year.']]);
        }

        return [$start->setTimezone($utc)->format('Y-m-d H:i:s'), $end->setTimezone($utc)->format('Y-m-d H:i:s')];
    }

    /** India business date of a stored UTC timestamp — the same derivation the issue snapshot uses. */
    private static function businessDate(string $utc): string
    {
        return InvoiceIssueSnapshot::businessDate($utc);
    }

    /**
     * The buyer and date to export: the issue-time snapshot when the invoice has one, otherwise (legacy) the
     * current retailer/address and the Asia/Kolkata date of the issuance timestamp.
     */
    private static function withBuyer(array $invoice): array
    {
        $snapshot = $invoice['snap_invoice_id'] !== null;
        $invoice['has_snapshot'] = $snapshot;
        $invoice['eff_party_name'] = $snapshot ? $invoice['snap_party_name'] : $invoice['shop_name'];
        $invoice['eff_gstin'] = $snapshot ? $invoice['snap_gstin'] : $invoice['gstin'];
        $invoice['eff_add1'] = $snapshot ? $invoice['snap_address_line1'] : $invoice['address_line1'];
        $invoice['eff_city'] = $snapshot ? $invoice['snap_city'] : $invoice['city'];
        $invoice['eff_pin'] = $snapshot ? $invoice['snap_pincode'] : $invoice['pincode'];
        $invoice['eff_date'] = $snapshot ? (string) $invoice['snap_business_date'] : self::businessDate((string) $invoice['invoice_date']);

        return $invoice;
    }

    /**
     * One row per invoice line, invoice lines kept together, in the profile's column order. Values are the sheet's
     * own representation, shared by the preview and the workbook: numbers as "General" shows them (exact stored
     * value, no padding zeros: 1403, 0.17, 2.5), the invoice date as "21-Nov-25", identifiers as stored.
     *
     * @return list<array{invoiceId:string,cells:array<string,?string>}>
     */
    private static function rowsFor(array $invoice, array $lines): array
    {
        $interState = (int) $invoice['is_inter_state'] === 1;
        $everyRow = CaSalesExportProfile::INVOICE_LEVEL_VALUES === 'EVERY_ROW';
        $stateCode = self::text($invoice['place_of_supply']);
        $rows = [];

        foreach ($lines as $index => $line) {
            $rate = (string) $line['tax_rate'];
            $half = self::general(Money::round(Money::div($rate, '2'), 3));
            $invoiceLevel = $everyRow || $index === 0;

            $cells = [
                'gstin' => self::text($invoice['eff_gstin']),
                'party_name' => self::text($invoice['eff_party_name']),
                'add1' => self::text($invoice['eff_add1']),
                'city' => self::text($invoice['eff_city']),
                'pin_code' => self::text($invoice['eff_pin']),
                'invoice_number' => (string) $invoice['invoice_number'],
                'invoice_date' => self::dateText($invoice['eff_date']),
                'total_value' => $invoiceLevel ? self::general(Money::money((string) $invoice['total_amount'])) : null,
                'place_of_supply' => CaSalesExportProfile::gstStateName($stateCode),
                'gst_state_code' => $stateCode,
                'cess_amount' => self::general(Money::money((string) $line['cess_amount'])),
                'item_name' => self::text($line['product_name']),
                'item_gst_rate' => self::general(Money::money($rate)),
                'qty' => self::general(Money::weight((string) $line['quantity'])),
                'unit' => self::text($line['unit_code']),
                'item_rate' => self::general(Money::money((string) $line['unit_price'])),
                'discount' => self::discountMatches($line) ? self::general(Money::money((string) $line['discount_percent'])) : null,
                'taxable_value' => self::general(Money::money((string) $line['taxable_amount'])),
                'hsn' => self::text($line['hsn_code']),
                'igst_rate' => $interState ? self::general(Money::money($rate)) : '0',
                'igst_amt' => self::general(Money::money((string) $line['igst_amount'])),
                'cgst_rate' => $interState ? '0' : $half,
                'cgst_amt' => self::general(Money::money((string) $line['cgst_amount'])),
                'sgst_rate' => $interState ? '0' : $half,
                'sgst_amt' => self::general(Money::money((string) $line['sgst_amount'])),
                'rounded_off' => $invoiceLevel ? self::general(Money::money((string) $invoice['round_off'])) : null,
            ];

            // Blank template columns are always null, even where related data exists (address line 2, retailer code…).
            $ordered = [];
            foreach (CaSalesExportProfile::columns() as $column) {
                $ordered[$column['key']] = $column['type'] === 'blank' ? null : $cells[$column['key']];
            }
            $rows[] = ['invoiceId' => (string) $invoice['id'], 'cells' => $ordered];
        }

        return $rows;
    }

    /** @return list<array{invoiceId:string,invoiceNumber:string,severity:string,code:string,message:string}> */
    private static function validate(array $invoice, array $lines, ?string $partyChangedAt): array
    {
        $issues = [];
        $add = static function (string $severity, string $code, string $message) use (&$issues, $invoice): void {
            $issues[] = ['invoiceId' => (string) $invoice['id'], 'invoiceNumber' => (string) $invoice['invoice_number'],
                'severity' => $severity, 'code' => $code, 'message' => $message];
        };
        $interState = (int) $invoice['is_inter_state'] === 1;
        $issuedAt = (string) $invoice['invoice_date'];

        // ---- Party and date ---------------------------------------------------
        if ($invoice['has_snapshot']) {
            // Issue-time snapshot: exported as frozen. Only its own consistency is checked — later retailer or
            // address edits are irrelevant to this invoice by design.
            if ((string) $invoice['snap_retailer_id'] !== (string) $invoice['invoice_retailer_id']) {
                $add('error', 'SNAPSHOT_PARTY_MISMATCH', 'The issue-time buyer snapshot names a different party than the invoice.');
            }
            if ((string) $invoice['snap_business_date'] !== self::businessDate($issuedAt)) {
                $add('error', 'SNAPSHOT_DATE_INCONSISTENT', sprintf('The issue-time business date %s does not match the issuance timestamp (%s India date).',
                    $invoice['snap_business_date'], self::businessDate($issuedAt)));
            }
        } elseif ($invoice['retailer_id'] === null) {
            $add('error', 'PARTY_NOT_FOUND', 'The party on this invoice is not in this company\'s retailer list.');
        } else {
            // Legacy invoice: always disclosed, even when no later change can be proved.
            $add('warning', 'LEGACY_NO_BUYER_SNAPSHOT', 'Issued before buyer details were frozen at issue: party name, GSTIN and address are the current retailer record, not a historical copy.');
            if ($invoice['retailer_deleted_at'] !== null) {
                $add('warning', 'PARTY_DELETED', 'The retailer has since been deleted; the last saved details are exported.');
            }
            if ($partyChangedAt !== null && $partyChangedAt > $issuedAt) {
                $add('warning', 'PARTY_CHANGED_AFTER_ISSUE', 'The retailer record was edited after this invoice was issued; exported party details are the current values.');
            }
            if ($invoice['address_id'] !== null
                && ((string) $invoice['address_updated_at'] > $issuedAt || (string) $invoice['address_created_at'] > $issuedAt)) {
                $add('warning', 'ADDRESS_CHANGED_AFTER_ISSUE', 'The delivery address was changed after this invoice was issued; the current address is exported.');
            }
            // Legacy invoice_date came from the MySQL session's CURRENT_TIMESTAMP, while dispatched_at (same
            // transaction) is PHP UTC. A gap means this invoice's stored time is not UTC, so its India date below
            // may be wrong. Reported, never corrected.
            if ($invoice['dispatched_at'] !== null) {
                $gap = strtotime($issuedAt . ' UTC') - strtotime((string) $invoice['dispatched_at'] . ' UTC');
                if (abs($gap) > 120) {
                    $add('warning', 'LEGACY_TIMESTAMP_NOT_UTC', sprintf('Stored invoice time %s differs from the dispatch time %s (UTC) by %s: it was recorded in a non-UTC database session, so the exported date may be off by a day.',
                        substr($issuedAt, 0, 19), substr((string) $invoice['dispatched_at'], 0, 19), ($gap < 0 ? '-' : '+') . gmdate('H:i', abs($gap))));
                }
            }
            $istDate = self::businessDate($issuedAt);
            if ($istDate !== substr($issuedAt, 0, 10)) {
                $add('warning', 'INVOICE_DATE_TIMEZONE', sprintf('Issued between midnight and 5:30 am India time: exported as %s (India date); this legacy invoice\'s PDF prints %s.',
                    $istDate, substr($issuedAt, 0, 10)));
            }
        }

        if ($invoice['has_snapshot'] || $invoice['retailer_id'] !== null) {
            if (trim((string) $invoice['eff_party_name']) === '') {
                $add('error', 'PARTY_NAME_MISSING', 'The party has no name.');
            }
            $gstin = trim((string) $invoice['eff_gstin']);
            if ($gstin === '') {
                $add('warning', 'GSTIN_MISSING', 'No GSTIN — exported as an unregistered party.');
            } elseif (!Gst::isValidGstin($gstin)) {
                $add('error', 'GSTIN_INVALID', "GSTIN \"$gstin\" fails the GSTIN format/check-digit test.");
            } elseif ($invoice['place_of_supply'] !== null && substr($gstin, 0, 2) !== (string) $invoice['place_of_supply']) {
                $add('warning', 'GSTIN_STATE_DIFFERS', sprintf('GSTIN state %s differs from the invoice place of supply %s.',
                    substr($gstin, 0, 2), $invoice['place_of_supply']));
            }
            if (trim((string) $invoice['eff_add1']) === '') {
                $add('warning', 'ADDRESS_MISSING', 'No delivery address line 1, so Add1 is empty.');
            }
            if (trim((string) $invoice['eff_add1']) !== '' && (trim((string) $invoice['eff_city']) === '' || trim((string) $invoice['eff_pin']) === '')) {
                $add('warning', 'ADDRESS_INCOMPLETE', 'No city or PIN code on the delivery address.');
            }
        }

        if (self::text($invoice['place_of_supply']) === null) {
            $add('warning', 'PLACE_OF_SUPPLY_MISSING', 'The invoice has no place of supply recorded, so Place Of Supply (State) and GST State Code are empty.');
        } elseif (CaSalesExportProfile::gstStateName((string) $invoice['place_of_supply']) === null) {
            $add('warning', 'PLACE_OF_SUPPLY_STATE_UNKNOWN', sprintf('Place of supply code "%s" is not a current GST state code: GST State Code is exported as stored and Place Of Supply (State) is empty.',
                trim((string) $invoice['place_of_supply'])));
        }

        // ---- Lines against the frozen invoice ------------------------------
        if ($lines === []) {
            $add('error', 'NO_LINES', 'The invoice has no item lines.');

            return $issues;
        }

        $sum = ['taxable' => '0', 'cgst' => '0', 'sgst' => '0', 'igst' => '0', 'cess' => '0'];
        $igstMissing = 0;
        $localMissing = 0;
        $missingHsn = 0;
        $discountMismatch = 0;
        $freeLines = 0;
        $splitWrong = false;
        $unexpectedTax = 0;

        foreach ($lines as $line) {
            $sum['taxable'] = Money::add($sum['taxable'], (string) $line['taxable_amount']);
            $sum['cgst'] = Money::add($sum['cgst'], (string) $line['cgst_amount']);
            $sum['sgst'] = Money::add($sum['sgst'], (string) $line['sgst_amount']);
            $sum['igst'] = Money::add($sum['igst'], (string) $line['igst_amount']);
            $sum['cess'] = Money::add($sum['cess'], (string) $line['cess_amount']);

            $hasLocal = !Money::isZero((string) $line['cgst_amount']) || !Money::isZero((string) $line['sgst_amount']);
            $hasIgst = !Money::isZero((string) $line['igst_amount']);
            if (($interState && $hasLocal) || (!$interState && $hasIgst)) {
                $splitWrong = true;
            }

            // Stored tax against stored taxable × stored rate — reported, never corrected.
            $expected = Money::money(Money::div(Money::mul((string) $line['taxable_amount'], (string) $line['tax_rate']), '100'));
            $actual = Money::add((string) $line['cgst_amount'], (string) $line['sgst_amount'], (string) $line['igst_amount']);
            if (Money::compare(self::abs(Money::sub($expected, $actual)), '0.01') > 0) {
                $unexpectedTax++;
            }

            // A required tax amount that was never recorded is flagged, never filled in.
            $taxed = !Money::isZero((string) $line['tax_rate']) && !Money::isZero((string) $line['taxable_amount']);
            if ($taxed && $interState && !$hasIgst) {
                $igstMissing++;
            }
            if ($taxed && !$interState && !$hasLocal) {
                $localMissing++;
            }
            if (trim((string) $line['hsn_code']) === '') {
                $missingHsn++;
            }
            if (!self::discountMatches($line)) {
                $discountMismatch++;
            }
            if ((int) $line['is_free_item'] === 1) {
                $freeLines++;
            }
        }

        $mismatched = [];
        foreach (['taxable' => 'taxable_amount', 'cgst' => 'cgst_amount', 'sgst' => 'sgst_amount', 'igst' => 'igst_amount', 'cess' => 'cess_amount'] as $k => $col) {
            if (Money::compare(Money::money($sum[$k]), Money::money((string) $invoice[$col])) !== 0) {
                $mismatched[] = sprintf('%s lines %s vs invoice %s', strtoupper($k), Money::money($sum[$k]), Money::money((string) $invoice[$col]));
            }
        }
        if ($mismatched !== []) {
            $add('error', 'LINES_DIFFER_FROM_INVOICE', 'Item lines no longer add up to the issued invoice: ' . implode('; ', $mismatched) . '.');
        }

        $headerTotal = Money::money(Money::add((string) $invoice['taxable_amount'], (string) $invoice['cgst_amount'], (string) $invoice['sgst_amount'],
            (string) $invoice['igst_amount'], (string) $invoice['cess_amount'], (string) $invoice['round_off']));
        if (Money::compare($headerTotal, Money::money((string) $invoice['total_amount'])) !== 0) {
            $add('error', 'INVOICE_TOTAL_INCONSISTENT', sprintf('Taxable + taxes + round-off = %s, but the invoice total is %s.',
                $headerTotal, Money::money((string) $invoice['total_amount'])));
        }

        if ($splitWrong) {
            $add('error', 'TAX_SPLIT_INCONSISTENT', $interState
                ? 'Inter-state invoice has CGST/SGST on its lines.'
                : 'Intra-state invoice has IGST on its lines.');
        }
        if (!Money::isZero(Money::money($sum['cess']))) {
            $add('error', 'CESS_NOT_EXPORTABLE', 'The invoice has cess. Cess is not supported by this export yet, so the invoice cannot be exported.');
        }
        if ($igstMissing > 0) {
            $add('error', 'IGST_AMOUNT_MISSING', "$igstMissing line(s) on this inter-state invoice have a GST rate but no recorded IGST amount. It is not recalculated.");
        }
        if ($localMissing > 0) {
            $add('error', 'CGST_SGST_AMOUNT_MISSING', "$localMissing line(s) on this intra-state invoice have a GST rate but no recorded CGST/SGST amount. It is not recalculated.");
        }
        if ($unexpectedTax > 0) {
            $add('warning', 'TAX_AMOUNT_UNEXPECTED', "$unexpectedTax line(s): stored GST differs from taxable value × GST rate by more than 0.01. Exported as stored.");
        }
        if ($missingHsn > 0) {
            $add('warning', 'HSN_MISSING', "$missingHsn line(s) have no HSN code recorded, so HSN is empty on those rows.");
        }
        if ($discountMismatch > 0) {
            $add('warning', 'DISCOUNT_PERCENT_INCONSISTENT', "$discountMismatch line(s): the stored discount amount is not Qty x Item Rate x the recorded discount %, so Discount is empty on those rows. Taxable Value and tax are exported as stored.");
        }
        if ($freeLines > 0) {
            $add('warning', 'FREE_ITEM_LINE', "$freeLines free-item line(s) are included with their stored values.");
        }

        return $issues;
    }

    /**
     * The line's recorded discount percentage agrees with its stored discount amount — the amount OrderService and a
     * rate change derive from it (Qty x Item Rate x % / 100, to 2 dp), within 0.01. Only then is the percentage exported:
     * an amount is never put in the CA's percentage column and no percentage is inferred from an amount.
     */
    private static function discountMatches(array $line): bool
    {
        $expected = Money::money(Money::div(Money::mul(Money::mul((string) $line['quantity'], (string) $line['unit_price']), (string) $line['discount_percent']), '100'));

        return Money::compare(self::abs(Money::sub($expected, Money::money((string) $line['discount_amount']))), '0.01') <= 0;
    }

    /** Latest recorded edit of each retailer (audit log), for the changed-after-issue check. */
    private static function partyChangesById(string $tenantId, array $retailerIds): array
    {
        $out = [];
        foreach (array_chunk($retailerIds, 500) as $chunk) {
            [$in, $params] = self::inList($chunk, 'r');
            $params['t'] = $tenantId;
            foreach (Database::select(
                "SELECT entity_id, MAX(created_at) AS changed_at FROM audit_logs
                  WHERE tenant_id = :t AND entity_type = 'retailer' AND action = 'updated' AND entity_id IN ($in)
                  GROUP BY entity_id", $params) as $row) {
                $out[$row['entity_id']] = (string) $row['changed_at'];
            }
        }

        return $out;
    }

    /** @return list<array{invoiceId:string,invoiceNumber:string,batchId:string,batchNumber:int,importStatus:string,generatedAt:string}> */
    private static function overlaps(string $tenantId, array $invoiceIds): array
    {
        $out = [];
        foreach (array_chunk($invoiceIds, 500) as $chunk) {
            [$in, $params] = self::inList($chunk, 'i');
            $params['t'] = $tenantId;
            foreach (Database::select(
                "SELECT bi.invoice_id, bi.invoice_number, b.id AS batch_id, b.batch_number, b.import_status, b.generated_at
                   FROM ca_export_batch_invoices bi
                   JOIN ca_export_batches b ON b.id = bi.batch_id AND b.tenant_id = bi.tenant_id
                  WHERE bi.tenant_id = :t AND bi.invoice_id IN ($in)
                  ORDER BY bi.invoice_number, b.batch_number", $params) as $row) {
                $out[] = ['invoiceId' => $row['invoice_id'], 'invoiceNumber' => $row['invoice_number'], 'batchId' => $row['batch_id'],
                    'batchNumber' => (int) $row['batch_number'], 'importStatus' => $row['import_status'], 'generatedAt' => $row['generated_at']];
            }
        }

        return $out;
    }

    /**
     * Invoices of this selection that the Tally agent has posted into Tally (IN_TALLY), or will post (QUEUED: waiting,
     * being sent, or refused and waiting for a retry) — importing this file as well would put them in Tally twice.
     * Skipped agent jobs never reach Tally and are not listed; nor is one the agent has since cancelled in Tally.
     * Read-only. Empty while the agent's table does not exist (migration 2026_11_21_tally_sync.sql not applied), so
     * the export behaves exactly as before it.
     *
     * @param array<string,string> $numbers invoice id => invoice number
     * @return list<array{invoiceId:string,invoiceNumber:string,state:string,at:?string}>
     */
    private static function tallyAgent(string $tenantId, array $numbers): array
    {
        if ($numbers === [] || (int) Database::scalar(
            "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tally_sync_jobs'") === 0) {
            return [];
        }
        $out = [];
        foreach (array_chunk(array_keys($numbers), 500) as $chunk) {
            [$in, $params] = self::inList($chunk, 'j');
            $params['tenant'] = $tenantId;
            foreach (Database::select(
                "SELECT j.entity_key, j.status, j.synced_at, j.created_at
                   FROM tally_sync_jobs j
                  WHERE j.tenant_id = :tenant AND j.entity_type = 'SALES_INVOICE' AND j.entity_key IN ($in)
                    AND j.status IN ('SYNCED', 'PENDING', 'IN_FLIGHT', 'FAILED')
                    AND NOT EXISTS (SELECT 1 FROM tally_sync_jobs c
                                     WHERE c.tenant_id = j.tenant_id AND c.entity_type = 'SALES_INVOICE_CANCEL'
                                       AND c.entity_key = j.entity_key AND c.status = 'SYNCED')", $params) as $row) {
                $synced = $row['status'] === 'SYNCED';
                $out[] = ['invoiceId' => (string) $row['entity_key'], 'invoiceNumber' => $numbers[$row['entity_key']],
                    'state' => $synced ? 'IN_TALLY' : 'QUEUED', 'at' => $synced ? $row['synced_at'] : $row['created_at']];
            }
        }
        usort($out, static fn (array $a, array $b): int => strcmp($a['invoiceNumber'], $b['invoiceNumber']));

        return $out;
    }

    private static function findBatch(string $id): array
    {
        $row = Database::selectOne(
            'SELECT b.id, b.batch_number, b.profile_version, b.date_from, b.date_to, b.retailer_id, r.shop_name AS retailer_name,
                    b.invoice_count, b.line_count, b.total_invoice_value, b.total_taxable_value, b.file_name, b.file_sha256,
                    b.file_bytes, b.issues_json, b.overlap_json, b.generated_at, gu.name AS generated_by,
                    b.import_status, b.ca_confirmed_at, cu.name AS ca_confirmed_by, b.ca_confirmation_note
               FROM ca_export_batches b
               LEFT JOIN retailers r ON r.id = b.retailer_id AND r.tenant_id = b.tenant_id
               LEFT JOIN users gu ON gu.id = b.generated_by_user_id AND gu.tenant_id = b.tenant_id
               LEFT JOIN users cu ON cu.id = b.ca_confirmed_by_user_id AND cu.tenant_id = b.tenant_id
              WHERE b.id = :id AND b.tenant_id = :t',
            ['id' => $id, 't' => Auth::tenantId()]
        );
        if ($row === null) {
            throw HttpException::notFound('Export batch');
        }
        $issues = json_decode((string) ($row['issues_json'] ?? ''), true) ?: ['issues' => [], 'excluded' => []];
        $overlaps = json_decode((string) ($row['overlap_json'] ?? ''), true) ?: [];

        return [
            'id' => $row['id'],
            'batchNumber' => (int) $row['batch_number'],
            'batchLabel' => sprintf('B%04d', (int) $row['batch_number']),
            'profileVersion' => $row['profile_version'],
            'from' => $row['date_from'],
            'to' => $row['date_to'],
            'retailerId' => $row['retailer_id'],
            'retailerName' => $row['retailer_name'],
            'invoiceCount' => (int) $row['invoice_count'],
            'lineCount' => (int) $row['line_count'],
            'totalInvoiceValue' => $row['total_invoice_value'],
            'totalTaxableValue' => $row['total_taxable_value'],
            'fileName' => $row['file_name'],
            'fileSha256' => $row['file_sha256'],
            'fileBytes' => (int) $row['file_bytes'],
            'warningCount' => count($issues['issues'] ?? []),
            'excluded' => $issues['excluded'] ?? [],
            'overlapCount' => count(array_unique(array_column($overlaps, 'invoiceId'))),
            'tallyAgentCount' => count($issues['tallyAgent'] ?? []),
            'generatedAt' => $row['generated_at'],
            'generatedBy' => $row['generated_by'],
            'importStatus' => $row['import_status'],
            'caConfirmedAt' => $row['ca_confirmed_at'],
            'caConfirmedBy' => $row['ca_confirmed_by'],
            'caConfirmationNote' => $row['ca_confirmation_note'],
        ];
    }

    /** @return list<array{key:string,message:string}> */
    private static function notices(): array
    {
        return [
            ['key' => 'buyer_snapshot', 'message' => 'Invoices issued since buyer snapshots were introduced export the party details and India date frozen at issue — the same values their PDF prints. Older (legacy) invoices use the current retailer record and are each flagged.'],
            ['key' => 'full_value', 'message' => 'Invoices are exported at full issued value whether unpaid, partly paid or paid. Payments, pending cheques, credit notes and refunds are not part of this file.'],
            ['key' => 'item_rate', 'message' => 'Item Rate is the stored unit price (it may be GST-inclusive or before discount); Taxable Value and tax amounts are exactly as recorded.'],
            ['key' => 'duplicates', 'message' => 'Generating or downloading a file does not stop the same invoice being imported into Tally twice. Check the overlap warnings and the CA confirmation status in the history.'],
            ['key' => 'compatibility', 'message' => 'Not yet tested in the CA\'s Tally importer. Treat this file as unconfirmed until the CA reports a successful test import.'],
        ];
    }

    /** @return list<string> */
    private static function blockedInvoiceIds(array $issues): array
    {
        return array_values(array_unique(array_map(static fn (array $i): string => $i['invoiceId'],
            array_filter($issues, static fn (array $i): bool => $i['severity'] === 'error'))));
    }

    private static function exclusion(array $invoice, string $code, string $reason): array
    {
        return ['invoiceId' => (string) $invoice['id'], 'invoiceNumber' => (string) $invoice['invoice_number'], 'code' => $code, 'reason' => $reason];
    }

    /** A stored decimal as Excel's "General" format shows it: exact value, no padding zeros ("1403.00" → "1403", "2.500" → "2.5"). */
    private static function general(string $decimal): string
    {
        if (!str_contains($decimal, '.')) {
            return $decimal;
        }
        $trimmed = rtrim(rtrim($decimal, '0'), '.');

        return $trimmed === '-0' || $trimmed === '' ? '0' : $trimmed;
    }

    /** The invoice date as the CA's CSV writes it: text "21-Nov-25". */
    private static function dateText(string $isoDate): string
    {
        return \DateTimeImmutable::createFromFormat('!Y-m-d', $isoDate)->format(CaSalesExportProfile::DATE_TEXT_FORMAT);
    }

    private static function text(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    private static function abs(string $value): string
    {
        return str_starts_with($value, '-') ? substr($value, 1) : $value;
    }

    /** @return array{0:string,1:array<string,string>} */
    private static function inList(array $values, string $prefix): array
    {
        $params = [];
        foreach (array_values($values) as $i => $v) {
            $params["{$prefix}{$i}"] = $v;
        }

        return [implode(', ', array_map(static fn (string $k): string => ":$k", array_keys($params))), $params];
    }
}
