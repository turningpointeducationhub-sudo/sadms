<?php declare(strict_types=1);

namespace App\Domain;

use App\Core\Database;
use App\Support\Uuid;

/**
 * Gap-free sequential numbering, e.g. SO/2026-27/00042.
 *
 * Indian tax invoices must be sequential and unbroken, so this cannot be a
 * timestamp or a random id. The counter row is locked inside the caller's
 * transaction, so two simultaneous orders serialise on it and can never take
 * the same number.
 */
final class DocumentNumber
{
    public static function next(string $tenantId, string $documentType, string $prefix): string
    {
        $year = self::financialYear();

        // Lock (or create) the counter for this tenant, type and year.
        $row = Database::selectOne(
            'SELECT id, current_value FROM number_sequences
              WHERE tenant_id = :t AND document_type = :d AND financial_year = :y
              FOR UPDATE',
            ['t' => $tenantId, 'd' => $documentType, 'y' => $year]
        );

        if ($row === null) {
            Database::insert('number_sequences', [
                'id' => Uuid::v4(),
                'tenant_id' => $tenantId,
                'document_type' => $documentType,
                'financial_year' => $year,
                'prefix' => $prefix,
                'current_value' => 1,
            ]);

            $value = 1;
        } else {
            $value = (int) $row['current_value'] + 1;
            Database::update('number_sequences', ['current_value' => $value], 'id = :id', ['id' => $row['id']]);
        }

        return sprintf('%s/%s/%05d', $prefix, $year, $value);
    }

    /** Indian financial year: April to March, rendered as 2026-27. */
    public static function financialYear(?\DateTimeInterface $when = null): string
    {
        $when ??= new \DateTimeImmutable('now');
        $year = (int) $when->format('Y');
        $month = (int) $when->format('n');

        $start = $month >= 4 ? $year : $year - 1;

        return sprintf('%d-%02d', $start, ($start + 1) % 100);
    }
}
