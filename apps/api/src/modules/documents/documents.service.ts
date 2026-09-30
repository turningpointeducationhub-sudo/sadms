import { GST_STATE_CODES } from '@sfa/shared';
import {
  CONTENT_WIDTH, COLOURS, createDocument, documentHeader, labelledParagraph, PAGE,
  paginate, rule, signatureBlock, table, totalsBlock, twoColumnPanel, type Column, type Doc,
} from '../../lib/pdf/documentBuilder';
import { amountInWords } from '../../lib/pdf/numberToWords';

/**
 * Statutory documents: tax invoice, purchase order, delivery challan.
 *
 * The invoice in particular is not a styling exercise — Rule 46 of the CGST
 * Rules prescribes what must appear on it: supplier and recipient GSTINs, place
 * of supply, HSN per line, the rate and amount of each tax component, and the
 * total in words. Anything missing makes the document defective, which is a
 * problem discovered during an audit rather than at print time.
 */

/**
 * Currency for PDFs.
 *
 * "Rs." rather than the ₹ symbol on purpose: pdfkit's built-in Helvetica uses
 * WinAnsi encoding, which has no U+20B9 glyph, so ₹ renders as a blank box.
 * Fixing that means embedding a Unicode font (~300 KB per document); "Rs." is
 * unambiguous, universally used on Indian invoices, and costs nothing.
 */
function money(value: unknown, withPrefix = false): string {
  // `unknown` because Prisma Decimals arrive as objects with a toString();
  // Number() handles Decimal, string and number alike, so every call site
  // stays free of casts.
  const amount = Number(value ?? 0);
  const sign = amount < 0 ? '-' : '';
  const [whole, decimals] = Math.abs(amount).toFixed(2).split('.');

  let grouped = whole!;
  if (grouped.length > 3) {
    const lastThree = grouped.slice(-3);
    const rest = grouped.slice(0, -3).replace(/\B(?=(\d{2})+(?!\d))/g, ',');
    grouped = `${rest},${lastThree}`;
  }

  return `${sign}${withPrefix ? 'Rs. ' : ''}${grouped}.${decimals}`;
}

function decimal(value: unknown, places = 3): string {
  return Number(value ?? 0).toFixed(places);
}

export interface DocumentTenant {
  name: string;
  legalName?: string | null;
  gstin?: string | null;
  stateCode: string;
  addressLine1?: string | null;
  addressLine2?: string | null;
  city?: string | null;
  pincode?: string | null;
  phone?: string | null;
  email?: string | null;
}

export interface DocumentOrder {
  orderNumber: string;
  orderDate: Date;
  status: string;
  notes?: string | null;
  subtotal: unknown;
  discountAmount: unknown;
  taxableAmount: unknown;
  cgstAmount: unknown;
  sgstAmount: unknown;
  igstAmount: unknown;
  cessAmount: unknown;
  roundOff: unknown;
  totalAmount: unknown;
  totalWeightKg: unknown;
  totalVolumeLtr: unknown;
  totalQuantity: unknown;
  retailer: {
    shopName: string; code: string; phone: string; gstin: string | null;
  };
  deliveryAddress: {
    addressLine1: string; addressLine2: string | null; city: string;
    stateCode: string; pincode: string; contactName: string | null;
  } | null;
  salesExecutive: { employeeCode: string; user: { name: string } } | null;
  items: Array<{
    productName: string; sku: string; hsnCode: string | null; unitCode: string;
    quantity: unknown; unitPrice: unknown; mrp: unknown; discountAmount: unknown;
    taxRate: unknown; cessRate: unknown; taxableAmount: unknown;
    cgstAmount: unknown; sgstAmount: unknown; igstAmount: unknown; cessAmount: unknown;
    lineTotal: unknown; weightKg: unknown; volumeLtr: unknown;
  }>;
}

export interface DocumentInvoice {
  invoiceNumber: string;
  invoiceDate: Date;
  dueDate: Date | null;
  isInterState: boolean;
  placeOfSupply: string;
}

// ---------------------------------------------------------------------

function supplierBlock(tenant: DocumentTenant) {
  return {
    supplierName: tenant.legalName || tenant.name,
    supplierAddress: [
      [tenant.addressLine1, tenant.addressLine2].filter(Boolean).join(', '),
      [tenant.city, tenant.pincode].filter(Boolean).join(' — '),
      `State: ${GST_STATE_CODES[tenant.stateCode] ?? tenant.stateCode} (${tenant.stateCode})`,
    ].filter(Boolean),
    supplierGstin: tenant.gstin,
    supplierContact: [tenant.phone, tenant.email].filter(Boolean).join(' · ') || null,
  };
}

function addressLines(order: DocumentOrder): string[] {
  const address = order.deliveryAddress;
  if (!address) return ['No address on file'];

  return [
    [address.addressLine1, address.addressLine2].filter(Boolean).join(', '),
    `${address.city} — ${address.pincode}`,
    `State: ${GST_STATE_CODES[address.stateCode] ?? address.stateCode} (${address.stateCode})`,
  ];
}

function formatDate(date: Date): string {
  return date.toLocaleDateString('en-IN', { day: '2-digit', month: 'short', year: 'numeric' });
}

// ---------------------------------------------------------------------
// Tax invoice
// ---------------------------------------------------------------------

export function buildTaxInvoice(
  order: DocumentOrder,
  invoice: DocumentInvoice,
  tenant: DocumentTenant,
): Doc {
  const doc = createDocument(`Tax Invoice ${invoice.invoiceNumber}`, 'GST Tax Invoice');

  documentHeader(doc, {
    ...supplierBlock(tenant),
    documentTitle: 'TAX INVOICE',
    documentCopy: 'ORIGINAL FOR RECIPIENT',
  });

  twoColumnPanel(
    doc,
    {
      heading: 'Billed & shipped to',
      lines: [
        order.retailer.shopName,
        ...addressLines(order),
        ['GSTIN', order.retailer.gstin ?? 'Unregistered'],
        ['Phone', order.retailer.phone],
      ],
    },
    {
      heading: 'Invoice details',
      lines: [
        ['Invoice No', invoice.invoiceNumber],
        ['Invoice Date', formatDate(invoice.invoiceDate)],
        ['Order Ref', order.orderNumber],
        ['Order Date', formatDate(order.orderDate)],
        // Place of supply decides which tax applies, so it is mandatory on the
        // face of the invoice.
        ['Place of Supply', `${GST_STATE_CODES[invoice.placeOfSupply] ?? invoice.placeOfSupply} (${invoice.placeOfSupply})`],
        ['Supply Type', invoice.isInterState ? 'Inter-State (IGST)' : 'Intra-State (CGST + SGST)'],
        ['Reverse Charge', 'No'],
      ],
    },
  );

  // Column widths differ by supply type: an inter-state invoice needs one IGST
  // column, an intra-state one needs CGST and SGST side by side.
  const columns: Column[] = invoice.isInterState
    ? [
        { header: '#', width: 18, align: 'right', value: (_r, index) => String(index + 1) },
        { header: 'Description', width: 150, value: (row) => `${row.productName as string}\n${row.sku as string}` },
        { header: 'HSN', width: 46, value: (row) => (row.hsnCode as string) ?? '—' },
        { header: 'Qty', width: 44, align: 'right', value: (row) => `${decimal(row.quantity as number, 0)} ${row.unitCode as string}` },
        { header: 'Rate', width: 52, align: 'right', value: (row) => money(row.unitPrice as number) },
        { header: 'Taxable', width: 58, align: 'right', value: (row) => money(row.taxableAmount as number) },
        { header: 'IGST %', width: 38, align: 'right', value: (row) => `${decimal(row.taxRate as number, 2)}` },
        { header: 'IGST Amt', width: 58, align: 'right', value: (row) => money(row.igstAmount as number) },
        { header: 'Total', width: 59, align: 'right', value: (row) => money(row.lineTotal as number) },
      ]
    : [
        { header: '#', width: 18, align: 'right', value: (_r, index) => String(index + 1) },
        { header: 'Description', width: 132, value: (row) => `${row.productName as string}\n${row.sku as string}` },
        { header: 'HSN', width: 44, value: (row) => (row.hsnCode as string) ?? '—' },
        { header: 'Qty', width: 42, align: 'right', value: (row) => `${decimal(row.quantity as number, 0)} ${row.unitCode as string}` },
        { header: 'Rate', width: 48, align: 'right', value: (row) => money(row.unitPrice as number) },
        { header: 'Taxable', width: 54, align: 'right', value: (row) => money(row.taxableAmount as number) },
        { header: 'CGST', width: 50, align: 'right', value: (row) => money(row.cgstAmount as number) },
        { header: 'SGST', width: 50, align: 'right', value: (row) => money(row.sgstAmount as number) },
        { header: 'Total', width: 85, align: 'right', value: (row) => money(row.lineTotal as number) },
      ];

  table(doc, columns, order.items as unknown as Array<Record<string, unknown>>, { zebra: true });

  doc.y += 6;

  // ---- HSN-wise tax summary (statutory) ----
  hsnSummary(doc, order, invoice.isInterState);

  doc.y += 8;

  const totals: Array<{ label: string; value: string; bold?: boolean; rule?: boolean }> = [
    { label: 'Taxable Value', value: money(order.taxableAmount as number, true) },
  ];

  if (Number(order.discountAmount) > 0) {
    totals.unshift({ label: 'Discount', value: `- ${money(order.discountAmount as number, true)}` });
  }

  if (invoice.isInterState) {
    totals.push({ label: 'IGST', value: money(order.igstAmount as number, true) });
  } else {
    totals.push({ label: 'CGST', value: money(order.cgstAmount as number, true) });
    totals.push({ label: 'SGST', value: money(order.sgstAmount as number, true) });
  }

  if (Number(order.cessAmount) > 0) {
    totals.push({ label: 'Cess', value: money(order.cessAmount as number, true) });
  }
  if (Number(order.roundOff) !== 0) {
    totals.push({ label: 'Round Off', value: money(order.roundOff as number, true) });
  }

  totals.push({ label: 'Grand Total', value: money(order.totalAmount as number, true), bold: true, rule: true });

  const totalsTop = doc.y;
  totalsBlock(doc, totals);
  const totalsBottom = doc.y;

  // Amount in words sits left of the totals, sharing the same band.
  doc.y = totalsTop;
  doc.fillColor(COLOURS.faint).font('Helvetica-Bold').fontSize(7)
    .text('AMOUNT IN WORDS', PAGE.margin, doc.y, { width: CONTENT_WIDTH - 230, characterSpacing: 0.6 });
  doc.fillColor(COLOURS.ink).font('Helvetica-Bold').fontSize(8.5)
    .text(amountInWords(Number(order.totalAmount)), PAGE.margin, doc.y + 1, {
      width: CONTENT_WIDTH - 230,
    });

  doc.y = Math.max(doc.y, totalsBottom) + 10;

  rule(doc, doc.y);
  doc.y += 8;

  labelledParagraph(
    doc,
    'Declaration',
    'We declare that this invoice shows the actual price of the goods described and that all ' +
      'particulars are true and correct. Goods once sold will only be taken back or exchanged as ' +
      'per the agreed trade terms.',
  );

  doc.fillColor(COLOURS.muted).font('Helvetica').fontSize(7.5)
    .text(
      `Total quantity: ${decimal(order.totalQuantity, 0)}  ·  Net weight: ${decimal(order.totalWeightKg)} KG` +
        (Number(order.totalVolumeLtr) > 0 ? `  ·  Volume: ${decimal(order.totalVolumeLtr, 2)} LTR` : ''),
      PAGE.margin,
      doc.y + 2,
      { width: CONTENT_WIDTH - 210 },
    );

  signatureBlock(doc, tenant.legalName || tenant.name);

  paginate(doc, `Tax Invoice ${invoice.invoiceNumber} · ${order.retailer.shopName}`);

  return doc;
}

/**
 * HSN-wise consolidation.
 *
 * Required on a GST invoice and the basis of the GSTR-1 HSN summary. Lines are
 * grouped by HSN + rate, because the same HSN can legitimately carry different
 * rates across variants.
 */
function hsnSummary(doc: Doc, order: DocumentOrder, isInterState: boolean): void {
  const groups = new Map<string, {
    hsn: string; rate: number; taxable: number; cgst: number; sgst: number; igst: number; cess: number;
  }>();

  for (const item of order.items) {
    const hsn = item.hsnCode ?? '—';
    const rate = Number(item.taxRate);
    const key = `${hsn}:${rate}`;

    const existing = groups.get(key) ?? { hsn, rate, taxable: 0, cgst: 0, sgst: 0, igst: 0, cess: 0 };

    existing.taxable += Number(item.taxableAmount);
    existing.cgst += Number(item.cgstAmount);
    existing.sgst += Number(item.sgstAmount);
    existing.igst += Number(item.igstAmount);
    existing.cess += Number(item.cessAmount);

    groups.set(key, existing);
  }

  const rows = [...groups.values()].sort((a, b) => a.hsn.localeCompare(b.hsn));

  doc.fillColor(COLOURS.faint).font('Helvetica-Bold').fontSize(7)
    .text('HSN / SAC SUMMARY', PAGE.margin, doc.y, { characterSpacing: 0.6 });
  doc.y += 2;

  const columns: Column[] = isInterState
    ? [
        { header: 'HSN/SAC', width: 90, value: (row) => row.hsn as string },
        { header: 'Taxable Value', width: 120, align: 'right', value: (row) => money(row.taxable as number) },
        { header: 'IGST Rate', width: 90, align: 'right', value: (row) => `${decimal(row.rate as number, 2)}%` },
        { header: 'IGST Amount', width: 120, align: 'right', value: (row) => money(row.igst as number) },
        { header: 'Cess', width: 103, align: 'right', value: (row) => money(row.cess as number) },
      ]
    : [
        { header: 'HSN/SAC', width: 80, value: (row) => row.hsn as string },
        { header: 'Taxable Value', width: 100, align: 'right', value: (row) => money(row.taxable as number) },
        { header: 'CGST Rate', width: 70, align: 'right', value: (row) => `${decimal(Number(row.rate) / 2, 2)}%` },
        { header: 'CGST Amt', width: 78, align: 'right', value: (row) => money(row.cgst as number) },
        { header: 'SGST Rate', width: 70, align: 'right', value: (row) => `${decimal(Number(row.rate) / 2, 2)}%` },
        { header: 'SGST Amt', width: 125, align: 'right', value: (row) => money(row.sgst as number) },
      ];

  table(doc, columns, rows as unknown as Array<Record<string, unknown>>);
}

// ---------------------------------------------------------------------
// Purchase order
// ---------------------------------------------------------------------

export function buildPurchaseOrder(order: DocumentOrder, tenant: DocumentTenant): Doc {
  const doc = createDocument(`Purchase Order ${order.orderNumber}`, 'Purchase Order');

  documentHeader(doc, {
    ...supplierBlock(tenant),
    documentTitle: 'PURCHASE ORDER',
    documentCopy: 'ORDER CONFIRMATION',
  });

  twoColumnPanel(
    doc,
    {
      heading: 'Order for',
      lines: [
        order.retailer.shopName,
        ...addressLines(order),
        ['Code', order.retailer.code],
        ['Phone', order.retailer.phone],
        ['GSTIN', order.retailer.gstin ?? 'Unregistered'],
      ],
    },
    {
      heading: 'Order details',
      lines: [
        ['Order No', order.orderNumber],
        ['Order Date', formatDate(order.orderDate)],
        ['Status', order.status.replace(/_/g, ' ')],
        ['Salesperson', order.salesExecutive?.user.name ?? 'Not assigned'],
        ['Employee Code', order.salesExecutive?.employeeCode ?? '—'],
      ],
    },
  );

  table(
    doc,
    [
      { header: '#', width: 20, align: 'right', value: (_r, index) => String(index + 1) },
      { header: 'Product', width: 180, value: (row) => `${row.productName as string}\n${row.sku as string}` },
      { header: 'HSN', width: 52, value: (row) => (row.hsnCode as string) ?? '—' },
      { header: 'Qty', width: 56, align: 'right', value: (row) => `${decimal(row.quantity as number, 0)} ${row.unitCode as string}` },
      { header: 'Rate', width: 62, align: 'right', value: (row) => money(row.unitPrice as number) },
      { header: 'MRP', width: 58, align: 'right', value: (row) => money(row.mrp as number) },
      { header: 'Weight', width: 55, align: 'right', value: (row) => decimal(row.weightKg as number) },
      { header: 'Amount', width: 40 + 20, align: 'right', value: (row) => money(row.lineTotal as number) },
    ],
    order.items as unknown as Array<Record<string, unknown>>,
    { zebra: true },
  );

  doc.y += 8;

  totalsBlock(doc, [
    { label: 'Taxable Value', value: money(order.taxableAmount as number, true) },
    { label: 'Tax', value: money(
      Number(order.cgstAmount) + Number(order.sgstAmount) + Number(order.igstAmount) + Number(order.cessAmount),
      true,
    ) },
    { label: 'Order Value', value: money(order.totalAmount as number, true), bold: true, rule: true },
  ]);

  doc.y += 4;
  labelledParagraph(doc, 'Amount in words', amountInWords(Number(order.totalAmount)));

  if (order.notes) {
    labelledParagraph(doc, 'Notes', order.notes);
  }

  doc.fillColor(COLOURS.muted).font('Helvetica').fontSize(7.5)
    .text(
      'This purchase order is not a tax invoice. A tax invoice is issued when the goods are dispatched.',
      PAGE.margin, doc.y + 2, { width: CONTENT_WIDTH - 210 },
    );

  signatureBlock(doc, tenant.legalName || tenant.name);
  paginate(doc, `Purchase Order ${order.orderNumber}`);

  return doc;
}

// ---------------------------------------------------------------------
// Delivery challan
// ---------------------------------------------------------------------

export function buildDeliveryChallan(order: DocumentOrder, tenant: DocumentTenant): Doc {
  const doc = createDocument(`Delivery Challan ${order.orderNumber}`, 'Delivery Challan');

  documentHeader(doc, {
    ...supplierBlock(tenant),
    documentTitle: 'DELIVERY CHALLAN',
    documentCopy: 'TRANSPORT COPY',
  });

  twoColumnPanel(
    doc,
    {
      heading: 'Deliver to',
      lines: [
        order.retailer.shopName,
        order.deliveryAddress?.contactName ?? '',
        ...addressLines(order),
        ['Phone', order.retailer.phone],
      ],
    },
    {
      heading: 'Despatch details',
      lines: [
        ['Challan Ref', order.orderNumber],
        ['Date', formatDate(new Date())],
        ['Order Date', formatDate(order.orderDate)],
        ['Salesperson', order.salesExecutive?.user.name ?? 'Not assigned'],
        ['Total Weight', `${decimal(order.totalWeightKg)} KG`],
      ],
    },
  );

  /*
   * A challan is a goods-movement document, not a financial one, so it lists
   * quantity and weight and deliberately omits pricing — the person receiving
   * the goods at the shop should not be handed the trade prices.
   */
  table(
    doc,
    [
      { header: '#', width: 24, align: 'right', value: (_r, index) => String(index + 1) },
      { header: 'Product', width: 230, value: (row) => `${row.productName as string}\n${row.sku as string}` },
      { header: 'HSN', width: 66, value: (row) => (row.hsnCode as string) ?? '—' },
      { header: 'Quantity', width: 80, align: 'right', value: (row) => `${decimal(row.quantity as number, 0)} ${row.unitCode as string}` },
      { header: 'Weight (KG)', width: 76, align: 'right', value: (row) => decimal(row.weightKg as number) },
      { header: 'Received', width: 47, align: 'center', value: () => '' },
    ],
    order.items as unknown as Array<Record<string, unknown>>,
    { zebra: true },
  );

  doc.y += 10;

  totalsBlock(doc, [
    { label: 'Total Lines', value: String(order.items.length) },
    { label: 'Total Quantity', value: decimal(order.totalQuantity, 0) },
    { label: 'Total Weight', value: `${decimal(order.totalWeightKg)} KG`, bold: true, rule: true },
  ]);

  doc.y += 6;

  labelledParagraph(
    doc,
    'Receiver acknowledgement',
    'Goods received in good condition and in the quantities stated above.',
  );

  // Two signature lines: the receiver signs, the supplier despatches.
  const y = doc.y + 26;
  doc.save().strokeColor(COLOURS.rule).lineWidth(0.5)
    .moveTo(PAGE.margin, y).lineTo(PAGE.margin + 180, y).stroke().restore();
  doc.fillColor(COLOURS.faint).font('Helvetica').fontSize(7.5)
    .text('Receiver signature & stamp', PAGE.margin, y + 3, { width: 180 });

  doc.y = y - 26;
  signatureBlock(doc, tenant.legalName || tenant.name);

  paginate(doc, `Delivery Challan · ${order.orderNumber} · Not a tax invoice`);

  return doc;
}
