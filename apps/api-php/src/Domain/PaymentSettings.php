<?php declare(strict_types=1);

namespace App\Domain;

use App\Core\Audit;
use App\Core\Database;
use App\Core\HttpException;
use App\Support\Uuid;

/**
 * P21 — the business's own UPI receiving details (UPI ID + payee name), shown to the driver as a payment QR.
 *
 * Stored in the existing per-tenant `settings` key/value table (unique tenant_id + key, cascades with the tenant) —
 * no migration. Deliberately NOT on `tenants`: those fields print on invoices and their saves are gated by the document
 * seller-snapshot rule (CompanyController); a UPI ID is not a document field. Every read and write takes the tenant id
 * from the authenticated user, so one tenant's details can never be read or changed by another.
 *
 * Nothing here records, verifies or reconciles a payment — it only says where a customer may send money.
 */
final class PaymentSettings
{
    private const KEY_UPI_ID = 'payments.upi_id';
    private const KEY_PAYEE = 'payments.upi_payee_name';

    /** name@handle — the NPCI VPA shape (letters, digits, dot, hyphen, underscore before @; a letter-led handle after). */
    private const UPI_ID_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9._-]{1,255}@[A-Za-z][A-Za-z0-9]{1,63}$/';

    /** @return array{upiId:?string,payeeName:?string,configured:bool} */
    public static function forTenant(string $tenantId): array
    {
        $rows = Database::select(
            'SELECT `key`, value FROM settings WHERE tenant_id = :t AND `key` IN (:a, :b)',
            ['t' => $tenantId, 'a' => self::KEY_UPI_ID, 'b' => self::KEY_PAYEE]
        );
        $values = array_column($rows, 'value', 'key');
        $upiId = self::clean($values[self::KEY_UPI_ID] ?? null);
        $payee = self::clean($values[self::KEY_PAYEE] ?? null);
        // Only a stored value that is still valid counts: an invalid one must never reach a QR code.
        $configured = $upiId !== null && $payee !== null && preg_match(self::UPI_ID_PATTERN, $upiId) === 1;

        return ['upiId' => $configured ? $upiId : null, 'payeeName' => $configured ? $payee : null, 'configured' => $configured];
    }

    /**
     * Set both, or clear both (null/empty for both). Admin-only — enforced by the controller and route.
     *
     * @return array{upiId:?string,payeeName:?string,configured:bool}
     */
    public static function save(string $tenantId, mixed $upiId, mixed $payeeName): array
    {
        $upiId = self::clean(is_string($upiId) ? $upiId : null);
        $payee = self::clean(is_string($payeeName) ? $payeeName : null);

        if (($upiId === null) !== ($payee === null)) {
            throw HttpException::validation(['upiId' => ['Enter both the UPI ID and the payee name, or clear both.']]);
        }
        if ($upiId !== null && preg_match(self::UPI_ID_PATTERN, $upiId) !== 1) {
            throw HttpException::validation(['upiId' => ['Enter a UPI ID like businessname@bankhandle.']]);
        }
        if ($payee !== null && (mb_strlen($payee) < 2 || mb_strlen($payee) > 100 || preg_match("/^[\\p{L}\\p{M}\\p{N} .,&'()\\/-]+$/u", $payee) !== 1)) {
            throw HttpException::validation(['payeeName' => ['Enter the business name as registered for UPI (2–100 letters, numbers, spaces, . , & \' ( ) / -).']]);
        }

        $before = self::forTenant($tenantId);
        Database::transaction(static function () use ($tenantId, $upiId, $payee): void {
            foreach ([self::KEY_UPI_ID => $upiId, self::KEY_PAYEE => $payee] as $key => $value) {
                if ($value === null) {
                    Database::run('DELETE FROM settings WHERE tenant_id = :t AND `key` = :k', ['t' => $tenantId, 'k' => $key]);
                } else {
                    Database::run(
                        'INSERT INTO settings (id, tenant_id, `key`, value) VALUES (:id, :t, :k, :v)
                         ON DUPLICATE KEY UPDATE value = VALUES(value)',
                        ['id' => Uuid::v4(), 't' => $tenantId, 'k' => $key, 'v' => $value]
                    );
                }
            }
        });
        $after = self::forTenant($tenantId);

        Audit::record('updated', 'payment_settings', $tenantId, $after['configured']
            ? 'Business UPI details set to ' . $after['upiId'] . ' (' . $after['payeeName'] . ')'
            : 'Business UPI details cleared', ['from' => $before, 'to' => $after]);

        return $after;
    }

    private static function clean(?string $v): ?string
    {
        $v = $v === null ? '' : trim($v);

        return $v === '' ? null : $v;
    }
}
