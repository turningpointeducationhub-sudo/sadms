<?php declare(strict_types=1);

namespace App\Domain;

use App\Core\Auth;
use App\Core\Database;
use App\Core\HttpException;
use App\Support\Uuid;

/**
 * On-hand stock versus what is actually free to sell.
 *
 * `products.stock_qty` is what is physically in the warehouse, and it only
 * moves when an order is DISPATCHED — deliberately, so an approved order can
 * still be cancelled with nothing having left the building. The consequence is
 * that stock_qty answers "what do we hold", never "what may I promise": an
 * order raised this morning for 280 of the 290 we hold changes that number not
 * at all, and the next person to look sees 290 and sells it again. Both orders
 * are accepted and the collision surfaces days later, at dispatch, as an order
 * that cannot be fulfilled.
 *
 * So availability subtracts what is already spoken for:
 *
 *     available = stock_qty - (quantities on orders that have not yet shipped)
 *
 * PENDING, APPROVED and PACKED are the statuses that hold stock without having
 * taken it. DISPATCHED and beyond have already been deducted, and counting
 * them here would subtract the same quantity twice. CANCELLED and REJECTED
 * release their claim by virtue of not being in this list.
 *
 * One definition, used by the screens that display stock and by the check that
 * accepts an order — two copies would drift, and the drift is an oversell.
 */
final class Stock
{
    /** Promised, but still sitting in the warehouse. */
    public const COMMITTED_STATUSES = ['PENDING', 'APPROVED', 'PACKED'];

    /**
     * Correlated subquery for the quantity committed against a product.
     *
     * Written as a fragment rather than a join so it can drop into any product
     * query without disturbing its grouping — a JOIN here would multiply rows
     * and quietly break every COUNT already in place.
     *
     * @param string $alias Alias the products table carries in the outer query.
     */
    public static function committedSql(string $alias = 'p'): string
    {
        $statuses = "'" . implode("','", self::COMMITTED_STATUSES) . "'";

        return "COALESCE((SELECT SUM(oi.quantity)
                            FROM order_items oi
                            JOIN orders o ON o.id = oi.order_id
                           WHERE oi.product_id = {$alias}.id
                             AND o.tenant_id = {$alias}.tenant_id
                             AND o.status IN ({$statuses})), 0)";
    }

    /**
     * `committed_qty` and `available_qty`, ready to paste into a SELECT list.
     *
     * Not clamped at zero. A negative figure means more has been promised than
     * is held, which is worth seeing rather than rounding away.
     */
    public static function selectColumns(string $alias = 'p'): string
    {
        $committed = self::committedSql($alias);

        return "{$committed} AS committed_qty,
                ({$alias}.stock_qty - {$committed}) AS available_qty";
    }

    /**
     * What may still be sold of one product, as a decimal string.
     *
     * Read inside the same transaction as the row lock when accepting an
     * order, so a second order cannot slip between the check and the write.
     */
    public static function availableFor(string $productId, string $tenantId): string
    {
        $statuses = "'" . implode("','", self::COMMITTED_STATUSES) . "'";

        return (string) Database::scalar(
            "SELECT p.stock_qty - COALESCE((SELECT SUM(oi.quantity)
                                              FROM order_items oi
                                              JOIN orders o ON o.id = oi.order_id
                                             WHERE oi.product_id = p.id
                                               AND o.tenant_id = p.tenant_id
                                               AND o.status IN ({$statuses})), 0)
               FROM products p
              WHERE p.id = :id AND p.tenant_id = :t",
            ['id' => $productId, 't' => $tenantId]
        );
    }

    /**
     * Vehicle Planning Phase 7F2 — narrow, reusable stock-mutation
     * primitives, added specifically so DeliveryReturnService (RESTOCK) and
     * VehiclePlanService's own selective REPLAN reconsumption deduction
     * never duplicate the atomic-UPDATE-then-movement-insert shape
     * OrderService::deductStock()/restoreStock() already established.
     * OrderService's own two private methods are deliberately left
     * completely untouched — this codebase already trusts them for the
     * ordinary FIRST_TIME dispatch/cancel paths, and refactoring them to
     * share code with these new callers would risk that already-proven
     * behavior for no benefit these two paths need.
     *
     * Neither method opens its own transaction — both are always called
     * from inside a caller-owned Database::transaction() (DeliveryReturnService's
     * own order-row-locked transaction, or VehiclePlanService::attemptDispatch()'s
     * existing outer one), exactly like deductStock()/restoreStock() are.
     */

    /**
     * Unconditional +qty (no oversell concern on the way in). Returns the
     * new stock_movements row's own id and the resulting balance, so the
     * caller can link it (delivery_rejection_returns.stock_movement_id)
     * without a second read.
     */
    public static function increase(
        string $tenantId, string $productId, string $qty, string $type,
        ?string $orderId = null, ?string $reference = null, ?string $remarks = null
    ): array {
        $affected = Database::run(
            'UPDATE products SET stock_qty = stock_qty + :qty WHERE id = :id AND tenant_id = :t',
            ['qty' => $qty, 'id' => $productId, 't' => $tenantId]
        )->rowCount();

        if ($affected !== 1) {
            throw HttpException::notFound('Product');
        }

        return self::recordMovementAndReturn($tenantId, $productId, $type, $qty, $orderId, $reference, $remarks);
    }

    /**
     * Atomic, guarded −qty — the same single conditional UPDATE
     * (never read-modify-write) OrderService::deductStock() already
     * established, for exactly the same reason: two concurrent decreases
     * reading the same starting figure and writing their own answer would
     * let the second erase the first, and checking sufficiency in a
     * separate statement leaves a window a concurrent decrease can slip
     * through. Zero affected rows means insufficient stock (or, far less
     * likely given the caller already resolved the id, a genuinely missing
     * product) — either way this throws rather than silently doing nothing.
     */
    public static function decrease(
        string $tenantId, string $productId, string $qty, string $type,
        ?string $orderId = null, ?string $reference = null, ?string $remarks = null
    ): array {
        $affected = Database::run(
            'UPDATE products SET stock_qty = stock_qty - :qty
              WHERE id = :id AND tenant_id = :t AND stock_qty >= :qty2',
            ['qty' => $qty, 'id' => $productId, 't' => $tenantId, 'qty2' => $qty]
        )->rowCount();

        if ($affected !== 1) {
            $product = Database::selectOne(
                'SELECT name, stock_qty FROM products WHERE id = :id AND tenant_id = :t',
                ['id' => $productId, 't' => $tenantId]
            );
            if ($product === null) {
                throw HttpException::notFound('Product');
            }

            throw HttpException::conflict(
                'Cannot dispatch — only ' . $product['stock_qty'] . ' of "' . $product['name'] . '" remains.'
            );
        }

        // Literal negative-prefixed string — matches deductStock()'s own
        // '-' . $qty convention exactly (increase()/restoreStock() write
        // the plain positive value; decrease()/deductStock() write it
        // negated).
        return self::recordMovementAndReturn($tenantId, $productId, $type, '-' . $qty, $orderId, $reference, $remarks);
    }

    /**
     * Shared tail for increase()/decrease() — reads the balance back
     * (safe: this transaction still holds the row lock the UPDATE above
     * took, exactly like deductStock()'s own identical comment explains)
     * and writes the one stock_movements row both methods need. `$qty` is
     * written as-is (already signed by the caller's own choice of method —
     * increase() always positive, decrease() always positive-then-negated
     * here) to match deductStock()/restoreStock()'s own literal +/- string
     * convention exactly.
     */
    private static function recordMovementAndReturn(
        string $tenantId, string $productId, string $type, string $qty,
        ?string $orderId, ?string $reference, ?string $remarks
    ): array {
        $after = Database::scalar('SELECT stock_qty FROM products WHERE id = :id', ['id' => $productId]);

        $movementId = Uuid::v4();
        Database::insert('stock_movements', [
            'id' => $movementId,
            'tenant_id' => $tenantId,
            'product_id' => $productId,
            'order_id' => $orderId,
            'type' => $type,
            'quantity' => $qty,
            'balance_after' => $after,
            'reference' => $reference,
            'remarks' => $remarks,
            'created_by_user_id' => Auth::check() ? Auth::id() : null,
        ]);

        return ['movementId' => $movementId, 'balanceAfter' => (string) $after];
    }
}
