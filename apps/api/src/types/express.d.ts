import type { AuthUser } from '@sfa/shared';

/**
 * Request augmentation.
 *
 * `auth` is populated by the authenticate middleware. It is optional on the
 * type so that forgetting the middleware is a compile error at the point of
 * use rather than a runtime crash.
 */
declare global {
  namespace Express {
    interface Request {
      auth?: AuthUser;
      requestId?: string;
    }
  }
}

export {};
