import { describe, expect, it } from 'vitest';
import { prisma } from '../../src/db/prisma';
import {
  authed, createProduct, createRetailer, createSalesExecutive, createTenant, createUser, login,
} from '../helpers';

/**
 * Threshold incentives — the two schemes the distributor actually runs:
 *
 *   MONTHLY  reach 13,000 KG in a month  -> Rs 15,000 once
 *   DAILY    reach    500 KG in a day    -> Rs 500 for each such day
 *
 * These stack, so 14,000 KG in a month that included four 500 KG days pays
 * 15,000 + (4 x 500) = Rs 17,000. That exact figure is asserted below.
 *
 * The book is written straight into the database rather than driven through
 * the order API. A realistic month needs ~29 delivered orders on 29 distinct
 * days, which is 145 status transitions over HTTP — and the order lifecycle is
 * already covered exhaustively by orders.test.ts. What is under test here is
 * the arithmetic the engine performs on delivered rows, so delivered rows are
 * what the fixture creates.
 */
describe('threshold incentives', () => {
  /** A 1 KG product priced at Rs 10, so quantity, KG and Rs stay easy to read. */
  async function fixture() {
    const tenant = await createTenant();
    const admin = await createUser({ tenantId: tenant.id, role: 'SUPER_ADMIN' });
    const { user: execUser, executive } = await createSalesExecutive(tenant.id);
    const retailer = await createRetailer(tenant.id, { salesExecutiveId: executive.id });

    const gst = await prisma.taxRate.create({
      data: { tenantId: tenant.id, name: 'GST 18%', rate: 18 },
    });

    const brand = await prisma.brand.create({
      data: { tenantId: tenant.id, code: 'AMUL', name: 'Amul' },
    });
    const other = await prisma.brand.create({
      data: { tenantId: tenant.id, code: 'PARLE', name: 'Parle' },
    });

    const unit = await createProduct(tenant.id, {
      name: 'One KG Pack', retailerPrice: 10, mrp: 12, weightKg: 1,
      stockQty: 1_000_000, taxRateId: gst.id,
    });
    const rival = await createProduct(tenant.id, {
      name: 'Rival Pack', retailerPrice: 10, mrp: 12, weightKg: 1,
      stockQty: 1_000_000, taxRateId: gst.id,
    });

    await prisma.product.update({ where: { id: unit.id }, data: { brandId: brand.id } });
    await prisma.product.update({ where: { id: rival.id }, data: { brandId: other.id } });

    let sequence = 0;

    /**
     * One delivered order of `kg` kilograms, delivered at `isoInstant`.
     *
     * `deliveredAt` is what the engine buckets on, so it is set explicitly
     * rather than left to now().
     */
    const deliver = async (isoInstant: string, kg: number, productId = unit.id) => {
      sequence += 1;

      const product = productId === unit.id ? unit : rival;

      const order = await prisma.order.create({
        data: {
          tenantId: tenant.id,
          retailerId: retailer.id,
          salesExecutiveId: executive.id,
          placedByUserId: admin.id,
          orderNumber: `TST/${String(sequence).padStart(5, '0')}`,
          status: 'DELIVERED',
          orderDate: new Date(isoInstant),
          deliveredAt: new Date(isoInstant),
          totalWeightKg: kg,
          totalQuantity: kg,
          totalAmount: kg * 10,
          itemCount: 1,
          items: {
            create: [{
              productId: product.id,
              productName: product.name,
              sku: product.sku,
              unitCode: 'KG',
              quantity: kg,
              unitPrice: 10,
              mrp: 12,
              taxRate: 18,
              taxableAmount: kg * 10,
              lineTotal: kg * 10,
              weightKg: kg,
            }],
          },
        },
      });

      return order.id;
    };

    return { tenant, admin, executive, execUser, retailer, brand, other, unit, rival, deliver };
  }

  async function makeRule(tenantId: string, data: Record<string, unknown>) {
    return prisma.incentiveRule.create({
      data: {
        tenantId,
        name: 'Threshold rule',
        period: 'MONTHLY',
        metric: 'WEIGHT_KG',
        basis: 'THRESHOLD',
        scope: 'ALL',
        ...data,
      } as never,
    });
  }

  const monthlyRule = (tenantId: string) =>
    makeRule(tenantId, {
      name: 'Monthly 13,000 KG', period: 'MONTHLY',
      minQuantity: 13_000, incentiveAmount: 15_000,
    });

  const dailyRule = (tenantId: string) =>
    makeRule(tenantId, {
      name: 'Daily 500 KG', period: 'DAILY',
      minQuantity: 500, incentiveAmount: 500,
    });

  /** June 2026 — a settled month, so nothing here depends on today's date. */
  const june = { from: '2026-06-01', to: '2026-06-30' };

  async function calculate(email: string, query: Record<string, string> = {}) {
    const session = await login(email);
    const response = await authed(session).get('/api/v1/incentives/calculate').query({ ...june, ...query });

    expect(response.status).toBe(200);

    return response.body.data;
  }

  const contribution = (data: { executives: Array<{ contributions: Array<{ ruleName: string }> }> }, name: string) =>
    data.executives[0]?.contributions.find((row) => row.ruleName === name);

  // =====================================================================
  // The headline scenario, exactly as specified
  // =====================================================================

  it('pays 15,000 + 2,000 = 17,000 for 14,000 KG including four 500 KG days', async () => {
    const f = await fixture();
    await monthlyRule(f.tenant.id);
    await dailyRule(f.tenant.id);

    // Four consecutive qualifying days: 4 x 500 = 2,000 KG.
    await f.deliver('2026-06-01T09:00:00+05:30', 500);
    await f.deliver('2026-06-02T09:00:00+05:30', 500);
    await f.deliver('2026-06-03T09:00:00+05:30', 500);
    await f.deliver('2026-06-04T09:00:00+05:30', 500);

    // The remaining 12,000 KG spread over 25 days that each stay under the bar
    // (480 KG), so they add to the monthly total without earning a daily bonus.
    for (let day = 5; day <= 29; day++) {
      await f.deliver(`2026-06-${String(day).padStart(2, '0')}T09:00:00+05:30`, 480);
    }

    const data = await calculate(f.admin.email);

    expect(data.executives[0].totalWeightKg).toBe(14_000);

    const monthly = contribution(data, 'Monthly 13,000 KG')!;
    const daily = contribution(data, 'Daily 500 KG')!;

    expect(monthly.amount).toBe(15_000);
    expect(monthly.qualifyingPeriods).toBe(1);

    expect(daily.amount).toBe(2_000);
    expect(daily.qualifyingPeriods).toBe(4);
    expect(daily.qualifyingPeriodKeys).toEqual([
      '2026-06-01', '2026-06-02', '2026-06-03', '2026-06-04',
    ]);

    // The four days happened to be back to back. Reported, not required.
    expect(daily.longestStreak).toBe(4);

    expect(data.executives[0].totalIncentive).toBe(17_000);
    expect(data.totals.incentive).toBe(17_000);
  });

  // =====================================================================
  // Monthly threshold
  // =====================================================================

  it('pays the monthly bonus once, not once per qualifying day', async () => {
    const f = await fixture();
    await monthlyRule(f.tenant.id);

    // 14 days x 1,000 KG — every one of them a big day.
    for (let day = 1; day <= 14; day++) {
      await f.deliver(`2026-06-${String(day).padStart(2, '0')}T09:00:00+05:30`, 1_000);
    }

    const data = await calculate(f.admin.email);
    const monthly = contribution(data, 'Monthly 13,000 KG')!;

    expect(monthly.qualifyingPeriods).toBe(1);
    expect(monthly.amount).toBe(15_000);
  });

  it('pays nothing when the month falls short of the bar', async () => {
    const f = await fixture();
    await monthlyRule(f.tenant.id);

    await f.deliver('2026-06-10T09:00:00+05:30', 12_999);

    const data = await calculate(f.admin.email);

    // One KG short is short. No pro-rata, no rounding up.
    expect(contribution(data, 'Monthly 13,000 KG')).toBeUndefined();
    expect(data.executives[0].totalIncentive).toBe(0);
  });

  it('treats exactly 13,000 KG as reaching the target', async () => {
    const f = await fixture();
    await monthlyRule(f.tenant.id);

    await f.deliver('2026-06-10T09:00:00+05:30', 13_000);

    const data = await calculate(f.admin.email);

    expect(contribution(data, 'Monthly 13,000 KG')!.amount).toBe(15_000);
  });

  it('pays once for each qualifying month in a multi-month window', async () => {
    const f = await fixture();
    await monthlyRule(f.tenant.id);

    await f.deliver('2026-06-10T09:00:00+05:30', 13_500);
    await f.deliver('2026-07-10T09:00:00+05:30', 14_000);
    await f.deliver('2026-08-10T09:00:00+05:30', 900); // short month, no bonus

    const session = await login(f.admin.email);
    const response = await authed(session)
      .get('/api/v1/incentives/calculate')
      .query({ from: '2026-06-01', to: '2026-08-31' });

    const monthly = response.body.data.executives[0].contributions
      .find((row: { ruleName: string }) => row.ruleName === 'Monthly 13,000 KG');

    expect(monthly.qualifyingPeriods).toBe(2);
    expect(monthly.periodsWithSales).toBe(3);
    expect(monthly.amount).toBe(30_000);
  });

  // =====================================================================
  // Daily threshold
  // =====================================================================

  it('pays for qualifying days that are not consecutive', async () => {
    const f = await fixture();
    await dailyRule(f.tenant.id);

    // Mon, Wed, Fri, Sun — an ordinary beat cycle, different area each day.
    await f.deliver('2026-06-01T09:00:00+05:30', 600);
    await f.deliver('2026-06-03T09:00:00+05:30', 600);
    await f.deliver('2026-06-05T09:00:00+05:30', 600);
    await f.deliver('2026-06-07T09:00:00+05:30', 600);

    const data = await calculate(f.admin.email);
    const daily = contribution(data, 'Daily 500 KG')!;

    /*
     * The scheme rewards the day, not the streak. Requiring back-to-back days
     * would pay this rep nothing for 2,400 KG of sales while paying a rep with
     * an identical total but a different route pattern Rs 2,000.
     */
    expect(daily.qualifyingPeriods).toBe(4);
    expect(daily.amount).toBe(2_000);
    expect(daily.longestStreak).toBe(1);
  });

  it('reports the longest run of back-to-back qualifying days', async () => {
    const f = await fixture();
    await dailyRule(f.tenant.id);

    for (const day of [1, 2, 3, 8, 20, 21]) {
      await f.deliver(`2026-06-${String(day).padStart(2, '0')}T09:00:00+05:30`, 700);
    }

    const daily = contribution(await calculate(f.admin.email), 'Daily 500 KG')!;

    expect(daily.qualifyingPeriods).toBe(6);
    expect(daily.longestStreak).toBe(3);
    expect(daily.amount).toBe(3_000);
  });

  it('excludes a day that falls one KG short', async () => {
    const f = await fixture();
    await dailyRule(f.tenant.id);

    await f.deliver('2026-06-01T09:00:00+05:30', 499);
    await f.deliver('2026-06-02T09:00:00+05:30', 500);

    const daily = contribution(await calculate(f.admin.email), 'Daily 500 KG')!;

    expect(daily.qualifyingPeriods).toBe(1);
    expect(daily.periodsWithSales).toBe(2);
    expect(daily.amount).toBe(500);
  });

  it('sums several orders on the same day before testing the bar', async () => {
    const f = await fixture();
    await dailyRule(f.tenant.id);

    // Three drops on one beat: individually short, together over the line.
    await f.deliver('2026-06-01T09:00:00+05:30', 200);
    await f.deliver('2026-06-01T13:00:00+05:30', 200);
    await f.deliver('2026-06-01T17:00:00+05:30', 150);

    const daily = contribution(await calculate(f.admin.email), 'Daily 500 KG')!;

    expect(daily.qualifyingPeriods).toBe(1);
    expect(daily.amount).toBe(500);
  });

  // =====================================================================
  // Day boundaries
  // =====================================================================

  it('buckets an early-morning delivery into the Indian day, not the UTC day', async () => {
    const f = await fixture();
    await dailyRule(f.tenant.id);

    /*
     * 02:00 IST on 2 June is 20:30 UTC on 1 June. Bucketing in UTC would move
     * this 300 KG onto the 1st, pushing that day over 500 and leaving the 2nd
     * short — paying the wrong day, and in this case paying once instead of
     * twice.
     */
    await f.deliver('2026-06-01T18:00:00+05:30', 300);
    await f.deliver('2026-06-02T02:00:00+05:30', 300);
    await f.deliver('2026-06-02T11:00:00+05:30', 250);

    const daily = contribution(await calculate(f.admin.email), 'Daily 500 KG')!;

    // 1 June = 300 KG (short). 2 June = 300 + 250 = 550 KG (qualifies).
    expect(daily.qualifyingPeriodKeys).toEqual(['2026-06-02']);
    expect(daily.amount).toBe(500);
  });

  // =====================================================================
  // Scope, caps and eligibility
  // =====================================================================

  it('applies a brand-scoped threshold to that brand only', async () => {
    const f = await fixture();
    await makeRule(f.tenant.id, {
      name: 'Amul 500 KG day', period: 'DAILY', scope: 'BRAND', brandId: f.brand.id,
      minQuantity: 500, incentiveAmount: 500,
    });

    // 400 KG of Amul + 400 KG of a rival on the same day. The day total clears
    // 500 but the Amul-only figure does not, so the scheme must not pay.
    await f.deliver('2026-06-01T09:00:00+05:30', 400);
    await f.deliver('2026-06-01T10:00:00+05:30', 400, f.rival.id);

    // Next day is genuinely 500 KG of Amul.
    await f.deliver('2026-06-02T09:00:00+05:30', 500);

    const daily = contribution(await calculate(f.admin.email), 'Amul 500 KG day')!;

    expect(daily.qualifyingPeriodKeys).toEqual(['2026-06-02']);
    expect(daily.amount).toBe(500);
  });

  it('caps an accumulating daily scheme at maxPayout', async () => {
    const f = await fixture();
    await makeRule(f.tenant.id, {
      name: 'Capped daily', period: 'DAILY',
      minQuantity: 500, incentiveAmount: 500, maxPayout: 1_500,
    });

    for (let day = 1; day <= 6; day++) {
      await f.deliver(`2026-06-0${day}T09:00:00+05:30`, 600);
    }

    const daily = contribution(await calculate(f.admin.email), 'Capped daily')!;

    expect(daily.qualifyingPeriods).toBe(6);
    expect(daily.capped).toBe(true);
    expect(daily.amount).toBe(1_500);
  });

  it('ignores days whose orders were never delivered', async () => {
    const f = await fixture();
    await dailyRule(f.tenant.id);

    const shipped = await f.deliver('2026-06-01T09:00:00+05:30', 900);
    await prisma.order.update({
      where: { id: shipped },
      data: { status: 'DISPATCHED', deliveredAt: null },
    });

    await f.deliver('2026-06-02T09:00:00+05:30', 900);

    const daily = contribution(await calculate(f.admin.email), 'Daily 500 KG')!;

    // Goods in a van are not goods in a shop. Only the delivered day earns.
    expect(daily.qualifyingPeriods).toBe(1);
    expect(daily.qualifyingPeriodKeys).toEqual(['2026-06-02']);
  });

  it('pays a flat amount plus a per-KG rate when both are set', async () => {
    const f = await fixture();
    await makeRule(f.tenant.id, {
      name: 'Day bonus plus rate', period: 'DAILY',
      minQuantity: 500, incentiveAmount: 500, ratePerUnit: 0.25,
    });

    await f.deliver('2026-06-01T09:00:00+05:30', 600);
    await f.deliver('2026-06-02T09:00:00+05:30', 400); // short, contributes nothing

    const daily = contribution(await calculate(f.admin.email), 'Day bonus plus rate')!;

    // 500 flat + (600 qualifying KG x 0.25) = 650. The 400 KG day is excluded
    // from the rate as well as the flat amount.
    expect(daily.amount).toBe(650);
  });

  it('lets a sales executive see their own threshold progress but not a colleague', async () => {
    const f = await fixture();
    await dailyRule(f.tenant.id);
    await monthlyRule(f.tenant.id);

    const colleague = await createSalesExecutive(f.tenant.id, 'Other Rep');
    const theirShop = await createRetailer(f.tenant.id, {
      salesExecutiveId: colleague.executive.id,
    });

    await prisma.order.create({
      data: {
        tenantId: f.tenant.id,
        retailerId: theirShop.id,
        salesExecutiveId: colleague.executive.id,
        placedByUserId: f.admin.id,
        orderNumber: 'TST/OTHER',
        status: 'DELIVERED',
        orderDate: new Date('2026-06-01T09:00:00+05:30'),
        deliveredAt: new Date('2026-06-01T09:00:00+05:30'),
        totalWeightKg: 20_000, totalQuantity: 20_000, totalAmount: 200_000, itemCount: 1,
        items: {
          create: [{
            productId: f.unit.id, productName: f.unit.name, sku: f.unit.sku, unitCode: 'KG',
            quantity: 20_000, unitPrice: 10, mrp: 12, taxRate: 18,
            taxableAmount: 200_000, lineTotal: 200_000, weightKg: 20_000,
          }],
        },
      },
    });

    await f.deliver('2026-06-01T09:00:00+05:30', 600);

    const data = await calculate(f.execUser.email);

    expect(data.executives).toHaveLength(1);
    expect(data.executives[0].totalWeightKg).toBe(600);

    // Their own daily bonus only — none of the colleague's 20,000 KG.
    expect(contribution(data, 'Daily 500 KG')!.amount).toBe(500);
    expect(contribution(data, 'Monthly 13,000 KG')).toBeUndefined();
  });

  // =====================================================================
  // Progress reporting for the dashboards
  // =====================================================================

  it('hides a scheme that has not paid yet unless progress is asked for', async () => {
    const f = await fixture();
    await monthlyRule(f.tenant.id);

    await f.deliver('2026-06-10T09:00:00+05:30', 11_200);

    const payable = await calculate(f.admin.email);

    // The payout screen must not list a scheme that owes nothing.
    expect(contribution(payable, 'Monthly 13,000 KG')).toBeUndefined();

    const progress = await calculate(f.admin.email, { includeUnearned: 'true' });
    const monthly = contribution(progress, 'Monthly 13,000 KG')!;

    expect(monthly.earned).toBe(false);
    expect(monthly.amount).toBe(0);
    expect(monthly.bestPeriodValue).toBe(11_200);
    expect(monthly.shortfall).toBe(1_800);
    expect(monthly.rate).toBe(15_000);
  });

  it('never lets an unearned scheme add to a payout total', async () => {
    const f = await fixture();
    await monthlyRule(f.tenant.id);
    await dailyRule(f.tenant.id);

    // One 600 KG day: earns the daily bonus, nowhere near the monthly bar.
    await f.deliver('2026-06-10T09:00:00+05:30', 600);

    const progress = await calculate(f.admin.email, { includeUnearned: 'true' });

    expect(progress.executives[0].contributions).toHaveLength(2);
    expect(progress.executives[0].totalIncentive).toBe(500);
    expect(progress.totals.incentive).toBe(500);
  });

  it('reports zero shortfall once the bar is cleared', async () => {
    const f = await fixture();
    await monthlyRule(f.tenant.id);

    await f.deliver('2026-06-10T09:00:00+05:30', 13_400);

    const monthly = contribution(
      await calculate(f.admin.email, { includeUnearned: 'true' }),
      'Monthly 13,000 KG',
    )!;

    expect(monthly.earned).toBe(true);
    expect(monthly.shortfall).toBe(0);
    expect(monthly.bestPeriodValue).toBe(13_400);
  });

  // =====================================================================
  // Rule validation
  // =====================================================================

  it('refuses a threshold scheme with no bar to clear', async () => {
    const f = await fixture();
    const session = await login(f.admin.email);

    const response = await authed(session).post('/api/v1/incentives/rules').send({
      name: 'No bar', basis: 'THRESHOLD', period: 'DAILY',
      minQuantity: 0, incentiveAmount: 500,
    });

    expect(response.status).toBe(422);
    expect(response.body.error.message).toMatch(/quantity that must be reached/i);
  });

  it('refuses a threshold scheme that would pay nothing', async () => {
    const f = await fixture();
    const session = await login(f.admin.email);

    const response = await authed(session).post('/api/v1/incentives/rules').send({
      name: 'No pay', basis: 'THRESHOLD', period: 'DAILY',
      minQuantity: 500, incentiveAmount: 0, ratePerUnit: 0,
    });

    expect(response.status).toBe(422);
  });

  it('accepts the two schemes from the brief through the API', async () => {
    const f = await fixture();
    const session = await login(f.admin.email);

    const monthly = await authed(session).post('/api/v1/incentives/rules').send({
      name: 'Monthly 13,000 KG', basis: 'THRESHOLD', period: 'MONTHLY', metric: 'WEIGHT_KG',
      minQuantity: 13_000, incentiveAmount: 15_000,
    });
    const daily = await authed(session).post('/api/v1/incentives/rules').send({
      name: 'Daily 500 KG', basis: 'THRESHOLD', period: 'DAILY', metric: 'WEIGHT_KG',
      minQuantity: 500, incentiveAmount: 500,
    });

    expect(monthly.status).toBe(201);
    expect(daily.status).toBe(201);

    await f.deliver('2026-06-01T09:00:00+05:30', 13_500);

    const data = await calculate(f.admin.email);

    // 15,000 for the month + 500 for the one enormous day.
    expect(data.executives[0].totalIncentive).toBe(15_500);
  });
});
