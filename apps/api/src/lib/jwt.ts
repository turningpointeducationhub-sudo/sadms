import type { JwtPayload, UserRole } from '@sfa/shared';
import crypto from 'node:crypto';
import jwt, { type SignOptions } from 'jsonwebtoken';
import { env } from '../config/env';
import { UnauthorizedError } from './errors';

/**
 * Token strategy: a short-lived access token plus a long-lived, rotating
 * refresh token.
 *
 * The access token is held in memory by the SPA and never written to
 * localStorage, so an XSS payload cannot simply read it out. The refresh
 * token is an HttpOnly cookie, so JavaScript cannot touch it at all, and only
 * its SHA-256 hash is stored server-side — a database leak therefore does not
 * hand over usable sessions.
 */

export interface AccessTokenClaims extends JwtPayload {
  iat?: number;
  exp?: number;
}

export function signAccessToken(payload: JwtPayload): string {
  return jwt.sign(payload, env.JWT_ACCESS_SECRET, {
    expiresIn: env.JWT_ACCESS_EXPIRES_IN,
    issuer: 'sfa-oms',
    audience: 'sfa-oms-client',
  } as SignOptions);
}

export function verifyAccessToken(token: string): AccessTokenClaims {
  try {
    return jwt.verify(token, env.JWT_ACCESS_SECRET, {
      issuer: 'sfa-oms',
      audience: 'sfa-oms-client',
    }) as AccessTokenClaims;
  } catch (error) {
    if (error instanceof jwt.TokenExpiredError) {
      throw new UnauthorizedError('Your session has expired. Please sign in again.');
    }
    throw new UnauthorizedError('Invalid authentication token.');
  }
}

/**
 * Refresh tokens are opaque random strings, not JWTs.
 *
 * A JWT refresh token cannot be revoked before it expires without a
 * blocklist; an opaque token backed by a database row can be revoked
 * instantly, which is what "sign out all devices" actually requires.
 */
export function generateRefreshToken(): { token: string; tokenHash: string } {
  const token = crypto.randomBytes(48).toString('base64url');

  return { token, tokenHash: hashToken(token) };
}

export function hashToken(token: string): string {
  return crypto.createHash('sha256').update(token).digest('hex');
}

/** Parse "15m" / "7d" / "3600" into seconds. */
export function parseDuration(duration: string): number {
  const match = /^(\d+)([smhd])?$/.exec(duration.trim());
  if (!match) return 900;

  const value = Number(match[1]);
  const multiplier = { s: 1, m: 60, h: 3600, d: 86400 }[match[2] ?? 's'] ?? 1;

  return value * multiplier;
}

export const accessTokenTtlSeconds = parseDuration(env.JWT_ACCESS_EXPIRES_IN);
export const refreshTokenTtlSeconds = parseDuration(env.JWT_REFRESH_EXPIRES_IN);

export const REFRESH_COOKIE_NAME = 'sfa_refresh_token';

export function refreshCookieOptions(isSecure: boolean) {
  return {
    httpOnly: true,
    secure: isSecure,
    sameSite: 'lax' as const,
    // Scoped to the auth routes so the token is not sent on every API call,
    // shrinking its exposure surface.
    path: '/api/v1/auth',
    maxAge: refreshTokenTtlSeconds * 1000,
  };
}

export type { UserRole };
