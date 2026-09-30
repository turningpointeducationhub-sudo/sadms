import ExcelJS from 'exceljs';
import { Router } from 'express';
import { z } from 'zod';
import { prisma } from '../../db/prisma';
import { recordAudit } from '../../lib/audit';
import { createCrudRouter } from '../../lib/crud';
import { BusinessRuleError } from '../../lib/errors';
import { asyncHandler, ok } from '../../lib/http';
import { assertTenantOwns } from '../../lib/tenantGuard';
import { currentUser, requireRole } from '../../middleware/auth';
import { exportLimiter } from '../../middleware/rateLimit';
import { validateQuery } from '../../middleware/validate';
import { calculateIncentives, type IncentiveBasis } from './incentives.service';

const router = Router();

// =====================================================================
// Incentive rules — CRUD
// =====================================================================

const ruleBase = z.object({
  name: z.string().trim().min(1, 'Give the scheme a name.').max(160),
  period: z.enum(['DAILY', 'WEEKLY', 'MONTHLY', 'QUARTERLY', 'YEARLY']).default('MONTHLY'),
  metric: z.enum(['WEIGHT_KG', 'REVENUE', 'ORDER_COUNT', 'RETAILER_COUNT']).default('WEIGHT_KG'),

  basis: z.enum(['TARGET_SLAB', 'PER_KG', 'PER_UNIT', 'PER_REVENUE', 'THRESHOLD']).default('TARGET_SLAB'),
  scope: z.enum(['ALL', 'PRODUCT', 'CATEGORY', 'BRAND']).default('ALL'),

  productId: z.string().uuid().optional().nullable(),
  categoryId: z.string().uuid().optional().nullable(),
  brandId: z.string().uuid().optional().nullable(),

  fromPercent: z.coerce.number().min(0).max(1000).default(0),
  toPercent: z.coerce.number().min(0).max(1000).optional().nullable(),

  incentiveAmount: z.coerce.number().min(0).max(99_999_999).default(0),
  ratePerUnit: z.coerce.number().min(0).max(99_999).default(0),
  minQuantity: z.coerce.number().min(0).max(9_999_999).default(0),
  maxPayout: z.coerce.number().min(0).max(99_999_999).optional().nullable(),

  priority: z.coerce.number().int().min(0).max(999).default(0),
  isActive: z.boolean().default(true),
  validFrom: z.coerce.date().optional().nullable(),
  validUntil: z.coerce.date().optional().nullable(),
});

/**
 * Cross-field rules the schema alone cannot express.
 *
 * A scheme that silently pays nothing is worse than one that refuses to save,
 * so each of these is a hard rejection rather than a warning.
 */
function assertRuleIsCoherent(data: z.infer<typeof ruleBase>): void {
  if (data.scope === 'PRODUCT' && !data.productId) {
    throw new BusinessRuleError('productId', 'Choose the product this scheme applies to.');
  }
  if (data.scope === 'CATEGORY' && !data.categoryId) {
    throw new BusinessRuleError('categoryId', 'Choose the category this scheme applies to.');
  }
  if (data.scope === 'BRAND' && !data.brandId) {
    throw new BusinessRuleError('brandId', 'Choose the brand this scheme applies to.');
  }

  if (data.basis === 'THRESHOLD') {
    // Without a bar the rule would pay in every period that had any sale at
    // all, which is a very expensive way to express "no scheme".
    if (data.minQuantity <= 0) {
      throw new BusinessRuleError(
        'minQuantity',
        'Set the quantity that must be reached in each period — e.g. 500 for a 500 KG daily scheme.',
      );
    }
    if (data.incentiveAmount <= 0 && data.ratePerUnit <= 0) {
      throw new BusinessRuleError(
        'incentiveAmount',
        'Set the amount paid for each period that clears the threshold.',
      );
    }
  } else if (data.basis === 'TARGET_SLAB') {
    if (data.incentiveAmount <= 0 && data.ratePerUnit <= 0) {
      throw new BusinessRuleError(
        'incentiveAmount',
        'A target slab must pay either a flat amount or a rate per unit.',
      );
    }
    if (data.toPercent !== null && data.toPercent !== undefined && data.toPercent <= data.fromPercent) {
      throw new BusinessRuleError('toPercent', 'The upper band must be above the lower band.');
    }
    // A slab measures achievement against a target, which only exists for the
    // whole book — scoping it to one product would compare unlike things.
    if (data.scope !== 'ALL') {
      throw new BusinessRuleError(
        'scope',
        'A target slab is measured against the overall target, so it cannot be scoped to a product, category or brand.',
      );
    }
  } else if (data.ratePerUnit <= 0 && data.incentiveAmount <= 0) {
    throw new BusinessRuleError('ratePerUnit', 'Set a rate — this scheme would pay nothing.');
  }

  if (data.basis === 'PER_REVENUE' && data.ratePerUnit > 100) {
    throw new BusinessRuleError('ratePerUnit', 'A revenue share is a percentage and cannot exceed 100.');
  }

  if (data.validFrom && data.validUntil && data.validUntil <= data.validFrom) {
    throw new BusinessRuleError('validUntil', 'The end date must be after the start date.');
  }
}

/** Clears the scope ids that do not belong to the chosen scope. */
async function prepareRule(data: z.infer<typeof ruleBase>, tenantId: string) {
  assertRuleIsCoherent(data);

  await assertTenantOwns(tenantId, [
    { field: 'productId', model: 'product', id: data.productId, label: 'product' },
    { field: 'categoryId', model: 'category', id: data.categoryId, label: 'category' },
    { field: 'brandId', model: 'brand', id: data.brandId, label: 'brand' },
  ]);

  return {
    ...data,
    // Leaving a stale categoryId on a PRODUCT-scoped rule would make the
    // admin screen show a scope the engine does not actually use.
    productId: data.scope === 'PRODUCT' ? data.productId : null,
    categoryId: data.scope === 'CATEGORY' ? data.categoryId : null,
    brandId: data.scope === 'BRAND' ? data.brandId : null,
  };
}

const rulesRouter = createCrudRouter({
  delegate: prisma.incentiveRule,
  label: 'Incentive rule',
  entity: 'incentive_rule',
  optionLabel: 'name',
  createSchema: ruleBase,
  updateSchema: ruleBase.partial(),
  searchFields: ['name'],
  sortFields: ['name', 'priority', 'basis', 'createdAt'],
  defaultSort: 'priority',
  defaultOrder: 'desc',
  filterSchema: z.object({
    basis: z.string().optional(),
    scope: z.string().optional(),
    isActive: z.coerce.boolean().optional(),
  }),
  buildWhere: (query) => ({
    ...(query.basis ? { basis: query.basis as never } : {}),
    ...(query.scope ? { scope: query.scope as never } : {}),
    ...(query.isActive !== undefined ? { isActive: query.isActive as boolean } : {}),
  }),
  include: {
    product: { select: { id: true, name: true, sku: true } },
    category: { select: { id: true, name: true } },
    brand: { select: { id: true, name: true } },
  },
  roles: { read: ['SUPER_ADMIN'], write: ['SUPER_ADMIN'], delete: ['SUPER_ADMIN'] },
  beforeCreate: (data, req) =>
    prepareRule(data as z.infer<typeof ruleBase>, currentUser(req).tenantId) as never,
  beforeUpdate: (data, existing, req) => {
    // A PATCH may omit fields, so the coherence check runs against the merged
    // record rather than the fragment that was sent.
    const merged = { ...(existing as object), ...(data as object) } as z.infer<typeof ruleBase>;

    return prepareRule(merged, currentUser(req).tenantId) as never;
  },
});

router.use('/rules', rulesRouter);

// =====================================================================
// Calculation
// =====================================================================

const calculationQuery = z.object({
  from: z.coerce.date().optional(),
  to: z.coerce.date().optional(),
  salesExecutiveId: z.string().uuid().optional(),
  areaId: z.string().uuid().optional(),
  productId: z.string().uuid().optional(),
  categoryId: z.string().uuid().optional(),
  brandId: z.string().uuid().optional(),
  basis: z.enum(['TARGET_SLAB', 'PER_KG', 'PER_UNIT', 'PER_REVENUE', 'THRESHOLD']).optional(),
  /** Dashboards set this to see schemes still short of their bar. */
  includeUnearned: z.coerce.boolean().optional(),
});

async function resolveFilters(req: Parameters<typeof currentUser>[0], query: z.infer<typeof calculationQuery>) {
  const user = currentUser(req);
  const now = new Date();

  // Day and month boundaries are the tenant's, not the server's — see the note
  // on bucketing in incentives.service.ts.
  const tenant = await prisma.tenant.findUnique({
    where: { id: user.tenantId },
    select: { timezone: true },
  });

  const from = query.from ?? new Date(now.getFullYear(), now.getMonth(), 1);
  const to = query.to ?? now;

  // Inclusive of the whole end day — what a user picking a date means.
  const end = new Date(to);
  end.setHours(23, 59, 59, 999);

  return {
    tenantId: user.tenantId,
    timezone: tenant?.timezone ?? 'Asia/Kolkata',
    from,
    to: end,
    // An executive may only ever see their own incentive.
    salesExecutiveId:
      user.role === 'SALES_EXECUTIVE'
        ? (user.salesExecutiveId ?? '__none__')
        : query.salesExecutiveId,
    areaId: query.areaId,
    productId: query.productId,
    categoryId: query.categoryId,
    brandId: query.brandId,
    basis: query.basis as IncentiveBasis | undefined,
    includeUnearned: query.includeUnearned ?? false,
  };
}

/**
 * GET /incentives/calculate
 *
 * Per-executive payout with a line for every rule that contributed, so the
 * figure can be explained to the person being paid rather than asserted.
 */
router.get(
  '/calculate',
  requireRole('SUPER_ADMIN', 'SALES_EXECUTIVE'),
  validateQuery(calculationQuery),
  asyncHandler(async (req, res) => {
    const query = req.query as unknown as z.infer<typeof calculationQuery>;
    const result = await calculateIncentives(await resolveFilters(req, query));

    return ok(res, result);
  }),
);

/** Excel export — one row per rule contribution, plus a per-executive total. */
router.get(
  '/calculate/export.xlsx',
  requireRole('SUPER_ADMIN'),
  exportLimiter,
  validateQuery(calculationQuery),
  asyncHandler(async (req, res) => {
    const query = req.query as unknown as z.infer<typeof calculationQuery>;
    const result = await calculateIncentives(await resolveFilters(req, query));

    const workbook = new ExcelJS.Workbook();
    workbook.creator = 'Distribution SFA';

    const sheet = workbook.addWorksheet('Incentives', { views: [{ state: 'frozen', ySplit: 1 }] });

    sheet.columns = [
      { header: 'Employee Code', key: 'employeeCode', width: 16 },
      { header: 'Sales Executive', key: 'name', width: 26 },
      { header: 'Scheme', key: 'ruleName', width: 32 },
      { header: 'Basis', key: 'basis', width: 14 },
      { header: 'Applies To', key: 'scopeLabel', width: 24 },
      { header: 'Qualifying KG', key: 'qualifyingWeightKg', width: 15 },
      { header: 'Qualifying Units', key: 'qualifyingQuantity', width: 16 },
      { header: 'Qualifying Revenue', key: 'qualifyingRevenue', width: 18 },
      { header: 'Rate', key: 'rate', width: 12 },
      { header: 'Achievement %', key: 'achievementPercent', width: 15 },
      { header: 'Threshold', key: 'threshold', width: 12 },
      { header: 'Qualifying Periods', key: 'qualifyingPeriods', width: 18 },
      { header: 'Longest Streak', key: 'longestStreak', width: 15 },
      { header: 'Incentive', key: 'amount', width: 15 },
    ];

    sheet.getRow(1).font = { bold: true, color: { argb: 'FFFFFFFF' } };
    sheet.getRow(1).fill = { type: 'pattern', pattern: 'solid', fgColor: { argb: 'FF1E5F8E' } };

    for (const executive of result.executives) {
      for (const contribution of executive.contributions) {
        sheet.addRow({
          employeeCode: executive.employeeCode,
          name: executive.name,
          ruleName: contribution.ruleName,
          basis: contribution.basis.replace(/_/g, ' '),
          scopeLabel: contribution.scopeLabel,
          qualifyingWeightKg: contribution.qualifyingWeightKg,
          qualifyingQuantity: contribution.qualifyingQuantity,
          qualifyingRevenue: contribution.qualifyingRevenue,
          rate: contribution.rate,
          achievementPercent: contribution.achievementPercent ?? '',
          threshold: contribution.threshold ?? '',
          qualifyingPeriods: contribution.qualifyingPeriods ?? '',
          longestStreak: contribution.longestStreak ?? '',
          amount: contribution.amount,
        });
      }

      // Subtotal per executive — this is the number that gets paid, so it must
      // be visible without the reader summing the rows themselves.
      const subtotal = sheet.addRow({
        name: `${executive.name} — total`,
        amount: executive.totalIncentive,
      });
      subtotal.font = { bold: true };
      subtotal.fill = { type: 'pattern', pattern: 'solid', fgColor: { argb: 'FFEEF3F7' } };
    }

    const grand = sheet.addRow({ name: 'GRAND TOTAL', amount: result.totals.incentive });
    grand.font = { bold: true };
    grand.border = { top: { style: 'double' } };

    sheet.getColumn('qualifyingWeightKg').numFmt = '#,##0.000';
    sheet.getColumn('qualifyingRevenue').numFmt = '₹#,##0.00';
    sheet.getColumn('amount').numFmt = '₹#,##0.00';
    sheet.getColumn('achievementPercent').numFmt = '0.0"%"';

    await recordAudit({
      action: 'exported',
      entityType: 'incentive',
      description: `Exported incentives for ${result.executives.length} executive(s)`,
      ipAddress: req.ip,
    });

    const filename = `incentives-${new Date().toISOString().slice(0, 10)}.xlsx`;

    res.setHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    res.setHeader('Content-Disposition', `attachment; filename="${filename}"`);

    await workbook.xlsx.write(res);
    res.end();
  }),
);

export default router;
