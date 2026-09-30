import { isValidGstin, isValidPan, panFromGstin, stateCodeFromGstin, GST_STATE_CODES } from '@sfa/shared';
import { Router } from 'express';
import { z } from 'zod';
import { prisma } from '../../db/prisma';
import { diff, recordAudit } from '../../lib/audit';
import { BusinessRuleError, ForbiddenError, NotFoundError } from '../../lib/errors';
import { isImageReference } from '../../lib/storage';
import { asyncHandler, created, noContent, ok, paginated } from '../../lib/http';
import { buildMeta, buildOrderBy, buildSearch, listQuerySchema, skipTake } from '../../lib/pagination';
import { hashPassword } from '../../lib/password';
import { assertTenantOwns } from '../../lib/tenantGuard';
import { currentUser, requireRole } from '../../middleware/auth';
import { validateBody, validateParams, validateQuery } from '../../middleware/validate';

/** An uploaded file path or an absolute URL — see lib/storage.ts. */
const imageReference = z
  .string()
  .trim()
  // .max() must precede .refine(): refine returns a ZodEffects, which no
  // longer exposes the string methods.
  .max(500)
  .refine(isImageReference, 'Upload an image, or paste a full https:// image address.');

const router = Router();

const idParam = z.object({ id: z.string().uuid('Invalid retailer identifier.') });

const addressSchema = z.object({
  label: z.string().trim().max(60).default('Primary'),
  isBilling: z.boolean().default(true),
  isDelivery: z.boolean().default(true),
  isDefault: z.boolean().default(true),
  contactName: z.string().trim().max(120).optional().nullable(),
  contactPhone: z.string().trim().regex(/^[6-9]\d{9}$/, 'Enter a valid 10-digit mobile number.').optional().nullable(),
  addressLine1: z.string().trim().min(1, 'Address is required.').max(191),
  addressLine2: z.string().trim().max(191).optional().nullable(),
  landmark: z.string().trim().max(120).optional().nullable(),
  city: z.string().trim().min(1, 'City is required.').max(80),
  district: z.string().trim().max(80).optional().nullable(),
  stateCode: z.string().trim().length(2, 'Select a state.'),
  pincode: z.string().trim().regex(/^[1-9]\d{5}$/, 'Enter a valid 6-digit PIN code.'),
  latitude: z.coerce.number().min(-90).max(90).optional().nullable(),
  longitude: z.coerce.number().min(-180).max(180).optional().nullable(),
});

const retailerBase = z.object({
  code: z.string().trim().max(30)
    .regex(/^[A-Za-z0-9_-]+$/, 'Code may contain only letters, numbers, dashes and underscores.').optional(),
  shopName: z.string().trim().min(1, 'Shop name is required.').max(160),
  ownerName: z.string().trim().max(120).optional().nullable(),
  phone: z.string().trim().regex(/^[6-9]\d{9}$/, 'Enter a valid 10-digit mobile number.'),
  altPhone: z.string().trim().regex(/^[6-9]\d{9}$/, 'Enter a valid 10-digit mobile number.').optional().nullable(),
  email: z.string().trim().email('Enter a valid email address.').max(191).optional().nullable(),
  shopType: z.string().trim().max(40).optional().nullable(),
  imageUrl: imageReference.optional().nullable(),

  gstin: z.string().trim().length(15, 'A GSTIN is 15 characters.').optional().nullable(),
  pan: z.string().trim().length(10, 'A PAN is 10 characters.').optional().nullable(),
  fssaiNumber: z.string().trim().regex(/^\d{14}$/, 'FSSAI licence is 14 digits.').optional().nullable(),

  salesExecutiveId: z.string().uuid().optional().nullable(),
  routeId: z.string().uuid().optional().nullable(),
  priceListId: z.string().uuid().optional().nullable(),

  creditLimit: z.coerce.number().min(0).max(99_999_999).default(0),
  creditDays: z.coerce.number().int().min(0).max(365).default(0),
  openingBalance: z.coerce.number().min(-9_999_999).max(99_999_999).default(0),
  paymentTerms: z.string().trim().max(120).optional().nullable(),

  allowDirectOrdering: z.boolean().default(false),
  /** Required when direct ordering is switched on and no login exists yet. */
  portalPassword: z.string().min(10, 'Portal password must be at least 10 characters.').max(128).optional(),

  onboardedOn: z.coerce.date().optional().nullable(),
  isActive: z.boolean().default(true),

  address: addressSchema.optional(),
});

const retailerCreate = retailerBase;
const retailerUpdate = retailerBase.partial();

/**
 * Normalise and cross-check the statutory identifiers.
 *
 * A GSTIN encodes its own state and PAN, so both are derived rather than
 * asked for twice. A mismatch between the GSTIN's state and the address state
 * is rejected outright: it would silently produce the wrong CGST/SGST vs IGST
 * split on every invoice raised to that shop.
 */
function normaliseStatutory(
  data: { gstin?: string | null; pan?: string | null; address?: { stateCode: string } },
): void {
  if (data.gstin) {
    const gstin = data.gstin.toUpperCase();

    if (!isValidGstin(gstin)) {
      throw new BusinessRuleError(
        'gstin',
        'That GSTIN is not valid. Please check the digits — the checksum does not match.',
      );
    }

    data.gstin = gstin;

    const gstinState = stateCodeFromGstin(gstin);
    if (data.address && gstinState && gstinState !== data.address.stateCode) {
      throw new BusinessRuleError(
        'address.stateCode',
        `This GSTIN is registered in ${GST_STATE_CODES[gstinState]}, but ${
          GST_STATE_CODES[data.address.stateCode] ?? 'another state'
        } is selected. The state must match the GSTIN, or the tax split on invoices will be wrong.`,
      );
    }

    data.pan ??= panFromGstin(gstin);
  }

  if (data.pan) {
    data.pan = data.pan.toUpperCase();
    if (!isValidPan(data.pan)) {
      throw new BusinessRuleError('pan', 'Enter a valid PAN, e.g. ABCDE1234F.');
    }
  }
}

const listInclude = {
  salesExecutive: {
    select: { id: true, employeeCode: true, user: { select: { id: true, name: true, phone: true } } },
  },
  route: { select: { id: true, name: true, area: { select: { id: true, name: true } } } },
  priceList: { select: { id: true, name: true } },
  addresses: true,
  user: { select: { id: true, email: true, status: true, lastLoginAt: true } },
};

const SORTABLE = ['shopName', 'code', 'createdAt', 'creditLimit', 'outstandingAmount', 'onboardedOn'] as const;

const retailerFilters = listQuerySchema.extend({
  salesExecutiveId: z.string().uuid().optional(),
  routeId: z.string().uuid().optional(),
  areaId: z.string().uuid().optional(),
  isActive: z.coerce.boolean().optional(),
  gstStatus: z.enum(['registered', 'unregistered']).optional(),
  directOrdering: z.coerce.boolean().optional(),
});

/**
 * Row-level scoping.
 *
 * A sales executive sees only the shops assigned to them. This is applied in
 * the query — and re-checked on every single-record route below — because
 * hiding a menu item is not access control: changing the id in the URL would
 * otherwise expose a competing beat's entire customer list.
 */
function scopeForRole(req: Parameters<typeof currentUser>[0]): Record<string, unknown> {
  const user = currentUser(req);

  if (user.role === 'SALES_EXECUTIVE') {
    return { salesExecutiveId: user.salesExecutiveId ?? '__none__' };
  }
  if (user.role === 'RETAILER') {
    return { id: user.retailerId ?? '__none__' };
  }

  return {};
}

// ---- LIST -------------------------------------------------------------
router.get(
  '/',
  requireRole('SUPER_ADMIN', 'SALES_EXECUTIVE'),
  validateQuery(retailerFilters),
  asyncHandler(async (req, res) => {
    const query = req.query as unknown as z.infer<typeof retailerFilters>;

    const where = {
      AND: [
        { deletedAt: null },
        scopeForRole(req),
        ...buildSearch(query.search, ['shopName', 'ownerName', 'phone', 'code', 'gstin']),
        query.salesExecutiveId ? { salesExecutiveId: query.salesExecutiveId } : {},
        query.routeId ? { routeId: query.routeId } : {},
        query.areaId ? { route: { areaId: query.areaId } } : {},
        query.isActive !== undefined ? { isActive: query.isActive } : {},
        query.directOrdering !== undefined ? { allowDirectOrdering: query.directOrdering } : {},
        query.gstStatus === 'registered' ? { gstin: { not: null } } : {},
        query.gstStatus === 'unregistered' ? { gstin: null } : {},
      ],
    };

    const { skip, take } = skipTake(query.page, query.perPage);

    const [items, total] = await Promise.all([
      prisma.retailer.findMany({
        where,
        include: listInclude,
        orderBy: buildOrderBy(query.sort, query.order, SORTABLE, 'shopName'),
        skip,
        take,
      }),
      prisma.retailer.count({ where }),
    ]);

    return paginated(res, items, buildMeta(total, query.page, query.perPage));
  }),
);

/**
 * GET /retailers/options
 *
 * Every retailer the caller may order for, as id + label only.
 *
 * Separate from the list endpoint because a dropdown needs the complete set:
 * paginating it at 100 silently drops the 101st shop, and the salesperson
 * simply cannot find it. Scoping is identical to the list, so an executive
 * still only sees their own book.
 *
 * Declared before /:id so the literal path is not captured as an identifier.
 */
router.get(
  '/options',
  requireRole('SUPER_ADMIN', 'SALES_EXECUTIVE'),
  asyncHandler(async (req, res) => {
    const rows = await prisma.retailer.findMany({
      where: { AND: [{ deletedAt: null, isActive: true }, scopeForRole(req)] },
      select: {
        id: true, shopName: true, code: true,
        creditLimit: true, outstandingAmount: true,
      },
      orderBy: { shopName: 'asc' },
      take: 2000,
    });

    return ok(
      res,
      rows.map((row) => ({
        id: row.id,
        label: row.shopName,
        sublabel: row.code,
        // Carried so the order screen can warn about credit before submitting.
        creditLimit: row.creditLimit,
        outstandingAmount: row.outstandingAmount,
      })),
    );
  }),
);

// ---- READ -------------------------------------------------------------
router.get(
  '/:id',
  requireRole('SUPER_ADMIN', 'SALES_EXECUTIVE', 'RETAILER'),
  validateParams(idParam),
  asyncHandler(async (req, res) => {
    const retailer = await prisma.retailer.findFirst({
      where: { AND: [{ id: req.params.id, deletedAt: null }, scopeForRole(req)] },
      include: listInclude,
    });

    // A 404 rather than a 403: confirming that a record exists but is not
    // yours still leaks that it exists.
    if (!retailer) throw new NotFoundError('Retailer');

    return ok(res, retailer);
  }),
);

// ---- CREATE -----------------------------------------------------------
router.post(
  '/',
  requireRole('SUPER_ADMIN', 'SALES_EXECUTIVE'),
  validateBody(retailerCreate),
  asyncHandler(async (req, res) => {
    const user = currentUser(req);
    let data = req.body as z.infer<typeof retailerCreate>;

    normaliseStatutory(data);

    // Auto-generate retailer code if not provided
    if (!data.code) {
      // Use a simple sequence-based approach: find the max code suffix for this tenant
      // and increment it. Format: RET<4-digit-seq>.
      // NOTE: Prisma Client has no `model.max()` delegate method; the max value is
      // obtained via `aggregate({ _max })`. `.max` here previously threw
      // "prisma.retailer.max is not a function" on every UI create, surfacing as a 500.
      const agg = await prisma.retailer.aggregate({
        where: { tenantId: user.tenantId },
        _max: { code: true },
      });

      const maxCode = agg._max?.code ?? null;

      let seq = 1;
      if (maxCode) {
        // Extract numeric suffix if it exists
        const match = maxCode.match(/(\d+)$/);
        if (match) {
          seq = parseInt(match[1] ?? '0', 10) + 1;
        } else {
          // Code exists but no numeric suffix, start from 1
          seq = 1;
        }
      }

      data.code = `RET${seq.toString().padStart(4, '0')}`;
    }

    await assertTenantOwns(user.tenantId, [
      { field: 'salesExecutiveId', model: 'salesExecutive', id: data.salesExecutiveId, label: 'salesperson' },
      { field: 'routeId', model: 'route', id: data.routeId, label: 'beat' },
      { field: 'priceListId', model: 'priceList', id: data.priceListId, label: 'price list' },
    ]);

    // An executive may only ever create shops under their own name.
    if (user.role === 'SALES_EXECUTIVE') {
      data.salesExecutiveId = user.salesExecutiveId ?? null;
    }

    if (data.allowDirectOrdering && !data.portalPassword) {
      throw new BusinessRuleError(
        'portalPassword',
        'Set a portal password to enable direct ordering for this retailer.',
      );
    }
    if (data.allowDirectOrdering && !data.email) {
      throw new BusinessRuleError('email', 'An email address is required for portal access.');
    }

    const { address, portalPassword, ...retailerData } = data;

    const retailer = await prisma.$transaction(async (tx) => {
      // The portal login and the retailer row are created together — a
      // retailer flagged for direct ordering with no account would simply
      // fail to log in with no explanation.
      let userId: string | null = null;

      if (data.allowDirectOrdering && portalPassword && data.email) {
        const account = await tx.user.create({
          data: {
            tenantId: user.tenantId,
            name: data.shopName,
            email: data.email.toLowerCase(),
            phone: data.phone,
            passwordHash: await hashPassword(portalPassword),
            role: 'RETAILER',
            status: 'ACTIVE',
            mustChangePassword: true,
          },
        });

        userId = account.id;
      }

      return tx.retailer.create({
        data: {
          ...retailerData,
          // `code` is guaranteed non-null here: it is either supplied on the
          // payload or assigned by the auto-generation block above.
          code: data.code!,
          tenantId: user.tenantId,
          userId,
          onboardedOn: retailerData.onboardedOn ?? new Date(),
          ...(address ? { addresses: { create: address } } : {}),
        },
        include: listInclude,
      });
    });

    await recordAudit({
      action: 'created',
      entityType: 'retailer',
      entityId: retailer.id,
      description: `Created retailer ${retailer.shopName} (${retailer.code})`,
      ipAddress: req.ip,
      userAgent: req.get('user-agent'),
    });

    return created(res, retailer);
  }),
);

// ---- UPDATE -----------------------------------------------------------
router.patch(
  '/:id',
  requireRole('SUPER_ADMIN', 'SALES_EXECUTIVE'),
  validateParams(idParam),
  validateBody(retailerUpdate),
  asyncHandler(async (req, res) => {
    const user = currentUser(req);

    const existing = await prisma.retailer.findFirst({
      where: { AND: [{ id: req.params.id, deletedAt: null }, scopeForRole(req)] },
    });

    if (!existing) throw new NotFoundError('Retailer');

    const data = req.body as z.infer<typeof retailerUpdate>;
    normaliseStatutory(data);
    await assertTenantOwns(user.tenantId, [
      { field: 'salesExecutiveId', model: 'salesExecutive', id: data.salesExecutiveId, label: 'salesperson' },
      { field: 'routeId', model: 'route', id: data.routeId, label: 'beat' },
      { field: 'priceListId', model: 'priceList', id: data.priceListId, label: 'price list' },
    ]);

    // Reassigning a shop and setting its credit terms are management actions.
    // An executive must not be able to hand their shop to someone else or
    // raise its credit limit.
    if (user.role === 'SALES_EXECUTIVE') {
      delete data.salesExecutiveId;
      delete data.creditLimit;
      delete data.creditDays;
      delete data.openingBalance;
      delete data.allowDirectOrdering;
    }

    const { address, portalPassword, ...retailerData } = data;

    const retailer = await prisma.retailer.update({
      where: { id: existing.id },
      data: retailerData,
      include: listInclude,
    });

    await recordAudit({
      action: 'updated',
      entityType: 'retailer',
      entityId: retailer.id,
      description: `Updated retailer ${retailer.shopName}`,
      changes: diff(existing as Record<string, unknown>, retailerData),
      ipAddress: req.ip,
      userAgent: req.get('user-agent'),
    });

    return ok(res, retailer);
  }),
);

// ---- ADDRESSES --------------------------------------------------------
router.post(
  '/:id/addresses',
  requireRole('SUPER_ADMIN', 'SALES_EXECUTIVE'),
  validateParams(idParam),
  validateBody(addressSchema),
  asyncHandler(async (req, res) => {
    const retailer = await prisma.retailer.findFirst({
      where: { AND: [{ id: req.params.id, deletedAt: null }, scopeForRole(req)] },
    });

    if (!retailer) throw new NotFoundError('Retailer');

    const body = req.body as z.infer<typeof addressSchema>;

    const address = await prisma.$transaction(async (tx) => {
      // Only one default delivery address, or dispatch has to guess.
      if (body.isDefault) {
        await tx.retailerAddress.updateMany({
          where: { retailerId: retailer.id },
          data: { isDefault: false },
        });
      }

      return tx.retailerAddress.create({ data: { ...body, retailerId: retailer.id } });
    });

    return created(res, address);
  }),
);

// ---- DELETE -----------------------------------------------------------
router.delete(
  '/:id',
  requireRole('SUPER_ADMIN'),
  validateParams(idParam),
  asyncHandler(async (req, res) => {
    const existing = await prisma.retailer.findFirst({
      where: { id: req.params.id, deletedAt: null },
    });

    if (!existing) throw new NotFoundError('Retailer');

    const openOrders = await prisma.order.count({
      where: {
        retailerId: existing.id,
        status: { in: ['PENDING', 'APPROVED', 'PACKED', 'DISPATCHED', 'OUT_FOR_DELIVERY'] },
      },
    });

    if (openOrders > 0) {
      throw new ForbiddenError(
        `This retailer has ${openOrders} order(s) in progress. Complete or cancel them first.`,
      );
    }

    await prisma.$transaction(async (tx) => {
      // Tombstone the unique columns so the code and GSTIN can be reused.
      // Without this, validation would pass on re-adding the shop and the
      // insert would then die on a duplicate key.
      await tx.retailer.update({
        where: { id: existing.id },
        data: {
          deletedAt: new Date(),
          isActive: false,
          code: `del:${existing.id.slice(0, 8)}:${existing.code}`.slice(0, 30),
          gstin: null,
        },
      });

      // Revoke the portal login along with the shop.
      if (existing.userId) {
        await tx.user.update({
          where: { id: existing.userId },
          data: { status: 'INACTIVE', deletedAt: new Date() },
        });
      }
    });

    await recordAudit({
      action: 'deleted',
      entityType: 'retailer',
      entityId: existing.id,
      description: `Deleted retailer ${existing.shopName} (${existing.code})`,
      ipAddress: req.ip,
    });

    return noContent(res);
  }),
);

export default router;
