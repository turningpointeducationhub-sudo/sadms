/**
 * Typed application errors.
 *
 * Every error thrown deliberately by application code is an AppError with a
 * status and a stable machine-readable `code`. The error middleware turns
 * anything else into a generic 500 without leaking internals — a stack trace
 * or a Postgres message in an API response tells an attacker a great deal
 * about your schema.
 */
export class AppError extends Error {
  public readonly statusCode: number;
  public readonly code: string;
  public readonly details?: Record<string, string[]>;
  /** Expected errors are not logged as server faults. */
  public readonly isOperational: boolean;

  constructor(
    message: string,
    statusCode = 500,
    code = 'INTERNAL_ERROR',
    details?: Record<string, string[]>,
  ) {
    super(message);
    this.name = new.target.name;
    this.statusCode = statusCode;
    this.code = code;
    this.details = details;
    this.isOperational = statusCode < 500;

    Error.captureStackTrace(this, new.target);
  }
}

export class ValidationError extends AppError {
  constructor(details: Record<string, string[]>, message = 'The submitted data is invalid.') {
    super(message, 422, 'VALIDATION_ERROR', details);
  }
}

export class UnauthorizedError extends AppError {
  constructor(message = 'Authentication is required.') {
    super(message, 401, 'UNAUTHORIZED');
  }
}

export class ForbiddenError extends AppError {
  constructor(message = 'You do not have permission to perform this action.') {
    super(message, 403, 'FORBIDDEN');
  }
}

export class NotFoundError extends AppError {
  constructor(resource = 'Resource') {
    super(`${resource} not found.`, 404, 'NOT_FOUND');
  }
}

export class ConflictError extends AppError {
  constructor(message: string, details?: Record<string, string[]>) {
    super(message, 409, 'CONFLICT', details);
  }
}

export class TooManyRequestsError extends AppError {
  public readonly retryAfterSeconds: number;

  constructor(message: string, retryAfterSeconds = 60) {
    super(message, 429, 'TOO_MANY_REQUESTS');
    this.retryAfterSeconds = retryAfterSeconds;
  }
}

/**
 * A business-rule violation that maps onto a form field.
 *
 * Used for rules a schema validator cannot express — "PTR cannot exceed MRP",
 * "this GSTIN is registered in a different state" — so the frontend can show
 * them inline rather than as a detached banner.
 */
export class BusinessRuleError extends AppError {
  constructor(field: string, message: string) {
    super(message, 422, 'BUSINESS_RULE_VIOLATION', { [field]: [message] });
  }
}
