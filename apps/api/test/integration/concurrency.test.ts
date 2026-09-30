import { describe, expect, it } from 'vitest';
import { prisma } from '../../src/db/prisma';
import {
  authed, createProduct, createRetailer, createSalesExecutive, createTenant, createUser, login,
} from '../helpers';

/**
 * Concurrency around the order lifecycle.
 *
 * Every bug pinned here was found by firing real simultaneous requests at the
 * running API, and every one of them returned HTTP 200 while quietly doing the
 * wrong thing. That is the dangerous shape: a failure that reports success
 * leaves no trace until someone counts the shelf.
 */
describe('order concurrency', () => {
  async function fixture(stock = 10_000) {
    const tenant = await createTenant();
    const admin = await createUser({ tenantId: tenant.id, role: 'SUPER_ADMIN' });
    const { executive } = await createSalesExecutive(tenant.id);

    const gst = await prisma.taxRate.create({
      data: { tenantId: tenant.id, name: 'GST 18%', rate: 18 },
    });

    const product = await createProduct(tenant.id, {
      name: 'Bulk Pack', retailerPrice: 100, mrp: 120, weightKg: 1,
      stockQty: stock, taxRateId: gst.id,
    });

    const shop = await createRetailer(tenant.id, {
      salesExecutiveId: executive.id, creditLimit: 100_000_000,
    });

    const session = await login(admin.email);

    /** Place an order and walk it to PACKED, ready to dispatch. */
    const packed = async (quantity: number) => {
      const create = await authed(session).post('/api/v1/orders').send({
        retailerId: shop.id,
        items: [{ productId: product.id, quantity }],
      });

      expect(create.status).toBe(201);
      const id = create.body.data.id as string;

      for (const status of ['APPROVED', 'PACKED']) {
        const moved = await authed(session).post(`/api/v1/orders/${id}/status`).send({ status });
        expect(moved.status).toBe(200);
      }

      return id;
    };

    const stockNow = async () =>
      Number((await prisma.product.findUniqueOrThrow({
        where: { id: product.id }, select: { stockQty: true },
      })).stockQty);

    return { tenant, admin, session, product, shop, packed, stockNow };
  }

  it('does not lose stock when different orders dispatch at the same time', async () => {
    const f = await fixture(10_000);

    const orders = [];
    for (let index = 0; index < 8; index++) orders.push(await f.packed(10));

    const before = await f.stockNow();

    const results = await Promise.all(
      orders.map((id) => authed(f.session).post(`/api/v1/orders/${id}/status`).send({ status: 'DISPATCHED' })),
    );

    const succeeded = results.filter((response) => response.status === 200).length;
    const after = await f.stockNow();

    /*
     * The regression: deductStock used to read stockQty into JavaScript,
     * subtract, and write an absolute value back. Eight simultaneous
     * dispatches all read the same starting figure and the last write won, so
     * 80 units of goods left the building and stock fell by 10.
     */
    expect(succeeded).toBe(8);
    expect(before - after).toBe(80);
  });

  it('lets only one of several simultaneous dispatches of the SAME order through', async () => {
    const f = await fixture(10_000);
    const id = await f.packed(5);

    const before = await f.stockNow();

    const results = await Promise.all(
      Array.from({ length: 4 }, () =>
        authed(f.session).post(`/api/v1/orders/${id}/status`).send({ status: 'DISPATCHED' })),
    );

    const succeeded = results.filter((response) => response.status === 200);

    // Exactly one wins; the rest are rejected by the state machine because the
    // row lock forces them to re-read the status the winner just wrote.
    expect(succeeded).toHaveLength(1);
    expect(await f.stockNow()).toBe(before - 5);
  });

  it('records exactly one history row and one stock movement per dispatch', async () => {
    const f = await fixture(10_000);
    const id = await f.packed(5);

    await Promise.all(
      Array.from({ length: 4 }, () =>
        authed(f.session).post(`/api/v1/orders/${id}/status`).send({ status: 'DISPATCHED' })),
    );

    const [history, movements, invoices] = await Promise.all([
      prisma.orderStatusHistory.count({ where: { orderId: id, toStatus: 'DISPATCHED' } }),
      prisma.stockMovement.count({ where: { orderId: id, type: 'SALE' } }),
      prisma.invoice.count({ where: { orderId: id } }),
    ]);

    // Before the row lock this read 4, 4 and 1 — the audit trail and the stock
    // ledger both claimed four dispatches of an order that shipped once.
    expect(history).toBe(1);
    expect(movements).toBe(1);
    expect(invoices).toBe(1);
  });

  it('refuses to oversell when concurrent dispatches exceed the shelf', async () => {
    const f = await fixture(25);

    const orders = [];
    for (let index = 0; index < 5; index++) orders.push(await f.packed(10));

    const results = await Promise.all(
      orders.map((id) => authed(f.session).post(`/api/v1/orders/${id}/status`).send({ status: 'DISPATCHED' })),
    );

    const succeeded = results.filter((response) => response.status === 200).length;
    const after = await f.stockNow();

    // 25 units can satisfy two orders of 10. Whatever the interleaving, stock
    // must never go negative and the arithmetic must reconcile.
    expect(succeeded).toBe(2);
    expect(after).toBe(5);
    expect(after).toBeGreaterThanOrEqual(0);
  });

  it('returns dispatched stock exactly once when an order is cancelled', async () => {
    const f = await fixture(1_000);
    const id = await f.packed(20);

    await authed(f.session).post(`/api/v1/orders/${id}/status`).send({ status: 'DISPATCHED' });
    const afterDispatch = await f.stockNow();

    const cancels = await Promise.all(
      Array.from({ length: 3 }, () =>
        authed(f.session).post(`/api/v1/orders/${id}/status`).send({ status: 'CANCELLED' })),
    );

    expect(cancels.filter((response) => response.status === 200)).toHaveLength(1);
    expect(await f.stockNow()).toBe(afterDispatch + 20);
    expect(await prisma.stockMovement.count({ where: { orderId: id, type: 'RETURN' } })).toBe(1);
  });

  it('never issues the same order number twice under load', async () => {
    const f = await fixture(100_000);

    const results = await Promise.all(
      Array.from({ length: 15 }, () =>
        authed(f.session).post('/api/v1/orders').send({
          retailerId: f.shop.id,
          items: [{ productId: f.product.id, quantity: 1 }],
        })),
    );

    const numbers = results
      .filter((response) => response.status === 201)
      .map((response) => response.body.data.orderNumber as string);

    expect(numbers).toHaveLength(15);
    expect(new Set(numbers).size).toBe(15);
  });
});
