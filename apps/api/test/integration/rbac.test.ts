import { describe, expect, it } from 'vitest';
import { prisma } from '../../src/db/prisma';
import {
  authed, createRetailer, createSalesExecutive, createTenant, createUser, login, seedTenant,
} from '../helpers';

/**
 * Role-based and row-level access control.
 *
 * Two separate properties, both tested here:
 *   ROLE   — can this role reach this endpoint at all?
 *   ROW    — within an endpoint they can reach, which records are theirs?
 *
 * The second is the one that gets missed. Filtering a list is not enough if
 * changing the id in the URL still returns someone else's record.
 */
describe('role-based access control', () => {
  async function fixture() {
    const seed = await seedTenant('Acme');

    const retailerUser = await createUser({
      tenantId: seed.tenant.id,
      role: 'RETAILER',
      name: 'Shop Login',
    });

    await prisma.retailer.update({
      where: { id: seed.retailer.id },
      data: { userId: retailerUser.id, allowDirectOrdering: true },
    });

    return {
      ...seed,
      retailerUser,
      admin: await login(seed.adminUser.email),
      executive: await login(seed.executiveUser.email),
      retailer: await login(retailerUser.email),
      retailerRecord: seed.retailer,
    };
  }

  describe('endpoint permissions', () => {
    it('lets only an admin list sales executives', async () => {
      const f = await fixture();

      expect((await authed(f.admin).get('/api/v1/sales-executives')).status).toBe(200);
      expect((await authed(f.executive).get('/api/v1/sales-executives')).status).toBe(403);
      expect((await authed(f.retailer).get('/api/v1/sales-executives')).status).toBe(403);
    });

    it('keeps retailers out of the retailer master', async () => {
      const f = await fixture();

      // A shop must not be able to enumerate every other shop the
      // distributor supplies — that is the customer list.
      expect((await authed(f.retailer).get('/api/v1/retailers')).status).toBe(403);
      expect((await authed(f.executive).get('/api/v1/retailers')).status).toBe(200);
    });

    it('lets staff read masters but only an admin write them', async () => {
      const f = await fixture();

      expect((await authed(f.executive).get('/api/v1/masters/categories')).status).toBe(200);

      const write = await authed(f.executive)
        .post('/api/v1/masters/categories')
        .send({ code: 'NEW', name: 'Sneaky Category' });

      expect(write.status).toBe(403);
    });

    it('lets a retailer browse the catalogue but not change it', async () => {
      const f = await fixture();

      expect((await authed(f.retailer).get('/api/v1/products')).status).toBe(200);

      const write = await authed(f.retailer).post('/api/v1/products').send({ name: 'Nope' });
      expect(write.status).toBe(403);
    });

    it('lets only an admin delete a product', async () => {
      const f = await fixture();

      expect((await authed(f.executive).delete(`/api/v1/products/${f.product.id}`)).status).toBe(403);
      expect((await authed(f.admin).delete(`/api/v1/products/${f.product.id}`)).status).toBe(204);
    });

    it('restricts the audit-heavy admin endpoints', async () => {
      const f = await fixture();

      const create = await authed(f.executive).post('/api/v1/sales-executives').send({
        name: 'Self Promotion', email: 'sneaky@test.local', phone: '9820000009',
        employeeCode: 'EMPX', password: 'StrongPass@2026',
      });

      expect(create.status).toBe(403);
    });
  });

  describe('row-level scoping for a sales executive', () => {
    it('lists only their own retailers', async () => {
      const seed = await seedTenant('Acme');
      const other = await createSalesExecutive(seed.tenant.id, 'Other Exec');

      await createRetailer(seed.tenant.id, { shopName: 'Mine A', salesExecutiveId: seed.executive.id });
      await createRetailer(seed.tenant.id, { shopName: 'Theirs', salesExecutiveId: other.executive.id });

      const session = await login(seed.executiveUser.email);
      const response = await authed(session).get('/api/v1/retailers?perPage=100');

      const names = response.body.data.map((row: { shopName: string }) => row.shopName);

      expect(names).toContain('Mine A');
      expect(names).toContain('Acme Shop'); // seeded to this executive
      expect(names).not.toContain('Theirs');
    });

    it("returns 404 — not 403 — for another executive's retailer", async () => {
      const seed = await seedTenant('Acme');
      const other = await createSalesExecutive(seed.tenant.id, 'Other Exec');
      const theirShop = await createRetailer(seed.tenant.id, {
        shopName: 'Not Yours',
        salesExecutiveId: other.executive.id,
      });

      const session = await login(seed.executiveUser.email);
      const response = await authed(session).get(`/api/v1/retailers/${theirShop.id}`);

      // 403 would confirm the record exists. 404 reveals nothing.
      expect(response.status).toBe(404);
    });

    it("cannot modify another executive's retailer", async () => {
      const seed = await seedTenant('Acme');
      const other = await createSalesExecutive(seed.tenant.id, 'Other Exec');
      const theirShop = await createRetailer(seed.tenant.id, {
        shopName: 'Not Yours',
        salesExecutiveId: other.executive.id,
      });

      const session = await login(seed.executiveUser.email);
      const response = await authed(session)
        .patch(`/api/v1/retailers/${theirShop.id}`)
        .send({ shopName: 'Stolen' });

      expect(response.status).toBe(404);

      const after = await prisma.retailer.findUnique({ where: { id: theirShop.id } });
      expect(after?.shopName).toBe('Not Yours');
    });

    it('is forced to own any retailer it creates', async () => {
      const seed = await seedTenant('Acme');
      const other = await createSalesExecutive(seed.tenant.id, 'Other Exec');
      const session = await login(seed.executiveUser.email);

      // Attempts to assign the new shop to a colleague …
      const response = await authed(session).post('/api/v1/retailers').send({
        code: 'RTL-NEW',
        shopName: 'New Shop',
        phone: '9820000123',
        salesExecutiveId: other.executive.id,
        address: { addressLine1: '1 Road', city: 'Pune', stateCode: '27', pincode: '411001' },
      });

      expect(response.status).toBe(201);

      // … but the server overrides it with the caller's own id.
      expect(response.body.data.salesExecutiveId).toBe(seed.executive.id);
    });

    it('cannot reassign a shop or change its credit terms', async () => {
      const seed = await seedTenant('Acme');
      const other = await createSalesExecutive(seed.tenant.id, 'Other Exec');
      const session = await login(seed.executiveUser.email);

      const response = await authed(session)
        .patch(`/api/v1/retailers/${seed.retailer.id}`)
        .send({
          shopName: 'Renamed By Exec',
          salesExecutiveId: other.executive.id,
          creditLimit: 9_999_999,
        });

      expect(response.status).toBe(200);

      const after = await prisma.retailer.findUnique({ where: { id: seed.retailer.id } });

      // The permitted field changed …
      expect(after?.shopName).toBe('Renamed By Exec');
      // … and the management-only fields were silently dropped.
      expect(after?.salesExecutiveId).toBe(seed.executive.id);
      expect(Number(after?.creditLimit)).toBe(0);
    });

    it('sees dashboard figures for its own book only', async () => {
      const seed = await seedTenant('Acme');
      const other = await createSalesExecutive(seed.tenant.id, 'Other Exec');

      await createRetailer(seed.tenant.id, { salesExecutiveId: other.executive.id });
      await createRetailer(seed.tenant.id, { salesExecutiveId: other.executive.id });

      const session = await login(seed.executiveUser.email);
      const response = await authed(session).get('/api/v1/dashboard/summary');

      // Their one seeded shop, not all three in the tenant.
      expect(response.body.data.retailers).toBe(1);
    });

    it('can only read its own executive profile', async () => {
      const seed = await seedTenant('Acme');
      const other = await createSalesExecutive(seed.tenant.id, 'Other Exec');
      const session = await login(seed.executiveUser.email);

      expect((await authed(session).get(`/api/v1/sales-executives/${seed.executive.id}`)).status).toBe(200);
      expect((await authed(session).get(`/api/v1/sales-executives/${other.executive.id}`)).status).toBe(404);
    });
  });

  describe('sort-column allow-list', () => {
    it('ignores an unlisted sort column instead of ordering by it', async () => {
      const seed = await seedTenant('Acme');
      const session = await login(seed.adminUser.email);

      // Ordering by a secret leaks it a bit at a time, so an unknown column
      // must fall back to the default rather than reach Prisma.
      const response = await authed(session).get('/api/v1/products?sort=passwordHash');

      expect(response.status).toBe(200);
    });
  });

  describe('pagination limits', () => {
    it('rejects an oversized perPage', async () => {
      const seed = await seedTenant('Acme');
      const session = await login(seed.adminUser.email);

      // Without a ceiling this is a one-request denial of service.
      const response = await authed(session).get('/api/v1/products?perPage=1000000');

      expect(response.status).toBe(422);
    });
  });

  describe('mass assignment', () => {
    it('drops undeclared fields from the payload', async () => {
      const tenant = await createTenant();
      const admin = await createUser({ tenantId: tenant.id, role: 'SUPER_ADMIN' });
      const session = await login(admin.email);

      const response = await authed(session).post('/api/v1/masters/brands').send({
        code: 'MA1',
        name: 'Mass Assign',
        // Not in the schema: must never reach the database.
        tenantId: '00000000-0000-0000-0000-000000000000',
        id: '11111111-1111-1111-1111-111111111111',
        createdAt: '2000-01-01T00:00:00.000Z',
      });

      expect(response.status).toBe(201);
      expect(response.body.data.tenantId).toBe(tenant.id);
      expect(response.body.data.id).not.toBe('11111111-1111-1111-1111-111111111111');
      expect(new Date(response.body.data.createdAt).getFullYear()).toBeGreaterThan(2020);
    });
  });

  describe('retailer creation (auto-code + address validation)', () => {
    it('auto-generates a code when none is supplied — no 500', async () => {
      const seed = await seedTenant('AutoCode');
      const session = await login(seed.adminUser.email);

      // No `code` field: this is the normal UI flow that previously crashed with
      // "prisma.retailer.max is not a function" (500).
      const response = await authed(session).post('/api/v1/retailers').send({
        shopName: 'Code-less Shop',
        phone: '9820000155',
        address: { addressLine1: '2 Test Road', city: 'Pune', stateCode: '27', pincode: '411001' },
      });

      expect(response.status).toBe(201);
      expect(response.body.data.code).toMatch(/^RET\d{4}$/);
      expect(response.body.data.tenantId).toBe(seed.tenant.id);
    });

    it('assigns a retailer created by a SALES_EXECUTIVE to that executive and auto-codes it', async () => {
      const seed = await seedTenant('ExecCreate');
      const session = await login(seed.executiveUser.email);

      const response = await authed(session).post('/api/v1/retailers').send({
        shopName: 'Exec Shop',
        phone: '9820000166',
        // An executive cannot pick an owner; the server must force their own id.
        address: { addressLine1: '3 Test Road', city: 'Pune', stateCode: '27', pincode: '411001' },
      });

      expect(response.status).toBe(201);
      expect(response.body.data.code).toMatch(/^RET\d{4}$/);
      expect(response.body.data.salesExecutiveId).toBe(seed.executive.id);
      expect(response.body.data.tenantId).toBe(seed.tenant.id);
    });

    it('rejects creation without a state code', async () => {
      const seed = await seedTenant('NoState');
      const session = await login(seed.adminUser.email);

      const response = await authed(session).post('/api/v1/retailers').send({
        shopName: 'No State Shop',
        phone: '9820000177',
        address: { addressLine1: '4 Test Road', city: 'Pune', pincode: '411001' },
      });

      expect(response.status).toBe(422);
      expect(response.body.error.details).toHaveProperty('address.stateCode');
    });

    it('rejects creation without a pincode', async () => {
      const seed = await seedTenant('NoPin');
      const session = await login(seed.adminUser.email);

      const response = await authed(session).post('/api/v1/retailers').send({
        shopName: 'No Pin Shop',
        phone: '9820000188',
        address: { addressLine1: '5 Test Road', city: 'Pune', stateCode: '27' },
      });

      expect(response.status).toBe(422);
      expect(response.body.error.details).toHaveProperty('address.pincode');
    });

    it('accepts a valid state code and pincode', async () => {
      const seed = await seedTenant('ValidAddr');
      const session = await login(seed.adminUser.email);

      const response = await authed(session).post('/api/v1/retailers').send({
        shopName: 'Valid Addr Shop',
        phone: '9820000199',
        address: { addressLine1: '6 Test Road', city: 'Pune', stateCode: '27', pincode: '411028' },
      });

      expect(response.status).toBe(201);
      expect(response.body.data.addresses[0].stateCode).toBe('27');
      expect(response.body.data.addresses[0].pincode).toBe('411028');
    });
  });
});
