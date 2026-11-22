<?php declare(strict_types=1);

namespace App\Domain;

use App\Core\Audit;
use App\Core\Database;
use App\Core\HttpException;
use App\Support\Uuid;

/**
 * Tally sync settings — which Tally company, from which date, and the names of the Tally ledgers and voucher types
 * the agent posts to. One JSON value per tenant in the existing `settings` table (key 'tally.sync'), the same
 * no-migration approach as PaymentSettings. Every read and write takes the tenant id from the caller (the admin's
 * session, or the agent token's tenant), never from the request body.
 *
 * Ledger and voucher-type names must match the CA's Tally company exactly. The defaults are the plain names most CAs
 * use; the admin changes them on the Tally Sync screen. Nothing is posted until sync is enabled, and enabling
 * requires a Tally company name and a start date.
 */
final class TallySyncSettings
{
    private const KEY = 'tally.sync';

    /** Item invoices carry stock items (Tally inventory); accounting invoices post only to ledgers. */
    public const INVOICE_MODES = ['ITEM', 'ACCOUNTING'];

    /** Text settings: key => [default, max length, required]. */
    private const TEXT = [
        'companyName' => ['', 200, false],
        'salesVoucherType' => ['Sales', 100, true],
        'creditNoteVoucherType' => ['Credit Note', 100, true],
        'receiptVoucherType' => ['Receipt', 100, true],
        'paymentVoucherType' => ['Payment', 100, true],
        'partyGroup' => ['Sundry Debtors', 100, true],
        'stockGroup' => ['', 100, false],
        // May contain {rate} for one sales ledger per GST rate, e.g. "Sales @ {rate}%".
        'salesLedger' => ['Sales', 100, true],
        // Empty = credit notes use the sales ledger.
        'salesReturnLedger' => ['', 100, false],
        'cgstLedger' => ['CGST', 100, true],
        'sgstLedger' => ['SGST', 100, true],
        'igstLedger' => ['IGST', 100, true],
        'cessLedger' => ['Cess', 100, true],
        'roundOffLedger' => ['Round Off', 100, true],
        'cashLedger' => ['Cash', 100, true],
        'bankLedger' => ['Bank', 100, true],
        // Empty = the bank ledger.
        'upiLedger' => ['', 100, false],
        'chequeLedger' => ['', 100, false],
        'bankTransferLedger' => ['', 100, false],
    ];

    /** Switches: key => default. */
    private const FLAGS = [
        'enabled' => false,
        // Invoices already handed to the CA in an Excel batch are probably in Tally already — never post them twice.
        'skipCaExported' => true,
        'syncReceipts' => true,
        'syncCreditNotes' => true,
        'syncRefunds' => true,
        // Off = parties, stock items, units and ledgers must already exist in Tally; master jobs are skipped.
        'createMasters' => true,
        // HSN and GST rate on created stock items.
        'itemGstDetails' => true,
    ];

    /** Settings that change which ledgers a voucher posts to — part of the dependency fingerprint. */
    public const LEDGER_KEYS = ['salesLedger', 'salesReturnLedger', 'cgstLedger', 'sgstLedger', 'igstLedger', 'cessLedger',
        'roundOffLedger', 'cashLedger', 'bankLedger', 'upiLedger', 'chequeLedger', 'bankTransferLedger'];

    /** @return array<string,mixed> */
    public static function defaults(): array
    {
        $out = [];
        foreach (self::FLAGS as $key => $default) {
            $out[$key] = $default;
        }
        foreach (self::TEXT as $key => [$default]) {
            $out[$key] = $default;
        }
        $out['syncFromDate'] = null;
        $out['invoiceMode'] = 'ITEM';

        return $out;
    }

    /** @return array<string,mixed> stored values over defaults; unknown stored keys are dropped */
    public static function forTenant(string $tenantId): array
    {
        $raw = Database::scalar('SELECT value FROM settings WHERE tenant_id = :t AND `key` = :k', ['t' => $tenantId, 'k' => self::KEY]);
        $stored = is_string($raw) ? json_decode($raw, true) : null;
        $settings = self::defaults();
        if (is_array($stored)) {
            foreach ($settings as $key => $default) {
                if (array_key_exists($key, $stored)) {
                    $settings[$key] = $stored[$key];
                }
            }
        }

        return $settings;
    }

    /**
     * Partial update: only the keys present in $input change. Validates the merged result as a whole.
     *
     * @return array<string,mixed> the saved settings
     */
    public static function save(string $tenantId, array $input): array
    {
        $before = self::forTenant($tenantId);
        $merged = $before;
        $errors = [];

        foreach (self::FLAGS as $key => $_) {
            if (array_key_exists($key, $input)) {
                if (!is_bool($input[$key])) {
                    $errors[$key] = ['Choose on or off.'];
                    continue;
                }
                $merged[$key] = $input[$key];
            }
        }
        foreach (self::TEXT as $key => [$_default, $max, $required]) {
            if (!array_key_exists($key, $input)) {
                continue;
            }
            $value = $input[$key];
            if ($value !== null && !is_string($value)) {
                $errors[$key] = ['Enter text.'];
                continue;
            }
            $value = self::clean((string) ($value ?? ''));
            if (mb_strlen($value) > $max) {
                $errors[$key] = ["Use at most $max characters."];
                continue;
            }
            if ($required && $value === '') {
                $errors[$key] = ['This name is required — it must match the name in Tally.'];
                continue;
            }
            $merged[$key] = $value;
        }
        if (array_key_exists('invoiceMode', $input)) {
            if (!in_array($input['invoiceMode'], self::INVOICE_MODES, true)) {
                $errors['invoiceMode'] = ['Choose item invoices or accounting invoices.'];
            } else {
                $merged['invoiceMode'] = $input['invoiceMode'];
            }
        }
        if (array_key_exists('syncFromDate', $input)) {
            $date = $input['syncFromDate'];
            if ($date === null || $date === '') {
                $merged['syncFromDate'] = null;
            } elseif (!is_string($date) || ($d = \DateTimeImmutable::createFromFormat('!Y-m-d', $date)) === false || $d->format('Y-m-d') !== $date) {
                $errors['syncFromDate'] = ['Choose a valid date.'];
            } else {
                $merged['syncFromDate'] = $date;
            }
        }

        foreach (['salesLedger', 'salesReturnLedger'] as $key) {
            if (preg_match('/[{}]/', str_replace('{rate}', '', (string) $merged[$key])) === 1) {
                $errors[$key] = ['Only {rate} may be used in braces.'];
            }
        }
        // Distinct ledgers for distinct jobs: the same name for CGST and SGST would post both taxes to one ledger.
        $taxNames = array_map('mb_strtolower', [$merged['cgstLedger'], $merged['sgstLedger'], $merged['igstLedger'], $merged['cessLedger']]);
        if (count(array_unique($taxNames)) !== 4) {
            $errors['sgstLedger'] = ['CGST, SGST, IGST and cess need four different ledgers.'];
        }
        if ($merged['enabled'] === true) {
            if ($merged['companyName'] === '') {
                $errors['companyName'] = ['Enter the Tally company name exactly as it appears in Tally before turning sync on.'];
            }
            if ($merged['syncFromDate'] === null) {
                $errors['syncFromDate'] = ['Choose the first invoice date to send to Tally before turning sync on.'];
            }
        }
        // A ledger name already given to a party would post that party's money to the wrong account.
        $ledgerNames = TallySyncPlanner::configuredLedgerNames($merged);
        if ($ledgerNames !== []) {
            [$in, $params] = TallySyncPlanner::inList($ledgerNames, 'ln');
            $clash = Database::selectOne("SELECT tally_name FROM tally_sync_jobs WHERE tenant_id = :t AND entity_type = 'PARTY' AND tally_name IN ($in) LIMIT 1",
                $params + ['t' => $tenantId]);
            if ($clash !== null) {
                foreach (self::LEDGER_KEYS as $key) {
                    if (mb_strtolower((string) $merged[$key]) === mb_strtolower((string) $clash['tally_name'])) {
                        $errors[$key] = ['"' . $clash['tally_name'] . '" is already the Tally ledger of a party. Use a different ledger name.'];
                    }
                }
            }
        }
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }

        // Waiting vouchers re-check which ledgers they need when their ledgers change (TallySyncQueue re-derives them).
        if (self::fingerprint($before) !== self::fingerprint($merged)) {
            Database::run("DELETE d FROM tally_sync_job_deps d JOIN tally_sync_jobs j ON j.id = d.job_id
                            WHERE j.tenant_id = :t AND j.status = 'PENDING' AND j.entity_type NOT IN ('UNIT', 'LEDGER', 'STOCK_ITEM', 'PARTY')",
                ['t' => $tenantId]);
        }

        Database::run(
            'INSERT INTO settings (id, tenant_id, `key`, value) VALUES (:id, :t, :k, :v)
             ON DUPLICATE KEY UPDATE value = VALUES(value)',
            ['id' => Uuid::v4(), 't' => $tenantId, 'k' => self::KEY, 'v' => json_encode($merged, JSON_UNESCAPED_UNICODE)]
        );

        $changed = [];
        foreach ($merged as $key => $value) {
            if ($before[$key] !== $value) {
                $changed[$key] = ['from' => $before[$key], 'to' => $value];
            }
        }
        if ($changed !== []) {
            Audit::record('updated', 'tally_sync_settings', $tenantId, 'Tally sync settings changed: ' . implode(', ', array_keys($changed)), $changed);
        }

        return $merged;
    }

    /** Why sync cannot run, or null when it can. */
    public static function blockedReason(array $settings): ?string
    {
        if ($settings['enabled'] !== true) {
            return 'Tally sync is turned off in SADMS.';
        }
        if ($settings['companyName'] === '' || $settings['syncFromDate'] === null) {
            return 'Tally sync settings are incomplete (company name and start date are required).';
        }

        return null;
    }

    /** Sales (or sales-return) ledger for one GST rate: "{rate}" becomes e.g. "18" or "2.5". */
    public static function salesLedgerFor(array $settings, string $rate, bool $isReturn = false): string
    {
        $template = $isReturn && $settings['salesReturnLedger'] !== '' ? $settings['salesReturnLedger'] : $settings['salesLedger'];

        return str_replace('{rate}', self::rateLabel($rate), (string) $template);
    }

    /** Cash, UPI, cheque or bank-transfer ledger for a payment / refund method. */
    public static function moneyLedgerFor(array $settings, string $method): string
    {
        return match ($method) {
            'CASH' => $settings['cashLedger'],
            'UPI' => $settings['upiLedger'] !== '' ? $settings['upiLedger'] : $settings['bankLedger'],
            'CHEQUE' => $settings['chequeLedger'] !== '' ? $settings['chequeLedger'] : $settings['bankLedger'],
            default => $settings['bankTransferLedger'] !== '' ? $settings['bankTransferLedger'] : $settings['bankLedger'],
        };
    }

    /** "18.00" -> "18", "2.50" -> "2.5", "0.25" -> "0.25". */
    public static function rateLabel(string $rate): string
    {
        $rate = trim($rate);
        if (str_contains($rate, '.')) {
            $rate = rtrim(rtrim($rate, '0'), '.');
        }

        return $rate === '' ? '0' : $rate;
    }

    /** Fingerprint of everything that decides which ledgers / voucher types a voucher uses. */
    public static function fingerprint(array $settings): string
    {
        $parts = [$settings['invoiceMode'], $settings['createMasters'] ? '1' : '0'];
        foreach (self::LEDGER_KEYS as $key) {
            $parts[] = (string) $settings[$key];
        }

        return substr(hash('sha256', implode("\x1f", $parts)), 0, 16);
    }

    private static function clean(string $value): string
    {
        // Tally names: no control characters, single spaces.
        $value = preg_replace('/[\x00-\x1F\x7F]/u', '', $value) ?? '';

        return trim(preg_replace('/\s+/u', ' ', $value) ?? '');
    }
}
