import type { RequestHandler } from 'express';
import type { AnyZodObject, ZodTypeAny } from 'zod';

/**
 * Zod request validation.
 *
 * The parsed result replaces req.body / req.query / req.params, so handlers
 * receive typed, coerced, stripped data. Anything not declared in the schema
 * is dropped — which is what makes mass assignment impossible: an extra
 * `role: "SUPER_ADMIN"` in the payload never reaches the service layer.
 */

export function validateBody(schema: ZodTypeAny): RequestHandler {
  return (req, _res, next) => {
    const result = schema.safeParse(req.body);
    if (!result.success) return next(result.error);

    req.body = result.data;
    next();
  };
}

export function validateQuery(schema: ZodTypeAny): RequestHandler {
  return (req, _res, next) => {
    const result = schema.safeParse(req.query);
    if (!result.success) return next(result.error);

    // Express 5 makes req.query a getter; assign via defineProperty so this
    // works on both Express 4 and 5.
    Object.defineProperty(req, 'query', { value: result.data, writable: true, configurable: true });
    next();
  };
}

export function validateParams(schema: AnyZodObject): RequestHandler {
  return (req, _res, next) => {
    const result = schema.safeParse(req.params);
    if (!result.success) return next(result.error);

    Object.defineProperty(req, 'params', { value: result.data, writable: true, configurable: true });
    next();
  };
}
