import { Prisma } from '@prisma/client';
import type { ErrorRequestHandler, RequestHandler } from 'express';
import { ZodError } from 'zod';
import { isProduction } from '../config/env';
import { AppError, NotFoundError } from '../lib/errors';
import { logger } from '../lib/logger';

/**
 * Turn a Zod message into something a person can act on.
 *
 * `z.coerce.number()` on a missing or blank field produces "Expected number,
 * received nan" — technically accurate and useless at a data-entry screen. A
 * user who leaves a price box empty is told about NaN rather than that the
 * field is required, and blank is exactly what an empty HTML number input
 * submits.
 *
 * Applied centrally so every coerced field in the API benefits, rather than
 * each schema having to remember its own `invalid_type_error`.
 */
function humaniseIssue(field: string, message: string): string {
  if (!/received nan/i.test(message)) return message;

  // "distributorPrice" -> "Distributor price"; "items.0.quantity" -> "Quantity".
  const label = (field.split('.').pop() ?? field)
    .replace(/([a-z0-9])([A-Z])/g, '$1 $2')
    .toLowerCase()
    .replace(/^./, (character) => character.toUpperCase());

  return `${label} is required and must be a number.`;
}

/** 404 for anything that fell through the router. */
export const notFoundHandler: RequestHandler = (req, _res, next) => {
  next(new NotFoundError(`Route ${req.method} ${req.path}`));
};

/**
 * Central error handler.
 *
 * Turns every failure into the same JSON envelope. Nothing internal is
 * returned in production: a Prisma error message names tables and columns,
 * which hands an attacker a free schema dump.
 */
export const errorHandler: ErrorRequestHandler = (error, req, res, _next) => {
  // ---- Validation ---------------------------------------------------
  if (error instanceof ZodError) {
    const details: Record<string, string[]> = {};

    for (const issue of error.issues) {
      const field = issue.path.join('.') || '_';
      (details[field] ??= []).push(humaniseIssue(field, issue.message));
    }

    return res.status(422).json({
      success: false,
      error: { code: 'VALIDATION_ERROR', message: 'The submitted data is invalid.', details },
    });
  }

  // ---- Known application errors --------------------------------------
  if (error instanceof AppError) {
    if (!error.isOperational) {
      logger.error({ err: error, path: req.path, userId: req.auth?.id }, error.message);
    }

    return res.status(error.statusCode).json({
      success: false,
      error: { code: error.code, message: error.message, ...(error.details && { details: error.details }) },
    });
  }

  // ---- Prisma ---------------------------------------------------------
  if (error instanceof Prisma.PrismaClientKnownRequestError) {
    const mapped = mapPrismaError(error);

    if (mapped.status >= 500) {
      logger.error({ err: error, code: error.code, path: req.path }, 'Database error');
    }

    return res.status(mapped.status).json({
      success: false,
      error: { code: mapped.code, message: mapped.message, ...(mapped.details && { details: mapped.details }) },
    });
  }

  if (error instanceof Prisma.PrismaClientValidationError) {
    logger.error({ err: error, path: req.path }, 'Prisma validation error');

    return res.status(400).json({
      success: false,
      error: { code: 'BAD_REQUEST', message: 'The request could not be processed.' },
    });
  }

  // ---- Anything else is a genuine defect ------------------------------
  logger.error({ err: error, path: req.path, userId: req.auth?.id }, 'Unhandled error');

  return res.status(500).json({
    success: false,
    error: {
      code: 'INTERNAL_ERROR',
      message: isProduction
        ? 'Something went wrong on our side. The issue has been logged.'
        : (error as Error)?.message ?? 'Unknown error',
      ...(isProduction ? {} : { stack: (error as Error)?.stack?.split('\n').slice(0, 6) }),
    },
  });
};

function mapPrismaError(error: Prisma.PrismaClientKnownRequestError): {
  status: number;
  code: string;
  message: string;
  details?: Record<string, string[]>;
} {
  switch (error.code) {
    case 'P2002': {
      // Unique constraint. Report it against the offending field so the form
      // can highlight it, instead of showing a generic banner.
      const targets = (error.meta?.target as string[] | undefined) ?? [];
      const field = targets.find((t) => t !== 'tenantId') ?? targets[0] ?? 'value';

      return {
        status: 409,
        code: 'DUPLICATE_ENTRY',
        message: `This ${humanise(field)} is already in use.`,
        details: { [field]: [`This ${humanise(field)} is already in use.`] },
      };
    }
    case 'P2003':
      return {
        status: 409,
        code: 'FOREIGN_KEY_VIOLATION',
        message: 'A related record is missing or still in use.',
      };
    case 'P2025':
      return { status: 404, code: 'NOT_FOUND', message: 'The requested record was not found.' };
    case 'P2014':
      return {
        status: 409,
        code: 'RELATION_VIOLATION',
        message: 'This record is referenced elsewhere and cannot be changed.',
      };
    default:
      return { status: 500, code: 'DATABASE_ERROR', message: 'A database error occurred.' };
  }
}

function humanise(field: string): string {
  return field
    .replace(/([A-Z])/g, ' $1')
    .replace(/_/g, ' ')
    .trim()
    .toLowerCase();
}
