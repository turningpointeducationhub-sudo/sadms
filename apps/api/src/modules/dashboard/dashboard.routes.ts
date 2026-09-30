import { Router } from 'express';
import { z } from 'zod';
import { prisma } from '../../db/prisma';
import { asyncHandler, ok } from '../../lib/http';
import { percentage, toNumber } from '../../lib/money';
import { currentUser, requireRole } from '../../middleware/auth';
import { validateQuery } from '../../middleware/validate';

/**
 * Dashboards.
 *
 * Every tile is a database aggregate, never "fetch all orders and reduce in
 * JavaScript". That distinction is invisible at 200 orders and fatal at
 * 200,000 — the dashboard is the most-requested endpoint in the whole system
 * and it must stay O(index scan).
 *
 * The independent aggregates run concurrently through Promise.all, so the
 * response time is the slowest single query rather than their sum.
 */

const router = Router();

function dayBounds(reference = new Date()) {
  const start = new Date(reference);
  start.setHours(0, 0, 0, 0);

  const end = new Date(start);
  end.setDate(end.getDate() + 1);

  return { start, end };
}

function monthBounds(reference = new Date()) {
  const start = new Date(reference.getFullYear(), reference.getMonth(), 1);
  const end = new Date(reference.getFullYear(), reference.getMonth() + 1, 1);

  return { start, end };
}

/**
 * The same stretch of days in the previous month.
 *
 * Month-to-date has to be compared against month-to-date. Measuring two days
 * of trade against a full previous month renders a -99% crash arrow on the 2nd
 * of every month, which is arithmetically true and completely useless: nothing
 * has collapsed, the month has just started. A reader who sees that once stops
 * believing the other arrows too.
 *
 * The day count is clamped to the previous month's length, so 31 March
 * compares against the whole of February rather than running past its end.
 */
function comparableWindowLastMonth(reference = new Date()) {
  const start = new Date(reference.getFullYear(), reference.getMonth() - 1, 1);

  const daysInPrevious = new Date(reference.getFullYear(), reference.getMonth(), 0).getDate();
  const daysElapsed = Math.min(reference.getDate(), daysInPrevious);

  const end = new Date(start);
  end.setDate(end.getDate() + daysElapsed);

  return { start, end };
}

/**
 * Percentage change, or null when there is no meaningful baseline.
 *
 * Growth from zero has no percentage — reporting one produces the infinities
 * and 4000% jumps that make a dashboard untrustworthy the first time someone
 * checks the arithmetic.
 */
function delta(current: number, previous: number): number | null {
  if (previous <= 0) return null;

  return Math.round(((current - previous) / previous) * 1000) / 10;
}

/** Orders that count as real business — cancelled and rejected never do. */
const FULFILLED: { status: { in: Array<'APPROVED' | 'PACKED' | 'DISPATCHED' | 'OUT_FOR_DELIVERY' | 'DELIVERED'> } } = {
  status: { in: ['APPROVED', 'PACKED', 'DISPATCHED', 'OUT_FOR_DELIVERY', 'DELIVERED'] },
};

/**
 * Restrict every figure to the caller's own book when they are an executive.
 * Applied at query level so the numbers are genuinely theirs, not filtered
 * client-side from a full dataset.
 */
function scope(req: Parameters<typeof currentUser>[0]): Record<string, unknown> {
  const user = currentUser(req);

  if (user.role === 'SALES_EXECUTIVE') return { salesExecutiveId: user.salesExecutiveId ?? '__none__' };
  if (user.role === 'RETAILER') return { retailerId: user.retailerId ?? '__none__' };

  return {};
}

// =====================================================================
// GET /dashboard/summary
// =====================================================================

router.get(
  '/summary',
  requireRole('SUPER_ADMIN', 'SALES_EXECUTIVE'),
  asyncHandler(async (req, res) => {
    const base = scope(req);
    const today = dayBounds();
    const month = monthBounds();

    const previous = comparableWindowLastMonth();

    const [
      todayOrders,
      monthOrders,
      todaySales,
      monthSales,
      pendingOrders,
      deliveredOrders,
      cancelledOrders,
      lifetime,
      retailerCount,
      activeProducts,
      totalProducts,
      lowStock,
      awaitingPack,
      approvedThisMonth,
      activeExecutives,
      totalExecutives,
      previousMonthSales,
      previousMonthApprovals,
    ] = await Promise.all([
      prisma.order.count({
        where: { ...base, deletedAt: null, orderDate: { gte: today.start, lt: today.end } },
      }),
      prisma.order.count({
        where: { ...base, deletedAt: null, orderDate: { gte: month.start, lt: month.end } },
      }),
      prisma.order.aggregate({
        where: { ...base, ...FULFILLED, deletedAt: null, orderDate: { gte: today.start, lt: today.end } },
        _sum: { totalAmount: true, totalWeightKg: true, totalQuantity: true },
        _count: true,
      }),
      prisma.order.aggregate({
        where: { ...base, ...FULFILLED, deletedAt: null, orderDate: { gte: month.start, lt: month.end } },
        _sum: { totalAmount: true, totalWeightKg: true, totalQuantity: true },
        _count: true,
      }),
      prisma.order.count({ where: { ...base, deletedAt: null, status: 'PENDING' } }),
      prisma.order.count({ where: { ...base, deletedAt: null, status: 'DELIVERED' } }),
      prisma.order.count({
        where: { ...base, deletedAt: null, status: { in: ['CANCELLED', 'REJECTED'] } },
      }),
      prisma.order.aggregate({
        where: { ...base, ...FULFILLED, deletedAt: null },
        _sum: { totalAmount: true, totalWeightKg: true, totalQuantity: true },
        _count: true,
      }),
      prisma.retailer.count({
        where: {
          deletedAt: null,
          isActive: true,
          ...(req.auth?.role === 'SALES_EXECUTIVE'
            ? { salesExecutiveId: req.auth.salesExecutiveId ?? '__none__' }
            : {}),
        },
      }),
      prisma.product.count({ where: { deletedAt: null, isActive: true } }),
      prisma.product.count({ where: { deletedAt: null } }),
      prisma.product.count({
        where: {
          deletedAt: null,
          isActive: true,
          reorderLevel: { gt: 0 },
          stockQty: { lte: prisma.product.fields.reorderLevel },
        },
      }),

      // Sitting in APPROVED right now — approved but not yet packed. This is a
      // worklist figure: it goes down when the warehouse acts.
      prisma.order.count({ where: { ...base, deletedAt: null, status: 'APPROVED' } }),

      /*
       * POs approved this month, keyed on `approvedAt` rather than on the
       * current status.
       *
       * Status would be the wrong test: an order approved on the 3rd and
       * delivered on the 5th is no longer APPROVED, yet it certainly was
       * approved this month. Conversely an order approved and then cancelled
       * still consumed an approval decision. `approvedAt` is set once, when the
       * decision is taken, and never cleared — so it answers "how much did we
       * commit to this month" honestly, which is what the tile is for.
       */
      prisma.order.aggregate({
        where: { ...base, deletedAt: null, approvedAt: { gte: month.start, lt: month.end } },
        _sum: { totalAmount: true, totalWeightKg: true },
        _count: true,
      }),

      prisma.salesExecutive.count({ where: { deletedAt: null, isActive: true } }),
      prisma.salesExecutive.count({ where: { deletedAt: null } }),

      // The comparable slice of last month — see comparableWindowLastMonth.
      prisma.order.aggregate({
        where: { ...base, ...FULFILLED, deletedAt: null, orderDate: { gte: previous.start, lt: previous.end } },
        _sum: { totalAmount: true, totalWeightKg: true },
        _count: true,
      }),
      prisma.order.count({
        where: { ...base, deletedAt: null, approvedAt: { gte: previous.start, lt: previous.end } },
      }),
    ]);

    /*
     * Two different order counts, reported separately and named for what they
     * mean:
     *   ordersReceived — every order placed in the period, whatever its status
     *   ordersBilled   — only fulfilled orders, which is what `sales` totals
     *
     * Collapsing these into one "orders" field produced a dashboard that read
     * "Today: 4 orders / This month: 2 orders" on the 1st of the month, because
     * one figure counted all statuses and the other counted only fulfilled
     * ones. Both numbers were correct; the label was the bug.
     */
    return ok(res, {
      today: {
        ordersReceived: todayOrders,
        ordersBilled: todaySales._count,
        sales: toNumber(todaySales._sum.totalAmount),
        weightKg: toNumber(todaySales._sum.totalWeightKg),
        units: toNumber(todaySales._sum.totalQuantity),
      },
      month: {
        ordersReceived: monthOrders,
        ordersBilled: monthSales._count,
        sales: toNumber(monthSales._sum.totalAmount),
        weightKg: toNumber(monthSales._sum.totalWeightKg),
        units: toNumber(monthSales._sum.totalQuantity),
      },
      lifetime: {
        orders: lifetime._count,
        revenue: toNumber(lifetime._sum.totalAmount),
        weightKg: toNumber(lifetime._sum.totalWeightKg),
        units: toNumber(lifetime._sum.totalQuantity),
      },
      orderStatus: {
        pending: pendingOrders,
        approved: awaitingPack,
        delivered: deliveredOrders,
        cancelled: cancelledOrders,
      },
      approvedPurchaseOrders: {
        count: approvedThisMonth._count,
        value: toNumber(approvedThisMonth._sum.totalAmount),
        weightKg: toNumber(approvedThisMonth._sum.totalWeightKg),
        awaitingPack,
      },
      retailers: retailerCount,
      products: { active: activeProducts, total: totalProducts, lowStock },
      // Org-wide headcount, deliberately not scoped to the caller's book — an
      // executive has no territory-specific answer to "how many reps are there",
      // so the UI shows this tile to admins only.
      salesExecutives: { active: activeExecutives, total: totalExecutives },

      /*
       * Month-on-month movement, computed here rather than on the client.
       *
       * A percentage needs a rule for "up from nothing": 0 -> 40 is not a
       * 4000% rise, it is a start. `delta` returns null in that case and the
       * UI shows no arrow at all, which is more honest than a number that
       * looks spectacular and means nothing.
       */
      momChange: {
        sales: delta(toNumber(monthSales._sum.totalAmount), toNumber(previousMonthSales._sum.totalAmount)),
        weightKg: delta(toNumber(monthSales._sum.totalWeightKg), toNumber(previousMonthSales._sum.totalWeightKg)),
        orders: delta(monthSales._count, previousMonthSales._count),
        approvedPurchaseOrders: delta(approvedThisMonth._count, previousMonthApprovals),
      },
      previousMonth: {
        sales: toNumber(previousMonthSales._sum.totalAmount),
        weightKg: toNumber(previousMonthSales._sum.totalWeightKg),
        orders: previousMonthSales._count,
        approvedPurchaseOrders: previousMonthApprovals,
      },
    });
  }),
);

// =====================================================================
// GET /dashboard/my-orders — the retailer's own home page
// =====================================================================

/**
 * A shop's view of itself.
 *
 * Retailers were excluded from every other dashboard route, so the portal's
 * landing page issued five requests that all returned 403 and rendered a grid
 * of zeros. This is the same data a shop actually wants: where my orders have
 * got to, what I have spent, and how much credit I have left.
 *
 * Deliberately not a filtered view of the admin summary — that response
 * carries headcount and catalogue-wide figures which are the distributor's
 * business, not the customer's.
 */
router.get(
  '/my-orders',
  requireRole('RETAILER'),
  asyncHandler(async (req, res) => {
    const user = currentUser(req);
    const retailerId = user.retailerId ?? '__none__';

    const month = monthBounds();

    const [byStatus, monthTotals, lifetime, shop, recent] = await Promise.all([
      prisma.order.groupBy({
        by: ['status'],
        where: { retailerId, deletedAt: null },
        _count: true,
      }),
      prisma.order.aggregate({
        where: { retailerId, ...FULFILLED, deletedAt: null, orderDate: { gte: month.start, lt: month.end } },
        _sum: { totalAmount: true, totalWeightKg: true },
        _count: true,
      }),
      prisma.order.aggregate({
        where: { retailerId, ...FULFILLED, deletedAt: null },
        _sum: { totalAmount: true, totalWeightKg: true },
        _count: true,
      }),
      prisma.retailer.findFirst({
        where: { id: retailerId, deletedAt: null },
        select: {
          shopName: true, code: true, creditLimit: true, outstandingAmount: true,
          salesExecutive: { select: { employeeCode: true, user: { select: { name: true, phone: true } } } },
        },
      }),
      // The live ones first — an open order is what a shop opens this page for.
      prisma.order.findMany({
        where: { retailerId, deletedAt: null },
        select: {
          id: true, orderNumber: true, status: true, orderDate: true,
          expectedDate: true, totalAmount: true, totalWeightKg: true,
          invoice: { select: { invoiceNumber: true } },
        },
        orderBy: { orderDate: 'desc' },
        take: 10,
      }),
    ]);

    const counts = Object.fromEntries(byStatus.map((row) => [row.status, row._count]));

    const openStatuses = ['PENDING', 'APPROVED', 'PACKED', 'DISPATCHED', 'OUT_FOR_DELIVERY'] as const;
    const inFlight = openStatuses.reduce((sum, status) => sum + (counts[status] ?? 0), 0);

    const creditLimit = toNumber(shop?.creditLimit);
    const outstanding = toNumber(shop?.outstandingAmount);

    return ok(res, {
      shop: {
        name: shop?.shopName ?? '',
        code: shop?.code ?? '',
        salesExecutive: shop?.salesExecutive
          ? {
            name: shop.salesExecutive.user.name,
            employeeCode: shop.salesExecutive.employeeCode,
            phone: shop.salesExecutive.user.phone,
          }
          : null,
      },
      orderStatus: {
        pending: counts.PENDING ?? 0,
        approved: counts.APPROVED ?? 0,
        packed: counts.PACKED ?? 0,
        dispatched: counts.DISPATCHED ?? 0,
        outForDelivery: counts.OUT_FOR_DELIVERY ?? 0,
        delivered: counts.DELIVERED ?? 0,
        cancelled: (counts.CANCELLED ?? 0) + (counts.REJECTED ?? 0),
        inFlight,
      },
      month: {
        orders: monthTotals._count,
        spend: toNumber(monthTotals._sum.totalAmount),
        weightKg: toNumber(monthTotals._sum.totalWeightKg),
      },
      lifetime: {
        orders: lifetime._count,
        spend: toNumber(lifetime._sum.totalAmount),
        weightKg: toNumber(lifetime._sum.totalWeightKg),
      },
      credit: {
        limit: creditLimit,
        outstanding,
        available: Math.max(0, creditLimit - outstanding),
        usedPercent: percentage(outstanding, creditLimit),
      },
      recentOrders: recent.map((order) => ({
        id: order.id,
        orderNumber: order.orderNumber,
        status: order.status,
        orderDate: order.orderDate,
        expectedDate: order.expectedDate,
        totalAmount: toNumber(order.totalAmount),
        totalWeightKg: toNumber(order.totalWeightKg),
        invoiceNumber: order.invoice?.invoiceNumber ?? null,
      })),
    });
  }),
);

// =====================================================================
// GET /dashboard/sales-trend?days=30
// =====================================================================

router.get(
  '/sales-trend',
  requireRole('SUPER_ADMIN', 'SALES_EXECUTIVE'),
  validateQuery(z.object({ days: z.coerce.number().int().min(7).max(365).default(30) })),
  asyncHandler(async (req, res) => {
    const { days } = req.query as unknown as { days: number };
    const user = currentUser(req);

    const since = new Date();
    since.setDate(since.getDate() - days + 1);
    since.setHours(0, 0, 0, 0);

    /*
     * Raw SQL here rather than Prisma groupBy: grouping by a *derived* value
     * (the date part of a timestamp) is not expressible in Prisma's typed
     * API. date_trunc pushes the bucketing into Postgres, which is where it
     * belongs — pulling 30 days of orders into Node to group them would move
     * megabytes over the wire to produce 30 numbers.
     *
     * Every value is parameterised; nothing is interpolated.
     */
    const rows = await prisma.$queryRaw<
      Array<{ day: Date; orders: bigint; revenue: string | null; weight: string | null }>
    >`
      SELECT date_trunc('day', "orderDate")::date        AS day,
             COUNT(*)                                    AS orders,
             COALESCE(SUM("totalAmount"), 0)::text       AS revenue,
             COALESCE(SUM("totalWeightKg"), 0)::text     AS weight
        FROM orders
       WHERE "tenantId" = ${user.tenantId}::uuid
         AND "deletedAt" IS NULL
         AND "status" NOT IN ('CANCELLED', 'REJECTED')
         AND "orderDate" >= ${since}
         AND (${user.role !== 'SALES_EXECUTIVE'}::boolean
              OR "salesExecutiveId" = ${user.salesExecutiveId ?? null}::uuid)
         -- Retailers are scoped too. The route's requireRole happens to
         -- exclude them today, so omitting this was invisible; the day
         -- somebody widens the guard it would have handed a customer the
         -- distributor's entire revenue history. Scoping belongs in the
         -- query, not in whoever is currently allowed to reach it.
         AND (${user.role !== 'RETAILER'}::boolean
              OR "retailerId" = ${user.retailerId ?? null}::uuid)
       GROUP BY 1
       ORDER BY 1 ASC
    `;

    // Fill the gaps: a day with no orders must appear as zero, or the chart
    // silently compresses quiet periods and misrepresents the trend.
    const byDay = new Map(rows.map((row) => [row.day.toISOString().slice(0, 10), row]));
    const series: Array<{ date: string; orders: number; revenue: number; weightKg: number }> = [];

    for (let index = 0; index < days; index++) {
      const cursor = new Date(since);
      cursor.setDate(cursor.getDate() + index);

      const key = cursor.toISOString().slice(0, 10);
      const row = byDay.get(key);

      series.push({
        date: key,
        orders: row ? Number(row.orders) : 0,
        revenue: row ? Number(row.revenue ?? 0) : 0,
        weightKg: row ? Number(row.weight ?? 0) : 0,
      });
    }

    return ok(res, series);
  }),
);

// =====================================================================
// GET /dashboard/top-performers
// =====================================================================

router.get(
  '/top-performers',
  requireRole('SUPER_ADMIN', 'SALES_EXECUTIVE'),
  validateQuery(z.object({ limit: z.coerce.number().int().min(3).max(20).default(5) })),
  asyncHandler(async (req, res) => {
    const { limit } = req.query as unknown as { limit: number };
    const base = scope(req);
    const month = monthBounds();

    const fulfilledThisMonth = {
      order: { ...base, ...FULFILLED, deletedAt: null, orderDate: { gte: month.start, lt: month.end } },
    };

    const [topProductRows, topRetailerRows, topExecutiveRows, statusBreakdown] = await Promise.all([
      prisma.orderItem.groupBy({
        by: ['productId', 'productName', 'sku'],
        where: fulfilledThisMonth,
        _sum: { quantity: true, lineTotal: true, weightKg: true },
        orderBy: { _sum: { lineTotal: 'desc' } },
        take: limit,
      }),
      prisma.order.groupBy({
        by: ['retailerId'],
        where: { ...base, ...FULFILLED, deletedAt: null, orderDate: { gte: month.start, lt: month.end } },
        _sum: { totalAmount: true, totalWeightKg: true },
        _count: true,
        orderBy: { _sum: { totalAmount: 'desc' } },
        take: limit,
      }),
      prisma.order.groupBy({
        by: ['salesExecutiveId'],
        where: {
          ...FULFILLED,
          deletedAt: null,
          orderDate: { gte: month.start, lt: month.end },
          salesExecutiveId: { not: null },
        },
        _sum: { totalAmount: true, totalWeightKg: true },
        _count: true,
        orderBy: { _sum: { totalWeightKg: 'desc' } },
        take: limit,
      }),
      prisma.order.groupBy({
        by: ['status'],
        where: { ...base, deletedAt: null, orderDate: { gte: month.start, lt: month.end } },
        _count: true,
      }),
    ]);

    // groupBy cannot join, so the display names are fetched in one batched
    // query each — two extra round trips, not one per row.
    const [retailers, executives] = await Promise.all([
      prisma.retailer.findMany({
        where: { id: { in: topRetailerRows.map((r) => r.retailerId) } },
        // City lives on the address, not the retailer — a shop can have
        // several delivery points, so only the default one is pulled here.
        select: {
          id: true,
          shopName: true,
          code: true,
          addresses: { where: { isDefault: true }, select: { city: true }, take: 1 },
        },
      }),
      prisma.salesExecutive.findMany({
        where: { id: { in: topExecutiveRows.map((r) => r.salesExecutiveId!).filter(Boolean) } },
        select: { id: true, employeeCode: true, user: { select: { name: true } } },
      }),
    ]);

    const retailerById = new Map(retailers.map((r) => [r.id, r]));
    const executiveById = new Map(executives.map((e) => [e.id, e]));

    return ok(res, {
      topProducts: topProductRows.map((row) => ({
        productId: row.productId,
        name: row.productName,
        sku: row.sku,
        quantity: toNumber(row._sum.quantity),
        weightKg: toNumber(row._sum.weightKg),
        revenue: toNumber(row._sum.lineTotal),
      })),
      topRetailers: topRetailerRows.map((row) => ({
        retailerId: row.retailerId,
        shopName: retailerById.get(row.retailerId)?.shopName ?? 'Unknown',
        code: retailerById.get(row.retailerId)?.code ?? '',
        city: retailerById.get(row.retailerId)?.addresses[0]?.city ?? '',
        orders: row._count,
        revenue: toNumber(row._sum.totalAmount),
        weightKg: toNumber(row._sum.totalWeightKg),
      })),
      topExecutives: topExecutiveRows.map((row) => ({
        salesExecutiveId: row.salesExecutiveId,
        name: executiveById.get(row.salesExecutiveId!)?.user.name ?? 'Unknown',
        employeeCode: executiveById.get(row.salesExecutiveId!)?.employeeCode ?? '',
        orders: row._count,
        revenue: toNumber(row._sum.totalAmount),
        weightKg: toNumber(row._sum.totalWeightKg),
      })),
      statusBreakdown: statusBreakdown.map((row) => ({ status: row.status, count: row._count })),
    });
  }),
);

// =====================================================================
// GET /dashboard/target-progress
// =====================================================================

router.get(
  '/target-progress',
  requireRole('SUPER_ADMIN', 'SALES_EXECUTIVE'),
  asyncHandler(async (req, res) => {
    const user = currentUser(req);
    const today = dayBounds();
    const month = monthBounds();

    const targets = await prisma.target.findMany({
      where: {
        ...(user.role === 'SALES_EXECUTIVE'
          ? { salesExecutiveId: user.salesExecutiveId ?? '__none__' }
          : {}),
        OR: [
          { period: 'MONTHLY', periodStart: { lte: today.start }, periodEnd: { gte: today.start } },
          { period: 'DAILY', periodStart: { lte: today.start }, periodEnd: { gte: today.start } },
        ],
      },
      include: {
        salesExecutive: {
          select: { id: true, employeeCode: true, user: { select: { name: true } } },
        },
      },
      orderBy: [{ period: 'asc' }, { periodStart: 'desc' }],
    });

    const progress = targets.map((target) => {
      const targetValue = toNumber(target.targetValue);
      const achieved = toNumber(target.achievedValue);
      const achievementPercent = percentage(achieved, targetValue);

      // Straight-line projection: at the current daily rate, where does the
      // period end up? Shown so a shortfall is visible on day 10 rather than
      // discovered on day 30.
      const now = new Date();
      const periodStart = target.period === 'DAILY' ? today.start : month.start;
      const periodEnd = target.period === 'DAILY' ? today.end : month.end;

      const elapsedMs = Math.max(1, now.getTime() - periodStart.getTime());
      const totalMs = Math.max(1, periodEnd.getTime() - periodStart.getTime());
      const elapsedFraction = Math.min(1, elapsedMs / totalMs);

      const projected = elapsedFraction > 0 ? achieved / elapsedFraction : 0;

      return {
        id: target.id,
        period: target.period,
        metric: target.metric,
        salesExecutiveId: target.salesExecutiveId,
        salesExecutiveName: target.salesExecutive.user.name,
        employeeCode: target.salesExecutive.employeeCode,
        periodStart: target.periodStart,
        periodEnd: target.periodEnd,
        targetValue,
        achievedValue: achieved,
        remaining: Math.max(0, targetValue - achieved),
        achievementPercent,
        projectedValue: Math.round(projected * 1000) / 1000,
        projectedPercent: percentage(projected, targetValue),
        onTrack: projected >= targetValue,
        incentiveAmount: toNumber(target.incentiveAmount),
        // Payable only once the target is genuinely met — no pro-rata.
        incentiveEarned: achievementPercent >= 100 ? toNumber(target.incentiveAmount) : 0,
      };
    });

    return ok(res, progress);
  }),
);

export default router;
