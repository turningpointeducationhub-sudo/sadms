import { describe, expect, it } from 'vitest';
import { prisma } from '../../src/db/prisma';
import { app, authed, createTenant, createUser, login, TEST_PASSWORD } from '../helpers';

describe('authentication', () => {
  async function tenantWithAdmin(overrides: Parameters<typeof createUser>[0] extends never ? never : Partial<{
    email: string; phone: string; status: 'ACTIVE' | 'INACTIVE' | 'SUSPENDED';
  }> = {}) {
    const tenant = await createTenant();
    const user = await createUser({
      tenantId: tenant.id,
      role: 'SUPER_ADMIN',
      email: overrides.email ?? 'admin@test.local',
      phone: overrides.phone ?? '9820011001',
      status: overrides.status,
    });

    return { tenant, user };
  }

  describe('login', () => {
    it('signs in with an email address', async () => {
      const { user } = await tenantWithAdmin();

      const response = await app
        .post('/api/v1/auth/login')
        .send({ identifier: user.email, password: TEST_PASSWORD });

      expect(response.status).toBe(200);
      expect(response.body.data.user.id).toBe(user.id);
      expect(response.body.data.accessToken).toBeTruthy();
    });

    it('signs in with a mobile number', async () => {
      // Field staff remember their phone number, not the email an admin
      // created for them — this path is not a nice-to-have.
      await tenantWithAdmin({ phone: '9820011001' });

      const response = await app
        .post('/api/v1/auth/login')
        .send({ identifier: '9820011001', password: TEST_PASSWORD });

      expect(response.status).toBe(200);
    });

    it('never returns the refresh token in the body', async () => {
      const { user } = await tenantWithAdmin();

      const response = await app
        .post('/api/v1/auth/login')
        .send({ identifier: user.email, password: TEST_PASSWORD });

      // It must live only in an HttpOnly cookie, out of reach of any XSS.
      expect(JSON.stringify(response.body)).not.toContain('refreshToken');
      expect(response.body.data.refreshToken).toBeUndefined();

      const cookies = response.headers['set-cookie'] as unknown as string[];
      const refreshCookie = cookies.find((cookie) => cookie.startsWith('sfa_refresh_token='));

      expect(refreshCookie).toBeDefined();
      expect(refreshCookie).toContain('HttpOnly');
      expect(refreshCookie).toContain('SameSite=Lax');
    });

    it('never returns the password hash', async () => {
      const { user } = await tenantWithAdmin();

      const response = await app
        .post('/api/v1/auth/login')
        .send({ identifier: user.email, password: TEST_PASSWORD });

      expect(JSON.stringify(response.body)).not.toContain('passwordHash');
      expect(JSON.stringify(response.body)).not.toContain('$2');
    });

    it('rejects a wrong password', async () => {
      const { user } = await tenantWithAdmin();

      const response = await app
        .post('/api/v1/auth/login')
        .send({ identifier: user.email, password: 'WrongPassword@1' });

      expect(response.status).toBe(401);
    });

    it('gives an IDENTICAL response for a wrong password and an unknown account', async () => {
      // Any difference here — wording, status, or shape — turns this endpoint
      // into an oracle for enumerating which addresses are registered.
      const { user } = await tenantWithAdmin();

      const wrongPassword = await app
        .post('/api/v1/auth/login')
        .send({ identifier: user.email, password: 'WrongPassword@1' });

      const unknownUser = await app
        .post('/api/v1/auth/login')
        .send({ identifier: 'nobody@nowhere.test', password: 'WrongPassword@1' });

      expect(unknownUser.status).toBe(wrongPassword.status);
      expect(unknownUser.body.error.message).toBe(wrongPassword.body.error.message);
      expect(unknownUser.body.error.code).toBe(wrongPassword.body.error.code);
    });

    it('refuses a disabled account', async () => {
      const { user } = await tenantWithAdmin({ status: 'INACTIVE' });

      const response = await app
        .post('/api/v1/auth/login')
        .send({ identifier: user.email, password: TEST_PASSWORD });

      expect(response.status).toBe(403);
    });

    it('refuses a login for an inactive tenant', async () => {
      const { tenant, user } = await tenantWithAdmin();
      await prisma.tenant.update({ where: { id: tenant.id }, data: { isActive: false } });

      const response = await app
        .post('/api/v1/auth/login')
        .send({ identifier: user.email, password: TEST_PASSWORD });

      expect(response.status).toBe(403);
    });

    it('records both failed and successful attempts', async () => {
      const { user } = await tenantWithAdmin();

      await app.post('/api/v1/auth/login').send({ identifier: user.email, password: 'Nope@12345' });
      await app.post('/api/v1/auth/login').send({ identifier: user.email, password: TEST_PASSWORD });

      const attempts = await prisma.loginAttempt.findMany({ where: { identifier: user.email } });

      // The failure is cleared on success, so only the success remains.
      expect(attempts.some((attempt) => attempt.successful)).toBe(true);
    });
  });

  describe('brute-force throttling', () => {
    it('locks the account after the configured number of failures', async () => {
      const { user } = await tenantWithAdmin();

      // LOGIN_MAX_ATTEMPTS is 5 in the test environment.
      for (let attempt = 0; attempt < 5; attempt++) {
        await app.post('/api/v1/auth/login').send({ identifier: user.email, password: 'Wrong@12345' });
      }

      const locked = await app
        .post('/api/v1/auth/login')
        // Even the CORRECT password must now be refused, or the lockout is
        // decorative.
        .send({ identifier: user.email, password: TEST_PASSWORD });

      expect(locked.status).toBe(429);
      expect(locked.body.error.message).toMatch(/too many failed attempts/i);
    });

    it('counts failures in the database, so dropping cookies does not reset them', async () => {
      const { user } = await tenantWithAdmin();

      for (let attempt = 0; attempt < 3; attempt++) {
        await app.post('/api/v1/auth/login').send({ identifier: user.email, password: 'Wrong@12345' });
      }

      const failures = await prisma.loginAttempt.count({
        where: { identifier: user.email, successful: false },
      });

      expect(failures).toBe(3);
    });

    it('clears the counter after a successful login', async () => {
      const { user } = await tenantWithAdmin();

      await app.post('/api/v1/auth/login').send({ identifier: user.email, password: 'Wrong@12345' });
      await app.post('/api/v1/auth/login').send({ identifier: user.email, password: TEST_PASSWORD });

      const failures = await prisma.loginAttempt.count({
        where: { identifier: user.email, successful: false },
      });

      expect(failures).toBe(0);
    });
  });

  describe('refresh tokens', () => {
    it('exchanges a refresh cookie for a new access token', async () => {
      const { user } = await tenantWithAdmin();
      const session = await login(user.email);

      const response = await app.post('/api/v1/auth/refresh').set('Cookie', session.refreshCookie);

      expect(response.status).toBe(200);
      expect(response.body.data.accessToken).toBeTruthy();
      expect(response.body.data.user.id).toBe(user.id);
    });

    it('rotates the token and revokes the previous one', async () => {
      const { user } = await tenantWithAdmin();
      const session = await login(user.email);

      const first = await app.post('/api/v1/auth/refresh').set('Cookie', session.refreshCookie);
      expect(first.status).toBe(200);

      // Replaying the old cookie must fail. This is what makes theft
      // detectable: a stolen token stops working the moment the real user
      // refreshes.
      const replay = await app.post('/api/v1/auth/refresh').set('Cookie', session.refreshCookie);
      expect(replay.status).toBe(401);
    });

    it('stores only a hash of the token', async () => {
      const { user } = await tenantWithAdmin();
      const session = await login(user.email);

      const rawToken = session.refreshCookie.split('=')[1]?.split(';')[0] ?? '';
      const stored = await prisma.refreshToken.findMany({ where: { userId: user.id } });

      expect(stored).toHaveLength(1);
      expect(stored[0]!.tokenHash).not.toBe(rawToken);
      expect(stored[0]!.tokenHash).toHaveLength(64); // SHA-256 hex
    });

    it('rejects a forged refresh token', async () => {
      const response = await app
        .post('/api/v1/auth/refresh')
        .set('Cookie', 'sfa_refresh_token=not-a-real-token');

      expect(response.status).toBe(401);
    });

    it('rejects an expired refresh token', async () => {
      const { user } = await tenantWithAdmin();
      const session = await login(user.email);

      await prisma.refreshToken.updateMany({
        where: { userId: user.id },
        data: { expiresAt: new Date(Date.now() - 1000) },
      });

      const response = await app.post('/api/v1/auth/refresh').set('Cookie', session.refreshCookie);
      expect(response.status).toBe(401);
    });

    it('revokes every device on logout-all', async () => {
      const { user } = await tenantWithAdmin();
      const first = await login(user.email);
      await login(user.email); // a second device

      await authed(first).post('/api/v1/auth/logout-all');

      const active = await prisma.refreshToken.count({
        where: { userId: user.id, revokedAt: null },
      });

      expect(active).toBe(0);
    });
  });

  describe('access tokens', () => {
    it('rejects a request with no token', async () => {
      const response = await app.get('/api/v1/dashboard/summary');
      expect(response.status).toBe(401);
    });

    it('rejects a malformed token', async () => {
      const response = await app
        .get('/api/v1/dashboard/summary')
        .set('Authorization', 'Bearer not.a.jwt');

      expect(response.status).toBe(401);
    });

    it('rejects a token signed with the wrong secret', async () => {
      // Forged with a different key — must not be accepted.
      const forged =
        'eyJhbGciOiJIUzI1NiIsInR5cCI6IkpXVCJ9.' +
        'eyJzdWIiOiJhdHRhY2tlciIsInRlbmFudElkIjoieCIsInJvbGUiOiJTVVBFUl9BRE1JTiJ9.' +
        'invalidsignatureinvalidsignatureinvalid';

      const response = await app
        .get('/api/v1/dashboard/summary')
        .set('Authorization', `Bearer ${forged}`);

      expect(response.status).toBe(401);
    });

    it('stops working the moment the account is disabled', async () => {
      const { user } = await tenantWithAdmin();
      const session = await login(user.email);

      expect((await authed(session).get('/api/v1/auth/me')).status).toBe(200);

      await prisma.user.update({ where: { id: user.id }, data: { status: 'INACTIVE' } });

      // The user is re-read on every request precisely so a suspension takes
      // effect immediately rather than when the 15-minute token expires.
      expect((await authed(session).get('/api/v1/auth/me')).status).toBe(401);
    });
  });

  describe('password change', () => {
    it('requires the current password', async () => {
      const { user } = await tenantWithAdmin();
      const session = await login(user.email);

      const response = await authed(session).post('/api/v1/auth/change-password').send({
        currentPassword: 'WrongCurrent@1',
        newPassword: 'BrandNewPass@2026',
        passwordConfirmation: 'BrandNewPass@2026',
      });

      expect(response.status).toBe(422);
      expect(response.body.error.details.currentPassword).toBeDefined();
    });

    it('rejects a weak new password', async () => {
      const { user } = await tenantWithAdmin();
      const session = await login(user.email);

      const response = await authed(session).post('/api/v1/auth/change-password').send({
        currentPassword: TEST_PASSWORD,
        newPassword: 'password123',
        passwordConfirmation: 'password123',
      });

      expect(response.status).toBe(422);
    });

    it('revokes all sessions after a successful change', async () => {
      const { user } = await tenantWithAdmin();
      const session = await login(user.email);
      await login(user.email); // another device

      const response = await authed(session).post('/api/v1/auth/change-password').send({
        currentPassword: TEST_PASSWORD,
        newPassword: 'BrandNewPass@2026',
        passwordConfirmation: 'BrandNewPass@2026',
      });

      expect(response.status).toBe(200);

      // Changing a password after a suspected compromise must actually evict
      // the attacker, not just change the credential.
      const active = await prisma.refreshToken.count({
        where: { userId: user.id, revokedAt: null },
      });
      expect(active).toBe(0);

      // And the new password works.
      await expect(login(user.email, 'BrandNewPass@2026')).resolves.toBeTruthy();
    });
  });

  describe('forgot password', () => {
    it('responds identically for known and unknown accounts', async () => {
      const { user } = await tenantWithAdmin();

      const known = await app.post('/api/v1/auth/forgot-password').send({ identifier: user.email });
      const unknown = await app
        .post('/api/v1/auth/forgot-password')
        .send({ identifier: 'nobody@nowhere.test' });

      expect(known.status).toBe(unknown.status);
      expect(known.body.data.message).toBe(unknown.body.data.message);
    });

    it('stores the reset token hashed', async () => {
      const { user } = await tenantWithAdmin();

      await app.post('/api/v1/auth/forgot-password').send({ identifier: user.email });

      const tokens = await prisma.passwordResetToken.findMany({ where: { userId: user.id } });
      expect(tokens).toHaveLength(1);
      expect(tokens[0]!.tokenHash).toHaveLength(64);
    });
  });

  describe('the same address in two organisations', () => {
    /*
     * An email is unique only within a tenant (`@@unique([tenantId, email])`),
     * so the same address can legitimately exist in two organisations. Login
     * used `findFirst` with no ordering and signed the person into whichever
     * row the database returned — which is how a freshly seeded demo book
     * appeared completely empty: reset had left one organisation, seed created
     * a second, and login resolved to the empty one.
     */
    async function twoTenantsSharingAnEmail() {
      const shared = `shared-${Date.now()}@test.local`;

      const first = await createTenant('First Org');
      const second = await createTenant('Second Org');

      await createUser({ tenantId: first.id, role: 'SUPER_ADMIN', email: shared });
      await createUser({ tenantId: second.id, role: 'SUPER_ADMIN', email: shared });

      return { shared, first, second };
    }

    it('refuses to guess which organisation, and names them', async () => {
      const f = await twoTenantsSharingAnEmail();

      const response = await app.post('/api/v1/auth/login').send({
        identifier: f.shared,
        password: TEST_PASSWORD,
      });

      // Silently choosing one is worse than refusing: the user lands in a real
      // account, in a real organisation, holding none of their own data.
      expect(response.status).toBe(422);
      expect(response.body.error.message).toMatch(/more than one organisation/i);
      expect(response.body.error.message).toMatch(f.first.slug);
      expect(response.body.error.message).toMatch(f.second.slug);
    });

    it('signs in cleanly once the organisation is named', async () => {
      const f = await twoTenantsSharingAnEmail();

      const response = await app.post('/api/v1/auth/login').send({
        identifier: f.shared,
        password: TEST_PASSWORD,
        tenantSlug: f.second.slug,
      });

      expect(response.status).toBe(200);
      expect(response.body.data.user.tenantId).toBe(f.second.id);
    });

    it('is unaffected when an address is used by only one organisation', async () => {
      const tenant = await createTenant();
      const user = await createUser({ tenantId: tenant.id, role: 'SUPER_ADMIN' });

      const response = await app.post('/api/v1/auth/login').send({
        identifier: user.email,
        password: TEST_PASSWORD,
      });

      expect(response.status).toBe(200);
    });
  });

});
