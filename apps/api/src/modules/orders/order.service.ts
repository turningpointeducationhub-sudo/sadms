import { canTransition, financialYear, type OrderStatus } from '@sfa/shared';
import type { Prisma } from '@prisma/client';
import { prisma } from '../../db/prisma';
import { BusinessRuleError, ConflictError, NotFoundError } from '../../lib/errors';
import { publish } from '../../lib/events';
import { computeLineTax, isInterStateSupply, sumTaxBreakdowns } from '../../lib/gst';
import { logger } from '../../lib/logger';
import { add, dec, money, roundOff, toNumber, weight } from '../../lib/money';

/**
 * Order lifecycle.
 *
 * Two rules shape everything in this file:
 *
 *  1. AN ORDER IS A SNAPSHOT. Prices, GST rates, weights and names are copied
 *     onto the line at the moment of ordering. Referencing the live product
 *     instead would mean editing a price silently rewrites the value of every
 *     historical invoice.
 *
 *  2. SIDE EFFECTS BELONG TO TRANSITIONS, NOT TO EDITS. Stock moves when an
 *     order is dispatched; target achievement moves when it is delivered; an
 *     invoice is raised once. Each happens exactly once, inside the same
 *     database transaction as the status change, so a crash cannot leave stock
 *     deducted for an order that never shipped.
 */

/**
 * Transaction client type.
 *
 * NOT Prisma.TransactionClient — that is the type of the *unextended* client,
 * and ours carries the tenant-isolation extension. Deriving it by subtracting
 * the connection-level methods keeps the extension's typing intact, so a
 * helper called inside $transaction still gets tenant scoping.
 */
type Tx = Omit<
  typeof prisma,
  '$connect' | '$disconnect' | '$on' | '$transaction' | '$extends' | '$use'
>;

// ---------------------------------------------------------------------
// Document numbering
// ---------------------------------------------------------------------

/**
 * Gap-free sequential number, e.g. SO/2026-27/00042.
 *
 * The counter is incremented inside the caller's transaction, so two
 * simultaneous orders serialise on the same row and can never take the same
 * number. Indian tax invoices must be sequential and unbroken, so this cannot
 * be a timestamp or a random id.
 */
async function nextDocumentNumber(
  tx: Tx,
  tenantId: string,
  documentType: 'PURCHASE_ORDER' | 'INVOICE' | 'DELIVERY_CHALLAN' | 'CREDIT_NOTE',
  prefix: string,
): Promise<string> {
  const year = financialYear();

  const sequence = await tx.numberSequence.upsert({
    where: { tenantId_documentType_financialYear: { tenantId, documentType, financialYear: year } },
    create: { tenantId, documentType, financialYear: year, prefix, currentValue: 1 },
    update: { currentValue: { increment: 1 } },
  });

  return `${prefix}/${year}/${String(sequence.currentValue).padStart(5, '0')}`;
}

// ---------------------------------------------------------------------
// Creation
// ---------------------------------------------------------------------

export interface OrderLineInput {
  productId: string;
  quantity: number;
  discountPercent?: number;
}

export interface CreateOrderInput {
  tenantId: string;
  retailerId: string;
  placedByUserId: string;
  salesExecutiveId?: string | null;
  source: 'SALES_EXECUTIVE' | 'RETAILER_DIRECT' | 'ADMIN';
  items: OrderLineInput[];
  notes?: string | null;
  expectedDate?: Date | null;
}

export async function createOrder(input: CreateOrderInput) {
  if (input.items.length === 0) {
    throw new BusinessRuleError('items', 'An order must contain at least one product.');
  }

  // Reject duplicates up front — two lines for the same product would pass
  // the stock check individually and fail it in aggregate.
  const productIds = input.items.map((item) => item.productId);
  if (new Set(productIds).size !== productIds.length) {
    throw new BusinessRuleError('items', 'The same product appears more than once. Combine the quantities.');
  }

  return prisma.$transaction(async (tx) => {
    const retailer = await tx.retailer.findFirst({
      where: { id: input.retailerId, tenantId: input.tenantId, deletedAt: null },
      include: {
        addresses: { where: { isDefault: true }, take: 1 },
        priceList: { include: { items: { where: { productId: { in: productIds } } } } },
      },
    });

    if (!retailer) throw new NotFoundError('Retailer');
    if (!retailer.isActive) {
      throw new BusinessRuleError('retailerId', 'This retailer is inactive and cannot be ordered for.');
    }

    const tenant = await tx.tenant.findUniqueOrThrow({
      where: { id: input.tenantId },
      select: { stateCode: true },
    });

    const deliveryAddress = retailer.addresses[0] ?? null;

    // Place of supply decides CGST+SGST vs IGST. Fall back to the retailer's
    // own state only when no address is on file.
    const deliveryState = deliveryAddress?.stateCode ?? tenant.stateCode;
    const interState = isInterStateSupply(tenant.stateCode, deliveryState);

    const products = await tx.product.findMany({
      where: { id: { in: productIds }, tenantId: input.tenantId, deletedAt: null },
      include: { unit: { select: { code: true } }, taxRate: true },
    });

    const productById = new Map(products.map((product) => [product.id, product]));

    // A price list overrides the product's default retailer price.
    const priceOverride = new Map(
      (retailer.priceList?.items ?? []).map((item) => [item.productId, item.price]),
    );

    const lines: Prisma.OrderItemCreateManyOrderInput[] = [];
    const breakdowns = [];

    let totalWeight = dec(0);
    let totalVolume = dec(0);
    let totalQuantity = dec(0);
    let subtotal = dec(0);
    let discountTotal = dec(0);

    for (const item of input.items) {
      const product = productById.get(item.productId);

      if (!product) {
        throw new BusinessRuleError('items', 'One of the selected products is unavailable.');
      }
      if (!product.isActive) {
        throw new BusinessRuleError('items', `"${product.name}" is not currently active.`);
      }
      if (item.quantity < product.minOrderQty) {
        throw new BusinessRuleError(
          'items',
          `"${product.name}" has a minimum order quantity of ${product.minOrderQty}.`,
        );
      }
      if (dec(product.stockQty).lessThan(item.quantity)) {
        throw new ConflictError(
          `Only ${toNumber(product.stockQty)} of "${product.name}" left in stock.`,
        );
      }

      const unitPrice = priceOverride.get(product.id) ?? product.retailerPrice;
      const gross = money(dec(unitPrice).times(item.quantity));
      const discountAmount = money(gross.times(dec(item.discountPercent ?? 0)).dividedBy(100));

      const tax = computeLineTax({
        quantity: item.quantity,
        unitPrice,
        discountAmount,
        taxRate: product.taxRate.rate,
        cessRate: product.taxRate.cessRate,
        isTaxInclusive: product.isTaxInclusive,
        isInterState: interState,
      });

      breakdowns.push(tax);

      const lineWeight = weight(dec(product.weightKg).times(item.quantity));
      const lineVolume = weight(dec(product.volumeLtr).times(item.quantity));

      lines.push({
        productId: product.id,
        // Snapshot: these must not change when the product does.
        productName: product.name,
        sku: product.sku,
        hsnCode: product.hsnCode,
        unitCode: product.unit.code,
        quantity: item.quantity,
        unitPrice,
        mrp: product.mrp,
        discountPercent: item.discountPercent ?? 0,
        discountAmount,
        taxRate: product.taxRate.rate,
        cessRate: product.taxRate.cessRate,
        taxableAmount: tax.taxableAmount,
        cgstAmount: tax.cgstAmount,
        sgstAmount: tax.sgstAmount,
        igstAmount: tax.igstAmount,
        cessAmount: tax.cessAmount,
        lineTotal: tax.lineTotal,
        weightKg: lineWeight,
        volumeLtr: lineVolume,
      });

      totalWeight = add(totalWeight, lineWeight);
      totalVolume = add(totalVolume, lineVolume);
      totalQuantity = add(totalQuantity, item.quantity);
      subtotal = add(subtotal, gross);
      discountTotal = add(discountTotal, discountAmount);
    }

    const totals = sumTaxBreakdowns(breakdowns);
    const { rounded, difference } = roundOff(totals.lineTotal);

    // Credit limit is checked against the retailer's outstanding balance plus
    // this order. A limit of zero means "no limit set", not "no credit".
    if (dec(retailer.creditLimit).greaterThan(0)) {
      const exposure = add(retailer.outstandingAmount, rounded);

      if (exposure.greaterThan(retailer.creditLimit)) {
        throw new BusinessRuleError(
          'retailerId',
          `This order takes ${retailer.shopName} to ${toNumber(exposure)} against a credit limit of ` +
            `${toNumber(retailer.creditLimit)}. Collect payment or raise the limit first.`,
        );
      }
    }

    const orderNumber = await nextDocumentNumber(tx, input.tenantId, 'PURCHASE_ORDER', 'SO');

    const order = await tx.order.create({
      data: {
        tenantId: input.tenantId,
        orderNumber,
        retailerId: retailer.id,
        salesExecutiveId: input.salesExecutiveId ?? retailer.salesExecutiveId,
        placedByUserId: input.placedByUserId,
        billingAddressId: deliveryAddress?.id ?? null,
        deliveryAddressId: deliveryAddress?.id ?? null,
        status: 'PENDING',
        source: input.source,
        expectedDate: input.expectedDate ?? null,
        notes: input.notes ?? null,

        subtotal,
        discountAmount: discountTotal,
        taxableAmount: totals.taxableAmount,
        cgstAmount: totals.cgstAmount,
        sgstAmount: totals.sgstAmount,
        igstAmount: totals.igstAmount,
        cessAmount: totals.cessAmount,
        roundOff: difference,
        totalAmount: rounded,

        totalWeightKg: totalWeight,
        totalVolumeLtr: totalVolume,
        totalQuantity,
        itemCount: lines.length,

        items: { createMany: { data: lines } },
        statusHistory: {
          create: { toStatus: 'PENDING', changedByUserId: input.placedByUserId, remarks: 'Order placed' },
        },
      },
      include: orderInclude,
    });

    // The office, plus the two people the order belongs to — the shop that
    // placed it and the executive whose book it lands in.
    publish({
      type: 'order.created',
      tenantId: input.tenantId,
      roles: ['SUPER_ADMIN'],
      userIds: [order.retailer?.userId, order.salesExecutive?.userId].filter(
        (id): id is string => Boolean(id),
      ),
      payload: { orderId: order.id, orderNumber, retailer: retailer.shopName, total: toNumber(rounded) },
    });

    logger.info({ orderId: order.id, orderNumber, total: toNumber(rounded) }, 'Order created');

    return order;
  });
}

// ---------------------------------------------------------------------
// Status workflow
// ---------------------------------------------------------------------

export interface TransitionInput {
  tenantId: string;
  orderId: string;
  toStatus: OrderStatus;
  userId: string;
  remarks?: string | null;
}

export async function transitionOrder(input: TransitionInput) {
  return prisma.$transaction(async (tx) => {
    /*
     * Serialise every transition of this one order.
     *
     * The state-machine check below reads the current status and then acts on
     * it. Without a lock, two requests arriving together both read PACKED,
     * both find PACKED -> DISPATCHED legal, and both proceed: the order gains
     * two DISPATCHED history rows, two stock-movement ledger entries, and the
     * warehouse is told to ship twice. A double-click on the Dispatch button
     * is enough to trigger it.
     *
     * FOR UPDATE makes the second request wait; when it resumes it re-reads
     * the row (READ COMMITTED takes a fresh snapshot per statement), sees
     * DISPATCHED, and is rejected by canTransition as it should be.
     *
     * Raw SQL because Prisma has no row-lock API. It bypasses the tenant
     * extension, so tenantId is filtered explicitly here.
     */
    /*
     * Bounded wait. SET LOCAL lasts only for this transaction.
     *
     * Without it a contended row lock waits indefinitely, and "indefinitely"
     * turns a double-click into a request that holds a database connection
     * until something further up the stack gives up. Three seconds is far
     * longer than the few milliseconds an uncontended transition needs, so
     * hitting it means someone else genuinely holds the row — which is a
     * conflict worth reporting, not a delay worth absorbing.
     */
    await tx.$executeRawUnsafe("SET LOCAL lock_timeout = '3s'");

    try {
      await tx.$queryRaw`
        SELECT id FROM orders
         WHERE id = ${input.orderId}::uuid
           AND "tenantId" = ${input.tenantId}::uuid
           AND "deletedAt" IS NULL
         FOR UPDATE
      `;
    } catch (error) {
      // 55P03 = lock_not_available.
      if (String((error as { meta?: { code?: string } })?.meta?.code ?? error).includes('55P03')) {
        throw new ConflictError(
          'This order is being updated by someone else. Refresh and try again.',
        );
      }

      throw error;
    }

    const order = await tx.order.findFirst({
      where: { id: input.orderId, tenantId: input.tenantId, deletedAt: null },
      include: { items: true, retailer: { select: { id: true, shopName: true } } },
    });

    if (!order) throw new NotFoundError('Order');

    const from = order.status as OrderStatus;

    // The state machine is enforced here, not just in the UI. Without this an
    // API client could jump PENDING -> DELIVERED and skip the stock deduction
    // and the invoice entirely.
    if (!canTransition(from, input.toStatus)) {
      throw new BusinessRuleError(
        'status',
        `An order cannot move from ${from.replace(/_/g, ' ').toLowerCase()} to ` +
          `${input.toStatus.replace(/_/g, ' ').toLowerCase()}.`,
      );
    }

    const now = new Date();
    const data: Prisma.OrderUpdateInput = { status: input.toStatus };

    if (input.toStatus === 'APPROVED') {
      data.approvedAt = now;
      data.approvedBy = { connect: { id: input.userId } };
    }

    // Stock leaves the building on dispatch, not on approval: an approved
    // order can still be cancelled without anything having physically moved.
    if (input.toStatus === 'DISPATCHED') {
      data.dispatchedAt = now;
      await deductStock(tx, order, input.userId);
      await raiseInvoice(tx, order.id, input.tenantId);
    }

    if (input.toStatus === 'DELIVERED') {
      data.deliveredAt = now;
      await applyTargetAchievement(tx, order);
    }

    if (input.toStatus === 'CANCELLED' || input.toStatus === 'REJECTED') {
      data.cancelledAt = now;
      data.cancelReason = input.remarks ?? null;

      // Only return stock if it actually left. Cancelling a PENDING order
      // must not credit stock that was never deducted.
      if (['DISPATCHED', 'OUT_FOR_DELIVERY'].includes(from)) {
        await restoreStock(tx, order, input.userId);
      }
    }

    const updated = await tx.order.update({
      where: { id: order.id },
      data,
      include: orderInclude,
    });

    await tx.orderStatusHistory.create({
      data: {
        orderId: order.id,
        fromStatus: from,
        toStatus: input.toStatus,
        changedByUserId: input.userId,
        remarks: input.remarks ?? null,
      },
    });

    // Notify the people who care: the retailer's own login and the executive
    // who owns the shop.
    await notifyStatusChange(tx, updated, input.toStatus);

    /*
     * Named audience, not a tenant-wide broadcast.
     *
     * This payload carries a shop name and an order number. Published without
     * an audience it reached every open tab in the tenant, so one retailer saw
     * another retailer's orders move in real time and every executive saw
     * every colleague's. The REST endpoints were scoped correctly all along —
     * the live channel was the way around them.
     */
    publish({
      type: input.toStatus === 'CANCELLED' ? 'order.cancelled' : 'order.status_changed',
      tenantId: input.tenantId,
      roles: ['SUPER_ADMIN'],
      userIds: [updated.retailer?.userId, updated.salesExecutive?.userId].filter(
        (id): id is string => Boolean(id),
      ),
      payload: {
        orderId: order.id,
        orderNumber: order.orderNumber,
        status: input.toStatus,
        retailer: order.retailer.shopName,
      },
    });

    return updated;
  },
  /*
   * Explicit bounds, because this transaction now takes a row lock.
   *
   * `maxWait` caps how long a request queues for a connection; `timeout` caps
   * the work once it starts. Both are deliberately tight: the row lock above
   * already fails fast at 3s, so anything approaching these numbers is a fault,
   * not load. Generous values here are not free — they set the worst case for
   * how long a stuck transition can pin a connection.
   */
  { maxWait: 2_000, timeout: 8_000 });
}

/*
 * Stock is moved with a single conditional UPDATE, never read-modify-write.
 *
 * `stockQty = stockQty - n` is evaluated by Postgres against the current row
 * under a write lock. Reading the quantity into JavaScript, subtracting there
 * and writing an absolute value back looks equivalent and is not: two
 * dispatches that read the same starting figure both write their own answer,
 * and the second silently erases the first. Eight concurrent dispatches of ten
 * units each deducted ten units in total rather than eighty, leaving the
 * warehouse believing it held seventy units it had already shipped.
 *
 * The `gte` guard makes the oversell check part of the same atomic statement.
 * Checking separately leaves a window in which the balance can change between
 * the check and the write, which is the same bug wearing a different hat.
 */
async function deductStock(tx: Tx, order: { id: string; tenantId: string; items: Array<{ productId: string; quantity: Prisma.Decimal; productName: string }> }, userId: string) {
  for (const item of order.items) {
    const claimed = await tx.product.updateMany({
      where: { id: item.productId, stockQty: { gte: item.quantity } },
      data: { stockQty: { decrement: item.quantity } },
    });

    if (claimed.count === 0) {
      const product = await tx.product.findUnique({
        where: { id: item.productId },
        select: { stockQty: true, name: true },
      });

      throw new ConflictError(
        `Cannot dispatch — only ${toNumber(product?.stockQty ?? 0)} of "${product?.name ?? item.productName}" remains.`,
      );
    }

    // Safe to read back: this transaction holds the row lock from the update
    // above until it commits, so nothing else can move the balance meanwhile.
    const after = await tx.product.findUniqueOrThrow({
      where: { id: item.productId },
      select: { stockQty: true },
    });

    const balanceAfter = dec(after.stockQty);

    await tx.stockMovement.create({
      data: {
        tenantId: order.tenantId,
        productId: item.productId,
        orderId: order.id,
        type: 'SALE',
        quantity: dec(item.quantity).negated(),
        balanceAfter,
        reference: order.id,
        remarks: 'Dispatched against order',
        createdByUserId: userId,
      },
    });
  }
}

/** The mirror of deductStock, and atomic for the same reason. */
async function restoreStock(tx: Tx, order: { id: string; tenantId: string; items: Array<{ productId: string; quantity: Prisma.Decimal }> }, userId: string) {
  for (const item of order.items) {
    await tx.product.update({
      where: { id: item.productId },
      data: { stockQty: { increment: item.quantity } },
    });

    const after = await tx.product.findUniqueOrThrow({
      where: { id: item.productId },
      select: { stockQty: true },
    });

    const balanceAfter = dec(after.stockQty);

    await tx.stockMovement.create({
      data: {
        tenantId: order.tenantId,
        productId: item.productId,
        orderId: order.id,
        type: 'RETURN',
        quantity: item.quantity,
        balanceAfter,
        remarks: 'Order cancelled after dispatch',
        createdByUserId: userId,
      },
    });
  }
}

async function raiseInvoice(tx: Tx, orderId: string, tenantId: string) {
  const existing = await tx.invoice.findUnique({ where: { orderId } });

  // An order can only ever have one invoice; re-dispatching must not mint a
  // second tax document for the same supply.
  if (existing) return existing;

  const order = await tx.order.findUniqueOrThrow({
    where: { id: orderId },
    include: { deliveryAddress: true, retailer: { select: { id: true } } },
  });

  const tenant = await tx.tenant.findUniqueOrThrow({
    where: { id: tenantId },
    select: { stateCode: true },
  });

  const placeOfSupply = order.deliveryAddress?.stateCode ?? tenant.stateCode;
  const invoiceNumber = await nextDocumentNumber(tx, tenantId, 'INVOICE', 'INV');

  return tx.invoice.create({
    data: {
      tenantId,
      orderId: order.id,
      retailerId: order.retailerId,
      invoiceNumber,
      isInterState: tenant.stateCode !== placeOfSupply,
      placeOfSupply,
      subtotal: order.subtotal,
      discountAmount: order.discountAmount,
      taxableAmount: order.taxableAmount,
      cgstAmount: order.cgstAmount,
      sgstAmount: order.sgstAmount,
      igstAmount: order.igstAmount,
      cessAmount: order.cessAmount,
      roundOff: order.roundOff,
      totalAmount: order.totalAmount,
    },
  });
}

/**
 * Move the delivered weight into the executive's live targets.
 *
 * Achievement is maintained incrementally rather than recomputed on every
 * dashboard load — the dashboard is the most-requested endpoint in the system
 * and must not run a full aggregate each time.
 */
async function applyTargetAchievement(
  tx: Tx,
  order: { salesExecutiveId: string | null; totalWeightKg: Prisma.Decimal; totalAmount: Prisma.Decimal; deliveredAt: Date | null },
) {
  if (!order.salesExecutiveId) return;

  const today = new Date();

  const targets = await tx.target.findMany({
    where: {
      salesExecutiveId: order.salesExecutiveId,
      periodStart: { lte: today },
      periodEnd: { gte: today },
    },
  });

  for (const target of targets) {
    const contribution =
      target.metric === 'WEIGHT_KG' ? order.totalWeightKg
        : target.metric === 'REVENUE' ? order.totalAmount
          : target.metric === 'ORDER_COUNT' ? 1
            : 0;

    if (!contribution) continue;

    const achieved = add(target.achievedValue, contribution);

    await tx.target.update({ where: { id: target.id }, data: { achievedValue: achieved } });

    if (dec(achieved).greaterThanOrEqualTo(target.targetValue) &&
        dec(target.achievedValue).lessThan(target.targetValue)) {
      // Fired on the crossing only, so the notification does not repeat for
      // every subsequent delivery in the period.
      //
      // Addressed to the executive and the office. An unaddressed publish told
      // every retailer in the tenant that a rep had hit their number, which is
      // internal performance data and none of a customer's business.
      const executive = await tx.salesExecutive.findUnique({
        where: { id: order.salesExecutiveId },
        select: { userId: true },
      });

      publish({
        type: 'target.achieved',
        tenantId: target.tenantId,
        roles: ['SUPER_ADMIN'],
        userIds: executive?.userId ? [executive.userId] : [],
        payload: { targetId: target.id, period: target.period, metric: target.metric },
      });
    }
  }
}

async function notifyStatusChange(
  tx: Tx,
  order: { id: string; tenantId: string; orderNumber: string; retailer: { userId: string | null; shopName: string } | null; salesExecutive: { userId: string } | null },
  status: OrderStatus,
) {
  const recipients = [order.retailer?.userId, order.salesExecutive?.userId].filter(
    (id): id is string => Boolean(id),
  );

  if (recipients.length === 0) return;

  const label = status.replace(/_/g, ' ').toLowerCase();

  await tx.notification.createMany({
    data: recipients.map((userId) => ({
      tenantId: order.tenantId,
      userId,
      type: status === 'DELIVERED' ? 'ORDER_DELIVERED'
        : status === 'DISPATCHED' ? 'ORDER_DISPATCHED'
          : status === 'CANCELLED' ? 'ORDER_CANCELLED'
            : status === 'APPROVED' ? 'ORDER_APPROVED' : 'GENERAL',
      title: `Order ${order.orderNumber} ${label}`,
      message: `${order.retailer?.shopName ?? 'Order'} — now ${label}.`,
      linkUrl: `/orders/${order.id}`,
    })),
  });
}

// ---------------------------------------------------------------------

export const orderInclude = {
  retailer: {
    select: {
      id: true, code: true, shopName: true, phone: true, gstin: true, userId: true,
      addresses: { where: { isDefault: true }, take: 1 },
    },
  },
  salesExecutive: {
    select: { id: true, employeeCode: true, userId: true, user: { select: { name: true } } },
  },
  placedBy: { select: { id: true, name: true } },
  approvedBy: { select: { id: true, name: true } },
  deliveryAddress: true,
  items: { orderBy: { createdAt: 'asc' } },
  statusHistory: {
    orderBy: { createdAt: 'asc' },
    include: { changedBy: { select: { id: true, name: true } } },
  },
  invoice: { select: { id: true, invoiceNumber: true, invoiceDate: true, totalAmount: true } },
} satisfies Prisma.OrderInclude;
