<?php declare(strict_types=1);

namespace App\Domain;

use App\Core\Database;
use App\Support\Clock;
use App\Support\Uuid;

/**
 * Decides WHAT must reach Tally, by reading the source tables — no existing write path (dispatch, payments, credit
 * notes, refunds) was changed to feed it. Runs on every agent poll and on the admin's "Sync now", under a per-tenant
 * lock (TallySyncQueue), in bounded batches.
 *
 * What is queued, from the settings' start date (India business date):
 *   - every invoice (sales voucher) — except one whose order was cancelled before it was sent, and (setting, on by
 *     default) one already handed to the CA in an Excel export batch: both are recorded as SKIPPED with the reason;
 *   - issued credit notes, receipts (payments: cash / UPI / cheque / bank transfer) and refunds (each switchable);
 *   - a cancellation for anything this sync already sent that was later cancelled, reversed or corrected in SADMS;
 *   - the masters each voucher needs: party ledger, stock items and units (item invoices), and the sales / tax /
 *     round-off / cash / bank ledgers named in the settings.
 * Moving the start date later skips waiting vouchers dated before it; moving it back queues them again.
 * A voucher cancelled, reversed or corrected in SADMS after it was handed to the agent, but not known to be in Tally,
 * is never skipped: it may be in Tally, so the admin is asked to check there (CHECK_IN_TALLY, see skipOvertaken()).
 *
 * A master's Tally name is decided once, when first queued, and kept: two retailers with the same shop name get
 * "NAME (code)" for the second, so their accounts can never merge in Tally, and a later shop-name edit in SADMS never
 * splits one party into two ledgers.
 */
final class TallySyncPlanner
{
    public const BATCH = 100;

    public const PRIORITY = [
        'UNIT' => 10, 'LEDGER' => 20, 'STOCK_ITEM' => 30, 'PARTY' => 40,
        'SALES_INVOICE' => 50, 'CREDIT_NOTE' => 60, 'RECEIPT' => 70, 'REFUND' => 80,
        'SALES_INVOICE_CANCEL' => 90, 'CREDIT_NOTE_CANCEL' => 91, 'RECEIPT_CANCEL' => 92, 'REFUND_CANCEL' => 93,
    ];

    public const MASTER_TYPES = ['UNIT', 'LEDGER', 'STOCK_ITEM', 'PARTY'];

    /** Receipts and refund payments have no SADMS number; the agent's vouchers get these, in order. */
    public const NUMBER_PREFIX = ['RECEIPT' => 'SADMS/R/', 'REFUND' => 'SADMS/P/'];

    /** @return array{created:int,skipped:int,more:bool} */
    public static function run(string $tenantId, array $settings): array
    {
        $stats = ['created' => 0, 'skipped' => 0, 'more' => false];
        if ($settings['syncFromDate'] === null) {
            return $stats;
        }

        return Database::transaction(static function () use ($tenantId, $settings, $stats): array {
            self::planInvoices($tenantId, $settings, $stats);
            self::planCancellations($tenantId, $stats);
            if ($settings['syncCreditNotes'] === true) {
                self::planCreditNotes($tenantId, $settings, $stats);
            }
            if ($settings['syncReceipts'] === true) {
                self::planReceipts($tenantId, $settings, $stats);
            }
            if ($settings['syncRefunds'] === true) {
                self::planRefunds($tenantId, $settings, $stats);
            }
            self::applyStartDate($tenantId, $settings);
            self::skipOvertaken($tenantId, $settings);

            return $stats;
        });
    }

    /** UTC instant of 00:00 India time on a business date — the same convention as the CA export's date range. */
    public static function utcStartOf(string $businessDate): string
    {
        return (new \DateTimeImmutable("$businessDate 00:00:00", new \DateTimeZone(Clock::BUSINESS_TZ)))
            ->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    // ---- Discovery ---------------------------------------------------------------------------------------------

    private static function planInvoices(string $tenantId, array $settings, array &$stats): void
    {
        $rows = Database::select(
            "SELECT i.id, i.invoice_number, i.invoice_date, i.total_amount, i.retailer_id,
                    o.status AS order_status, o.deleted_at AS order_deleted_at, s.invoice_business_date AS snap_date
               FROM invoices i
               JOIN orders o ON o.id = i.order_id AND o.tenant_id = i.tenant_id
               LEFT JOIN invoice_issue_snapshots s ON s.invoice_id = i.id AND s.tenant_id = i.tenant_id
              WHERE i.tenant_id = :t AND i.invoice_date >= :from
                AND NOT EXISTS (SELECT 1 FROM tally_sync_jobs j
                                 WHERE j.tenant_id = i.tenant_id AND j.entity_type = 'SALES_INVOICE' AND j.entity_key = i.id)
              ORDER BY i.invoice_date ASC, i.invoice_number ASC
              LIMIT " . (self::BATCH + 1),
            ['t' => $tenantId, 'from' => self::utcStartOf((string) $settings['syncFromDate'])]);
        foreach (self::batch($rows, $stats) as $row) {
            self::planInvoiceRow($tenantId, $row, $settings, $stats);
        }
    }

    /** Queue one invoice: SKIPPED when cancelled or already given to the CA, otherwise PENDING with its masters. */
    private static function planInvoiceRow(string $tenantId, array $row, array $settings, array &$stats): string
    {
        $date = $row['snap_date'] !== null ? (string) $row['snap_date'] : InvoiceIssueSnapshot::businessDate((string) $row['invoice_date']);
        $base = ['type' => 'SALES_INVOICE', 'key' => (string) $row['id'], 'label' => 'Invoice ' . $row['invoice_number'], 'date' => $date,
            'amount' => (string) $row['total_amount'], 'number' => (string) $row['invoice_number']];

        if ($row['order_deleted_at'] !== null || in_array($row['order_status'], ['CANCELLED', 'REJECTED'], true)) {
            $stats['skipped']++;

            return self::insertVoucher($tenantId, $base + ['status' => 'SKIPPED',
                'reason' => 'The order was cancelled before this invoice reached Tally — not sent (the CA export leaves it out too).']);
        }
        if ($settings['skipCaExported'] === true && ($reason = self::caBatchReason($tenantId, (string) $row['id'])) !== null) {
            $stats['skipped']++;

            return self::insertVoucher($tenantId, $base + ['status' => 'SKIPPED', 'code' => 'IN_CA_EXPORT', 'reason' => $reason]);
        }

        $stats['created']++;
        $jobId = self::insertVoucher($tenantId, $base + ['status' => 'PENDING']);
        self::setDeps($jobId, self::requirements(self::job($jobId), $settings));

        return $jobId;
    }

    private static function planCreditNotes(string $tenantId, array $settings, array &$stats): void
    {
        $rows = Database::select(
            "SELECT cn.id, cn.credit_note_number, cn.total_amount, cn.finalized_at, cn.created_at
               FROM credit_notes cn
              WHERE cn.tenant_id = :t AND cn.status = 'ISSUED' AND COALESCE(cn.finalized_at, cn.created_at) >= :from
                AND NOT EXISTS (SELECT 1 FROM tally_sync_jobs j
                                 WHERE j.tenant_id = cn.tenant_id AND j.entity_type = 'CREDIT_NOTE' AND j.entity_key = cn.id)
              ORDER BY COALESCE(cn.finalized_at, cn.created_at) ASC, cn.credit_note_number ASC
              LIMIT " . (self::BATCH + 1),
            ['t' => $tenantId, 'from' => self::utcStartOf((string) $settings['syncFromDate'])]);
        foreach (self::batch($rows, $stats) as $row) {
            $stats['created']++;
            $jobId = self::insertVoucher($tenantId, ['type' => 'CREDIT_NOTE', 'key' => (string) $row['id'],
                'label' => 'Credit note ' . $row['credit_note_number'],
                'date' => InvoiceIssueSnapshot::businessDate((string) ($row['finalized_at'] ?? $row['created_at'])),
                'amount' => (string) $row['total_amount'], 'number' => (string) $row['credit_note_number'], 'status' => 'PENDING']);
            self::setDeps($jobId, self::requirements(self::job($jobId), $settings));
        }
    }

    private static function planReceipts(string $tenantId, array $settings, array &$stats): void
    {
        // paid_on holds the business date the payment was recorded for (PaymentService::create()); its date part is
        // compared, so a payment dated on the start date is included whatever its time of entry.
        $rows = Database::select(
            "SELECT p.id, p.amount, p.method, p.paid_on, p.reversed_at, o.order_number
               FROM payments p
               LEFT JOIN orders o ON o.id = p.order_id AND o.tenant_id = p.tenant_id
              WHERE p.tenant_id = :t AND p.paid_on >= :from AND p.method IN ('CASH', 'UPI', 'CHEQUE', 'BANK_TRANSFER')
                AND NOT EXISTS (SELECT 1 FROM tally_sync_jobs j
                                 WHERE j.tenant_id = p.tenant_id AND j.entity_type = 'RECEIPT' AND j.entity_key = p.id)
              ORDER BY p.paid_on ASC, p.created_at ASC, p.id ASC
              LIMIT " . (self::BATCH + 1),
            ['t' => $tenantId, 'from' => $settings['syncFromDate'] . ' 00:00:00']);
        foreach (self::batch($rows, $stats) as $row) {
            $base = ['type' => 'RECEIPT', 'key' => (string) $row['id'],
                'label' => sprintf('%s receipt · order %s', self::methodLabel((string) $row['method']), $row['order_number'] ?? '—'),
                'date' => substr((string) $row['paid_on'], 0, 10), 'amount' => (string) $row['amount']];
            if ($row['reversed_at'] !== null) {
                $stats['skipped']++;
                self::insertVoucher($tenantId, $base + ['status' => 'SKIPPED', 'reason' => 'The payment was reversed before it reached Tally — not sent.']);
                continue;
            }
            $stats['created']++;
            $jobId = self::insertVoucher($tenantId, $base + ['status' => 'PENDING'] + self::nextNumber($tenantId, 'RECEIPT'));
            self::setDeps($jobId, self::requirements(self::job($jobId), $settings));
        }
    }

    private static function planRefunds(string $tenantId, array $settings, array &$stats): void
    {
        $rows = Database::select(
            "SELECT f.id, f.amount, f.method, f.payout_date, f.corrected_at, o.order_number
               FROM refunds f
               LEFT JOIN orders o ON o.id = f.order_id AND o.tenant_id = f.tenant_id
              WHERE f.tenant_id = :t AND f.payout_date >= :from
                AND NOT EXISTS (SELECT 1 FROM tally_sync_jobs j
                                 WHERE j.tenant_id = f.tenant_id AND j.entity_type = 'REFUND' AND j.entity_key = f.id)
              ORDER BY f.payout_date ASC, f.recorded_at ASC, f.id ASC
              LIMIT " . (self::BATCH + 1),
            ['t' => $tenantId, 'from' => (string) $settings['syncFromDate']]);
        foreach (self::batch($rows, $stats) as $row) {
            $base = ['type' => 'REFUND', 'key' => (string) $row['id'],
                'label' => sprintf('%s refund · order %s', self::methodLabel((string) $row['method']), $row['order_number'] ?? '—'),
                'date' => (string) $row['payout_date'], 'amount' => (string) $row['amount']];
            if ($row['corrected_at'] !== null) {
                $stats['skipped']++;
                self::insertVoucher($tenantId, $base + ['status' => 'SKIPPED', 'reason' => 'The refund was corrected before it reached Tally — not sent.']);
                continue;
            }
            $stats['created']++;
            $jobId = self::insertVoucher($tenantId, $base + ['status' => 'PENDING'] + self::nextNumber($tenantId, 'REFUND'));
            self::setDeps($jobId, self::requirements(self::job($jobId), $settings));
        }
    }

    /**
     * Anything this sync already put into Tally that SADMS later cancelled, reversed or corrected gets a cancellation
     * job — whatever the switches say now, because what was sent must be put right.
     */
    private static function planCancellations(string $tenantId, array &$stats): void
    {
        $sources = [
            'SALES_INVOICE' => [
                'JOIN invoices i ON i.id = j.entity_key AND i.tenant_id = j.tenant_id JOIN orders o ON o.id = i.order_id AND o.tenant_id = i.tenant_id',
                "(o.status IN ('CANCELLED', 'REJECTED') OR o.deleted_at IS NOT NULL)",
                "CONCAT('The order was ', IF(o.deleted_at IS NOT NULL, 'deleted', LOWER(o.status)), ' in SADMS after the invoice was sent to Tally', IF(o.cancel_reason IS NULL OR o.cancel_reason = '', '', CONCAT(': ', o.cancel_reason)))",
            ],
            'CREDIT_NOTE' => [
                'JOIN credit_notes cn ON cn.id = j.entity_key AND cn.tenant_id = j.tenant_id',
                "cn.status = 'CANCELLED'",
                "'The credit note was cancelled in SADMS'",
            ],
            'RECEIPT' => [
                'JOIN payments p ON p.id = j.entity_key AND p.tenant_id = j.tenant_id',
                'p.reversed_at IS NOT NULL',
                "CONCAT('The payment was reversed in SADMS', IF(p.reversal_reason IS NULL OR p.reversal_reason = '', '', CONCAT(': ', p.reversal_reason)))",
            ],
            'REFUND' => [
                'JOIN refunds f ON f.id = j.entity_key AND f.tenant_id = j.tenant_id',
                'f.corrected_at IS NOT NULL',
                "CONCAT('The refund was corrected in SADMS', IF(f.correction_reason IS NULL OR f.correction_reason = '', '', CONCAT(': ', f.correction_reason)))",
            ],
        ];
        foreach ($sources as $type => [$join, $condition, $reason]) {
            $cancelType = TallyDocuments::CANCEL_OF[$type];
            $rows = Database::select(
                "SELECT j.id, j.entity_key, j.label, j.document_date, j.amount, j.voucher_number, $reason AS reason
                   FROM tally_sync_jobs j $join
                  WHERE j.tenant_id = :t AND j.entity_type = :type AND j.status = 'SYNCED' AND $condition
                    AND NOT EXISTS (SELECT 1 FROM tally_sync_jobs c
                                     WHERE c.tenant_id = j.tenant_id AND c.entity_type = :cancel AND c.entity_key = j.entity_key)
                  LIMIT " . (self::BATCH + 1),
                ['t' => $tenantId, 'type' => $type, 'cancel' => $cancelType]);
            foreach (self::batch($rows, $stats) as $row) {
                $stats['created']++;
                $jobId = self::insertVoucher($tenantId, ['type' => $cancelType, 'key' => (string) $row['entity_key'],
                    'label' => 'Cancel ' . lcfirst((string) $row['label']), 'date' => (string) $row['document_date'],
                    'amount' => $row['amount'] === null ? null : (string) $row['amount'], 'number' => (string) $row['voucher_number'],
                    'status' => 'PENDING', 'meta' => ['reason' => mb_substr((string) $row['reason'], 0, 400)]]);
                self::setDeps($jobId, [(string) $row['id']]);
            }
        }
    }

    /** Why an invoice given to the CA in an Excel batch is not sent — or null when it is in no batch. */
    private static function caBatchReason(string $tenantId, string $invoiceId): ?string
    {
        $batch = Database::scalar(
            'SELECT MIN(b.batch_number) FROM ca_export_batch_invoices bi
               JOIN ca_export_batches b ON b.id = bi.batch_id AND b.tenant_id = bi.tenant_id
              WHERE bi.tenant_id = :t AND bi.invoice_id = :i', ['t' => $tenantId, 'i' => $invoiceId]);

        return $batch === null ? null : sprintf('Already given to the CA in Excel batch B%04d — not sent again, so Tally does not get it '
            . 'twice. Use "Send anyway" only if the CA never imported that file.', (int) $batch);
    }

    /**
     * The start date governs what is waiting, not only what is queued next. Moved later — typically at go-live, after
     * the CA's test queued earlier documents — a waiting voucher dated before it is skipped (the CA has those already);
     * moved back, it is queued again with its own number, unless it went to the CA in an Excel batch meanwhile.
     * "Dated before" is the very test the planner queues by. Only vouchers never handed to the agent are touched — one
     * that was handed out may already be in Tally — and never one the admin queued again by hand, a cancellation or a
     * master.
     */
    private static function applyStartDate(string $tenantId, array $settings): void
    {
        $from = (string) $settings['syncFromDate'];
        $now = Clock::utc();
        $reason = sprintf('Dated before the start date in the settings (%s) — not sent. Moving the start date back queues it again.',
            (new \DateTimeImmutable($from))->format('j M Y'));
        $rules = [ // type => [join to its document, its date as the planner compares it, the start in the same form]
            'SALES_INVOICE' => ['JOIN invoices d ON d.id = j.entity_key AND d.tenant_id = j.tenant_id', 'd.invoice_date', self::utcStartOf($from)],
            'CREDIT_NOTE' => ['JOIN credit_notes d ON d.id = j.entity_key AND d.tenant_id = j.tenant_id', 'COALESCE(d.finalized_at, d.created_at)', self::utcStartOf($from)],
            'RECEIPT' => ['JOIN payments d ON d.id = j.entity_key AND d.tenant_id = j.tenant_id', 'd.paid_on', $from . ' 00:00:00'],
            'REFUND' => ['JOIN refunds d ON d.id = j.entity_key AND d.tenant_id = j.tenant_id', 'd.payout_date', $from],
        ];
        foreach ($rules as $type => [$join, $date, $start]) {
            $back = Database::select(
                "SELECT j.id, j.entity_key FROM tally_sync_jobs j $join
                  WHERE j.tenant_id = :t AND j.entity_type = :type AND j.status = 'SKIPPED' AND j.error_code = 'BEFORE_START_DATE' AND $date >= :start",
                ['t' => $tenantId, 'type' => $type, 'start' => $start]);
            foreach ($back as $job) {
                $ca = $type === 'SALES_INVOICE' && $settings['skipCaExported'] === true ? self::caBatchReason($tenantId, (string) $job['entity_key']) : null;
                Database::update('tally_sync_jobs', $ca === null
                    ? ['status' => 'PENDING', 'error_code' => null, 'status_reason' => 'Back within the start date — queued again.', 'updated_at' => $now]
                    : ['error_code' => 'IN_CA_EXPORT', 'status_reason' => $ca, 'updated_at' => $now],
                    'id = :id AND tenant_id = :t', ['id' => $job['id'], 't' => $tenantId]);
            }
            Database::run(
                "UPDATE tally_sync_jobs j $join
                    SET j.status = 'SKIPPED', j.error_code = 'BEFORE_START_DATE', j.status_reason = :reason, j.next_attempt_at = NULL, j.updated_at = :now
                  WHERE j.tenant_id = :t AND j.entity_type = :type AND j.status IN ('PENDING', 'FAILED') AND j.attempts = 0
                    AND j.resolved_by_user_id IS NULL AND $date < :start",
                ['reason' => $reason, 'now' => $now, 't' => $tenantId, 'type' => $type, 'start' => $start]);
        }
    }

    /**
     * Waiting or refused jobs whose document changed under them are not sent. (Jobs being sent finish first.)
     *
     * Only a job never handed to the agent (attempts = 0) is skipped as "not sent". One handed out before may already be
     * in Tally — its answer can be lost (the hand-out expired, or the connection broke after TallyPrime took it) — and a
     * cancellation is planned only for what is known to be there (SYNCED). So it is never skipped: it needs attention
     * with CHECK_IN_TALLY, naming the voucher; the admin cancels it in Tally if it is there, then marks the item handled
     * outside the agent. A late answer to its last hand-out still settles it (TallySyncQueue::recordResult()).
     */
    private static function skipOvertaken(string $tenantId, array $settings): void
    {
        $now = Clock::utc();
        $rules = [ // [type, join to its document, overtaken when, never handed out, handed out before]
            ['SALES_INVOICE', 'JOIN invoices i ON i.id = j.entity_key AND i.tenant_id = j.tenant_id JOIN orders o ON o.id = i.order_id AND o.tenant_id = i.tenant_id',
                "(o.status IN ('CANCELLED', 'REJECTED') OR o.deleted_at IS NOT NULL)", 'The order was cancelled before this invoice reached Tally — not sent.',
                'The order was cancelled in SADMS after this invoice was handed to the agent'],
            ['CREDIT_NOTE', 'JOIN credit_notes cn ON cn.id = j.entity_key AND cn.tenant_id = j.tenant_id',
                "cn.status <> 'ISSUED'", 'The credit note is no longer issued — not sent.',
                'The credit note is no longer issued in SADMS, but it was handed to the agent before'],
            ['RECEIPT', 'JOIN payments p ON p.id = j.entity_key AND p.tenant_id = j.tenant_id',
                'p.reversed_at IS NOT NULL', 'The payment was reversed before it reached Tally — not sent.',
                'The payment was reversed in SADMS after this receipt was handed to the agent'],
            ['REFUND', 'JOIN refunds f ON f.id = j.entity_key AND f.tenant_id = j.tenant_id',
                'f.corrected_at IS NOT NULL', 'The refund was corrected before it reached Tally — not sent.',
                'The refund was corrected in SADMS after it was handed to the agent'],
        ];
        foreach ($rules as [$type, $join, $condition, $notSent, $handedOut]) {
            $mayBeInTally = Database::select(
                "SELECT j.id, j.voucher_number, j.document_date, j.meta_json FROM tally_sync_jobs j $join
                  WHERE j.tenant_id = :t AND j.entity_type = :type AND j.status IN ('PENDING', 'FAILED') AND j.attempts > 0
                    AND COALESCE(j.error_code, '') <> 'CHECK_IN_TALLY' AND $condition",
                ['t' => $tenantId, 'type' => $type]);
            foreach ($mayBeInTally as $job) {
                $reason = sprintf('%s, so it may already be in Tally. Check whether %s voucher %s dated %s is in Tally; if it is, cancel it there. '
                    . 'Then mark this item as handled outside the agent (Skip).', $handedOut, TallyDocuments::voucherTypeOf($type, $job, $settings),
                    $job['voucher_number'], (new \DateTimeImmutable((string) $job['document_date']))->format('j M Y'));
                Database::update('tally_sync_jobs', ['status' => 'FAILED', 'error_code' => 'CHECK_IN_TALLY', 'status_reason' => $reason,
                    'next_attempt_at' => null, 'updated_at' => $now],
                    "id = :id AND tenant_id = :t AND status IN ('PENDING', 'FAILED')", ['id' => $job['id'], 't' => $tenantId]);
            }
            Database::run(
                "UPDATE tally_sync_jobs j $join
                    SET j.status = 'SKIPPED', j.status_reason = :reason, j.error_code = NULL, j.next_attempt_at = NULL, j.updated_at = :now
                  WHERE j.tenant_id = :t AND j.entity_type = :type AND j.status IN ('PENDING', 'FAILED') AND j.attempts = 0 AND $condition",
                ['reason' => $notSent, 'now' => $now, 't' => $tenantId, 'type' => $type]);
        }
    }

    // ---- Requirements (masters and the invoice a payment is against) -------------------------------------------

    /**
     * The jobs that must be in Tally before this one, creating any master job not queued yet. Called when a voucher is
     * queued and again just before it is handed to the agent, so a settings change (ledger names, invoice mode) is
     * always applied.
     *
     * @return list<string> job ids
     */
    public static function requirements(array $job, array $settings): array
    {
        $tenantId = (string) $job['tenant_id'];
        $key = (string) $job['entity_key'];
        $ids = [];

        switch ($job['entity_type']) {
            case 'SALES_INVOICE':
                $inv = Database::selectOne('SELECT retailer_id, order_id, cgst_amount, sgst_amount, igst_amount, cess_amount, round_off
                    FROM invoices WHERE id = :id AND tenant_id = :t', ['id' => $key, 't' => $tenantId]);
                if ($inv === null) {
                    return [];
                }
                $ids[] = self::ensureParty($tenantId, (string) $inv['retailer_id'], $settings);
                $lines = Database::select('SELECT product_id, tax_rate FROM order_items WHERE order_id = :o', ['o' => $inv['order_id']]);
                array_push($ids, ...self::lineRequirements($tenantId, $lines, $settings, false), ...self::taxRequirements($tenantId, $inv, $settings));
                break;

            case 'CREDIT_NOTE':
                $cn = Database::selectOne('SELECT retailer_id, invoice_id, cgst_amount, sgst_amount, igst_amount, cess_amount, round_off
                    FROM credit_notes WHERE id = :id AND tenant_id = :t', ['id' => $key, 't' => $tenantId]);
                if ($cn === null) {
                    return [];
                }
                $ids[] = self::ensureParty($tenantId, (string) $cn['retailer_id'], $settings);
                $lines = Database::select('SELECT oi.product_id, cni.tax_rate FROM credit_note_items cni JOIN order_items oi ON oi.id = cni.order_item_id
                    WHERE cni.credit_note_id = :id', ['id' => $key]);
                array_push($ids, ...self::lineRequirements($tenantId, $lines, $settings, true), ...self::taxRequirements($tenantId, $cn, $settings));
                array_push($ids, ...self::invoiceRequirement($tenantId, (string) $cn['invoice_id'], $settings));
                break;

            case 'RECEIPT':
            case 'REFUND':
                $row = $job['entity_type'] === 'RECEIPT'
                    ? Database::selectOne('SELECT retailer_id, order_id, method FROM payments WHERE id = :id AND tenant_id = :t', ['id' => $key, 't' => $tenantId])
                    : Database::selectOne('SELECT retailer_id, order_id, method FROM refunds WHERE id = :id AND tenant_id = :t', ['id' => $key, 't' => $tenantId]);
                if ($row === null) {
                    return [];
                }
                $ids[] = self::ensureParty($tenantId, (string) $row['retailer_id'], $settings);
                $ids[] = self::ensureLedger($tenantId, $row['method'] === 'CASH' ? 'CASH' : 'BANK',
                    TallySyncSettings::moneyLedgerFor($settings, (string) $row['method']), $settings);
                if ($row['order_id'] !== null) {
                    $invoiceId = Database::scalar('SELECT id FROM invoices WHERE order_id = :o AND tenant_id = :t', ['o' => $row['order_id'], 't' => $tenantId]);
                    if (is_string($invoiceId)) {
                        array_push($ids, ...self::invoiceRequirement($tenantId, $invoiceId, $settings));
                    }
                }
                break;

            default:
                if (in_array($job['entity_type'], TallyDocuments::CANCEL_OF, true)) {
                    $base = Database::scalar('SELECT id FROM tally_sync_jobs WHERE tenant_id = :t AND entity_type = :type AND entity_key = :k',
                        ['t' => $tenantId, 'type' => array_search($job['entity_type'], TallyDocuments::CANCEL_OF, true), 'k' => $key]);
                    if (is_string($base)) {
                        $ids[] = $base;
                    }
                }
        }

        return array_values(array_unique($ids));
    }

    /**
     * A receipt, refund or credit note is posted against its invoice only once that invoice is in Tally through this
     * sync. An invoice in scope but not queued yet is queued now; a skipped invoice (cancelled, given to the CA, or
     * before the start date) is no requirement — the payment then goes "On Account".
     *
     * @return list<string>
     */
    private static function invoiceRequirement(string $tenantId, string $invoiceId, array $settings): array
    {
        $job = Database::selectOne("SELECT id, status FROM tally_sync_jobs WHERE tenant_id = :t AND entity_type = 'SALES_INVOICE' AND entity_key = :k",
            ['t' => $tenantId, 'k' => $invoiceId]);
        if ($job === null) {
            $row = Database::selectOne(
                'SELECT i.id, i.invoice_number, i.invoice_date, i.total_amount, i.retailer_id,
                        o.status AS order_status, o.deleted_at AS order_deleted_at, s.invoice_business_date AS snap_date
                   FROM invoices i
                   JOIN orders o ON o.id = i.order_id AND o.tenant_id = i.tenant_id
                   LEFT JOIN invoice_issue_snapshots s ON s.invoice_id = i.id AND s.tenant_id = i.tenant_id
                  WHERE i.id = :id AND i.tenant_id = :t AND i.invoice_date >= :from',
                ['id' => $invoiceId, 't' => $tenantId, 'from' => self::utcStartOf((string) $settings['syncFromDate'])]);
            if ($row === null) {
                return []; // before the start date: never sent by this sync
            }
            $stats = ['created' => 0, 'skipped' => 0, 'more' => false];
            $job = ['id' => self::planInvoiceRow($tenantId, $row, $settings, $stats)];
            $job['status'] = (string) Database::scalar('SELECT status FROM tally_sync_jobs WHERE id = :id', ['id' => $job['id']]);
        }

        return $job['status'] === 'SKIPPED' ? [] : [(string) $job['id']];
    }

    /** @return list<string> */
    private static function lineRequirements(string $tenantId, array $lines, array $settings, bool $isReturn): array
    {
        $ids = [];
        foreach ($lines as $line) {
            $ids[] = self::ensureLedger($tenantId, 'SALES', TallySyncSettings::salesLedgerFor($settings, (string) $line['tax_rate'], $isReturn), $settings);
            if ($settings['invoiceMode'] === 'ITEM') {
                $ids[] = self::ensureStockItem($tenantId, (string) $line['product_id'], $settings);
            }
        }

        return $ids;
    }

    /** @return list<string> */
    private static function taxRequirements(string $tenantId, array $header, array $settings): array
    {
        $ids = [];
        foreach (['cgst_amount' => ['CGST', 'cgstLedger'], 'sgst_amount' => ['SGST', 'sgstLedger'], 'igst_amount' => ['IGST', 'igstLedger'],
            'cess_amount' => ['CESS', 'cessLedger'], 'round_off' => ['ROUND_OFF', 'roundOffLedger']] as $col => [$role, $key]) {
            if (bccomp((string) $header[$col], '0', 2) !== 0) {
                $ids[] = self::ensureLedger($tenantId, $role, (string) $settings[$key], $settings);
            }
        }

        return $ids;
    }

    // ---- Masters ---------------------------------------------------------------------------------------------

    public static function ensureParty(string $tenantId, string $retailerId, array $settings): string
    {
        $existing = self::jobId($tenantId, 'PARTY', $retailerId);
        if ($existing !== null) {
            return $existing;
        }
        $r = Database::selectOne('SELECT shop_name, code FROM retailers WHERE id = :id AND tenant_id = :t', ['id' => $retailerId, 't' => $tenantId]);
        $name = self::uniqueName($tenantId, ['PARTY', 'LEDGER'], (string) ($r['shop_name'] ?? ''),
            [(string) ($r['code'] ?? ''), substr($retailerId, 0, 8)], self::configuredLedgerNames($settings));

        return self::insertMaster($tenantId, 'PARTY', $retailerId, $name, [], $settings);
    }

    public static function ensureStockItem(string $tenantId, string $productId, array $settings): string
    {
        $existing = self::jobId($tenantId, 'STOCK_ITEM', $productId);
        if ($existing !== null) {
            return $existing;
        }
        $p = Database::selectOne(
            'SELECT p.name, p.sku, u.code AS unit_code, u.name AS unit_name, u.decimal_places
               FROM products p LEFT JOIN units u ON u.id = p.unit_id WHERE p.id = :id AND p.tenant_id = :t',
            ['id' => $productId, 't' => $tenantId]);
        // The unit is fixed when the stock item is first queued: a Tally stock item's base unit never changes.
        $unit = trim((string) ($p['unit_code'] ?? ''));
        $unit = $unit === '' ? 'NOS' : $unit;
        $unitJob = self::ensureUnit($tenantId, $unit, $p['unit_name'] ?? null, (int) ($p['decimal_places'] ?? 0), $settings);
        $name = self::uniqueName($tenantId, ['STOCK_ITEM'], (string) ($p['name'] ?? ''), [(string) ($p['sku'] ?? ''), substr($productId, 0, 8)], []);
        $jobId = self::insertMaster($tenantId, 'STOCK_ITEM', $productId, $name, ['unit' => $unit], $settings);
        self::setDeps($jobId, [$unitJob]);

        return $jobId;
    }

    public static function ensureUnit(string $tenantId, string $code, ?string $formalName, int $decimals, array $settings): string
    {
        return self::jobId($tenantId, 'UNIT', $code)
            ?? self::insertMaster($tenantId, 'UNIT', $code, $code, ['formalName' => trim((string) $formalName) !== '' ? trim((string) $formalName) : $code,
                'decimals' => $decimals], $settings);
    }

    public static function ensureLedger(string $tenantId, string $role, string $name, array $settings): string
    {
        return self::jobId($tenantId, 'LEDGER', $name) ?? self::insertMaster($tenantId, 'LEDGER', $name, $name, ['role' => $role], $settings);
    }

    /** A Tally name not used by another master of the same kind (Tally names are case-insensitive). */
    private static function uniqueName(string $tenantId, array $types, string $base, array $suffixes, array $reserved): string
    {
        $base = self::cleanName($base);
        $base = $base === '' ? 'Unnamed' : $base;
        $candidates = [$base];
        foreach ($suffixes as $suffix) {
            $suffix = self::cleanName($suffix);
            if ($suffix !== '') {
                $candidates[] = mb_substr($base, 0, 100 - mb_strlen($suffix) - 3) . " ($suffix)";
            }
        }
        for ($n = 2; $n < 1000; $n++) {
            $candidates[] = mb_substr($base, 0, 92) . " ($n)";
        }
        $reservedLower = array_map('mb_strtolower', $reserved);
        [$in, $params] = self::inList($types, 'ty');
        foreach ($candidates as $candidate) {
            if (in_array(mb_strtolower($candidate), $reservedLower, true)) {
                continue;
            }
            $taken = Database::scalar("SELECT 1 FROM tally_sync_jobs WHERE tenant_id = :t AND entity_type IN ($in) AND tally_name = :n LIMIT 1",
                $params + ['t' => $tenantId, 'n' => $candidate]);
            if ($taken === null) {
                return $candidate;
            }
        }

        return $base . ' ' . substr(Uuid::v4(), 0, 8);
    }

    public static function cleanName(string $name): string
    {
        $name = preg_replace('/[\x00-\x1F\x7F]/u', '', $name) ?? '';
        $name = trim(preg_replace('/\s+/u', ' ', $name) ?? '');

        return mb_substr($name, 0, 100);
    }

    /** @return list<string> */
    public static function configuredLedgerNames(array $settings): array
    {
        $names = [];
        foreach (TallySyncSettings::LEDGER_KEYS as $key) {
            $value = (string) $settings[$key];
            if ($value !== '' && !str_contains($value, '{rate}')) {
                $names[] = $value;
            }
        }

        return $names;
    }

    // ---- Rows ---------------------------------------------------------------------------------------------------

    private static function insertMaster(string $tenantId, string $type, string $key, string $name, array $meta, array $settings): string
    {
        $create = $settings['createMasters'] === true;
        $id = Uuid::v4();
        $now = Clock::utc();
        try {
            Database::insert('tally_sync_jobs', [
                'id' => $id, 'tenant_id' => $tenantId, 'entity_type' => $type, 'entity_key' => $key,
                'label' => mb_substr($name, 0, 200), 'tally_name' => $name,
                'meta_json' => $meta === [] ? null : json_encode($meta, JSON_UNESCAPED_UNICODE),
                'priority' => self::PRIORITY[$type], 'status' => $create ? 'PENDING' : 'SKIPPED',
                'status_reason' => $create ? null : 'Not created by SADMS (setting "create masters" is off): it must already exist in Tally with exactly this name.',
                'created_at' => $now, 'updated_at' => $now,
            ]);
        } catch (\PDOException $e) {
            $existing = self::jobId($tenantId, $type, $key);
            if ($existing !== null) {
                return $existing;
            }
            throw $e;
        }

        return $id;
    }

    /** @param array{type:string,key:string,label:string,date:?string,amount:?string,status:string,number?:?string,seq?:?int,reason?:?string,code?:?string,meta?:array} $j */
    private static function insertVoucher(string $tenantId, array $j): string
    {
        $id = Uuid::v4();
        $now = Clock::utc();
        Database::insert('tally_sync_jobs', [
            'id' => $id, 'tenant_id' => $tenantId, 'entity_type' => $j['type'], 'entity_key' => $j['key'],
            'label' => mb_substr($j['label'], 0, 200), 'document_date' => $j['date'], 'amount' => $j['amount'],
            'voucher_number' => $j['number'] ?? null, 'seq_no' => $j['seq'] ?? null,
            'meta_json' => ($j['meta'] ?? []) === [] ? null : json_encode($j['meta'], JSON_UNESCAPED_UNICODE),
            'priority' => self::PRIORITY[$j['type']], 'status' => $j['status'],
            'status_reason' => $j['reason'] ?? null, 'error_code' => $j['code'] ?? null,
            'created_at' => $now, 'updated_at' => $now,
        ]);

        return $id;
    }

    /** @return array{number:string,seq:int} */
    private static function nextNumber(string $tenantId, string $type): array
    {
        $seq = 1 + (int) Database::scalar('SELECT COALESCE(MAX(seq_no), 0) FROM tally_sync_jobs WHERE tenant_id = :t AND entity_type = :type',
            ['t' => $tenantId, 'type' => $type]);

        return ['number' => self::NUMBER_PREFIX[$type] . str_pad((string) $seq, 5, '0', STR_PAD_LEFT), 'seq' => $seq];
    }

    /** Replace a job's dependency rows. Only a filter for picking ready jobs; readiness is re-checked at hand-out. */
    public static function setDeps(string $jobId, array $dependsOn): void
    {
        Database::run('DELETE FROM tally_sync_job_deps WHERE job_id = :j', ['j' => $jobId]);
        foreach (array_unique($dependsOn) as $dep) {
            if ($dep !== $jobId) {
                Database::run('INSERT IGNORE INTO tally_sync_job_deps (job_id, depends_on_job_id) VALUES (:j, :d)', ['j' => $jobId, 'd' => $dep]);
            }
        }
    }

    /**
     * Requirements not yet in Tally: waiting (PENDING / IN_FLIGHT) or failed. SYNCED and SKIPPED count as met.
     *
     * @return list<array{id:string,entity_type:string,label:string,status:string}>
     */
    public static function unmet(array $jobIds): array
    {
        if ($jobIds === []) {
            return [];
        }
        [$in, $params] = self::inList($jobIds, 'd');

        return Database::select("SELECT id, entity_type, label, status FROM tally_sync_jobs WHERE id IN ($in) AND status IN ('PENDING', 'IN_FLIGHT', 'FAILED')", $params);
    }

    public static function job(string $id): array
    {
        return Database::selectOne('SELECT * FROM tally_sync_jobs WHERE id = :id', ['id' => $id]) ?? throw new \RuntimeException('Sync job vanished.');
    }

    private static function jobId(string $tenantId, string $type, string $key): ?string
    {
        $id = Database::scalar('SELECT id FROM tally_sync_jobs WHERE tenant_id = :t AND entity_type = :type AND entity_key = :k',
            ['t' => $tenantId, 'type' => $type, 'k' => $key]);

        return is_string($id) ? $id : null;
    }

    /** Rows of one bounded discovery query; flags that more remain. */
    private static function batch(array $rows, array &$stats): array
    {
        if (count($rows) > self::BATCH) {
            $stats['more'] = true;
            array_pop($rows);
        }

        return $rows;
    }

    private static function methodLabel(string $method): string
    {
        return match ($method) {
            'CASH' => 'Cash', 'UPI' => 'UPI', 'CHEQUE' => 'Cheque', 'BANK_TRANSFER' => 'Bank transfer', default => ucfirst(strtolower($method)),
        };
    }

    /** @return array{0:string,1:array<string,string>} */
    public static function inList(array $values, string $prefix): array
    {
        $params = [];
        foreach (array_values($values) as $i => $v) {
            $params["{$prefix}{$i}"] = (string) $v;
        }

        return [implode(', ', array_map(static fn (string $k): string => ":$k", array_keys($params))), $params];
    }
}
