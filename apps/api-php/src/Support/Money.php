<?php declare(strict_types=1);

namespace App\Support;

/**
 * Decimal arithmetic, via bcmath.
 *
 * Every figure in this system that represents money or weight passes through
 * here. PHP's native arithmetic is binary floating point: `0.1 + 0.2` is not
 * `0.3`, and across thousands of invoice lines that produces invoices off by
 * paise and a reconciliation nobody can explain.
 *
 * Values are carried as STRINGS, not floats. Casting to float to "tidy up" at
 * any point reintroduces exactly the error this class exists to avoid.
 */
final class Money
{
    /** Currency scale. Two paise-accurate decimal places. */
    public const SCALE = 2;

    /** Weight scale. Grams matter when incentives are measured in KG. */
    public const WEIGHT_SCALE = 3;

    /** Rate scale, for per-unit incentive rates. */
    public const RATE_SCALE = 4;

    public static function of(string|int|float|null $value): string
    {
        if ($value === null) {
            return '0';
        }

        // A float argument has already lost precision before it arrived, but
        // callers do pass literals; render it at full precision rather than
        // through PHP's default 14-digit string conversion.
        if (is_float($value)) {
            return rtrim(rtrim(sprintf('%.10F', $value), '0'), '.') ?: '0';
        }

        return (string) $value;
    }

    public static function add(string ...$values): string
    {
        $total = '0';
        foreach ($values as $value) {
            $total = bcadd($total, self::of($value), 10);
        }

        return $total;
    }

    public static function sub(string $a, string $b): string
    {
        return bcsub(self::of($a), self::of($b), 10);
    }

    public static function mul(string $a, string $b): string
    {
        return bcmul(self::of($a), self::of($b), 10);
    }

    public static function div(string $a, string $b): string
    {
        if (bccomp(self::of($b), '0', 10) === 0) {
            return '0';
        }

        return bcdiv(self::of($a), self::of($b), 10);
    }

    public static function compare(string $a, string $b): int
    {
        return bccomp(self::of($a), self::of($b), 10);
    }

    public static function isZero(string $value): bool
    {
        return bccomp(self::of($value), '0', 10) === 0;
    }

    /**
     * Round half-up to a scale.
     *
     * bcmath truncates rather than rounds, so 1.005 would become 1.00 and every
     * invoice would be a paisa light. Adding half of the last retained place
     * before truncating gives commercial rounding, which is what an invoice
     * requires.
     */
    public static function round(string $value, int $scale = self::SCALE): string
    {
        $value = self::of($value);
        $half = '0.' . str_repeat('0', $scale) . '5';

        return bccomp($value, '0', 10) >= 0
            ? bcadd($value, $half, $scale)
            : bcsub($value, $half, $scale);
    }

    /**
     * Whole units, truncated toward zero — a full Bag count from a
     * fractional Bag-equivalent, never rounded up. bcdiv at scale 0 already
     * truncates rather than rounds, which is exactly floor() for the
     * non-negative quantities this application deals in; the function exists
     * so a caller reads "floor" rather than has to know that bcmath detail.
     */
    public static function floor(string $value): string
    {
        return bcdiv(self::of($value), '1', 0);
    }

    /** Currency, rounded to paise. */
    public static function money(string $value): string
    {
        return self::round($value, self::SCALE);
    }

    /** Weight, rounded to grams. */
    public static function weight(string $value): string
    {
        return self::round($value, self::WEIGHT_SCALE);
    }

    /** For JSON output, where a numeric type is expected. */
    public static function toFloat(string $value): float
    {
        return (float) self::of($value);
    }
}
