import { prisma, getContext } from '../db/prisma';
import { logger } from './logger';

/**
 * Audit trail.
 *
 * Deliberately fail-soft: if writing the audit row throws, the user's actual
 * save must still succeed. Losing a salesperson's order because the audit
 * table was momentarily unavailable would be a far worse outcome than a gap
 * in the log, so failures are logged and swallowed.
 */

const SENSITIVE_FIELDS = new Set([
  'password', 'passwordHash', 'currentPassword', 'newPassword',
  'passwordConfirmation', 'tokenHash', 'refreshToken', 'accessToken',
]);

export interface AuditInput {
  action: string;
  entityType: string;
  entityId?: string | null;
  description?: string | null;
  changes?: Record<string, [unknown, unknown]> | null;
  ipAddress?: string | null;
  userAgent?: string | null;
}

export async function recordAudit(input: AuditInput): Promise<void> {
  const context = getContext();
  if (!context?.tenantId) return;

  try {
    await prisma.auditLog.create({
      data: {
        tenantId: context.tenantId,
        userId: context.userId ?? null,
        action: input.action,
        entityType: input.entityType,
        entityId: input.entityId ?? null,
        description: input.description?.slice(0, 500) ?? null,
        changes: input.changes ? scrub(input.changes) : undefined,
        ipAddress: input.ipAddress ?? null,
        userAgent: input.userAgent?.slice(0, 255) ?? null,
      },
    });
  } catch (error) {
    logger.error({ err: error, action: input.action, entityType: input.entityType }, 'Audit write failed');
  }
}

/**
 * Field-level diff, so the log records what changed rather than a dump of the
 * whole row. Values are compared as strings because the DB returns "1" where
 * the form sent 1.
 */
export function diff(
  before: Record<string, unknown>,
  after: Record<string, unknown>,
): Record<string, [unknown, unknown]> | null {
  const changes: Record<string, [unknown, unknown]> = {};

  for (const key of Object.keys(after)) {
    if (!(key in before)) continue;

    const oldValue = normalise(before[key]);
    const newValue = normalise(after[key]);

    if (oldValue !== newValue) {
      changes[key] = [before[key], after[key]];
    }
  }

  return Object.keys(changes).length > 0 ? changes : null;
}

function normalise(value: unknown): string {
  if (value === null || value === undefined) return '';
  if (value instanceof Date) return value.toISOString();
  if (typeof value === 'object' && 'toString' in value) return String(value);

  return String(value);
}

function scrub(changes: Record<string, [unknown, unknown]>): Record<string, [unknown, unknown]> {
  const result: Record<string, [unknown, unknown]> = {};

  for (const [field, pair] of Object.entries(changes)) {
    result[field] = SENSITIVE_FIELDS.has(field) ? ['[redacted]', '[redacted]'] : pair;
  }

  return result;
}
