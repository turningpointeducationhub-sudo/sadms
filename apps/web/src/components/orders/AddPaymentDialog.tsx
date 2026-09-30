import * as React from 'react';
import { toast } from 'sonner';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { formatCurrency } from '@sfa/shared';
import { Button, Field, Input, Select } from '@/components/ui';
import {
  Dialog, DialogBody, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle,
} from '@/components/ui/dialog';
import { apiPost, parseApiError } from '@/lib/api';

export type PaymentMethod = 'CASH' | 'UPI' | 'BANK_TRANSFER' | 'CHEQUE';

const METHODS: Array<{ value: PaymentMethod; label: string }> = [
  { value: 'CASH', label: 'Cash' },
  { value: 'UPI', label: 'UPI' },
  { value: 'BANK_TRANSFER', label: 'Bank transfer' },
  { value: 'CHEQUE', label: 'Cheque' },
];

// CREDIT is deliberately absent — it is a payment TERM, not money received
// (see PaymentService::METHODS on the backend). It must never appear here.
const REFERENCE_REQUIRED: PaymentMethod[] = ['BANK_TRANSFER', 'CHEQUE'];

function today(): string {
  return new Date().toLocaleDateString('en-CA'); // YYYY-MM-DD, local calendar day
}

/** Normalized snapshot of the fields an idempotency key stands for — the
 *  same shape the payload actually sends, so "did the intended payment
 *  change" is judged on what would go over the wire, not the raw input
 *  strings (e.g. "10" and "10.0" are the same submission). */
function fingerprintOf(values: {
  amount: string; method: PaymentMethod; paidOn: string; reference: string; notes: string;
}): string {
  return JSON.stringify([
    Number(values.amount) || 0,
    values.method,
    values.paidOn,
    values.reference.trim(),
    values.notes.trim(),
  ]);
}

/**
 * Records one payment against one order. The server is authoritative on
 * every rule here (overpayment, status eligibility, reference requirement)
 * — this dialog only saves a round trip for the obvious cases.
 *
 * Idempotency: a key represents one exact intended submission, not "this
 * dialog is open." It's generated fresh when the dialog opens and again
 * after a successful save, but ALSO regenerated the moment a manual Save
 * click's field values (amount/method/paidOn/reference/notes) differ from
 * the values the current key was last used with — otherwise editing the
 * amount after an earlier click (without closing the dialog) would submit
 * under the same key, and the server would correctly, but unhelpfully,
 * hand back the ORIGINAL payment as an idempotent replay: a real payment
 * bug hiding behind a working idempotency check (confirmed by direct
 * reproduction against PaymentService::create() during the QA pass).
 *
 * An identical retry of the same intended submission — a double-click
 * while the request is in flight, or axios's own 401-refresh-then-replay —
 * must keep the same key; both are handled correctly here because they
 * never re-enter this comparison. A double-click while pending is blocked
 * by the Save button's own `disabled={loading}`, and the axios retry in
 * lib/api.ts replays the exact already-built request object (idempotencyKey
 * already serialized into its body) without ever calling back into this
 * component — so neither path touches idempotencyKeyRef at all.
 *
 * Refs, not state: the key/fingerprint are never rendered, and a ref lets
 * handleSave() decide-and-use the key for this exact submission in one
 * synchronous step, with no risk of mutate() reading a not-yet-committed
 * state value from a setState call earlier in the same handler.
 */
export function AddPaymentDialog({
  open,
  onOpenChange,
  orderId,
  orderTotal,
  received,
  balance,
}: {
  open: boolean;
  onOpenChange: (open: boolean) => void;
  orderId: string;
  orderTotal: number;
  received: number;
  balance: number;
}) {
  const queryClient = useQueryClient();
  const [amount, setAmount] = React.useState('');
  const [method, setMethod] = React.useState<PaymentMethod>('CASH');
  const [paidOn, setPaidOn] = React.useState(today());
  const [reference, setReference] = React.useState('');
  const [notes, setNotes] = React.useState('');
  const idempotencyKeyRef = React.useRef(crypto.randomUUID());
  // Null until the first Save click of this dialog session — nothing to
  // compare a first submission's values against.
  const submittedFingerprintRef = React.useRef<string | null>(null);

  React.useEffect(() => {
    if (open) {
      setAmount('');
      setMethod('CASH');
      setPaidOn(today());
      setReference('');
      setNotes('');
      idempotencyKeyRef.current = crypto.randomUUID();
      submittedFingerprintRef.current = null;
    }
  }, [open]);

  const submit = useMutation({
    mutationFn: () =>
      apiPost(`/orders/${orderId}/payments`, {
        amount: Number(amount),
        method,
        paidOn,
        reference: reference.trim() === '' ? undefined : reference.trim(),
        notes: notes.trim() === '' ? undefined : notes.trim(),
        idempotencyKey: idempotencyKeyRef.current,
      }),
    onSuccess: async () => {
      toast.success('Payment recorded.');
      onOpenChange(false);
      // A fresh key for whatever payment gets entered next — this one has
      // already been spent on a payment that now exists.
      idempotencyKeyRef.current = crypto.randomUUID();
      submittedFingerprintRef.current = null;
      await queryClient.invalidateQueries({ queryKey: ['orders', orderId, 'payments'] });
      await queryClient.invalidateQueries({ queryKey: ['orders', orderId] });
    },
    onError: (error) => toast.error(parseApiError(error).message),
  });

  const parsedAmount = Number(amount);
  const referenceRequired = REFERENCE_REQUIRED.includes(method);
  const referenceMissing = referenceRequired && reference.trim() === '';
  const canSubmit = amount !== '' && parsedAmount > 0 && parsedAmount <= balance && !referenceMissing;

  function handleSave(): void {
    const fingerprint = fingerprintOf({ amount, method, paidOn, reference, notes });

    // A changed value since the last click means a different intended
    // payment, not a retry of the last one — it earns its own key. An
    // unchanged fingerprint (a plain re-click, or the very first click)
    // keeps whatever key is already current.
    if (submittedFingerprintRef.current !== null && submittedFingerprintRef.current !== fingerprint) {
      idempotencyKeyRef.current = crypto.randomUUID();
    }
    submittedFingerprintRef.current = fingerprint;

    submit.mutate();
  }

  return (
    <Dialog open={open} onOpenChange={onOpenChange}>
      <DialogContent size="sm">
        <DialogHeader>
          <DialogTitle>Add payment</DialogTitle>
          <DialogDescription>
            Total {formatCurrency(orderTotal)} · Received {formatCurrency(received)} · Balance{' '}
            <span className="font-medium text-foreground">{formatCurrency(balance)}</span>
          </DialogDescription>
        </DialogHeader>
        <DialogBody className="space-y-3">
          <Field label="Amount" htmlFor="payment-amount" required>
            <Input
              id="payment-amount"
              type="number"
              min={0.01}
              max={balance}
              step="0.01"
              inputMode="decimal"
              value={amount}
              onChange={(event) => setAmount(event.target.value)}
              placeholder={`e.g. ${balance.toFixed(2)}`}
              aria-invalid={amount !== '' && (parsedAmount <= 0 || parsedAmount > balance)}
            />
            {amount !== '' && parsedAmount > balance && (
              <p className="text-xs font-medium text-destructive">Cannot exceed the remaining balance.</p>
            )}
          </Field>

          <Field label="Method" htmlFor="payment-method" required>
            <Select id="payment-method" value={method} onChange={(event) => setMethod(event.target.value as PaymentMethod)}>
              {METHODS.map((m) => (
                <option key={m.value} value={m.value}>{m.label}</option>
              ))}
            </Select>
          </Field>

          <Field label="Payment date" htmlFor="payment-date" required>
            <Input
              id="payment-date"
              type="date"
              max={today()}
              value={paidOn}
              onChange={(event) => setPaidOn(event.target.value)}
            />
          </Field>

          <Field
            label="Reference"
            htmlFor="payment-reference"
            required={referenceRequired}
            hint={
              method === 'CHEQUE' ? 'Cheque number.'
                : method === 'BANK_TRANSFER' ? 'UTR / transaction number.'
                  : 'Optional.'
            }
            error={referenceMissing ? 'A reference is required for this method.' : undefined}
          >
            <Input
              id="payment-reference"
              value={reference}
              onChange={(event) => setReference(event.target.value)}
              placeholder={method === 'CHEQUE' ? 'e.g. 004521' : method === 'BANK_TRANSFER' ? 'e.g. UTR123456789' : 'Optional'}
            />
          </Field>

          <Field label="Remark" htmlFor="payment-notes" hint="Optional.">
            <textarea
              id="payment-notes"
              rows={2}
              maxLength={500}
              value={notes}
              onChange={(event) => setNotes(event.target.value)}
              placeholder="Collected at the shop…"
              className="flex w-full rounded-md border border-input bg-background px-3 py-2 text-sm shadow-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
            />
          </Field>
        </DialogBody>
        <DialogFooter>
          <Button variant="outline" onClick={() => onOpenChange(false)} disabled={submit.isPending}>
            Cancel
          </Button>
          <Button loading={submit.isPending} disabled={!canSubmit} onClick={handleSave}>
            Save payment
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}
