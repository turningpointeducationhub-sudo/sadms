import { Prisma } from '@prisma/client';
import { prisma } from '../../db/prisma';
import { add, dec, money, percentage, toNumber } from '../../lib/money';

/**
 * Incentive calculation.
 *
 * A distributor almost never runs a single scheme. Typically there is an
 * overall target ("13,000 KG a month earns ₹15,000") sitting alongside
 * principal-funded pushes on particular lines ("₹2 per KG on Amul", "₹0.50 per
 * KG across Biscuits"). So rules are rows with a BASIS (what to multiply) and
 * a SCOPE (which sales count), and an executive's payout is the sum of every
 * rule that applies to them.
 *
 * Two decisions worth stating:
 *
 *  1. ONLY DELIVERED ORDERS EARN. An order that is dispatched but refused at
 *     the shop must not pay an incentive. Delivery is also when target
 *     achievement is credited, so the two figures reconcile.
 *
 *  2. RULES ARE ADDITIVE, NOT EXCLUSIVE. An Amul biscuit can legitimately earn
 *     both the brand rate and the category rate — that is how stacked trade
 *     schemes actually work. `priority` orders the display; it does not
 *     suppress lower rules.
 */

export type IncentiveBasis = 'TARGET_SLAB' | 'PER_KG' | 'PER_UNIT' | 'PER_REVENUE' | 'THRESHOLD';
export type IncentiveScope = 'ALL' | 'PRODUCT' | 'CATEGORY' | 'BRAND';
export type IncentivePeriod = 'DAILY' | 'WEEKLY' | 'MONTHLY' | 'QUARTERLY' | 'YEARLY';

/**
 * Postgres bucket for each rule period.
 *
 * Fixed map, never built from request input — `Prisma.raw` here is safe only
 * because the caller cannot reach these strings.
 */
const PERIOD_BUCKET: Record<IncentivePeriod, 'day' | 'week' | 'month' | 'quarter' | 'year'> = {
  DAILY: 'day',
  WEEKLY: 'week',
  MONTHLY: 'month',
  QUARTERLY: 'quarter',
  YEARLY: 'year',
};

export interface IncentiveFilters {
  tenantId: string;
  /** IANA zone the day/month boundaries are measured in. */
  timezone: string;
  from: Date;
  to: Date;
  salesExecutiveId?: string;
  areaId?: string;
  productId?: string;
  categoryId?: string;
  brandId?: string;
  /** Restrict to rules of one basis, e.g. only the per-KG schemes. */
  basis?: IncentiveBasis;
  /**
   * Also report threshold schemes that have not paid yet.
   *
   * The payout screen wants only what is owed. A dashboard wants the opposite —
   * "1,800 KG to go for ₹15,000" is the figure that changes behaviour, and it
   * exists precisely while the rule is still earning nothing.
   */
  includeUnearned?: boolean;
}

export interface RuleContribution {
  ruleId: string;
  ruleName: string;
  basis: IncentiveBasis;
  scope: IncentiveScope;
  /** Human label for the scope target — product, category or brand name. */
  scopeLabel: string;
  /** Sales that qualified under this rule's scope. */
  qualifyingWeightKg: number;
  qualifyingQuantity: number;
  qualifyingRevenue: number;
  /** Rate applied, or the slab's flat amount. */
  rate: number;
  /** Achievement percentage — TARGET_SLAB only. */
  achievementPercent: number | null;
  /** THRESHOLD only: the bar that had to be cleared in each period. */
  threshold: number | null;
  /** THRESHOLD only: how many periods cleared the bar — days, months, … */
  qualifyingPeriods: number | null;
  /** THRESHOLD only: how many periods had any sales at all. */
  periodsWithSales: number | null;
  /**
   * THRESHOLD + DAILY only: the longest run of back-to-back qualifying days.
   *
   * Not used in the arithmetic — every qualifying day pays whether or not it
   * is adjacent to another. It is reported because "four days in a row" is how
   * people describe their own performance, and the answer should be on screen
   * rather than counted by hand off a list of dates.
   */
  longestStreak: number | null;
  /** THRESHOLD only: the qualifying period keys, e.g. ['2026-06-03', …]. */
  qualifyingPeriodKeys: string[];
  /** THRESHOLD only: the best single period's value — drives the progress bar. */
  bestPeriodValue: number | null;
  /** THRESHOLD only: how much more the best period needed. 0 once earned. */
  shortfall: number | null;
  /** False for a scheme reported only because includeUnearned was set. */
  earned: boolean;
  amount: number;
  /** True when maxPayout clipped the amount. */
  capped: boolean;
}

export interface ExecutiveIncentive {
  salesExecutiveId: string;
  name: string;
  employeeCode: string;
  totalWeightKg: number;
  totalQuantity: number;
  totalRevenue: number;
  orders: number;
  contributions: RuleContribution[];
  totalIncentive: number;
}

export interface IncentiveResult {
  from: string;
  to: string;
  executives: ExecutiveIncentive[];
  totals: {
    weightKg: number;
    quantity: number;
    revenue: number;
    orders: number;
    incentive: number;
  };
  /** Rules that were in force for the window, for transparency on screen. */
  rulesApplied: Array<{ id: string; name: string; basis: string; scope: string; scopeLabel: string }>;
}

interface AggregateRow {
  salesExecutiveId: string;
  scopeKey: string | null;
  /** Period bucket key, e.g. '2026-06-03' or '2026-06'. Null when unbucketed. */
  periodKey: string | null;
  weightKg: number;
  quantity: number;
  revenue: number;
  orders: number;
}

/**
 * Aggregate delivered sales grouped by executive and, optionally, by one
 * scope column and one time bucket.
 *
 * `scopeColumn` and `bucket` are chosen from fixed sets — never interpolated
 * from a request — and every value is a bound parameter.
 */
async function aggregateSales(
  filters: IncentiveFilters,
  scopeColumn: 'none' | 'productId' | 'categoryId' | 'brandId',
  bucket: 'none' | 'day' | 'week' | 'month' | 'quarter' | 'year' = 'none',
): Promise<AggregateRow[]> {
  const conditions: Prisma.Sql[] = [
    Prisma.sql`o."tenantId" = ${filters.tenantId}::uuid`,
    Prisma.sql`o."deletedAt" IS NULL`,
    // Only delivered orders earn — see the note at the top of this file.
    Prisma.sql`o.status = 'DELIVERED'`,
    Prisma.sql`o."deliveredAt" >= ${filters.from}`,
    Prisma.sql`o."deliveredAt" <= ${filters.to}`,
    Prisma.sql`o."salesExecutiveId" IS NOT NULL`,
  ];

  if (filters.salesExecutiveId) {
    conditions.push(Prisma.sql`o."salesExecutiveId" = ${filters.salesExecutiveId}::uuid`);
  }
  if (filters.areaId) {
    conditions.push(Prisma.sql`rt."areaId" = ${filters.areaId}::uuid`);
  }
  if (filters.productId) {
    conditions.push(Prisma.sql`oi."productId" = ${filters.productId}::uuid`);
  }
  if (filters.categoryId) {
    conditions.push(Prisma.sql`p."categoryId" = ${filters.categoryId}::uuid`);
  }
  if (filters.brandId) {
    conditions.push(Prisma.sql`p."brandId" = ${filters.brandId}::uuid`);
  }

  const scopeSelect = {
    none: Prisma.raw('NULL::text'),
    productId: Prisma.raw('oi."productId"::text'),
    categoryId: Prisma.raw('p."categoryId"::text'),
    brandId: Prisma.raw('p."brandId"::text'),
  }[scopeColumn];

  /*
   * Bucketing happens in the tenant's own timezone, not the server's.
   *
   * India is UTC+5:30, so a delivery confirmed at 02:00 IST is 20:30 UTC on the
   * *previous* day. Truncating the stored value directly would put that sale on
   * the wrong day — and for a per-day incentive that is not cosmetic, it moves
   * money between days and can cost a rep a ₹500 qualification.
   *
   * Two conversions are needed, not one. Prisma maps DateTime to
   * `timestamp WITHOUT time zone`, so the column is a naive value that happens
   * to hold UTC. `AT TIME ZONE 'UTC'` states that fact and yields a real
   * instant; the second `AT TIME ZONE` then renders it as local wall-clock
   * time. Applying only the second conversion subtracts the offset instead of
   * adding it, putting every Indian morning delivery on the day before.
   */
  const local = Prisma.sql`((o."deliveredAt" AT TIME ZONE 'UTC') AT TIME ZONE ${filters.timezone})`;

  const bucketSelect = {
    none: Prisma.sql`NULL::text`,
    day: Prisma.sql`to_char(date_trunc('day', ${local}), 'YYYY-MM-DD')`,
    week: Prisma.sql`to_char(date_trunc('week', ${local}), 'IYYY-"W"IW')`,
    month: Prisma.sql`to_char(date_trunc('month', ${local}), 'YYYY-MM')`,
    quarter: Prisma.sql`to_char(date_trunc('quarter', ${local}), 'YYYY-"Q"Q')`,
    year: Prisma.sql`to_char(date_trunc('year', ${local}), 'YYYY')`,
  }[bucket];

  const rows = await prisma.$queryRaw<Array<{
    salesExecutiveId: string; scopeKey: string | null; periodKey: string | null;
    weightKg: string; quantity: string; revenue: string; orders: bigint;
  }>>`
    SELECT o."salesExecutiveId"::text                    AS "salesExecutiveId",
           ${scopeSelect}                                AS "scopeKey",
           ${bucketSelect}                               AS "periodKey",
           COALESCE(SUM(oi."weightKg"), 0)::text         AS "weightKg",
           COALESCE(SUM(oi.quantity), 0)::text           AS quantity,
           COALESCE(SUM(oi."lineTotal"), 0)::text        AS revenue,
           COUNT(DISTINCT o.id)                          AS orders
      FROM order_items oi
      JOIN orders    o  ON o.id = oi."orderId"
      JOIN retailers r  ON r.id = o."retailerId"
      LEFT JOIN routes   rt ON rt.id = r."routeId"
      LEFT JOIN products p  ON p.id = oi."productId"
     WHERE ${Prisma.join(conditions, ' AND ')}
     GROUP BY 1, 2, 3
  `;

  return rows.map((row) => ({
    salesExecutiveId: row.salesExecutiveId,
    scopeKey: row.scopeKey,
    periodKey: row.periodKey,
    weightKg: Number(row.weightKg),
    quantity: Number(row.quantity),
    revenue: Number(row.revenue),
    orders: Number(row.orders),
  }));
}

/**
 * Longest run of consecutive calendar days in a set of 'YYYY-MM-DD' keys.
 *
 * Reported, not paid on — see `longestStreak` on RuleContribution.
 */
function longestConsecutiveRun(dayKeys: string[]): number {
  if (dayKeys.length === 0) return 0;

  const sorted = [...dayKeys].sort();
  const DAY_MS = 86_400_000;

  let best = 1;
  let run = 1;

  for (let index = 1; index < sorted.length; index++) {
    const previous = Date.parse(`${sorted[index - 1]}T00:00:00Z`);
    const current = Date.parse(`${sorted[index]}T00:00:00Z`);

    run = current - previous === DAY_MS ? run + 1 : 1;
    best = Math.max(best, run);
  }

  return best;
}

export async function calculateIncentives(filters: IncentiveFilters): Promise<IncentiveResult> {
  // ---- Rules in force for this window --------------------------------
  const rules = await prisma.incentiveRule.findMany({
    where: {
      deletedAt: null,
      isActive: true,
      ...(filters.basis ? { basis: filters.basis } : {}),
      // A rule with no validity dates runs indefinitely.
      AND: [
        { OR: [{ validFrom: null }, { validFrom: { lte: filters.to } }] },
        { OR: [{ validUntil: null }, { validUntil: { gte: filters.from } }] },
      ],
    },
    include: {
      product: { select: { id: true, name: true } },
      category: { select: { id: true, name: true } },
      brand: { select: { id: true, name: true } },
    },
    orderBy: [{ priority: 'desc' }, { name: 'asc' }],
  });

  // ---- Sales aggregates, one query per scope actually referenced ------
  const needs = {
    all: rules.some((rule) => rule.scope === 'ALL'),
    product: rules.some((rule) => rule.scope === 'PRODUCT'),
    category: rules.some((rule) => rule.scope === 'CATEGORY'),
    brand: rules.some((rule) => rule.scope === 'BRAND'),
  };

  /*
   * THRESHOLD rules are evaluated period by period, which needs a bucketed
   * aggregate. Only the (bucket, scope) pairs actually referenced by a rule are
   * queried, so the common case — one daily and one monthly rule, both
   * unscoped — costs two extra queries however many rules exist.
   */
  const thresholdKeys = new Map<string, { bucket: 'day' | 'week' | 'month' | 'quarter' | 'year'; scope: 'none' | 'productId' | 'categoryId' | 'brandId' }>();

  const scopeColumnFor = (scope: string) =>
    (scope === 'PRODUCT' ? 'productId' : scope === 'CATEGORY' ? 'categoryId' : scope === 'BRAND' ? 'brandId' : 'none') as
      'none' | 'productId' | 'categoryId' | 'brandId';

  for (const rule of rules) {
    if (rule.basis !== 'THRESHOLD') continue;

    const bucket = PERIOD_BUCKET[rule.period as IncentivePeriod];
    const scope = scopeColumnFor(rule.scope);

    thresholdKeys.set(`${bucket}:${scope}`, { bucket, scope });
  }

  const [overall, byProduct, byCategory, byBrand, ...bucketed] = await Promise.all([
    // The overall figure is always needed — it is the executive's headline
    // volume even when no ALL-scoped rule exists.
    aggregateSales(filters, 'none'),
    needs.product ? aggregateSales(filters, 'productId') : Promise.resolve([]),
    needs.category ? aggregateSales(filters, 'categoryId') : Promise.resolve([]),
    needs.brand ? aggregateSales(filters, 'brandId') : Promise.resolve([]),
    ...[...thresholdKeys.values()].map((entry) =>
      aggregateSales(filters, entry.scope, entry.bucket),
    ),
  ]);

  /** `${bucket}:${scopeColumn}` -> `${executiveId}:${scopeKey}` -> rows per period. */
  const bucketedIndex = new Map<string, Map<string, AggregateRow[]>>();

  [...thresholdKeys.keys()].forEach((key, position) => {
    const map = new Map<string, AggregateRow[]>();

    for (const row of bucketed[position] ?? []) {
      const groupKey = `${row.salesExecutiveId}:${row.scopeKey ?? ''}`;
      const list = map.get(groupKey) ?? [];
      list.push(row);
      map.set(groupKey, list);
    }

    bucketedIndex.set(key, map);
  });

  const index = (rows: AggregateRow[]) => {
    const map = new Map<string, AggregateRow>();
    for (const row of rows) map.set(`${row.salesExecutiveId}:${row.scopeKey ?? ''}`, row);

    return map;
  };

  const overallByExec = index(overall);
  const productIndex = index(byProduct);
  const categoryIndex = index(byCategory);
  const brandIndex = index(byBrand);

  // ---- Executives in play ---------------------------------------------
  const executiveIds = [...new Set(overall.map((row) => row.salesExecutiveId))];

  const executives = await prisma.salesExecutive.findMany({
    where: {
      deletedAt: null,
      ...(filters.salesExecutiveId ? { id: filters.salesExecutiveId } : { id: { in: executiveIds } }),
    },
    select: { id: true, employeeCode: true, user: { select: { name: true } } },
    orderBy: { employeeCode: 'asc' },
  });

  // ---- Targets, for the slab rules -------------------------------------
  const targets = await prisma.target.findMany({
    where: {
      salesExecutiveId: { in: executives.map((executive) => executive.id) },
      periodStart: { lte: filters.to },
      periodEnd: { gte: filters.from },
    },
  });

  const targetsByExec = new Map<string, typeof targets>();
  for (const target of targets) {
    const list = targetsByExec.get(target.salesExecutiveId) ?? [];
    list.push(target);
    targetsByExec.set(target.salesExecutiveId, list);
  }

  // ---- Apply every rule to every executive -----------------------------
  const results: ExecutiveIncentive[] = executives.map((executive) => {
    const totals = overallByExec.get(`${executive.id}:`) ?? {
      salesExecutiveId: executive.id, scopeKey: null,
      weightKg: 0, quantity: 0, revenue: 0, orders: 0,
    };

    const contributions: RuleContribution[] = [];

    for (const rule of rules) {
      // Which slice of this executive's sales the rule looks at.
      const slice =
        rule.scope === 'PRODUCT' ? productIndex.get(`${executive.id}:${rule.productId ?? ''}`)
          : rule.scope === 'CATEGORY' ? categoryIndex.get(`${executive.id}:${rule.categoryId ?? ''}`)
            : rule.scope === 'BRAND' ? brandIndex.get(`${executive.id}:${rule.brandId ?? ''}`)
              : totals;

      const qualifying = slice ?? {
        weightKg: 0, quantity: 0, revenue: 0, orders: 0,
        salesExecutiveId: executive.id, scopeKey: null,
      };

      const scopeLabel =
        rule.scope === 'PRODUCT' ? rule.product?.name ?? 'Unknown product'
          : rule.scope === 'CATEGORY' ? rule.category?.name ?? 'Unknown category'
            : rule.scope === 'BRAND' ? rule.brand?.name ?? 'Unknown brand'
              : 'All products';

      let amount = 0;
      let rate = 0;
      let achievementPercent: number | null = null;
      let threshold: number | null = null;
      let qualifyingPeriods: number | null = null;
      let periodsWithSales: number | null = null;
      let longestStreak: number | null = null;
      let qualifyingPeriodKeys: string[] = [];
      let bestPeriodValue: number | null = null;
      let shortfall: number | null = null;
      let unearned = false;

      if (rule.basis === 'THRESHOLD') {
        const bucket = PERIOD_BUCKET[rule.period as IncentivePeriod];
        const scopeColumn = scopeColumnFor(rule.scope);

        const scopeKey =
          rule.scope === 'PRODUCT' ? rule.productId ?? ''
            : rule.scope === 'CATEGORY' ? rule.categoryId ?? ''
              : rule.scope === 'BRAND' ? rule.brandId ?? ''
                : '';

        const periods =
          bucketedIndex.get(`${bucket}:${scopeColumn}`)?.get(`${executive.id}:${scopeKey}`) ?? [];

        threshold = toNumber(rule.minQuantity);
        periodsWithSales = periods.length;

        const valueOf = (row: AggregateRow) =>
          rule.metric === 'REVENUE' ? row.revenue
            : rule.metric === 'ORDER_COUNT' ? row.orders
              : row.weightKg;

        /*
         * Every period that clears the bar pays, independently.
         *
         * Four separate 500 KG days pay ₹2,000 whether or not they are
         * adjacent. Requiring a streak would penalise the ordinary beat cycle,
         * where a rep works a different area each day — so the run length is
         * reported alongside but does not gate the money.
         */
        const qualifying = periods.filter((row) => valueOf(row) >= threshold!);

        qualifyingPeriods = qualifying.length;
        qualifyingPeriodKeys = qualifying
          .map((row) => row.periodKey ?? '')
          .filter(Boolean)
          .sort();

        longestStreak = bucket === 'day' ? longestConsecutiveRun(qualifyingPeriodKeys) : null;

        // The best single period is what a progress bar should track: for a
        // monthly rule read over one month it is simply the month's total.
        bestPeriodValue = periods.reduce((best, row) => Math.max(best, valueOf(row)), 0);
        shortfall = Math.max(0, threshold - bestPeriodValue);

        if (qualifyingPeriods === 0) {
          if (!filters.includeUnearned) continue;

          // Reported at zero so the dashboard can show the shortfall; it must
          // never reach a payout total.
          unearned = true;
        }

        rate = toNumber(rule.incentiveAmount);
        amount = toNumber(money(dec(rule.incentiveAmount).times(qualifyingPeriods)));

        // A threshold may also pay per unit on top of the flat amount, e.g.
        // "₹500 for the day plus ₹0.25 a KG once you clear 500 KG".
        if (!dec(rule.ratePerUnit).isZero()) {
          const qualifyingTotal = qualifying.reduce((sum, row) => sum + valueOf(row), 0);
          amount += toNumber(money(dec(qualifyingTotal).times(rule.ratePerUnit)));
        }
      } else if (rule.basis === 'TARGET_SLAB') {
        const target = (targetsByExec.get(executive.id) ?? []).find(
          (candidate) => candidate.period === rule.period && candidate.metric === rule.metric,
        );

        // No target assigned for that period/metric means nothing to measure
        // achievement against, so the slab simply does not pay.
        if (!target) continue;

        achievementPercent = percentage(target.achievedValue, target.targetValue);

        const from = toNumber(rule.fromPercent);
        const to = rule.toPercent === null ? Number.POSITIVE_INFINITY : toNumber(rule.toPercent);

        if (achievementPercent < from || achievementPercent >= to) continue;

        rate = toNumber(rule.incentiveAmount);
        amount = rate;

        // A slab may also pay a rate on the units delivered, e.g. a flat
        // ₹15,000 plus ₹0.50 per KG once the target is met.
        if (!dec(rule.ratePerUnit).isZero()) {
          amount += toNumber(money(dec(target.achievedValue).times(rule.ratePerUnit)));
        }
      } else {
        const basisValue =
          rule.basis === 'PER_KG' ? qualifying.weightKg
            : rule.basis === 'PER_UNIT' ? qualifying.quantity
              : qualifying.revenue;

        // Below the floor the scheme does not pay at all — that is what makes
        // it a threshold rather than a discount.
        if (basisValue < toNumber(rule.minQuantity)) continue;
        if (basisValue <= 0) continue;

        rate = toNumber(rule.ratePerUnit);

        amount = rule.basis === 'PER_REVENUE'
          // A revenue rule's rate is a percentage, not rupees per rupee.
          ? toNumber(money(dec(basisValue).times(rate).dividedBy(100)))
          : toNumber(money(dec(basisValue).times(rate)));

        amount += toNumber(rule.incentiveAmount);
      }

      let capped = false;
      if (rule.maxPayout !== null && amount > toNumber(rule.maxPayout)) {
        amount = toNumber(rule.maxPayout);
        capped = true;
      }

      if (amount <= 0 && !unearned) continue;

      contributions.push({
        ruleId: rule.id,
        ruleName: rule.name,
        basis: rule.basis as IncentiveBasis,
        scope: rule.scope as IncentiveScope,
        scopeLabel,
        qualifyingWeightKg: round(qualifying.weightKg, 3),
        qualifyingQuantity: round(qualifying.quantity, 3),
        qualifyingRevenue: round(qualifying.revenue, 2),
        rate,
        achievementPercent,
        threshold,
        qualifyingPeriods,
        periodsWithSales,
        longestStreak,
        qualifyingPeriodKeys,
        bestPeriodValue: bestPeriodValue === null ? null : round(bestPeriodValue, 3),
        shortfall: shortfall === null ? null : round(shortfall, 3),
        earned: !unearned,
        amount: round(amount, 2),
        capped,
      });
    }

    return {
      salesExecutiveId: executive.id,
      name: executive.user.name,
      employeeCode: executive.employeeCode,
      totalWeightKg: round(totals.weightKg, 3),
      totalQuantity: round(totals.quantity, 3),
      totalRevenue: round(totals.revenue, 2),
      orders: totals.orders,
      contributions,
      totalIncentive: round(
        toNumber(add(...contributions.map((contribution) => contribution.amount))),
        2,
      ),
    };
  });

  // Highest earner first — the question being asked of this screen is almost
  // always "who is owed what".
  results.sort((a, b) => b.totalIncentive - a.totalIncentive);

  return {
    from: filters.from.toISOString(),
    to: filters.to.toISOString(),
    executives: results,
    totals: {
      weightKg: round(results.reduce((sum, row) => sum + row.totalWeightKg, 0), 3),
      quantity: round(results.reduce((sum, row) => sum + row.totalQuantity, 0), 3),
      revenue: round(results.reduce((sum, row) => sum + row.totalRevenue, 0), 2),
      orders: results.reduce((sum, row) => sum + row.orders, 0),
      incentive: round(results.reduce((sum, row) => sum + row.totalIncentive, 0), 2),
    },
    rulesApplied: rules.map((rule) => ({
      id: rule.id,
      name: rule.name,
      basis: rule.basis,
      scope: rule.scope,
      scopeLabel:
        rule.product?.name ?? rule.category?.name ?? rule.brand?.name ?? 'All products',
    })),
  };
}

function round(value: number, places: number): number {
  return Number(value.toFixed(places));
}
