import { ORDER_STATUS_LABELS, type OrderStatus } from '@sfa/shared';
import { apiList } from '@/lib/api';

/**
 * Order History export, to CSV and real .xlsx.
 *
 * Reuses the existing, already-secured GET /orders endpoint — the same one
 * OrdersPage's own table calls — rather than a new export-specific route.
 * Tenant isolation and Sales Executive/Retailer row-level scoping
 * (Auth::orderScope, server-side) apply identically here: an export can
 * never see a row the list view itself couldn't show. No backend change.
 *
 * The list endpoint caps perPage at 100 (a deliberate DoS guard — see
 * ListQuery.php). A one-time export legitimately needs every matching row,
 * not one page of them, so this walks every page for the caller's current
 * filters and concatenates the results, rather than exporting only what
 * happened to be on screen.
 */

interface ExportOrderRow {
  orderNumber: string;
  orderDate: string;
  status: OrderStatus;
  itemCount: number;
  subtotal: number;
  cgstAmount: number;
  sgstAmount: number;
  igstAmount: number;
  cessAmount: number;
  totalAmount: number;
  deliveredAt: string | null;
  retailer: { shopName: string; code: string };
}

const HEADERS = [
  'Order Number', 'Order Date', 'Retailer / Shop Name', 'Retailer Code', 'Order Status',
  'Item Count', 'Subtotal (₹)', 'Tax (₹)', 'Grand Total (₹)', 'Delivered Date',
];

// perPage 100 (the server's own cap) x this many pages. 500 pages = 50,000
// orders — far beyond any real executive's order history — is a safety
// backstop against an unbounded loop, not a realistic ceiling.
const MAX_EXPORT_PAGES = 500;

function formatDate(value: string): string {
  return new Date(value).toLocaleDateString('en-IN', { day: '2-digit', month: 'short', year: 'numeric' });
}

function round2(value: number): number {
  return Math.round(value * 100) / 100;
}

async function fetchAllOrders(filters: Record<string, unknown>): Promise<ExportOrderRow[]> {
  const all: ExportOrderRow[] = [];
  let page = 1;

  while (page <= MAX_EXPORT_PAGES) {
    const result = await apiList<ExportOrderRow>('/orders', { ...filters, page, perPage: 100 });
    all.push(...result.data);

    if (page >= result.meta.totalPages || result.data.length === 0) break;
    page += 1;
  }

  return all;
}

function toRows(orders: ExportOrderRow[]): Array<Array<string | number>> {
  return orders.map((o) => [
    o.orderNumber,
    formatDate(o.orderDate),
    o.retailer.shopName,
    o.retailer.code,
    ORDER_STATUS_LABELS[o.status] ?? o.status,
    o.itemCount,
    round2(o.subtotal),
    round2(o.cgstAmount + o.sgstAmount + o.igstAmount + o.cessAmount),
    round2(o.totalAmount),
    o.deliveredAt ? formatDate(o.deliveredAt) : '',
  ]);
}

function sanitizeFilenamePart(value: string): string {
  const cleaned = value.trim().replace(/[^a-zA-Z0-9_-]+/g, '_').replace(/^_+|_+$/g, '');

  return cleaned === '' ? 'all' : cleaned;
}

function buildFilename(who: string, from: string, to: string, ext: string): string {
  return `orders_${sanitizeFilenamePart(who)}_${sanitizeFilenamePart(from || 'all')}_${sanitizeFilenamePart(to || 'all')}.${ext}`;
}

function triggerDownload(blob: Blob, filename: string): void {
  const url = URL.createObjectURL(blob);
  const link = document.createElement('a');

  link.href = url;
  link.download = filename;
  document.body.appendChild(link);
  link.click();
  document.body.removeChild(link);
  URL.revokeObjectURL(url);
}

/** CSV, UTF-8 BOM-prefixed so Excel reads Marathi/Devanagari text correctly
 *  instead of guessing a Western codepage and mangling it. */
export async function exportOrdersCsv(
  filters: Record<string, unknown>,
  who: string,
  from: string,
  to: string,
): Promise<number> {
  const orders = await fetchAllOrders(filters);
  const rows = [HEADERS, ...toRows(orders)];

  const csv = rows
    .map((row) =>
      row
        .map((cell) => {
          const text = String(cell);
          // Quote whenever the cell contains anything that would otherwise
          // break the format — a comma, a quote, or an embedded newline.
          return /[",\n]/.test(text) ? `"${text.replace(/"/g, '""')}"` : text;
        })
        .join(','),
    )
    .join('\r\n');

  const blob = new Blob(['﻿' + csv], { type: 'text/csv;charset=utf-8' });

  triggerDownload(blob, buildFilename(who, from, to, 'csv'));

  return orders.length;
}

/**
 * A real workbook via SheetJS — never a CSV wearing an .xlsx extension.
 *
 * SheetJS is a genuinely large library relative to the rest of this app —
 * bundling it at the top level added ~290KB (gzipped) to every single page
 * load, for every user, whether or not they ever export anything. Loaded
 * dynamically here instead, so that cost is paid only by someone who
 * actually clicks "Export Excel".
 */
export async function exportOrdersXlsx(
  filters: Record<string, unknown>,
  who: string,
  from: string,
  to: string,
): Promise<number> {
  const [orders, XLSX] = await Promise.all([fetchAllOrders(filters), import('xlsx')]);
  const aoa = [HEADERS, ...toRows(orders)];

  const worksheet = XLSX.utils.aoa_to_sheet(aoa);

  // Readable default widths rather than SheetJS's auto-fit-to-nothing —
  // sized to each column's typical content.
  worksheet['!cols'] = [
    { wch: 16 }, { wch: 12 }, { wch: 26 }, { wch: 14 }, { wch: 16 },
    { wch: 10 }, { wch: 12 }, { wch: 12 }, { wch: 14 }, { wch: 14 },
  ];

  const workbook = XLSX.utils.book_new();
  XLSX.utils.book_append_sheet(workbook, worksheet, 'Orders');
  XLSX.writeFile(workbook, buildFilename(who, from, to, 'xlsx'));

  return orders.length;
}
