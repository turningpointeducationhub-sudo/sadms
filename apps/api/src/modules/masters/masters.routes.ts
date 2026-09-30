import { Router } from 'express';
import { z } from 'zod';
import { isImageReference } from '../../lib/storage';
import { prisma } from '../../db/prisma';
import { assertNotInUse, createCrudRouter } from '../../lib/crud';
import { BusinessRuleError } from '../../lib/errors';

/** An uploaded file path or an absolute URL — see lib/storage.ts. */
const imageReference = z
  .string()
  .trim()
  // .max() must precede .refine(): refine returns a ZodEffects, which no
  // longer exposes the string methods.
  .max(500)
  .refine(isImageReference, 'Upload an image, or paste a full https:// image address.');

/**
 * Supporting master data.
 *
 * Eight modules that are genuinely the same shape, so each is a config object
 * rather than 200 duplicated lines. Anything with real domain logic —
 * products, retailers, sales executives, orders — is written by hand in its
 * own module instead.
 *
 * Every delete is guarded: master data is referenced by transactions, and
 * silently orphaning a product's category is how a catalogue quietly rots.
 */

const code = z.string().trim().min(1, 'Code is required.').max(30)
  .regex(/^[A-Za-z0-9_-]+$/, 'Code may contain only letters, numbers, dashes and underscores.');

const name = (max = 120) => z.string().trim().min(1, 'Name is required.').max(max);
const optionalText = (max: number) => z.string().trim().max(max).optional().nullable();
const url = z.string().trim().url('Must be a valid URL.').max(500).optional().nullable();

// =====================================================================
// Categories
// =====================================================================

const categoryCreate = z.object({
  code,
  name: name(),
  parentId: z.string().uuid().optional().nullable(),
  description: optionalText(500),
  imageUrl: url,
  sortOrder: z.coerce.number().int().min(0).max(9999).default(0),
  isActive: z.boolean().default(true),
});

export const categoriesRouter = createCrudRouter({
  delegate: prisma.category,
  label: 'Category',
  uniqueFields: ['code'],
  optionSublabel: 'code',
  entity: 'category',
  createSchema: categoryCreate,
  updateSchema: categoryCreate.partial(),
  searchFields: ['name', 'code'],
  sortFields: ['name', 'code', 'sortOrder', 'createdAt'],
  defaultSort: 'sortOrder',
  filterSchema: z.object({
    parentId: z.string().uuid().optional(),
    isActive: z.coerce.boolean().optional(),
  }),
  buildWhere: (query) => ({
    ...(query.parentId ? { parentId: query.parentId as string } : {}),
    ...(query.isActive !== undefined ? { isActive: query.isActive as boolean } : {}),
  }),
  include: {
    parent: { select: { id: true, name: true } },
    _count: { select: { products: true } },
  },
  beforeUpdate: (data, existing) => {
    const payload = data as { parentId?: string | null };

    // A category cannot be its own parent — the tree walk would never end.
    if (payload.parentId && payload.parentId === (existing as { id: string }).id) {
      throw new BusinessRuleError('parentId', 'A category cannot be its own parent.');
    }

    return payload as Record<string, unknown>;
  },
  beforeDelete: async (existing) => {
    const id = (existing as { id: string }).id;

    const [products, children] = await Promise.all([
      prisma.product.count({ where: { categoryId: id, deletedAt: null } }),
      prisma.category.count({ where: { parentId: id, deletedAt: null } }),
    ]);

    await assertNotInUse(products, 'category', 'product');
    await assertNotInUse(children, 'category', 'sub-category');
  },
});

// =====================================================================
// Brands
// =====================================================================

const brandCreate = z.object({
  code,
  name: name(),
  company: optionalText(160),
  logoUrl: url,
  isActive: z.boolean().default(true),
});

export const brandsRouter = createCrudRouter({
  delegate: prisma.brand,
  label: 'Brand',
  uniqueFields: ['code'],
  optionSublabel: 'code',
  entity: 'brand',
  createSchema: brandCreate,
  updateSchema: brandCreate.partial(),
  searchFields: ['name', 'code', 'company'],
  sortFields: ['name', 'code', 'createdAt'],
  include: { _count: { select: { products: true } } },
  beforeDelete: async (existing) => {
    const count = await prisma.product.count({
      where: { brandId: (existing as { id: string }).id, deletedAt: null },
    });

    await assertNotInUse(count, 'brand', 'product');
  },
});

// =====================================================================
// Units of measure
// =====================================================================

const unitCreate = z.object({
  code: z.string().trim().min(1).max(10).regex(/^[A-Za-z0-9]+$/, 'Use letters and numbers only.'),
  name: name(50),
  decimalPlaces: z.coerce.number().int().min(0).max(3).default(0),
  isActive: z.boolean().default(true),
});

export const unitsRouter = createCrudRouter({
  delegate: prisma.unit,
  label: 'Unit',
  uniqueFields: ['code'],
  optionSublabel: 'code',
  entity: 'unit',
  createSchema: unitCreate,
  updateSchema: unitCreate.partial(),
  searchFields: ['name', 'code'],
  sortFields: ['code', 'name', 'createdAt'],
  defaultSort: 'code',
  include: { _count: { select: { products: true } } },
  beforeDelete: async (existing) => {
    const count = await prisma.product.count({
      where: { unitId: (existing as { id: string }).id, deletedAt: null },
    });

    await assertNotInUse(count, 'unit', 'product');
  },
});

// =====================================================================
// GST rates
// =====================================================================

const taxRateCreate = z.object({
  name: name(50),
  rate: z.coerce.number().min(0).max(100),
  cessRate: z.coerce.number().min(0).max(200).default(0),
  isDefault: z.boolean().default(false),
  isActive: z.boolean().default(true),
});

export const taxRatesRouter = createCrudRouter({
  delegate: prisma.taxRate,
  label: 'GST rate',
  entity: 'tax_rate',
  optionSublabel: 'rate',
  createSchema: taxRateCreate,
  updateSchema: taxRateCreate.partial(),
  searchFields: ['name'],
  sortFields: ['rate', 'name', 'createdAt'],
  defaultSort: 'rate',
  include: { _count: { select: { products: true } } },
  beforeCreate: async (data) => {
    const payload = data as { isDefault?: boolean };

    // Exactly one default: clear the previous one rather than end up with two
    // and a non-deterministic pick at product-create time.
    if (payload.isDefault) {
      await prisma.taxRate.updateMany({ where: { isDefault: true }, data: { isDefault: false } });
    }

    return payload as Record<string, unknown>;
  },
  beforeUpdate: async (data) => {
    const payload = data as { isDefault?: boolean };

    if (payload.isDefault) {
      await prisma.taxRate.updateMany({ where: { isDefault: true }, data: { isDefault: false } });
    }

    return payload as Record<string, unknown>;
  },
  beforeDelete: async (existing) => {
    const count = await prisma.product.count({
      where: { taxRateId: (existing as { id: string }).id, deletedAt: null },
    });

    await assertNotInUse(count, 'GST rate', 'product');
  },
});

// =====================================================================
// Areas
// =====================================================================

const areaCreate = z.object({
  code,
  name: name(),
  stateCode: z.string().trim().length(2, 'Select a state.'),
  city: optionalText(80),
  isActive: z.boolean().default(true),
});

export const areasRouter = createCrudRouter({
  delegate: prisma.area,
  label: 'Area',
  uniqueFields: ['code'],
  optionSublabel: 'code',
  entity: 'area',
  createSchema: areaCreate,
  updateSchema: areaCreate.partial(),
  searchFields: ['name', 'code', 'city'],
  sortFields: ['name', 'code', 'createdAt'],
  filterSchema: z.object({ stateCode: z.string().length(2).optional() }),
  buildWhere: (query) => (query.stateCode ? { stateCode: query.stateCode as string } : {}),
  include: { _count: { select: { routes: true } } },
  beforeDelete: async (existing) => {
    const count = await prisma.route.count({
      where: { areaId: (existing as { id: string }).id, deletedAt: null },
    });

    await assertNotInUse(count, 'area', 'route');
  },
});

// =====================================================================
// Routes (beats)
// =====================================================================

const routeCreate = z.object({
  areaId: z.string().uuid('Select an area.'),
  code,
  name: name(),
  visitDay: z.coerce.number().int().min(1).max(7).optional().nullable(),
  isActive: z.boolean().default(true),
});

export const routesRouter = createCrudRouter({
  delegate: prisma.route,
  label: 'Route',
  uniqueFields: ['code'],
  optionSublabel: 'code',
  entity: 'route',
  createSchema: routeCreate,
  updateSchema: routeCreate.partial(),
  searchFields: ['name', 'code'],
  sortFields: ['name', 'code', 'visitDay', 'createdAt'],
  filterSchema: z.object({
    areaId: z.string().uuid().optional(),
    visitDay: z.coerce.number().int().min(1).max(7).optional(),
  }),
  buildWhere: (query) => ({
    ...(query.areaId ? { areaId: query.areaId as string } : {}),
    ...(query.visitDay ? { visitDay: query.visitDay as number } : {}),
  }),
  include: {
    area: { select: { id: true, name: true, stateCode: true } },
    _count: { select: { retailers: true } },
  },
  beforeDelete: async (existing) => {
    const count = await prisma.retailer.count({
      where: { routeId: (existing as { id: string }).id, deletedAt: null },
    });

    await assertNotInUse(count, 'route', 'retailer');
  },
});

// =====================================================================
// Price lists
// =====================================================================

const priceListCreate = z.object({
  code,
  name: name(),
  isDefault: z.boolean().default(false),
  isActive: z.boolean().default(true),
  validFrom: z.coerce.date().optional().nullable(),
  validUntil: z.coerce.date().optional().nullable(),
});

export const priceListsRouter = createCrudRouter({
  delegate: prisma.priceList,
  label: 'Price list',
  uniqueFields: ['code'],
  optionSublabel: 'code',
  entity: 'price_list',
  createSchema: priceListCreate,
  updateSchema: priceListCreate.partial(),
  searchFields: ['name', 'code'],
  sortFields: ['name', 'code', 'createdAt'],
  include: { _count: { select: { items: true, retailers: true } } },
  beforeCreate: async (data) => {
    const payload = data as { isDefault?: boolean };

    if (payload.isDefault) {
      await prisma.priceList.updateMany({ where: { isDefault: true }, data: { isDefault: false } });
    }

    return payload as Record<string, unknown>;
  },
  beforeDelete: async (existing) => {
    const count = await prisma.retailer.count({
      where: { priceListId: (existing as { id: string }).id, deletedAt: null },
    });

    await assertNotInUse(count, 'price list', 'retailer');
  },
});

// =====================================================================
// Banners
// =====================================================================

const bannerCreate = z.object({
  title: name(160),
  subtitle: optionalText(300),
  imageUrl: imageReference,
  linkUrl: url,
  audience: z.enum(['BOTH', 'RETAILER', 'SALES_EXECUTIVE']).default('BOTH'),
  sortOrder: z.coerce.number().int().min(0).max(9999).default(0),
  validFrom: z.coerce.date().optional().nullable(),
  validUntil: z.coerce.date().optional().nullable(),
  isActive: z.boolean().default(true),
});

export const bannersRouter = createCrudRouter({
  delegate: prisma.banner,
  label: 'Banner',
  entity: 'banner',
  createSchema: bannerCreate,
  updateSchema: bannerCreate.partial(),
  searchFields: ['title', 'subtitle'],
  sortFields: ['sortOrder', 'title', 'createdAt'],
  defaultSort: 'sortOrder',
  roles: { read: ['SUPER_ADMIN', 'SALES_EXECUTIVE', 'RETAILER'], write: ['SUPER_ADMIN'] },
});

// =====================================================================
// Offers & schemes
// =====================================================================

/**
 * The base object is kept separate from its refinements so the update schema
 * can be derived with .partial(). Refinements produce a ZodEffects, which has
 * no .partial() — unwrapping it with chained .innerType() calls silently
 * breaks the moment a refinement is added or reordered.
 */
const offerBase = z.object({
  code,
  name: name(160),
  description: optionalText(1000),
  type: z.enum(['FLAT_DISCOUNT', 'PERCENT_DISCOUNT', 'BUY_X_GET_Y', 'FREE_SHIPPING', 'BUNDLE']),
  scope: z.enum(['ALL', 'CATEGORY', 'BRAND', 'PRODUCT', 'RETAILER', 'RETAILER_GROUP']).default('ALL'),
  imageUrl: url,
  discountValue: z.coerce.number().min(0).default(0),
  maxDiscount: z.coerce.number().min(0).optional().nullable(),
  minOrderValue: z.coerce.number().min(0).default(0),
  minOrderQty: z.coerce.number().min(0).default(0),
  buyQuantity: z.coerce.number().min(0).optional().nullable(),
  getQuantity: z.coerce.number().min(0).optional().nullable(),
  freeProductId: z.string().uuid().optional().nullable(),
  validFrom: z.coerce.date(),
  validUntil: z.coerce.date(),
  usageLimit: z.coerce.number().int().min(1).optional().nullable(),
  priority: z.coerce.number().int().min(0).max(999).default(0),
  isActive: z.boolean().default(true),
});

const offerCreate = offerBase
  .refine((data) => data.validUntil > data.validFrom, {
    message: 'The end date must be after the start date.',
    path: ['validUntil'],
  })
  .refine((data) => data.type !== 'PERCENT_DISCOUNT' || data.discountValue <= 100, {
    message: 'A percentage discount cannot exceed 100%.',
    path: ['discountValue'],
  })
  .refine(
    // Buy X Get Y is meaningless without both quantities, and an offer that
    // silently does nothing is worse than one that refuses to save.
    (data) => data.type !== 'BUY_X_GET_Y' || (!!data.buyQuantity && !!data.getQuantity),
    { message: 'Buy X Get Y needs both a buy quantity and a get quantity.', path: ['buyQuantity'] },
  );

const offerUpdate = offerBase.partial().refine(
  (data) => !data.validFrom || !data.validUntil || data.validUntil > data.validFrom,
  { message: 'The end date must be after the start date.', path: ['validUntil'] },
);

export const offersRouter = createCrudRouter({
  delegate: prisma.offer,
  label: 'Offer',
  uniqueFields: ['code'],
  optionSublabel: 'code',
  entity: 'offer',
  createSchema: offerCreate,
  updateSchema: offerUpdate,
  searchFields: ['name', 'code', 'description'],
  sortFields: ['name', 'validFrom', 'validUntil', 'priority', 'createdAt'],
  defaultSort: 'validFrom',
  defaultOrder: 'desc',
  filterSchema: z.object({
    type: z.string().optional(),
    active: z.coerce.boolean().optional(),
  }),
  buildWhere: (query) => ({
    ...(query.type ? { type: query.type as never } : {}),
    // "Currently running" means active AND inside its validity window —
    // filtering on isActive alone would list expired offers as live.
    ...(query.active
      ? { isActive: true, validFrom: { lte: new Date() }, validUntil: { gte: new Date() } }
      : {}),
  }),
  roles: { read: ['SUPER_ADMIN', 'SALES_EXECUTIVE', 'RETAILER'], write: ['SUPER_ADMIN'] },
});

// =====================================================================

const router = Router();

router.use('/categories', categoriesRouter);
router.use('/brands', brandsRouter);
router.use('/units', unitsRouter);
router.use('/tax-rates', taxRatesRouter);
router.use('/areas', areasRouter);
router.use('/routes', routesRouter);
router.use('/price-lists', priceListsRouter);
router.use('/banners', bannersRouter);
router.use('/offers', offersRouter);

export default router;
