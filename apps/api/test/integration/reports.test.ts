import { describe, expect, it } from 'vitest';
import { prisma } from '../../src/db/prisma';
import {
  authed, createProduct, createRetailer, createSalesExecutive, createTenant, createUser, login,
} from '../helpers';

/**
 * Sales reports.
 *
 * A report that is merely plausible is worse than no report — someone will
 * make a purchasing decision on it. These tests assert exact arithmetic
 * against a known book of orders rather than checking the shape of the
 * response.
 */
describe('sales reports', () => {
  /**
   * A deterministic book:
   *   Shop A — 10 × Heavy (5 KG, ₹118)  = 50 KG, ₹1180
   *   Shop A —  5 × Light (1 KG, ₹236)  =  5 KG, ₹1180
   *   Shop B — 20 × Heavy               = 100 KG, ₹2360
   * Plus one CANCELLED order that must never appear in any total.
   */
  async function fixture() {
    const tenant = await createTenant();
    const admin = await createUser({ tenantId: tenant.id, role: 'SUPER_ADMIN' });
    const { user: execUser, executive } = await createSalesExecutive(tenant.id);

    const shopA = await createRetailer(tenant.id, { shopName: 'Shop A', salesExecutiveId: executive.id });
    const shopB = await createRetailer(tenant.id, { shopName: 'Shop B', salesExecutiveId: executive.id });

    // One shared 18% rate, created up front. GST rates are unique per tenant,
    // so both products must point at the same row rather than each owning one.
    const gst18 = await prisma.taxRate.create({
      data: { tenantId: tenant.id, name: 'GST 18%', rate: 18 },
    });

    const heavy = await createProduct(tenant.id, {
      name: 'Heavy Item', retailerPrice: 118, mrp: 150, weightKg: 5,
      volumeLtr: 0.5, stockQty: 10_000, taxRateId: gst18.id,
    });
    const light = await createProduct(tenant.id, {
      name: 'Light Item', retailerPrice: 236, mrp: 300, weightKg: 1,
      volumeLtr: 0.5, stockQty: 10_000, taxRateId: gst18.id,
    });

    const session = await login(admin.email);

    const place = async (retailerId: string, productId: string, quantity: number) => {
      const response = await authed(session)
        .post('/api/v1/orders')
        .send({ retailerId, items: [{ productId, quantity }] });

      expect(response.status).toBe(201);

      return response.body.data.id as string;
    };

    await place(shopA.id, heavy.id, 10);
    await place(shopA.id, light.id, 5);
    await place(shopB.id, heavy.id, 20);

    const cancelled = await place(shopB.id, heavy.id, 100);
    await authed(session).post(`/api/v1/orders/${cancelled}/status`).send({ status: 'CANCELLED' });

    return { tenant, admin, session, execUser, executive, shopA, shopB, heavy, light };
  }

  const range = { from: '2000-01-01', to: '2099-12-31' };

  it('groups by retailer with exact totals', async () => {
    const f = await fixture();

    const response = await authed(f.session).get('/api/v1/reports/sales').query({
      dimension: 'retailer', ...range, sortBy: 'weightKg',
    });

    expect(response.status).toBe(200);

    const rows = response.body.data.rows as Array<{ name: string; weightKg: number; revenue: number; orders: number }>;

    const shopB = rows.find((row) => row.name === 'Shop B')!;
    const shopA = rows.find((row) => row.name === 'Shop A')!;

    // Shop B: 20 × 5 KG = 100 KG, ₹2360 — the cancelled 100-unit order is
    // excluded, which is the single most important rule in this report.
    expect(shopB.weightKg).toBe(100);
    expect(shopB.revenue).toBe(2360);
    expect(shopB.orders).toBe(1);

    // Shop A: 50 + 5 KG across two orders, ₹2360 total.
    expect(shopA.weightKg).toBe(55);
    expect(shopA.revenue).toBe(2360);
    expect(shopA.orders).toBe(2);
  });

  it('excludes cancelled orders unless explicitly asked for', async () => {
    const f = await fixture();

    const excluded = await authed(f.session).get('/api/v1/reports/sales').query({
      dimension: 'retailer', ...range,
    });

    const included = await authed(f.session).get('/api/v1/reports/sales').query({
      dimension: 'retailer', ...range, includeCancelled: true,
    });

    expect(excluded.body.data.totals.weightKg).toBe(155);
    // The cancelled order adds 100 × 5 KG.
    expect(included.body.data.totals.weightKg).toBe(655);
  });

  it('groups by product', async () => {
    const f = await fixture();

    const response = await authed(f.session).get('/api/v1/reports/sales').query({
      dimension: 'product', ...range, sortBy: 'weightKg',
    });

    const rows = response.body.data.rows as Array<{ name: string; weightKg: number; quantity: number }>;

    expect(rows[0]!.name).toBe('Heavy Item');
    expect(rows[0]!.weightKg).toBe(150); // 30 units × 5 KG
    expect(rows[0]!.quantity).toBe(30);

    const light = rows.find((row) => row.name === 'Light Item')!;
    expect(light.weightKg).toBe(5);
  });

  it('reports volume separately from weight', async () => {
    const f = await fixture();

    const response = await authed(f.session).get('/api/v1/reports/sales').query({
      dimension: 'product', ...range, sortBy: 'volumeLtr',
    });

    // 35 units in total, each 0.5 L.
    expect(response.body.data.totals.volumeLtr).toBe(17.5);
    expect(response.body.data.totals.weightKg).toBe(155);
  });

  it('groups by sales executive', async () => {
    const f = await fixture();

    const response = await authed(f.session).get('/api/v1/reports/sales').query({
      dimension: 'salesExecutive', ...range,
    });

    const rows = response.body.data.rows as Array<{ weightKg: number; orders: number }>;

    expect(rows).toHaveLength(1);
    expect(rows[0]!.weightKg).toBe(155);
    expect(rows[0]!.orders).toBe(3);
  });

  it('groups by time period', async () => {
    const f = await fixture();

    const response = await authed(f.session).get('/api/v1/reports/sales').query({
      dimension: 'month', ...range,
    });

    // Everything was placed today, so it lands in one bucket.
    expect(response.body.data.rows).toHaveLength(1);
    expect(response.body.data.rows[0].weightKg).toBe(155);
  });

  it('keeps taxable + tax equal to revenue', async () => {
    const f = await fixture();

    const response = await authed(f.session).get('/api/v1/reports/sales').query({
      dimension: 'retailer', ...range,
    });

    const totals = response.body.data.totals;

    // Prices are tax-inclusive, so revenue must reconcile exactly. A report
    // whose own columns do not add up destroys trust in every other figure.
    expect(Number((totals.taxable + totals.tax).toFixed(2))).toBe(totals.revenue);
  });

  it('computes share percentages that sum to 100', async () => {
    const f = await fixture();

    const response = await authed(f.session).get('/api/v1/reports/sales').query({
      dimension: 'retailer', ...range,
    });

    const share = (response.body.data.rows as Array<{ sharePercent: number }>)
      .reduce((sum, row) => sum + row.sharePercent, 0);

    expect(Math.round(share)).toBe(100);
  });

  it('honours the date range', async () => {
    const f = await fixture();

    const response = await authed(f.session).get('/api/v1/reports/sales').query({
      dimension: 'retailer', from: '2020-01-01', to: '2020-12-31',
    });

    expect(response.body.data.rows).toHaveLength(0);
    expect(response.body.data.totals.revenue).toBe(0);
  });

  it('filters to a single retailer', async () => {
    const f = await fixture();

    const response = await authed(f.session).get('/api/v1/reports/sales').query({
      dimension: 'product', ...range, retailerId: f.shopB.id,
    });

    expect(response.body.data.totals.weightKg).toBe(100);
  });

  it('scopes an executive to their own book', async () => {
    const f = await fixture();

    const other = await createSalesExecutive(f.tenant.id, 'Other Exec');
    const otherShop = await createRetailer(f.tenant.id, { salesExecutiveId: other.executive.id });

    await authed(f.session).post('/api/v1/orders')
      .send({ retailerId: otherShop.id, items: [{ productId: f.heavy.id, quantity: 40 }] });

    const adminView = await authed(f.session).get('/api/v1/reports/sales').query({
      dimension: 'retailer', ...range,
    });
    expect(adminView.body.data.totals.weightKg).toBe(355);

    // Without this scoping the reports screen would be a way around the
    // row-level access control applied everywhere else.
    const execView = await authed(await login(f.execUser.email))
      .get('/api/v1/reports/sales').query({ dimension: 'retailer', ...range });

    expect(execView.body.data.totals.weightKg).toBe(155);
  });

  it('rejects an unknown dimension rather than interpolating it', async () => {
    const f = await fixture();

    const response = await authed(f.session).get('/api/v1/reports/sales').query({
      dimension: 'r.id; DROP TABLE orders; --', ...range,
    });

    // The dimension is a key into a fixed map, never SQL. An unknown value is
    // a 422, and the table is still there.
    expect(response.status).toBe(422);
    expect(await prisma.order.count()).toBeGreaterThan(0);
  });

  describe('exports', () => {
    it('produces a real xlsx workbook', async () => {
      const f = await fixture();

      const response = await authed(f.session)
        .get('/api/v1/reports/sales/export.xlsx')
        .query({ dimension: 'retailer', ...range })
        // Without this supertest parses the body as text and mangles the
        // binary, so the magic-byte check below would always fail.
        .buffer(true)
        .parse((res, callback) => {
          const chunks: Buffer[] = [];
          res.on('data', (chunk: Buffer) => chunks.push(chunk));
          res.on('end', () => callback(null, Buffer.concat(chunks)));
        });

      expect(response.status).toBe(200);
      expect(response.headers['content-type']).toContain('spreadsheetml');
      expect(response.headers['content-disposition']).toContain('.xlsx');

      // ZIP magic bytes — an xlsx is a zip archive.
      const body = response.body as Buffer;
      expect(body.length).toBeGreaterThan(1000);
      expect(body.subarray(0, 2).toString()).toBe('PK');
    });

    it('produces CSV with a BOM and a totals row', async () => {
      const f = await fixture();

      const response = await authed(f.session)
        .get('/api/v1/reports/sales/export.csv')
        .query({ dimension: 'retailer', ...range });

      expect(response.status).toBe(200);

      const csv = response.text;

      // The BOM is what makes Excel render ₹ and Indian names correctly.
      expect(csv.charCodeAt(0)).toBe(0xfeff);
      expect(csv).toContain('Shop A');
      expect(csv).toContain('TOTAL');
    });

    it('does not let a formula reach a CSV cell', async () => {
      const f = await fixture();

      await prisma.retailer.update({
        where: { id: f.shopA.id },
        data: { shopName: '=1+1+cmd|calc' },
      });

      const response = await authed(f.session)
        .get('/api/v1/reports/sales/export.csv')
        .query({ dimension: 'retailer', ...range });

      // Prefixed with an apostrophe so Excel treats it as text rather than
      // executing it on the accountant's machine.
      expect(response.text).toContain(`"'=1+1+cmd|calc"`);
      expect(response.text).not.toContain('"=1+1+cmd|calc"');
    });

    it('leaves plain numbers unquoted so SUM() still works', async () => {
      const f = await fixture();

      const response = await authed(f.session)
        .get('/api/v1/reports/sales/export.csv')
        .query({ dimension: 'retailer', ...range });

      // Quoting every number would turn the sheet into text and break the
      // finance team's formulas.
      expect(response.text).toMatch(/,2360,/);
    });
  });
});
