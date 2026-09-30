import { describe, expect, it } from 'vitest';
import { prisma } from '../../src/db/prisma';
import {
  authed, createProduct, createRetailer, createSalesExecutive, createTenant, createUser, login,
} from '../helpers';

/**
 * Incentive calculation.
 *
 * This decides what people get paid, so the tests assert exact rupee figures
 * against a deliberately simple book of sales rather than checking the shape
 * of the response.
 *
 * The book, all DELIVERED:
 *   Amul Butter  (brand Amul, category Dairy)  20 units x 5 KG = 100 KG, Rs 2000
 *   Amul Milk    (brand Amul, category Dairy)  10 units x 2 KG =  20 KG, Rs  500
 *   Parle Bisc.  (brand Parle, category Snacks) 5 units x 1 KG =   5 KG, Rs  250
 *                                              ----------------------------------
 *                                              35 units, 125 KG, Rs 2750
 */
describe('incentives', () => {
  async function fixture() {
    const tenant = await createTenant();
    const admin = await createUser({ tenantId: tenant.id, role: 'SUPER_ADMIN' });
    const { user: execUser, executive } = await createSalesExecutive(tenant.id);
    const retailer = await createRetailer(tenant.id, { salesExecutiveId: executive.id });

    const gst = await prisma.taxRate.create({
      data: { tenantId: tenant.id, name: 'GST 18%', rate: 18 },
    });

    const dairy = await prisma.category.create({
      data: { tenantId: tenant.id, code: 'DAIRY', name: 'Dairy' },
    });
    const snacks = await prisma.category.create({
      data: { tenantId: tenant.id, code: 'SNACK', name: 'Snacks' },
    });
    const amul = await prisma.brand.create({
      data: { tenantId: tenant.id, code: 'AMUL', name: 'Amul' },
    });
    const parle = await prisma.brand.create({
      data: { tenantId: tenant.id, code: 'PARLE', name: 'Parle' },
    });

    const butter = await createProduct(tenant.id, {
      name: 'Amul Butter', retailerPrice: 100, mrp: 120, weightKg: 5, stockQty: 1000,
      taxRateId: gst.id,
    });
    const milk = await createProduct(tenant.id, {
      name: 'Amul Milk', retailerPrice: 50, mrp: 60, weightKg: 2, stockQty: 1000,
      taxRateId: gst.id,
    });
    const biscuit = await createProduct(tenant.id, {
      name: 'Parle Biscuit', retailerPrice: 50, mrp: 60, weightKg: 1, stockQty: 1000,
      taxRateId: gst.id,
    });

    await prisma.product.update({
      where: { id: butter.id }, data: { categoryId: dairy.id, brandId: amul.id },
    });
    await prisma.product.update({
      where: { id: milk.id }, data: { categoryId: dairy.id, brandId: amul.id },
    });
    await prisma.product.update({
      where: { id: biscuit.id }, data: { categoryId: snacks.id, brandId: parle.id },
    });

    const session = await login(admin.email);

    // One delivered order carrying all three lines.
    const created = await authed(session).post('/api/v1/orders').send({
      retailerId: retailer.id,
      items: [
        { productId: butter.id, quantity: 20 },
        { productId: milk.id, quantity: 10 },
        { productId: biscuit.id, quantity: 5 },
      ],
    });

    expect(created.status).toBe(201);
    const orderId = created.body.data.id as string;

    for (const status of ['APPROVED', 'PACKED', 'DISPATCHED', 'OUT_FOR_DELIVERY', 'DELIVERED']) {
      const response = await authed(session).post(`/api/v1/orders/${orderId}/status`).send({ status });
      expect(response.status).toBe(200);
    }

    return {
      tenant, admin, session, execUser, executive, retailer,
      dairy, snacks, amul, parle, butter, milk, biscuit, orderId,
    };
  }

  const range = { from: '2000-01-01', to: '2099-12-31' };

  async function makeRule(tenantId: string, data: Record<string, unknown>) {
    return prisma.incentiveRule.create({
      data: {
        tenantId,
        name: 'Rule',
        period: 'MONTHLY',
        metric: 'WEIGHT_KG',
        basis: 'PER_KG',
        scope: 'ALL',
        ...data,
      } as never,
    });
  }

  function calculate(session: Awaited<ReturnType<typeof login>>, extra: Record<string, string> = {}) {
    return authed(session).get('/api/v1/incentives/calculate').query({ ...range, ...extra });
  }

  describe('per-KG schemes', () => {
    it('pays a flat rate across every KG delivered', async () => {
      const f = await fixture();
      await makeRule(f.tenant.id, { name: 'All lines Rs 2/KG', basis: 'PER_KG', ratePerUnit: 2 });

      const response = await calculate(f.session);
      const executive = response.body.data.executives[0];

      // 125 KG x Rs 2.
      expect(executive.totalWeightKg).toBe(125);
      expect(executive.totalIncentive).toBe(250);
      expect(executive.contributions).toHaveLength(1);
      expect(executive.contributions[0].qualifyingWeightKg).toBe(125);
    });

    it('supports a fractional rate without losing paise', async () => {
      const f = await fixture();
      await makeRule(f.tenant.id, { name: 'Rs 0.75/KG', basis: 'PER_KG', ratePerUnit: 0.75 });

      const response = await calculate(f.session);

      // 125 x 0.75 = 93.75 exactly.
      expect(response.body.data.executives[0].totalIncentive).toBe(93.75);
    });

    it('pays nothing below the minimum quantity', async () => {
      const f = await fixture();
      await makeRule(f.tenant.id, {
        name: 'Rs 2/KG over 500 KG', basis: 'PER_KG', ratePerUnit: 2, minQuantity: 500,
      });

      const response = await calculate(f.session);

      // 125 KG is under the 500 KG floor, so the scheme does not pay at all.
      expect(response.body.data.executives[0].contributions).toHaveLength(0);
      expect(response.body.data.executives[0].totalIncentive).toBe(0);
    });

    it('clips the payout at maxPayout', async () => {
      const f = await fixture();
      await makeRule(f.tenant.id, {
        name: 'Rs 10/KG capped at 500', basis: 'PER_KG', ratePerUnit: 10, maxPayout: 500,
      });

      const response = await calculate(f.session);
      const contribution = response.body.data.executives[0].contributions[0];

      // 125 x 10 = 1250, clipped to 500.
      expect(contribution.amount).toBe(500);
      expect(contribution.capped).toBe(true);
    });
  });

  describe('product, category and brand scopes', () => {
    it('pays only on the named product', async () => {
      const f = await fixture();
      await makeRule(f.tenant.id, {
        name: 'Butter push', basis: 'PER_KG', scope: 'PRODUCT', productId: f.butter.id, ratePerUnit: 3,
      });

      const response = await calculate(f.session);
      const contribution = response.body.data.executives[0].contributions[0];

      // Butter alone is 100 KG, not the 125 KG total.
      expect(contribution.qualifyingWeightKg).toBe(100);
      expect(contribution.amount).toBe(300);
      expect(contribution.scopeLabel).toBe('Amul Butter');
    });

    it('pays across a category', async () => {
      const f = await fixture();
      await makeRule(f.tenant.id, {
        name: 'Dairy push', basis: 'PER_KG', scope: 'CATEGORY', categoryId: f.dairy.id, ratePerUnit: 1,
      });

      const response = await calculate(f.session);
      const contribution = response.body.data.executives[0].contributions[0];

      // Butter 100 + Milk 20 = 120 KG; the Parle biscuit is excluded.
      expect(contribution.qualifyingWeightKg).toBe(120);
      expect(contribution.amount).toBe(120);
      expect(contribution.scopeLabel).toBe('Dairy');
    });

    it('pays across a brand', async () => {
      const f = await fixture();
      await makeRule(f.tenant.id, {
        name: 'Amul push', basis: 'PER_KG', scope: 'BRAND', brandId: f.amul.id, ratePerUnit: 2,
      });

      const response = await calculate(f.session);
      const contribution = response.body.data.executives[0].contributions[0];

      expect(contribution.qualifyingWeightKg).toBe(120);
      expect(contribution.amount).toBe(240);
      expect(contribution.scopeLabel).toBe('Amul');
    });

    it('stacks overlapping schemes rather than picking one', async () => {
      const f = await fixture();

      // A real trade scheme often layers a brand push on top of a base rate.
      await makeRule(f.tenant.id, { name: 'Base Rs 1/KG', basis: 'PER_KG', ratePerUnit: 1, priority: 1 });
      await makeRule(f.tenant.id, {
        name: 'Amul bonus Rs 2/KG', basis: 'PER_KG', scope: 'BRAND', brandId: f.amul.id,
        ratePerUnit: 2, priority: 10,
      });

      const response = await calculate(f.session);
      const executive = response.body.data.executives[0];

      expect(executive.contributions).toHaveLength(2);
      // 125 x 1 = 125, plus 120 x 2 = 240.
      expect(executive.totalIncentive).toBe(365);
    });
  });

  describe('per-unit and per-revenue schemes', () => {
    it('pays per unit sold', async () => {
      const f = await fixture();
      await makeRule(f.tenant.id, { name: 'Rs 5/unit', basis: 'PER_UNIT', ratePerUnit: 5 });

      const response = await calculate(f.session);

      // 35 units x Rs 5.
      expect(response.body.data.executives[0].totalIncentive).toBe(175);
    });

    it('treats a revenue rate as a percentage', async () => {
      const f = await fixture();
      await makeRule(f.tenant.id, { name: '2% of revenue', basis: 'PER_REVENUE', ratePerUnit: 2 });

      const response = await calculate(f.session);
      const executive = response.body.data.executives[0];

      // 2% of 2750, not Rs 2 per rupee.
      expect(executive.totalRevenue).toBe(2750);
      expect(executive.totalIncentive).toBe(55);
    });
  });

  describe('target slabs', () => {
    async function withTarget(f: Awaited<ReturnType<typeof fixture>>, achieved: number, target = 100) {
      const now = new Date();

      await prisma.target.create({
        data: {
          tenantId: f.tenant.id,
          salesExecutiveId: f.executive.id,
          period: 'MONTHLY',
          metric: 'WEIGHT_KG',
          periodStart: new Date(now.getFullYear(), now.getMonth(), 1),
          periodEnd: new Date(now.getFullYear(), now.getMonth() + 1, 0),
          targetValue: target,
          achievedValue: achieved,
          incentiveAmount: 0,
        },
      });
    }

    it('pays the slab once achievement reaches the band', async () => {
      const f = await fixture();
      await withTarget(f, 100, 100);
      await makeRule(f.tenant.id, {
        name: '100% target', basis: 'TARGET_SLAB', fromPercent: 100, incentiveAmount: 15000,
      });

      const response = await calculate(f.session);
      const contribution = response.body.data.executives[0].contributions[0];

      expect(contribution.achievementPercent).toBe(100);
      expect(contribution.amount).toBe(15000);
    });

    it('does not pay below the band', async () => {
      const f = await fixture();
      await withTarget(f, 80, 100);
      await makeRule(f.tenant.id, {
        name: '100% target', basis: 'TARGET_SLAB', fromPercent: 100, incentiveAmount: 15000,
      });

      expect((await calculate(f.session)).body.data.executives[0].contributions).toHaveLength(0);
    });

    it('picks the right band when several slabs exist', async () => {
      const f = await fixture();
      await withTarget(f, 105, 100);

      await makeRule(f.tenant.id, {
        name: '90-100%', basis: 'TARGET_SLAB', fromPercent: 90, toPercent: 100, incentiveAmount: 8000,
      });
      await makeRule(f.tenant.id, {
        name: '100-110%', basis: 'TARGET_SLAB', fromPercent: 100, toPercent: 110, incentiveAmount: 15000,
      });
      await makeRule(f.tenant.id, {
        name: '110%+', basis: 'TARGET_SLAB', fromPercent: 110, incentiveAmount: 22000,
      });

      const executive = (await calculate(f.session)).body.data.executives[0];

      // Bands are half-open, so 105% falls in exactly one of them.
      expect(executive.contributions).toHaveLength(1);
      expect(executive.contributions[0].ruleName).toBe('100-110%');
      expect(executive.totalIncentive).toBe(15000);
    });

    it('pays a flat slab plus a per-unit rate together', async () => {
      const f = await fixture();
      await withTarget(f, 200, 100);
      await makeRule(f.tenant.id, {
        name: 'Target + Rs 0.5/KG', basis: 'TARGET_SLAB', fromPercent: 100,
        incentiveAmount: 15000, ratePerUnit: 0.5,
      });

      const executive = (await calculate(f.session)).body.data.executives[0];

      // 15000 flat, plus 200 achieved KG x 0.5.
      expect(executive.totalIncentive).toBe(15100);
    });

    it('pays nothing when no target is assigned', async () => {
      const f = await fixture();
      await makeRule(f.tenant.id, {
        name: '100% target', basis: 'TARGET_SLAB', fromPercent: 100, incentiveAmount: 15000,
      });

      // Nothing to measure achievement against.
      expect((await calculate(f.session)).body.data.executives[0].contributions).toHaveLength(0);
    });
  });

  describe('what counts as earned', () => {
    it('excludes orders that are not delivered', async () => {
      const f = await fixture();
      await makeRule(f.tenant.id, { name: 'Rs 2/KG', basis: 'PER_KG', ratePerUnit: 2 });

      // A second order that only reaches DISPATCHED must not earn anything.
      const created = await authed(f.session).post('/api/v1/orders').send({
        retailerId: f.retailer.id,
        items: [{ productId: f.butter.id, quantity: 100 }],
      });

      for (const status of ['APPROVED', 'PACKED', 'DISPATCHED']) {
        await authed(f.session).post(`/api/v1/orders/${created.body.data.id}/status`).send({ status });
      }

      const executive = (await calculate(f.session)).body.data.executives[0];

      // Still only the delivered 125 KG.
      expect(executive.totalWeightKg).toBe(125);
      expect(executive.totalIncentive).toBe(250);
    });

    it('ignores an inactive rule', async () => {
      const f = await fixture();
      await makeRule(f.tenant.id, { name: 'Disabled', basis: 'PER_KG', ratePerUnit: 5, isActive: false });

      expect((await calculate(f.session)).body.data.executives[0].contributions).toHaveLength(0);
    });

    it('ignores a rule whose validity window has passed', async () => {
      const f = await fixture();
      await makeRule(f.tenant.id, {
        name: 'Expired', basis: 'PER_KG', ratePerUnit: 5,
        validFrom: new Date('2020-01-01'), validUntil: new Date('2020-12-31'),
      });

      const response = await authed(f.session)
        .get('/api/v1/incentives/calculate')
        .query({ from: '2026-01-01', to: '2026-12-31' });

      expect(response.body.data.executives[0]?.contributions ?? []).toHaveLength(0);
    });
  });

  describe('filters', () => {
    it('narrows to one basis', async () => {
      const f = await fixture();
      await makeRule(f.tenant.id, { name: 'Per KG', basis: 'PER_KG', ratePerUnit: 2 });
      await makeRule(f.tenant.id, { name: 'Per unit', basis: 'PER_UNIT', ratePerUnit: 1 });

      const all = await calculate(f.session);
      expect(all.body.data.executives[0].contributions).toHaveLength(2);

      const kgOnly = await calculate(f.session, { basis: 'PER_KG' });
      expect(kgOnly.body.data.executives[0].contributions).toHaveLength(1);
      expect(kgOnly.body.data.executives[0].totalIncentive).toBe(250);
    });

    it('narrows the qualifying sales by category', async () => {
      const f = await fixture();
      await makeRule(f.tenant.id, { name: 'Rs 2/KG', basis: 'PER_KG', ratePerUnit: 2 });

      const response = await calculate(f.session, { categoryId: f.dairy.id });
      const executive = response.body.data.executives[0];

      // Only the dairy lines count: 120 KG x Rs 2.
      expect(executive.totalWeightKg).toBe(120);
      expect(executive.totalIncentive).toBe(240);
    });

    it('honours the date range', async () => {
      const f = await fixture();
      await makeRule(f.tenant.id, { name: 'Rs 2/KG', basis: 'PER_KG', ratePerUnit: 2 });

      const response = await authed(f.session)
        .get('/api/v1/incentives/calculate')
        .query({ from: '2020-01-01', to: '2020-12-31' });

      expect(response.body.data.executives).toHaveLength(0);
      expect(response.body.data.totals.incentive).toBe(0);
    });
  });

  describe('access control', () => {
    it('scopes an executive to their own incentive', async () => {
      const f = await fixture();
      const other = await createSalesExecutive(f.tenant.id, 'Other Exec');
      const otherShop = await createRetailer(f.tenant.id, { salesExecutiveId: other.executive.id });

      const created = await authed(f.session).post('/api/v1/orders').send({
        retailerId: otherShop.id, items: [{ productId: f.butter.id, quantity: 50 }],
      });
      for (const status of ['APPROVED', 'PACKED', 'DISPATCHED', 'OUT_FOR_DELIVERY', 'DELIVERED']) {
        await authed(f.session).post(`/api/v1/orders/${created.body.data.id}/status`).send({ status });
      }

      await makeRule(f.tenant.id, { name: 'Rs 2/KG', basis: 'PER_KG', ratePerUnit: 2 });

      const adminView = await calculate(f.session);
      expect(adminView.body.data.executives).toHaveLength(2);

      const execView = await calculate(await login(f.execUser.email));
      expect(execView.body.data.executives).toHaveLength(1);
      expect(execView.body.data.executives[0].salesExecutiveId).toBe(f.executive.id);
    });

    it('keeps rule management to admins', async () => {
      const f = await fixture();
      const session = await login(f.execUser.email);

      expect((await authed(session).get('/api/v1/incentives/rules')).status).toBe(403);
      expect(
        (await authed(session).post('/api/v1/incentives/rules').send({ name: 'x' })).status,
      ).toBe(403);
    });
  });

  describe('rule validation', () => {
    it('refuses a product-scoped rule with no product', async () => {
      const f = await fixture();

      const response = await authed(f.session).post('/api/v1/incentives/rules').send({
        name: 'Bad scope', basis: 'PER_KG', scope: 'PRODUCT', ratePerUnit: 2,
      });

      expect(response.status).toBe(422);
      expect(response.body.error.details.productId).toBeDefined();
    });

    it('refuses a scheme that would pay nothing', async () => {
      const f = await fixture();

      const response = await authed(f.session).post('/api/v1/incentives/rules').send({
        name: 'Pays nothing', basis: 'PER_KG', scope: 'ALL', ratePerUnit: 0, incentiveAmount: 0,
      });

      expect(response.status).toBe(422);
    });

    it('refuses a scoped target slab', async () => {
      const f = await fixture();

      // Achievement is measured against the overall target, so scoping a slab
      // to one product would compare unlike things.
      const response = await authed(f.session).post('/api/v1/incentives/rules').send({
        name: 'Scoped slab', basis: 'TARGET_SLAB', scope: 'BRAND', brandId: f.amul.id,
        fromPercent: 100, incentiveAmount: 5000,
      });

      expect(response.status).toBe(422);
      expect(response.body.error.details.scope).toBeDefined();
    });

    it('refuses a revenue share above 100%', async () => {
      const f = await fixture();

      const response = await authed(f.session).post('/api/v1/incentives/rules').send({
        name: 'Too generous', basis: 'PER_REVENUE', scope: 'ALL', ratePerUnit: 150,
      });

      expect(response.status).toBe(422);
    });

    it('clears scope ids that do not match the chosen scope', async () => {
      const f = await fixture();

      const response = await authed(f.session).post('/api/v1/incentives/rules').send({
        name: 'Brand scheme', basis: 'PER_KG', scope: 'BRAND',
        brandId: f.amul.id, categoryId: f.dairy.id, productId: f.butter.id,
        ratePerUnit: 2,
      });

      expect(response.status).toBe(201);
      // A stale categoryId would make the admin screen show a scope the
      // engine does not actually use.
      expect(response.body.data.brandId).toBe(f.amul.id);
      expect(response.body.data.categoryId).toBeNull();
      expect(response.body.data.productId).toBeNull();
    });
  });
});
