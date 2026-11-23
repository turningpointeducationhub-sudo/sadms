import { formatNumber } from '@sfa/shared';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import * as React from 'react';
import { toast } from 'sonner';
import { Button, Field, Input, Select } from '@/components/ui';
import { Dialog, DialogBody, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { apiPost, parseApiError } from '@/lib/api';
import type { TripLine, TripOrder, TripStockReconciliation } from '@/types/tripStockReconciliation';

/**
 * P28c — the trip-reconciliation actions after receipt (design DESIGN_P28c.md): Declare Shortage, Approve Loss, Damaged
 * decision, Recovery after loss, Correct, Sign off, Reopen. Every dialog: form → review (quantities and their stock
 * effect) → explicit confirmation → one request with a stable idempotency key (a new key once anything is edited after a
 * submit). The server applies every rule again and makes the final decision; its refusal is shown as it is.
 */

export type ActionKind = 'declare' | 'approve' | 'damaged' | 'recover' | 'correct' | 'signoff' | 'reopen';

interface LineRef { order: TripOrder; line: TripLine }

function allLines(data: TripStockReconciliation): LineRef[] {
  return data.orders.flatMap((order) => order.lines.map((line) => ({ order, line })));
}

function decimalsOf(raw: string): number {
  const t = raw.trim();

  return t.includes('.') ? t.slice(t.indexOf('.') + 1).replace(/0+$/, '').length : 0;
}

/** Quantity check mirroring the server: positive, ≤ max, the unit's decimals — except the exact fractional remainder. */
export function qtyIssue(raw: string, unit: string, unitDecimals: number, max: number, allowZero = false): string | null {
  const t = raw.trim();
  if (t === '') return allowZero ? null : 'Enter a quantity';
  const n = Number(t);
  if (!Number.isFinite(n) || n < 0) return 'Enter 0 or more';
  if (n === 0) return allowZero ? null : 'Enter a quantity greater than zero';
  if (n > max + 0.0005) return `At most ${formatNumber(max, 3)} ${unit}`;
  const exactFractionalRemainder = decimalsOf(String(max)) > unitDecimals && Math.abs(n - max) < 0.0005;
  if (decimalsOf(t) > unitDecimals && !exactFractionalRemainder) return unitDecimals === 0 ? `${unit}: whole numbers only` : `${unit}: at most ${unitDecimals} decimals`;

  return null;
}

/** Entries that can be corrected (active, not a historical write-off). */
export function correctableEntries(data: TripStockReconciliation): Array<{ type: 'RETURN_FACT' | 'DECISION' | 'RECOVERY'; id: string; label: string; stockEffect: number; unit: string }> {
  const out: Array<{ type: 'RETURN_FACT' | 'DECISION' | 'RECOVERY'; id: string; label: string; stockEffect: number; unit: string }> = [];
  const orderNo = new Map(data.orders.map((o) => [o.orderId, o.orderNumber]));
  for (const r of data.returns) {
    if (r.reversedAt || r.historicalWriteOff) continue;
    const kind = r.disposition === 'RESTOCK' ? 'Restocked' : r.disposition === 'DAMAGED_RECEIVED' ? 'Damaged — held' : 'Lost (approved)';
    out.push({ type: 'RETURN_FACT', id: r.id, label: `${kind} ${formatNumber(r.returnedQty, 3)} ${r.unit ?? ''} · ${r.productName ?? ''} · ${r.orderNumber ?? ''}`, stockEffect: r.disposition === 'RESTOCK' ? -r.returnedQty : 0, unit: r.unit ?? '' });
  }
  for (const d of data.decisions ?? []) {
    if (d.reversedAt) continue;
    out.push({ type: 'DECISION', id: d.id, label: `${d.decision === 'DISPOSED' ? 'Disposed' : 'Back to stock after inspection'} ${formatNumber(d.qty, 3)} · ${orderNo.get(d.orderId) ?? ''}`, stockEffect: d.decision === 'DISPOSED' ? 0 : -d.qty, unit: '' });
  }
  for (const r of data.recoveries ?? []) {
    if (r.reversedAt) continue;
    out.push({ type: 'RECOVERY', id: r.id, label: `Recovered after loss: saleable ${formatNumber(r.saleableQty, 3)}, damaged ${formatNumber(r.damagedQty, 3)} · ${orderNo.get(r.orderId) ?? ''}`, stockEffect: -r.saleableQty, unit: '' });
  }

  return out;
}

function TextArea({ id, value, onChange, placeholder }: { id: string; value: string; onChange: (v: string) => void; placeholder?: string }) {
  return (
    <textarea id={id} rows={2} maxLength={500} value={value} placeholder={placeholder} onChange={(e) => onChange(e.target.value)}
      className="flex w-full rounded-md border border-input bg-background px-3 py-2 text-sm" />
  );
}

function Effect({ tone, children }: { tone: 'ok' | 'warn' | 'info'; children: React.ReactNode }) {
  const cls = tone === 'ok' ? 'border-success bg-success/10' : tone === 'warn' ? 'border-warning bg-warning/10' : 'border-primary bg-primary/10';

  return <p className={`rounded-md border-l-4 px-3 py-2 text-sm ${cls}`}>{children}</p>;
}

export function TripReconciliationActionDialog({ data, kind, open, onOpenChange }: { data: TripStockReconciliation; kind: ActionKind | null; open: boolean; onOpenChange: (open: boolean) => void }) {
  const queryClient = useQueryClient();
  const lines = React.useMemo(() => allLines(data), [data]);
  const [step, setStep] = React.useState<'form' | 'review'>('form');
  const [f, setF] = React.useState<Record<string, string>>({});
  const [confirm, setConfirm] = React.useState(false);
  const keyRef = React.useRef<string>(crypto.randomUUID());
  const submittedRef = React.useRef(false);

  React.useEffect(() => {
    if (!open) return;
    keyRef.current = crypto.randomUUID(); submittedRef.current = false;
    setStep('form'); setF({}); setConfirm(false);
  }, [open, kind]);

  const set = (k: string, v: string) => {
    if (submittedRef.current) { keyRef.current = crypto.randomUUID(); submittedRef.current = false; }
    setF((p) => ({ ...p, [k]: v }));
  };

  // ---- options per action
  const sources = lines.flatMap(({ order, line }) => (line.shortageSources ?? []).map((s) => ({ ...s, order, line, key: `${s.sourceType}:${s.sourceId}` })));
  const shortages = lines.flatMap(({ order, line }) => (line.shortages ?? []).filter((s) => s.stillMissingQty > 0).map((s) => ({ ...s, order, line })));
  const damaged = lines.flatMap(({ order, line }) => (line.damagedItems ?? []).filter((d) => d.undecidedQty > 0).map((d) => ({ ...d, order, line })));
  const losses = lines.flatMap(({ order, line }) => (line.losses ?? []).filter((l) => l.netQty > 0).map((l) => ({ ...l, order, line })));
  const entries = correctableEntries(data);

  const src = sources.find((s) => s.key === f.source) ?? sources[0];
  const sh = shortages.find((s) => s.id === f.shortage) ?? shortages[0];
  const dm = damaged.find((d) => d.refId === f.damaged) ?? damaged[0];
  const ls = losses.find((l) => l.factId === f.loss) ?? losses[0];
  const en = entries.find((e) => e.id === f.entry) ?? entries[0];
  const reason = (f.reason ?? '').trim();

  // ---- validation and request per action
  let error: string | null = null;
  let review: React.ReactNode = null;
  let path = '';
  let body: Record<string, unknown> = {};
  let title = '';
  let needsConfirm = false;
  let confirmText = '';
  switch (kind) {
    case 'declare':
      title = 'Declare Shortage';
      if (!src) { error = 'Nothing on this trip is awaiting return.'; break; }
      error = qtyIssue(f.qty ?? '', src.line.unit, src.line.unitDecimals, src.awaitingQty)
        ?? ((f.driver ?? '').trim() === '' ? 'Record the driver’s explanation (as told to you)' : null)
        ?? (reason.length < 10 ? 'Give your reason (at least 10 characters)' : null);
      path = 'shortages';
      body = { lines: [{ sourceType: src.sourceType, sourceId: src.sourceId, qty: (f.qty ?? '').trim(), driverExplanation: (f.driver ?? '').trim(), adminReason: reason }] };
      review = <Effect tone="info">{formatNumber(Number(f.qty || 0), 3)} {src.line.unit} of {src.line.productName} ({src.order.orderNumber}) will show as <b>Missing — under investigation</b>. Saleable stock: no change. Nothing is written off; if the goods come back, record a receipt.</Effect>;
      break;
    case 'approve':
      title = 'Approve Loss';
      if (!sh) { error = 'No declared shortage is still missing.'; break; }
      error = qtyIssue(f.qty ?? '', sh.line.unit, sh.line.unitDecimals, sh.stillMissingQty) ?? (reason.length < 10 ? 'Give the approval reason (at least 10 characters)' : null);
      path = 'losses'; needsConfirm = true; confirmText = 'I confirm these goods are lost. No stock or money changes.';
      body = { reason, confirm: true, lines: [{ shortageId: sh.id, qty: (f.qty ?? '').trim() }] };
      review = <Effect tone="warn">Approve loss of {formatNumber(Number(f.qty || 0), 3)} {sh.line.unit} ({sh.line.productName}, {sh.order.orderNumber}). Saleable stock: <b>no change</b>. Quantities only — <b>not a financial write-off</b>; order, invoice, credit notes and payments are not changed.</Effect>;
      break;
    case 'damaged': {
      title = 'Damaged goods — decision';
      if (!dm) { error = 'No damaged goods await a decision.'; break; }
      const dispose = (f.dispose ?? '').trim(); const restock = (f.restock ?? '').trim();
      const total = Number(dispose || 0) + Number(restock || 0);
      error = qtyIssue(dispose, dm.line.unit, dm.line.unitDecimals, dm.undecidedQty, true) ?? qtyIssue(restock, dm.line.unit, dm.line.unitDecimals, dm.undecidedQty, true)
        ?? (total <= 0 ? 'Enter a quantity to dispose or to return to stock' : null)
        ?? (total > dm.undecidedQty + 0.0005 ? `Only ${formatNumber(dm.undecidedQty, 3)} ${dm.line.unit} await a decision` : null)
        ?? (Number(restock || 0) > 0 && (f.note ?? '').trim() === '' ? 'Record what was inspected for the part returned to stock' : null)
        ?? (reason.length < 10 ? 'Give the reason (at least 10 characters)' : null);
      path = 'damaged-decisions';
      body = { reason, inspectionNote: (f.note ?? '').trim(), lines: [{ refType: dm.refType, refId: dm.refId, disposeQty: dispose || '0', restockQty: restock || '0' }] };
      review = <Effect tone="ok">Saleable stock: <b>+{formatNumber(Number(restock || 0), 3)} {dm.line.unit} once</b> (inspected). Disposed {formatNumber(Number(dispose || 0), 3)} {dm.line.unit}: no stock change — it never entered saleable stock.</Effect>;
      break;
    }
    case 'recover': {
      title = 'Recovery after loss';
      if (!ls) { error = 'No approved loss is left to recover.'; break; }
      const s = (f.saleable ?? '').trim(); const d = (f.damagedQty ?? '').trim();
      const total = Number(s || 0) + Number(d || 0);
      error = qtyIssue(s, ls.line.unit, ls.line.unitDecimals, ls.netQty, true) ?? qtyIssue(d, ls.line.unit, ls.line.unitDecimals, ls.netQty, true)
        ?? (total <= 0 ? 'Enter the recovered quantity' : null)
        ?? (total > ls.netQty + 0.0005 ? `Only ${formatNumber(ls.netQty, 3)} ${ls.line.unit} of this loss are not yet recovered` : null)
        ?? (reason.length < 10 ? 'Say where the goods were found (at least 10 characters)' : null);
      path = 'recoveries';
      body = { lossFactId: ls.factId, saleableQty: s || '0', damagedQty: d || '0', reason };
      review = <Effect tone="ok">Recorded as a recovery linked to the loss (the loss stays recorded). Saleable stock: <b>+{formatNumber(Number(s || 0), 3)} {ls.line.unit} once</b>. Damaged {formatNumber(Number(d || 0), 3)} {ls.line.unit} held outside stock, awaiting a decision. Net lost after this: {formatNumber(Math.max(0, ls.netQty - total), 3)} {ls.line.unit}.</Effect>;
      break;
    }
    case 'correct':
      title = 'Correct an entry';
      if (!en) { error = 'No entry can be corrected.'; break; }
      error = reason.length < 10 ? 'Give the reason (at least 10 characters)' : null;
      path = 'corrections';
      body = { entryType: en.type, entryId: en.id, reason };
      review = <Effect tone="warn">The entry is reversed, never deleted. {en.stockEffect < 0 ? <>Saleable stock: <b>{formatNumber(en.stockEffect, 3)}</b> (refused if that stock is already promised to open orders or used).</> : 'No stock movement.'} The server refuses with an explanation when the goods were sent out again or a later entry depends on this one; nothing is changed then.</Effect>;
      break;
    case 'signoff':
      title = 'Sign off physical stock reconciliation';
      needsConfirm = true; confirmText = 'I confirm the physical stock of this trip is reconciled. This is not a financial settlement.';
      path = 'sign-off';
      body = { note: reason, confirm: true };
      review = <Effect tone="ok">Records the sign-off with your name and time. It confirms <b>physical stock only</b> — it is not a financial settlement; payments, closures and credit notes stay as they are. Further changes need Reopen first.</Effect>;
      break;
    case 'reopen':
      title = 'Reopen reconciliation';
      error = reason.length < 10 ? 'Give the reason (at least 10 characters)' : null;
      needsConfirm = true; confirmText = 'Reopen this trip’s physical stock reconciliation.';
      path = 'reopen';
      body = { reason, confirm: true };
      review = <Effect tone="warn">Receipts, recovery, decisions and corrections become possible again. The sign-off stays in the history.</Effect>;
      break;
    default:
      break;
  }

  const mutation = useMutation({
    mutationFn: () => apiPost(`/vehicle-plans/${data.plan.id}/stock-reconciliation/${path}`, { idempotencyKey: keyRef.current, ...body }),
    onSuccess: async () => {
      toast.success(`${title}: recorded.`);
      onOpenChange(false);
      await queryClient.invalidateQueries({ queryKey: ['trip-stock-reconciliation', data.plan.id] });
      await queryClient.invalidateQueries({ queryKey: ['delivery-reconciliation'] });
    },
    onError: async (e) => {
      toast.error(parseApiError(e).message);
      await queryClient.invalidateQueries({ queryKey: ['trip-stock-reconciliation', data.plan.id] });
    },
  });

  if (!kind) return null;
  const blockers = data.reconciliation?.signOffBlockers ?? [];
  const canSubmit = !mutation.isPending && (!needsConfirm || confirm);

  return (
    <Dialog open={open} onOpenChange={(o) => { if (!mutation.isPending) onOpenChange(o); }}>
      <DialogContent size="lg">
        <DialogHeader>
          <DialogTitle>{title} — {data.plan.planNumber}</DialogTitle>
          <DialogDescription>Nothing is saved until you confirm on the review step.</DialogDescription>
        </DialogHeader>
        <DialogBody>
          {step === 'form' ? (
            <div className="space-y-3 text-sm">
              {kind === 'declare' && src && (
                <>
                  <Field label="Line" htmlFor="p28c-source"><Select id="p28c-source" value={src.key} onChange={(e) => set('source', e.target.value)}>
                    {sources.map((s) => <option key={s.key} value={s.key}>{s.order.orderNumber} · {s.line.productName} · {s.label} · awaiting {formatNumber(s.awaitingQty, 3)} {s.line.unit}</option>)}
                  </Select></Field>
                  <Field label={`Quantity missing (${src.line.unit}, at most ${formatNumber(src.awaitingQty, 3)})`} htmlFor="p28c-qty"><Input id="p28c-qty" inputMode="decimal" value={f.qty ?? ''} onChange={(e) => set('qty', e.target.value)} /></Field>
                  <Field label="Driver’s explanation — recorded by you, shown as “told to admin by the driver”" htmlFor="p28c-driver"><TextArea id="p28c-driver" value={f.driver ?? ''} onChange={(v) => set('driver', v)} /></Field>
                </>
              )}
              {kind === 'approve' && sh && (
                <>
                  <Field label="Shortage" htmlFor="p28c-shortage"><Select id="p28c-shortage" value={sh.id} onChange={(e) => set('shortage', e.target.value)}>
                    {shortages.map((s) => <option key={s.id} value={s.id}>{s.order.orderNumber} · {s.line.productName} · still missing {formatNumber(s.stillMissingQty, 3)} {s.line.unit}</option>)}
                  </Select></Field>
                  <dl className="grid grid-cols-2 gap-1 rounded-md bg-muted/40 p-2 text-xs">
                    <dt className="text-muted-foreground">Declared / approved / withdrawn</dt><dd className="text-right">{formatNumber(sh.declaredQty, 3)} / {formatNumber(sh.approvedQty, 3)} / {formatNumber(sh.withdrawnQty, 3)} {sh.line.unit}</dd>
                    <dt className="text-muted-foreground">Driver (told to admin)</dt><dd className="text-right">“{sh.driverExplanation}”</dd>
                    <dt className="text-muted-foreground">Admin’s reason</dt><dd className="text-right">“{sh.adminReason}”</dd>
                  </dl>
                  <Field label={`Approve now (${sh.line.unit}, at most ${formatNumber(sh.stillMissingQty, 3)})`} htmlFor="p28c-qty"><Input id="p28c-qty" inputMode="decimal" value={f.qty ?? ''} onChange={(e) => set('qty', e.target.value)} /></Field>
                </>
              )}
              {kind === 'damaged' && dm && (
                <>
                  <Field label="Damaged goods" htmlFor="p28c-damaged"><Select id="p28c-damaged" value={dm.refId} onChange={(e) => set('damaged', e.target.value)}>
                    {damaged.map((d) => <option key={d.refId} value={d.refId}>{d.order.orderNumber} · {d.line.productName} · {d.label} · awaiting {formatNumber(d.undecidedQty, 3)} {d.line.unit}</option>)}
                  </Select></Field>
                  <Field label={`Return to saleable stock after inspection (${dm.line.unit})`} htmlFor="p28c-restock"><Input id="p28c-restock" inputMode="decimal" value={f.restock ?? ''} onChange={(e) => set('restock', e.target.value)} /></Field>
                  <Field label={`Dispose (${dm.line.unit})`} htmlFor="p28c-dispose"><Input id="p28c-dispose" inputMode="decimal" value={f.dispose ?? ''} onChange={(e) => set('dispose', e.target.value)} /></Field>
                  <Field label="Inspection note (required for the part returned to stock)" htmlFor="p28c-note"><TextArea id="p28c-note" value={f.note ?? ''} onChange={(v) => set('note', v)} /></Field>
                </>
              )}
              {kind === 'recover' && ls && (
                <>
                  <Field label="Loss" htmlFor="p28c-loss"><Select id="p28c-loss" value={ls.factId} onChange={(e) => set('loss', e.target.value)}>
                    {losses.map((l) => <option key={l.factId} value={l.factId}>{l.order.orderNumber} · {l.line.productName} · lost {formatNumber(l.qty, 3)}, net {formatNumber(l.netQty, 3)} {l.line.unit}{l.historical ? ' (written off before P28c)' : ''}</option>)}
                  </Select></Field>
                  <Field label={`Recovered — saleable (${ls.line.unit})`} htmlFor="p28c-saleable"><Input id="p28c-saleable" inputMode="decimal" value={f.saleable ?? ''} onChange={(e) => set('saleable', e.target.value)} /></Field>
                  <Field label={`Recovered — damaged, held (${ls.line.unit})`} htmlFor="p28c-damagedqty"><Input id="p28c-damagedqty" inputMode="decimal" value={f.damagedQty ?? ''} onChange={(e) => set('damagedQty', e.target.value)} /></Field>
                </>
              )}
              {kind === 'correct' && en && (
                <Field label="Entry" htmlFor="p28c-entry"><Select id="p28c-entry" value={en.id} onChange={(e) => set('entry', e.target.value)}>
                  {entries.map((x) => <option key={x.id} value={x.id}>{x.label}</option>)}
                </Select></Field>
              )}
              {kind === 'signoff' && blockers.length > 0 && (
                <div className="rounded-md border border-warning/40 bg-warning/10 p-2 text-xs"><p className="font-medium">Not ready to sign off:</p><ul className="ml-4 list-disc">{blockers.map((b) => <li key={b}>{b}</li>)}</ul></div>
              )}
              <Field label={kind === 'signoff' ? 'Note (optional)' : kind === 'declare' ? 'Your reason (required, separate from the driver’s explanation)' : 'Reason (required)'} htmlFor="p28c-reason">
                <TextArea id="p28c-reason" value={f.reason ?? ''} onChange={(v) => set('reason', v)} />
              </Field>
              {error && <p className="text-xs text-destructive" role="alert">{error}</p>}
            </div>
          ) : (
            <div className="space-y-3 text-sm">
              {review}
              {needsConfirm && (
                <label className="flex items-start gap-2 text-sm"><input type="checkbox" checked={confirm} onChange={(e) => setConfirm(e.target.checked)} /><span>{confirmText}</span></label>
              )}
            </div>
          )}
        </DialogBody>
        <DialogFooter>
          {step === 'form' ? (
            <>
              <Button variant="outline" onClick={() => onOpenChange(false)}>Cancel</Button>
              <Button disabled={error !== null || (kind === 'signoff' && blockers.length > 0)} onClick={() => setStep('review')}>Review</Button>
            </>
          ) : (
            <>
              <Button variant="outline" disabled={mutation.isPending} onClick={() => setStep('form')}>Back</Button>
              <Button loading={mutation.isPending} disabled={!canSubmit} onClick={() => { submittedRef.current = true; mutation.mutate(); }}>Confirm</Button>
            </>
          )}
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}
