import { describe, expect, it } from 'vitest';
import { prisma } from '../../src/db/prisma';
import {
  authed, createProduct, createRetailer, createSalesExecutive, createTenant, createUser, login,
} from '../helpers';

/**
 * Default sort direction.
 *
 * `listQuerySchema` used to declare `order: z.enum([...]).default('asc')`, so
 * `query.order` was never undefined and every `defaultOrder` in the codebase
 * was unreachable. The visible symptom was the orders screen opening on the
 * oldest order in the book; the invisible one was two modules quietly
 * declaring a preference that had no effect.
 */
describe('list ordering', () => {
  async function fixture() {
    const tenant = await createTenant();
    const admin = await createUser({ tenantId: tenant.id, role: 'SUPER_ADMIN' });
    const { executive } = await createSalesExecutive(tenant.id);

    const gst = await prisma.taxRate.create({
      data: { tenantId: tenant.id, name: 'GST 18%', rate: 18 },
    });

    const product = await createProduct(tenant.id, {
      name: 'Widget', retailerPrice: 100, mrp: 120, weightKg: 1,
      stockQty: 100_000, taxRateId: gst.id,
    });

    const shop = await createRetailer(tenant.id, {
      salesExecutiveId: executive.id, creditLimit: 10_000_000,
    });

    const session = await login(admin.email);

    // Five orders, back-dated a day apart so "newest" is unambiguous.
    const numbers: string[] = [];
    for (let index = 0; index < 5; index++) {
      const response = await authed(session).post('/api/v1/orders').send({
        retailerId: shop.id,
        items: [{ productId: product.id, quantity: 1 }],
      });

      expect(response.status).toBe(201);

      const orderDate = new Date();
      orderDate.setDate(orderDate.getDate() - index);

      await prisma.order.update({
        where: { id: response.body.data.id },
        data: { orderDate },
      });

      numbers.push(response.body.data.orderNumber);
    }

    return { tenant, admin, session, shop, product, numbers };
  }

  it('returns the newest order first by default', async () => {
    const f = await fixture();

    const response = await authed(f.session).get('/api/v1/orders').query({ perPage: 10 });

    expect(response.status).toBe(200);

    const dates = (response.body.data as Array<{ orderDate: string }>).map((row) =>
      new Date(row.orderDate).getTime());

    expect(dates).toEqual([...dates].sort((a, b) => b - a));

    // The first order created was back-dated furthest, so it must come last.
    const returned = (response.body.data as Array<{ orderNumber: string }>).map((r) => r.orderNumber);
    expect(returned[0]).toBe(f.numbers[0]);
    expect(returned[returned.length - 1]).toBe(f.numbers[4]);
  });

  it('still honours an explicit ascending request', async () => {
    const f = await fixture();

    const response = await authed(f.session)
      .get('/api/v1/orders')
      .query({ perPage: 10, sort: 'orderDate', order: 'asc' });

    const dates = (response.body.data as Array<{ orderDate: string }>).map((row) =>
      new Date(row.orderDate).getTime());

    expect(dates).toEqual([...dates].sort((a, b) => a - b));
  });

  it('puts the newest order first in the admin pending queue', async () => {
    const f = await fixture();

    const response = await authed(f.session).get('/api/v1/orders/queue/pending');

    expect(response.status).toBe(200);

    const dates = (response.body.data as Array<{ orderDate: string }>).map((row) =>
      new Date(row.orderDate).getTime());

    expect(dates).toEqual([...dates].sort((a, b) => b - a));
  });

  it('shows a retailer their newest order first on their home page', async () => {
    const f = await fixture();

    const shopUser = await createUser({ tenantId: f.tenant.id, role: 'RETAILER' });
    await prisma.retailer.update({
      where: { id: f.shop.id },
      data: { userId: shopUser.id, allowDirectOrdering: true },
    });

    const response = await authed(await login(shopUser.email)).get('/api/v1/dashboard/my-orders');

    expect(response.status).toBe(200);

    const dates = (response.body.data.recentOrders as Array<{ orderDate: string }>).map((row) =>
      new Date(row.orderDate).getTime());

    expect(dates).toEqual([...dates].sort((a, b) => b - a));
    expect(response.body.data.recentOrders[0].orderNumber).toBe(f.numbers[0]);
  });

  it('leaves alphabetical master lists ascending', async () => {
    const f = await fixture();

    for (const name of ['Zebra Co', 'Alpha Co', 'Mango Co']) {
      await authed(f.session).post('/api/v1/masters/brands').send({ code: name.slice(0, 4).toUpperCase(), name });
    }

    const response = await authed(f.session)
      .get('/api/v1/masters/brands')
      .query({ perPage: 50, sort: 'name' });

    const names = (response.body.data as Array<{ name: string }>).map((row) => row.name);

    // A dated list wants newest first; a name list still wants A to Z.
    expect(names).toEqual([...names].sort((a, b) => a.localeCompare(b)));
  });

  it('honours a module declared descending default', async () => {
    const f = await fixture();

    for (const [name, priority] of [['Low', 10], ['High', 90], ['Mid', 50]] as const) {
      await authed(f.session).post('/api/v1/incentives/rules').send({
        name, basis: 'THRESHOLD', period: 'MONTHLY',
        minQuantity: 100, incentiveAmount: 500, priority,
      });
    }

    const response = await authed(f.session).get('/api/v1/incentives/rules').query({ perPage: 50 });

    const priorities = (response.body.data as Array<{ priority: number }>).map((row) => row.priority);

    // `defaultOrder: 'desc'` on this module was dead code until the schema
    // stopped forcing a value.
    expect(priorities).toEqual([...priorities].sort((a, b) => b - a));
  });
});
