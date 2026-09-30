import { describe, expect, it } from 'vitest';
import { prisma } from '../../src/db/prisma';
import {
  authed, createProduct, createRetailer, createSalesExecutive, createTenant, createUser, login,
} from '../helpers';

/**
 * Order lifecycle.
 *
 * The riskiest code in the system: it computes tax, moves stock, raises
 * invoices and updates targets. Every one of those is a side effect that must
 * happen exactly once, and only on the correct transition.
 */
describe('orders', () => {
  async function fixture() {
    const tenant = await createTenant();
    const admin = await createUser({ tenantId: tenant.id, role: 'SUPER_ADMIN' });
    const { user: execUser, executive } = await createSalesExecutive(tenant.id);

    const retailer = await createRetailer(tenant.id, { salesExecutiveId: executive.id });

    // 118 inclusive of 18% GST => taxable 100 exactly, which makes the
    // assertions below readable rather than a wall of decimals.
    const product = await createProduct(tenant.id, {
      name: 'Test Item', mrp: 150, retailerPrice: 118, distributorPrice: 110,
      purchasePrice: 100, weightKg: 2, stockQty: 500,
    });

    await prisma.taxRate.update({ where: { id: product.taxRateId }, data: { rate: 18 } });

    return {
      tenant, admin, executive, execUser, retailer, product,
      session: await login(admin.email),
      execSession: await login(execUser.email),
    };
  }

  function orderPayload(productId: string, quantity = 10) {
    return { items: [{ productId, quantity }] };
  }

  describe('creation and tax', () => {
    it('computes GST correctly on a tax-inclusive price', async () => {
      const f = await fixture();

      const response = await authed(f.session)
        .post('/api/v1/orders')
        .send({ retailerId: f.retailer.id, ...orderPayload(f.product.id, 10) });

      expect(response.status).toBe(201);

      const order = response.body.data;

      // 10 x 118 = 1180 gross. Inclusive of 18% => taxable 1000, tax 180.
      expect(order.subtotal).toBe(1180);
      expect(order.taxableAmount).toBe(1000);
      expect(order.cgstAmount + order.sgstAmount).toBe(180);
      expect(order.igstAmount).toBe(0);
      expect(order.totalAmount).toBe(1180);
    });

    it('splits intra-state supply into CGST and SGST, not IGST', async () => {
      const f = await fixture();

      const response = await authed(f.session)
        .post('/api/v1/orders')
        .send({ retailerId: f.retailer.id, ...orderPayload(f.product.id) });

      expect(response.body.data.cgstAmount).toBe(90);
      expect(response.body.data.sgstAmount).toBe(90);
      expect(response.body.data.igstAmount).toBe(0);
    });

    it('charges IGST when the delivery state differs from the supplier state', async () => {
      const f = await fixture();

      // Tenant is in 27; move the shop to 24 and it becomes inter-state.
      await prisma.retailerAddress.updateMany({
        where: { retailerId: f.retailer.id },
        data: { stateCode: '24' },
      });

      const response = await authed(f.session)
        .post('/api/v1/orders')
        .send({ retailerId: f.retailer.id, ...orderPayload(f.product.id) });

      expect(response.body.data.igstAmount).toBe(180);
      expect(response.body.data.cgstAmount).toBe(0);
      expect(response.body.data.sgstAmount).toBe(0);
    });

    it('snapshots the price and name onto the line', async () => {
      const f = await fixture();

      const created = await authed(f.session)
        .post('/api/v1/orders')
        .send({ retailerId: f.retailer.id, ...orderPayload(f.product.id) });

      // The product is then repriced and renamed …
      await prisma.product.update({
        where: { id: f.product.id },
        data: { retailerPrice: 999, name: 'Renamed Later' },
      });

      const fetched = await authed(f.session).get(`/api/v1/orders/${created.body.data.id}`);
      const line = fetched.body.data.items[0];

      // … and the historical order is completely unaffected. Without the
      // snapshot, editing a price would silently rewrite every past invoice.
      expect(line.unitPrice).toBe(118);
      expect(line.productName).toBe('Test Item');
      expect(fetched.body.data.totalAmount).toBe(1180);
    });

    it('accumulates weight and volume for the KG target engine', async () => {
      const f = await fixture();

      const response = await authed(f.session)
        .post('/api/v1/orders')
        .send({ retailerId: f.retailer.id, ...orderPayload(f.product.id, 25) });

      // 25 units x 2 KG each.
      expect(response.body.data.totalWeightKg).toBe(50);
      expect(response.body.data.totalQuantity).toBe(25);
    });

    it('issues sequential, gap-free order numbers', async () => {
      const f = await fixture();

      const numbers: string[] = [];
      for (let index = 0; index < 3; index++) {
        const response = await authed(f.session)
          .post('/api/v1/orders')
          .send({ retailerId: f.retailer.id, ...orderPayload(f.product.id, 1) });

        numbers.push(response.body.data.orderNumber);
      }

      // Indian tax documents must be sequential and unbroken.
      const suffixes = numbers.map((number) => Number(number.split('/').pop()));
      expect(suffixes).toEqual([1, 2, 3]);
      expect(new Set(numbers).size).toBe(3);
    });

    it('rejects an order with no items', async () => {
      const f = await fixture();

      const response = await authed(f.session)
        .post('/api/v1/orders')
        .send({ retailerId: f.retailer.id, items: [] });

      expect(response.status).toBe(422);
    });

    it('rejects the same product on two lines', async () => {
      const f = await fixture();

      // Two lines would each pass the stock check individually and fail it in
      // aggregate, so they are refused up front.
      const response = await authed(f.session).post('/api/v1/orders').send({
        retailerId: f.retailer.id,
        items: [
          { productId: f.product.id, quantity: 5 },
          { productId: f.product.id, quantity: 5 },
        ],
      });

      expect(response.status).toBe(422);
      expect(response.body.error.details.items[0]).toMatch(/more than once/i);
    });

    it('refuses to order more than the available stock', async () => {
      const f = await fixture();

      const response = await authed(f.session)
        .post('/api/v1/orders')
        .send({ retailerId: f.retailer.id, ...orderPayload(f.product.id, 10_000) });

      expect(response.status).toBe(409);
      expect(response.body.error.message).toMatch(/left in stock/i);
    });

    it('enforces the retailer credit limit', async () => {
      const f = await fixture();

      await prisma.retailer.update({
        where: { id: f.retailer.id },
        data: { creditLimit: 500, outstandingAmount: 0 },
      });

      const response = await authed(f.session)
        .post('/api/v1/orders')
        .send({ retailerId: f.retailer.id, ...orderPayload(f.product.id, 10) });

      expect(response.status).toBe(422);
      expect(response.body.error.message).toMatch(/credit limit/i);
    });

    it('treats a zero credit limit as "no limit set"', async () => {
      const f = await fixture();

      await prisma.retailer.update({
        where: { id: f.retailer.id },
        data: { creditLimit: 0, outstandingAmount: 999_999 },
      });

      const response = await authed(f.session)
        .post('/api/v1/orders')
        .send({ retailerId: f.retailer.id, ...orderPayload(f.product.id, 1) });

      expect(response.status).toBe(201);
    });

    it('refuses to order for an inactive retailer', async () => {
      const f = await fixture();
      await prisma.retailer.update({ where: { id: f.retailer.id }, data: { isActive: false } });

      const response = await authed(f.session)
        .post('/api/v1/orders')
        .send({ retailerId: f.retailer.id, ...orderPayload(f.product.id) });

      expect(response.status).toBe(422);
    });
  });

  describe('status workflow', () => {
    async function placeOrder(f: Awaited<ReturnType<typeof fixture>>, quantity = 10) {
      const response = await authed(f.session)
        .post('/api/v1/orders')
        .send({ retailerId: f.retailer.id, ...orderPayload(f.product.id, quantity) });

      return response.body.data.id as string;
    }

    it('walks the full pipeline', async () => {
      const f = await fixture();
      const orderId = await placeOrder(f);

      for (const status of ['APPROVED', 'PACKED', 'DISPATCHED', 'OUT_FOR_DELIVERY', 'DELIVERED']) {
        const response = await authed(f.session)
          .post(`/api/v1/orders/${orderId}/status`)
          .send({ status });

        expect(response.status).toBe(200);
        expect(response.body.data.status).toBe(status);
      }
    });

    it('rejects a skipped transition', async () => {
      const f = await fixture();
      const orderId = await placeOrder(f);

      // Jumping straight to delivered would skip stock deduction AND the
      // invoice, so the state machine is enforced server-side.
      const response = await authed(f.session)
        .post(`/api/v1/orders/${orderId}/status`)
        .send({ status: 'DELIVERED' });

      expect(response.status).toBe(422);
      expect(response.body.error.message).toMatch(/cannot move from pending to delivered/i);
    });

    it('rejects any transition out of a terminal state', async () => {
      const f = await fixture();
      const orderId = await placeOrder(f);

      await authed(f.session).post(`/api/v1/orders/${orderId}/status`).send({ status: 'CANCELLED' });

      const response = await authed(f.session)
        .post(`/api/v1/orders/${orderId}/status`)
        .send({ status: 'APPROVED' });

      expect(response.status).toBe(422);
    });

    it('deducts stock on dispatch, not on approval', async () => {
      const f = await fixture();
      const orderId = await placeOrder(f, 10);

      await authed(f.session).post(`/api/v1/orders/${orderId}/status`).send({ status: 'APPROVED' });

      // Approved but not shipped: nothing has physically moved.
      let product = await prisma.product.findUniqueOrThrow({ where: { id: f.product.id } });
      expect(Number(product.stockQty)).toBe(500);

      await authed(f.session).post(`/api/v1/orders/${orderId}/status`).send({ status: 'PACKED' });
      await authed(f.session).post(`/api/v1/orders/${orderId}/status`).send({ status: 'DISPATCHED' });

      product = await prisma.product.findUniqueOrThrow({ where: { id: f.product.id } });
      expect(Number(product.stockQty)).toBe(490);

      const movement = await prisma.stockMovement.findFirst({
        where: { orderId, type: 'SALE' },
      });
      expect(Number(movement?.quantity)).toBe(-10);
      expect(Number(movement?.balanceAfter)).toBe(490);
    });

    it('returns stock when a dispatched order is cancelled', async () => {
      const f = await fixture();
      const orderId = await placeOrder(f, 10);

      for (const status of ['APPROVED', 'PACKED', 'DISPATCHED']) {
        await authed(f.session).post(`/api/v1/orders/${orderId}/status`).send({ status });
      }

      await authed(f.session).post(`/api/v1/orders/${orderId}/status`).send({ status: 'CANCELLED' });

      const product = await prisma.product.findUniqueOrThrow({ where: { id: f.product.id } });
      expect(Number(product.stockQty)).toBe(500);
    });

    it('does NOT credit stock when cancelling before dispatch', async () => {
      const f = await fixture();
      const orderId = await placeOrder(f, 10);

      await authed(f.session).post(`/api/v1/orders/${orderId}/status`).send({ status: 'CANCELLED' });

      // Crediting here would invent stock that never left.
      const product = await prisma.product.findUniqueOrThrow({ where: { id: f.product.id } });
      expect(Number(product.stockQty)).toBe(500);

      const movements = await prisma.stockMovement.count({ where: { orderId } });
      expect(movements).toBe(0);
    });

    it('raises exactly one invoice, on dispatch', async () => {
      const f = await fixture();
      const orderId = await placeOrder(f);

      await authed(f.session).post(`/api/v1/orders/${orderId}/status`).send({ status: 'APPROVED' });
      expect(await prisma.invoice.count({ where: { orderId } })).toBe(0);

      await authed(f.session).post(`/api/v1/orders/${orderId}/status`).send({ status: 'PACKED' });
      await authed(f.session).post(`/api/v1/orders/${orderId}/status`).send({ status: 'DISPATCHED' });
      await authed(f.session).post(`/api/v1/orders/${orderId}/status`).send({ status: 'OUT_FOR_DELIVERY' });
      await authed(f.session).post(`/api/v1/orders/${orderId}/status`).send({ status: 'DELIVERED' });

      // Moving further must not mint a second tax document for one supply.
      expect(await prisma.invoice.count({ where: { orderId } })).toBe(1);

      const invoice = await prisma.invoice.findUniqueOrThrow({ where: { orderId } });
      expect(invoice.invoiceNumber).toMatch(/^INV\/\d{4}-\d{2}\/\d{5}$/);
      expect(Number(invoice.totalAmount)).toBe(1180);
    });

    it('records every transition on the timeline', async () => {
      const f = await fixture();
      const orderId = await placeOrder(f);

      await authed(f.session).post(`/api/v1/orders/${orderId}/status`)
        .send({ status: 'APPROVED', remarks: 'Stock confirmed' });

      const history = await prisma.orderStatusHistory.findMany({
        where: { orderId }, orderBy: { createdAt: 'asc' },
      });

      expect(history.map((entry) => entry.toStatus)).toEqual(['PENDING', 'APPROVED']);
      expect(history[1]!.fromStatus).toBe('PENDING');
      expect(history[1]!.remarks).toBe('Stock confirmed');
    });

    it('credits the KG target when the order is delivered', async () => {
      const f = await fixture();

      const today = new Date();
      const target = await prisma.target.create({
        data: {
          tenantId: f.tenant.id,
          salesExecutiveId: f.executive.id,
          period: 'MONTHLY',
          metric: 'WEIGHT_KG',
          periodStart: new Date(today.getFullYear(), today.getMonth(), 1),
          periodEnd: new Date(today.getFullYear(), today.getMonth() + 1, 0),
          targetValue: 13000,
          achievedValue: 0,
          incentiveAmount: 15000,
        },
      });

      const orderId = await placeOrder(f, 25); // 25 x 2 KG = 50 KG

      for (const status of ['APPROVED', 'PACKED', 'DISPATCHED', 'OUT_FOR_DELIVERY']) {
        await authed(f.session).post(`/api/v1/orders/${orderId}/status`).send({ status });
      }

      // Not yet delivered: achievement must not move on dispatch alone.
      let after = await prisma.target.findUniqueOrThrow({ where: { id: target.id } });
      expect(Number(after.achievedValue)).toBe(0);

      await authed(f.session).post(`/api/v1/orders/${orderId}/status`).send({ status: 'DELIVERED' });

      after = await prisma.target.findUniqueOrThrow({ where: { id: target.id } });
      expect(Number(after.achievedValue)).toBe(50);
    });
  });

  describe('permissions and scoping', () => {
    it('lets an executive see only their own orders', async () => {
      const f = await fixture();
      const other = await createSalesExecutive(f.tenant.id, 'Other Exec');
      const otherShop = await createRetailer(f.tenant.id, { salesExecutiveId: other.executive.id });

      await authed(f.session).post('/api/v1/orders')
        .send({ retailerId: f.retailer.id, ...orderPayload(f.product.id, 1) });
      await authed(f.session).post('/api/v1/orders')
        .send({ retailerId: otherShop.id, ...orderPayload(f.product.id, 1) });

      const response = await authed(f.execSession).get('/api/v1/orders?perPage=100');

      expect(response.body.meta.total).toBe(1);
    });

    it('stops an executive from dispatching', async () => {
      const f = await fixture();

      const created = await authed(f.session)
        .post('/api/v1/orders')
        .send({ retailerId: f.retailer.id, ...orderPayload(f.product.id) });

      // Fulfilment is a warehouse action; only the admin performs it.
      const response = await authed(f.execSession)
        .post(`/api/v1/orders/${created.body.data.id}/status`)
        .send({ status: 'APPROVED' });

      expect(response.status).toBe(403);
    });

    it("returns 404 for another executive's order", async () => {
      const f = await fixture();
      const other = await createSalesExecutive(f.tenant.id, 'Other Exec');
      const otherShop = await createRetailer(f.tenant.id, { salesExecutiveId: other.executive.id });

      const created = await authed(f.session)
        .post('/api/v1/orders')
        .send({ retailerId: otherShop.id, ...orderPayload(f.product.id, 1) });

      const response = await authed(f.execSession).get(`/api/v1/orders/${created.body.data.id}`);

      expect(response.status).toBe(404);
    });
  });
});
