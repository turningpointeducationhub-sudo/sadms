import * as React from 'react';
import { toast } from 'sonner';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { formatCurrency } from '@sfa/shared';
import { Button, Field, Input, Select } from '@/components/ui';
import {
  Dialog, DialogBody, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle,
} from '@/components/ui/dialog';
import { apiPost, parseApiError } from '@/lib/api';
import type { RecordRefundResponse, RefundMethod } from '@/types/refund';
import type { CreditNoteHistoryEntry } from '@/types/creditNote';

const METHODS: Array<{ value: RefundMethod; label: string }> = [
  { value: 'CASH', label: 'Cash' },
  { value: 'BANK_TRANSFER', label: 'Bank transfer' },
];

/** Same normalization as RefundService::normalizeReference(): trimmed, whitespace collapsed, upper-cased. */
export function normalizeRefundReference(value: string): string {
  return value.trim().replace(/\s+/g, ' ').toUpperCase();
}

/** The payout's own identifier — required for BOTH methods (2026-09-26); SADMS never makes one up. */
export const REFERENCE_LABEL: Record<RefundMethod, string> = { CASH: 'Cash-voucher number', BANK_TRANSFER: 'Bank transaction reference' };
export const REFERENCE_HINT: Record<RefundMethod, string> = {
  CASH: 'The number on the voucher for this cash payout. Each separate payout has its own.',
  BANK_TRANSFER: 'UTR / transaction number of this transfer. Each separate payout has its own.',
};

function today(): string {
  return new Date().toLocaleDateString('en-CA'); // YYYY-MM-DD, local calendar day
}

/** Same normalized-fingerprint idempotency-key lifecycle AddPaymentDialog/IssueCreditNoteDialog already established — see AddPaymentDialog.tsx's own doc comment for the full reasoning, repeated verbatim here for a refund. */
function fingerprintOf(values: {
  amount: string; method: RefundMethod; payoutDate: string; reference: string; notes: string; creditNoteId: string;
}): string {
  return JSON.stringify([
    Number(values.amount) || 0,
    values.method,
    values.payoutDate,
    normalizeRefundReference(values.reference),
    values.notes.trim(),
    values.creditNoteId,
  ]);
}

/**
 * Order Detail — Record completed refund (2026-09-25 refund register).
 *
 * This dialog records that a payout ALREADY HAPPENED, outside SADMS, by
 * cash or bank transfer. It does not send money anywhere and cannot —
 * there is no payment-gateway integration here or anywhere in this
 * codebase. The label and description below say this explicitly so a
 * SUPER_ADMIN cannot mistake Save for "send the refund".
 *
 * The server remains authoritative on the refund-due ceiling (recalculated
 * fresh, under an order lock, at write time) — the `refundDue` prop is
 * only this dialog's own client-side cap for immediate feedback and never
 * trusted as the final word.
 */
export function RecordRefundDialog({
  open,
  onOpenChange,
  orderId,
  refundDue,
  issuedCreditNotes,
  onRecorded,
}: {
  open: boolean;
  onOpenChange: (open: boolean) => void;
  orderId: string;
  refundDue: number;
  issuedCreditNotes: CreditNoteHistoryEntry[];
  onRecorded: () => void | Promise<void>;
}) {
  const queryClient = useQueryClient();
  const [amount, setAmount] = React.useState('');
  const [method, setMethod] = React.useState<RefundMethod>('CASH');
  const [payoutDate, setPayoutDate] = React.useState(today());
  const [reference, setReference] = React.useState('');
  const [notes, setNotes] = React.useState('');
  const [creditNoteId, setCreditNoteId] = React.useState('');
  const idempotencyKeyRef = React.useRef(crypto.randomUUID());
  const submittedFingerprintRef = React.useRef<string | null>(null);

  // Only ask which credit note this answers when it is genuinely
  // ambiguous (more than one ISSUED note on this order) — the backend
  // auto-resolves the single-note case, so asking then would be a
  // pointless extra click for the overwhelmingly common case.
  const needsCreditNoteChoice = issuedCreditNotes.length > 1;

  React.useEffect(() => {
    if (open) {
      setAmount('');
      setMethod('CASH');
      setPayoutDate(today());
      setReference('');
      setNotes('');
      setCreditNoteId('');
      idempotencyKeyRef.current = crypto.randomUUID();
      submittedFingerprintRef.current = null;
    }
  }, [open]);

  const submit = useMutation({
    mutationFn: () =>
      apiPost<RecordRefundResponse>(`/orders/${orderId}/refunds`, {
        amount: Number(amount),
        payoutDate,
        method,
        reference: reference.trim(),
        notes: notes.trim() === '' ? undefined : notes.trim(),
        creditNoteId: creditNoteId === '' ? undefined : creditNoteId,
        idempotencyKey: idempotencyKeyRef.current,
      }),
    onSuccess: async () => {
      toast.success('Refund recorded.');
      onOpenChange(false);
      idempotencyKeyRef.current = crypto.randomUUID();
      submittedFingerprintRef.current = null;
      await onRecorded();
      await queryClient.invalidateQueries({ queryKey: ['orders', orderId, 'payments'] });
    },
    onError: (error) => toast.error(parseApiError(error).message),
  });

  const parsedAmount = Number(amount);
  const referenceMissing = reference.trim() === '';
  const creditNoteMissing = needsCreditNoteChoice && creditNoteId === '';
  const canSubmit = amount !== '' && parsedAmount > 0 && parsedAmount <= refundDue && !referenceMissing && !creditNoteMissing;

  function handleSave(): void {
    const fingerprint = fingerprintOf({ amount, method, payoutDate, reference, notes, creditNoteId });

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
          <DialogTitle>Record completed refund</DialogTitle>
          <DialogDescription>
            Refund due <span className="font-medium text-foreground">{formatCurrency(refundDue)}</span>.
            Saving records a payout <span className="font-medium text-foreground">already made</span> by cash
            or bank transfer — it does not send money anywhere. Make the actual payout first, then record it here.
          </DialogDescription>
        </DialogHeader>
        <DialogBody className="space-y-3">
          <Field label="Amount" htmlFor="refund-amount" required>
            <Input
              id="refund-amount"
              type="number"
              min={0.01}
              max={refundDue}
              step="0.01"
              inputMode="decimal"
              value={amount}
              onChange={(event) => setAmount(event.target.value)}
              placeholder={`e.g. ${refundDue.toFixed(2)}`}
              aria-invalid={amount !== '' && (parsedAmount <= 0 || parsedAmount > refundDue)}
            />
            {amount !== '' && parsedAmount > refundDue && (
              <p className="text-xs font-medium text-destructive">Cannot exceed the refund due.</p>
            )}
          </Field>

          <Field label="Method" htmlFor="refund-method" required>
            <Select id="refund-method" value={method} onChange={(event) => setMethod(event.target.value as RefundMethod)}>
              {METHODS.map((m) => (
                <option key={m.value} value={m.value}>{m.label}</option>
              ))}
            </Select>
          </Field>

          <Field label="Payout date" htmlFor="refund-date" required hint="The date the money actually left, not today's date.">
            <Input
              id="refund-date"
              type="date"
              max={today()}
              value={payoutDate}
              onChange={(event) => setPayoutDate(event.target.value)}
            />
          </Field>

          <Field
            label={REFERENCE_LABEL[method]}
            htmlFor="refund-reference"
            required
            hint={REFERENCE_HINT[method]}
            error={reference !== '' && referenceMissing ? 'Enter the reference of the actual payout.' : undefined}
          >
            <Input
              id="refund-reference"
              value={reference}
              maxLength={120}
              onChange={(event) => setReference(event.target.value)}
              placeholder={method === 'BANK_TRANSFER' ? 'e.g. UTR123456789' : 'e.g. CV-0042'}
            />
          </Field>

          {needsCreditNoteChoice && (
            <Field
              label="Which credit note is this refund answering?"
              htmlFor="refund-credit-note"
              required
              hint="This order has more than one issued credit note — pick the one this payout relates to."
              error={creditNoteMissing ? 'Select a credit note.' : undefined}
            >
              <Select id="refund-credit-note" value={creditNoteId} onChange={(event) => setCreditNoteId(event.target.value)}>
                <option value="">Select…</option>
                {issuedCreditNotes.map((cn) => (
                  <option key={cn.id} value={cn.id}>{cn.creditNoteNumber} — {formatCurrency(cn.totalAmount)}</option>
                ))}
              </Select>
            </Field>
          )}

          <Field label="Notes" htmlFor="refund-notes" hint="Optional.">
            <textarea
              id="refund-notes"
              rows={2}
              maxLength={500}
              value={notes}
              onChange={(event) => setNotes(event.target.value)}
              placeholder="Paid in person at the shop…"
              className="flex w-full rounded-md border border-input bg-background px-3 py-2 text-sm shadow-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
            />
          </Field>
        </DialogBody>
        <DialogFooter>
          <Button variant="outline" onClick={() => onOpenChange(false)} disabled={submit.isPending}>
            Cancel
          </Button>
          <Button loading={submit.isPending} disabled={!canSubmit} onClick={handleSave}>
            Save refund record
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}
