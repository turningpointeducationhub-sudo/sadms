import { formatCurrency, formatNumber } from '@sfa/shared';
import { FileSpreadsheet, Printer } from 'lucide-react';
import * as React from 'react';
import { createPortal } from 'react-dom';
import { Button, Card, CardContent, EmptyState, LoadingBlock } from '@/components/ui';
import { cn } from '@/lib/utils';

/**
 * Vehicle Plan Summary -> Order Details (GET /reports/vehicle-plan-summary/order-details).
 *
 * Two views over the same filtered plans:
 *  - Client Report: the dispatch/collection sheet — one row per order per
 *    plan, one quantity column per product/unit riding on the report's trips
 *    (same columns, same order, in every trip block, on screen, in print and
 *    in the Excel export), the issued invoice number(s), BILL AMT., and blank
 *    RECEIVED/BALANCE/TOTAL/REMARK cells for entry at collection.
 *  - Detailed Items: the original item-level rows, identical to the Excel
 *    "Order Details" sheet.
 *
 * Every figure is computed server-side (VehiclePlanSummaryController::
 * buildClientReport()); this component only lays it out.
 */

export interface ProductColumn {
  /** `${productId}|${unit}` — one column per product per unit, never merged or converted. */
  key: string;
  productId: string;
  name: string;
  unit: string;
}

export interface ClientReportRow {
  srNo: number;
  orderId: string;
  orderNumber: string;
  /** Issued INV/ numbers for the order; empty when no invoice has been issued. */
  invoiceNumbers: string[];
  salesman: string | null;
  shopName: string;
  quantities: Record<string, number | null>;
  billAmount: number;
  cash: null;
  online: null;
  balance: null;
  total: null;
  remark: null;
  tripQuantityDiffersFromOrder: boolean;
  /** The order is also on another trip, so its BILL AMT. (the full order value) appears there too. */
  splitAcrossTrips: boolean;
}

export interface ClientReportPlan {
  planId: string;
  planNumber: string;
  planDate: string;
  status: string;
  vehicleRegistrationNumber: string;
  driverName: string;
  routeNames: string[];
  rows: ClientReportRow[];
  totals: { quantities: Record<string, number | null>; billAmount: number };
  planNotes: string[];
}

export interface DetailItem {
  planNumber: string;
  planDate: string;
  planStatus: string;
  vehicleRegistrationNumber: string;
  driverName: string;
  stopSequence: number | null;
  retailerName: string;
  retailerCode: string;
  retailerPhone: string | null;
  areaAddress: string;
  orderNumber: string;
  /** P37 — issued invoice number(s) of the order; empty = not generated. */
  invoiceNumbers?: string[];
  orderStatus: string;
  productName: string;
  sku: string;
  unit: string;
  orderedQuantity: number;
  itemWeightKg: number;
  orderTotalAmount: number;
  plannedTripQuantity: number;
  plannedTripWeightKg: number;
}

export interface OrderDetailsResponse {
  from: string;
  to: string;
  productColumns: ProductColumn[];
  notes: string[];
  plans: ClientReportPlan[];
  items: DetailItem[];
}

type View = 'client' | 'items';

/** One horizontal slice of the sheet: identifying columns always, some product columns, and (last slice only) BILL AMT. + collection columns. */
export interface SheetSection {
  columns: ProductColumn[];
  trailing: boolean;
  label: string | null;
}

/**
 * A4 landscape fits the identifying columns plus 9 product columns, or plus 3
 * product columns and the BILL AMT./collection columns. Beyond that the
 * printout splits horizontally rather than shrinking text: every section
 * repeats SR. NO.–SHOP NAME, and BILL AMT./collection sit in the last one.
 */
const PRINT_PRODUCTS_PER_SECTION = 9;
const PRINT_PRODUCTS_WITH_TRAILING = 3;

export function printSections(columns: ProductColumn[]): SheetSection[] {
  if (columns.length <= PRINT_PRODUCTS_WITH_TRAILING) {
    return [{ columns, trailing: true, label: null }];
  }

  const chunks: ProductColumn[][] = [];
  for (let i = 0; i < columns.length; i += PRINT_PRODUCTS_PER_SECTION) {
    chunks.push(columns.slice(i, i + PRINT_PRODUCTS_PER_SECTION));
  }
  const lastFitsTrailing = chunks[chunks.length - 1]!.length <= PRINT_PRODUCTS_WITH_TRAILING;
  const sections: Omit<SheetSection, 'label'>[] = chunks.map((chunk, i) => ({
    columns: chunk,
    trailing: lastFitsTrailing && i === chunks.length - 1,
  }));
  if (!lastFitsTrailing) sections.push({ columns: [], trailing: true });

  let first = 1;
  return sections.map((s, i) => {
    const range = s.columns.length > 0 ? `products ${first}–${first + s.columns.length - 1} of ${columns.length}` : 'bill amount and collection';
    first += s.columns.length;
    return { ...s, label: `Section ${i + 1} of ${sections.length}: ${range}` };
  });
}

/** 'YYYY-MM-DD' -> 'DD/MM/YYYY' by string, never through a Date (plan_date is a business date, not an instant). */
function formatPlanDate(date: string): string {
  const [y, m, d] = date.split('-');
  return `${d}/${m}/${y}`;
}

function formatQty(value: number | null | undefined): string {
  if (value === null || value === undefined) return '';
  return Number.isInteger(value) ? formatNumber(value) : formatNumber(value, 3);
}

function formatAmount(value: number | null): string {
  return value === null ? '' : formatCurrency(value, false);
}

/** Shared by the on-screen table and every print section so they can never drift. */
function ClientReportSheet({
  plan, section, notes, sticky,
}: { plan: ClientReportPlan; section: SheetSection; notes: string[] | null; sticky: boolean }) {
  const routes = plan.routeNames.length > 0 ? plan.routeNames.join(', ') : '—';
  const stick = (n: 1 | 2 | 3 | 4) => (sticky ? `vps-stick vps-stick-${n}` : '');

  return (
    <section className="vps-client-sheet" aria-label={`Client Report ${plan.planNumber}${section.label ? ` — ${section.label}` : ''}`}>
      <div className="vps-client-heading">
        <p><strong>DATE:</strong> {formatPlanDate(plan.planDate)}</p>
        <p><strong>ROUTE / BEAT:</strong> {routes}</p>
        <p className="vps-client-meta">
          Vehicle Plan {plan.planNumber} · {plan.vehicleRegistrationNumber} · Driver {plan.driverName}
          {section.label && <> · {section.label}</>}
        </p>
      </div>

      <div className="vps-client-scroll">
        <table className="vps-client-table">
          <colgroup>
            <col className="vps-c-sr" />
            <col className="vps-c-salesman" />
            <col className="vps-c-invoice" />
            <col className="vps-c-shop" />
            {section.columns.map((c) => <col key={c.key} className="vps-c-product" />)}
            {section.trailing && (
              <>
                <col className="vps-c-bill" />
                <col className="vps-c-coll" /><col className="vps-c-coll" /><col className="vps-c-coll" /><col className="vps-c-coll" />
                <col className="vps-c-remark" />
              </>
            )}
          </colgroup>
          <thead>
            <tr>
              <th rowSpan={2} className={stick(1)}>SR. NO.</th>
              <th rowSpan={2} className={stick(2)}>SALESMAN</th>
              <th rowSpan={2} className={stick(3)}>INVOICE NO.</th>
              <th rowSpan={2} className={stick(4)}>SHOP NAME</th>
              {section.columns.map((c) => (
                <th key={c.key} rowSpan={2} title={`${c.name} (${c.unit})`}>
                  {c.name}<span className="vps-unit">({c.unit})</span>
                </th>
              ))}
              {section.trailing && (
                <>
                  <th rowSpan={2}>BILL AMT.</th>
                  <th colSpan={2}>RECEIVED</th>
                  <th rowSpan={2}>BALANCE</th>
                  <th rowSpan={2}>TOTAL</th>
                  <th rowSpan={2}>REMARK</th>
                </>
              )}
            </tr>
            <tr>
              {section.trailing && (
                <>
                  <th>CASH</th>
                  <th>ONLINE</th>
                </>
              )}
            </tr>
          </thead>
          <tbody>
            {plan.rows.map((row) => (
              <tr key={row.orderId}>
                <td className={cn('text-center', stick(1))}>{row.srNo}</td>
                <td className={stick(2)}>{row.salesman ?? ''}</td>
                <td className={cn('whitespace-nowrap', stick(3))}>
                  {row.invoiceNumbers.length > 0 ? row.invoiceNumbers.join(', ') : <span className="text-muted-foreground" title="No invoice issued yet">Not generated</span>}
                  {row.splitAcrossTrips && <span title="Also on another trip — BILL AMT. is the full order value"> †</span>}
                </td>
                <td className={cn('vps-shop', stick(4))}>{row.shopName}</td>
                {section.columns.map((c) => <td key={c.key} className="text-right">{formatQty(row.quantities[c.key])}</td>)}
                {section.trailing && (
                  <>
                    <td className="text-right">{formatAmount(row.billAmount)}</td>
                    {/* Reserved for handwritten entry at collection — always empty. */}
                    <td /><td /><td /><td /><td />
                  </>
                )}
              </tr>
            ))}
            {plan.rows.length === 0 && (
              <tr>
                <td colSpan={4 + section.columns.length + (section.trailing ? 6 : 0)} className="text-center">No orders on this vehicle plan.</td>
              </tr>
            )}
          </tbody>
          <tfoot>
            <tr className="vps-total-row">
              <td colSpan={4} className={cn('text-right', stick(1))}>TOTAL</td>
              {section.columns.map((c) => <td key={c.key} className="text-right">{formatQty(plan.totals.quantities[c.key])}</td>)}
              {section.trailing && (
                <>
                  <td className="text-right">{formatAmount(plan.totals.billAmount)}</td>
                  <td /><td /><td /><td /><td />
                </>
              )}
            </tr>
          </tfoot>
        </table>
      </div>

      {notes && (
        <ul className="vps-client-notes">
          {[...notes, ...plan.planNotes].map((note) => <li key={note}>Note: {note}</li>)}
        </ul>
      )}
    </section>
  );
}

const DETAIL_HEADERS = [
  'Sr No', 'Vehicle Plan No', 'Plan Date', 'Plan Status', 'Vehicle Number', 'Driver Name', 'Stop Sequence',
  'Retailer Name', 'Retailer Code', 'Retailer Mobile', 'Area / Address', 'Order No', 'Invoice Number', 'Order Status',
  'Product Name', 'SKU', 'Unit', 'Ordered Quantity', 'Item Weight (KG)', 'Order Total Amount',
  'Planned This Trip Quantity', 'Planned This Trip Weight (KG)',
];

function DetailedItemsTable({ items }: { items: DetailItem[] }) {
  return (
    <div className="overflow-x-auto scrollbar-thin">
      <table className="w-full min-w-[1800px] border-collapse text-xs">
        <thead className="bg-muted/50 text-left">
          <tr>{DETAIL_HEADERS.map((h) => <th key={h} className="border-b border-border px-2 py-2 font-semibold">{h}</th>)}</tr>
        </thead>
        <tbody>
          {items.map((item, i) => (
            <tr key={i} className="border-b border-border/60">
              <td className="px-2 py-1.5">{i + 1}</td>
              <td className="px-2 py-1.5 font-mono">{item.planNumber}</td>
              <td className="px-2 py-1.5">{item.planDate}</td>
              <td className="px-2 py-1.5">{item.planStatus}</td>
              <td className="px-2 py-1.5">{item.vehicleRegistrationNumber}</td>
              <td className="px-2 py-1.5">{item.driverName}</td>
              <td className="px-2 py-1.5 text-right">{item.stopSequence ?? ''}</td>
              <td className="px-2 py-1.5">{item.retailerName}</td>
              <td className="px-2 py-1.5">{item.retailerCode}</td>
              <td className="px-2 py-1.5">{item.retailerPhone ?? ''}</td>
              <td className="px-2 py-1.5">{item.areaAddress}</td>
              <td className="px-2 py-1.5 font-mono">{item.orderNumber}</td>
              <td className="px-2 py-1.5 font-mono">{item.invoiceNumbers && item.invoiceNumbers.length > 0 ? item.invoiceNumbers.join(', ') : <span className="font-sans text-muted-foreground">Not generated</span>}</td>
              <td className="px-2 py-1.5">{item.orderStatus}</td>
              <td className="px-2 py-1.5">{item.productName}</td>
              <td className="px-2 py-1.5">{item.sku}</td>
              <td className="px-2 py-1.5">{item.unit}</td>
              <td className="px-2 py-1.5 text-right">{formatNumber(item.orderedQuantity, 3)}</td>
              <td className="px-2 py-1.5 text-right">{formatNumber(item.itemWeightKg, 3)}</td>
              <td className="px-2 py-1.5 text-right">{formatCurrency(item.orderTotalAmount, false)}</td>
              <td className="px-2 py-1.5 text-right">{formatNumber(item.plannedTripQuantity, 3)}</td>
              <td className="px-2 py-1.5 text-right">{formatNumber(item.plannedTripWeightKg, 3)}</td>
            </tr>
          ))}
        </tbody>
      </table>
    </div>
  );
}


/**
 * Screen styles for the bordered sheet plus the print rules. Column widths
 * are px on screen (the table scrolls sideways inside its own box, with
 * SR. NO.–SHOP NAME pinned) and mm in print (sized so a section always fits
 * A4 landscape at a readable size — see printSections()). Printing renders
 * the sections into a portal on <body> and hides everything else.
 */
const SHEET_CSS = `
.vps-client-sheet { margin-bottom: 1.5rem; }
.vps-client-heading { display: flex; flex-wrap: wrap; gap: 0.25rem 1.5rem; margin-bottom: 0.5rem; font-size: 0.875rem; }
.vps-client-meta { width: 100%; color: hsl(var(--muted-foreground)); font-size: 0.75rem; }
.vps-client-scroll { overflow-x: auto; max-width: 100%; }
.vps-client-table { table-layout: fixed; width: max-content; border-collapse: separate; border-spacing: 0; font-size: 0.75rem;
  border-top: 1px solid hsl(var(--foreground) / 0.55); border-left: 1px solid hsl(var(--foreground) / 0.55); }
.vps-client-table th, .vps-client-table td { border-right: 1px solid hsl(var(--foreground) / 0.55); border-bottom: 1px solid hsl(var(--foreground) / 0.55);
  padding: 3px 5px; vertical-align: middle; background: hsl(var(--card)); }
.vps-client-table th { text-align: center; font-weight: 700; padding: 3px 3px; background: hsl(var(--muted)); overflow-wrap: anywhere; line-height: 1.25; }
.vps-client-table th .vps-unit { display: block; font-weight: 600; }
.vps-client-table td.vps-shop { overflow-wrap: anywhere; }
.vps-client-table .vps-total-row td { font-weight: 700; }
.vps-c-sr { width: 44px; } .vps-c-salesman { width: 110px; } .vps-c-invoice { width: 150px; } .vps-c-shop { width: 230px; }
.vps-c-product { width: 104px; } .vps-c-bill { width: 110px; } .vps-c-coll { width: 88px; } .vps-c-remark { width: 130px; }
.vps-stick { position: sticky; z-index: 1; }
.vps-stick-1 { left: 0; } .vps-stick-2 { left: 44px; } .vps-stick-3 { left: 154px; } .vps-stick-4 { left: 304px; box-shadow: 2px 0 0 hsl(var(--foreground) / 0.25); }
.vps-client-notes { margin-top: 0.4rem; font-size: 0.7rem; color: hsl(var(--muted-foreground)); }
@media screen { .vps-print-root { display: none; } }
@media print {
  @page { size: A4 landscape; margin: 8mm; }
  html, body { background: #fff !important; }
  body > *:not(.vps-print-root) { display: none !important; }
  .vps-print-root { display: block; color: #000; background: #fff; }
  .vps-print-root .vps-client-sheet { break-before: page; margin-bottom: 0; }
  .vps-print-root .vps-client-sheet:first-child { break-before: auto; }
  .vps-print-root .vps-client-scroll { overflow: visible; }
  .vps-print-root .vps-client-table { width: 100%; font-size: 8.5pt; border-color: #000; }
  .vps-print-root .vps-client-table th, .vps-print-root .vps-client-table td { border-color: #000; background: #fff; }
  .vps-print-root .vps-client-table th { font-size: 7.5pt; }
  .vps-print-root .vps-client-table th { background: #e5e7eb; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
  .vps-print-root .vps-client-table thead { display: table-header-group; }
  .vps-print-root .vps-client-table tfoot { display: table-row-group; }
  .vps-print-root .vps-client-table tr { break-inside: avoid; }
  .vps-print-root .vps-c-sr { width: 9mm; } .vps-print-root .vps-c-salesman { width: 22mm; } .vps-print-root .vps-c-invoice { width: 33mm; }
  .vps-print-root .vps-c-shop { width: 45mm; } .vps-print-root .vps-c-product { width: 18.5mm; } .vps-print-root .vps-c-bill { width: 24mm; }
  .vps-print-root .vps-c-coll { width: 17mm; } .vps-print-root .vps-c-remark { width: 22mm; }
  .vps-print-root .vps-client-notes { color: #000; }
}
`;

export function VehiclePlanOrderDetails({
  data, loading, error, onDownloadClientExcel, exporting,
}: {
  data: OrderDetailsResponse | undefined;
  loading: boolean;
  error: string | null;
  onDownloadClientExcel: () => void;
  exporting: boolean;
}) {
  const [view, setView] = React.useState<View>('client');
  const [printing, setPrinting] = React.useState(false);

  React.useEffect(() => {
    if (!printing) return undefined;
    const done = () => setPrinting(false);
    window.addEventListener('afterprint', done);
    // One frame so the portal is in the DOM before the print dialog snapshots it.
    const frame = window.requestAnimationFrame(() => window.print());
    return () => {
      window.cancelAnimationFrame(frame);
      window.removeEventListener('afterprint', done);
    };
  }, [printing]);

  const plans = data?.plans ?? [];
  const columns = data?.productColumns ?? [];
  const notes = data?.notes ?? [];
  const screenSection: SheetSection = { columns, trailing: true, label: null };
  const sections = React.useMemo(() => printSections(columns), [columns]);

  return (
    <Card className="mt-4">
      <style>{SHEET_CSS}</style>
      <CardContent>
        <div className="mb-3 flex flex-wrap items-center justify-between gap-3">
          <div>
            <h2 className="text-base font-semibold">Order Details</h2>
          </div>
          {view === 'client' && (
            <div className="flex flex-wrap gap-2">
              <Button variant="outline" size="sm" onClick={() => setPrinting(true)} disabled={plans.length === 0}>
                <Printer /> Print / Save PDF
              </Button>
              <Button variant="outline" size="sm" onClick={onDownloadClientExcel} disabled={exporting || plans.length === 0}>
                <FileSpreadsheet /> {exporting ? 'Preparing…' : 'Client Report Excel'}
              </Button>
            </div>
          )}
        </div>

        <div className="mb-4 flex flex-wrap items-center gap-4 border-b border-border" role="tablist">
          {([['client', 'Client Report'], ['items', 'Detailed Items']] as [View, string][]).map(([value, label]) => (
            <button
              key={value}
              type="button"
              role="tab"
              aria-selected={view === value}
              onClick={() => setView(value)}
              className={cn(
                'border-b-2 px-1 py-2 text-sm font-medium transition-colors',
                view === value ? 'border-primary text-foreground' : 'border-transparent text-muted-foreground hover:text-foreground',
              )}
            >
              {label}
            </button>
          ))}
        </div>

        {loading ? (
          <LoadingBlock />
        ) : error ? (
          <p className="text-sm text-destructive">{error}</p>
        ) : view === 'client' ? (
          plans.length === 0 ? (
            <EmptyState title="No vehicle plans found for the selected date range." description="Try a wider date range or clear a filter." />
          ) : (
            plans.map((plan) => <ClientReportSheet key={plan.planId} plan={plan} section={screenSection} notes={notes} sticky />)
          )
        ) : (data?.items.length ?? 0) === 0 ? (
          <EmptyState title="No order items for the selected date range." description="Try a wider date range or clear a filter." />
        ) : (
          <DetailedItemsTable items={data!.items} />
        )}
      </CardContent>

      {printing && createPortal(
        <div className="vps-print-root">
          {plans.flatMap((plan) => sections.map((section, i) => (
            <ClientReportSheet
              key={`${plan.planId}-${i}`}
              plan={plan}
              section={section}
              notes={i === sections.length - 1 ? notes : null}
              sticky={false}
            />
          )))}
        </div>,
        document.body,
      )}
    </Card>
  );
}
