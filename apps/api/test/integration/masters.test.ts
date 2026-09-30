import { describe, expect, it } from 'vitest';
import { prisma } from '../../src/db/prisma';
import { authed, createProduct, createTenant, createUser, login } from '../helpers';

/**
 * The shared CRUD factory.
 *
 * Nine master modules run through this one code path, so a bug here is a bug
 * in all nine. These tests exercise the factory itself via /masters/brands and
 * check the behaviours that are easy to get quietly wrong: soft deletes,
 * delete guards, and releasing UNIQUE codes.
 */
describe('master CRUD (shared factory)', () => {
  async function adminSession() {
    const tenant = await createTenant();
    const admin = await createUser({ tenantId: tenant.id, role: 'SUPER_ADMIN' });

    return { tenant, session: await login(admin.email) };
  }

  describe('lifecycle', () => {
    it('creates, reads, updates and soft-deletes', async () => {
      const { session } = await adminSession();

      const created = await authed(session)
        .post('/api/v1/masters/brands')
        .send({ code: 'ACME', name: 'Acme Foods', company: 'Acme Pvt Ltd' });

      expect(created.status).toBe(201);
      const id = created.body.data.id;

      const read = await authed(session).get(`/api/v1/masters/brands/${id}`);
      expect(read.status).toBe(200);
      expect(read.body.data.name).toBe('Acme Foods');

      const updated = await authed(session)
        .patch(`/api/v1/masters/brands/${id}`)
        .send({ name: 'Acme Foods Ltd' });

      expect(updated.status).toBe(200);
      expect(updated.body.data.name).toBe('Acme Foods Ltd');

      const deleted = await authed(session).delete(`/api/v1/masters/brands/${id}`);
      expect(deleted.status).toBe(204);

      // Soft delete: the row survives so historical references still resolve.
      const row = await prisma.brand.findUnique({ where: { id } });
      expect(row).not.toBeNull();
      expect(row?.deletedAt).not.toBeNull();

      // But it is gone from the API.
      expect((await authed(session).get(`/api/v1/masters/brands/${id}`)).status).toBe(404);
    });

    it('REGRESSION: releases the UNIQUE code on delete so it can be reused', async () => {
      // The factory used to soft-delete without touching the code. The row
      // vanished from every query, so the UI said the code was free, but the
      // database still held it — and re-creating it failed with a 409 that
      // nobody could explain or clear.
      const { session } = await adminSession();

      const first = await authed(session)
        .post('/api/v1/masters/brands')
        .send({ code: 'REUSE', name: 'First' });

      expect(first.status).toBe(201);
      expect((await authed(session).delete(`/api/v1/masters/brands/${first.body.data.id}`)).status).toBe(204);

      const second = await authed(session)
        .post('/api/v1/masters/brands')
        .send({ code: 'REUSE', name: 'Second' });

      expect(second.status).toBe(201);
      expect(second.body.data.id).not.toBe(first.body.data.id);

      // The tombstoned original is still there and still auditable.
      const original = await prisma.brand.findUnique({ where: { id: first.body.data.id } });
      expect(original?.code).toMatch(/^del:/);
    });

    it('rejects a duplicate code within the tenant', async () => {
      const { session } = await adminSession();

      await authed(session).post('/api/v1/masters/brands').send({ code: 'DUP', name: 'First' });

      const second = await authed(session)
        .post('/api/v1/masters/brands')
        .send({ code: 'DUP', name: 'Second' });

      expect(second.status).toBe(409);
      // Reported against the field so the form can highlight it.
      expect(second.body.error.details?.code).toBeDefined();
    });
  });

  describe('delete guards', () => {
    it('refuses to delete a brand that still has products', async () => {
      const { tenant, session } = await adminSession();
      const product = await createProduct(tenant.id);

      const response = await authed(session).delete(`/api/v1/masters/brands/${product.brandId}`);

      // Refusing is deliberate: silently orphaning a product's brand is how
      // master data quietly rots.
      expect(response.status).toBe(409);
      expect(response.body.error.message).toMatch(/still has 1 product/i);
    });

    it('refuses to delete a category that still has products', async () => {
      const { tenant, session } = await adminSession();
      const product = await createProduct(tenant.id);

      const response = await authed(session).delete(`/api/v1/masters/categories/${product.categoryId}`);
      expect(response.status).toBe(409);
    });

    it('refuses to delete an area that still has routes', async () => {
      const { tenant, session } = await adminSession();

      const area = await prisma.area.create({
        data: { tenantId: tenant.id, code: 'AR1', name: 'Area One', stateCode: '27' },
      });
      await prisma.route.create({
        data: { tenantId: tenant.id, areaId: area.id, code: 'RT1', name: 'Route One' },
      });

      const response = await authed(session).delete(`/api/v1/masters/areas/${area.id}`);
      expect(response.status).toBe(409);
    });

    it('allows the delete once the children are gone', async () => {
      const { tenant, session } = await adminSession();
      const product = await createProduct(tenant.id);

      await prisma.product.update({
        where: { id: product.id },
        data: { deletedAt: new Date() },
      });

      const response = await authed(session).delete(`/api/v1/masters/brands/${product.brandId}`);
      expect(response.status).toBe(204);
    });
  });

  describe('validation', () => {
    it('rejects a code containing invalid characters', async () => {
      const { session } = await adminSession();

      const response = await authed(session)
        .post('/api/v1/masters/brands')
        .send({ code: 'bad code!', name: 'Invalid' });

      expect(response.status).toBe(422);
      expect(response.body.error.details.code).toBeDefined();
    });

    it('rejects an empty name', async () => {
      const { session } = await adminSession();

      const response = await authed(session)
        .post('/api/v1/masters/brands')
        .send({ code: 'OK', name: '' });

      expect(response.status).toBe(422);
      expect(response.body.error.details.name).toBeDefined();
    });

    it('reports every invalid field at once', async () => {
      const { session } = await adminSession();

      const response = await authed(session)
        .post('/api/v1/masters/brands')
        .send({ code: 'bad code!', name: '' });

      // Fixing one field at a time across three round trips is a miserable
      // form experience.
      expect(Object.keys(response.body.error.details)).toHaveLength(2);
    });

    it('rejects a non-uuid id in the path', async () => {
      const { session } = await adminSession();

      const response = await authed(session).get('/api/v1/masters/brands/not-a-uuid');
      expect(response.status).toBe(422);
    });
  });

  describe('business rules via hooks', () => {
    it('keeps exactly one default GST rate', async () => {
      const { session } = await adminSession();

      const first = await authed(session)
        .post('/api/v1/masters/tax-rates')
        .send({ name: 'GST 18%', rate: 18, isDefault: true });

      const second = await authed(session)
        .post('/api/v1/masters/tax-rates')
        .send({ name: 'GST 12%', rate: 12, isDefault: true });

      expect(second.status).toBe(201);

      // Two defaults would make the pick at product-create time arbitrary.
      const defaults = await prisma.taxRate.findMany({ where: { isDefault: true } });
      expect(defaults).toHaveLength(1);
      expect(defaults[0]!.id).toBe(second.body.data.id);
      expect(defaults[0]!.id).not.toBe(first.body.data.id);
    });

    it('refuses to make a category its own parent', async () => {
      const { session } = await adminSession();

      const created = await authed(session)
        .post('/api/v1/masters/categories')
        .send({ code: 'SELF', name: 'Self Parent' });

      const response = await authed(session)
        .patch(`/api/v1/masters/categories/${created.body.data.id}`)
        .send({ parentId: created.body.data.id });

      expect(response.status).toBe(422);
      expect(response.body.error.details.parentId).toBeDefined();
    });

    it('rejects an offer ending before it starts', async () => {
      const { session } = await adminSession();

      const response = await authed(session).post('/api/v1/masters/offers').send({
        code: 'BAD', name: 'Backwards Offer', type: 'PERCENT_DISCOUNT',
        discountValue: 10,
        validFrom: '2026-12-01T00:00:00.000Z',
        validUntil: '2026-11-01T00:00:00.000Z',
      });

      expect(response.status).toBe(422);
      expect(response.body.error.details.validUntil).toBeDefined();
    });

    it('rejects a percentage discount above 100%', async () => {
      const { session } = await adminSession();

      const response = await authed(session).post('/api/v1/masters/offers').send({
        code: 'OVER', name: 'Over 100', type: 'PERCENT_DISCOUNT',
        discountValue: 150,
        validFrom: '2026-01-01T00:00:00.000Z',
        validUntil: '2026-12-01T00:00:00.000Z',
      });

      expect(response.status).toBe(422);
    });

    it('rejects Buy X Get Y with no quantities', async () => {
      const { session } = await adminSession();

      // An offer that silently does nothing is worse than one that refuses.
      const response = await authed(session).post('/api/v1/masters/offers').send({
        code: 'BXGY', name: 'Incomplete Scheme', type: 'BUY_X_GET_Y',
        validFrom: '2026-01-01T00:00:00.000Z',
        validUntil: '2026-12-01T00:00:00.000Z',
      });

      expect(response.status).toBe(422);
      expect(response.body.error.details.buyQuantity).toBeDefined();
    });
  });

  describe('search, sort and pagination', () => {
    it('searches case-insensitively across several columns', async () => {
      const { session } = await adminSession();

      await authed(session).post('/api/v1/masters/brands').send({ code: 'NEST', name: 'Nestle', company: 'Nestle India' });
      await authed(session).post('/api/v1/masters/brands').send({ code: 'PARL', name: 'Parle', company: 'Parle Products' });

      const byName = await authed(session).get('/api/v1/masters/brands?search=nestle');
      expect(byName.body.meta.total).toBe(1);

      const byCode = await authed(session).get('/api/v1/masters/brands?search=PARL');
      expect(byCode.body.meta.total).toBe(1);

      const byCompany = await authed(session).get('/api/v1/masters/brands?search=Products');
      expect(byCompany.body.meta.total).toBe(1);
    });

    it('paginates with correct metadata', async () => {
      const { session } = await adminSession();

      for (let index = 0; index < 7; index++) {
        await authed(session)
          .post('/api/v1/masters/brands')
          .send({ code: `B${index}`, name: `Brand ${index}` });
      }

      const page1 = await authed(session).get('/api/v1/masters/brands?perPage=3&page=1');

      expect(page1.body.data).toHaveLength(3);
      expect(page1.body.meta).toMatchObject({
        page: 1, perPage: 3, total: 7, totalPages: 3, hasNext: true, hasPrevious: false,
      });

      const page3 = await authed(session).get('/api/v1/masters/brands?perPage=3&page=3');

      expect(page3.body.data).toHaveLength(1);
      expect(page3.body.meta).toMatchObject({ hasNext: false, hasPrevious: true });
    });

    it('excludes soft-deleted rows from listings and counts', async () => {
      const { session } = await adminSession();

      const created = await authed(session)
        .post('/api/v1/masters/brands')
        .send({ code: 'GONE', name: 'Deleted Brand' });

      const before = await authed(session).get('/api/v1/masters/brands');
      expect(before.body.meta.total).toBe(1);

      await authed(session).delete(`/api/v1/masters/brands/${created.body.data.id}`);

      const after = await authed(session).get('/api/v1/masters/brands');
      expect(after.body.meta.total).toBe(0);
    });
  });

  describe('audit trail', () => {
    it('records create, update and delete', async () => {
      const { tenant, session } = await adminSession();

      const created = await authed(session)
        .post('/api/v1/masters/brands')
        .send({ code: 'AUD', name: 'Audited' });

      await authed(session)
        .patch(`/api/v1/masters/brands/${created.body.data.id}`)
        .send({ name: 'Audited Renamed' });

      await authed(session).delete(`/api/v1/masters/brands/${created.body.data.id}`);

      const entries = await prisma.auditLog.findMany({
        where: { tenantId: tenant.id, entityType: 'brand' },
        orderBy: { createdAt: 'asc' },
      });

      expect(entries.map((entry) => entry.action)).toEqual(['created', 'updated', 'deleted']);

      // The update records a field-level diff, not a dump of the whole row.
      const update = entries[1]!;
      expect(update.changes).toMatchObject({ name: ['Audited', 'Audited Renamed'] });
    });
  });
});
