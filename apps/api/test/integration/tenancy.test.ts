import { describe, expect, it } from 'vitest';
import { prisma } from '../../src/db/prisma';
import { authed, createProduct, login, seedTenant, TEST_PASSWORD } from '../helpers';

/**
 * Tenant isolation.
 *
 * The single most important property in a multi-tenant system: one
 * distributor must never see, modify or delete another's data. A leak here is
 * not a bug, it is a breach.
 *
 * Every test plants data in TWO tenants using the unscoped Prisma client, then
 * drives the API as tenant A and asserts tenant B is invisible.
 */
describe('tenant isolation', () => {
  async function twoTenants() {
    const acme = await seedTenant('Acme');
    const globex = await seedTenant('Globex');

    return {
      acme,
      globex,
      acmeSession: await login(acme.adminUser.email, TEST_PASSWORD),
      globexSession: await login(globex.adminUser.email, TEST_PASSWORD),
    };
  }

  it('lists only the caller tenant products', async () => {
    const { acme, globex, acmeSession } = await twoTenants();

    const response = await authed(acmeSession).get('/api/v1/products?perPage=100');

    expect(response.status).toBe(200);

    const ids = response.body.data.map((row: { id: string }) => row.id);
    expect(ids).toContain(acme.product.id);
    expect(ids).not.toContain(globex.product.id);
    expect(response.body.meta.total).toBe(1);
  });

  it('returns 404 when reading another tenant record by id', async () => {
    const { globex, acmeSession } = await twoTenants();

    // A 404 rather than 403: confirming that an id exists but belongs to
    // someone else still leaks the existence of that record.
    const response = await authed(acmeSession).get(`/api/v1/products/${globex.product.id}`);

    expect(response.status).toBe(404);
  });

  it('refuses to update another tenant record', async () => {
    const { globex, acmeSession } = await twoTenants();

    const response = await authed(acmeSession)
      .patch(`/api/v1/products/${globex.product.id}`)
      .send({ name: 'Hijacked by Acme' });

    expect(response.status).toBe(404);

    // And the row itself is untouched.
    const after = await prisma.product.findUnique({ where: { id: globex.product.id } });
    expect(after?.name).toBe('Globex Product');
  });

  it('refuses to delete another tenant record', async () => {
    const { globex, acmeSession } = await twoTenants();

    const response = await authed(acmeSession).delete(`/api/v1/products/${globex.product.id}`);

    expect(response.status).toBe(404);

    const after = await prisma.product.findUnique({ where: { id: globex.product.id } });
    expect(after?.deletedAt).toBeNull();
  });

  it('isolates retailers', async () => {
    const { acme, globex, acmeSession } = await twoTenants();

    const list = await authed(acmeSession).get('/api/v1/retailers?perPage=100');
    const ids = list.body.data.map((row: { id: string }) => row.id);

    expect(ids).toContain(acme.retailer.id);
    expect(ids).not.toContain(globex.retailer.id);

    const direct = await authed(acmeSession).get(`/api/v1/retailers/${globex.retailer.id}`);
    expect(direct.status).toBe(404);
  });

  it('isolates sales executives', async () => {
    const { acme, globex, acmeSession } = await twoTenants();

    const list = await authed(acmeSession).get('/api/v1/sales-executives?perPage=100');
    const ids = list.body.data.map((row: { id: string }) => row.id);

    expect(ids).toContain(acme.executive.id);
    expect(ids).not.toContain(globex.executive.id);
  });

  it('isolates master data', async () => {
    const { acmeSession } = await twoTenants();

    // Each tenant was seeded with exactly one category and one brand.
    const categories = await authed(acmeSession).get('/api/v1/masters/categories?perPage=100');
    expect(categories.body.meta.total).toBe(1);

    const brands = await authed(acmeSession).get('/api/v1/masters/brands?perPage=100');
    expect(brands.body.meta.total).toBe(1);
  });

  it('scopes dashboard aggregates to the caller tenant', async () => {
    const { acme, acmeSession } = await twoTenants();

    // Extra products for Acme only.
    await createProduct(acme.tenant.id);
    await createProduct(acme.tenant.id);

    const response = await authed(acmeSession).get('/api/v1/dashboard/summary');

    expect(response.status).toBe(200);
    // 3 Acme products, and none of Globex's.
    expect(response.body.data.products.active).toBe(3);
    expect(response.body.data.retailers).toBe(1);
  });

  it('lets two tenants use the same SKU', async () => {
    const { acme, globex } = await twoTenants();

    // Uniqueness is scoped to the tenant, so "SKU001" is not a global resource.
    await createProduct(acme.tenant.id, { sku: 'SHARED-SKU' });

    await expect(createProduct(globex.tenant.id, { sku: 'SHARED-SKU' })).resolves.toBeTruthy();

    const rows = await prisma.product.findMany({ where: { sku: 'SHARED-SKU' } });
    expect(rows).toHaveLength(2);
    expect(new Set(rows.map((row) => row.tenantId)).size).toBe(2);
  });

  it('never issues a token that crosses tenants', async () => {
    const { acme, globex, acmeSession } = await twoTenants();

    const me = await authed(acmeSession).get('/api/v1/auth/me');

    expect(me.body.data.tenantId).toBe(acme.tenant.id);
    expect(me.body.data.tenantId).not.toBe(globex.tenant.id);
  });

  it("cannot create a record referencing another tenant's master data", async () => {
    const { acme, globex, acmeSession } = await twoTenants();

    const globexProduct = await prisma.product.findUnique({
      where: { id: globex.product.id },
      select: { unitId: true, taxRateId: true },
    });

    // The foreign keys are valid UUIDs, so the database itself would happily
    // accept them. Only an application-level tenant check stops Acme building
    // a product on Globex's unit and GST rate.
    const response = await authed(acmeSession)
      .post('/api/v1/products')
      .send({
        sku: 'CROSS-TENANT',
        name: 'Cross tenant attempt',
        unitId: globexProduct!.unitId,
        taxRateId: globexProduct!.taxRateId,
        mrp: 100,
        distributorPrice: 80,
        retailerPrice: 85,
        purchasePrice: 70,
      });

    expect(response.status).toBe(422);

    const leaked = await prisma.product.findFirst({
      where: { sku: 'CROSS-TENANT', tenantId: acme.tenant.id },
    });
    expect(leaked).toBeNull();
  });
});
