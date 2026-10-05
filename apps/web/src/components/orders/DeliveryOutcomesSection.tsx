import { formatCurrency } from '@sfa/shared';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Truck } from 'lucide-react';
import * as React from 'react';
import { toast } from 'sonner';
import { Badge, Button, Card, CardContent, CardHeader, CardTitle, Field, Input } from '@/components/ui';
import { Dialog, DialogBody, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { apiGet, apiPost, parseApiError } from '@/lib/api';
import { reasonLabel } from '@/lib/deliveryReasons';
import { formatQty, todayIst } from '@/lib/driverDelivery';
import type { DeliveryCollection, DeliveryOutcomeAttempt, DeliveryOutcomesView } from '@/types/driverPortal';

/**
 * P21 — what happened at the door, for the office (SUPER_ADMIN and the shop's own Sales Executive; the server applies
 * the same order scope as the rest of this page). Each driver attempt: Full / Partial / Cancelled, quantities accepted
 * and not accepted, reason, driver and time, payment choice with its collection/clearance status, and the invoice
 * balance after it. The invoice and credit notes are shown as they are — an accepted-goods summary is never presented
 * as a revised invoice. Admins mark a driver-collected cheque cleared (it then becomes a payment) or bounced.
 */

const OUTCOME: Record<DeliveryOutcomeAttempt['outcome'], { label: string; tone: 'success' | 'warning' | 'danger' | 'neutral' }> = {
  FULL: { label: 'Full delivery', tone: 'success' },
  PARTIAL: { label: 'Partial delivery', tone: 'warning' },
  CANCELLED: { label: 'Delivery cancelled (this attempt)', tone: 'danger' },
  DELIVERED_LEGACY: { label: 'Delivered (older app)', tone: 'success' },
  FAILED: { label: 'Failed (older app)', tone: 'danger' },
  SKIPPED: { label: 'Skipped (older app)', tone: 'warning' },
};

const COLLECTION_STATUS: Record<DeliveryCollection['status'], { label: string; tone: 'success' | 'warning' | 'danger' | 'neutral' }> = {
  RECORDED: { label: 'Recorded as received', tone: 'success' },
  NO_COLLECTION: { label: 'Nothing collected', tone: 'neutral' },
  CHEQUE_PENDING: { label: 'Cheque received — not cleared', tone: 'warning' },
  CHEQUE_CLEARED: { label: 'Cheque cleared', tone: 'success' },
  CHEQUE_BOUNCED: { label: 'Cheque bounced', tone: 'danger' },
};

const RETURN_LABEL: Record<string, string> = {
  PENDING_RETURN: 'pending return to godown',
  RETURN_CONFIRMED: 'returned to godown',
  WRITTEN_OFF: 'written off',
};

function money(v: number): string {
  return formatCurrency(v);
}

/** "02 Oct 2026, 03:14 pm" in India time, like the rest of the order screen. */
function formatDateTime(value: string): string {
  const d = new Date(value.includes('T') ? value : `${value.replace(' ', 'T')}Z`);

  return d.toLocaleString('en-IN', { day: '2-digit', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit', timeZone: 'Asia/Kolkata' });
}

export function DeliveryOutcomesSection({ orderId, canManageCheques }: { orderId: string; canManageCheques: boolean }) {
  const query = useQuery({
    queryKey: ['orders', orderId, 'delivery-outcomes'],
    queryFn: () => apiGet<DeliveryOutcomesView>(`/orders/${orderId}/delivery-outcomes`),
  });
  const [chequeAction, setChequeAction] = React.useState<{ mode: 'clear' | 'bounce'; collection: DeliveryCollection } | null>(null);

  const data = query.data;
  // Nothing to show (no driver attempt yet), the endpoint missing on an older backend (error), or an unexpected payload:
  // render nothing rather than break the order screen.
  if (!data || !Array.isArray(data.attempts) || data.attempts.length === 0 || !Array.isArray(data.itemSummary)) return null;

  return (
    <Card data-testid="delivery-outcomes">
      <CardHeader>
        <CardTitle className="flex items-center gap-2"><Truck className="size-4" /> Driver deliveries</CardTitle>
      </CardHeader>
      <CardContent className="space-y-4 text-sm">
        <div className="flex flex-wrap gap-x-4 gap-y-1 text-muted-foreground">
          {data.invoiceNumber && <span>Invoice <span className="font-medium text-foreground">{data.invoiceNumber}</span> · {money(data.billedAmount)}</span>}
          <span>Invoice balance <span className="font-medium text-foreground">{money(data.invoiceOutstanding)}</span></span>
          {data.pendingCheques > 0 && <span>Cheques not cleared <span className="font-medium text-foreground">{money(data.pendingCheques)}</span></span>}
        </div>
        {data.creditNotes.length > 0 && (
          <p className="text-muted-foreground">Credit notes: {data.creditNotes.map((c) => `${c.number} (${money(c.totalAmount)}${c.status !== 'ISSUED' ? `, ${c.status.toLowerCase()}` : ''})`).join(', ')}</p>
        )}

        <div className="overflow-x-auto">
          <table className="w-full min-w-[520px] text-xs">
            <thead className="text-left text-muted-foreground">
              <tr>
                <th className="py-1 pr-2 font-medium">Product</th>
                <th className="py-1 pr-2 text-right font-medium">Ordered</th>
                <th className="py-1 pr-2 text-right font-medium">Delivered</th>
                <th className="py-1 pr-2 text-right font-medium">Pending return</th>
                <th className="py-1 pr-2 text-right font-medium">Returned</th>
                <th className="py-1 pr-2 text-right font-medium">Closed</th>
                <th className="py-1 text-right font-medium">Still open</th>
              </tr>
            </thead>
            <tbody>
              {data.itemSummary.map((i) => (
                <tr key={i.orderItemId} className="border-t border-border">
                  <td className="py-1 pr-2">{i.productName}</td>
                  <td className="py-1 pr-2 text-right tabular">{formatQty(i.orderedQty)} {i.unit}</td>
                  <td className="py-1 pr-2 text-right tabular">{formatQty(i.deliveredQty)}</td>
                  <td className="py-1 pr-2 text-right tabular">{formatQty(i.pendingReturnQty)}</td>
                  <td className="py-1 pr-2 text-right tabular">{formatQty(i.returnedQty)}</td>
                  <td className="py-1 pr-2 text-right tabular">{formatQty(i.closedQty)}</td>
                  <td className="py-1 text-right tabular">{formatQty(i.openQty)}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>

        <ol className="space-y-3">
          {data.attempts.map((a) => (
            <li key={a.eventId} className="rounded-lg border border-border p-3" data-testid="delivery-attempt">
              <div className="flex flex-wrap items-center gap-2">
                <Badge tone={OUTCOME[a.outcome].tone}>{OUTCOME[a.outcome].label}</Badge>
                <span className="text-muted-foreground">{formatDateTime(a.recordedAt)} · {a.driverName ?? 'Driver'} · {a.planNumber}</span>
              </div>
              {(a.reason || a.notes) && (
                <p className="mt-1">Reason: <span className="font-medium">{a.reason ? reasonLabel(a.reason) : '—'}</span>{a.notes ? ` — ${a.notes}` : ''}</p>
              )}
              {a.recipientName && <p className="text-muted-foreground">Received by {a.recipientName}</p>}
              {a.items.length > 0 && (
                <ul className="mt-2 space-y-0.5 text-xs">
                  {a.items.map((i) => (
                    <li key={i.orderItemId}>
                      {i.productName}: accepted <strong>{formatQty(i.acceptedQty)} {i.unit}</strong>
                      {i.notAcceptedQty > 0 && <> · not accepted <strong>{formatQty(i.notAcceptedQty)} {i.unit}</strong> ({RETURN_LABEL[i.returnStatus] ?? i.returnStatus})</>}
                      {' '}· ordered {formatQty(i.orderedQty)} {i.unit}
                    </li>
                  ))}
                </ul>
              )}
              {a.collection && (
                <CollectionLine collection={a.collection} canManage={canManageCheques} onAction={(mode) => setChequeAction({ mode, collection: a.collection! })} />
              )}
            </li>
          ))}
        </ol>
      </CardContent>
      {chequeAction && <ChequeDialog orderId={orderId} action={chequeAction} onClose={() => setChequeAction(null)} />}
    </Card>
  );
}

function CollectionLine({ collection: c, canManage, onAction }: { collection: DeliveryCollection; canManage: boolean; onAction: (mode: 'clear' | 'bounce') => void }) {
  // The linked payment decides what is shown: once an Admin reverses it, the card says so (the stored collection status
  // stays as the original history; balances come from payments, unchanged).
  const status = c.paymentReversedAt ? { label: 'Reversed', tone: 'danger' as const } : COLLECTION_STATUS[c.status];

  return (
    <div className="mt-2 rounded-md bg-muted/40 p-2 text-xs">
      <div className="flex flex-wrap items-center gap-2">
        <span className="font-medium">{c.method === 'BALANCE' ? 'Balance — nothing collected' : `${c.method} ${money(c.amount)}`}</span>
        <Badge tone={status.tone}>{status.label}</Badge>
        {c.method === 'UPI' && <span className="text-muted-foreground">driver-entered{c.reference ? ` ref ${c.reference}` : ''}, not bank-verified</span>}
        {(c.method === 'CHEQUE') && <span className="text-muted-foreground">No. {c.reference} · {c.chequeBank} · dated {c.chequeDate}</span>}
      </div>
      {c.responsiblePersonName && <p className="mt-1">Payment responsible person: <span className="font-medium">{c.responsiblePersonName}</span></p>}
      <p className="mt-1 text-muted-foreground">
        Accepted value {money(c.acceptedValue)}{c.unacceptedValue > 0 ? ` · not accepted ${money(c.unacceptedValue)}` : ''} · due at the door {money(c.collectibleAmount)} ·
        invoice balance after {money(c.invoiceOutstandingAfter)}
      </p>
      {c.paymentReversedAt && (
        <p className="mt-1 text-destructive">
          Payment reversed {formatDateTime(c.paymentReversedAt)}{c.paymentReversalReason ? ` — ${c.paymentReversalReason}` : ''}. Originally recorded as{' '}
          {COLLECTION_STATUS[c.status].label.toLowerCase()}; kept for history.
        </p>
      )}
      {c.resolvedAt && <p className="text-muted-foreground">{c.status === 'CHEQUE_CLEARED' ? 'Cleared' : 'Marked bounced'} {formatDateTime(c.resolvedAt)}{c.resolvedByName ? ` by ${c.resolvedByName}` : ''}{c.resolutionNote ? ` — ${c.resolutionNote}` : ''}</p>}
      {canManage && c.status === 'CHEQUE_PENDING' && (
        <div className="mt-2 flex flex-wrap gap-2">
          <Button size="sm" onClick={() => onAction('clear')}>Mark cleared</Button>
          <Button size="sm" variant="outline" onClick={() => onAction('bounce')}>Mark bounced</Button>
        </div>
      )}
    </div>
  );
}

function ChequeDialog({ orderId, action, onClose }: { orderId: string; action: { mode: 'clear' | 'bounce'; collection: DeliveryCollection }; onClose: () => void }) {
  const queryClient = useQueryClient();
  const [date, setDate] = React.useState(todayIst());
  const [text, setText] = React.useState('');
  const c = action.collection;

  const mutation = useMutation({
    mutationFn: () => apiPost(`/orders/${orderId}/delivery-collections/${c.id}/${action.mode}`,
      action.mode === 'clear' ? { clearedOn: date, note: text.trim() || null } : { reason: text.trim() }),
    onSuccess: async () => {
      toast.success(action.mode === 'clear' ? 'Cheque marked cleared and recorded as a payment.' : 'Cheque marked bounced. The balance stays due.');
      onClose();
      await queryClient.invalidateQueries({ queryKey: ['orders', orderId] });
    },
  });
  const error = mutation.error ? parseApiError(mutation.error).message : null;

  return (
    <Dialog open onOpenChange={(open) => { if (!open && !mutation.isPending) onClose(); }}>
      <DialogContent size="sm">
        <DialogHeader>
          <DialogTitle>{action.mode === 'clear' ? 'Mark cheque cleared' : 'Mark cheque bounced'}</DialogTitle>
          <DialogDescription>Cheque No. {c.reference} · {c.chequeBank} · {money(c.amount)}</DialogDescription>
        </DialogHeader>
        <DialogBody className="space-y-3">
          {action.mode === 'clear' ? (
            <>
              <p className="text-sm text-muted-foreground">This records a cheque payment of {money(c.amount)} on the order (the usual balance check applies).</p>
              <Field label="Cleared on *" htmlFor="cheque-cleared-on"><Input id="cheque-cleared-on" type="date" value={date} onChange={(e) => setDate(e.target.value)} /></Field>
              <Field label="Note (optional)" htmlFor="cheque-note"><Input id="cheque-note" value={text} onChange={(e) => setText(e.target.value)} /></Field>
            </>
          ) : (
            <>
              <p className="text-sm text-muted-foreground">Nothing was counted as paid for this cheque, so nothing is reversed. The amount stays due.</p>
              <Field label="Reason *" htmlFor="cheque-reason"><Input id="cheque-reason" value={text} onChange={(e) => setText(e.target.value)} /></Field>
            </>
          )}
          {error && <p className="text-sm text-destructive">{error}</p>}
        </DialogBody>
        <DialogFooter>
          <Button variant="outline" onClick={onClose} disabled={mutation.isPending}>Back</Button>
          <Button
            variant={action.mode === 'bounce' ? 'destructive' : 'default'}
            loading={mutation.isPending}
            disabled={mutation.isPending || (action.mode === 'bounce' ? text.trim().length < 3 : !/^\d{4}-\d{2}-\d{2}$/.test(date))}
            onClick={() => mutation.mutate()}
          >
            {action.mode === 'clear' ? 'Confirm cleared' : 'Confirm bounced'}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}
