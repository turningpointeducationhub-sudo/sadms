import type { Response } from 'express';
import { Router } from 'express';
import { z } from 'zod';
import { prisma } from '../../db/prisma';
import { recordAudit } from '../../lib/audit';
import { ConflictError, NotFoundError } from '../../lib/errors';
import { asyncHandler } from '../../lib/http';
import { logger } from '../../lib/logger';
import type { Doc } from '../../lib/pdf/documentBuilder';
import { currentUser } from '../../middleware/auth';
import { exportLimiter } from '../../middleware/rateLimit';
import { validateParams } from '../../middleware/validate';
import {
  buildDeliveryChallan, buildPurchaseOrder, buildTaxInvoice,
  type DocumentOrder, type DocumentTenant,
} from './documents.service';

/**
 * Printable documents.
 *
 * Streamed straight to the response rather than written to disk: these are
 * regenerated from the order every time, so there is no file to keep in sync
 * when an address is corrected, and nothing to clean up.
 */
const router = Router();

const idParam = z.object({ id: z.string().uuid('Invalid order identifier.') });

/** Row-level scoping, matching the orders module exactly. */
function scope(req: Parameters<typeof currentUser>[0]): Record<string, unknown> {
  const user = currentUser(req);

  if (user.role === 'SALES_EXECUTIVE') return { salesExecutiveId: user.salesExecutiveId ?? '__none__' };
  if (user.role === 'RETAILER') return { retailerId: user.retailerId ?? '__none__' };

  return {};
}

const orderInclude = {
  retailer: { select: { shopName: true, code: true, phone: true, gstin: true } },
  deliveryAddress: true,
  salesExecutive: { select: { employeeCode: true, user: { select: { name: true } } } },
  items: { orderBy: { createdAt: 'asc' } },
} as const;

async function loadOrder(req: Parameters<typeof currentUser>[0], orderId: string) {
  const order = await prisma.order.findFirst({
    where: { AND: [{ id: orderId, deletedAt: null }, scope(req)] },
    include: orderInclude,
  });

  // 404 rather than 403 — a document URL must not confirm that an order
  // belonging to someone else exists.
  if (!order) throw new NotFoundError('Order');

  const tenant = await prisma.tenant.findUniqueOrThrow({
    where: { id: currentUser(req).tenantId },
    select: {
      name: true, legalName: true, gstin: true, stateCode: true,
      addressLine1: true, addressLine2: true, city: true, pincode: true,
      phone: true, email: true,
    },
  });

  return { order: order as unknown as DocumentOrder, tenant: tenant as DocumentTenant };
}

/**
 * Stream a document to the client.
 *
 * `inline` opens it in the browser's viewer, which is what someone clicking
 * "Invoice" expects; `?download=1` forces a save instead.
 */
function stream(res: Response, doc: Doc, filename: string, download: boolean): void {
  res.setHeader('Content-Type', 'application/pdf');
  res.setHeader(
    'Content-Disposition',
    `${download ? 'attachment' : 'inline'}; filename="${filename}"`,
  );
  // Documents are regenerated per request and may contain corrected details.
  res.setHeader('Cache-Control', 'private, no-store');

  doc.on('error', (error: Error) => {
    logger.error({ err: error, filename }, 'PDF generation failed');
    if (!res.headersSent) res.status(500).end();
  });

  doc.pipe(res);
  doc.end();
}

// ---- Tax invoice ------------------------------------------------------
router.get(
  '/orders/:id/invoice.pdf',
  exportLimiter,
  validateParams(idParam),
  asyncHandler(async (req, res) => {
    const { order, tenant } = await loadOrder(req, req.params.id!);

    const invoice = await prisma.invoice.findUnique({
      where: { orderId: req.params.id },
      select: {
        invoiceNumber: true, invoiceDate: true, dueDate: true,
        isInterState: true, placeOfSupply: true,
      },
    });

    // An invoice exists only from dispatch onward. Generating one earlier
    // would create a tax document for goods that have not moved.
    if (!invoice) {
      throw new ConflictError(
        'No invoice yet — a tax invoice is raised when the order is dispatched.',
      );
    }

    await recordAudit({
      action: 'printed',
      entityType: 'invoice',
      entityId: req.params.id,
      description: `Printed tax invoice ${invoice.invoiceNumber}`,
      ipAddress: req.ip,
    });

    stream(
      res,
      buildTaxInvoice(order, invoice, tenant),
      `${invoice.invoiceNumber.replace(/\//g, '-')}.pdf`,
      req.query.download === '1',
    );
  }),
);

// ---- Purchase order ---------------------------------------------------
router.get(
  '/orders/:id/purchase-order.pdf',
  exportLimiter,
  validateParams(idParam),
  asyncHandler(async (req, res) => {
    const { order, tenant } = await loadOrder(req, req.params.id!);

    await recordAudit({
      action: 'printed',
      entityType: 'order',
      entityId: req.params.id,
      description: `Printed purchase order ${order.orderNumber}`,
      ipAddress: req.ip,
    });

    stream(
      res,
      buildPurchaseOrder(order, tenant),
      `${order.orderNumber.replace(/\//g, '-')}-PO.pdf`,
      req.query.download === '1',
    );
  }),
);

// ---- Delivery challan -------------------------------------------------
router.get(
  '/orders/:id/challan.pdf',
  exportLimiter,
  validateParams(idParam),
  asyncHandler(async (req, res) => {
    const { order, tenant } = await loadOrder(req, req.params.id!);

    await recordAudit({
      action: 'printed',
      entityType: 'order',
      entityId: req.params.id,
      description: `Printed delivery challan for ${order.orderNumber}`,
      ipAddress: req.ip,
    });

    stream(
      res,
      buildDeliveryChallan(order, tenant),
      `${order.orderNumber.replace(/\//g, '-')}-DC.pdf`,
      req.query.download === '1',
    );
  }),
);

export default router;
