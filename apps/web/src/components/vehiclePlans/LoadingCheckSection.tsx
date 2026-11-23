import { formatNumber } from '@sfa/shared';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import axios from 'axios';
import { AlertTriangle, ClipboardCheck } from 'lucide-react';
import * as React from 'react';
import { toast } from 'sonner';
import { Badge, Button, Card, CardContent, CardHeader, CardTitle, Input } from '@/components/ui';
import { Dialog, DialogBody, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { formatUtcAsIst } from '@/components/vehiclePlans/TripStockReconciliationSection';
import { apiGet, apiPost, parseApiError } from '@/lib/api';
import type { LoadingCheckSummary, LoadingPlannedLine, LoadingState } from '@/types/tripLoading';

/**
 * P28d — loading confirmation before dispatch (Vehicle Plans → plan, while PLANNED).
 * The Super Admin counts what is physically on the vehicle and records a loading check: MATCHED when every planned line
 * is loaded as planned, SHORT otherwise (kept as history; dispatch stays blocked; orders and invoices are never reduced).
 * A check never changes stock, orders or invoices — Dispatch Vehicle still does those, once. Every rule is the server's:
 * this screen only shows what GET /vehicle-plans/{id}/loading-checks says, and the server re-checks on dispatch.
 * An older backend without the endpoint (404) shows nothing here and keeps the earlier dispatch behaviour.
 */

export const loadingQueryKey = (planId: string) => ['vehicle-plans', planId, 'loading-checks'];

export function useLoadingState(planId: string, enabled: boolean) {
  return useQuery({
    queryKey: loadingQueryKey(planId),
    enabled,
    retry: false,
    queryFn: async () => {
      try {
        const res = await apiGet<LoadingState>(`/vehicle-plans/${planId}/loading-checks`);
        // Anything that is not the loading read model (an older backend's answer) means: no loading confirmation here.
        return res && typeof res === 'object' && !Array.isArray(res) && 'dispatchRequiresCheck' in res ? res : null;
      } catch (error) {
        if (axios.isAxiosError(error) && error.response?.status === 404) return null; // backend without P28d
        throw error;
      }
    },
  });
}

/** "just now", "15 min ago", "3 h 5 min ago", "2 days ago" for a UTC "YYYY-MM-DD HH:MM:SS(.mmm)" value. */
export function ageText(utc: string | null | undefined, now: Date = new Date()): string {
  if (!utc) return '';
  const iso = utc.includes('T') ? utc : utc.replace(' ', 'T');
  const t = new Date(/[zZ]|[+-]\d\d:?\d\d$/.test(iso) ? iso : `${iso}Z`).getTime();
  if (Number.isNaN(t)) return '';
  const min = Math.max(0, Math.floor((now.getTime() - t) / 60000));
  if (min < 1) return 'just now';
  if (min < 60) return `${min} min ago`;
  const h = Math.floor(min / 60);
  if (h < 48) return `${h} h${min % 60 ? ` ${min % 60} min` : ''} ago`;
  return `${Math.floor(h / 24)} days ago`;
}

const qtyText = (v: number, decimals: number, unit: string) => `${formatNumber(v, decimals)} ${unit}`;
/** A recorded quantity without padding: 2 BAG, 9.5 KG, 9.995 KG. */
const compactQty = (v: number) => formatNumber(v, Number.isInteger(v) ? 0 : Math.min(3, (String(v).split('.')[1] ?? '').length));

export function checkBadge(state: LoadingState): { tone: 'success' | 'warning' | 'danger' | 'neutral'; label: string } {
  const c = state.activeCheck;
  if (!c) return { tone: 'neutral', label: state.history.length > 0 ? 'No current valid check' : 'Loading not checked' };
  if (!c.applies && c.result === 'MATCHED') return { tone: 'danger', label: `${c.label} out of date — recheck required` };
  if (c.result === 'SHORT') return { tone: 'warning', label: `Short · ${c.label}` };
  return { tone: 'success', label: `Loading matched · ${c.label}` };
}

/** Plan page card: status, why dispatch is blocked, the emergency-bypass warning, the count action and the history. */
export function LoadingCheckCard({ planId, state }: { planId: string; state: LoadingState }) {
  const [open, setOpen] = React.useState(false);
  const planned = state.planStatus === 'PLANNED';
  const badge = checkBadge(state);
  const c = state.activeCheck;

  return (
    <Card>
      <CardHeader className="flex flex-row flex-wrap items-center justify-between gap-2">
        <CardTitle className="flex items-center gap-2"><ClipboardCheck className="size-4" /> Loading check</CardTitle>
        {planned ? <Badge tone={badge.tone}>{badge.label}</Badge> : <Badge tone={state.evidence.evidence === 'CONFIRMED' ? 'success' : state.evidence.evidence === 'EMERGENCY_BYPASS' ? 'danger' : 'neutral'}>{state.evidence.label}</Badge>}
      </CardHeader>
      <CardContent className="space-y-3 text-sm">
        {state.bypass && planned && <BypassWarning bypass={state.bypass} />}
        {planned && (
          <>
            {c && c.applies && c.result === 'MATCHED' && (
              <div className="rounded-md border-l-4 border-emerald-600 bg-emerald-50 px-3 py-2 dark:bg-emerald-950/30">
                <b>Loading confirmed.</b> {c.label} by {c.checkedByName ?? '—'}, {formatUtcAsIst(c.checkedAt)} ({ageText(c.checkedAt)}): {c.lineCount} line(s), every line as planned.
              </div>
            )}
            {c && c.result === 'SHORT' && c.applies === false && c.reasons.length > 0 && (
              <div className="rounded-md border-l-4 border-amber-500 bg-amber-50 px-3 py-2 dark:bg-amber-950/30">
                <b>What you can do</b>
                <ul className="ml-4 mt-1 list-disc">
                  <li>Wait until the goods are in the godown, load them, then confirm loaded quantities again.</li>
                  <li>Or reopen the plan to Draft and change it (remove the order, or plan it for another trip).</li>
                </ul>
                <p className="mt-1 text-xs">The system never reduces an order or invoice to match what was loaded.</p>
              </div>
            )}
            {state.dispatchBlockedReason && state.dispatchRequiresCheck && (state.bypass ? (
              <p className="text-muted-foreground" role="status">{state.dispatchBlockedReason} Or — only while the
                emergency bypass is in force — dispatch under it; the trip is then recorded as not verified.</p>
            ) : (
              <p className="text-muted-foreground" role="status">Dispatch is blocked: {state.dispatchBlockedReason}</p>
            ))}
            {state.goneOrders.length > 0 && (
              <p className="text-destructive">Order {state.goneOrders.join(', ')} on this plan is cancelled. Reopen the plan to Draft and remove it, then check loading.</p>
            )}
            <div className="flex flex-wrap gap-2">
              <Button onClick={() => setOpen(true)} disabled={!state.canRecordCheck}>Confirm Loaded Quantities</Button>
            </div>
          </>
        )}
        {state.history.length > 0 && <LoadingHistory history={state.history} />}
      </CardContent>
      {planned && <LoadingCheckDialog planId={planId} state={state} open={open} onOpenChange={setOpen} />}
    </Card>
  );
}

export function BypassWarning({ bypass }: { bypass: NonNullable<LoadingState['bypass']> }) {
  return (
    <div className="flex gap-2 rounded-md border-l-4 border-destructive bg-red-50 px-3 py-2 text-destructive dark:bg-red-950/30" role="alert">
      <AlertTriangle className="mt-0.5 size-4 shrink-0" />
      <div>
        <b>Emergency mode: loading-check bypass is in force</b> until {formatUtcAsIst(bypass.expiresAt)} (authorised by {bypass.authorisedBy}: {bypass.reason}).
        A trip dispatched under it is recorded as <b>“Loading not verified — emergency bypass”</b>. All other dispatch checks still apply.
      </div>
    </div>
  );
}

function LoadingHistory({ history }: { history: LoadingCheckSummary[] }) {
  return (
    <div>
      <h3 className="mb-1 text-sm font-medium">History</h3>
      <ol className="ml-4 list-disc space-y-1 text-xs text-muted-foreground">
        {history.map((h) => (
          <li key={h.id}>
            <span className="font-medium text-foreground">{h.label}</span> · {h.result === 'MATCHED' ? 'Matched' : 'Short'}
            {h.shortLines.length > 0 && ` (${h.shortLines.map((l) => `${l.productName} ${compactQty(l.loadedQty)} of ${compactQty(l.plannedQty)} ${l.unit}`).join('; ')})`}
            {' '}· {h.checkedByName ?? '—'} · {formatUtcAsIst(h.checkedAt)}
            {h.note ? ` · “${h.note}”` : ''}
            {h.usedForDispatchAt ? ' · used for dispatch' : h.supersededText ? ` · ${h.supersededText}` : h.active ? ' · current' : ''}
          </li>
        ))}
      </ol>
    </div>
  );
}

/** Whole-unit and decimals rule for a loaded quantity; null = fine. */
export function loadedError(raw: string, line: LoadingPlannedLine): string | null {
  const v = raw.trim();
  if (v === '') return 'Enter what was loaded.';
  if (!/^\d+(\.\d+)?$/.test(v)) return 'Enter a number (0 or more).';
  const frac = v.includes('.') ? v.split('.')[1].replace(/0+$/, '') : '';
  if (frac.length > line.unitDecimals) return line.unitDecimals === 0 ? `${line.unit}: whole units only.` : `${line.unit}: at most ${line.unitDecimals} decimal place(s).`;
  if (Number(v) > line.plannedQty + 1e-9) return 'More than planned — load only the planned quantity.';
  return null;
}

export function LoadingCheckDialog({ planId, state, open, onOpenChange }: { planId: string; state: LoadingState; open: boolean; onOpenChange: (o: boolean) => void }) {
  const queryClient = useQueryClient();
  const [loaded, setLoaded] = React.useState<Record<string, string>>({});
  const [note, setNote] = React.useState('');
  const keyRef = React.useRef<string>(crypto.randomUUID());
  const submittedRef = React.useRef(false);
  const versionRef = React.useRef(state.contentVersion);

  React.useEffect(() => {
    if (!open) return;
    keyRef.current = crypto.randomUUID();
    submittedRef.current = false;
    versionRef.current = state.contentVersion; // the plan version the count is taken on
    setLoaded({}); setNote('');
  }, [open]); // eslint-disable-line react-hooks/exhaustive-deps

  const edited = () => { if (submittedRef.current) { keyRef.current = crypto.randomUUID(); submittedRef.current = false; } };
  const rows = state.lines.map((line) => {
    const raw = loaded[line.vehiclePlanOrderItemId] ?? '';
    const error = loadedError(raw, line);
    const short = error === null && Number(raw) < line.plannedQty - 1e-9;
    return { line, raw, error, short };
  });
  const hasError = rows.some((r) => r.error !== null);
  const shortCount = rows.filter((r) => r.short).length;

  const mutation = useMutation({
    mutationFn: () => {
      submittedRef.current = true;
      return apiPost<LoadingState>(`/vehicle-plans/${planId}/loading-checks`, {
        idempotencyKey: keyRef.current,
        basedOnContentVersion: versionRef.current,
        note: note.trim() || null,
        lines: rows.map((r) => ({ vehiclePlanOrderItemId: r.line.vehiclePlanOrderItemId, loadedQty: r.raw.trim() })),
      });
    },
    onSuccess: async (res) => {
      toast[res.activeCheck?.result === 'MATCHED' ? 'success' : 'warning'](res.activeCheck?.result === 'MATCHED'
        ? `${res.activeCheck.label} recorded: every line loaded as planned.`
        : `${res.activeCheck?.label ?? 'Check'} recorded as short. Dispatch stays blocked.`);
      onOpenChange(false);
      await queryClient.invalidateQueries({ queryKey: loadingQueryKey(planId) });
    },
    onError: async (error) => {
      toast.error(parseApiError(error).message);
      await queryClient.invalidateQueries({ queryKey: loadingQueryKey(planId) });
    },
  });

  return (
    <Dialog open={open} onOpenChange={(o) => { if (!mutation.isPending) onOpenChange(o); }}>
      <DialogContent size="xl">
        <DialogHeader>
          <DialogTitle>Confirm loaded quantities — {state.planNumber}</DialogTitle>
          <DialogDescription>
            Count what is physically on the vehicle. In this version every line must equal the plan. Recording a check does not change
            stock, orders, invoices or payments.
          </DialogDescription>
        </DialogHeader>
        <DialogBody className="space-y-3">
          {/* Phone width: each line is a small card; from sm upwards the same cells form the table. */}
          <div className="rounded-md border border-border sm:overflow-x-auto">
            <table className="block w-full text-sm sm:table">
              <thead className="hidden bg-muted/50 text-xs text-muted-foreground sm:table-header-group">
                <tr>
                  <th className="px-3 py-2 text-left font-medium">Order · shop</th>
                  <th className="px-3 py-2 text-left font-medium">Product</th>
                  <th className="px-3 py-2 text-right font-medium">Planned</th>
                  <th className="px-3 py-2 text-right font-medium">Loaded</th>
                </tr>
              </thead>
              <tbody className="block sm:table-row-group">
                {rows.map(({ line, raw, error, short }) => (
                  <tr key={line.vehiclePlanOrderItemId} className={`grid grid-cols-2 gap-x-3 gap-y-1 border-border px-3 py-2 align-top [&:not(:first-child)]:border-t sm:table-row sm:border-t sm:p-0 ${short ? 'bg-amber-50 dark:bg-amber-950/20' : ''}`}>
                    <td className="col-span-2 block sm:table-cell sm:px-3 sm:py-2"><span className="font-mono text-xs">{line.orderNumber}</span> · {line.retailerName ?? '—'}</td>
                    <td className="block sm:table-cell sm:px-3 sm:py-2">{line.productName}</td>
                    <td className="block text-right tabular sm:table-cell sm:px-3 sm:py-2"><span className="text-xs text-muted-foreground sm:hidden" aria-hidden="true">Planned </span>{qtyText(line.plannedQty, line.unitDecimals, line.unit)}</td>
                    <td className="col-span-2 block sm:table-cell sm:px-3 sm:py-2 sm:text-right">
                      <label className="sr-only" htmlFor={`ld-${line.vehiclePlanOrderItemId}`}>Loaded quantity for {line.productName} on {line.orderNumber}</label>
                      <div className="flex items-center justify-end gap-2">
                        <span className="text-xs text-muted-foreground sm:hidden" aria-hidden="true">Loaded</span>
                        <Input id={`ld-${line.vehiclePlanOrderItemId}`} className="w-28 text-right sm:w-24" inputMode="decimal" value={raw}
                          onChange={(e) => { edited(); setLoaded((p) => ({ ...p, [line.vehiclePlanOrderItemId]: e.target.value })); }} aria-invalid={error !== null && raw !== ''} />
                        <span className="text-xs text-muted-foreground">{line.unit}</span>
                      </div>
                      {raw !== '' && error && <p className="mt-1 text-right text-xs text-destructive">{error}</p>}
                      {short && <p className="mt-1 text-right text-xs text-amber-700">Short by {formatNumber(line.plannedQty - Number(raw), line.unitDecimals)} {line.unit}</p>}
                      {raw !== '' && !error && !short && <p className="mt-1 text-right text-xs text-emerald-700">✓ matches</p>}
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
          {shortCount > 0 && !hasError && (
            <div className="rounded-md border-l-4 border-amber-500 bg-amber-50 px-3 py-2 text-sm dark:bg-amber-950/30">
              <b>{shortCount} line(s) short.</b> You can record this check so the shortage is on record, but the vehicle cannot be dispatched with it.
              Orders and invoices are not reduced.
            </div>
          )}
          <label className="flex flex-col gap-1.5 text-sm">
            <span className="font-medium">Note (optional)</span>
            <textarea rows={2} maxLength={500} value={note} onChange={(e) => { edited(); setNote(e.target.value); }}
              placeholder="e.g. counted with the driver at the loading bay" className="flex w-full rounded-md border border-input bg-background px-3 py-2 text-sm" />
          </label>
        </DialogBody>
        <DialogFooter>
          <Button variant="outline" onClick={() => onOpenChange(false)} disabled={mutation.isPending}>Cancel</Button>
          <Button loading={mutation.isPending} disabled={hasError || mutation.isPending || rows.length === 0} onClick={() => mutation.mutate()}>Record loading check</Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}
