import { formatNumber } from '@sfa/shared';
import { useQuery } from '@tanstack/react-query';
import { ChevronDown, ChevronRight, ClipboardCheck, FileSpreadsheet, PackageCheck, Printer } from 'lucide-react';
import * as React from 'react';
import { createPortal } from 'react-dom';
import { toast } from 'sonner';
import { Badge, Button, Card, CardContent, CardHeader, CardTitle, EmptyState, ErrorState, LoadingBlock } from '@/components/ui';
import { apiGet, getAccessToken, parseApiError } from '@/lib/api';
import { reasonLabel } from '@/lib/deliveryReasons';
import { receivableRows, TripReceiptDialog } from '@/components/vehiclePlans/TripReceiptDialog';
import { correctableEntries, TripReconciliationActionDialog, type ActionKind } from '@/components/vehiclePlans/TripReconciliationActions';
import type {
  TripAttempt, TripLine, TripLineState, TripOrder, TripProductTotal, TripReconciliationState, TripStockReconciliation,
} from '@/types/tripStockReconciliation';

/**
 * P28a — Vehicle Plans → plan → Trip Stock Reconciliation. READ-ONLY: planned / delivered / not accepted / returned
 * per trip, per product and unit, with drill-down to orders and delivery attempts, plus a printable report and an
 * Excel download.
 * P28b — one write: Record Receipt (TripReceiptDialog, admin only, while receipts are allowed) posts physically received
 * goods through the same core as the order's Receive Rejected Return. Goods never attempted on a trip completed under
 * P28b are shown from their recorded expectation; older trips keep the P28a calculation.
 *
 * P28c — Declare Shortage → Approve Loss (no direct write-off), damaged decisions, recovery after loss, corrections and
 * the physical-stock sign-off / reopen (TripReconciliationActions); commercial status shown beside, never mixed in.
 *
 * P28d — the loading line (header, print) is the server's: "Loaded: confirmed LC-n …", "Loading not verified — emergency bypass"
 * or "Loading not recorded …"; this screen never calls a quantity loaded on its own. Different units are never added together.
 */

type Tone = 'neutral' | 'info' | 'success' | 'warning' | 'danger';

const TRIP_STATE: Record<TripReconciliationState, { tone: Tone; label: string }> = {
  NOT_DISPATCHED: { tone: 'neutral', label: 'Not dispatched' },
  IN_TRANSIT: { tone: 'info', label: 'Trip in progress' },
  OUTSTANDING: { tone: 'warning', label: 'Outstanding quantities' },
  ALL_ACCOUNTED: { tone: 'success', label: 'All return quantities resolved' },
  INCONSISTENT: { tone: 'danger', label: 'Inconsistent quantities' },
  SIGNED_OFF: { tone: 'success', label: 'Physical stock reconciled — signed off' },
};

const LINE_STATE: Record<TripLineState, { tone: Tone; label: string }> = {
  DELIVERED: { tone: 'success', label: 'Delivered' },
  ACCOUNTED: { tone: 'success', label: 'Resolved' },
  AWAITING_RETURN: { tone: 'warning', label: 'Awaiting return' },
  NOT_ATTEMPTED: { tone: 'danger', label: 'Not attempted' },
  ON_VEHICLE: { tone: 'info', label: 'Trip in progress' },
  ORDER_CANCELLED: { tone: 'neutral', label: 'Order cancelled' },
  INCONSISTENT: { tone: 'danger', label: 'Inconsistent' },
  MISSING: { tone: 'danger', label: 'Missing — under investigation' },
  DAMAGED_UNDECIDED: { tone: 'warning', label: 'Damaged — awaiting decision' },
};

/**
 * P28c1 — display only: the SKU is shown beside the name only when it says something the name does not. Some product
 * masters hold the same text in both (e.g. name " भगर (BHAGAR)", SKU "भगर (BHAGAR)"), which printed the name twice.
 * Compared trimmed, with runs of spaces collapsed and case ignored. Stored names and SKUs are never changed.
 */
export function distinctSku(name: string | null | undefined, sku: string | null | undefined): string | null {
  const norm = (v: string | null | undefined) => (v ?? '').replace(/\s+/g, ' ').trim().toLocaleLowerCase();
  const s = (sku ?? '').trim();

  return s === '' || norm(s) === norm(name) ? null : s;
}

/** P28d — what the trip records about loading, in one sentence for the screen (the label itself is the server's). */
export function loadingNote(loading: { evidence: string; label: string }): string {
  if (loading.evidence === 'CONFIRMED') return `${loading.label}. The quantities below are the trip plan; loading was confirmed against it before dispatch.`;
  if (loading.evidence === 'EMERGENCY_BYPASS') return `${loading.label}. The quantities below are the trip plan; loading was not checked before this dispatch.`;
  return `${loading.label}, so every quantity below is the trip plan, not a confirmed load.`;
}

/** The API sends UTC "YYYY-MM-DD HH:MM:SS(.mmm)" without a zone; parse it as UTC and show India time. */
export function formatUtcAsIst(value: string | null): string {
  if (!value) return '—';
  const iso = value.includes('T') ? value : value.replace(' ', 'T');
  const date = new Date(/[zZ]|[+-]\d\d:?\d\d$/.test(iso) ? iso : `${iso}Z`);
  if (Number.isNaN(date.getTime())) return value;

  return date.toLocaleString('en-IN', {
    timeZone: 'Asia/Kolkata', day: '2-digit', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit',
  });
}

/**
 * Decimals to display: the unit's own, unless the recorded value has more (e.g. 2.5 BAG from an older return) — then
 * up to 3, so a recorded quantity is never rounded on screen.
 */
export function displayDecimals(value: number, unitDecimals: number): number {
  const scaled = Math.round(Math.abs(value) * 1000);
  let needed = 3;
  while (needed > 0 && scaled % 10 ** (4 - needed) === 0) needed -= 1;

  return Math.max(unitDecimals, needed);
}

export function formatQty(value: number, unitDecimals: number): string {
  return formatNumber(value, displayDecimals(value, unitDecimals));
}

function qty(value: number, unit: string | null, decimals: number) {
  return (
    <span className="tabular whitespace-nowrap">
      {formatQty(value, decimals)}
      {unit && <span className="ml-1 text-xs text-muted-foreground">{unit}</span>}
    </span>
  );
}

type Splits = { damagedUndecidedQty?: number; damagedDisposedQty?: number; damagedRestockedQty?: number; recoveredSaleableQty?: number; recoveredDamagedQty?: number; netLostQty?: number; lostQty?: number };

/** P28c — what became of damaged goods: awaiting decision · disposed · back to stock after inspection. */
function damagedSplit(x: Splits, unit: string, decimals: number) {
  const parts: string[] = [];
  if ((x.damagedUndecidedQty ?? 0) > 0) parts.push(`awaiting ${formatQty(x.damagedUndecidedQty ?? 0, decimals)}`);
  if ((x.damagedDisposedQty ?? 0) > 0) parts.push(`disposed ${formatQty(x.damagedDisposedQty ?? 0, decimals)}`);
  if ((x.damagedRestockedQty ?? 0) > 0) parts.push(`back to stock ${formatQty(x.damagedRestockedQty ?? 0, decimals)}`);
  return parts.length > 0 ? <div className="text-xs text-muted-foreground">{parts.join(' · ')} {unit}</div> : null;
}

/** P28c — loss ledger: recovered after loss and net lost, shown separately (the loss itself stays as recorded). */
function lostSplit(x: Splits, unit: string, decimals: number) {
  const recovered = (x.recoveredSaleableQty ?? 0) + (x.recoveredDamagedQty ?? 0);
  return recovered > 0 ? <div className="text-xs text-muted-foreground">recovered {formatQty(recovered, decimals)} · net lost {formatQty(x.netLostQty ?? 0, decimals)} {unit}</div> : null;
}

function attemptLabel(a: TripAttempt): string {
  if (a.outcome === 'FULL') return 'Full Delivery';
  if (a.outcome === 'PARTIAL') return 'Partial Delivery';
  if (a.outcome === 'CANCELLED') return 'Cancel Delivery';
  if (a.eventType === 'FAILED') return 'Failed';
  if (a.eventType === 'SKIPPED') return 'Skipped';

  return 'Delivered';
}

/** The order lines and attempts behind one product row. */
function linesForProduct(orders: TripOrder[], p: TripProductTotal): Array<{ order: TripOrder; line: TripLine }> {
  return orders.flatMap((order) => order.lines
    .filter((line) => line.productId === p.productId && line.unit === p.unit)
    .map((line) => ({ order, line })));
}

/** Most pressing first: the product row shows the state of its least settled line, with the same words as the line rows. */
const PRODUCT_STATE_ORDER: TripLineState[] = ['INCONSISTENT', 'NOT_ATTEMPTED', 'AWAITING_RETURN', 'MISSING', 'DAMAGED_UNDECIDED', 'ON_VEHICLE', 'ACCOUNTED', 'DELIVERED', 'ORDER_CANCELLED'];
/** P28c — the screen, print and Excel use these words for a loss record. */
const lostLabel = (historical?: boolean) => (historical ? 'Written off before P28c (no shortage declaration)' : 'Lost (approved)');
const SIGNED_OFF_NOTE = 'This confirms physical stock only. It is not a financial settlement.';
/** What "Resolved" means — and what it does not (shown as a tooltip on screen and as a note in print). */
export const RESOLVED_MEANING = 'Resolved: return quantities are accounted for — every not-accepted or never-attempted quantity has a record '
  + '(restocked, damaged (held) or written off). Damaged (held) goods may still await a separate decision. This is not a reconciliation sign-off.';
const RESOLVED_TITLE = RESOLVED_MEANING;
const DAMAGED_HELD_NOTE = 'Includes damaged (held) — awaiting a separate decision';

/**
 * The product row's badge. Derived from its lines' states — not from "outstanding lines", which only counts once the plan
 * is completed — so goods not accepted on a trip that is still out read "Awaiting return", never "Resolved".
 */
export function productStatus(orders: TripOrder[], p: TripProductTotal): { tone: Tone; label: string; title?: string } {
  const states = linesForProduct(orders, p).map(({ line }) => line.state);
  const state = PRODUCT_STATE_ORDER.find((s) => states.includes(s)) ?? 'DELIVERED';
  const n = states.filter((s) => s === state).length;
  const { tone, label } = LINE_STATE[state];
  const counted = n > 1 && ['INCONSISTENT', 'NOT_ATTEMPTED', 'AWAITING_RETURN', 'MISSING', 'DAMAGED_UNDECIDED', 'ON_VEHICLE'].includes(state);

  return { tone, label: counted ? `${label} · ${n} lines` : label, title: state === 'ACCOUNTED' ? RESOLVED_TITLE : undefined };
}

const PRINT_CSS = `
@media screen { .tsr-print-root { display: none; } }
@media print {
  @page { size: A4 landscape; margin: 8mm; }
  html, body { background: #fff !important; }
  body > *:not(.tsr-print-root) { display: none !important; }
  .tsr-print-root { display: block; color: #000; background: #fff; font-size: 9pt; }
  .tsr-print-root table { width: 100%; border-collapse: collapse; margin-bottom: 4mm; }
  .tsr-print-root th, .tsr-print-root td { border: 1px solid #000; padding: 1.2mm 1.6mm; text-align: left; vertical-align: top; }
  .tsr-print-root th { background: #e5e7eb; font-size: 8pt; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
  .tsr-print-root td.n, .tsr-print-root th.n { text-align: right; }
  .tsr-print-root thead { display: table-header-group; }
  .tsr-print-root tr { break-inside: avoid; }
  .tsr-print-root h1 { font-size: 13pt; margin: 0 0 1mm; } .tsr-print-root h2 { font-size: 10.5pt; margin: 4mm 0 1.5mm; }
  .tsr-print-root .sig { display: grid; grid-template-columns: repeat(3, 1fr); gap: 12mm; margin-top: 12mm; }
  .tsr-print-root .sig div { border-top: 1px solid #000; padding-top: 1mm; }
}
`;

function PrintReport({ data }: { data: TripStockReconciliation }) {
  const p = data.plan;

  return (
    <div className="tsr-print-root">
      <h1>Trip Stock Reconciliation — {p.planNumber} ({p.planDate})</h1>
      <div>Vehicle {p.vehicleRegistrationNumber} · Driver {p.driverName} · Godown {p.godownName ?? '—'}{p.godownCode ? ` (${p.godownCode})` : ''}</div>
      <div>Trip {p.status}{p.completedAt ? ` · completed ${formatUtcAsIst(p.completedAt)}` : ''} · {TRIP_STATE[data.tripState].label}{data.reconciliation?.signedOff ? ` ${formatUtcAsIst(data.reconciliation.signedOffAt)} by ${data.reconciliation.signedOffByName ?? '—'} — ${SIGNED_OFF_NOTE}` : ''}{data.reconciliation?.legacy ? ' · Legacy trip — completed before trip reconciliation' : ''} · {data.loading.label}</div>
      <div>Printed {formatUtcAsIst(new Date().toISOString())} · read-only report, not a loading document (see Vehicle Plan Summary).</div>
      <div>{RESOLVED_MEANING}</div>
      <h2>Product summary</h2>
      <table>
        <thead><tr><th>Product</th><th>Unit</th><th className="n">Planned</th><th className="n">Delivered</th><th className="n">Not accepted</th><th className="n">Not attempted</th><th className="n">Restocked</th><th className="n">Damaged</th><th className="n">Lost (approved)</th><th className="n">Net lost</th><th className="n">Missing</th><th className="n">Awaiting return</th><th className="n">Planned wt (KG)</th></tr></thead>
        <tbody>
          {data.products.map((r) => (
            <tr key={`${r.productId}|${r.unit}`}>
              <td>{r.productName}{distinctSku(r.productName, r.sku) ? ` (${r.sku})` : ''}</td><td>{r.unit}</td>
              {[r.plannedQty, r.deliveredQty, r.notAcceptedQty, (r.expectedNotAttemptedQty ?? 0) + r.notAttemptedQty, r.restockedQty, r.damagedQty ?? 0, r.lostQty ?? r.writtenOffQty, r.netLostQty ?? r.writtenOffQty, r.missingQty ?? 0, r.awaitingReturnQty ?? r.pendingReturnQty].map((v, i) => (
                <td key={i} className="n">{formatQty(v, r.unitDecimals)}</td>
              ))}
              <td className="n">{formatNumber(r.plannedWeightKg, 3)}</td>
            </tr>
          ))}
        </tbody>
      </table>
      <div>No total across products: KG, BAG and PCS are different units. Damaged goods are held outside saleable stock. "Not attempted" is recorded at trip completion; on older trips it is a calculation only.</div>
      <h2>Order lines</h2>
      <table>
        <thead><tr><th>Stop</th><th>Order</th><th>Shop</th><th>Product</th><th>Unit</th><th className="n">Planned</th><th className="n">Delivered</th><th className="n">Not accepted</th><th className="n">Not attempted</th><th className="n">Restocked</th><th className="n">Damaged</th><th className="n">Lost</th><th className="n">Missing</th><th className="n">Awaiting</th><th>State</th></tr></thead>
        <tbody>
          {data.orders.flatMap((o) => o.lines.map((l) => (
            <tr key={`${o.orderId}-${l.orderItemId}`}>
              <td>{o.stopSequence}</td><td>{o.orderNumber}</td><td>{o.retailerName}</td><td>{l.productName}</td><td>{l.unit}</td>
              {[l.plannedQty, l.deliveredQty, l.notAcceptedQty, (l.expectedNotAttemptedQty ?? 0) + l.notAttemptedQty, l.restockedQty, l.damagedQty ?? 0, l.lostQty ?? l.writtenOffQty, l.missingQty ?? 0, l.awaitingReturnQty ?? l.pendingReturnQty].map((v, i) => (
                <td key={i} className="n">{formatQty(v, l.unitDecimals)}</td>
              ))}
              <td>{LINE_STATE[l.state].label}</td>
            </tr>
          )))}
        </tbody>
      </table>
      {data.returns.length > 0 && (
        <>
          <h2>Physical returns recorded</h2>
          <table>
            <thead><tr><th>When</th><th>Order</th><th>Product</th><th className="n">Qty</th><th>Disposition</th><th>Reason</th><th>Recorded by</th></tr></thead>
            <tbody>
              {data.returns.map((r) => (
                <tr key={r.id}>
                  <td>{formatUtcAsIst(r.createdAt)}</td><td>{r.orderNumber}</td><td>{r.productName}</td>
                  <td className="n">{formatNumber(r.returnedQty, 3)} {r.unit}{r.breaksWholeUnitRule ? ' *' : ''}</td>
                  <td>{r.disposition === 'RESTOCK' ? 'Restocked' : r.disposition === 'DAMAGED_RECEIVED' ? 'Damaged — held' : lostLabel(r.historicalWriteOff)}{r.reversedAt ? ' (corrected)' : ''}</td><td>{r.reason}</td><td>{r.receivedByUserName ?? '—'}{r.receivingGodownName ? ` · ${r.receivingGodownName}` : ''}</td>
                </tr>
              ))}
            </tbody>
          </table>
          {data.returns.some((r) => r.breaksWholeUnitRule) && <div>* Recorded before whole-unit checking was added; shown exactly as recorded.</div>}
        </>
      )}
      <div className="sig"><div>Counted / verified by</div><div>Driver</div><div>Super Admin</div></div>
    </div>
  );
}

function AttemptList({ attempts, orderItemId }: { attempts: TripAttempt[]; orderItemId: string }) {
  const relevant = attempts.filter((a) => a.lines.length === 0 || a.lines.some((l) => l.orderItemId === orderItemId));
  if (relevant.length === 0) {
    return <p className="text-xs text-muted-foreground">No delivery attempt recorded on this trip.</p>;
  }

  return (
    <ul className="space-y-1">
      {relevant.map((a) => {
        const line = a.lines.find((l) => l.orderItemId === orderItemId);
        const reason = reasonLabel(a.reason) ?? a.reason;

        return (
          <li key={a.eventId} className="text-xs">
            <Badge tone="info">{attemptLabel(a)}</Badge>{' '}
            <span className="text-muted-foreground">{formatUtcAsIst(a.occurredAt)} · {a.driverName ?? 'Driver'}</span>
            {line
              ? <> — delivered {formatNumber(line.deliveredQty, 3)} {line.unit}, not accepted {formatNumber(line.notAcceptedQty, 3)} {line.unit}</>
              : <> — no product quantities recorded (older Failed/Skipped action)</>}
            {reason && <span className="text-muted-foreground"> · {reason}</span>}
            {a.notes && <span className="text-muted-foreground"> · “{a.notes}”</span>}
          </li>
        );
      })}
    </ul>
  );
}

export function TripStockReconciliationSection({ planId }: { planId: string }) {
  const query = useQuery({
    queryKey: ['trip-stock-reconciliation', planId],
    queryFn: () => apiGet<TripStockReconciliation>(`/vehicle-plans/${planId}/stock-reconciliation`),
  });
  const [open, setOpen] = React.useState<Set<string>>(new Set());
  const [printing, setPrinting] = React.useState(false);
  const [exporting, setExporting] = React.useState(false);
  const [receiptOpen, setReceiptOpen] = React.useState(false);
  const [action, setAction] = React.useState<ActionKind | null>(null);

  React.useEffect(() => {
    if (!printing) return undefined;
    const done = () => setPrinting(false);
    window.addEventListener('afterprint', done);
    const frame = window.requestAnimationFrame(() => window.print());
    return () => { window.cancelAnimationFrame(frame); window.removeEventListener('afterprint', done); };
  }, [printing]);

  const toggle = (key: string) => setOpen((prev) => {
    const next = new Set(prev);
    if (next.has(key)) next.delete(key); else next.add(key);
    return next;
  });

  /** Same authenticated-fetch-to-blob approach as VehiclePlanSummaryPage — the access token lives in memory. */
  async function downloadExcel(planNumber: string) {
    setExporting(true);
    try {
      const response = await fetch(`${import.meta.env.VITE_API_URL}/vehicle-plans/${planId}/stock-reconciliation/report.xlsx`, {
        headers: { Authorization: `Bearer ${getAccessToken() ?? ''}` },
        credentials: 'include',
      });
      if (!response.ok) {
        const body = await response.json().catch(() => null);
        throw new Error(body?.error?.message ?? 'Could not generate the Excel file.');
      }
      const objectUrl = URL.createObjectURL(await response.blob());
      const link = document.createElement('a');
      link.href = objectUrl;
      link.download = `trip-stock-reconciliation_${planNumber.replace(/[^A-Za-z0-9_-]+/g, '-')}.xlsx`;
      link.click();
      URL.revokeObjectURL(objectUrl);
    } catch (error) {
      toast.error(error instanceof Error ? error.message : parseApiError(error).message);
    } finally {
      setExporting(false);
    }
  }

  // A response without the read model's shape (e.g. an older backend without this endpoint) renders nothing rather
  // than a broken card.
  const raw = query.data as TripStockReconciliation | undefined;
  const data = raw && raw.plan && Array.isArray(raw.products) && Array.isArray(raw.orders) ? raw : undefined;
  if (query.isSuccess && data === undefined) return null;

  return (
    <Card className="mb-4">
      <style>{PRINT_CSS}</style>
      <CardHeader>
        <CardTitle className="flex flex-wrap items-center justify-between gap-2">
          <span className="flex items-center gap-2"><ClipboardCheck className="size-4 text-muted-foreground" /> Trip Stock Reconciliation</span>
          {data && <span title={data.tripState === 'ALL_ACCOUNTED' ? RESOLVED_TITLE : undefined}><Badge tone={TRIP_STATE[data.tripState].tone}>{TRIP_STATE[data.tripState].label}</Badge></span>}
        </CardTitle>
      </CardHeader>
      <CardContent className="space-y-4">
        {query.isLoading && <LoadingBlock />}
        {query.isError && <ErrorState message={parseApiError(query.error).message} onRetry={() => void query.refetch()} />}
        {data && (
          <>
            <div className="grid grid-cols-1 gap-x-6 gap-y-1 text-sm sm:grid-cols-2 lg:grid-cols-4">
              <div><span className="text-muted-foreground">Vehicle: </span>{data.plan.vehicleRegistrationNumber}</div>
              <div><span className="text-muted-foreground">Driver: </span>{data.plan.driverName}</div>
              <div><span className="text-muted-foreground">Godown: </span>{data.plan.godownName ?? '—'}{data.plan.godownCode ? ` (${data.plan.godownCode})` : ''}</div>
              <div><span className="text-muted-foreground">Trip: </span>{data.plan.status === 'COMPLETED' ? `Completed ${formatUtcAsIst(data.plan.completedAt)}` : data.plan.status.toLowerCase()}</div>
            </div>
            <div className="rounded-md border border-border bg-muted/40 p-3 text-xs text-muted-foreground">
              <p>{loadingNote(data.loading)}</p>
              <p className="mt-1">“Not attempted” is recorded when the trip is completed and can then be received like not-accepted goods. On a trip still out, or completed before trip stock reconciliation, it is only a calculation (“no return record”). Damaged goods are held outside saleable stock.</p>
            </div>
            {data.receiptsPausedMessage && (
              <p className="rounded-md border border-warning/40 bg-warning/10 px-3 py-2 text-sm" role="status">{data.receiptsPausedMessage}</p>
            )}
            {data.reconciliation?.legacy && (
              <p className="rounded-md border-l-4 border-primary bg-primary/10 px-3 py-2 text-sm" role="note">Legacy trip — completed before trip reconciliation. Not-attempted quantities are a calculation (no return record); this trip cannot be signed off.</p>
            )}
            {data.reconciliation?.signedOff && (
              <p className="rounded-md border-l-4 border-success bg-success/10 px-3 py-2 text-sm" role="status">
                <b>Signed off {formatUtcAsIst(data.reconciliation.signedOffAt)} by {data.reconciliation.signedOffByName ?? '—'}.</b> {SIGNED_OFF_NOTE} Reopen it before any correction or recovery.
              </p>
            )}
            {!data.reconciliation?.signedOff && !data.reconciliation?.legacy && data.plan.status === 'COMPLETED' && (data.reconciliation?.signOffBlockers.length ?? 0) > 0 && (
              <p className="rounded-md border border-border bg-muted/40 px-3 py-2 text-xs text-muted-foreground">Sign off needs: nothing awaiting or missing · no damaged goods awaiting a decision · no inconsistency. Now: {data.reconciliation?.signOffBlockers.join('; ')}.</p>
            )}
            <div className="flex flex-wrap gap-2">
              {data.receiptsAllowed && receivableRows(data).length > 0 && (
                <Button size="sm" onClick={() => setReceiptOpen(true)}><PackageCheck /> Record Receipt</Button>
              )}
              {data.actions?.otherWritesAllowed && data.orders.some((o) => o.lines.some((l) => (l.shortageSources ?? []).length > 0)) && (
                <Button size="sm" variant="outline" onClick={() => setAction('declare')}>Declare Shortage</Button>
              )}
              {data.actions?.otherWritesAllowed && data.orders.some((o) => o.lines.some((l) => (l.shortages ?? []).some((x) => x.stillMissingQty > 0))) && (
                <Button size="sm" variant="outline" onClick={() => setAction('approve')}>Approve Loss</Button>
              )}
              {data.actions?.otherWritesAllowed && data.orders.some((o) => o.lines.some((l) => (l.damagedItems ?? []).some((x) => x.undecidedQty > 0))) && (
                <Button size="sm" variant="outline" onClick={() => setAction('damaged')}>Damaged decision</Button>
              )}
              {data.actions?.stockWritesAllowed && data.orders.some((o) => o.lines.some((l) => (l.losses ?? []).some((x) => x.netQty > 0))) && (
                <Button size="sm" variant="outline" onClick={() => setAction('recover')}>Recovery after loss</Button>
              )}
              {data.actions?.otherWritesAllowed && correctableEntries(data).length > 0 && (
                <Button size="sm" variant="outline" onClick={() => setAction('correct')}>Correct</Button>
              )}
              {!data.reconciliation?.signedOff && !data.reconciliation?.legacy && data.plan.status === 'COMPLETED' && data.reconciliation && (
                <Button size="sm" variant="outline" disabled={!data.reconciliation.canSignOff} onClick={() => setAction('signoff')}>Sign off</Button>
              )}
              {data.actions?.reopenAllowed && (
                <Button size="sm" variant="outline" onClick={() => setAction('reopen')}>Reopen…</Button>
              )}
              <Button variant="outline" size="sm" onClick={() => setPrinting(true)} disabled={data.products.length === 0}><Printer /> Print / Save PDF</Button>
              <Button variant="outline" size="sm" onClick={() => void downloadExcel(data.plan.planNumber)} disabled={exporting || data.products.length === 0}>
                <FileSpreadsheet /> {exporting ? 'Preparing…' : 'Reconciliation Excel'}
              </Button>
            </div>

            {data.products.length === 0 ? (
              <EmptyState title="Nothing on this trip yet" description="Add orders to the plan to see its stock reconciliation." />
            ) : (
              <>
                {/* Desktop / tablet table */}
                <div className="hidden overflow-x-auto rounded-md border border-border md:block">
                  <table className="w-full text-sm">
                    <thead className="bg-muted/50 text-xs text-muted-foreground">
                      <tr>
                        <th className="px-2 py-2 text-left font-medium" />
                        <th className="px-2 py-2 text-left font-medium">Product</th>
                        <th className="px-2 py-2 text-right font-medium">Planned</th>
                        <th className="px-2 py-2 text-right font-medium">Delivered</th>
                        <th className="px-2 py-2 text-right font-medium">Not accepted</th>
                        <th className="px-2 py-2 text-right font-medium">Not attempted</th>
                        <th className="px-2 py-2 text-right font-medium">Restocked</th>
                        <th className="px-2 py-2 text-right font-medium">Damaged</th>
                        <th className="px-2 py-2 text-right font-medium">Lost</th>
                        <th className="px-2 py-2 text-right font-medium">Missing</th>
                        <th className="px-2 py-2 text-right font-medium">Awaiting return</th>
                        <th className="px-2 py-2 text-left font-medium">Status</th>
                      </tr>
                    </thead>
                    <tbody>
                      {data.products.map((p) => {
                        const key = `${p.productId}|${p.unit}`;
                        const expanded = open.has(key);
                        const status = productStatus(data.orders, p);

                        return (
                          <React.Fragment key={key}>
                            <tr className="cursor-pointer border-t border-border hover:bg-muted/30" onClick={() => toggle(key)}>
                              <td className="px-2 py-2 text-muted-foreground">{expanded ? <ChevronDown className="size-4" /> : <ChevronRight className="size-4" />}</td>
                              <td className="px-2 py-2">
                                <span className="font-medium">{p.productName}</span>{distinctSku(p.productName, p.sku) && <> <span className="text-xs text-muted-foreground">{p.sku}</span></>}
                                <div className="text-xs text-muted-foreground">{p.orderCount} order line(s) · planned weight {formatNumber(p.plannedWeightKg, 3)} KG</div>
                              </td>
                              <td className="px-2 py-2 text-right">{qty(p.plannedQty, p.unit, p.unitDecimals)}</td>
                              <td className="px-2 py-2 text-right">{qty(p.deliveredQty, p.unit, p.unitDecimals)}</td>
                              <td className="px-2 py-2 text-right">{qty(p.notAcceptedQty, p.unit, p.unitDecimals)}</td>
                              <td className="px-2 py-2 text-right">{qty((p.expectedNotAttemptedQty ?? 0) + p.notAttemptedQty, p.unit, p.unitDecimals)}
                                {p.notAttemptedQty > 0 && <div className="text-xs text-muted-foreground">no return record</div>}</td>
                              <td className="px-2 py-2 text-right">{qty(p.restockedQty, p.unit, p.unitDecimals)}</td>
                              <td className="px-2 py-2 text-right">{qty(p.damagedQty ?? 0, p.unit, p.unitDecimals)}{damagedSplit(p, p.unit, p.unitDecimals)}</td>
                              <td className="px-2 py-2 text-right">{qty(p.lostQty ?? p.writtenOffQty, p.unit, p.unitDecimals)}{lostSplit(p, p.unit, p.unitDecimals)}</td>
                              <td className="px-2 py-2 text-right">{qty(p.missingQty ?? 0, p.unit, p.unitDecimals)}</td>
                              <td className="px-2 py-2 text-right">{qty(p.awaitingReturnQty ?? p.pendingReturnQty, p.unit, p.unitDecimals)}</td>
                              <td className="px-2 py-2"><span title={status.title}><Badge tone={status.tone}>{status.label}</Badge></span>
                                {status.title && (p.damagedQty ?? 0) > 0 && <div className="mt-1 text-xs text-muted-foreground">{DAMAGED_HELD_NOTE}</div>}
                                {p.cancelledOrderQty > 0 && <div className="mt-1 text-xs text-muted-foreground">{formatQty(p.cancelledOrderQty, p.unitDecimals)} {p.unit} on cancelled orders</div>}
                              </td>
                            </tr>
                            {expanded && linesForProduct(data.orders, p).map(({ order, line }) => (
                              <tr key={`${order.orderId}-${line.orderItemId}`} className="border-t border-border bg-muted/20 align-top">
                                <td />
                                <td className="px-2 py-2">
                                  <div className="text-sm">↳ <span className="font-mono text-xs">{order.orderNumber}</span> · {order.retailerName} <span className="text-xs text-muted-foreground">(stop {order.stopSequence})</span></div>
                                  {line.plannedSource === 'ORDER_QUANTITY_LEGACY' && <div className="text-xs text-muted-foreground">Older plan: planned = order quantity</div>}
                                  {order.cancelledAfterDispatch && <div className="text-xs text-muted-foreground">Order cancelled after dispatch — its quantity was credited back to stock by the cancellation, without a physical receipt.</div>}
                                  <div className="mt-1"><AttemptList attempts={order.attempts} orderItemId={line.orderItemId} /></div>
                                </td>
                                <td className="px-2 py-2 text-right">{qty(line.plannedQty, line.unit, line.unitDecimals)}</td>
                                <td className="px-2 py-2 text-right">{qty(line.deliveredQty, line.unit, line.unitDecimals)}</td>
                                <td className="px-2 py-2 text-right">{qty(line.notAcceptedQty, line.unit, line.unitDecimals)}</td>
                                <td className="px-2 py-2 text-right">{qty((line.expectedNotAttemptedQty ?? 0) + line.notAttemptedQty, line.unit, line.unitDecimals)}
                                  {line.notAttemptedQty > 0 && <div className="text-xs text-muted-foreground">no return record</div>}
                                  {line.notAttemptedRecorded && <div className="text-xs text-muted-foreground">recorded at completion</div>}</td>
                                <td className="px-2 py-2 text-right">{qty(line.restockedQty, line.unit, line.unitDecimals)}</td>
                                <td className="px-2 py-2 text-right">{qty(line.damagedQty ?? 0, line.unit, line.unitDecimals)}{damagedSplit(line, line.unit, line.unitDecimals)}</td>
                                <td className="px-2 py-2 text-right">{qty(line.lostQty ?? line.writtenOffQty, line.unit, line.unitDecimals)}{lostSplit(line, line.unit, line.unitDecimals)}</td>
                                <td className="px-2 py-2 text-right">{qty(line.missingQty ?? 0, line.unit, line.unitDecimals)}</td>
                                <td className="px-2 py-2 text-right">{qty(line.awaitingReturnQty ?? line.pendingReturnQty, line.unit, line.unitDecimals)}</td>
                                <td className="px-2 py-2"><span title={line.state === 'ACCOUNTED' ? RESOLVED_TITLE : undefined}><Badge tone={LINE_STATE[line.state].tone}>{LINE_STATE[line.state].label}</Badge></span>
                                  {line.legacyResolvedQty > 0 && <div className="mt-1 text-xs text-muted-foreground">{formatQty(line.legacyResolvedQty, line.unitDecimals)} {line.unit} resolved before return records existed</div>}
                                </td>
                              </tr>
                            ))}
                          </React.Fragment>
                        );
                      })}
                    </tbody>
                  </table>
                </div>

                {/* Mobile cards */}
                <div className="space-y-3 md:hidden">
                  {data.products.map((p) => {
                    const key = `${p.productId}|${p.unit}`;
                    const rows: Array<[string, number]> = [
                      ['Planned', p.plannedQty], ['Delivered', p.deliveredQty], ['Not accepted', p.notAcceptedQty],
                      ['Not attempted', (p.expectedNotAttemptedQty ?? 0) + p.notAttemptedQty], ['Restocked', p.restockedQty],
                      ['Damaged', p.damagedQty ?? 0], ['Lost (approved)', p.lostQty ?? p.writtenOffQty], ['Missing', p.missingQty ?? 0], ['Awaiting return', p.awaitingReturnQty ?? p.pendingReturnQty],
                    ];

                    return (
                      <div key={key} className="rounded-md border border-border p-3">
                        <div className="flex items-start justify-between gap-2">
                          <div><p className="font-medium">{p.productName}</p><p className="text-xs text-muted-foreground">{distinctSku(p.productName, p.sku) ? `${p.sku} · ` : ''}{p.unit} · planned {formatNumber(p.plannedWeightKg, 3)} KG</p></div>
                          {(() => { const status = productStatus(data.orders, p); return (
                            <div className="max-w-[9.5rem] shrink-0 text-right"><span title={status.title}><Badge tone={status.tone}>{status.label}</Badge></span>
                              {status.title && (p.damagedQty ?? 0) > 0 && <p className="mt-1 text-xs text-muted-foreground">{DAMAGED_HELD_NOTE}</p>}</div>); })()}
                        </div>
                        <dl className="mt-2 grid grid-cols-2 gap-x-3 gap-y-1 text-xs">
                          {rows.map(([label, value]) => (
                            <React.Fragment key={label}><dt className="text-muted-foreground">{label}</dt><dd className="text-right">{qty(value, p.unit, p.unitDecimals)}</dd></React.Fragment>
                          ))}
                        </dl>
                        <button type="button" className="mt-2 text-xs font-medium text-primary" onClick={() => toggle(key)}>
                          {open.has(key) ? 'Hide orders' : `Show orders (${p.orderCount})`}
                        </button>
                        {open.has(key) && linesForProduct(data.orders, p).map(({ order, line }) => (
                          <div key={`${order.orderId}-${line.orderItemId}`} className="mt-2 border-t border-border pt-2 text-xs">
                            <p><span className="font-mono">{order.orderNumber}</span> · {order.retailerName} (stop {order.stopSequence}) <span title={line.state === 'ACCOUNTED' ? RESOLVED_TITLE : undefined}><Badge tone={LINE_STATE[line.state].tone}>{LINE_STATE[line.state].label}</Badge></span></p>
                            <p className="text-muted-foreground">Planned {formatQty(line.plannedQty, line.unitDecimals)} · delivered {formatQty(line.deliveredQty, line.unitDecimals)} · awaiting {formatQty(line.awaitingReturnQty ?? line.pendingReturnQty, line.unitDecimals)} · missing {formatQty(line.missingQty ?? 0, line.unitDecimals)} · not attempted {formatQty((line.expectedNotAttemptedQty ?? 0) + line.notAttemptedQty, line.unitDecimals)} {line.unit}
                              {(line.expectedNotAttemptedQty ?? 0) > 0 && ' (recorded at completion)'}{line.notAttemptedQty > 0 && ' (no return record)'}</p>
                            <div className="mt-1"><AttemptList attempts={order.attempts} orderItemId={line.orderItemId} /></div>
                          </div>
                        ))}
                      </div>
                    );
                  })}
                </div>
                <p className="text-xs text-muted-foreground">Quantities are never added across products or units. Planned weight uses each order line’s recorded weight snapshot.</p>
              </>
            )}

            {data.returns.length > 0 && (
              <div>
                <h3 className="mb-2 text-sm font-semibold">Physical returns recorded for this trip</h3>
                <ul className="divide-y divide-border rounded-md border border-border text-sm">
                  {data.returns.map((r) => (
                    <li key={r.id} className="flex flex-wrap items-start justify-between gap-2 px-3 py-2">
                      <div>
                        <p><span className="font-medium">{r.productName}</span> · <span className="font-mono text-xs">{r.orderNumber}</span></p>
                        <p className="text-xs text-muted-foreground">{formatNumber(r.returnedQty, 3)} {r.unit} — {r.reason}</p>
                        <p className="text-xs text-muted-foreground">{r.receivedByUserName ?? 'Unknown user'} · {formatUtcAsIst(r.createdAt)}{r.receivingGodownName ? ` · ${r.receivingGodownName}` : ''}{r.tripReturnExpectationId ? ' · never attempted' : ''}</p>
                        {r.breaksWholeUnitRule && <p className="text-xs text-amber-700 dark:text-amber-400">Recorded before whole-unit checking was added — shown exactly as recorded.</p>}
                      </div>
                      <div className="flex gap-1">
                        <Badge tone={r.disposition === 'RESTOCK' ? 'success' : r.disposition === 'DAMAGED_RECEIVED' ? 'warning' : 'neutral'}>
                          {r.disposition === 'RESTOCK' ? 'Restocked' : r.disposition === 'DAMAGED_RECEIVED' ? 'Damaged — held' : lostLabel(r.historicalWriteOff)}</Badge>
                        {r.reversedAt && <Badge tone="neutral">Corrected</Badge>}
                      </div>
                    </li>
                  ))}
                </ul>
              </div>
            )}
            {((data.shortages ?? []).length > 0 || (data.reconciliation?.history ?? []).length > 0) && (
              <div className="grid gap-4 md:grid-cols-2">
                {(data.shortages ?? []).length > 0 && (
                  <div>
                    <h3 className="mb-2 text-sm font-semibold">Shortages</h3>
                    <ul className="space-y-2 text-xs">
                      {(data.shortages ?? []).map((sh) => (
                        <li key={sh.id} className="rounded-md border border-border p-2">
                          <p><b>{data.orders.find((o) => o.orderId === sh.orderId)?.orderNumber} — declared {formatNumber(sh.declaredQty, 3)}</b> · {formatUtcAsIst(sh.declaredAt)} · {sh.declaredByName ?? '—'}</p>
                          <p>Driver’s explanation (told to admin by the driver): “{sh.driverExplanation}”</p>
                          <p>Admin’s reason: “{sh.adminReason}”</p>
                          <p className="text-muted-foreground">Approved as loss {formatNumber(sh.approvedQty, 3)} · withdrawn {formatNumber(sh.withdrawnQty, 3)} · open {formatNumber(sh.openQty, 3)}</p>
                        </li>
                      ))}
                    </ul>
                  </div>
                )}
                {(data.reconciliation?.history ?? []).length > 0 && (
                  <div>
                    <h3 className="mb-2 text-sm font-semibold">Reconciliation history</h3>
                    <ul className="space-y-1 text-xs">
                      {(data.reconciliation?.history ?? []).map((h) => (
                        <li key={h.id}>{formatUtcAsIst(h.createdAt)} — <b>{h.action === 'SIGN_OFF' ? 'Signed off' : 'Reopened'}</b> by {h.actorName ?? '—'}{h.note ? ` · “${h.note}”` : ''}</li>
                      ))}
                    </ul>
                  </div>
                )}
              </div>
            )}
            {(data.commercial ?? []).length > 0 && (
              <div>
                <h3 className="mb-2 text-sm font-semibold">Commercial status <span className="font-normal text-muted-foreground">(separate — not part of stock reconciliation)</span></h3>
                <div className="overflow-x-auto rounded-md border border-border">
                  <table className="w-full text-xs">
                    <thead className="bg-muted/50 text-muted-foreground"><tr><th className="px-2 py-1 text-left font-medium">Order</th><th className="px-2 py-1 text-left font-medium">Product</th><th className="px-2 py-1 text-right font-medium">Delivered</th><th className="px-2 py-1 text-right font-medium">Closed</th><th className="px-2 py-1 text-right font-medium">Credit note</th><th className="px-2 py-1 text-left font-medium">Payment</th></tr></thead>
                    <tbody>
                      {(data.commercial ?? []).flatMap((c) => c.lines.map((l) => (
                        <tr key={l.orderItemId} className="border-t border-border"><td className="px-2 py-1 font-mono">{c.orderNumber}</td><td className="px-2 py-1">{l.productName}</td>
                          <td className="px-2 py-1 text-right">{formatNumber(l.deliveredQty, 3)} {l.unit}</td><td className="px-2 py-1 text-right">{formatNumber(l.closedQty, 3)}</td>
                          <td className="px-2 py-1 text-right">{formatNumber(l.creditedQty, 3)}</td><td className="px-2 py-1">{c.paymentStatus ?? '—'}</td></tr>
                      )))}
                    </tbody>
                  </table>
                </div>
              </div>
            )}
            {printing && createPortal(<PrintReport data={data} />, document.body)}
            <TripReceiptDialog data={data} open={receiptOpen} onOpenChange={setReceiptOpen} />
            <TripReconciliationActionDialog data={data} kind={action} open={action !== null} onOpenChange={(o) => { if (!o) setAction(null); }} />
          </>
        )}
      </CardContent>
    </Card>
  );
}
