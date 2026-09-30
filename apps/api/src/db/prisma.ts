import { Prisma, PrismaClient } from '@prisma/client';
import { AsyncLocalStorage } from 'node:async_hooks';
import { isDevelopment, isTest } from '../config/env';
import { logger } from '../lib/logger';

/**
 * Request context carried implicitly through the async call stack.
 *
 * Using AsyncLocalStorage rather than threading a context object through
 * every function signature means a service three layers deep cannot
 * accidentally be called without tenant context.
 */
export interface RequestContext {
  tenantId: string;
  userId?: string;
  role?: string;
}

const contextStore = new AsyncLocalStorage<RequestContext>();

export function runWithContext<T>(context: RequestContext, callback: () => T): T {
  return contextStore.run(context, callback);
}

export function getContext(): RequestContext | undefined {
  return contextStore.getStore();
}

export function requireContext(): RequestContext {
  const context = contextStore.getStore();
  if (!context) {
    throw new Error('No request context — this code must run inside runWithContext().');
  }

  return context;
}

/**
 * Models that carry a tenantId and must never be queried across tenants.
 *
 * Absent from this list on purpose:
 *   - Tenant itself (it IS the tenant)
 *   - LoginAttempt (recorded before we know which tenant, if any)
 *   - RefreshToken / PasswordResetToken (scoped by user, which is scoped by tenant)
 *   - Join tables and child rows (CartItem, OrderItem, PriceListItem,
 *     RetailerAddress, OrderStatusHistory, OfferProduct) — these are reachable
 *     only through an already-scoped parent, and adding a tenantId to them
 *     would denormalise for no gain.
 */
const TENANT_SCOPED_MODELS = new Set<string>([
  'Setting', 'NumberSequence', 'User', 'AuditLog',
  'Area', 'Route', 'Category', 'Brand', 'Unit', 'TaxRate', 'Product',
  'PriceList', 'SalesExecutive', 'Retailer', 'Cart', 'Order', 'Invoice',
  'Payment', 'Offer', 'Banner', 'Target', 'IncentiveRule', 'IncentiveLedger',
  'StockMovement', 'Notification',
]);

/** Operations whose `where` we can safely narrow. */
const WHERE_OPERATIONS = new Set([
  'findFirst', 'findFirstOrThrow', 'findMany', 'count', 'aggregate', 'groupBy',
  'updateMany', 'deleteMany',
]);

/** Operations that write a new row and therefore need tenantId stamped on. */
const CREATE_OPERATIONS = new Set(['create', 'createMany', 'createManyAndReturn']);

function buildClient() {
  const base = new PrismaClient({
    // Silent under test: the suite deliberately provokes constraint
    // violations and asserts on them, and Prisma printing its own stack for
    // each one buries the actual results.
    log: isTest
      ? []
      : isDevelopment
        ? [{ emit: 'event', level: 'query' }, { emit: 'stdout', level: 'warn' }, { emit: 'stdout', level: 'error' }]
        : [{ emit: 'stdout', level: 'error' }],
  });

  if (isDevelopment) {
    // Surface slow queries during development, while they are still cheap to fix.
    (base as unknown as { $on: (e: 'query', cb: (p: { query: string; duration: number }) => void) => void })
      .$on('query', (event) => {
        if (event.duration > 200) {
          logger.warn({ durationMs: event.duration, query: event.query.slice(0, 300) }, 'Slow query');
        }
      });
  }

  return base.$extends({
    query: {
      $allModels: {
        async $allOperations({ model, operation, args, query }) {
          const context = contextStore.getStore();

          // No context: a migration, a seed or a background job. These run
          // with full access by design.
          if (!context?.tenantId || !model || !TENANT_SCOPED_MODELS.has(model)) {
            return query(args);
          }

          const tenantId = context.tenantId;
          const input = (args ?? {}) as Record<string, unknown>;

          // ---- Reads and bulk writes: narrow the WHERE ------------------
          if (WHERE_OPERATIONS.has(operation)) {
            input.where = { ...(input.where as object | undefined), tenantId };

            return query(input as typeof args);
          }

          // ---- Creates: stamp the tenant on the payload ------------------
          // tenantId is spread LAST so the context always wins. Spreading it
          // first would let a tenantId that somehow reached the payload
          // override it and write a row into another tenant.
          if (CREATE_OPERATIONS.has(operation)) {
            const data = input.data;

            if (Array.isArray(data)) {
              input.data = data.map((row) => ({ ...(row as object), tenantId }));
            } else if (data && typeof data === 'object') {
              input.data = { ...(data as object), tenantId };
            }

            return query(input as typeof args);
          }

          // ---- update / delete / upsert -----------------------------------
          // These take a unique `where`, which Prisma will not let us extend
          // with a non-unique column. So the row is fetched first and its
          // tenant verified before the write is allowed through.
          if (operation === 'update' || operation === 'delete' || operation === 'upsert') {
            const where = input.where as Record<string, unknown> | undefined;

            if (where) {
              const delegate = (base as unknown as Record<string, {
                findUnique: (a: unknown) => Promise<{ tenantId?: string } | null>;
              }>)[lowerFirst(model)];

              const existing = await delegate?.findUnique({
                where,
                select: { tenantId: true },
              });

              if (existing && existing.tenantId !== tenantId) {
                logger.error(
                  { model, operation, tenantId, rowTenantId: existing.tenantId },
                  'Cross-tenant write blocked',
                );
                throw new Error('Record not found.');
              }
            }

            if (operation === 'upsert' && input.create && typeof input.create === 'object') {
              input.create = { ...(input.create as object), tenantId };
            }

            return query(input as typeof args);
          }

          return query(args);
        },
      },
    },
  });
}

function lowerFirst(value: string): string {
  return value.charAt(0).toLowerCase() + value.slice(1);
}

/**
 * A single client for the process.
 *
 * Cached on globalThis so `tsx watch` reloading the module does not open a
 * new connection pool on every file save and exhaust Postgres connections.
 */
const globalForPrisma = globalThis as unknown as { prisma?: ReturnType<typeof buildClient> };

export const prisma = globalForPrisma.prisma ?? buildClient();

if (isDevelopment) {
  globalForPrisma.prisma = prisma;
}

export type ExtendedPrismaClient = typeof prisma;
export { Prisma };

export async function connectDatabase(): Promise<void> {
  await prisma.$connect();
  logger.info('Database connected');
}

export async function disconnectDatabase(): Promise<void> {
  await prisma.$disconnect();
  logger.info('Database disconnected');
}
