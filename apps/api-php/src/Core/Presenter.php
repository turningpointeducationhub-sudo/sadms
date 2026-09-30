<?php declare(strict_types=1);

namespace App\Core;

/**
 * Database row -> JSON, at the API boundary.
 *
 * Two conversions, both load-bearing:
 *
 *  1. snake_case columns become camelCase keys, because that is what the
 *     React app was written against.
 *
 *  2. DECIMAL columns become NUMBERS.
 *
 * PDO hands back DECIMAL as a string, and deliberately so — a decimal can
 * exceed float precision, and every internal calculation here uses bcmath on
 * those strings. But JSON is where that has to stop: the frontend charts a
 * `weightKg` and reduces a `revenue`, and given "480.000" recharts renders
 * nothing while `sum + value` silently concatenates. Casting at the boundary
 * keeps precision inside the application and gives the client the type it
 * expects.
 *
 * The lists below are explicit rather than pattern-matched. A rule like
 * "anything ending in _amount" quietly catches the next column somebody adds
 * with that suffix and a different meaning.
 */
final class Presenter
{
    /** Columns rendered as a JSON number with decimals. */
    private const DECIMALS = [
        'mrp', 'rate', 'value', 'price', 'amount', 'subtotal', 'quantity', 'balance_after',
        'distributor_price', 'retailer_price', 'purchase_price', 'purchase_price',
        'discount_amount', 'discount_percent', 'taxable_amount', 'cgst_amount', 'sgst_amount',
        'igst_amount', 'cess_amount', 'round_off', 'total_amount', 'unit_price', 'line_total',
        'total_weight_kg', 'total_volume_ltr', 'total_quantity', 'weight_kg', 'volume_ltr',
        'stock_qty', 'available_qty', 'committed_qty',
        'reorder_level', 'min_order_qty', 'credit_limit', 'outstanding_amount',
        'paid_amount', 'tax_rate', 'cess_rate', 'target_value', 'achieved_value',
        'incentive_amount', 'rate_per_unit', 'min_quantity', 'max_payout', 'monthly_target',
        'from_percent', 'to_percent', 'buy_quantity', 'free_quantity', 'min_order_value',
        'tax_rate_value', 'latitude', 'longitude', 'dispatch_latitude', 'dispatch_longitude', 'opening_balance',
        'self_target_kg', 'self_target_volume_ltr', 'achieved_kg', 'achieved_volume_ltr',
        'bag_size_kg', 'reward_amount', 'original_rate', 'requested_rate',
        'max_weight_kg', 'max_volume_ltr', 'vehicle_max_weight_kg', 'vehicle_max_volume_ltr',
    ];

    /** Columns rendered as a JSON integer. */
    private const INTEGERS = [
        'item_count', 'pack_size', 'sort_order', 'decimal_places', 'visit_day',
        'priority', 'current_value', 'retailer_count', 'unread_count', 'credit_days',
        'bag_size_pieces',
    ];

    /** Columns rendered as a JSON boolean. */
    private const BOOLEANS = [
        'is_active', 'is_default', 'is_tax_inclusive', 'is_free_item', 'is_inter_state',
        'allow_direct_ordering', 'must_change_password', 'successful', 'has_pending_rate_request',
        // Vehicle Planning Phase 6E3A — structured POD evidence exceptions.
        'photo_exception_flag', 'signature_exception_flag',
    ];

    /** @param array<string,mixed> $row */
    public static function row(array $row): array
    {
        $out = [];

        foreach ($row as $key => $value) {
            $out[self::camel($key)] = self::cast($key, $value);
        }

        return $out;
    }

    /** @param array<int,array<string,mixed>> $rows */
    public static function rows(array $rows): array
    {
        return array_map([self::class, 'row'], $rows);
    }

    public static function camel(string $column): string
    {
        return lcfirst(str_replace(' ', '', ucwords(str_replace('_', ' ', $column))));
    }

    private static function cast(string $column, mixed $value): mixed
    {
        // A null stays null: zero is a real figure and must not stand in for
        // "not set", particularly on a credit limit or a reorder level.
        if ($value === null) {
            return null;
        }

        if (in_array($column, self::BOOLEANS, true)) {
            return (bool) $value;
        }

        if (in_array($column, self::INTEGERS, true)) {
            return (int) $value;
        }

        if (in_array($column, self::DECIMALS, true)) {
            return (float) $value;
        }

        return $value;
    }
}
