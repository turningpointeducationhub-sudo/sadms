<?php declare(strict_types=1);

namespace App\Domain;

use App\Core\Database;
use App\Core\HttpException;
use App\Support\Money;

/**
 * P47 — customer-facing Product Price List: the data behind the PDF.
 *
 * READ-ONLY. Every call reads the live tables at the moment of the request; nothing is cached, stored or
 * precomputed, so a price saved in Products is in the very next download (no stale file can exist to reuse).
 *
 * THE PRICE: products.retailer_price — the "Retailer price (PTR)" field of the Products form ("What you bill the
 * shop"), shown as "Rate" in the Products list, written by ProductController::store()/update() and read by
 * OrderService::create() as the default billing rate. It is the only retail price a product has: per-retailer
 * price_list_items overrides are customer-specific and are NOT edited in Products, so they never appear here.
 *
 * THE UNIT: every product has exactly ONE selling unit (products.unit_id -> units) and ONE retailer price for it.
 * pack_size is only "Units per case" (logistics) with no price of its own, so no pack price is printed or derived.
 * The rows are nevertheless built as (product, unit, price) so a future per-unit price table only adds rows here.
 *
 * MISSING vs ZERO: retailer_price is NOT NULL DEFAULT 0.00 in the current schema, so a stored price is always a
 * number. A NULL (only possible if the column is ever made nullable or a join yields nothing) prints "Price on
 * request"; a saved 0.00 prints ₹0.00 — the two are never merged.
 */
final class PriceListService
{
    public const PRICE_ON_REQUEST = 'Price on request';

    /**
     * The company's active salespersons (the same set as /sales-executives/options) with their saved contact
     * number — the number the PDF will print.
     *
     * @return list<array{id:string,name:string,employeeCode:string,phone:?string}>
     */
    public static function salespersons(string $tenantId): array
    {
        $rows = Database::select(
            'SELECT se.id, u.name, se.employee_code, u.phone
               FROM sales_executives se
               JOIN users u ON u.id = se.user_id AND u.deleted_at IS NULL
              WHERE se.tenant_id = :tenant AND se.deleted_at IS NULL AND se.is_active = 1
              ORDER BY u.name ASC, se.employee_code ASC
              LIMIT 500',
            ['tenant' => $tenantId]
        );

        return array_map(static fn (array $r): array => [
            'id' => (string) $r['id'],
            'name' => (string) $r['name'],
            'employeeCode' => (string) $r['employee_code'],
            'phone' => self::cleanPhone($r['phone']),
        ], $rows);
    }

    /**
     * One salesperson, resolved strictly inside the caller's company. Another company's id, an inactive or deleted
     * salesperson, and an unknown id are all the same 404 — the response never confirms that a foreign id exists.
     *
     * @return array{id:string,name:string,employeeCode:string,phone:string}
     */
    public static function resolveSalesperson(string $tenantId, string $salesExecutiveId): array
    {
        foreach (self::salespersons($tenantId) as $person) {
            if ($person['id'] === $salesExecutiveId) {
                if ($person['phone'] === null) {
                    throw HttpException::businessRule('salesExecutiveId',
                        $person['name'] . ' has no contact number saved. Add a mobile number in Sales Executives → Edit, then download again.');
                }

                return $person;
            }
        }

        throw HttpException::notFound('Salesperson');
    }

    /**
     * The full customer-facing catalogue: every active, non-deleted product of the company, regardless of stock
     * (out-of-stock products are still sold) and regardless of any search, filter or page on the Products screen
     * (this takes no such parameters). Sorted alphabetically by product name.
     *
     * @return list<array{name:string,unit:string,price:?string,taxInclusive:bool}>
     */
    public static function catalogue(string $tenantId): array
    {
        $rows = Database::select(
            'SELECT p.name, p.retailer_price, p.is_tax_inclusive, u.name AS unit_name, u.code AS unit_code
               FROM products p
               LEFT JOIN units u ON u.id = p.unit_id AND u.tenant_id = p.tenant_id
              WHERE p.tenant_id = :tenant AND p.deleted_at IS NULL AND p.is_active = 1
              ORDER BY p.name ASC, u.name ASC, p.id ASC',
            ['tenant' => $tenantId]
        );

        return array_map(static function (array $r): array {
            $unit = trim((string) ($r['unit_name'] ?? ''));
            if ($unit === '') {
                $unit = trim((string) ($r['unit_code'] ?? ''));
            }

            return [
                'name' => (string) $r['name'],
                'unit' => $unit === '' ? '—' : $unit,
                'price' => $r['retailer_price'] === null ? null : (string) $r['retailer_price'],
                'taxInclusive' => (int) $r['is_tax_inclusive'] === 1,
            ];
        }, $rows);
    }

    /**
     * What the dialog shows before downloading: how many rows the PDF will carry and how many will print ₹0.00
     * (so a placeholder zero is noticed before the list goes to a customer).
     *
     * @return array{products:int,zeroPriced:int,priceOnRequest:int}
     */
    public static function summary(string $tenantId): array
    {
        $rows = self::catalogue($tenantId);
        $zero = 0;
        $missing = 0;
        foreach ($rows as $row) {
            if ($row['price'] === null) {
                $missing++;
            } elseif (Money::compare($row['price'], '0') === 0) {
                $zero++;
            }
        }

        return ['products' => count($rows), 'zeroPriced' => $zero, 'priceOnRequest' => $missing];
    }

    /**
     * The GST statement the configuration actually supports. products.is_tax_inclusive ("Prices include GST" in the
     * Products form) is what OrderService passes to Gst::line(), so it does decide how the printed price is billed.
     *   'inclusive' / 'exclusive' — every listed product agrees: one line above the table.
     *   'mixed' — products differ: each price carries its own short label.
     *   null — no products: nothing is claimed.
     */
    public static function gstMode(array $rows): ?string
    {
        if ($rows === []) {
            return null;
        }
        $inclusive = count(array_filter($rows, static fn (array $r): bool => $r['taxInclusive']));

        return match (true) {
            $inclusive === count($rows) => 'inclusive',
            $inclusive === 0 => 'exclusive',
            default => 'mixed',
        };
    }

    /** "1250" -> "₹1,250.00", "125000.5" -> "₹1,25,000.50" (Indian digit grouping); null -> "Price on request". */
    public static function formatInr(?string $amount): string
    {
        if ($amount === null || trim($amount) === '' || !is_numeric($amount)) {
            return self::PRICE_ON_REQUEST;
        }

        // Two decimals via Money (bcmath on the decimal string) — never through float.
        $fixed = Money::money(trim($amount));
        $negative = str_starts_with($fixed, '-');
        $fixed = ltrim($fixed, '-');
        [$int, $dec] = array_pad(explode('.', $fixed, 2), 2, '');
        $dec = substr(str_pad($dec, 2, '0'), 0, 2);
        $int = ltrim($int, '0') === '' ? '0' : ltrim($int, '0');

        if (strlen($int) > 3) {
            $last3 = substr($int, -3);
            $rest = substr($int, 0, -3);
            $rest = (string) preg_replace('/\B(?=(\d{2})+(?!\d))/', ',', $rest);
            $int = $rest . ',' . $last3;
        }

        return ($negative ? '-' : '') . '₹' . $int . '.' . $dec;
    }

    /** Product_Price_List_<SafeName>_<YYYY-MM-DD>.pdf — ASCII letters/digits/underscore only in the name. */
    public static function filename(string $salespersonName, string $date): string
    {
        $safe = (string) preg_replace('/[^A-Za-z0-9]+/', '_', $salespersonName);
        $safe = trim($safe, '_');
        if ($safe === '') {
            // A wholly non-Latin name (e.g. Devanagari) leaves nothing filename-safe.
            $safe = 'Salesperson';
        }

        return 'Product_Price_List_' . substr($safe, 0, 60) . '_' . $date . '.pdf';
    }

    private static function cleanPhone(mixed $phone): ?string
    {
        $phone = trim((string) ($phone ?? ''));

        return $phone === '' ? null : $phone;
    }
}
