import { describe, expect, it } from 'vitest';
import { prisma } from '../../src/db/prisma';
import {
  authed, createRetailer, createSalesExecutive, createTenant, createUser, login, TEST_PASSWORD,
} from '../helpers';

/**
 * Sales executive master.
 *
 * The delete path is the riskiest operation in the application: it touches
 * three tables and, done wrong, leaves shops pointing at a deleted executive
 * where they silently drop out of every beat plan. It is tested hardest here.
 */
describe('sales executives', () => {
  async function fixture() {
    const tenant = await createTenant();
    const admin = await createUser({ tenantId: tenant.id, role: 'SUPER_ADMIN' });

    const area = await prisma.area.create({
      data: { tenantId: tenant.id, code: 'AR1', name: 'Pune City', stateCode: '27' },
    });
    const route = await prisma.route.create({
      data: { tenantId: tenant.id, areaId: area.id, code: 'BT1', name: 'Kothrud Beat' },
    });

    return { tenant, admin, area, route, session: await login(admin.email) };
  }

  describe('creation', () => {
    it('creates the login and the profile together', async () => {
      const { tenant, area, route, session } = await fixture();

      const response = await authed(session).post('/api/v1/sales-executives').send({
        name: 'Sunil Deshmukh',
        email: 'sunil@test.local',
        phone: '9000000103',
        employeeCode: 'EMP001',
        areaIds: [area.id],
        routeIds: [route.id],
        password: 'FieldStaff@2026',
      });

      expect(response.status).toBe(201);

      // A profile with no login, or a login with no profile, is a broken
      // account that only surfaces as a confusing error much later.
      const user = await prisma.user.findFirst({
        where: { tenantId: tenant.id, email: 'sunil@test.local' },
      });
      expect(user?.role).toBe('SALES_EXECUTIVE');

      const executive = await prisma.salesExecutive.findFirst({ where: { userId: user!.id } });
      expect(executive?.employeeCode).toBe('EMP001');

      expect(response.body.data.areas).toHaveLength(1);
      expect(response.body.data.routes).toHaveLength(1);
    });

    it('forces a password change on first sign-in', async () => {
      const { session } = await fixture();

      await authed(session).post('/api/v1/sales-executives').send({
        name: 'New Staff', email: 'new@test.local', phone: '9820011009',
        employeeCode: 'EMP009', password: 'FieldStaff@2026',
      });

      // The admin has just seen this password, so it must be replaced.
      const user = await prisma.user.findFirst({ where: { email: 'new@test.local' } });
      expect(user?.mustChangePassword).toBe(true);
    });

    it('rejects a weak password', async () => {
      const { session } = await fixture();

      const response = await authed(session).post('/api/v1/sales-executives').send({
        name: 'Weak Staff', email: 'weak@test.local', phone: '9820011010',
        employeeCode: 'EMP010', password: 'password123',
      });

      expect(response.status).toBe(422);
    });

    it('rejects a duplicate employee code', async () => {
      const { tenant, session } = await fixture();
      await createSalesExecutive(tenant.id);

      const existing = await prisma.salesExecutive.findFirst({ where: { tenantId: tenant.id } });

      const response = await authed(session).post('/api/v1/sales-executives').send({
        name: 'Clash', email: 'clash@test.local', phone: '9820011011',
        employeeCode: existing!.employeeCode, password: 'FieldStaff@2026',
      });

      expect(response.status).toBe(409);
    });
  });

  describe('coverage assignment', () => {
    it('replaces areas and routes wholesale rather than merging', async () => {
      const { tenant, area, route, session } = await fixture();

      const created = await authed(session).post('/api/v1/sales-executives').send({
        name: 'Coverage Test', email: 'cov@test.local', phone: '9820011012',
        employeeCode: 'EMP012', areaIds: [area.id], routeIds: [route.id],
        password: 'FieldStaff@2026',
      });

      const secondArea = await prisma.area.create({
        data: { tenantId: tenant.id, code: 'AR2', name: 'Pune Rural', stateCode: '27' },
      });

      const updated = await authed(session)
        .patch(`/api/v1/sales-executives/${created.body.data.id}`)
        .send({ areaIds: [secondArea.id], routeIds: [] });

      expect(updated.status).toBe(200);

      // Merging would make removing coverage impossible.
      expect(updated.body.data.areas).toHaveLength(1);
      expect(updated.body.data.areas[0].area.id).toBe(secondArea.id);
      expect(updated.body.data.routes).toHaveLength(0);
    });

    it('refuses to let an executive report to themselves', async () => {
      const { tenant, session } = await fixture();
      const { executive } = await createSalesExecutive(tenant.id);

      const response = await authed(session)
        .patch(`/api/v1/sales-executives/${executive.id}`)
        .send({ reportsToId: executive.id });

      // The hierarchy walk would never terminate.
      expect(response.status).toBe(422);
      expect(response.body.error.details.reportsToId).toBeDefined();
    });
  });

  describe('administrative password reset', () => {
    it('resets the password and signs the user out everywhere', async () => {
      const { tenant, session } = await fixture();
      const { user, executive } = await createSalesExecutive(tenant.id);

      // The executive has an active session on two devices.
      await login(user.email);
      await login(user.email);
      expect(await prisma.refreshToken.count({ where: { userId: user.id, revokedAt: null } })).toBe(2);

      const response = await authed(session)
        .post(`/api/v1/sales-executives/${executive.id}/reset-password`)
        .send({ password: 'ResetByAdmin@2026' });

      expect(response.status).toBe(200);

      // An administrative reset usually follows a lost device or a suspected
      // compromise, so it must actually evict the existing sessions.
      expect(await prisma.refreshToken.count({ where: { userId: user.id, revokedAt: null } })).toBe(0);

      await expect(login(user.email, 'ResetByAdmin@2026')).resolves.toBeTruthy();
      await expect(login(user.email, TEST_PASSWORD)).rejects.toThrow();
    });

    it('rejects a weak replacement password', async () => {
      const { tenant, session } = await fixture();
      const { executive } = await createSalesExecutive(tenant.id);

      const response = await authed(session)
        .post(`/api/v1/sales-executives/${executive.id}/reset-password`)
        .send({ password: 'short' });

      expect(response.status).toBe(422);
    });
  });

  describe('deletion', () => {
    it('reassigns retailers and disables the login in one transaction', async () => {
      const { tenant, session } = await fixture();
      const leaving = await createSalesExecutive(tenant.id, 'Leaving Staff');
      const successor = await createSalesExecutive(tenant.id, 'Successor');

      const shopA = await createRetailer(tenant.id, { salesExecutiveId: leaving.executive.id });
      const shopB = await createRetailer(tenant.id, { salesExecutiveId: leaving.executive.id });

      const response = await authed(session)
        .delete(`/api/v1/sales-executives/${leaving.executive.id}`)
        .send({ reassignToId: successor.executive.id });

      expect(response.status).toBe(204);

      // Every shop moved …
      for (const shop of [shopA, shopB]) {
        const after = await prisma.retailer.findUnique({ where: { id: shop.id } });
        expect(after?.salesExecutiveId).toBe(successor.executive.id);
      }

      // … the profile is soft-deleted with its code released …
      const profile = await prisma.salesExecutive.findUnique({ where: { id: leaving.executive.id } });
      expect(profile?.deletedAt).not.toBeNull();
      expect(profile?.employeeCode).toMatch(/^del:/);

      // … and the login can no longer be used.
      const account = await prisma.user.findUnique({ where: { id: leaving.user.id } });
      expect(account?.status).toBe('INACTIVE');
      expect(await prisma.refreshToken.count({ where: { userId: leaving.user.id, revokedAt: null } })).toBe(0);
    });

    it('leaves retailers unassigned when no successor is given', async () => {
      const { tenant, session } = await fixture();
      const leaving = await createSalesExecutive(tenant.id, 'Leaving Staff');
      const shop = await createRetailer(tenant.id, { salesExecutiveId: leaving.executive.id });

      const response = await authed(session).delete(`/api/v1/sales-executives/${leaving.executive.id}`);

      expect(response.status).toBe(204);

      const after = await prisma.retailer.findUnique({ where: { id: shop.id } });
      // Explicitly null rather than dangling at a deleted executive — the
      // dashboard surfaces these as "unassigned shops".
      expect(after?.salesExecutiveId).toBeNull();
    });

    it('refuses an unavailable successor and changes nothing', async () => {
      const { tenant, session } = await fixture();
      const leaving = await createSalesExecutive(tenant.id, 'Leaving Staff');
      const inactive = await createSalesExecutive(tenant.id, 'Inactive Staff');

      await prisma.salesExecutive.update({
        where: { id: inactive.executive.id },
        data: { isActive: false },
      });

      const shop = await createRetailer(tenant.id, { salesExecutiveId: leaving.executive.id });

      const response = await authed(session)
        .delete(`/api/v1/sales-executives/${leaving.executive.id}`)
        .send({ reassignToId: inactive.executive.id });

      expect(response.status).toBe(409);

      // A rejected delete must not half-apply.
      const profile = await prisma.salesExecutive.findUnique({ where: { id: leaving.executive.id } });
      expect(profile?.deletedAt).toBeNull();

      const after = await prisma.retailer.findUnique({ where: { id: shop.id } });
      expect(after?.salesExecutiveId).toBe(leaving.executive.id);
    });

    it('frees the employee code for reuse', async () => {
      const { tenant, session } = await fixture();
      const leaving = await createSalesExecutive(tenant.id);
      const code = leaving.executive.employeeCode;

      await authed(session).delete(`/api/v1/sales-executives/${leaving.executive.id}`);

      const response = await authed(session).post('/api/v1/sales-executives').send({
        name: 'Replacement', email: 'replacement@test.local', phone: '9820011099',
        employeeCode: code, password: 'FieldStaff@2026',
      });

      expect(response.status).toBe(201);
    });
  });
});
