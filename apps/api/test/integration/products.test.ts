import { describe, expect, it } from 'vitest';
import { prisma } from '../../src/db/prisma';
import { authed, createCatalogueBasics, createProduct, createTenant, createUser, login } from '../helpers';

/**
 * Product master — pricing rules, stock ledger and GST field validation.
 *
 * The pricing constraints are commercial facts, not preferences: billing a
 * retailer above MRP is not legal, and a retailer price below cost loses money
 * on every invoice until someone notices at year end.
 */
describe('products', () => {
  async function fixture() {
    const tenant = await createTenant();
    const admin = await createUser({ tenantId: tenant.id, role: 'SUPER_ADMIN' });
    const basics = await createCatalogueBasics(tenant.id);

    return { tenant, basics, session: await login(admin.email) };
  }

  function validPayload(basics: Awaited<ReturnType<typeof createCatalogueBasics>>) {
    return {
      sku: 'SKU-001',
      name: 'Test Product 1kg',
      unitId: basics.unit.id,
      taxRateId: basics.taxRate.id,
      categoryId: basics.category.id,
      brandId: basics.brand.id,
      hsnCode: '19053100',
      mrp: 120,
      distributorPrice: 97,
      retailerPrice: 102,
      purchasePrice: 92,
      weightKg: 1,
    };
  }

  describe('pricing rules', () => {
    it('accepts a coherent price ladder', async () => {
      const { basics, session } = await fixture();

      const response = await authed(session).post('/api/v1/products').send(validPayload(basics));

      expect(response.status).toBe(201);
      expect(response.body.data.sku).toBe('SKU-001');
    });

    it('rejects a retailer price above MRP', async () => {
      const { basics, session } = await fixture();

      const response = await authed(session)
        .post('/api/v1/products')
        .send({ ...validPayload(basics), mrp: 100, retailerPrice: 150 });

      expect(response.status).toBe(422);
      expect(response.body.error.details.retailerPrice[0]).toMatch(/cannot exceed MRP/i);
    });

    it('rejects a purchase price above the retailer price', async () => {
      const { basics, session } = await fixture();

      const response = await authed(session)
        .post('/api/v1/products')
        .send({ ...validPayload(basics), retailerPrice: 80, purchasePrice: 95, distributorPrice: 75 });

      expect(response.status).toBe(422);
      expect(response.body.error.details.purchasePrice[0]).toMatch(/at a loss/i);
    });

    it('rejects a distributor price above the retailer price', async () => {
      const { basics, session } = await fixture();

      const response = await authed(session)
        .post('/api/v1/products')
        .send({ ...validPayload(basics), retailerPrice: 90, distributorPrice: 110, purchasePrice: 80 });

      expect(response.status).toBe(422);
      expect(response.body.error.details.distributorPrice).toBeDefined();
    });

    it('applies the rules on update, against the stored values', async () => {
      const { tenant, session } = await fixture();
      const product = await createProduct(tenant.id, { mrp: 100, retailerPrice: 85 });

      // Only retailerPrice is sent; MRP has to be read from the existing row
      // or the check silently passes against an undefined MRP.
      const response = await authed(session)
        .patch(`/api/v1/products/${product.id}`)
        .send({ retailerPrice: 150 });

      expect(response.status).toBe(422);
      expect(response.body.error.details.retailerPrice).toBeDefined();
    });

    it('allows equal MRP and retailer price', async () => {
      const { basics, session } = await fixture();

      // A zero-margin product is unusual but legal — the rule is "not above".
      const response = await authed(session)
        .post('/api/v1/products')
        .send({ ...validPayload(basics), mrp: 100, retailerPrice: 100, distributorPrice: 95, purchasePrice: 90 });

      expect(response.status).toBe(201);
    });
  });

  describe('GST fields', () => {
    it('accepts 4, 6 and 8 digit HSN codes', async () => {
      const { basics, session } = await fixture();

      for (const [index, hsn] of ['1905', '190531', '19053100'].entries()) {
        const response = await authed(session)
          .post('/api/v1/products')
          .send({ ...validPayload(basics), sku: `HSN-${index}`, hsnCode: hsn });

        expect(response.status).toBe(201);
      }
    });

    it('rejects an HSN code of any other length', async () => {
      const { basics, session } = await fixture();

      for (const hsn of ['190', '19053', '1905310', '190531001']) {
        const response = await authed(session)
          .post('/api/v1/products')
          .send({ ...validPayload(basics), sku: `BAD-${hsn}`, hsnCode: hsn });

        // The GST portal rejects these at filing time, months after entry.
        expect(response.status).toBe(422);
      }
    });

    it('rejects a non-numeric HSN code', async () => {
      const { basics, session } = await fixture();

      const response = await authed(session)
        .post('/api/v1/products')
        .send({ ...validPayload(basics), hsnCode: '19O531OO' });

      expect(response.status).toBe(422);
    });
  });

  describe('stock ledger', () => {
    it('writes an opening movement when created with stock', async () => {
      const { basics, session } = await fixture();

      const response = await authed(session)
        .post('/api/v1/products')
        .send({ ...validPayload(basics), stockQty: 250 });

      const movements = await prisma.stockMovement.findMany({
        where: { productId: response.body.data.id },
      });

      // Without this the very first balance has no explanation behind it.
      expect(movements).toHaveLength(1);
      expect(movements[0]!.type).toBe('OPENING');
      expect(Number(movements[0]!.balanceAfter)).toBe(250);
    });

    it('adjusts stock and records the movement', async () => {
      const { tenant, session } = await fixture();
      const product = await createProduct(tenant.id, { stockQty: 100 });

      const response = await authed(session)
        .post(`/api/v1/products/${product.id}/stock`)
        .send({ quantity: 50, type: 'PURCHASE', remarks: 'Stock inward' });

      expect(response.status).toBe(200);
      expect(response.body.data.stockQty).toBe(150);

      const movement = await prisma.stockMovement.findFirst({
        where: { productId: product.id },
        orderBy: { createdAt: 'desc' },
      });

      expect(Number(movement?.quantity)).toBe(50);
      expect(Number(movement?.balanceAfter)).toBe(150);
    });

    it('refuses an adjustment that would go negative', async () => {
      const { tenant, session } = await fixture();
      const product = await createProduct(tenant.id, { stockQty: 10 });

      const response = await authed(session)
        .post(`/api/v1/products/${product.id}/stock`)
        .send({ quantity: -50, type: 'ADJUSTMENT' });

      expect(response.status).toBe(409);

      // The balance is untouched — a rejected write must not half-apply.
      const after = await prisma.product.findUnique({ where: { id: product.id } });
      expect(Number(after?.stockQty)).toBe(10);
    });

    it('ignores stockQty sent to the update endpoint', async () => {
      const { tenant, session } = await fixture();
      const product = await createProduct(tenant.id, { stockQty: 100 });

      await authed(session)
        .patch(`/api/v1/products/${product.id}`)
        .send({ name: 'Renamed', stockQty: 999999 });

      const after = await prisma.product.findUnique({ where: { id: product.id } });

      // Stock only moves through the ledger endpoint; accepting it here would
      // let the balance drift away from its own history.
      expect(after?.name).toBe('Renamed');
      expect(Number(after?.stockQty)).toBe(100);
    });

    it('keeps the ledger and the balance in agreement', async () => {
      const { tenant, session } = await fixture();
      const product = await createProduct(tenant.id, { stockQty: 0 });

      for (const quantity of [100, -30, 50, -20]) {
        await authed(session)
          .post(`/api/v1/products/${product.id}/stock`)
          .send({ quantity, type: quantity > 0 ? 'PURCHASE' : 'ADJUSTMENT' });
      }

      const movements = await prisma.stockMovement.findMany({ where: { productId: product.id } });
      const ledgerSum = movements.reduce((total, row) => total + Number(row.quantity), 0);

      const after = await prisma.product.findUnique({ where: { id: product.id } });

      expect(ledgerSum).toBe(100);
      expect(Number(after?.stockQty)).toBe(ledgerSum);
    });
  });

  describe('soft delete', () => {
    it('keeps the row and frees the SKU', async () => {
      const { tenant, session } = await fixture();
      const product = await createProduct(tenant.id, { sku: 'FREEME' });

      expect((await authed(session).delete(`/api/v1/products/${product.id}`)).status).toBe(204);

      const row = await prisma.product.findUnique({ where: { id: product.id } });

      // Order items reference this row, so it must survive …
      expect(row).not.toBeNull();
      expect(row?.deletedAt).not.toBeNull();
      // … but the SKU has to be reusable.
      expect(row?.sku).toMatch(/^del:/);
    });
  });

  describe('filters', () => {
    it('finds products whose retailer price exceeds MRP', async () => {
      const { tenant, session } = await fixture();

      await createProduct(tenant.id, { name: 'Healthy', mrp: 100, retailerPrice: 85 });
      // Planted directly, bypassing the API, exactly as legacy data would be.
      await createProduct(tenant.id, { name: 'Broken', mrp: 50, retailerPrice: 99 });

      const response = await authed(session).get('/api/v1/products?priceIssue=true');

      expect(response.body.meta.total).toBe(1);
      expect(response.body.data[0].name).toBe('Broken');
    });

    it('finds products at or below their reorder level', async () => {
      const { tenant, session } = await fixture();

      const low = await createProduct(tenant.id, { name: 'Low', stockQty: 5 });
      await prisma.product.update({ where: { id: low.id }, data: { reorderLevel: 20 } });
      await createProduct(tenant.id, { name: 'Plenty', stockQty: 500 });

      const response = await authed(session).get('/api/v1/products?lowStock=true');

      expect(response.body.meta.total).toBe(1);
      expect(response.body.data[0].name).toBe('Low');
    });
  });
});
