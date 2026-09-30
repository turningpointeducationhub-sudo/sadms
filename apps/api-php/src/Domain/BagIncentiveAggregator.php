<?php declare(strict_types=1);

namespace App\Domain;

use App\Core\Auth;
use App\Core\Database;
use App\Support\Clock;
use App\Support\Money;

/**
 * One executive's Bag-equivalent achievement over a period, computed
 * strictly from DELIVERED order_items' own historical snapshot — never a
 * live product's current Bag configuration.
 *
 * Two rules protect the arithmetic, both non-negotiable:
 *
 *  1. QUANTITIES ARE SUMMED BEFORE THEY ARE DIVIDED, PER CONVERSION BUCKET.
 *     Three 10 KG lines of the same product at 30 KG/Bag must become
 *     (10+10+10)/30 = 1 Bag, never 0+0+0 from flooring each line first. The
 *     grouping key is (product_id, unit_code, bag_size_kg, bag_size_pieces)
 *     — the conversion snapshot is PART of the key, not just the quantity —
 *     because the same product can carry a different historical Bag size
 *     across two batches of orders, and those must never be pooled as if
 *     one conversion factor applied to both.
 *
 *  2. FULL BAGS ARE FLOORED PER BUCKET, THEN SUMMED — NEVER THE REVERSE.
 *     Two different products each sitting at 0.6 of a Bag are two separate
 *     fractions of two physically different things; they cannot combine
 *     into one physical Bag. floor(0.6) + floor(0.6) = 0, not floor(1.2) =
 *     1. Progress (the fractional total) is allowed to sum freely — only
 *     the whole-Bag *incentive* count must never cross a product boundary.
 */
final class BagIncentiveAggregator
{
    /**
     * @return array{
     *   totalProgressBags: string,
     *   totalFullBags: int,
     *   groups: list<array{productId: string, unitCode: string, quantity: string, progressBags: string, fullBags: int}>
     * }
     */
    public static function aggregate(string $executiveId, string $from, string $to): array
    {
        $tz = Clock::BUSINESS_OFFSET;

        $rows = Database::select(
            "SELECT oi.product_id, oi.unit_code, oi.bag_size_kg, oi.bag_size_pieces,
                    SUM(oi.quantity) AS total_qty
               FROM order_items oi
               JOIN orders o ON o.id = oi.order_id
              WHERE o.tenant_id = :t
                AND o.deleted_at IS NULL
                AND o.status = 'DELIVERED'
                AND o.sales_executive_id = :e
                AND oi.unit_code IN ('KG', 'PCS', 'BAG')
                AND DATE(CONVERT_TZ(o.delivered_at, '+00:00', '{$tz}')) BETWEEN DATE(:from) AND DATE(:to)
              GROUP BY oi.product_id, oi.unit_code, oi.bag_size_kg, oi.bag_size_pieces",
            ['t' => Auth::tenantId(), 'e' => $executiveId, 'from' => $from, 'to' => $to]
        );

        $totalProgress = '0';
        $totalFull = 0;
        $groups = [];

        foreach ($rows as $row) {
            $progress = BagCalculator::equivalent([
                'unit_code' => $row['unit_code'],
                'quantity' => $row['total_qty'],
                'bag_size_kg' => $row['bag_size_kg'],
                'bag_size_pieces' => $row['bag_size_pieces'],
            ]);

            // Unsupported unit or an unconfigured/zero conversion factor —
            // excluded from the metric entirely, never counted as 0 Bags
            // achieved (0 would claim something was measured; nothing was).
            if ($progress === null) {
                continue;
            }

            $fullBags = (int) Money::floor($progress);

            $totalProgress = Money::add($totalProgress, $progress);
            $totalFull += $fullBags;

            $groups[] = [
                'productId' => (string) $row['product_id'],
                'unitCode' => (string) $row['unit_code'],
                'quantity' => (string) $row['total_qty'],
                'progressBags' => $progress,
                'fullBags' => $fullBags,
            ];
        }

        return [
            'totalProgressBags' => $totalProgress,
            'totalFullBags' => $totalFull,
            'groups' => $groups,
        ];
    }
}
