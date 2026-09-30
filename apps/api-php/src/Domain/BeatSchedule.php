<?php declare(strict_types=1);

namespace App\Domain;

use App\Core\Database;
use App\Support\Clock;

/**
 * One executive's beat(s) for one weekday, and their whole owned pool.
 *
 * `sales_executive_routes.weekday` is the sole authority for "who covers
 * what, on which day" — `routes.visit_day` is a separate, legacy, per-beat
 * field this deliberately never reads. `is_default` marks the one beat that
 * automatically becomes active at punch-in for a given weekday; a weekday
 * with more than one beat and no chosen default has none — this class never
 * guesses one by array order or row id.
 *
 * SalesExecutiveController's "My Beat Today", AttendanceController's daily
 * view, and BeatChangeRequestController's request validation all need this
 * same resolution, so it lives here once rather than as SQL scattered across
 * three controllers that could quietly drift apart.
 */
final class BeatSchedule
{
    /**
     * @return list<array{id: string, name: string, code: string, area_name: ?string, is_default: int}>
     */
    public static function forWeekday(string $executiveId, string $tenantId, int $weekday): array
    {
        return Database::select(
            'SELECT r.id, r.name, r.code, a.name AS area_name, ser.is_default
               FROM sales_executive_routes ser
               JOIN routes r ON r.id = ser.route_id
               LEFT JOIN areas a ON a.id = r.area_id
              WHERE ser.sales_executive_id = :exec AND ser.weekday = :weekday
                AND r.tenant_id = :tenant AND r.deleted_at IS NULL AND r.is_active = 1
              ORDER BY r.name',
            ['exec' => $executiveId, 'weekday' => $weekday, 'tenant' => $tenantId]
        );
    }

    /** Today's beats, resolved from the IST business day. */
    public static function today(string $executiveId, string $tenantId): array
    {
        return self::forWeekday($executiveId, $tenantId, (int) Clock::businessDate('N'));
    }

    /**
     * The ONE default beat for a weekday, or null.
     *
     * Null covers two distinct situations the caller must not conflate: no
     * beat at all scheduled that day, or more than one beat scheduled with no
     * default chosen between them (an ambiguous day, left for an admin to
     * resolve explicitly rather than guessed here).
     */
    public static function defaultForWeekday(string $executiveId, string $tenantId, int $weekday): ?array
    {
        $row = Database::selectOne(
            'SELECT r.id, r.name, r.code, a.name AS area_name
               FROM sales_executive_routes ser
               JOIN routes r ON r.id = ser.route_id
               LEFT JOIN areas a ON a.id = r.area_id
              WHERE ser.sales_executive_id = :exec AND ser.weekday = :weekday AND ser.is_default = 1
                AND r.tenant_id = :tenant AND r.deleted_at IS NULL AND r.is_active = 1
              LIMIT 1',
            ['exec' => $executiveId, 'weekday' => $weekday, 'tenant' => $tenantId]
        );

        return $row ?? null;
    }

    /** Today's default beat. */
    public static function defaultToday(string $executiveId, string $tenantId): ?array
    {
        return self::defaultForWeekday($executiveId, $tenantId, (int) Clock::businessDate('N'));
    }

    /**
     * Every beat this executive owns, across every weekday, deduplicated —
     * the pool a beat-change request may be drawn from. Not "today's beats":
     * the client's own example requests yesterday's missed beat on today.
     *
     * @return list<array{id: string, name: string, code: string, area_name: ?string}>
     */
    public static function pool(string $executiveId, string $tenantId): array
    {
        return Database::select(
            'SELECT DISTINCT r.id, r.name, r.code, a.name AS area_name
               FROM sales_executive_routes ser
               JOIN routes r ON r.id = ser.route_id
               LEFT JOIN areas a ON a.id = r.area_id
              WHERE ser.sales_executive_id = :exec
                AND r.tenant_id = :tenant AND r.deleted_at IS NULL AND r.is_active = 1
              ORDER BY r.name',
            ['exec' => $executiveId, 'tenant' => $tenantId]
        );
    }

    /** Whether a route id is anywhere in this executive's own pool — the one check every beat-change validation reduces to. */
    public static function ownsRoute(string $executiveId, string $tenantId, string $routeId): bool
    {
        return Database::scalar(
            'SELECT 1 FROM sales_executive_routes ser
               JOIN routes r ON r.id = ser.route_id
              WHERE ser.sales_executive_id = :exec AND ser.route_id = :route
                AND r.tenant_id = :tenant AND r.deleted_at IS NULL AND r.is_active = 1
              LIMIT 1',
            ['exec' => $executiveId, 'route' => $routeId, 'tenant' => $tenantId]
        ) !== null;
    }
}
