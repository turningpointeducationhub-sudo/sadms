import type { AuthUser, UserRole } from '@sfa/shared';
import type { NextFunction, Request, RequestHandler, Response } from 'express';
import { prisma, runWithContext } from '../db/prisma';
import { ForbiddenError, UnauthorizedError } from '../lib/errors';
import { verifyAccessToken } from '../lib/jwt';
import { logger } from '../lib/logger';

/**
 * Authenticate the request and open a tenant-scoped context.
 *
 * The user is re-read from the database on every request rather than trusted
 * from the token. It costs one indexed lookup and it means a suspended or
 * deleted account loses access on its very next request, instead of keeping
 * full privileges until its 15-minute token happens to expire.
 */
export const authenticate: RequestHandler = (req, res, next) => {
  void (async () => {
    try {
      const header = req.headers.authorization;

      if (!header?.startsWith('Bearer ')) {
        throw new UnauthorizedError('Authentication is required.');
      }

      const claims = verifyAccessToken(header.slice(7).trim());

      const user = await prisma.user.findFirst({
        where: { id: claims.sub, tenantId: claims.tenantId, deletedAt: null },
        select: {
          id: true, tenantId: true, name: true, email: true, phone: true,
          role: true, status: true, avatarUrl: true, mustChangePassword: true,
          salesExecutive: { select: { id: true } },
          retailer: { select: { id: true } },
          tenant: { select: { isActive: true } },
        },
      });

      if (!user) {
        throw new UnauthorizedError('Your account no longer exists.');
      }
      if (user.status !== 'ACTIVE') {
        throw new UnauthorizedError('Your account has been disabled. Contact your administrator.');
      }
      if (!user.tenant.isActive) {
        throw new UnauthorizedError('This organisation account is inactive.');
      }

      const auth: AuthUser = {
        id: user.id,
        tenantId: user.tenantId,
        name: user.name,
        email: user.email,
        phone: user.phone,
        role: user.role as UserRole,
        status: user.status,
        avatarUrl: user.avatarUrl,
        mustChangePassword: user.mustChangePassword,
        salesExecutiveId: user.salesExecutive?.id ?? null,
        retailerId: user.retailer?.id ?? null,
      };

      req.auth = auth;

      // Everything downstream now runs inside a tenant-scoped context, so the
      // Prisma extension can enforce isolation automatically.
      runWithContext(
        { tenantId: auth.tenantId, userId: auth.id, role: auth.role },
        () => next(),
      );
    } catch (error) {
      next(error);
    }
  })();
};

/**
 * Restrict a route to specific roles.
 *
 * Applied in the route table so the authorisation for a URL is visible
 * alongside it rather than buried in a controller.
 */
export function requireRole(...roles: UserRole[]): RequestHandler {
  return (req: Request, _res: Response, next: NextFunction) => {
    if (!req.auth) return next(new UnauthorizedError());

    if (!roles.includes(req.auth.role)) {
      logger.warn(
        { userId: req.auth.id, has: req.auth.role, required: roles, path: req.path },
        'Role check failed',
      );

      return next(new ForbiddenError('Your role does not have access to this resource.'));
    }

    next();
  };
}

export const requireAdmin = requireRole('SUPER_ADMIN');
export const requireStaff = requireRole('SUPER_ADMIN', 'SALES_EXECUTIVE');

/**
 * Force a password change before anything else is reachable.
 *
 * Applies after an administrative reset: until the temporary password is
 * replaced, the account can only call the change-password endpoint.
 */
export const blockIfPasswordChangeRequired: RequestHandler = (req, _res, next) => {
  if (req.auth?.mustChangePassword && !req.path.startsWith('/auth/')) {
    return next(new ForbiddenError('You must change your password before continuing.'));
  }

  next();
};

/** The authenticated user, or a 401 — avoids `req.auth!` at every call site. */
export function currentUser(req: Request): AuthUser {
  if (!req.auth) throw new UnauthorizedError();

  return req.auth;
}
