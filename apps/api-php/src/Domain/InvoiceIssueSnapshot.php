<?php declare(strict_types=1);

namespace App\Domain;

use App\Core\Database;
use App\Support\Clock;

/**
 * The buyer details and India business date a tax invoice was issued with — frozen once, at issue.
 * Buyer-side counterpart of DocumentSellerSnapshot; schema and rationale in
 * database/migrations/2026_10_05_invoice_issue_snapshots.sql. The ONE place that writes or reads that table.
 *
 * Captured inside OrderService::raiseInvoice()'s transaction, immediately after the invoice insert, so an
 * invoice issued from now on cannot exist without it (a failed capture rolls the invoice back). raiseInvoice()
 * returns early for an order that already has an invoice, so a retry never captures twice; the primary key on
 * invoice_id refuses a duplicate regardless. There is deliberately no update method: reprinting or exporting
 * reads this row and never refreshes it from the current retailer.
 *
 * An invoice issued before this existed has NO row. Callers fall back to the current retailer record for those
 * and must say so — nothing here invents a historical copy.
 */
final class InvoiceIssueSnapshot
{
    public static function captureAtIssue(string $tenantId, string $invoiceId, string $retailerId, ?string $deliveryAddressId): void
    {
        // ONE statement: buyer, delivery address and the India business date of the STORED issuance timestamp
        // (read from the row just inserted, never re-taken), copied in a single INSERT ... SELECT. Kept to one
        // query because this runs per invoice inside batch dispatch, whose per-member query cost is bounded
        // (7E3E2 tests). The fixed +05:30 offset is exact for Asia/Kolkata (no daylight saving) and needs no
        // MySQL time-zone tables; businessDate() below is the same conversion in PHP.
        $inserted = Database::run(
            "INSERT INTO invoice_issue_snapshots
                    (invoice_id, tenant_id, retailer_id, party_name, gstin, delivery_address_id, address_line1, city, pincode,
                     state_code, invoice_business_date, business_timezone, captured_at)
             SELECT i.id, i.tenant_id, r.id, r.shop_name, NULLIF(TRIM(r.gstin), ''), ra.id, NULLIF(TRIM(ra.address_line1), ''),
                    NULLIF(TRIM(ra.city), ''), NULLIF(TRIM(ra.pincode), ''), NULLIF(TRIM(ra.state_code), ''),
                    DATE(CONVERT_TZ(i.invoice_date, '+00:00', :offset)), :tz, UTC_TIMESTAMP(3)
               FROM invoices i
               JOIN retailers r ON r.id = :r AND r.tenant_id = i.tenant_id
               LEFT JOIN retailer_addresses ra ON ra.id = :a AND ra.retailer_id = r.id
              WHERE i.id = :id AND i.tenant_id = :t",
            ['id' => $invoiceId, 't' => $tenantId, 'r' => $retailerId, 'a' => $deliveryAddressId ?? '',
                'offset' => Clock::BUSINESS_OFFSET, 'tz' => Clock::BUSINESS_TZ]
        )->rowCount();

        if ($inserted !== 1) {
            throw new \RuntimeException('Cannot capture invoice buyer details: invoice or retailer not found for this tenant.');
        }
    }

    /** @return array<string,?string>|null null for a legacy invoice issued before snapshots existed */
    public static function find(string $tenantId, string $invoiceId): ?array
    {
        return Database::selectOne(
            'SELECT invoice_id, retailer_id, party_name, gstin, delivery_address_id, address_line1, city, pincode, state_code,
                    invoice_business_date, business_timezone, captured_at
               FROM invoice_issue_snapshots WHERE invoice_id = :id AND tenant_id = :t',
            ['id' => $invoiceId, 't' => $tenantId]
        );
    }

    /**
     * The inputs DocumentBuilder::taxInvoice() renders, with the frozen buyer and business date applied when a
     * snapshot exists. Legacy invoices (no snapshot) are returned unchanged — the same live retailer/address and
     * the same printed date they have always had.
     *
     * @return array{0:array,1:?array,2:array} [$retailer, $address, $invoice]
     */
    public static function applyToDocument(?array $snapshot, array $retailer, ?array $address, array $invoice): array
    {
        if ($snapshot === null) {
            return [$retailer, $address, $invoice];
        }

        $retailer['shop_name'] = $snapshot['party_name'];
        $retailer['gstin'] = $snapshot['gstin'];
        $address = [
            'address_line1' => $snapshot['address_line1'],
            'city' => $snapshot['city'],
            'pincode' => $snapshot['pincode'],
            'state_code' => $snapshot['state_code'],
        ];
        $invoice['business_date'] = $snapshot['invoice_business_date'];

        return [$retailer, $address, $invoice];
    }

    /** Asia/Kolkata calendar date of a stored UTC timestamp. */
    public static function businessDate(string $utcTimestamp): string
    {
        return (new \DateTimeImmutable($utcTimestamp, new \DateTimeZone('UTC')))
            ->setTimezone(new \DateTimeZone(Clock::BUSINESS_TZ))->format('Y-m-d');
    }
}
