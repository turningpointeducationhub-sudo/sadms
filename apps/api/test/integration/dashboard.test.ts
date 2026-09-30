import { describe, expect, it } from 'vitest';
import { prisma } from '../../src/db/prisma';
import {
  authed, createProduct, createRetailer, createSalesExecutive, createTenant, createUser, login,
} from '../helpers';

/**
 * Dashboard headline tiles.
 *
 * These four numbers are the first thing anyone sees, so they are the numbers
 * most likely to be believed without checking. Each is asserted exactly against
 * a known book rather than "is a number and >= 0".
 */
describe('dashboard summary', () => {
  /**
   * A deterministic book:
   *   3 sales executives, one of them deactivated  -> 2 active, 3 total
   *   4 products, one deactivated, one soft-deleted -> 2 active, 3 on record
   *   3 orders placed:
   *     A  10 × Heavy (5 KG, ₹118) approved            = 50 KG, ₹1180
   *     B  20 × Heavy             approved + delivered = 100 KG, ₹2360
   *     C   5 × Heavy             left PENDING         (never approved)
   */
  async function fixture() {
    const tenant = await createTenant();
    const admin = await createUser({ tenantId: tenant.id, role: 'SUPER_ADMIN' });

    const first = await createSalesExecutive(tenant.id, 'Rep One');
    await createSalesExecutive(tenant.id, 'Rep Two');
    const retired = await createSalesExecutive(tenant.id, 'Rep Three');

    await prisma.salesExecutive.update({
      where: { id: retired.executive.id },
      data: { isActive: false },
    });

    const gst18 = await prisma.taxRate.create({
      data: { tenantId: tenant.id, name: 'GST 18%', rate: 18 },
    });

    const heavy = await createProduct(tenant.id, {
      name: 'Heavy Item', retailerPrice: 118, mrp: 150, weightKg: 5,
      stockQty: 10_000, taxRateId: gst18.id,
    });
    await createProduct(tenant.id, { name: 'Second', taxRateId: gst18.id });
    const dormant = await createProduct(tenant.id, { name: 'Dormant', taxRateId: gst18.id });
    const removed = await createProduct(tenant.id, { name: 'Removed', taxRateId: gst18.id });

    await prisma.product.update({ where: { id: dormant.id }, data: { isActive: false } });
    await prisma.product.update({ where: { id: removed.id }, data: { deletedAt: new Date() } });

    const shop = await createRetailer(tenant.id, {
      shopName: 'Corner Store', salesExecutiveId: first.executive.id,
    });

    const session = await login(admin.email);

    const place = async (quantity: number) => {
      const response = await authed(session)
        .post('/api/v1/orders')
        .send({ retailerId: shop.id, items: [{ productId: heavy.id, quantity }] });

      expect(response.status).toBe(201);

      return response.body.data.id as string;
    };

    const move = async (orderId: string, status: string) => {
      const response = await authed(session)
        .post(`/api/v1/orders/${orderId}/status`)
        .send({ status });

      expect(response.status).toBe(200);
    };

    const orderA = await place(10);
    const orderB = await place(20);
    await place(5); // stays PENDING

    await move(orderA, 'APPROVED');

    await move(orderB, 'APPROVED');
    await move(orderB, 'PACKED');
    await move(orderB, 'DISPATCHED');
    await move(orderB, 'OUT_FOR_DELIVERY');
    await move(orderB, 'DELIVERED');

    return { tenant, session, first, heavy, shop, orderA, orderB };
  }

  const summary = async (session: string) => {
    const response = await authed(session).get('/api/v1/dashboard/summary');
    expect(response.status).toBe(200);

    return response.body.data;
  };

  it('counts active sales persons separately from total on record', async () => {
    const f = await fixture();
    const data = await summary(f.session);

    expect(data.salesExecutives.active).toBe(2);
    expect(data.salesExecutives.total).toBe(3);
  });

  it('excludes a soft-deleted executive from both counts', async () => {
    const f = await fixture();

    const extra = await createSalesExecutive(f.tenant.id, 'Rep Four');
    await prisma.salesExecutive.update({
      where: { id: extra.executive.id },
      data: { deletedAt: new Date() },
    });

    const data = await summary(f.session);

    // A deleted row is gone, not merely inactive — it must not inflate "total".
    expect(data.salesExecutives.active).toBe(2);
    expect(data.salesExecutives.total).toBe(3);
  });

  it('counts active products and total on record', async () => {
    const f = await fixture();
    const data = await summary(f.session);

    // A soft-deleted product is gone from both figures; a deactivated one is
    // still on the books and stays in "total".
    expect(data.products.active).toBe(2);
    expect(data.products.total).toBe(3);
  });

  it('reports monthly sale as fulfilled revenue, not every order placed', async () => {
    const f = await fixture();
    const data = await summary(f.session);

    // A + B are fulfilled (₹1180 + ₹2360); the PENDING order contributes
    // nothing to the money figure but is still counted as received.
    expect(data.month.sales).toBe(3540);
    expect(data.month.weightKg).toBe(150);
    expect(data.month.ordersBilled).toBe(2);
    expect(data.month.ordersReceived).toBe(3);
  });

  it('counts approved POs by approval event, including ones already delivered', async () => {
    const f = await fixture();
    const data = await summary(f.session);

    /*
     * The regression this pins: counting `status = APPROVED` would report 1,
     * because order B has moved on to DELIVERED. Both orders passed an approval
     * decision this month, so the tile must say 2.
     */
    expect(data.approvedPurchaseOrders.count).toBe(2);
    expect(data.approvedPurchaseOrders.value).toBe(3540);
    expect(data.approvedPurchaseOrders.weightKg).toBe(150);

    // Only order A is still sitting in the warehouse queue.
    expect(data.approvedPurchaseOrders.awaitingPack).toBe(1);
    expect(data.orderStatus.approved).toBe(1);
  });

  it('keeps a cancelled-after-approval PO in the approved count', async () => {
    const f = await fixture();

    await authed(f.session).post(`/api/v1/orders/${f.orderA}/status`).send({ status: 'CANCELLED' });

    const data = await summary(f.session);

    // The approval decision was taken and consumed someone's time; cancelling
    // afterwards does not un-approve it. But it is no longer awaiting pack.
    expect(data.approvedPurchaseOrders.count).toBe(2);
    expect(data.approvedPurchaseOrders.awaitingPack).toBe(0);
    expect(data.orderStatus.cancelled).toBe(1);
  });

  it('excludes a PO approved in a previous month', async () => {
    const f = await fixture();

    const lastMonth = new Date();
    lastMonth.setMonth(lastMonth.getMonth() - 1, 15);

    await prisma.order.update({
      where: { id: f.orderA },
      data: { approvedAt: lastMonth },
    });

    const data = await summary(f.session);

    expect(data.approvedPurchaseOrders.count).toBe(1);
    expect(data.approvedPurchaseOrders.value).toBe(2360);
  });

  it('never counts a PO that was never approved', async () => {
    const f = await fixture();
    const data = await summary(f.session);

    // Three orders exist, one is PENDING — so approved must be 2, not 3.
    expect(data.orderStatus.pending).toBe(1);
    expect(data.approvedPurchaseOrders.count).toBe(2);
  });

  it('reports no month-on-month change when there is no baseline', async () => {
    const f = await fixture();
    const data = await summary(f.session);

    /*
     * The fixture has no previous-month trade, so every delta is null and the
     * UI shows no arrow. Returning a percentage here would mean dividing by
     * zero and rendering the Infinity or the meaningless 4000% jump that makes
     * a reader stop trusting the whole page.
     */
    expect(data.momChange.sales).toBeNull();
    expect(data.momChange.approvedPurchaseOrders).toBeNull();
    expect(data.previousMonth.sales).toBe(0);
  });

  it('compares month-to-date against the same days of last month', async () => {
    const f = await fixture();

    /*
     * Back-date order B to the 1st of last month: ₹2360 then, ₹1180 now.
     *
     * Day 1 specifically, because the comparison window is month-to-date
     * against the same number of days last month — a mid-month date would fall
     * outside it whenever the suite runs early in a month.
     */
    const lastMonth = new Date();
    lastMonth.setMonth(lastMonth.getMonth() - 1, 1);
    lastMonth.setHours(12, 0, 0, 0);

    await prisma.order.update({
      where: { id: f.orderB },
      data: { orderDate: lastMonth, approvedAt: lastMonth },
    });

    const data = await summary(f.session);

    expect(data.previousMonth.sales).toBe(2360);
    expect(data.month.sales).toBe(1180);

    // 1180 against 2360 is a halving. Comparing against a *whole* previous
    // month instead would have shown a crash arrow every month-start.
    expect(data.momChange.sales).toBe(-50);
    expect(data.momChange.approvedPurchaseOrders).toBe(0);
  });

  it('scopes approved POs to a sales executive own book', async () => {
    const f = await fixture();

    const other = await createSalesExecutive(f.tenant.id, 'Outsider');
    const session = await login(other.user.email);

    const data = await summary(session);

    // None of the fixture orders belong to this executive.
    expect(data.approvedPurchaseOrders.count).toBe(0);
    expect(data.month.sales).toBe(0);

    // Headcount is deliberately org-wide, not scoped — the UI hides the tile
    // from executives rather than showing them a misleading scoped number.
    expect(data.salesExecutives.active).toBe(3);
  });

  it('does not leak another tenant figures into any tile', async () => {
    const f = await fixture();

    const otherTenant = await createTenant();
    const otherAdmin = await createUser({ tenantId: otherTenant.id, role: 'SUPER_ADMIN' });
    await createSalesExecutive(otherTenant.id, 'Their Rep');

    const data = await summary(await login(otherAdmin.email));

    expect(data.salesExecutives.active).toBe(1);
    expect(data.products.total).toBe(0);
    expect(data.approvedPurchaseOrders.count).toBe(0);
    expect(data.month.sales).toBe(0);
  });
});
