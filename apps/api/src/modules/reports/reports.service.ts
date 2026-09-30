import { Prisma } from '@prisma/client';
import { prisma } from '../../db/prisma';

/**
 * Sales reporting.
 *
 * One engine, many reports. Every report the brief asks for — retailer wise,
 * product wise, category wise, brand wise, area wise, salesperson wise, date /
 * week / month wise, KG wise, volume wise — is the same aggregate over order
 * lines, differing only in what it groups by. Writing ten near-identical
 * queries would mean fixing the "exclude cancelled orders" rule in ten places.
 *
 * SECURITY: `dimension` comes from the query string, so it is used only as a
 * key into the fixed DIMENSIONS map below. The SQL fragments in that map are
 * developer-authored constants; nothing from the request is ever interpolated
 * into SQL. Every value is a bound parameter.
 */

export type Dimension =
  | 'retailer' | 'product' | 'category' | 'brand' | 'area' | 'route'
  | 'salesExecutive' | 'date' | 'week' | 'month' | 'shopType' | 'state';

interface DimensionConfig {
  label: string;
  /** Grouping key — must be unique per row. */
  key: string;
  /** Human-readable name for the row. */
  name: string;
  /** Optional secondary label (code, city). */
  detail?: string;
  /** Ordering when the caller has not picked a metric to sort by. */
  naturalOrder?: string;
}

const DIMENSIONS: Record<Dimension, DimensionConfig> = {
  retailer: { label: 'Retailer', key: 'r.id::text', name: 'r."shopName"', detail: 'r.code' },
  product: { label: 'Product', key: 'oi."productId"::text', name: 'oi."productName"', detail: 'oi.sku' },
  category: { label: 'Category', key: 'COALESCE(c.id::text, \'none\')', name: "COALESCE(c.name, 'Uncategorised')" },
  brand: { label: 'Brand', key: 'COALESCE(b.id::text, \'none\')', name: "COALESCE(b.name, 'No brand')" },
  area: { label: 'Area', key: 'COALESCE(a.id::text, \'none\')', name: "COALESCE(a.name, 'Unassigned')" },
  route: { label: 'Beat', key: 'COALESCE(rt.id::text, \'none\')', name: "COALESCE(rt.name, 'No beat')" },
  salesExecutive: {
    label: 'Sales executive',
    key: 'COALESCE(se.id::text, \'none\')',
    name: "COALESCE(su.name, 'Unassigned')",
    detail: 'se."employeeCode"',
  },
  shopType: { label: 'Shop type', key: 'COALESCE(r."shopType", \'other\')', name: 'COALESCE(r."shopType", \'other\')' },
  state: { label: 'State', key: 'COALESCE(ra."stateCode", \'--\')', name: 'COALESCE(ra."stateCode", \'--\')' },

  // Time buckets. date_trunc pushes the bucketing into Postgres, which is
  // where it belongs — pulling a year of orders into Node to group them would
  // move megabytes to produce twelve rows.
  date: { label: 'Date', key: `to_char(o."orderDate", 'YYYY-MM-DD')`, name: `to_char(o."orderDate", 'DD Mon YYYY')`, naturalOrder: '1 ASC' },
  week: { label: 'Week', key: `to_char(date_trunc('week', o."orderDate"), 'IYYY-"W"IW')`, name: `to_char(date_trunc('week', o."orderDate"), 'IYYY-"W"IW')`, naturalOrder: '1 ASC' },
  month: { label: 'Month', key: `to_char(o."orderDate", 'YYYY-MM')`, name: `to_char(o."orderDate", 'Mon YYYY')`, naturalOrder: '1 ASC' },
};

export type Metric = 'revenue' | 'weightKg' | 'volumeLtr' | 'quantity' | 'orders';

/**
 * Sort expressions.
 *
 * These repeat the aggregate rather than referencing the output alias, and
 * that is deliberate. The SELECT casts each sum to ::text to preserve Decimal
 * precision on the way out, so `ORDER BY "weightKg" DESC` would sort the TEXT
 * — putting '5.000' above '150.000' and silently ranking every KG report
 * backwards. Ordering by the numeric expression sorts by value.
 */
const SORTABLE_METRICS: Record<Metric, string> = {
  revenue: 'SUM(oi."lineTotal")',
  weightKg: 'SUM(oi."weightKg")',
  volumeLtr: 'SUM(oi."volumeLtr")',
  quantity: 'SUM(oi.quantity)',
  orders: 'COUNT(DISTINCT o.id)',
};

export interface ReportFilters {
  tenantId: string;
  dimension: Dimension;
  from?: Date;
  to?: Date;
  /** Defaults to every status except cancelled and rejected. */
  includeCancelled?: boolean;
  retailerId?: string;
  salesExecutiveId?: string;
  categoryId?: string;
  brandId?: string;
  areaId?: string;
  sortBy?: Metric;
  limit?: number;
}

export interface ReportRow {
  key: string;
  name: string;
  detail: string | null;
  orders: number;
  quantity: number;
  weightKg: number;
  volumeLtr: number;
  revenue: number;
  taxable: number;
  tax: number;
  /** Share of the total revenue, so a table reads without mental arithmetic. */
  sharePercent: number;
}

export interface ReportResult {
  dimension: Dimension;
  dimensionLabel: string;
  rows: ReportRow[];
  totals: Omit<ReportRow, 'key' | 'name' | 'detail' | 'sharePercent'>;
  generatedAt: string;
}

export async function runSalesReport(filters: ReportFilters): Promise<ReportResult> {
  const config = DIMENSIONS[filters.dimension];

  if (!config) {
    throw new Error(`Unknown report dimension: ${filters.dimension}`);
  }

  const from = filters.from ?? defaultFrom();
  const to = endOfDay(filters.to ?? new Date());

  // Every value below is bound; only the developer-authored fragments from
  // DIMENSIONS are raw.
  const conditions: Prisma.Sql[] = [
    Prisma.sql`o."tenantId" = ${filters.tenantId}::uuid`,
    Prisma.sql`o."deletedAt" IS NULL`,
    Prisma.sql`o."orderDate" >= ${from}`,
    Prisma.sql`o."orderDate" <= ${to}`,
  ];

  // Cancelled and rejected orders are excluded by default: including them
  // would overstate every revenue and KG figure in the business.
  if (!filters.includeCancelled) {
    conditions.push(Prisma.sql`o.status NOT IN ('CANCELLED', 'REJECTED')`);
  }

  if (filters.retailerId) conditions.push(Prisma.sql`o."retailerId" = ${filters.retailerId}::uuid`);
  if (filters.salesExecutiveId) conditions.push(Prisma.sql`o."salesExecutiveId" = ${filters.salesExecutiveId}::uuid`);
  if (filters.categoryId) conditions.push(Prisma.sql`p."categoryId" = ${filters.categoryId}::uuid`);
  if (filters.brandId) conditions.push(Prisma.sql`p."brandId" = ${filters.brandId}::uuid`);
  if (filters.areaId) conditions.push(Prisma.sql`rt."areaId" = ${filters.areaId}::uuid`);

  const where = Prisma.join(conditions, ' AND ');

  const orderBy = filters.sortBy
    ? Prisma.raw(`${SORTABLE_METRICS[filters.sortBy]} DESC NULLS LAST`)
    : Prisma.raw(config.naturalOrder ?? `${SORTABLE_METRICS.revenue} DESC NULLS LAST`);

  const limit = Math.min(Math.max(filters.limit ?? 200, 1), 1000);

  const rows = await prisma.$queryRaw<Array<{
    key: string; name: string; detail: string | null;
    orders: bigint; quantity: string; weightKg: string; volumeLtr: string;
    revenue: string; taxable: string; tax: string;
  }>>`
    SELECT ${Prisma.raw(config.key)}                             AS key,
           ${Prisma.raw(config.name)}                            AS name,
           ${Prisma.raw(config.detail ?? 'NULL')}                AS detail,
           COUNT(DISTINCT o.id)                                  AS orders,
           COALESCE(SUM(oi.quantity), 0)::text                   AS quantity,
           COALESCE(SUM(oi."weightKg"), 0)::text                 AS "weightKg",
           COALESCE(SUM(oi."volumeLtr"), 0)::text                AS "volumeLtr",
           COALESCE(SUM(oi."lineTotal"), 0)::text                AS revenue,
           COALESCE(SUM(oi."taxableAmount"), 0)::text            AS taxable,
           COALESCE(SUM(oi."cgstAmount" + oi."sgstAmount"
                      + oi."igstAmount" + oi."cessAmount"), 0)::text AS tax
      FROM order_items oi
      JOIN orders     o  ON o.id  = oi."orderId"
      JOIN retailers  r  ON r.id  = o."retailerId"
      LEFT JOIN retailer_addresses ra ON ra."retailerId" = r.id AND ra."isDefault" = true
      LEFT JOIN products   p  ON p.id  = oi."productId"
      LEFT JOIN categories c  ON c.id  = p."categoryId"
      LEFT JOIN brands     b  ON b.id  = p."brandId"
      LEFT JOIN routes     rt ON rt.id = r."routeId"
      LEFT JOIN areas      a  ON a.id  = rt."areaId"
      LEFT JOIN sales_executives se ON se.id = o."salesExecutiveId"
      LEFT JOIN users            su ON su.id = se."userId"
     WHERE ${where}
     GROUP BY 1, 2, 3
     ORDER BY ${orderBy}
     LIMIT ${limit}
  `;

  const parsed = rows.map((row) => ({
    key: String(row.key),
    name: String(row.name),
    detail: row.detail ? String(row.detail) : null,
    orders: Number(row.orders),
    quantity: Number(row.quantity),
    weightKg: Number(row.weightKg),
    volumeLtr: Number(row.volumeLtr),
    revenue: Number(row.revenue),
    taxable: Number(row.taxable),
    tax: Number(row.tax),
  }));

  /*
   * Totals are summed over the returned rows, NOT queried separately.
   *
   * A second aggregate query could disagree with the table above it when the
   * result is truncated by LIMIT — and a footer that does not match its own
   * column is the fastest way to lose a user's trust in a report.
   */
  const totals = parsed.reduce(
    (sum, row) => ({
      orders: sum.orders + row.orders,
      quantity: sum.quantity + row.quantity,
      weightKg: round(sum.weightKg + row.weightKg, 3),
      volumeLtr: round(sum.volumeLtr + row.volumeLtr, 3),
      revenue: round(sum.revenue + row.revenue, 2),
      taxable: round(sum.taxable + row.taxable, 2),
      tax: round(sum.tax + row.tax, 2),
    }),
    { orders: 0, quantity: 0, weightKg: 0, volumeLtr: 0, revenue: 0, taxable: 0, tax: 0 },
  );

  return {
    dimension: filters.dimension,
    dimensionLabel: config.label,
    rows: parsed.map((row) => ({
      ...row,
      sharePercent: totals.revenue > 0 ? round((row.revenue / totals.revenue) * 100, 2) : 0,
    })),
    totals,
    generatedAt: new Date().toISOString(),
  };
}

/** Dimensions offered to the UI, so the picker cannot drift from the engine. */
export function availableDimensions(): Array<{ value: Dimension; label: string }> {
  return (Object.keys(DIMENSIONS) as Dimension[]).map((value) => ({
    value,
    label: DIMENSIONS[value].label,
  }));
}

function defaultFrom(): Date {
  // Start of the current month — the period a distributor actually reviews.
  const now = new Date();

  return new Date(now.getFullYear(), now.getMonth(), 1);
}

function endOfDay(date: Date): Date {
  const end = new Date(date);
  end.setHours(23, 59, 59, 999);

  return end;
}

function round(value: number, places: number): number {
  return Number(value.toFixed(places));
}
