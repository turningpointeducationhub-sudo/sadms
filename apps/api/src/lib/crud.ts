import type { UserRole } from '@sfa/shared';
import { Router, type Request } from 'express';
import { z, type ZodTypeAny } from 'zod';
import { requireRole } from '../middleware/auth';
import { validateBody, validateParams, validateQuery } from '../middleware/validate';
import { recordAudit, diff } from './audit';
import { ConflictError, NotFoundError } from './errors';
import { asyncHandler, created, noContent, ok, paginated } from './http';
import { buildMeta, buildOrderBy, buildSearch, listQuerySchema, skipTake } from './pagination';

/**
 * Generic CRUD router factory.
 *
 * The eight master modules (categories, brands, units, tax rates, areas,
 * routes, price lists, banners) are the same 200 lines of list/create/
 * update/delete with different column names. Written out longhand, a fix to
 * pagination or a gap in audit logging has to be applied eight times and will
 * eventually be applied to seven.
 *
 * So the shape is defined once here and each module supplies only what is
 * genuinely different: its schemas, its searchable columns, and any business
 * rules via the before* hooks. Modules with real domain logic (orders,
 * products, retailers) are written by hand instead — this factory is for the
 * cases that are honestly identical, not a framework to force everything into.
 */

export interface CrudHooks<TCreate, TUpdate, TRecord> {
  /** Mutate or validate the payload before insert. Throw to reject. */
  beforeCreate?: (data: TCreate, req: Request) => Promise<Record<string, unknown>> | Record<string, unknown>;
  /** Mutate or validate the payload before update. Throw to reject. */
  beforeUpdate?: (
    data: TUpdate,
    existing: TRecord,
    req: Request,
  ) => Promise<Record<string, unknown>> | Record<string, unknown>;
  /** Throw to block the delete — e.g. "category still has products". */
  beforeDelete?: (existing: TRecord, req: Request) => Promise<void> | void;
  afterCreate?: (record: TRecord, req: Request) => Promise<void> | void;
  afterUpdate?: (record: TRecord, previous: TRecord, req: Request) => Promise<void> | void;
}

export interface CrudConfig<TCreate = unknown, TUpdate = unknown, TRecord = Record<string, unknown>>
  extends CrudHooks<TCreate, TUpdate, TRecord> {
  /** Prisma delegate, e.g. prisma.category */
  delegate: PrismaDelegate;
  /** Human label used in error messages and audit entries. */
  label: string;
  /** Entity name recorded in the audit log, e.g. "category". */
  entity: string;

  createSchema: ZodTypeAny;
  updateSchema: ZodTypeAny;

  searchFields?: readonly string[];
  sortFields?: readonly string[];
  defaultSort?: string;
  defaultOrder?: 'asc' | 'desc';

  /** Extra Prisma filters derived from the query string. */
  filterSchema?: ZodTypeAny;
  buildWhere?: (query: Record<string, unknown>, req: Request) => Record<string, unknown>;

  include?: Record<string, unknown>;
  listInclude?: Record<string, unknown>;

  /** Master data is soft-deleted so historical transactions keep resolving. */
  softDelete?: boolean;

  /**
   * Column used as the visible label in a dropdown. Defaults to `name`.
   * A second column can be shown alongside it, e.g. a code.
   */
  optionLabel?: string;
  optionSublabel?: string;

  /**
   * Columns with a UNIQUE index that must be freed when a row is soft deleted.
   *
   * Without this the module is subtly broken: the row is hidden from every
   * query, so the UI says the code is gone, but the database still holds it
   * and re-creating it fails with a duplicate-key 409 that nobody can explain.
   * On delete these are rewritten to "del:<id8>:<original>", which keeps the
   * old row auditable while genuinely releasing the value.
   */
  uniqueFields?: readonly string[];

  roles?: {
    read?: UserRole[];
    write?: UserRole[];
    delete?: UserRole[];
  };
}

/**
 * Structural shape of a Prisma model delegate.
 *
 * `any` on the argument and return types is deliberate and confined to this
 * one interface. Prisma's generated delegates are typed with deeply nested
 * conditional generics (Exact<A, XFindManyArgs<...>>) that no hand-written
 * interface can structurally satisfy — narrowing to `unknown` makes every
 * delegate fail to assign.
 *
 * The safety that matters is not lost: each module's create/update payloads
 * are still validated by its Zod schemas, and the caller-facing generics
 * below stay typed. The looseness stops at this boundary.
 */
/* eslint-disable @typescript-eslint/no-explicit-any */
interface PrismaDelegate {
  findMany: (args?: any) => Promise<any[]>;
  findFirst: (args?: any) => Promise<any>;
  // Prisma types count() as `number | {}` because passing a `select` makes it
  // return grouped counts. The factory never does that, so the result is
  // narrowed to a number at the call site instead.
  count: (args?: any) => Promise<any>;
  create: (args: any) => Promise<any>;
  update: (args: any) => Promise<any>;
  delete: (args: any) => Promise<any>;
}
/* eslint-enable @typescript-eslint/no-explicit-any */

const idParamSchema = z.object({ id: z.string().uuid('Invalid identifier.') });

export function createCrudRouter<TCreate, TUpdate, TRecord extends Record<string, unknown>>(
  config: CrudConfig<TCreate, TUpdate, TRecord>,
): Router {
  const router = Router();

  const softDelete = config.softDelete ?? true;
  const searchFields = config.searchFields ?? ['name'];
  const sortFields = config.sortFields ?? ['name', 'createdAt'];
  const defaultSort = config.defaultSort ?? 'name';
  const defaultOrder = config.defaultOrder ?? 'asc';

  const readRoles = config.roles?.read ?? ['SUPER_ADMIN', 'SALES_EXECUTIVE'];
  const writeRoles = config.roles?.write ?? ['SUPER_ADMIN'];
  const deleteRoles = config.roles?.delete ?? ['SUPER_ADMIN'];

  const querySchema = config.filterSchema
    ? listQuerySchema.merge(config.filterSchema as never)
    : listQuerySchema;

  /** Soft-deleted rows are excluded everywhere unless explicitly asked for. */
  const notDeleted = softDelete ? { deletedAt: null } : {};

  // ---- LIST -----------------------------------------------------------
  router.get(
    '/',
    requireRole(...readRoles),
    validateQuery(querySchema),
    asyncHandler(async (req, res) => {
      const query = req.query as unknown as Record<string, unknown> & {
        page: number; perPage: number; search?: string; sort?: string; order: 'asc' | 'desc';
      };

      const where = {
        AND: [
          notDeleted,
          ...buildSearch(query.search, searchFields),
          config.buildWhere?.(query, req) ?? {},
        ],
      };

      const { skip, take } = skipTake(query.page, query.perPage);

      const [items, total] = await Promise.all([
        config.delegate.findMany({
          where,
          include: config.listInclude ?? config.include,
          orderBy: buildOrderBy(query.sort, query.order, sortFields, defaultSort, defaultOrder),
          skip,
          take,
        }),
        config.delegate.count({ where }),
      ]);

      return paginated(res, items, buildMeta(total, query.page, query.perPage));
    }),
  );

  /*
   * ---- OPTIONS -------------------------------------------------------
   *
   * A dropdown needs EVERY record, so paginating it is the wrong tool: at
   * perPage=100 a distributor with 120 beats silently loses 20 of them, and
   * the bug shows up as "the one I want isn't in the list" long after anyone
   * connects it to a page size.
   *
   * This returns only id + label, so the payload stays tiny even at a few
   * thousand rows and the cap can be far higher than a list screen's.
   * Inactive rows are excluded — a disabled record must not be newly
   * assignable, though existing references to it still resolve.
   */
  router.get(
    '/options',
    requireRole(...readRoles),
    asyncHandler(async (_req, res) => {
      const labelField = config.optionLabel ?? 'name';
      const sublabelField = config.optionSublabel;

      const rows = (await config.delegate.findMany({
        where: { ...notDeleted, isActive: true },
        select: {
          id: true,
          [labelField]: true,
          ...(sublabelField ? { [sublabelField]: true } : {}),
        },
        orderBy: { [labelField]: 'asc' },
        take: 2000,
      })) as Array<Record<string, unknown>>;

      return ok(
        res,
        rows.map((row) => ({
          id: String(row.id),
          label: String(row[labelField] ?? ''),
          sublabel: sublabelField ? String(row[sublabelField] ?? '') : undefined,
        })),
      );
    }),
  );

  // ---- READ ONE --------------------------------------------------------
  // Declared AFTER /options so the literal path is not swallowed by :id.
  router.get(
    '/:id',
    requireRole(...readRoles),
    validateParams(idParamSchema),
    asyncHandler(async (req, res) => {
      const record = await config.delegate.findFirst({
        where: { id: req.params.id, ...notDeleted },
        include: config.include,
      });

      if (!record) throw new NotFoundError(config.label);

      return ok(res, record);
    }),
  );

  // ---- CREATE ----------------------------------------------------------
  router.post(
    '/',
    requireRole(...writeRoles),
    validateBody(config.createSchema),
    asyncHandler(async (req, res) => {
      const payload = config.beforeCreate
        ? await config.beforeCreate(req.body as TCreate, req)
        : (req.body as Record<string, unknown>);

      const record = (await config.delegate.create({
        data: payload,
        include: config.include,
      })) as TRecord;

      await recordAudit({
        action: 'created',
        entityType: config.entity,
        entityId: String(record.id),
        description: `Created ${config.label.toLowerCase()} ${describe(record)}`,
        ipAddress: req.ip,
        userAgent: req.get('user-agent'),
      });

      await config.afterCreate?.(record, req);

      return created(res, record);
    }),
  );

  // ---- UPDATE ----------------------------------------------------------
  router.patch(
    '/:id',
    requireRole(...writeRoles),
    validateParams(idParamSchema),
    validateBody(config.updateSchema),
    asyncHandler(async (req, res) => {
      const existing = (await config.delegate.findFirst({
        where: { id: req.params.id, ...notDeleted },
      })) as TRecord | null;

      if (!existing) throw new NotFoundError(config.label);

      const payload = config.beforeUpdate
        ? await config.beforeUpdate(req.body as TUpdate, existing, req)
        : (req.body as Record<string, unknown>);

      const record = (await config.delegate.update({
        where: { id: req.params.id },
        data: payload,
        include: config.include,
      })) as TRecord;

      await recordAudit({
        action: 'updated',
        entityType: config.entity,
        entityId: String(record.id),
        description: `Updated ${config.label.toLowerCase()} ${describe(record)}`,
        changes: diff(existing, payload),
        ipAddress: req.ip,
        userAgent: req.get('user-agent'),
      });

      await config.afterUpdate?.(record, existing, req);

      return ok(res, record);
    }),
  );

  // ---- DELETE ----------------------------------------------------------
  router.delete(
    '/:id',
    requireRole(...deleteRoles),
    validateParams(idParamSchema),
    asyncHandler(async (req, res) => {
      const existing = (await config.delegate.findFirst({
        where: { id: req.params.id, ...notDeleted },
      })) as TRecord | null;

      if (!existing) throw new NotFoundError(config.label);

      // Hook may refuse — e.g. a category that still holds products. Refusing
      // is better than silently orphaning rows.
      await config.beforeDelete?.(existing, req);

      if (softDelete) {
        const data: Record<string, unknown> = { deletedAt: new Date() };

        // Release any UNIQUE values so the code can be reused immediately.
        for (const field of config.uniqueFields ?? []) {
          const value = existing[field];

          if (typeof value === 'string' && value && !value.startsWith('del:')) {
            data[field] = `del:${String(existing.id).slice(0, 8)}:${value}`.slice(0, 30);
          }
        }

        await config.delegate.update({ where: { id: req.params.id }, data });
      } else {
        await config.delegate.delete({ where: { id: req.params.id } });
      }

      await recordAudit({
        action: 'deleted',
        entityType: config.entity,
        entityId: String(existing.id),
        description: `Deleted ${config.label.toLowerCase()} ${describe(existing)}`,
        ipAddress: req.ip,
        userAgent: req.get('user-agent'),
      });

      return noContent(res);
    }),
  );

  return router;
}

function describe(record: Record<string, unknown>): string {
  return String(record.name ?? record.shopName ?? record.title ?? record.code ?? record.id ?? '');
}

/**
 * Helper for the very common "you cannot delete this while it is in use"
 * rule. Blocking is deliberate: silently reassigning or orphaning children
 * is how master data quietly becomes wrong.
 */
export async function assertNotInUse(
  count: number,
  label: string,
  childLabel: string,
): Promise<void> {
  if (count > 0) {
    throw new ConflictError(
      `This ${label.toLowerCase()} still has ${count} ${childLabel}${count === 1 ? '' : 's'}. Reassign them first.`,
    );
  }
}
