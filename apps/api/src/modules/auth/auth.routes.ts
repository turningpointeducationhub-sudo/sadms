import { Router } from 'express';
import { isProduction } from '../../config/env';
import { asyncHandler, noContent, ok } from '../../lib/http';
import { REFRESH_COOKIE_NAME, refreshCookieOptions } from '../../lib/jwt';
import { UnauthorizedError } from '../../lib/errors';
import { authenticate, currentUser } from '../../middleware/auth';
import { authLimiter } from '../../middleware/rateLimit';
import { validateBody } from '../../middleware/validate';
import {
  changePasswordSchema,
  forgotPasswordSchema,
  loginSchema,
  resetPasswordSchema,
} from './auth.schemas';
import * as authService from './auth.service';

const router = Router();

function requestContext(req: Parameters<typeof authenticate>[0]) {
  return { ipAddress: req.ip ?? '0.0.0.0', userAgent: req.get('user-agent') ?? undefined };
}

/**
 * POST /auth/login
 *
 * The refresh token is set as an HttpOnly cookie and is never returned in the
 * body — JavaScript must not be able to read it, or an XSS payload could
 * exfiltrate a 30-day session. The short-lived access token goes in the body
 * for the SPA to hold in memory only.
 */
router.post(
  '/login',
  authLimiter,
  validateBody(loginSchema),
  asyncHandler(async (req, res) => {
    const { identifier, password, tenantSlug } = req.body;

    const result = await authService.login(identifier, password, requestContext(req), tenantSlug);

    res.cookie(REFRESH_COOKIE_NAME, result.refreshToken, refreshCookieOptions(isProduction));

    return ok(res, {
      user: result.user,
      accessToken: result.accessToken,
      expiresIn: result.expiresIn,
    });
  }),
);

/** POST /auth/refresh — rotates the refresh token and mints a new access token. */
router.post(
  '/refresh',
  authLimiter,
  asyncHandler(async (req, res) => {
    const token = req.cookies?.[REFRESH_COOKIE_NAME] ?? req.body?.refreshToken;

    if (!token) throw new UnauthorizedError('No active session.');

    const result = await authService.refresh(token, requestContext(req));

    res.cookie(REFRESH_COOKIE_NAME, result.refreshToken, refreshCookieOptions(isProduction));

    return ok(res, {
      user: result.user,
      accessToken: result.accessToken,
      expiresIn: result.expiresIn,
    });
  }),
);

router.post(
  '/logout',
  asyncHandler(async (req, res) => {
    await authService.logout(req.cookies?.[REFRESH_COOKIE_NAME]);

    res.clearCookie(REFRESH_COOKIE_NAME, { path: '/api/v1/auth' });

    return noContent(res);
  }),
);

router.post(
  '/logout-all',
  authenticate,
  asyncHandler(async (req, res) => {
    await authService.logoutAllDevices(currentUser(req).id);

    res.clearCookie(REFRESH_COOKIE_NAME, { path: '/api/v1/auth' });

    return noContent(res);
  }),
);

/** GET /auth/me — used on app boot to restore the session. */
router.get(
  '/me',
  authenticate,
  asyncHandler(async (req, res) => ok(res, currentUser(req))),
);

router.post(
  '/change-password',
  authenticate,
  validateBody(changePasswordSchema),
  asyncHandler(async (req, res) => {
    await authService.changePassword(
      currentUser(req).id,
      req.body.currentPassword,
      req.body.newPassword,
    );

    // Every other session was just revoked, including this browser's refresh
    // token, so clear the cookie rather than leave a dead one behind.
    res.clearCookie(REFRESH_COOKIE_NAME, { path: '/api/v1/auth' });

    return ok(res, { message: 'Your password has been updated. Please sign in again.' });
  }),
);

/**
 * POST /auth/forgot-password
 *
 * Always returns the same response whether or not the account exists —
 * otherwise this endpoint becomes a way to enumerate valid accounts.
 */
router.post(
  '/forgot-password',
  authLimiter,
  validateBody(forgotPasswordSchema),
  asyncHandler(async (req, res) => {
    const result = await authService.requestPasswordReset(req.body.identifier);

    return ok(res, {
      message: 'If an account matches those details, a reset link has been sent.',
      // Development only: there is no mail transport wired up yet, so the
      // token is surfaced to make the flow testable.
      ...(result.token ? { devToken: result.token } : {}),
    });
  }),
);

router.post(
  '/reset-password',
  authLimiter,
  validateBody(resetPasswordSchema),
  asyncHandler(async (req, res) => {
    await authService.resetPassword(req.body.token, req.body.newPassword);

    return ok(res, { message: 'Your password has been reset. You can now sign in.' });
  }),
);

export default router;
