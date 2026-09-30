import ExcelJS from 'exceljs';
import { Router } from 'express';
import { z } from 'zod';
import { recordAudit } from '../../lib/audit';
import { asyncHandler, ok } from '../../lib/http';
import { currentUser, requireRole } from '../../middleware/auth';
import { exportLimiter } from '../../middleware/rateLimit';
import { validateQuery } from '../../middleware/validate';
import { availableDimensions, runSalesReport, type Dimension, type Metric } from './reports.service';

const router = Router();

const DIMENSION_VALUES = [
  'retailer', 'product', 'category', 'brand', 'area', 'route',
  'salesExecutive', 'date', 'week', 'month', 'shopType', 'state',
] as const;

const reportQuery = z.object({
  dimension: z.enum(DIMENSION_VALUES).default('retailer'),
  from: z.coerce.date().optional(),
  to: z.coerce.date().optional(),
  includeCancelled: z.coerce.boolean().default(false),
  retailerId: z.string().uuid().optional(),
  salesExecutiveId: z.string().uuid().optional(),
  categoryId: z.string().uuid().optional(),
  brandId: z.string().uuid().optional(),
  areaId: z.string().uuid().optional(),
  sortBy: z.enum(['revenue', 'weightKg', 'volumeLtr', 'quantity', 'orders']).optional(),
  limit: z.coerce.number().int().min(1).max(1000).optional(),
});

/**
 * Scope the report to the caller.
 *
 * An executive's report covers their own book only — otherwise the reports
 * screen becomes a way around the row-level scoping applied everywhere else.
 */
function scopedFilters(req: Parameters<typeof currentUser>[0], query: z.infer<typeof reportQuery>) {
  const user = currentUser(req);

  return {
    tenantId: user.tenantId,
    ...query,
    dimension: query.dimension as Dimension,
    sortBy: query.sortBy as Metric | undefined,
    ...(user.role === 'SALES_EXECUTIVE'
      ? { salesExecutiveId: user.salesExecutiveId ?? '__none__' }
      : {}),
    ...(user.role === 'RETAILER' ? { retailerId: user.retailerId ?? '__none__' } : {}),
  };
}

/** The dimension picker, served from the engine so the two cannot diverge. */
router.get(
  '/dimensions',
  asyncHandler(async (_req, res) => ok(res, availableDimensions())),
);

/**
 * GET /reports/sales?dimension=retailer&from=…&to=…
 *
 * Covers every "… wise" report in one endpoint: retailer, product, category,
 * brand, area, beat, salesperson, date, week, month, shop type and state —
 * each returning KG, volume, quantity, revenue and tax.
 */
router.get(
  '/sales',
  validateQuery(reportQuery),
  asyncHandler(async (req, res) => {
    const query = req.query as unknown as z.infer<typeof reportQuery>;
    const result = await runSalesReport(scopedFilters(req, query));

    return ok(res, result);
  }),
);

/**
 * GET /reports/sales/export.xlsx
 *
 * A real workbook rather than CSV: currency and weight get number formats, so
 * the file opens in Excel already summing and sorting correctly instead of
 * needing every column retyped.
 */
router.get(
  '/sales/export.xlsx',
  requireRole('SUPER_ADMIN', 'SALES_EXECUTIVE'),
  exportLimiter,
  validateQuery(reportQuery),
  asyncHandler(async (req, res) => {
    const query = req.query as unknown as z.infer<typeof reportQuery>;
    const report = await runSalesReport(scopedFilters(req, query));

    const workbook = new ExcelJS.Workbook();
    workbook.creator = 'Distribution SFA';
    workbook.created = new Date();

    const sheet = workbook.addWorksheet(`${report.dimensionLabel} wise`, {
      views: [{ state: 'frozen', ySplit: 1 }],
    });

    sheet.columns = [
      { header: report.dimensionLabel, key: 'name', width: 34 },
      { header: 'Code', key: 'detail', width: 16 },
      { header: 'Orders', key: 'orders', width: 10 },
      { header: 'Quantity', key: 'quantity', width: 12 },
      { header: 'Weight (KG)', key: 'weightKg', width: 14 },
      { header: 'Volume (LTR)', key: 'volumeLtr', width: 14 },
      { header: 'Taxable', key: 'taxable', width: 15 },
      { header: 'Tax', key: 'tax', width: 14 },
      { header: 'Revenue', key: 'revenue', width: 16 },
      { header: 'Share %', key: 'sharePercent', width: 10 },
    ];

    sheet.getRow(1).font = { bold: true };
    sheet.getRow(1).fill = {
      type: 'pattern', pattern: 'solid', fgColor: { argb: 'FF1E5F8E' },
    };
    sheet.getRow(1).font = { bold: true, color: { argb: 'FFFFFFFF' } };

    for (const row of report.rows) {
      sheet.addRow(row);
    }

    const totalRow = sheet.addRow({
      name: 'TOTAL',
      detail: '',
      orders: report.totals.orders,
      quantity: report.totals.quantity,
      weightKg: report.totals.weightKg,
      volumeLtr: report.totals.volumeLtr,
      taxable: report.totals.taxable,
      tax: report.totals.tax,
      revenue: report.totals.revenue,
      sharePercent: 100,
    });
    totalRow.font = { bold: true };
    totalRow.border = { top: { style: 'double' } };

    // Indian currency and 3-decimal weights, so the numbers are usable as
    // numbers rather than text.
    sheet.getColumn('weightKg').numFmt = '#,##0.000';
    sheet.getColumn('volumeLtr').numFmt = '#,##0.000';
    sheet.getColumn('taxable').numFmt = '₹#,##0.00';
    sheet.getColumn('tax').numFmt = '₹#,##0.00';
    sheet.getColumn('revenue').numFmt = '₹#,##0.00';
    sheet.getColumn('sharePercent').numFmt = '0.00"%"';
    sheet.getColumn('quantity').numFmt = '#,##0.###';

    sheet.autoFilter = { from: 'A1', to: { row: 1, column: sheet.columns.length } };

    await recordAudit({
      action: 'exported',
      entityType: 'report',
      description: `Exported ${report.dimensionLabel}-wise sales (${report.rows.length} rows)`,
      ipAddress: req.ip,
    });

    const filename = `sales-${query.dimension}-${new Date().toISOString().slice(0, 10)}.xlsx`;

    res.setHeader(
      'Content-Type',
      'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
    );
    res.setHeader('Content-Disposition', `attachment; filename="${filename}"`);

    await workbook.xlsx.write(res);
    res.end();
  }),
);

/** CSV fallback for anything that cannot open a workbook. */
router.get(
  '/sales/export.csv',
  requireRole('SUPER_ADMIN', 'SALES_EXECUTIVE'),
  exportLimiter,
  validateQuery(reportQuery),
  asyncHandler(async (req, res) => {
    const query = req.query as unknown as z.infer<typeof reportQuery>;
    const report = await runSalesReport(scopedFilters(req, query));

    const headings = [
      report.dimensionLabel, 'Code', 'Orders', 'Quantity', 'Weight (KG)',
      'Volume (LTR)', 'Taxable', 'Tax', 'Revenue', 'Share %',
    ];

    const lines = [headings.map(csvCell).join(',')];

    for (const row of report.rows) {
      lines.push([
        row.name, row.detail ?? '', row.orders, row.quantity, row.weightKg,
        row.volumeLtr, row.taxable, row.tax, row.revenue, row.sharePercent,
      ].map(csvCell).join(','));
    }

    lines.push([
      'TOTAL', '', report.totals.orders, report.totals.quantity, report.totals.weightKg,
      report.totals.volumeLtr, report.totals.taxable, report.totals.tax, report.totals.revenue, 100,
    ].map(csvCell).join(','));

    // UTF-8 BOM so Excel renders the rupee sign and Indian names correctly
    // rather than as mojibake.
    const csv = `﻿${lines.join('\r\n')}`;
    const filename = `sales-${query.dimension}-${new Date().toISOString().slice(0, 10)}.csv`;

    res.setHeader('Content-Type', 'text/csv; charset=utf-8');
    res.setHeader('Content-Disposition', `attachment; filename="${filename}"`);
    res.send(csv);
  }),
);

/**
 * Escape a CSV cell.
 *
 * A cell beginning =, +, - or @ is evaluated as a formula when the file opens
 * in Excel, so "-1+1+cmd|'/c calc'!A1" becomes code execution on the
 * accountant's PC. Plain numbers are exempt — margins and balances are
 * legitimately negative here, and quoting them would break SUM() in the sheet.
 */
function csvCell(value: unknown): string {
  const text = String(value ?? '');

  if (/^[-+]?[0-9][0-9,]*(\.[0-9]+)?%?$/.test(text)) return text;

  const escaped = text.replace(/"/g, '""');
  const needsPrefix = text !== '' && '=+-@\t\r'.includes(text[0]!);

  return `"${needsPrefix ? `'${escaped}` : escaped}"`;
}

export default router;
