<?php declare(strict_types=1);

namespace App\Support;

/**
 * The single authority on what time it is.
 *
 * Two different clocks were in use before this existed. MySQL wrote
 * CURRENT_TIMESTAMP for `order_date` and `created_at` in UTC, while PHP wrote
 * `delivered_at`, `expires_at` and the rest through date() with the timezone
 * set to Asia/Kolkata. Columns in the same row were therefore 5 hours 30
 * minutes apart, which produced:
 *
 *  - refresh tokens that outlived their 30-day limit by 5½ hours;
 *  - delivered orders timestamped in the future relative to the database, so a
 *    date-bounded incentive window silently missed them;
 *  - a daily incentive bucket shifted twice — once by the storage skew and
 *    again by the CONVERT_TZ that assumed storage was UTC — moving a day's
 *    volume, and the payout attached to it, onto the wrong day.
 *
 * The rule now: STORE UTC, DISPLAY AND BUCKET IN IST. Nothing writes a local
 * time to the database. A business day is an explicit conversion, because
 * "today" for a distributor in Pune is not "today" in UTC between 00:00 and
 * 05:30 IST.
 */
final class Clock
{
    /** The business timezone. Order books, targets and daily incentives use it. */
    public const BUSINESS_TZ = 'Asia/Kolkata';

    /** MySQL's offset form of the same thing, for CONVERT_TZ. */
    public const BUSINESS_OFFSET = '+05:30';

    /** Now, in UTC — the only format written to a datetime column. */
    public static function utc(): string
    {
        return gmdate('Y-m-d H:i:s');
    }

    /** A UTC timestamp offset from now, for expiries. */
    public static function utcIn(int $seconds): string
    {
        return gmdate('Y-m-d H:i:s', time() + $seconds);
    }

    /** Today's date as the business would write it (IST), e.g. 2026-08-04. */
    public static function businessDate(string $format = 'Y-m-d', string $modify = ''): string
    {
        $now = new \DateTimeImmutable('now', new \DateTimeZone(self::BUSINESS_TZ));

        if ($modify !== '') {
            $now = $now->modify($modify);
        }

        return $now->format($format);
    }

    /**
     * Business date $date ('Y-m-d', IST) as the half-open UTC range [00:00 IST, next day 00:00 IST) that stored UTC
     * timestamps are compared with (P32: dashboard "Today's Bookings" and the Orders list `bookedOn` filter share it).
     *
     * @return array{0: string, 1: string}
     */
    public static function businessDayRangeUtc(string $date): array
    {
        $start = new \DateTimeImmutable($date . ' 00:00:00', new \DateTimeZone(self::BUSINESS_TZ));
        $utc = new \DateTimeZone('UTC');

        return [$start->setTimezone($utc)->format('Y-m-d H:i:s'), $start->modify('+1 day')->setTimezone($utc)->format('Y-m-d H:i:s')];
    }

    /** First day of the current business month. */
    public static function monthStart(string $modify = ''): string
    {
        return self::businessDate('Y-m-01', $modify);
    }

    /** Last day of the current business month. */
    public static function monthEnd(string $modify = ''): string
    {
        return self::businessDate('Y-m-t', $modify);
    }
}
