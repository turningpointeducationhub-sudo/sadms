import { describe, expect, it } from 'vitest';
import { prisma } from '../../src/db/prisma';
import {
  authed, createProduct, createRetailer, createSalesExecutive, createTenant, createUser, login,
} from '../helpers';

/**
 * Who can see and do what, across all three roles.
 *
 * The recurring lesson in this file is that a filtered list is not access
 * control. Every hole found here had a correctly scoped list sitting in front
 * of it — the UI never offered the option, and the API allowed it anyway.
 */
describe('role visibility and ownership', () => {
  async function fixture() {
    const tenant = await createTenant();
    const admin = await createUser({ tenantId: tenant.id, role: 'SUPER_ADMIN' });

    const repA = await createSalesExecutive(tenant.id, 'Rep A');
    const repB = await createSalesExecutive(tenant.id, 'Rep B');

    const gst = await prisma.taxRate.create({
      data: { tenantId: tenant.id, name: 'GST 18%', rate: 18 },
    });

    const product = await createProduct(tenant.id, {
      name: 'Widget', retailerPrice: 100, mrp: 120, weightKg: 1,
      stockQty: 10_000, taxRateId: gst.id,
    });

    const shopA = await createRetailer(tenant.id, {
      shopName: 'Shop A', salesExecutiveId: repA.executive.id, creditLimit: 10_000_000,
    });
    const shopB = await createRetailer(tenant.id, {
      shopName: 'Shop B', salesExecutiveId: repB.executive.id, creditLimit: 10_000_000,
    });

    /*
     * Give shop A a portal login of its own.
     *
     * `allowDirectOrdering` is the master switch for the retailer portal and
     * defaults to false — login itself refuses a retailer without it, so
     * revoking portal access genuinely revokes it rather than hiding a menu.
     */
    const shopAUser = await createUser({ tenantId: tenant.id, role: 'RETAILER', name: 'Shop A Owner' });
    await prisma.retailer.update({
      where: { id: shopA.id },
      data: { userId: shopAUser.id, allowDirectOrdering: true },
    });

    const adminSession = await login(admin.email);

    return {
      tenant, admin, adminSession, repA, repB, product, shopA, shopB, shopAUser,
      sessionA: await login(repA.user.email),
      sessionB: await login(repB.user.email),
      shopSession: await login(shopAUser.email),
    };
  }

  // =====================================================================
  // Territory ownership
  // =====================================================================

  it('stops an executive ordering for a shop that is not theirs', async () => {
    const f = await fixture();

    const response = await authed(f.sessionA).post('/api/v1/orders').send({
      retailerId: f.shopB.id,
      items: [{ productId: f.product.id, quantity: 1 }],
    });

    /*
     * The regression: this returned 201 and stamped salesExecutiveId with the
     * caller, so Rep A could book against Rep B's shop and walk away with the
     * volume, the target credit and the incentive.
     */
    expect(response.status).toBe(403);
    expect(response.body.error.message).toMatch(/not assigned to you/i);

    expect(await prisma.order.count({ where: { retailerId: f.shopB.id } })).toBe(0);
  });

  it('lets an executive order for their own shop', async () => {
    const f = await fixture();

    const response = await authed(f.sessionA).post('/api/v1/orders').send({
      retailerId: f.shopA.id,
      items: [{ productId: f.product.id, quantity: 2 }],
    });

    expect(response.status).toBe(201);
    expect(response.body.data.salesExecutiveId).toBe(f.repA.executive.id);
  });

  it('still lets an admin order for any shop', async () => {
    const f = await fixture();

    const response = await authed(f.adminSession).post('/api/v1/orders').send({
      retailerId: f.shopB.id,
      items: [{ productId: f.product.id, quantity: 1 }],
    });

    expect(response.status).toBe(201);
  });

  it('stops an executive ordering for an unassigned shop', async () => {
    const f = await fixture();

    const orphan = await createRetailer(f.tenant.id, {
      shopName: 'Orphan Shop', creditLimit: 1_000_000,
    });

    const response = await authed(f.sessionA).post('/api/v1/orders').send({
      retailerId: orphan.id,
      items: [{ productId: f.product.id, quantity: 1 }],
    });

    expect(response.status).toBe(403);
  });

  // =====================================================================
  // Order status visibility
  // =====================================================================

  it('shows each role the order status through its own lens', async () => {
    const f = await fixture();

    const created = await authed(f.sessionA).post('/api/v1/orders').send({
      retailerId: f.shopA.id,
      items: [{ productId: f.product.id, quantity: 3 }],
    });
    const orderId = created.body.data.id as string;

    await authed(f.adminSession).post(`/api/v1/orders/${orderId}/status`).send({ status: 'APPROVED' });

    // All three parties can read it, and all three see the same status.
    for (const session of [f.adminSession, f.sessionA, f.shopSession]) {
      const response = await authed(session).get(`/api/v1/orders/${orderId}`);

      expect(response.status).toBe(200);
      expect(response.body.data.status).toBe('APPROVED');
      expect(response.body.data.statusHistory.length).toBeGreaterThanOrEqual(2);
    }

    // The executive who does not own it cannot, and gets 404 rather than 403 —
    // a 403 would confirm the order exists.
    const outsider = await authed(f.sessionB).get(`/api/v1/orders/${orderId}`);
    expect(outsider.status).toBe(404);
  });

  it('shows a retailer only their own orders in the list', async () => {
    const f = await fixture();

    await authed(f.adminSession).post('/api/v1/orders').send({
      retailerId: f.shopA.id, items: [{ productId: f.product.id, quantity: 1 }],
    });
    await authed(f.adminSession).post('/api/v1/orders').send({
      retailerId: f.shopB.id, items: [{ productId: f.product.id, quantity: 1 }],
    });

    const response = await authed(f.shopSession).get('/api/v1/orders').query({ perPage: 100 });

    expect(response.status).toBe(200);
    expect(response.body.data).toHaveLength(1);
    expect(response.body.data[0].retailerId).toBe(f.shopA.id);
  });

  it('refuses a retailer trying to filter the list to another shop', async () => {
    const f = await fixture();

    await authed(f.adminSession).post('/api/v1/orders').send({
      retailerId: f.shopB.id, items: [{ productId: f.product.id, quantity: 1 }],
    });

    const response = await authed(f.shopSession)
      .get('/api/v1/orders')
      .query({ retailerId: f.shopB.id, perPage: 100 });

    // The scope is ANDed with the filter, so asking for someone else's shop
    // returns nothing rather than everything.
    expect(response.status).toBe(200);
    expect(response.body.data).toHaveLength(0);
  });

  // =====================================================================
  // The retailer's own dashboard
  // =====================================================================

  it('gives a retailer a working home page', async () => {
    const f = await fixture();

    const created = await authed(f.adminSession).post('/api/v1/orders').send({
      retailerId: f.shopA.id, items: [{ productId: f.product.id, quantity: 4 }],
    });
    await authed(f.adminSession)
      .post(`/api/v1/orders/${created.body.data.id}/status`)
      .send({ status: 'APPROVED' });

    const response = await authed(f.shopSession).get('/api/v1/dashboard/my-orders');

    /*
     * The regression: retailers were excluded from every dashboard route, so
     * the portal's landing page fired five requests that all 403'd and painted
     * a grid of zeros.
     */
    expect(response.status).toBe(200);
    expect(response.body.data.shop.name).toBe('Shop A');
    expect(response.body.data.orderStatus.approved).toBe(1);
    expect(response.body.data.orderStatus.inFlight).toBe(1);
    expect(response.body.data.recentOrders).toHaveLength(1);
    expect(response.body.data.salesExecutive).toBeUndefined();
  });

  it('counts only the retailer own orders on their home page', async () => {
    const f = await fixture();

    await authed(f.adminSession).post('/api/v1/orders').send({
      retailerId: f.shopB.id, items: [{ productId: f.product.id, quantity: 50 }],
    });

    const response = await authed(f.shopSession).get('/api/v1/dashboard/my-orders');

    expect(response.body.data.orderStatus.inFlight).toBe(0);
    expect(response.body.data.lifetime.orders).toBe(0);
    expect(response.body.data.recentOrders).toHaveLength(0);
  });

  it('keeps staff out of the retailer home page', async () => {
    const f = await fixture();

    for (const session of [f.adminSession, f.sessionA]) {
      expect((await authed(session).get('/api/v1/dashboard/my-orders')).status).toBe(403);
    }
  });

  it('keeps a retailer out of the staff dashboards', async () => {
    const f = await fixture();

    for (const path of ['summary', 'sales-trend', 'top-performers', 'target-progress']) {
      expect((await authed(f.shopSession).get(`/api/v1/dashboard/${path}`)).status).toBe(403);
    }

    expect((await authed(f.shopSession).get('/api/v1/incentives/calculate')).status).toBe(403);
  });

  // =====================================================================
  // Reports
  // =====================================================================

  it('scopes a retailer sales report to their own shop', async () => {
    const f = await fixture();

    for (const shop of [f.shopA, f.shopB]) {
      const created = await authed(f.adminSession).post('/api/v1/orders').send({
        retailerId: shop.id, items: [{ productId: f.product.id, quantity: 10 }],
      });

      for (const status of ['APPROVED', 'PACKED', 'DISPATCHED', 'OUT_FOR_DELIVERY', 'DELIVERED']) {
        await authed(f.adminSession)
          .post(`/api/v1/orders/${created.body.data.id}/status`)
          .send({ status });
      }
    }

    const response = await authed(f.shopSession).get('/api/v1/reports/sales').query({
      dimension: 'retailer', from: '2000-01-01', to: '2099-12-31',
    });

    expect(response.status).toBe(200);
    expect(response.body.data.rows).toHaveLength(1);
    expect(response.body.data.rows[0].name).toBe('Shop A');
  });

  it('scopes the sales trend to the caller, whatever their role', async () => {
    const f = await fixture();

    await authed(f.adminSession).post('/api/v1/orders').send({
      retailerId: f.shopB.id, items: [{ productId: f.product.id, quantity: 30 }],
    });

    // Rep A owns no orders, so their trend must be flat even though the tenant
    // has revenue in it.
    const response = await authed(f.sessionA).get('/api/v1/dashboard/sales-trend').query({ days: 30 });

    expect(response.status).toBe(200);
    expect((response.body.data as Array<{ revenue: number }>).every((point) => point.revenue === 0)).toBe(true);
  });
});
