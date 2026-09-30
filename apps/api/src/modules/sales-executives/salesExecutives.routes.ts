import { Router } from 'express';
import { z } from 'zod';
import { prisma } from '../../db/prisma';
import { diff, recordAudit } from '../../lib/audit';
import { BusinessRuleError, ConflictError, NotFoundError } from '../../lib/errors';
import { asyncHandler, created, noContent, ok, paginated } from '../../lib/http';
import { buildMeta, buildOrderBy, buildSearch, listQuerySchema, skipTake } from '../../lib/pagination';
import { checkPasswordStrength, hashPassword } from '../../lib/password';
import { assertTenantOwns, type TenantReference } from '../../lib/tenantGuard';
import { currentUser, requireRole } from '../../middleware/auth';
import { validateBody, validateParams, validateQuery } from '../../middleware/validate';

/**
 * Sales executive master.
 *
 * Each executive is a User (for login) plus a SalesExecutive profile (for
 * employee code, hierarchy, area/route coverage). The two are always created
 * and disabled together in a transaction — a profile with no login, or a
 * login with no profile, is a broken account that surfaces as a confusing
 * runtime error much later.
 */

const router = Router();

const idParam = z.object({ id: z.string().uuid('Invalid identifier.') });

const executiveBase = z.object({
  name: z.string().trim().min(2, 'Name is required.').max(120),
  email: z.string().trim().email('Enter a valid email address.').max(191),
  phone: z.string().trim().regex(/^[6-9]\d{9}$/, 'Enter a valid 10-digit mobile number.'),
  employeeCode: z.string().trim().min(1, 'Employee code is required.').max(30)
    .regex(/^[A-Za-z0-9_-]+$/, 'Code may contain only letters, numbers, dashes and underscores.'),
  designation: z.string().trim().max(80).optional().nullable(),
  joiningDate: z.coerce.date().optional().nullable(),
  reportsToId: z.string().uuid().optional().nullable(),
  areaIds: z.array(z.string().uuid()).max(50).default([]),
  routeIds: z.array(z.string().uuid()).max(200).default([]),
  isActive: z.boolean().default(true),
});

const executiveCreate = executiveBase.extend({
  password: z.string().min(10, 'Password must be at least 10 characters.').max(128),
});

const executiveUpdate = executiveBase.partial();

/**
 * Every relation id in an executive payload, flattened for the tenant guard.
 * Areas and routes arrive as arrays, so each element is checked individually —
 * one foreign id in a list of fifty is exactly what would slip through.
 */
function buildCoverageReferences(data: {
  reportsToId?: string | null;
  areaIds?: string[];
  routeIds?: string[];
}): TenantReference[] {
  return [
    { field: 'reportsToId', model: 'salesExecutive', id: data.reportsToId, label: 'reporting manager' },
    ...(data.areaIds ?? []).map((id) => ({ field: 'areaIds', model: 'area' as const, id, label: 'area' })),
    ...(data.routeIds ?? []).map((id) => ({ field: 'routeIds', model: 'route' as const, id, label: 'route' })),
  ];
}

const listInclude = {
  user: {
    select: { id: true, name: true, email: true, phone: true, status: true, lastLoginAt: true, avatarUrl: true },
  },
  reportsTo: { select: { id: true, employeeCode: true, user: { select: { name: true } } } },
  areas: { include: { area: { select: { id: true, name: true, code: true } } } },
  routes: { include: { route: { select: { id: true, name: true, code: true } } } },
  _count: { select: { retailers: true, orders: true } },
};

const SORTABLE = ['employeeCode', 'createdAt', 'joiningDate', 'user.name'] as const;

const executiveFilters = listQuerySchema.extend({
  areaId: z.string().uuid().optional(),
  isActive: z.coerce.boolean().optional(),
});

// ---- LIST -------------------------------------------------------------
router.get(
  '/',
  requireRole('SUPER_ADMIN'),
  validateQuery(executiveFilters),
  asyncHandler(async (req, res) => {
    const query = req.query as unknown as z.infer<typeof executiveFilters>;

    const where = {
      AND: [
        { deletedAt: null },
        ...buildSearch(query.search, ['employeeCode', 'user.name', 'user.email', 'user.phone']),
        query.areaId ? { areas: { some: { areaId: query.areaId } } } : {},
        query.isActive !== undefined ? { isActive: query.isActive } : {},
      ],
    };

    const { skip, take } = skipTake(query.page, query.perPage);

    const [items, total] = await Promise.all([
      prisma.salesExecutive.findMany({
        where,
        include: listInclude,
        orderBy: buildOrderBy(query.sort, query.order, SORTABLE, 'employeeCode'),
        skip,
        take,
      }),
      prisma.salesExecutive.count({ where }),
    ]);

    return paginated(res, items, buildMeta(total, query.page, query.perPage));
  }),
);

/**
 * GET /sales-executives/options
 *
 * Complete list for dropdowns — assignment pickers must not be truncated by a
 * page size. Declared before /:id so the literal path wins.
 */
router.get(
  '/options',
  requireRole('SUPER_ADMIN'),
  asyncHandler(async (_req, res) => {
    const rows = await prisma.salesExecutive.findMany({
      where: { deletedAt: null, isActive: true },
      select: { id: true, employeeCode: true, user: { select: { name: true } } },
      orderBy: { employeeCode: 'asc' },
      take: 2000,
    });

    return ok(
      res,
      rows.map((row) => ({ id: row.id, label: row.user.name, sublabel: row.employeeCode })),
    );
  }),
);

// ---- READ -------------------------------------------------------------
router.get(
  '/:id',
  requireRole('SUPER_ADMIN', 'SALES_EXECUTIVE'),
  validateParams(idParam),
  asyncHandler(async (req, res) => {
    const user = currentUser(req);

    // An executive may only read their own profile.
    if (user.role === 'SALES_EXECUTIVE' && user.salesExecutiveId !== req.params.id) {
      throw new NotFoundError('Sales executive');
    }

    const executive = await prisma.salesExecutive.findFirst({
      where: { id: req.params.id, deletedAt: null },
      include: listInclude,
    });

    if (!executive) throw new NotFoundError('Sales executive');

    return ok(res, executive);
  }),
);

// ---- CREATE -----------------------------------------------------------
router.post(
  '/',
  requireRole('SUPER_ADMIN'),
  validateBody(executiveCreate),
  asyncHandler(async (req, res) => {
    const admin = currentUser(req);
    const data = req.body as z.infer<typeof executiveCreate>;

    const strength = checkPasswordStrength(data.password, [data.name, data.email, data.phone]);
    if (!strength.valid) {
      throw new BusinessRuleError('password', strength.errors[0]!);
    }

    await assertTenantOwns(admin.tenantId, buildCoverageReferences(data));

    const executive = await prisma.$transaction(async (tx) => {
      const account = await tx.user.create({
        data: {
          tenantId: admin.tenantId,
          name: data.name,
          email: data.email.toLowerCase(),
          phone: data.phone,
          passwordHash: await hashPassword(data.password),
          role: 'SALES_EXECUTIVE',
          status: data.isActive ? 'ACTIVE' : 'INACTIVE',
          // The admin has just seen this password, so it must be replaced.
          mustChangePassword: true,
        },
      });

      return tx.salesExecutive.create({
        data: {
          tenantId: admin.tenantId,
          userId: account.id,
          employeeCode: data.employeeCode,
          designation: data.designation ?? null,
          joiningDate: data.joiningDate ?? null,
          reportsToId: data.reportsToId ?? null,
          isActive: data.isActive,
          areas: { create: data.areaIds.map((areaId) => ({ areaId })) },
          routes: { create: data.routeIds.map((routeId) => ({ routeId })) },
        },
        include: listInclude,
      });
    });

    await recordAudit({
      action: 'created',
      entityType: 'sales_executive',
      entityId: executive.id,
      description: `Created sales executive ${data.name} (${data.employeeCode})`,
      ipAddress: req.ip,
      userAgent: req.get('user-agent'),
    });

    return created(res, executive);
  }),
);

// ---- UPDATE -----------------------------------------------------------
router.patch(
  '/:id',
  requireRole('SUPER_ADMIN'),
  validateParams(idParam),
  validateBody(executiveUpdate),
  asyncHandler(async (req, res) => {
    const existing = await prisma.salesExecutive.findFirst({
      where: { id: req.params.id, deletedAt: null },
      include: { user: true },
    });

    if (!existing) throw new NotFoundError('Sales executive');

    const data = req.body as z.infer<typeof executiveUpdate>;

    // Nobody reports to themselves — the hierarchy walk would never terminate.
    if (data.reportsToId && data.reportsToId === existing.id) {
      throw new BusinessRuleError('reportsToId', 'A sales executive cannot report to themselves.');
    }

    await assertTenantOwns(currentUser(req).tenantId, buildCoverageReferences(data));

    const executive = await prisma.$transaction(async (tx) => {
      if (data.name || data.email || data.phone || data.isActive !== undefined) {
        await tx.user.update({
          where: { id: existing.userId },
          data: {
            ...(data.name ? { name: data.name } : {}),
            ...(data.email ? { email: data.email.toLowerCase() } : {}),
            ...(data.phone ? { phone: data.phone } : {}),
            ...(data.isActive !== undefined ? { status: data.isActive ? 'ACTIVE' : 'INACTIVE' } : {}),
          },
        });
      }

      // Coverage is replaced wholesale rather than diffed — the payload is the
      // complete intended set, and merging would make removal impossible.
      if (data.areaIds) {
        await tx.salesExecutiveArea.deleteMany({ where: { salesExecutiveId: existing.id } });
        await tx.salesExecutiveArea.createMany({
          data: data.areaIds.map((areaId) => ({ salesExecutiveId: existing.id, areaId })),
        });
      }

      if (data.routeIds) {
        await tx.salesExecutiveRoute.deleteMany({ where: { salesExecutiveId: existing.id } });
        await tx.salesExecutiveRoute.createMany({
          data: data.routeIds.map((routeId) => ({ salesExecutiveId: existing.id, routeId })),
        });
      }

      return tx.salesExecutive.update({
        where: { id: existing.id },
        data: {
          ...(data.employeeCode ? { employeeCode: data.employeeCode } : {}),
          ...(data.designation !== undefined ? { designation: data.designation } : {}),
          ...(data.joiningDate !== undefined ? { joiningDate: data.joiningDate } : {}),
          ...(data.reportsToId !== undefined ? { reportsToId: data.reportsToId } : {}),
          ...(data.isActive !== undefined ? { isActive: data.isActive } : {}),
        },
        include: listInclude,
      });
    });

    await recordAudit({
      action: 'updated',
      entityType: 'sales_executive',
      entityId: executive.id,
      description: `Updated sales executive ${executive.user.name}`,
      changes: diff(existing as unknown as Record<string, unknown>, data as Record<string, unknown>),
      ipAddress: req.ip,
    });

    return ok(res, executive);
  }),
);

// ---- ADMIN PASSWORD RESET ---------------------------------------------
router.post(
  '/:id/reset-password',
  requireRole('SUPER_ADMIN'),
  validateParams(idParam),
  validateBody(z.object({ password: z.string().min(10).max(128) })),
  asyncHandler(async (req, res) => {
    const executive = await prisma.salesExecutive.findFirst({
      where: { id: req.params.id, deletedAt: null },
      include: { user: true },
    });

    if (!executive) throw new NotFoundError('Sales executive');

    const password = (req.body as { password: string }).password;
    const strength = checkPasswordStrength(password, [executive.user.name, executive.user.email]);

    if (!strength.valid) throw new BusinessRuleError('password', strength.errors[0]!);

    await prisma.$transaction([
      prisma.user.update({
        where: { id: executive.userId },
        data: { passwordHash: await hashPassword(password), mustChangePassword: true },
      }),
      // Sign them out everywhere — an administrative reset usually follows a
      // suspected compromise or a device being lost.
      prisma.refreshToken.updateMany({
        where: { userId: executive.userId, revokedAt: null },
        data: { revokedAt: new Date() },
      }),
    ]);

    await recordAudit({
      action: 'password_reset',
      entityType: 'sales_executive',
      entityId: executive.id,
      description: `Reset password for ${executive.user.name}`,
      ipAddress: req.ip,
    });

    return ok(res, { message: 'Password reset. Ask them to change it after signing in.' });
  }),
);

// ---- DELETE -----------------------------------------------------------
router.delete(
  '/:id',
  requireRole('SUPER_ADMIN'),
  validateParams(idParam),
  validateBody(z.object({ reassignToId: z.string().uuid().optional().nullable() }).partial()),
  asyncHandler(async (req, res) => {
    const existing = await prisma.salesExecutive.findFirst({
      where: { id: req.params.id, deletedAt: null },
      include: { user: true, _count: { select: { retailers: true } } },
    });

    if (!existing) throw new NotFoundError('Sales executive');

    const reassignToId = (req.body as { reassignToId?: string | null })?.reassignToId ?? null;

    if (reassignToId) {
      const target = await prisma.salesExecutive.findFirst({
        where: { id: reassignToId, deletedAt: null, isActive: true },
      });

      if (!target) {
        throw new ConflictError('The selected sales executive is not available for reassignment.');
      }
    }

    // Reassignment and deletion happen together: a half-applied delete leaves
    // shops pointing at a deleted executive, which drops them out of every
    // beat plan silently.
    const moved = await prisma.$transaction(async (tx) => {
      const result = await tx.retailer.updateMany({
        where: { salesExecutiveId: existing.id, deletedAt: null },
        data: { salesExecutiveId: reassignToId },
      });

      await tx.salesExecutive.update({
        where: { id: existing.id },
        data: {
          deletedAt: new Date(),
          isActive: false,
          employeeCode: `del:${existing.id.slice(0, 8)}:${existing.employeeCode}`.slice(0, 30),
        },
      });

      await tx.user.update({
        where: { id: existing.userId },
        data: {
          status: 'INACTIVE',
          deletedAt: new Date(),
          email: `del:${existing.id.slice(0, 8)}:${existing.user.email}`.slice(0, 191),
          phone: null,
        },
      });

      await tx.refreshToken.updateMany({
        where: { userId: existing.userId, revokedAt: null },
        data: { revokedAt: new Date() },
      });

      return result.count;
    });

    await recordAudit({
      action: 'deleted',
      entityType: 'sales_executive',
      entityId: existing.id,
      description: `Deleted ${existing.user.name}; reassigned ${moved} retailer(s)`,
      ipAddress: req.ip,
    });

    return noContent(res);
  }),
);

export default router;
