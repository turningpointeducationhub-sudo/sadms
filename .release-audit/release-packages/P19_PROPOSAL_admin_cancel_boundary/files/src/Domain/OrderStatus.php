<?php declare(strict_types=1);

namespace App\Domain;

/**
 * The order state machine.
 *
 * Enforced on the server, not merely in the UI. Without this an API client
 * could jump PENDING -> DELIVERED and skip the stock deduction and the invoice
 * entirely. The frontend asks which transitions are legal rather than keeping
 * its own copy of these rules — two copies drift, and the drift shows up as a
 * button that the server rejects.
 */
final class OrderStatus
{
    public const TRANSITIONS = [
        'PENDING'          => ['APPROVED', 'REJECTED', 'CANCELLED'],
        'APPROVED'         => ['PACKED', 'CANCELLED'],
        'PACKED'           => ['DISPATCHED', 'CANCELLED'],
        'DISPATCHED'       => ['OUT_FOR_DELIVERY', 'CANCELLED'],
        'OUT_FOR_DELIVERY' => ['DELIVERED', 'CANCELLED'],
        // Terminal. A delivered order is history; correcting it is a credit
        // note, not a status change.
        'DELIVERED'        => [],
        'CANCELLED'        => [],
        'REJECTED'         => [],
    ];

    /**
     * Which roles may move an order where.
     *
     * Fulfilment is a warehouse action and stays with the office. A shop
     * marking its own delivery complete would skip proof of delivery
     * altogether.
     */
    public const PERMITTED_BY_ROLE = [
        'SUPER_ADMIN'      => ['APPROVED', 'PACKED', 'DISPATCHED', 'OUT_FOR_DELIVERY', 'DELIVERED', 'CANCELLED', 'REJECTED'],
        'SALES_EXECUTIVE'  => ['CANCELLED'],
        'RETAILER'         => ['CANCELLED'],
    ];

    /**
     * The last statuses from which a SALES_EXECUTIVE or RETAILER may still cancel their own order (2026-09-29
     * handover finding OBS-10, proposed rule for client review). From DISPATCHED onward the stock has left and a tax
     * invoice exists; cancelling then is an office decision. OrderService::transition() enforces this under the
     * order lock (and also refuses if an invoice row exists); allowedFor() only mirrors it for the buttons.
     */
    public const FIELD_CANCELLABLE_FROM = ['PENDING', 'APPROVED', 'PACKED'];

    /** Roles bound by FIELD_CANCELLABLE_FROM. */
    public const FIELD_ROLES = ['SALES_EXECUTIVE', 'RETAILER'];

    /**
     * The transitions this role may actually request from this status — what the UI should offer as buttons.
     * Never wider than PERMITTED_BY_ROLE; the server re-checks everything in OrderService::transition().
     */
    public static function allowedFor(string $role, string $status, bool $hasInvoice): array
    {
        $permitted = self::PERMITTED_BY_ROLE[$role] ?? [];

        return array_values(array_filter(self::allowedFrom($status), static function (string $to) use ($role, $status, $hasInvoice, $permitted): bool {
            if (!in_array($to, $permitted, true)) {
                return false;
            }
            // P19 proposal: the same boundary for every role, Super Admin included.
            if ($to === 'CANCELLED') {
                return in_array($status, self::FIELD_CANCELLABLE_FROM, true) && !$hasInvoice;
            }

            return true;
        }));
    }

    public static function canTransition(string $from, string $to): bool
    {
        return in_array($to, self::TRANSITIONS[$from] ?? [], true);
    }

    public static function allowedFrom(string $status): array
    {
        return self::TRANSITIONS[$status] ?? [];
    }

    /** Statuses that count as real business — cancelled and rejected never do. */
    public const FULFILLED = ['APPROVED', 'PACKED', 'DISPATCHED', 'OUT_FOR_DELIVERY', 'DELIVERED'];

    public static function label(string $status): string
    {
        return ucfirst(strtolower(str_replace('_', ' ', $status)));
    }
}
