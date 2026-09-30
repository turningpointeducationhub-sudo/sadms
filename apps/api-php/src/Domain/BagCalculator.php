<?php declare(strict_types=1);

namespace App\Domain;

use App\Support\Money;

/**
 * A sold line's quantity, converted to BAG equivalents.
 *
 * Reads only the order_item's OWN snapshot columns (`unit_code`, `quantity`,
 * `bag_size_kg`, `bag_size_pieces`) — never a product's current
 * configuration. A product's Bag size can change after the sale; the
 * snapshot is what makes a historical order's Bag figure permanent instead
 * of quietly drifting every time someone edits a product.
 *
 * KG and PCS lines are never combined before converting: each is turned into
 * a Bag-equivalent number first, and only Bag-equivalents are ever summed —
 * mixing raw KG with raw pieces first would be meaningless.
 *
 * null means "not convertible" (missing/zero conversion factor, or a unit
 * with no Bag concept at all) — distinct from 0, which would read as "zero
 * Bags sold" when the real answer is "this line cannot be expressed in
 * Bags." Nothing here decides what to do with a null; that is a caller
 * concern (exclude it, show "—", whatever fits the screen).
 *
 * Two scales, one rule: round only once, at the very end.
 *
 * equivalent() — and any sum of its results — stays at INTERNAL_SCALE. A
 * threshold engine comparing an aggregate against a target must compare at
 * this precision, never against numbers already rounded per line: 10 KG
 * split across three 10/3 lines is mathematically 10.000000 Bags, but
 * rounding each line to 3dp first and then adding gives 9.999 — a real
 * quantity landing one thousandth under its own target. display() is the
 * one place DISPLAY_SCALE rounding happens, applied once, after every line
 * that belongs together has already been summed.
 */
final class BagCalculator
{
    /**
     * Internal working precision — for a single line and for the running sum
     * of many. Deliberately finer than what a person reads, so aggregating
     * dozens of lines never drifts below the true mathematical total.
     */
    public const INTERNAL_SCALE = 6;

    /** The precision shown to a person or written to a report. */
    public const DISPLAY_SCALE = 3;

    /**
     * @param array{unit_code?: string|null, quantity?: string|int|float|null,
     *              bag_size_kg?: string|int|float|null, bag_size_pieces?: string|int|null} $orderItem
     * @return string|null At INTERNAL_SCALE precision — round with display() before showing it to anyone.
     */
    public static function equivalent(array $orderItem): ?string
    {
        $unitCode = (string) ($orderItem['unit_code'] ?? '');
        $quantity = (string) ($orderItem['quantity'] ?? '0');

        return match ($unitCode) {
            // The quantity already IS Bags — nothing to divide.
            'BAG' => self::round($quantity),
            'KG' => self::divideIfPositive($quantity, $orderItem['bag_size_kg'] ?? null),
            'PCS' => self::divideIfPositive($quantity, $orderItem['bag_size_pieces'] ?? null),
            default => null,
        };
    }

    /**
     * INTERNAL_SCALE value (a single equivalent(), or the bcmath sum of
     * several via Money::add) -> the DISPLAY_SCALE string a screen or report
     * shows. The only rounding step a caller should ever apply on the way
     * to a human.
     */
    public static function display(string $value): string
    {
        return Money::round($value, self::DISPLAY_SCALE);
    }

    private static function divideIfPositive(string $quantity, string|int|float|null $divisor): ?string
    {
        if ($divisor === null) {
            return null;
        }

        $divisor = (string) $divisor;

        if (Money::compare($divisor, '0') <= 0) {
            return null;
        }

        return self::round(Money::div($quantity, $divisor));
    }

    private static function round(string $value): string
    {
        return Money::round($value, self::INTERNAL_SCALE);
    }
}
