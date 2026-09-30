import { ORDER_STATUS_TRANSITIONS, type OrderStatus } from '@sfa/shared';
import { Router } from 'express';
import { z } from 'zod';
import { prisma } from '../../db/prisma';
import { recordAudit } from '../../lib/audit';
import { ForbiddenError, NotFoundError } from '../../lib/errors';
import { asyncHandler, created, ok, paginated } from '../../lib/http';
import { buildMeta, buildOrderBy, buildSearch, listQuerySchema, skipTake } from '../../lib/pagination';
import { assertTenantOwns } from '../../lib/tenantGuard';
import { currentUser, requireRole } from '../../middleware/auth';
import { validateBody, validateParams, validateQuery } from '../../middleware/validate';
import { createOrder, orderInclude, transitionOrder } from './order.service';

const router = Router();

const idParam = z.object({ id: z.string().uuid('Invalid order identifier.') });

const createSchema = z.object({
  retailerId: z.string().uuid('Select a retailer.'),
  items: z
    .array(
      z.object({
        productId: z.string().uuid(),
        quantity: z.coerce.number().positive('Quantity must be greater than zero.').max(1_000_000),
        discountPercent: z.coerce.number().min(0).max(100).optional(),
      }),
    )
    .min(1, 'Add at least one product to the order.')
    .max(200, 'An order may contain at most 200 lines.'),
  notes: z.string().trim().max(1000).optional().nullable(),
  expectedDate: z.coerce.date().optional().nullable(),
});

const transitionSchema = z.object({
  status: z.enum([
    'APPROVED', 'PACKED', 'DISPATCHED', 'OUT_FOR_DELIVERY', 'DELIVERED', 'CANCELLED', 'REJECTED',
  ]),
  remarks: z.string().trim().max(500).optional().nullable(),
});

const orderFilters = listQuerySchema.extend({
  status: z.string().optional(),
  retailerId: z.string().uuid().optional(),
  salesExecutiveId: z.string().uuid().optional(),
  from: z.coerce.date().optional(),
  to: z.coerce.date().optional(),
});

const SORTABLE = ['orderDate', 'orderNumber', 'totalAmount', 'totalWeightKg', 'status'] as const;

/**
 * Row-level scoping.
 *
 * An executive sees the orders they raised; a retailer sees only their own.
 * Applied in the query and re-checked on the detail route, because filtering
 * a list is not access control on its own.
 */
function scope(req: Parameters<typeof currentUser>[0]): Record<string, unknown> {
  const user = currentUser(req);

  if (user.role === 'SALES_EXECUTIVE') return { salesExecutiveId: user.salesExecutiveId ?? '__none__' };
  if (user.role === 'RETAILER') return { retailerId: user.retailerId ?? '__none__' };

  return {};
}

// ---- LIST -------------------------------------------------------------
router.get(
  '/',
  validateQuery(orderFilters),
  asyncHandler(async (req, res) => {
    const query = req.query as unknown as z.infer<typeof orderFilters>;

    const where = {
      AND: [
        { deletedAt: null },
        scope(req),
        ...buildSearch(query.search, ['orderNumber', 'retailer.shopName', 'retailer.code']),
        query.status ? { status: query.status as OrderStatus } : {},
        query.retailerId ? { retailerId: query.retailerId } : {},
        query.salesExecutiveId ? { salesExecutiveId: query.salesExecutiveId } : {},
        query.from ? { orderDate: { gte: query.from } } : {},
        // `to` is inclusive of the whole day, which is what a user picking a
        // date on a filter means.
        query.to ? { orderDate: { lte: new Date(query.to.getTime() + 86_399_999) } } : {},
      ],
    };

    const { skip, take } = skipTake(query.page, query.perPage);

    const [items, total] = await Promise.all([
      prisma.order.findMany({
        where,
        include: {
          retailer: { select: { id: true, code: true, shopName: true } },
          salesExecutive: { select: { id: true, employeeCode: true, user: { select: { name: true } } } },
          invoice: { select: { invoiceNumber: true } },
        },
        // Newest first: an order screen is opened to see what just came in.
        orderBy: buildOrderBy(query.sort, query.order, SORTABLE, 'orderDate', 'desc'),
        skip,
        take,
      }),
      prisma.order.count({ where }),
    ]);

    return paginated(res, items, buildMeta(total, query.page, query.perPage));
  }),
);

// ---- READ -------------------------------------------------------------
router.get(
  '/:id',
  validateParams(idParam),
  asyncHandler(async (req, res) => {
    const order = await prisma.order.findFirst({
      where: { AND: [{ id: req.params.id, deletedAt: null }, scope(req)] },
      include: orderInclude,
    });

    // 404 rather than 403 — confirming an order exists but is not yours still
    // leaks that it exists.
    if (!order) throw new NotFoundError('Order');

    return ok(res, {
      ...order,
      // The UI needs to know which buttons to show without duplicating the
      // state machine on the client.
      allowedTransitions: ORDER_STATUS_TRANSITIONS[order.status as OrderStatus] ?? [],
    });
  }),
);

// ---- CREATE -----------------------------------------------------------
router.post(
  '/',
  validateBody(createSchema),
  asyncHandler(async (req, res) => {
    const user = currentUser(req);
    const body = req.body as z.infer<typeof createSchema>;

    await assertTenantOwns(user.tenantId, [
      { field: 'retailerId', model: 'retailer', id: body.retailerId, label: 'retailer' },
      ...body.items.map((item) => ({
        field: 'items',
        model: 'product' as const,
        id: item.productId,
        label: 'product',
      })),
    ]);

    // A retailer ordering through the portal can only ever order for itself.
    const retailerId = user.role === 'RETAILER' ? (user.retailerId ?? '') : body.retailerId;

    if (user.role === 'RETAILER' && retailerId !== body.retailerId) {
      throw new ForbiddenError('You can only place orders for your own shop.');
    }

    /*
     * An executive may only order for shops assigned to them.
     *
     * Without this the order is still created with `salesExecutiveId` set to
     * whoever sent the request, so a rep could book against a colleague's shop
     * and take the volume, the target credit and the incentive with it. The
     * retailer list is already scoped, so the UI never offers the option —
     * but the list being filtered is not the same as the action being denied.
     */
    if (user.role === 'SALES_EXECUTIVE') {
      const assigned = await prisma.retailer.findFirst({
        where: {
          id: retailerId,
          deletedAt: null,
          salesExecutiveId: user.salesExecutiveId ?? '__none__',
        },
        select: { id: true },
      });

      if (!assigned) {
        throw new ForbiddenError(
          'That shop is not assigned to you. Ask the office to reassign it before ordering.',
        );
      }
    }

    const order = await createOrder({
      tenantId: user.tenantId,
      retailerId,
      placedByUserId: user.id,
      salesExecutiveId: user.role === 'SALES_EXECUTIVE' ? user.salesExecutiveId : null,
      source:
        user.role === 'RETAILER' ? 'RETAILER_DIRECT'
          : user.role === 'SALES_EXECUTIVE' ? 'SALES_EXECUTIVE' : 'ADMIN',
      items: body.items,
      notes: body.notes,
      expectedDate: body.expectedDate,
    });

    await recordAudit({
      action: 'created',
      entityType: 'order',
      entityId: order.id,
      description: `Placed order ${order.orderNumber} for ${order.retailer.shopName}`,
      ipAddress: req.ip,
    });

    return created(res, order);
  }),
);

// ---- STATUS TRANSITION -------------------------------------------------
router.post(
  '/:id/status',
  validateParams(idParam),
  validateBody(transitionSchema),
  asyncHandler(async (req, res) => {
    const user = currentUser(req);
    const body = req.body as z.infer<typeof transitionSchema>;

    /*
     * Who may move an order, and how far.
     *
     * Fulfilment (pack, dispatch, deliver) is a warehouse action and stays
     * with the admin. A retailer may only cancel, and only their own order —
     * otherwise a shop could mark its own delivery complete and skip the
     * proof-of-delivery step entirely.
     */
    const permitted: Record<string, OrderStatus[]> = {
      SUPER_ADMIN: ['APPROVED', 'PACKED', 'DISPATCHED', 'OUT_FOR_DELIVERY', 'DELIVERED', 'CANCELLED', 'REJECTED'],
      SALES_EXECUTIVE: ['CANCELLED'],
      RETAILER: ['CANCELLED'],
    };

    if (!permitted[user.role]?.includes(body.status)) {
      throw new ForbiddenError(`Your role cannot move an order to ${body.status.toLowerCase()}.`);
    }

    // Scope check before the service touches anything.
    const owned = await prisma.order.findFirst({
      where: { AND: [{ id: req.params.id, deletedAt: null }, scope(req)] },
      select: { id: true },
    });

    if (!owned) throw new NotFoundError('Order');

    const order = await transitionOrder({
      tenantId: user.tenantId,
      // owned.id, not req.params.id: the scope query above has already proven
      // this row exists and belongs to the caller.
      orderId: owned.id,
      toStatus: body.status,
      userId: user.id,
      remarks: body.remarks,
    });

    await recordAudit({
      action: 'status_changed',
      entityType: 'order',
      entityId: order.id,
      description: `${order.orderNumber} → ${body.status}`,
      ipAddress: req.ip,
    });

    return ok(res, order);
  }),
);

// ---- INVOICE -----------------------------------------------------------
router.get(
  '/:id/invoice',
  validateParams(idParam),
  asyncHandler(async (req, res) => {
    const order = await prisma.order.findFirst({
      where: { AND: [{ id: req.params.id, deletedAt: null }, scope(req)] },
      select: { id: true },
    });

    if (!order) throw new NotFoundError('Order');

    const invoice = await prisma.invoice.findUnique({
      where: { orderId: order.id },
      include: {
        order: { include: orderInclude },
        retailer: { include: { addresses: { where: { isDefault: true }, take: 1 } } },
      },
    });

    if (!invoice) {
      throw new NotFoundError('Invoice — one is raised when the order is dispatched');
    }

    return ok(res, invoice);
  }),
);

// ---- PENDING QUEUE -----------------------------------------------------
/** The admin's action list: everything waiting on a decision. */
router.get(
  '/queue/pending',
  requireRole('SUPER_ADMIN'),
  asyncHandler(async (_req, res) => {
    const orders = await prisma.order.findMany({
      where: { deletedAt: null, status: { in: ['PENDING', 'APPROVED', 'PACKED'] } },
      include: {
        retailer: { select: { shopName: true, code: true } },
        salesExecutive: { select: { user: { select: { name: true } } } },
      },
      // Newest first, matching every other order list in the product.
      orderBy: { orderDate: 'desc' },
      take: 50,
    });

    return ok(res, orders);
  }),
);

export default router;
