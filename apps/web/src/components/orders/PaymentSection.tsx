import * as React from 'react';
import { toast } from 'sonner';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { formatCurrency } from '@sfa/shared';
import { IndianRupee, Undo2 } from 'lucide-react';
import {
  Badge, Button, Card, CardContent, CardHeader, CardTitle, Field, Input, LoadingBlock,
} from '@/components/ui';
import {
  Dialog, DialogBody, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle,
} from '@/components/ui/dialog';
import { AddPaymentDialog } from '@/components/orders/AddPaymentDialog';
import { apiGet, apiPost, parseApiError } from '@/lib/api';
import { translate, translateOr } from '@/i18n';
import { useAuth } from '@/store/auth';
import { type PaymentStatus, paymentStatusLabel, paymentStatusTone } from '@/lib/paymentStatus';

/** Order statuses payment entry is allowed for — mirrors OrderStatus::FULFILLED
 *  on the backend, which is the actual, server-enforced rule; this list only
 *  decides whether the Add payment button is worth showing at all. */
const PAYMENT_ALLOWED_STATUSES = ['APPROVED', 'PACKED', 'DISPATCHED', 'OUT_FOR_DELIVERY', 'DELIVERED'];


interface PaymentRow {
  id: string;
  amount: number;
  method: 'CASH' | 'UPI' | 'CHEQUE' | 'BANK_TRANSFER';
  reference: string | null;
  paidOn: string;
  notes: string | null;
  receivedBy: { id: string; name: string } | null;
  reversedAt: string | null;
  reversalReason: string | null;
}

interface OrderPayments {
  orderTotal: number;
  received: number;
  balance: number;
  paymentStatus: PaymentStatus;
  /** Refund-register backend only: net of issued credit notes and completed refunds (the same figure the credit-note card shows). Absent from an older backend. */
  outstanding?: number;
  refundDue?: number;
  /** The figure the balance starts from: the issued invoice total once invoiced, the order total before. */
  billingTotal?: number;
  invoiced?: boolean;
  payments: PaymentRow[];
}

const METHOD_LABELS: Record<PaymentRow['method'], string> = {
  CASH: 'Cash', UPI: 'UPI', CHEQUE: 'Cheque', BANK_TRANSFER: 'Bank transfer',
};

function formatDate(value: string): string {
  return new Date(value).toLocaleDateString('en-IN', { day: '2-digit', month: 'short', year: 'numeric' });
}

export function PaymentSection({ orderId, orderStatus }: { orderId: string; orderStatus: string }) {
  const queryClient = useQueryClient();
  const canAdd = useAuth((state) => state.hasRole('SUPER_ADMIN', 'SALES_EXECUTIVE'));
  const canReverse = useAuth((state) => state.hasRole('SUPER_ADMIN'));

  const [addOpen, setAddOpen] = React.useState(false);
  const [reversing, setReversing] = React.useState<PaymentRow | null>(null);
  const [reason, setReason] = React.useState('');

  const query = useQuery({
    queryKey: ['orders', orderId, 'payments'],
    queryFn: () => apiGet<OrderPayments>(`/orders/${orderId}/payments`),
  });

  const reverse = useMutation({
    mutationFn: (paymentId: string) => apiPost(`/payments/${paymentId}/reverse`, { reason: reason.trim() }),
    onSuccess: async () => {
      toast.success('Payment reversed.');
      setReversing(null);
      setReason('');
      await queryClient.invalidateQueries({ queryKey: ['orders', orderId, 'payments'] });
      await queryClient.invalidateQueries({ queryKey: ['orders', orderId] });
    },
    onError: (error) => toast.error(parseApiError(error).message),
  });

  if (query.isLoading) {
    return (
      <Card>
        <CardHeader><CardTitle>{translate('pay.summary')}</CardTitle></CardHeader>
        <CardContent><LoadingBlock label={translate('pay.loading')} /></CardContent>
      </Card>
    );
  }

  if (query.isError || !query.data) {
    return null; // The rest of the order page is still useful without this card.
  }

  const data = query.data;
  // Never more than the server's own gross headroom (`balance`), and never more than what is genuinely
  // still owed once credit notes/refunds are counted — paying past that only creates a refund due.
  // The server's own collectible amount (the limit PaymentService::create() enforces) — the button, the dialog cap
  // and the server therefore always agree. An older backend without `outstanding` keeps its `balance`.
  const balance = data.outstanding ?? data.balance;
  const showInvoiceAmount = data.invoiced === true && data.billingTotal !== undefined && data.billingTotal !== data.orderTotal;
  const refundDue = data.refundDue ?? 0;
  const canShowAdd = canAdd && PAYMENT_ALLOWED_STATUSES.includes(orderStatus) && balance > 0;

  return (
    <>
      <Card>
        <CardHeader className="flex-row items-center justify-between gap-2 space-y-0">
          <CardTitle>{translate('pay.summary')}</CardTitle>
          {canShowAdd && (
            <Button size="sm" onClick={() => setAddOpen(true)} className="w-full sm:w-auto">
              <IndianRupee className="size-3.5" /> Add payment
            </Button>
          )}
        </CardHeader>
        <CardContent className="space-y-1.5 text-sm">
          <div className="flex justify-between">
            <span className="text-muted-foreground">{translate('pay.finalAmount')}</span>
            <span className="tabular">{formatCurrency(data.orderTotal)}</span>
          </div>
          {showInvoiceAmount && (
            <div className="flex justify-between">
              <span className="text-muted-foreground">{translate('pay.invoiceAmount')}</span>
              <span className="tabular">{formatCurrency(data.billingTotal as number)}</span>
            </div>
          )}
          <div className="flex justify-between">
            <span className="text-muted-foreground">{translate('pay.received')}</span>
            <span className="tabular">{formatCurrency(data.received)}</span>
          </div>
          <div className="flex justify-between border-t border-border pt-1.5 text-base font-semibold">
            <span>{translate('pay.balance')}</span>
            <span className="tabular">{formatCurrency(balance)}</span>
          </div>
          {refundDue > 0 && (
            <div className="flex justify-between font-medium text-destructive">
              <span>{translate('pay.refundDue')}</span>
              <span className="tabular">{formatCurrency(refundDue)}</span>
            </div>
          )}
          <div className="mt-2 flex items-center justify-between">
            <span className="text-muted-foreground">{translate('rl.status')}</span>
            <Badge tone={paymentStatusTone(data.paymentStatus)}>{translateOr(`paystatus.${data.paymentStatus}`, paymentStatusLabel(data.paymentStatus))}</Badge>
          </div>
        </CardContent>

        {data.payments.length > 0 && (
          <CardContent className="border-t border-border p-0">
            {/* Desktop: table. Mobile: stacked cards — same toggle SalesExecutivesPage uses. */}
            <div className="hidden overflow-x-auto md:block">
              <table className="w-full text-sm">
                <thead className="bg-muted/60">
                  <tr className="eyebrow border-b border-border text-muted-foreground">
                    <th className="px-3 py-2 text-left">Date</th>
                    <th className="px-3 py-2 text-left">Method</th>
                    <th className="px-3 py-2 text-right">Amount</th>
                    <th className="px-3 py-2 text-left">Reference</th>
                    <th className="px-3 py-2 text-left">Collected by</th>
                    <th className="px-3 py-2 text-left">Remark</th>
                    <th className="px-3 py-2 text-left">Status</th>
                    {canReverse && <th className="px-3 py-2" />}
                  </tr>
                </thead>
                <tbody>
                  {data.payments.map((row) => (
                    <tr key={row.id} className="border-b border-border/60 last:border-0">
                      <td className="px-3 py-2">{formatDate(row.paidOn)}</td>
                      <td className="px-3 py-2">{METHOD_LABELS[row.method]}</td>
                      <td className="px-3 py-2 text-right tabular">{formatCurrency(row.amount)}</td>
                      <td className="px-3 py-2 font-mono text-xs">{row.reference ?? '—'}</td>
                      <td className="px-3 py-2">{row.receivedBy?.name ?? '—'}</td>
                      <td className="px-3 py-2 text-muted-foreground">{row.notes ?? '—'}</td>
                      <td className="px-3 py-2">
                        {row.reversedAt ? <Badge tone="danger">Reversed</Badge> : <Badge tone="success">Active</Badge>}
                      </td>
                      {canReverse && (
                        <td className="px-3 py-2">
                          {!row.reversedAt && (
                            <Button variant="outline" size="sm" onClick={() => { setReversing(row); setReason(''); }}>
                              <Undo2 className="size-3.5" /> Reverse
                            </Button>
                          )}
                        </td>
                      )}
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>

            <div className="divide-y divide-border md:hidden">
              {data.payments.map((row) => (
                <div key={row.id} className="p-4">
                  <div className="flex items-start justify-between gap-2">
                    <div>
                      <p className="font-medium tabular">{formatCurrency(row.amount)}</p>
                      <p className="text-xs text-muted-foreground">
                        {METHOD_LABELS[row.method]} · {formatDate(row.paidOn)}
                      </p>
                    </div>
                    {row.reversedAt ? <Badge tone="danger">Reversed</Badge> : <Badge tone="success">Active</Badge>}
                  </div>
                  {row.reference && <p className="mt-1.5 font-mono text-xs">{row.reference}</p>}
                  {row.notes && <p className="mt-1 text-xs text-muted-foreground">{row.notes}</p>}
                  <p className="mt-1.5 text-xs text-muted-foreground">
                    Collected by {row.receivedBy?.name ?? 'Unknown'}
                  </p>
                  {row.reversedAt && row.reversalReason && (
                    <p className="mt-1 text-xs text-destructive">Reason: {row.reversalReason}</p>
                  )}
                  {canReverse && !row.reversedAt && (
                    <Button
                      variant="outline" size="sm" className="mt-2 w-full"
                      onClick={() => { setReversing(row); setReason(''); }}
                    >
                      <Undo2 className="size-3.5" /> Reverse
                    </Button>
                  )}
                </div>
              ))}
            </div>
          </CardContent>
        )}
      </Card>

      <AddPaymentDialog
        open={addOpen}
        onOpenChange={setAddOpen}
        orderId={orderId}
        orderTotal={data.orderTotal}
        received={data.received}
        balance={balance}
      />

      <Dialog open={reversing !== null} onOpenChange={(open) => { if (!open) setReversing(null); }}>
        <DialogContent size="sm">
          <DialogHeader>
            <DialogTitle>Reverse this payment?</DialogTitle>
            <DialogDescription>
              {reversing && `${formatCurrency(reversing.amount)} · ${METHOD_LABELS[reversing.method]} · ${formatDate(reversing.paidOn)}. `}
              The original entry stays on record — this marks it reversed and adjusts the balance. There is no delete.
            </DialogDescription>
          </DialogHeader>
          <DialogBody>
            <Field label="Reason" htmlFor="reversal-reason" required hint="Recorded on the payment.">
              <Input
                id="reversal-reason"
                value={reason}
                onChange={(event) => setReason(event.target.value)}
                placeholder="Cheque bounced, entered in error…"
              />
            </Field>
          </DialogBody>
          <DialogFooter>
            <Button variant="outline" onClick={() => setReversing(null)}>Keep payment</Button>
            <Button
              variant="destructive"
              loading={reverse.isPending}
              disabled={reason.trim() === ''}
              onClick={() => reversing && reverse.mutate(reversing.id)}
            >
              Reverse payment
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </>
  );
}
