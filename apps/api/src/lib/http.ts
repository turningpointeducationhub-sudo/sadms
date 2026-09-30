import type { PaginationMeta } from '@sfa/shared';
import type { NextFunction, Request, RequestHandler, Response } from 'express';
import { serialize } from './serialize';

/**
 * Response helpers.
 *
 * Every endpoint returns the same envelope — { success, data, meta } or
 * { success, error } — so the client has exactly one shape to handle rather
 * than a different one per route.
 */

export function ok<T>(res: Response, data: T, status = 200): Response {
  return res.status(status).json({ success: true, data: serialize(data) });
}

export function created<T>(res: Response, data: T): Response {
  return ok(res, data, 201);
}

export function noContent(res: Response): Response {
  return res.status(204).send();
}

export function paginated<T>(res: Response, items: T[], meta: PaginationMeta): Response {
  return res.status(200).json({ success: true, data: serialize(items), meta });
}

/**
 * Wraps an async handler so a rejected promise reaches Express's error
 * middleware. Without it, an async throw becomes an unhandled rejection and
 * the request simply hangs until it times out.
 */
export function asyncHandler(
  handler: (req: Request, res: Response, next: NextFunction) => Promise<unknown>,
): RequestHandler {
  return (req, res, next) => {
    Promise.resolve(handler(req, res, next)).catch(next);
  };
}
