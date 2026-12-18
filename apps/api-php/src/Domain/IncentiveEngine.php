<?php declare(strict_types=1);

namespace App\Domain;

use App\Core\Auth;
use App\Core\Database;
use App\Support\Money;
use App\Support\Clock;

/**
 * Incentive calculation.
 *
 * A distributor almost never runs a single scheme. Typically there is an
 * overall target ("13,000 KG a month earns Rs 15,000") sitting alongside
 * principal-funded pushes on particular lines ("Rs 2 per KG on Amul"). So a
 * rule crosses a BASIS (what to multiply) with a SCOPE (which sales count),
 * and an executive's payout is the sum of every rule that applies.
 *
 * Two decisions worth stating:
 *
 *  1. ONLY DELIVERED ORDERS EARN. An order dispatched but refused at the shop
 *     must not pay. Delivery is also when target achievement is credited, so
 *     the two figures reconcile.
 *
 *  2. RULES ARE ADDITIVE, NOT EXCLUSIVE. An Amul biscuit can legitimately earn
 *     both the brand rate and the category rate — that is how stacked trade
 *     schemes work. `priority` orders the display; it does not suppress.
 */
final class IncentiveEngine
{
    /**
     * Business day boundaries, used by both the window and the per-period
     * buckets. Taken from Clock so this cannot drift from the rest of the
     * system's idea of a business day.
     *
     * Embedded in the SQL rather than bound: a named placeholder cannot be
     * reused across a statement under native prepared statements, and this
     * expression appears in the range filter and in every bucket. It is a
     * constant declared in code, never anything a caller supplies.
     */
    private const TZ = Clock::BUSINESS_OFFSET;

    public static function calculate(array $filters): array
    {
        $tenantId = Auth::tenantId();
        $from = $filters['from'] . ' 00:00:00';
        $to = $filters['to'] . ' 23:59:59';

        $rules = Database::select(
            'SELECT ir.*, p.name AS product_name, c.name AS category_name, b.name AS brand_name
               FROM incentive_rules ir
               LEFT JOIN products p   ON p.id = ir.product_id
               LEFT JOIN categories c ON c.id = ir.category_id
               LEFT JOIN brands b     ON b.id = ir.brand_id
              WHERE ir.tenant_id = :t AND ir.deleted_at IS NULL AND ir.is_active = 1
                AND (ir.valid_from IS NULL OR ir.valid_from <= :to)
                AND (ir.valid_until IS NULL OR ir.valid_until >= :from)
                ' . (empty($filters['basis']) ? '' : 'AND ir.basis = :basis') . '
              ORDER BY ir.priority DESC, ir.name ASC',
            array_filter([
                't' => $tenantId, 'from' => $from, 'to' => $to,
                'basis' => $filters['basis'] ?? null,
            ], static fn ($v) => $v !== null)
        );

        $executives = self::executivesInPlay($filters, $from, $to);
        $results = [];

        foreach ($executives as $executive) {
            $totals = self::aggregate($filters, $from, $to, $executive['id'], null, null);
            $contributions = [];

            foreach ($rules as $rule) {
                $contribution = self::applyRule($rule, $executive['id'], $filters, $from, $to, $totals);

                if ($contribution !== null) {
                    $contributions[] = $contribution;
                }
            }

            $results[] = [
                'salesExecutiveId' => $executive['id'],
                'name' => $executive['name'],
                'employeeCode' => $executive['employee_code'],
                'totalWeightKg' => (float) $totals['weight'],
                'totalQuantity' => (float) $totals['quantity'],
                'totalRevenue' => (float) $totals['revenue'],
                'orders' => (int) $totals['orders'],
                'contributions' => $contributions,
                'totalIncentive' => round(array_sum(array_column($contributions, 'amount')), 2),
            ];
        }

        // Highest earner first — the question asked of this screen is almost
        // always "who is owed what".
        usort($results, static fn ($a, $b) => $b['totalIncentive'] <=> $a['totalIncentive']);

        return [
            'from' => $filters['from'],
            'to' => $filters['to'],
            'executives' => $results,
            'totals' => [
                'weightKg' => round(array_sum(array_column($results, 'totalWeightKg')), 3),
                'quantity' => round(array_sum(array_column($results, 'totalQuantity')), 3),
                'revenue' => round(array_sum(array_column($results, 'totalRevenue')), 2),
                'orders' => array_sum(array_column($results, 'orders')),
                'incentive' => round(array_sum(array_column($results, 'totalIncentive')), 2),
            ],
            'rulesApplied' => array_map(static fn ($r) => [
                'id' => $r['id'], 'name' => $r['name'], 'basis' => $r['basis'],
                'scope' => $r['scope'], 'scopeLabel' => self::scopeLabel($r),
            ], $rules),
        ];
    }

    // -----------------------------------------------------------------

    private static function applyRule(array $rule, string $executiveId, array $filters, string $from, string $to, array $totals): ?array
    {
        $scopeLabel = self::scopeLabel($rule);

        $base = [
            'ruleId' => $rule['id'],
            'ruleName' => $rule['name'],
            'basis' => $rule['basis'],
            'scope' => $rule['scope'],
            'scopeLabel' => $scopeLabel,
            'achievementPercent' => null,
            'threshold' => null,
            'qualifyingPeriods' => null,
            'periodsWithSales' => null,
            'longestStreak' => null,
            'qualifyingPeriodKeys' => [],
            'bestPeriodValue' => null,
            'shortfall' => null,
            'earned' => true,
            'capped' => false,
        ];

        if ($rule['basis'] === 'THRESHOLD') {
            return self::applyThreshold($rule, $executiveId, $filters, $from, $to, $base);
        }

        if ($rule['basis'] === 'TARGET_SLAB') {
            return self::applySlab($rule, $executiveId, $base);
        }

        if ($rule['basis'] === 'BAG_SLAB') {
            return self::applyBagSlab($rule, $executiveId, $filters, $from, $to, $base);
        }

        // Volume and revenue rates, over the rule's scope.
        $slice = self::aggregate($filters, $from, $to, $executiveId, $rule['scope'], self::scopeId($rule));

        $value = match ($rule['basis']) {
            'PER_KG' => $slice['weight'],
            'PER_UNIT' => $slice['quantity'],
            default => $slice['revenue'],
        };

        // Below the floor the scheme does not pay at all — that is what makes
        // it a threshold rather than a discount.
        if (Money::compare($value, (string) $rule['min_quantity']) < 0 || Money::compare($value, '0') <= 0) {
            return null;
        }

        $rate = (string) $rule['rate_per_unit'];

        $amount = $rule['basis'] === 'PER_REVENUE'
            // A revenue rule's rate is a percentage, not rupees per rupee.
            ? Money::money(Money::div(Money::mul($value, $rate), '100'))
            : Money::money(Money::mul($value, $rate));

        $amount = Money::add($amount, (string) $rule['incentive_amount']);

        return self::finish($base + [
            'qualifyingWeightKg' => (float) $slice['weight'],
            'qualifyingQuantity' => (float) $slice['quantity'],
            'qualifyingRevenue' => (float) $slice['revenue'],
            'rate' => (float) $rate,
        ], $rule, $amount);
    }

    /**
     * A flat amount for every period instance that clears the bar.
     *
     * With period=MONTHLY it pays once per qualifying month ("13,000 KG earns
     * Rs 15,000"); with period=DAILY it pays once per qualifying day ("500 KG
     * in a day earns Rs 500"), so four such days pay Rs 2,000.
     */
    private static function applyThreshold(array $rule, string $executiveId, array $filters, string $from, string $to, array $base): ?array
    {
        $bucket = match ($rule['period']) {
            'DAILY' => "DATE_FORMAT(CONVERT_TZ(o.delivered_at, '+00:00', '" . self::TZ . "'), '%Y-%m-%d')",
            'WEEKLY' => "DATE_FORMAT(CONVERT_TZ(o.delivered_at, '+00:00', '" . self::TZ . "'), '%x-W%v')",
            'QUARTERLY' => "CONCAT(YEAR(CONVERT_TZ(o.delivered_at, '+00:00', '" . self::TZ . "')), '-Q', QUARTER(CONVERT_TZ(o.delivered_at, '+00:00', '" . self::TZ . "')))",
            'YEARLY' => "DATE_FORMAT(CONVERT_TZ(o.delivered_at, '+00:00', '" . self::TZ . "'), '%Y')",
            default => "DATE_FORMAT(CONVERT_TZ(o.delivered_at, '+00:00', '" . self::TZ . "'), '%Y-%m')",
        };

        $periods = self::aggregate($filters, $from, $to, $executiveId, $rule['scope'], self::scopeId($rule), $bucket);

        $threshold = (string) $rule['min_quantity'];
        $metricOf = static fn (array $p): string => match ($rule['metric']) {
            'REVENUE' => (string) $p['revenue'],
            'ORDER_COUNT' => (string) $p['orders'],
            default => (string) $p['weight'],
        };

        $qualifying = [];
        $best = '0';

        foreach ($periods as $period) {
            $value = $metricOf($period);
            if (Money::compare($value, $best) > 0) {
                $best = $value;
            }
            if (Money::compare($value, $threshold) >= 0) {
                $qualifying[] = $period;
            }
        }

        $keys = array_map(static fn ($p) => (string) $p['bucket'], $qualifying);
        sort($keys);

        $base['threshold'] = (float) $threshold;
        $base['periodsWithSales'] = count($periods);
        $base['qualifyingPeriods'] = count($qualifying);
        $base['qualifyingPeriodKeys'] = $keys;
        $base['bestPeriodValue'] = (float) $best;
        $base['shortfall'] = max(0, (float) $threshold - (float) $best);
        $base['longestStreak'] = $rule['period'] === 'DAILY' ? self::longestRun($keys) : null;
        $base['rate'] = (float) $rule['incentive_amount'];
        $base['qualifyingWeightKg'] = array_sum(array_map(static fn ($p) => (float) $p['weight'], $qualifying));
        $base['qualifyingQuantity'] = array_sum(array_map(static fn ($p) => (float) $p['quantity'], $qualifying));
        $base['qualifyingRevenue'] = array_sum(array_map(static fn ($p) => (float) $p['revenue'], $qualifying));

        if ($qualifying === []) {
            // Reported at zero only when a dashboard asks; the payout screen
            // must not list a scheme that owes nothing.
            if (empty($filters['includeUnearned'])) {
                return null;
            }

            $base['earned'] = false;
            $base['amount'] = 0.0;

            return $base;
        }

        $amount = Money::mul((string) $rule['incentive_amount'], (string) count($qualifying));

        if (!Money::isZero((string) $rule['rate_per_unit'])) {
            $qualifyingTotal = array_sum(array_map(static fn ($p) => (float) $metricOf($p), $qualifying));
            $amount = Money::add($amount, Money::mul((string) $qualifyingTotal, (string) $rule['rate_per_unit']));
        }

        return self::finish($base, $rule, $amount);
    }

    private static function applySlab(array $rule, string $executiveId, array $base): ?array
    {
        // "Today" is the business (IST) date, not the database server's UTC CURDATE(): between 00:00 and 05:30 IST
        // on the 1st of a month CURDATE() is still the last day of the previous month, so the slab was measured
        // against last month's target (2026-12-18 bug check). Two placeholders: a named one cannot repeat.
        $today = Clock::businessDate();
        $target = Database::selectOne(
            'SELECT * FROM targets
              WHERE sales_executive_id = :e AND period = :p AND metric = :m
                AND period_start <= :today_a AND period_end >= :today_b LIMIT 1',
            ['e' => $executiveId, 'p' => $rule['period'], 'm' => $rule['metric'], 'today_a' => $today, 'today_b' => $today]
        );

        // No target assigned means nothing to measure achievement against, so
        // the slab simply does not pay.
        if ($target === null) {
            return null;
        }

        $targetValue = (string) $target['target_value'];
        $percent = Money::compare($targetValue, '0') > 0
            ? (float) Money::mul(Money::div((string) $target['achieved_value'], $targetValue), '100')
            : 0.0;

        $fromPercent = (float) $rule['from_percent'];
        $toPercent = $rule['to_percent'] === null ? INF : (float) $rule['to_percent'];

        // Half-open bands, so a rep at exactly 100% hits one slab and not two.
        if ($percent < $fromPercent || $percent >= $toPercent) {
            return null;
        }

        $amount = (string) $rule['incentive_amount'];

        if (!Money::isZero((string) $rule['rate_per_unit'])) {
            $amount = Money::add($amount, Money::mul((string) $target['achieved_value'], (string) $rule['rate_per_unit']));
        }

        $base['achievementPercent'] = round($percent, 1);
        $base['rate'] = (float) $rule['incentive_amount'];
        $base['qualifyingWeightKg'] = 0.0;
        $base['qualifyingQuantity'] = 0.0;
        $base['qualifyingRevenue'] = 0.0;

        return self::finish($base, $rule, $amount);
    }

    /**
     * Report-facing wrapper around bagSlabSnapshot(): an unearned rule is
     * dropped from the response unless the caller explicitly asked to see
     * unearned rules too (`includeUnearned`) — the same convention
     * applyThreshold() already follows for its own "nothing qualified"
     * case.
     */
    private static function applyBagSlab(array $rule, string $executiveId, array $filters, string $from, string $to, array $base): ?array
    {
        $snapshot = self::bagSlabSnapshot($rule, $executiveId, $from, $to);

        if (!$snapshot['earned'] && empty($filters['includeUnearned'])) {
            return null;
        }

        // array_merge, not the `+=` union operator: the scaffold in $base
        // already carries a placeholder 'earned' => true, and `+=` keeps the
        // FIRST array's value on a key collision — it would silently discard
        // the snapshot's real, possibly-false verdict. array_merge lets the
        // later (snapshot) value win, which is the one that must survive.
        $base = array_merge($base, $snapshot);
        $base['qualifyingWeightKg'] = 0.0;
        $base['qualifyingQuantity'] = 0.0;
        $base['qualifyingRevenue'] = 0.0;

        return self::finish($base, $rule, (string) $snapshot['amount']);
    }

    /**
     * One rule's Bag-slab achievement for one executive over one period —
     * the number both the admin report (via applyBagSlab, filtered) and the
     * executive's own "Today"/"Monthly" card (via IncentiveController,
     * always shown even when unearned) are built from. Computed once here
     * so the two callers can never quietly disagree with each other.
     *
     * Slabs are sorted ascending by their minimum full-Bag count; the
     * highest slab the achieved full-Bag count clears is the ONE slab that
     * pays — slabs are not stacked or added together.
     */
    public static function bagSlabSnapshot(array $rule, string $executiveId, string $from, string $to): array
    {
        $agg = BagIncentiveAggregator::aggregate($executiveId, $from, $to);
        $fullBags = $agg['totalFullBags'];

        $slabs = Database::select(
            'SELECT * FROM incentive_rule_slabs WHERE incentive_rule_id = :r ORDER BY min_quantity ASC',
            ['r' => $rule['id']]
        );

        $applicable = null;
        $next = null;

        foreach ($slabs as $slab) {
            if ($fullBags >= (int) $slab['min_quantity']) {
                // Ascending order means the last one that still qualifies is
                // the highest — exactly the one that should pay.
                $applicable = $slab;
            } elseif ($next === null) {
                $next = $slab;
            }
        }

        return [
            'progressBags' => (float) BagCalculator::display($agg['totalProgressBags']),
            'fullEligibleBags' => $fullBags,
            'applicableSlabBags' => $applicable !== null ? (int) $applicable['min_quantity'] : null,
            'nextSlabBags' => $next !== null ? (int) $next['min_quantity'] : null,
            'nextSlabReward' => $next !== null ? (float) $next['reward_amount'] : null,
            'earned' => $applicable !== null,
            'amount' => $applicable !== null ? (float) $applicable['reward_amount'] : 0.0,
        ];
    }

    private static function finish(array $row, array $rule, string $amount): ?array
    {
        if ($rule['max_payout'] !== null && Money::compare($amount, (string) $rule['max_payout']) > 0) {
            $amount = (string) $rule['max_payout'];
            $row['capped'] = true;
        }

        if (Money::compare($amount, '0') <= 0 && ($row['earned'] ?? true)) {
            return null;
        }

        $row['amount'] = round((float) $amount, 2);

        return $row;
    }

    /**
     * Delivered sales, optionally sliced by scope and bucketed by period.
     *
     * The scope column and bucket expression come from a fixed set in code —
     * never interpolated from a request — and every value is bound.
     */
    private static function aggregate(array $f, string $from, string $to, string $executiveId, ?string $scope, ?string $scopeId, ?string $bucket = null): array
    {
        /*
         * The window is measured in business days, not UTC instants.
         *
         * Day boundaries are the tenant's. India is +5:30, so a delivery at
         * 02:00 IST is the previous day in UTC — and for a per-day incentive
         * that moves money between days. The per-day buckets below already
         * convert; the range did not, so the two disagreed by five and a half
         * hours: asking for a single day returned 255 KG of a day the same
         * engine bucketed as 635 KG, and a delivery in the last evening of a
         * month landed inside the month's range while bucketing into the next
         * one. Both filters now read the same clock.
         */
        $where = [
            'o.tenant_id = :t',
            'o.deleted_at IS NULL',
            // Only delivered orders earn — see the note at the top.
            "o.status = 'DELIVERED'",
            "DATE(CONVERT_TZ(o.delivered_at, '+00:00', '" . self::TZ . "')) BETWEEN DATE(:from) AND DATE(:to)",
            'o.sales_executive_id = :e',
        ];

        $params = ['t' => Auth::tenantId(), 'from' => $from, 'to' => $to, 'e' => $executiveId];

        $scopeColumn = match ($scope) {
            'PRODUCT' => 'oi.product_id',
            'CATEGORY' => 'p.category_id',
            'BRAND' => 'p.brand_id',
            default => null,
        };

        if ($scopeColumn !== null && $scopeId !== null) {
            $where[] = "$scopeColumn = :scope_id";
            $params['scope_id'] = $scopeId;
        }

        foreach (['areaId' => 'a.id', 'productId' => 'oi.product_id',
                  'categoryId' => 'p.category_id', 'brandId' => 'p.brand_id'] as $key => $column) {
            if (!empty($f[$key])) {
                $bind = str_replace('.', '_', $column);
                $where[] = "$column = :$bind";
                $params[$bind] = $f[$key];
            }
        }

        $select = 'COALESCE(SUM(oi.weight_kg),0) AS weight,
                   COALESCE(SUM(oi.quantity),0) AS quantity,
                   COALESCE(SUM(oi.line_total),0) AS revenue,
                   COUNT(DISTINCT o.id) AS orders';

        $sql = sprintf(
            'SELECT %s%s FROM order_items oi
               JOIN orders o ON o.id = oi.order_id
               JOIN retailers r ON r.id = o.retailer_id
               LEFT JOIN products p ON p.id = oi.product_id
               LEFT JOIN routes rt ON rt.id = r.route_id
               LEFT JOIN areas a ON a.id = rt.area_id
              WHERE %s%s',
            $bucket === null ? '' : "$bucket AS bucket, ",
            $select,
            implode(' AND ', $where),
            $bucket === null ? '' : ' GROUP BY bucket'
        );

        if ($bucket !== null) {
            return Database::select($sql, $params);
        }

        return Database::selectOne($sql, $params) ?? ['weight' => '0', 'quantity' => '0', 'revenue' => '0', 'orders' => 0];
    }

    private static function executivesInPlay(array $filters, string $from, string $to): array
    {
        $where = ['se.tenant_id = :t', 'se.deleted_at IS NULL'];
        $params = ['t' => Auth::tenantId()];

        if (!empty($filters['salesExecutiveId'])) {
            $where[] = 'se.id = :e';
            $params['e'] = $filters['salesExecutiveId'];
        }

        return Database::select(
            'SELECT se.id, se.employee_code, u.name
               FROM sales_executives se JOIN users u ON u.id = se.user_id
              WHERE ' . implode(' AND ', $where) . ' ORDER BY se.employee_code ASC',
            $params
        );
    }

    /**
     * Longest run of consecutive days. Reported, not paid on — the scheme
     * rewards the qualifying day, because requiring adjacency would pay
     * nothing to a rep working a normal beat cycle while paying a colleague
     * with an identical total.
     */
    private static function longestRun(array $dayKeys): int
    {
        if ($dayKeys === []) {
            return 0;
        }

        sort($dayKeys);
        $best = 1;
        $run = 1;

        for ($i = 1, $n = count($dayKeys); $i < $n; $i++) {
            $previous = strtotime($dayKeys[$i - 1]);
            $current = strtotime($dayKeys[$i]);

            $run = ($current - $previous) === 86400 ? $run + 1 : 1;
            $best = max($best, $run);
        }

        return $best;
    }

    private static function scopeId(array $rule): ?string
    {
        return match ($rule['scope']) {
            'PRODUCT' => $rule['product_id'],
            'CATEGORY' => $rule['category_id'],
            'BRAND' => $rule['brand_id'],
            default => null,
        };
    }

    private static function scopeLabel(array $rule): string
    {
        return match ($rule['scope']) {
            'PRODUCT' => $rule['product_name'] ?? 'Unknown product',
            'CATEGORY' => $rule['category_name'] ?? 'Unknown category',
            'BRAND' => $rule['brand_name'] ?? 'Unknown brand',
            default => 'All products',
        };
    }
}
