import type { AuthUser, JwtPayload, UserRole } from '@sfa/shared';
import crypto from 'node:crypto';
import { env } from '../../config/env';
import { prisma } from '../../db/prisma';
import { BusinessRuleError, ForbiddenError, TooManyRequestsError, UnauthorizedError, ValidationError } from '../../lib/errors';
import {
  accessTokenTtlSeconds,
  generateRefreshToken,
  hashToken,
  refreshTokenTtlSeconds,
  signAccessToken,
} from '../../lib/jwt';
import { logger, redact } from '../../lib/logger';
import { checkPasswordStrength, dummyHash, hashPassword, needsRehash, verifyPassword } from '../../lib/password';
import { isEmail, normaliseIdentifier } from './auth.schemas';

/**
 * Authentication.
 *
 * The login path is written to give an attacker as little as possible:
 *   - identical error text for "no such user" and "wrong password"
 *   - a dummy bcrypt comparison when the user does not exist, so response
 *     time does not reveal which emails are registered
 *   - failure counters per account AND per IP, held in the database so
 *     dropping the session cookie does not reset them
 */

export interface LoginContext {
  ipAddress: string;
  userAgent?: string;
}

export interface LoginResult {
  user: AuthUser;
  accessToken: string;
  refreshToken: string;
  expiresIn: number;
}

// ---------------------------------------------------------------------
// Throttling
// ---------------------------------------------------------------------

function windowStart(): Date {
  return new Date(Date.now() - env.LOGIN_WINDOW_MINUTES * 60_000);
}

async function assertNotLocked(identifier: string, ipAddress: string): Promise<void> {
  const since = windowStart();

  const [byIdentifier, byIp] = await Promise.all([
    prisma.loginAttempt.count({
      where: { identifier, successful: false, attemptedAt: { gte: since } },
    }),
    prisma.loginAttempt.count({
      where: { ipAddress, successful: false, attemptedAt: { gte: since } },
    }),
  ]);

  // The per-IP allowance is deliberately looser: a whole distributor office
  // often shares one public IP, and locking them all out over one careless
  // typist would be worse than the attack it prevents.
  const locked = byIdentifier >= env.LOGIN_MAX_ATTEMPTS || byIp >= env.LOGIN_MAX_ATTEMPTS * 6;

  if (!locked) return;

  const oldest = await prisma.loginAttempt.findFirst({
    where: {
      successful: false,
      attemptedAt: { gte: since },
      OR: [{ identifier }, { ipAddress }],
    },
    orderBy: { attemptedAt: 'asc' },
    select: { attemptedAt: true },
  });

  const retryAfter = oldest
    ? Math.max(
        1,
        Math.ceil((oldest.attemptedAt.getTime() + env.LOGIN_WINDOW_MINUTES * 60_000 - Date.now()) / 1000),
      )
    : 60;

  logger.warn({ identifier: redact(identifier), ipAddress }, 'Login blocked by throttle');

  throw new TooManyRequestsError(
    `Too many failed attempts. Please try again in ${Math.ceil(retryAfter / 60)} minute(s).`,
    retryAfter,
  );
}

async function recordAttempt(
  identifier: string,
  context: LoginContext,
  successful: boolean,
): Promise<void> {
  await prisma.loginAttempt.create({
    data: {
      identifier,
      ipAddress: context.ipAddress,
      userAgent: context.userAgent?.slice(0, 255) ?? null,
      successful,
    },
  });

  // Opportunistic housekeeping so the table stays bounded without a cron job.
  if (Math.random() < 0.01) {
    await prisma.loginAttempt
      .deleteMany({ where: { attemptedAt: { lt: new Date(Date.now() - 30 * 86_400_000) } } })
      .catch(() => undefined);
  }
}

// ---------------------------------------------------------------------
// Login
// ---------------------------------------------------------------------

export async function login(
  rawIdentifier: string,
  password: string,
  context: LoginContext,
  tenantSlug?: string,
): Promise<LoginResult> {
  const identifier = normaliseIdentifier(rawIdentifier);

  await assertNotLocked(identifier, context.ipAddress);

  /*
   * No tenant context exists yet, so this query runs unscoped by design — it is
   * how we discover which tenant the user belongs to.
   *
   * findMany rather than findFirst, because an email is unique only *within* a
   * tenant (`@@unique([tenantId, email])`). The same address can legitimately
   * exist in two organisations, and `findFirst` silently returned whichever the
   * database happened to hand back — signing the person into an arbitrary one
   * of their organisations, with no indication it had chosen. Ambiguity has to
   * be answered, not guessed at.
   */
  const candidates = await prisma.user.findMany({
    where: {
      deletedAt: null,
      ...(isEmail(rawIdentifier) ? { email: identifier } : { phone: identifier }),
      ...(tenantSlug ? { tenant: { slug: tenantSlug } } : {}),
    },
    include: {
      tenant: { select: { id: true, isActive: true, name: true, slug: true } },
      salesExecutive: { select: { id: true, isActive: true } },
      retailer: { select: { id: true, isActive: true, allowDirectOrdering: true } },
    },
    orderBy: { createdAt: 'asc' },
  });

  if (candidates.length > 1) {
    await recordAttempt(identifier, context, false);

    throw new BusinessRuleError(
      'tenantSlug',
      'This sign-in is registered with more than one organisation. ' +
        `Add the organisation to your request: ${candidates.map((c) => c.tenant.slug).join(', ')}.`,
    );
  }

  const user = candidates[0] ?? null;

  // Always run a bcrypt comparison, even with no user, so a missing account
  // and a wrong password take the same amount of time.
  const passwordMatches = await verifyPassword(password, user?.passwordHash ?? (await dummyHash()));

  if (!user || !passwordMatches) {
    await recordAttempt(identifier, context, false);
    throw new UnauthorizedError('The credentials you entered are incorrect.');
  }

  if (user.status !== 'ACTIVE') {
    await recordAttempt(identifier, context, false);
    throw new ForbiddenError('This account has been disabled. Please contact your administrator.');
  }

  if (!user.tenant.isActive) {
    await recordAttempt(identifier, context, false);
    throw new ForbiddenError('This organisation account is inactive.');
  }

  // A retailer login is only valid while direct ordering is switched on —
  // disabling it must actually revoke portal access, not just hide a menu.
  if (user.role === 'RETAILER' && !user.retailer?.allowDirectOrdering) {
    await recordAttempt(identifier, context, false);
    throw new ForbiddenError('Online ordering is not enabled for your account.');
  }

  if (user.role === 'SALES_EXECUTIVE' && user.salesExecutive && !user.salesExecutive.isActive) {
    await recordAttempt(identifier, context, false);
    throw new ForbiddenError('Your account is no longer active.');
  }

  // Transparently upgrade the stored hash if the cost factor has changed.
  if (needsRehash(user.passwordHash)) {
    await prisma.user.update({
      where: { id: user.id },
      data: { passwordHash: await hashPassword(password) },
    });
  }

  await Promise.all([
    recordAttempt(identifier, context, true),
    prisma.user.update({ where: { id: user.id }, data: { lastLoginAt: new Date() } }),
    // Clear this account's failures so a successful login resets the counter.
    prisma.loginAttempt.deleteMany({ where: { identifier, successful: false } }),
  ]);

  const authUser = toAuthUser(user);
  const tokens = await issueTokens(authUser, context);

  logger.info({ userId: user.id, role: user.role, tenantId: user.tenantId }, 'User logged in');

  return { user: authUser, ...tokens };
}

// ---------------------------------------------------------------------
// Tokens
// ---------------------------------------------------------------------

async function issueTokens(
  user: AuthUser,
  context: LoginContext,
): Promise<{ accessToken: string; refreshToken: string; expiresIn: number }> {
  const payload: JwtPayload = {
    sub: user.id,
    tenantId: user.tenantId,
    role: user.role,
    salesExecutiveId: user.salesExecutiveId ?? null,
    retailerId: user.retailerId ?? null,
  };

  const { token, tokenHash } = generateRefreshToken();

  await prisma.refreshToken.create({
    data: {
      userId: user.id,
      tokenHash,
      userAgent: context.userAgent?.slice(0, 255) ?? null,
      ipAddress: context.ipAddress,
      expiresAt: new Date(Date.now() + refreshTokenTtlSeconds * 1000),
    },
  });

  return {
    accessToken: signAccessToken(payload),
    refreshToken: token,
    expiresIn: accessTokenTtlSeconds,
  };
}

/**
 * Refresh with rotation: the presented token is revoked and a new one issued.
 *
 * Rotation is what makes theft detectable — if a stolen token is replayed
 * after the real user has already refreshed, it is already revoked and the
 * attempt fails.
 */
export async function refresh(
  presentedToken: string,
  context: LoginContext,
): Promise<LoginResult> {
  const stored = await prisma.refreshToken.findUnique({
    where: { tokenHash: hashToken(presentedToken) },
    include: {
      user: {
        include: {
          tenant: { select: { isActive: true } },
          salesExecutive: { select: { id: true } },
          retailer: { select: { id: true } },
        },
      },
    },
  });

  if (!stored || stored.revokedAt || stored.expiresAt < new Date()) {
    throw new UnauthorizedError('Your session has expired. Please sign in again.');
  }

  if (stored.user.status !== 'ACTIVE' || stored.user.deletedAt || !stored.user.tenant.isActive) {
    throw new UnauthorizedError('Your account is no longer active.');
  }

  await prisma.refreshToken.update({
    where: { id: stored.id },
    data: { revokedAt: new Date() },
  });

  const authUser = toAuthUser(stored.user);
  const tokens = await issueTokens(authUser, context);

  return { user: authUser, ...tokens };
}

export async function logout(presentedToken: string | undefined, userId?: string): Promise<void> {
  if (presentedToken) {
    await prisma.refreshToken.updateMany({
      where: { tokenHash: hashToken(presentedToken), revokedAt: null },
      data: { revokedAt: new Date() },
    });
  } else if (userId) {
    await prisma.refreshToken.updateMany({
      where: { userId, revokedAt: null },
      data: { revokedAt: new Date() },
    });
  }
}

export async function logoutAllDevices(userId: string): Promise<void> {
  await prisma.refreshToken.updateMany({
    where: { userId, revokedAt: null },
    data: { revokedAt: new Date() },
  });
}

// ---------------------------------------------------------------------
// Passwords
// ---------------------------------------------------------------------

export async function changePassword(
  userId: string,
  currentPassword: string,
  newPassword: string,
): Promise<void> {
  const user = await prisma.user.findUnique({ where: { id: userId } });
  if (!user) throw new UnauthorizedError();

  // Re-verify the current password. An unattended open session must not be
  // enough to take permanent ownership of the account.
  if (!(await verifyPassword(currentPassword, user.passwordHash))) {
    throw new ValidationError({ currentPassword: ['Your current password is incorrect.'] });
  }

  const strength = checkPasswordStrength(newPassword, [user.name, user.email, user.phone ?? '']);
  if (!strength.valid) {
    throw new ValidationError({ newPassword: strength.errors });
  }

  await prisma.$transaction([
    prisma.user.update({
      where: { id: userId },
      data: { passwordHash: await hashPassword(newPassword), mustChangePassword: false },
    }),
    // Changing a password invalidates every other session, which is the whole
    // point of changing it after a suspected compromise.
    prisma.refreshToken.updateMany({
      where: { userId, revokedAt: null },
      data: { revokedAt: new Date() },
    }),
  ]);

  logger.info({ userId }, 'Password changed');
}

/**
 * Begin a password reset.
 *
 * Always resolves successfully, whether or not the account exists — a
 * different response would turn this endpoint into an account-enumeration
 * oracle. The token is returned to the caller only in development, where
 * there is no mail transport configured.
 */
export async function requestPasswordReset(
  rawIdentifier: string,
): Promise<{ token?: string }> {
  const identifier = normaliseIdentifier(rawIdentifier);

  const user = await prisma.user.findFirst({
    where: {
      deletedAt: null,
      status: 'ACTIVE',
      ...(isEmail(rawIdentifier) ? { email: identifier } : { phone: identifier }),
    },
  });

  if (!user) {
    logger.info({ identifier: redact(identifier) }, 'Password reset requested for unknown account');

    return {};
  }

  const token = crypto.randomBytes(32).toString('base64url');

  await prisma.$transaction([
    // Invalidate any outstanding tokens so only the newest link works.
    prisma.passwordResetToken.updateMany({
      where: { userId: user.id, usedAt: null },
      data: { usedAt: new Date() },
    }),
    prisma.passwordResetToken.create({
      data: {
        userId: user.id,
        tokenHash: hashToken(token),
        expiresAt: new Date(Date.now() + 60 * 60_000),
      },
    }),
  ]);

  logger.info({ userId: user.id }, 'Password reset token issued');

  // TODO: dispatch by email/SMS once a transport is configured.
  return { token: env.NODE_ENV === 'development' ? token : undefined };
}

export async function resetPassword(token: string, newPassword: string): Promise<void> {
  const record = await prisma.passwordResetToken.findUnique({
    where: { tokenHash: hashToken(token) },
    include: { user: true },
  });

  if (!record || record.usedAt || record.expiresAt < new Date()) {
    throw new ValidationError({ token: ['This reset link is invalid or has expired.'] });
  }

  const strength = checkPasswordStrength(newPassword, [
    record.user.name,
    record.user.email,
    record.user.phone ?? '',
  ]);

  if (!strength.valid) {
    throw new ValidationError({ newPassword: strength.errors });
  }

  await prisma.$transaction([
    prisma.user.update({
      where: { id: record.userId },
      data: { passwordHash: await hashPassword(newPassword), mustChangePassword: false },
    }),
    prisma.passwordResetToken.update({
      where: { id: record.id },
      data: { usedAt: new Date() },
    }),
    prisma.refreshToken.updateMany({
      where: { userId: record.userId, revokedAt: null },
      data: { revokedAt: new Date() },
    }),
  ]);

  logger.info({ userId: record.userId }, 'Password reset completed');
}

// ---------------------------------------------------------------------

interface UserWithRelations {
  id: string;
  tenantId: string;
  name: string;
  email: string;
  phone: string | null;
  role: string;
  status: string;
  avatarUrl: string | null;
  mustChangePassword: boolean;
  salesExecutive?: { id: string } | null;
  retailer?: { id: string } | null;
}

function toAuthUser(user: UserWithRelations): AuthUser {
  return {
    id: user.id,
    tenantId: user.tenantId,
    name: user.name,
    email: user.email,
    phone: user.phone,
    role: user.role as UserRole,
    status: user.status as AuthUser['status'],
    avatarUrl: user.avatarUrl,
    mustChangePassword: user.mustChangePassword,
    salesExecutiveId: user.salesExecutive?.id ?? null,
    retailerId: user.retailer?.id ?? null,
  };
}
