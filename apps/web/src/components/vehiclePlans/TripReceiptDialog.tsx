import { formatNumber } from '@sfa/shared';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import * as React from 'react';
import { toast } from 'sonner';
import { Button, Field, Input, Select } from '@/components/ui';
import { Dialog, DialogBody, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { apiGet, apiPost, parseApiError } from '@/lib/api';
import type { GodownOption } from '@/types/godowns';
import type { TripReceivableSource, TripStockReconciliation } from '@/types/tripStockReconciliation';

/**
 * P28b — Trip Stock Reconciliation → Record Receipt. Two steps: count (saleable / damaged per line, receiving godown),
 * then review → Verify & Approve. Nothing is saved before approval. Saleable quantity is added to stock once; damaged
 * quantity is recorded as physically received and held outside saleable stock. The server applies the same limits,
 * whole-unit rule and retry protection as the order-level Receive Rejected Return.
 */

interface Row {
  key: string;
  source: TripReceivableSource;
  orderNumber: string;
  retailerName: string;
  productName: string;
  unit: string;
  unitDecimals: number;
}

function decimalsOf(raw: string): number {
  const t = raw.trim();

  return t.includes('.') ? t.slice(t.indexOf('.') + 1).replace(/0+$/, '').length : 0;
}

/**
 * The server's whole-unit rule for one source (saleable + damaged together). An entry finer than the unit allows is let
 * through only when this row's own pending figure is fractional — which happens only when its recorded quantity or an
 * earlier return of it is fractional — there is just one such entry, and the two boxes together resolve exactly what is
 * pending. Another row's history never counts. The server makes the final decision.
 */
export function lineError(saleableRaw: string, damagedRaw: string, row: Pick<Row, 'source' | 'unit' | 'unitDecimals'>): string | null {
  const entries = [saleableRaw.trim(), damagedRaw.trim()].filter((t) => t !== '');
  for (const t of entries) {
    const n = Number(t);
    if (!Number.isFinite(n) || n < 0) return 'Enter 0 or more';
  }
  const total = entries.reduce((sum, t) => sum + Number(t), 0);
  const offPrecision = entries.filter((t) => Number(t) > 0 && decimalsOf(t) > row.unitDecimals).length;
  if (offPrecision > 0) {
    const pendingFractional = decimalsOf(String(row.source.pendingQty)) > row.unitDecimals;
    if (!(pendingFractional && offPrecision === 1 && Math.abs(total - row.source.pendingQty) < 0.0005)) {
      return row.unitDecimals === 0 ? `${row.unit}: whole numbers only` : `${row.unit}: at most ${row.unitDecimals} decimals`;
    }
  }
  if (total > row.source.pendingQty + 0.0005) return `Only ${formatNumber(row.source.pendingQty, 3)} ${row.unit} are not back`;

  return null;
}

export function receivableRows(data: TripStockReconciliation): Row[] {
  return data.orders.flatMap((o) => o.lines.flatMap((l) => (l.receivableSources ?? []).map((src) => ({
    key: `${src.sourceType}:${src.sourceId}`,
    source: src,
    orderNumber: o.orderNumber,
    retailerName: o.retailerName,
    productName: l.productName,
    unit: l.unit,
    unitDecimals: l.unitDecimals,
  }))));
}

export function TripReceiptDialog({ data, open, onOpenChange }: { data: TripStockReconciliation; open: boolean; onOpenChange: (open: boolean) => void }) {
  const queryClient = useQueryClient();
  const rows = React.useMemo(() => receivableRows(data), [data]);
  const godowns = useQuery({ queryKey: ['godowns', 'options'], queryFn: () => apiGet<GodownOption[]>('/godowns/options'), enabled: open });
  const [step, setStep] = React.useState<'count' | 'review'>('count');
  const [godownId, setGodownId] = React.useState('');
  const [note, setNote] = React.useState('');
  const [saleable, setSaleable] = React.useState<Record<string, string>>({});
  const [damaged, setDamaged] = React.useState<Record<string, string>>({});
  const keyRef = React.useRef<string>(crypto.randomUUID());
  const submittedRef = React.useRef(false);

  React.useEffect(() => {
    if (!open) return;
    keyRef.current = crypto.randomUUID();
    submittedRef.current = false;
    setStep('count'); setNote(''); setSaleable({}); setDamaged({});
    setGodownId(data.plan.godownId ?? '');
  }, [open]); // eslint-disable-line react-hooks/exhaustive-deps

  /** A new key once anything changes after a submit, so a corrected receipt is never mistaken for a replay. */
  const edited = () => { if (submittedRef.current) { keyRef.current = crypto.randomUUID(); submittedRef.current = false; } };

  const lineState = rows.map((row) => {
    const s = saleable[row.key] ?? '';
    const d = damaged[row.key] ?? '';
    const sNum = Number(s.trim() || 0);
    const dNum = Number(d.trim() || 0);
    const error = lineError(s, d, row);

    return { row, s, d, sNum, dNum, error, active: sNum > 0 || dNum > 0 };
  });
  const active = lineState.filter((l) => l.active);
  const hasError = lineState.some((l) => l.error !== null);
  const canReview = active.length > 0 && !hasError && godownId !== '';

  const mutation = useMutation({
    mutationFn: () => apiPost<TripStockReconciliation & { receipt: { receiptBatchId: string | null } }>(
      `/vehicle-plans/${data.plan.id}/stock-reconciliation/receipts`, {
        idempotencyKey: keyRef.current,
        receivingGodownId: godownId,
        note: note.trim(),
        lines: active.map((l) => ({
          sourceType: l.row.source.sourceType, sourceId: l.row.source.sourceId,
          saleableQty: l.s.trim() || '0', damagedQty: l.d.trim() || '0',
        })),
      }),
    onSuccess: async () => {
      toast.success('Receipt approved. Saleable goods are back in stock; damaged goods are held.');
      onOpenChange(false);
      await queryClient.invalidateQueries({ queryKey: ['trip-stock-reconciliation', data.plan.id] });
      await queryClient.invalidateQueries({ queryKey: ['delivery-reconciliation'] });
    },
    onError: async (error) => {
      toast.error(parseApiError(error).message);
      await queryClient.invalidateQueries({ queryKey: ['trip-stock-reconciliation', data.plan.id] });
    },
  });

  const godownName = (godowns.data ?? []).find((g) => g.id === godownId)?.name ?? '—';
  const restockByProduct = new Map<string, { qty: number; unit: string; decimals: number }>();
  for (const l of active) {
    if (l.sNum <= 0) continue;
    const k = `${l.row.productName}|${l.row.unit}`;
    const cur = restockByProduct.get(k) ?? { qty: 0, unit: l.row.unit, decimals: l.row.unitDecimals };
    cur.qty += l.sNum;
    restockByProduct.set(k, cur);
  }

  return (
    <Dialog open={open} onOpenChange={(o) => { if (!mutation.isPending) onOpenChange(o); }}>
      <DialogContent size="xl">
        <DialogHeader>
          <DialogTitle>Record Receipt — {data.plan.planNumber}</DialogTitle>
          <DialogDescription>
            Count what physically arrived at the godown. Nothing is saved until you press Verify &amp; Approve on the review step.
          </DialogDescription>
        </DialogHeader>
        <DialogBody>
          {step === 'count' ? (
            <div className="space-y-3">
              <Field label="Receiving godown" htmlFor="trip-receipt-godown" required>
                <Select id="trip-receipt-godown" value={godownId} onChange={(e) => { edited(); setGodownId(e.target.value); }}>
                  <option value="">Choose…</option>
                  {(godowns.data ?? []).map((g) => <option key={g.id} value={g.id}>{g.name} ({g.code})</option>)}
                </Select>
              </Field>
              {rows.length === 0 ? (
                <p className="text-sm text-muted-foreground">Nothing on this trip is waiting to be received.</p>
              ) : (
                // Phone width: each line is a small card (order, product, not back, then the two counts side by side);
                // from sm upwards the same cells form the table.
                <div className="rounded-md border border-border sm:overflow-x-auto">
                  <table className="block w-full text-sm sm:table">
                    <thead className="hidden bg-muted/50 text-xs text-muted-foreground sm:table-header-group">
                      <tr>
                        <th className="px-3 py-2 text-left font-medium">Order · source</th>
                        <th className="px-3 py-2 text-left font-medium">Product</th>
                        <th className="px-3 py-2 text-right font-medium">Not back</th>
                        <th className="px-3 py-2 text-right font-medium">Saleable</th>
                        <th className="px-3 py-2 text-right font-medium">Damaged</th>
                      </tr>
                    </thead>
                    <tbody className="block sm:table-row-group">
                      {lineState.map(({ row, s, d, error }) => (
                        <tr key={row.key} className="grid grid-cols-2 gap-x-3 gap-y-1 border-border px-3 py-2 align-top [&:not(:first-child)]:border-t sm:table-row sm:border-t sm:p-0">
                          <td className="col-span-2 block sm:table-cell sm:px-3 sm:py-2"><span className="font-mono text-xs">{row.orderNumber}</span> · {row.retailerName}
                            <div className="text-xs text-muted-foreground">{row.source.label}</div></td>
                          <td className="block sm:table-cell sm:px-3 sm:py-2">{row.productName}</td>
                          <td className="block text-right tabular sm:table-cell sm:px-3 sm:py-2"><span className="text-xs text-muted-foreground sm:hidden" aria-hidden="true">Not back </span>{formatNumber(row.source.pendingQty, Math.max(row.unitDecimals, decimalsOf(String(row.source.pendingQty))))} <span className="text-xs text-muted-foreground">{row.unit}</span></td>
                          <td className="block sm:table-cell sm:px-3 sm:py-2 sm:text-right">
                            <span className="text-xs text-muted-foreground sm:hidden" aria-hidden="true">Saleable</span>
                            <label className="sr-only" htmlFor={`sal-${row.key}`}>Saleable quantity for {row.productName} on {row.orderNumber}</label>
                            <Input id={`sal-${row.key}`} className="w-full text-right sm:ml-auto sm:w-24" inputMode="decimal" value={s}
                              onChange={(e) => { edited(); setSaleable((p) => ({ ...p, [row.key]: e.target.value })); }} aria-invalid={error !== null} />
                          </td>
                          <td className="block sm:table-cell sm:px-3 sm:py-2 sm:text-right">
                            <span className="text-xs text-muted-foreground sm:hidden" aria-hidden="true">Damaged</span>
                            <label className="sr-only" htmlFor={`dam-${row.key}`}>Damaged quantity for {row.productName} on {row.orderNumber}</label>
                            <Input id={`dam-${row.key}`} className="w-full text-right sm:ml-auto sm:w-24" inputMode="decimal" value={d}
                              onChange={(e) => { edited(); setDamaged((p) => ({ ...p, [row.key]: e.target.value })); }} aria-invalid={error !== null} />
                            {error && <p className="mt-1 text-right text-xs text-destructive">{error}</p>}
                          </td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
              )}
              <label className="flex flex-col gap-1.5 text-sm">
                <span className="font-medium">Note (optional)</span>
                <textarea rows={2} maxLength={500} value={note} onChange={(e) => { edited(); setNote(e.target.value); }}
                  placeholder="e.g. counted with the driver at the loading bay"
                  className="flex w-full rounded-md border border-input bg-background px-3 py-2 text-sm" />
              </label>
            </div>
          ) : (
            <div className="space-y-3 text-sm">
              <div className="overflow-x-auto rounded-md border border-border">
                <table className="w-full text-sm">
                  <thead className="bg-muted/50 text-xs text-muted-foreground">
                    <tr><th className="px-3 py-2 text-left font-medium">Product</th><th className="px-3 py-2 text-left font-medium">Order</th>
                      <th className="px-3 py-2 text-right font-medium">Saleable → stock</th><th className="px-3 py-2 text-right font-medium">Damaged (held)</th>
                      <th className="px-3 py-2 text-right font-medium">Still not back after this</th></tr>
                  </thead>
                  <tbody>
                    {active.map((l) => (
                      <tr key={l.row.key} className="border-t border-border">
                        <td className="px-3 py-2">{l.row.productName}</td>
                        <td className="px-3 py-2 font-mono text-xs">{l.row.orderNumber}</td>
                        <td className="px-3 py-2 text-right tabular text-success">+{formatNumber(l.sNum, Math.max(l.row.unitDecimals, decimalsOf(l.s.trim())))} {l.row.unit}</td>
                        <td className="px-3 py-2 text-right tabular">{formatNumber(l.dNum, Math.max(l.row.unitDecimals, decimalsOf(l.d.trim())))} {l.row.unit}</td>
                        <td className="px-3 py-2 text-right tabular">{formatNumber(Math.max(0, l.row.source.pendingQty - l.sNum - l.dNum), Math.max(l.row.unitDecimals, decimalsOf(String(l.row.source.pendingQty))))} {l.row.unit}</td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
              <p className="rounded-md border-l-4 border-success bg-success/10 px-3 py-2">
                <b>Stock effect on approval:</b>{' '}
                {restockByProduct.size === 0 ? 'none (damaged goods only).' : [...restockByProduct.entries()].map(([k, v]) => `${k.split('|')[0]} +${formatNumber(v.qty, v.decimals)} ${v.unit}`).join(', ')}.
                {' '}Damaged quantities are recorded as physically received and are <b>not</b> added to saleable stock.
              </p>
              <p className="text-muted-foreground">Receiving godown: {godownName}. Verified and approved by you; the server records the time. Invoices, payments and credit notes are not changed.</p>
            </div>
          )}
        </DialogBody>
        <DialogFooter>
          {step === 'count' ? (
            <>
              <Button variant="outline" onClick={() => onOpenChange(false)}>Close</Button>
              <Button disabled={!canReview} onClick={() => setStep('review')}>Review</Button>
            </>
          ) : (
            <>
              <Button variant="outline" disabled={mutation.isPending} onClick={() => setStep('count')}>Back</Button>
              <Button loading={mutation.isPending} disabled={mutation.isPending} onClick={() => { submittedRef.current = true; mutation.mutate(); }}>
                Verify &amp; Approve
              </Button>
            </>
          )}
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}
