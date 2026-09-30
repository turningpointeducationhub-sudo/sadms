<?php declare(strict_types=1);

namespace App\Core;

/**
 * The signed-in user, for the life of one request.
 *
 * Holds tenant_id as well as the user, because every query in the system is
 * scoped by it. Nothing reads a tenant id from the request body — a payload
 * that names a different organisation must never be believed.
 */
final class Auth
{
    private static ?array $user = null;

    public static function set(array $user): void
    {
        self::$user = $user;
    }

    public static function check(): bool
    {
        return self::$user !== null;
    }

    public static function user(): array
    {
        if (self::$user === null) {
            throw HttpException::unauthorized();
        }

        return self::$user;
    }

    public static function id(): string
    {
        return self::user()['id'];
    }

    public static function tenantId(): string
    {
        return self::user()['tenant_id'];
    }

    public static function role(): string
    {
        return self::user()['role'];
    }

    public static function isAdmin(): bool
    {
        return self::role() === 'SUPER_ADMIN';
    }

    /** The sales_executives.id for this user, or null if they are not one. */
    public static function salesExecutiveId(): ?string
    {
        return self::user()['sales_executive_id'] ?? null;
    }

    /** The retailers.id for this user, or null. */
    public static function retailerId(): ?string
    {
        return self::user()['retailer_id'] ?? null;
    }

    /** The drivers.id for this user, or null — Vehicle Planning Phase 5A. */
    public static function driverId(): ?string
    {
        return self::user()['driver_id'] ?? null;
    }

    public static function requireRole(string ...$roles): void
    {
        if (!in_array(self::role(), $roles, true)) {
            throw HttpException::forbidden('Your role does not permit that.');
        }
    }

    /**
     * Row-level scope for order-shaped queries.
     *
     * An executive sees the orders they raised; a retailer sees only their own.
     * Returned as SQL fragment plus bindings so it can be ANDed into any query
     * — applied IN THE QUERY, because filtering a list is not access control.
     *
     * @return array{0:string,1:array<string,string>}
     */
    public static function orderScope(string $alias = 'o'): array
    {
        return match (self::role()) {
            'SALES_EXECUTIVE' => [
                "AND {$alias}.sales_executive_id = :scope_exec",
                ['scope_exec' => self::salesExecutiveId() ?? '__none__'],
            ],
            'RETAILER' => [
                "AND {$alias}.retailer_id = :scope_retailer",
                ['scope_retailer' => self::retailerId() ?? '__none__'],
            ],
            'SUPER_ADMIN' => ['', []],
            // Any other role (DRIVER, or one added later) sees no orders through order-shaped queries unless a rule
            // is added here deliberately — never the whole company by default (2026-09-29 handover finding OBS-1).
            default => ['AND 1 = 0', []],
        };
    }
}
