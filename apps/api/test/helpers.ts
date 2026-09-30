import type { UserRole } from '@sfa/shared';
import bcrypt from 'bcryptjs';
import supertest from 'supertest';
import { createApp } from '../src/app';
import { prisma } from '../src/db/prisma';

/**
 * Test fixtures and helpers.
 *
 * Fixtures are written with the plain Prisma client, which runs outside any
 * tenant context and is therefore unscoped — exactly what a test needs in
 * order to plant data in TWO tenants and then prove the API cannot see across
 * them.
 *
 * Tokens are obtained through the real /auth/login endpoint rather than by
 * signing a JWT directly. Hand-signing would skip the account checks, the
 * throttle and the refresh-token issue — the very things worth testing.
 */

/*
 * One long-lived server for the whole run.
 *
 * `supertest(expressApp)` starts a fresh ephemeral listener for every single
 * request. Across a suite that makes thousands, that churns thousands of
 * sockets through TIME_WAIT and produces an occasional "socket hang up" that
 * fails a test which did nothing wrong.
 *
 * Handing supertest an already-listening server makes it reuse that one
 * address instead. `unref()` keeps the open handle from holding the process
 * open after the last test.
 */
const server = createApp().listen(0);
server.unref();

export const app = supertest(server);

export const TEST_PASSWORD = 'TestPass@2026';

// Hashing is the slowest thing in the suite; the same password is reused
// everywhere, so hash it once for the whole run.
let cachedHash: string | null = null;

async function passwordHash(): Promise<string> {
  cachedHash ??= await bcrypt.hash(TEST_PASSWORD, 10);

  return cachedHash;
}

/**
 * Collision-proof fixture identifiers.
 *
 * A plain incrementing counter resets with the process, so any leftover row
 * from a previous run collides on a UNIQUE column and the failure looks like
 * an application bug. The random suffix makes fixtures independent of whether
 * truncation ran, which is one less way for the suite to lie to you.
 */
let counter = 0;
// Four base-36 characters. Kept short because the tightest column this feeds
// is unit.code at VARCHAR(10) — "U" + counter + suffix must still fit.
const runId = Math.random().toString(36).slice(2, 6);

function unique(prefix: string): string {
  counter += 1;

  return `${prefix}${counter.toString(36)}${runId}`;
}

/**
 * A distinct GST percentage per call, never repeating within a run.
 * 30.01, 30.02, … — deliberately away from the real slabs so a test that
 * creates "GST 18%" explicitly cannot collide with a generated one.
 */
let rateCounter = 0;

function nextTestRate(): number {
  rateCounter += 1;

  return Number((30 + rateCounter * 0.01).toFixed(2));
}

// ---------------------------------------------------------------------
// Fixtures
// ---------------------------------------------------------------------

export async function createTenant(name = 'Test Distributors') {
  return prisma.tenant.create({
    data: { name, slug: unique('tenant-'), stateCode: '27' },
  });
}

export async function createUser(options: {
  tenantId: string;
  role: UserRole;
  name?: string;
  email?: string;
  phone?: string;
  status?: 'ACTIVE' | 'INACTIVE' | 'SUSPENDED';
}) {
  return prisma.user.create({
    data: {
      tenantId: options.tenantId,
      name: options.name ?? 'Test User',
      email: options.email ?? `${unique('user')}@test.local`,
      phone: options.phone ?? null,
      passwordHash: await passwordHash(),
      role: options.role,
      status: options.status ?? 'ACTIVE',
    },
  });
}

export async function createSalesExecutive(tenantId: string, name = 'Test Executive') {
  const user = await createUser({ tenantId, role: 'SALES_EXECUTIVE', name });

  const executive = await prisma.salesExecutive.create({
    data: { tenantId, userId: user.id, employeeCode: unique('EMP') },
  });

  return { user, executive };
}

export async function createCatalogueBasics(tenantId: string) {
  const [unit, taxRate, category, brand] = await Promise.all([
    prisma.unit.create({ data: { tenantId, code: unique('U'), name: 'Pieces' } }),
    prisma.taxRate.create({
      /*
       * Rate is unique per tenant, so every call must produce a distinct one.
       *
       * A dedicated counter rather than a modulo of the shared one: the shared
       * counter advances unevenly and wraps, so a test creating 30 products
       * would silently reuse a rate and fail on a duplicate key. The column is
       * Decimal(5,2), so the step is 0.01 and stays clear of the whole-number
       * slabs (5, 12, 18, 28) a test may create explicitly.
       */
      data: { tenantId, name: 'Test GST', rate: nextTestRate() },
    }),
    prisma.category.create({ data: { tenantId, code: unique('CAT'), name: 'Test Category' } }),
    prisma.brand.create({ data: { tenantId, code: unique('BR'), name: 'Test Brand' } }),
  ]);

  return { unit, taxRate, category, brand };
}

export async function createProduct(
  tenantId: string,
  overrides: Partial<{
    name: string; sku: string; mrp: number; retailerPrice: number;
    distributorPrice: number; purchasePrice: number; weightKg: number;
    volumeLtr: number; stockQty: number;
    /**
     * Reuse an existing GST rate. Necessary whenever a test needs several
     * products at the SAME percentage: rates are unique per tenant, so each
     * product cannot own a separate 18% row.
     */
    taxRateId: string;
  }> = {},
) {
  const { unit, taxRate, category, brand } = await createCatalogueBasics(tenantId);

  return prisma.product.create({
    data: {
      tenantId,
      unitId: unit.id,
      taxRateId: overrides.taxRateId ?? taxRate.id,
      volumeLtr: overrides.volumeLtr ?? 0,
      categoryId: category.id,
      brandId: brand.id,
      sku: overrides.sku ?? unique('SKU'),
      name: overrides.name ?? 'Test Product',
      mrp: overrides.mrp ?? 100,
      distributorPrice: overrides.distributorPrice ?? 80,
      retailerPrice: overrides.retailerPrice ?? 85,
      purchasePrice: overrides.purchasePrice ?? 70,
      weightKg: overrides.weightKg ?? 1,
      stockQty: overrides.stockQty ?? 100,
    },
  });
}

export async function createRetailer(
  tenantId: string,
  overrides: Partial<{ shopName: string; code: string; salesExecutiveId: string; gstin: string }> = {},
) {
  return prisma.retailer.create({
    data: {
      tenantId,
      code: overrides.code ?? unique('RTL'),
      shopName: overrides.shopName ?? 'Test Shop',
      phone: '9820000001',
      gstin: overrides.gstin ?? null,
      salesExecutiveId: overrides.salesExecutiveId ?? null,
      addresses: {
        create: {
          addressLine1: '1 Test Road',
          city: 'Pune',
          stateCode: '27',
          pincode: '411001',
          isDefault: true,
        },
      },
    },
  });
}

// ---------------------------------------------------------------------
// Authentication
// ---------------------------------------------------------------------

export interface Session {
  token: string;
  userId: string;
  refreshCookie: string;
}

/** Log in through the real endpoint and return the access token + cookie. */
export async function login(identifier: string, password = TEST_PASSWORD): Promise<Session> {
  const response = await app.post('/api/v1/auth/login').send({ identifier, password });

  if (response.status !== 200) {
    throw new Error(
      `Login failed for ${identifier}: ${response.status} ${JSON.stringify(response.body)}`,
    );
  }

  const cookies = response.headers['set-cookie'] as unknown as string[] | undefined;

  return {
    token: response.body.data.accessToken,
    userId: response.body.data.user.id,
    refreshCookie: cookies?.find((cookie) => cookie.startsWith('sfa_refresh_token=')) ?? '',
  };
}

/** Convenience: an authorised GET/POST/etc. */
export function authed(session: Session) {
  return {
    get: (url: string) => app.get(url).set('Authorization', `Bearer ${session.token}`),
    post: (url: string) => app.post(url).set('Authorization', `Bearer ${session.token}`),
    patch: (url: string) => app.patch(url).set('Authorization', `Bearer ${session.token}`),
    delete: (url: string) => app.delete(url).set('Authorization', `Bearer ${session.token}`),
  };
}

/**
 * A complete, ready-to-use tenant: admin, executive, catalogue and one shop.
 * Most tests need this exact shape, and repeating it in every file is how
 * fixtures drift apart.
 */
export async function seedTenant(label = 'Acme') {
  const tenant = await createTenant(`${label} Distributors`);

  const adminUser = await createUser({
    tenantId: tenant.id,
    role: 'SUPER_ADMIN',
    name: `${label} Admin`,
    email: `${unique('admin')}@test.local`,
  });

  const { user: executiveUser, executive } = await createSalesExecutive(tenant.id, `${label} Exec`);

  const product = await createProduct(tenant.id, { name: `${label} Product` });
  const retailer = await createRetailer(tenant.id, {
    shopName: `${label} Shop`,
    salesExecutiveId: executive.id,
  });

  return { tenant, adminUser, executiveUser, executive, product, retailer };
}
