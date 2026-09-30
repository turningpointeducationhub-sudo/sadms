import rateLimit from 'express-rate-limit';
import { isTest } from '../config/env';

/**
 * Rate limiting.
 *
 * The in-memory store is correct for a single process. Behind more than one
 * instance, swap in a Redis store — otherwise each process keeps its own
 * counter and the effective limit multiplies by the instance count.
 */

const skip = () => isTest;

/** Broad limit on the whole API — a backstop against runaway clients. */
export const generalLimiter = rateLimit({
  windowMs: 60_000,
  limit: 300,
  standardHeaders: 'draft-7',
  legacyHeaders: false,
  skip,
  message: {
    success: false,
    error: { code: 'TOO_MANY_REQUESTS', message: 'Too many requests. Please slow down.' },
  },
});

/**
 * Login and password-reset are limited hard and by IP.
 *
 * This complements the per-account lockout in the auth service: the account
 * counter stops someone grinding one user, this stops a spray across many
 * usernames from a single source.
 */
export const authLimiter = rateLimit({
  windowMs: 15 * 60_000,
  limit: 20,
  standardHeaders: 'draft-7',
  legacyHeaders: false,
  skipSuccessfulRequests: true,
  skip,
  message: {
    success: false,
    error: {
      code: 'TOO_MANY_REQUESTS',
      message: 'Too many authentication attempts. Please try again in a few minutes.',
    },
  },
});

/** Report and export endpoints are expensive; keep them from being hammered. */
export const exportLimiter = rateLimit({
  windowMs: 60_000,
  limit: 10,
  standardHeaders: 'draft-7',
  legacyHeaders: false,
  skip,
  message: {
    success: false,
    error: { code: 'TOO_MANY_REQUESTS', message: 'Too many exports. Please wait a moment.' },
  },
});
