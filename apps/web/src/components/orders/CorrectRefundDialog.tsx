import * as React from 'react';
import { toast } from 'sonner';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { formatCurrency } from '@sfa/shared';
import { Button, Field, Input, Select } from '@/components/ui';
import {
  Dialog, DialogBody, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle,
} from '@/components/ui/dialog';
import { apiPost, parseApiError } from '@/lib/api';
import type { CorrectRefundResponse, RefundEntry, RefundMethod } from '@/types/refund';
import { REFERENCE_HINT, REFERENCE_LABEL } from './RecordRefundDialog';

const METHODS: Array<{ value: RefundMethod; label: string }> = [
  { value: 'CASH', label: 'Cash' },
  { value: 'BANK_TRANSFER', label: 'Bank transfer' },
];


function today(): string {
  return new Date().toLocaleDateString('en-CA');
}

/**
 * Order Detail — Correct refund (2026-09-25 refund register).
 *
 * The NARROW, AUDITED correction mechanism — a recording mistake, never a
 * claim that money moved again. The original row is never edited or
 * deleted: "Void only" marks it corrected and writes nothing else; "Record
 * the correct payout instead" ALSO writes one new row with the right
 * figures, linked back to the one it replaces. Both paths are equally
 * visible afterward in Refund history — nothing here is hidden.
 */
export function CorrectRefundDialog({
  open,
  onOpenChange,
  orderId,
  refund,
  refundDue,
  onCorrected,
}: {
  open: boolean;
  onOpenChange: (open: boolean) => void;
  orderId: string;
  refund: RefundEntry | null;
  refundDue: number;
  onCorrected: () => void | Promise<void>;
}) {
  const queryClient = useQueryClient();
  const [correctionReason, setCorrectionReason] = React.useState('');
  const [withReplacement, setWithReplacement] = React.useState(false);
  const [amount, setAmount] = React.useState('');
  const [method, setMethod] = React.useState<RefundMethod>('CASH');
  const [payoutDate, setPayoutDate] = React.useState(today());
  const [reference, setReference] = React.useState('');
  const [notes, setNotes] = React.useState('');
  const idempotencyKeyRef = React.useRef(crypto.randomUUID());

  React.useEffect(() => {
    if (open) {
      setCorrectionReason('');
      setWithReplacement(false);
      setAmount('');
      // A correction fixes how the SAME payout was recorded, so the
      // replacement starts from that payout's own method, date and
      // reference — never a new, invented reference.
      setMethod(refund?.method ?? 'CASH');
      setPayoutDate(refund?.payoutDate?.slice(0, 10) ?? today());
      setReference(refund?.reference ?? '');
      setNotes('');
      idempotencyKeyRef.current = crypto.randomUUID();
    }
  }, [open, refund]);

  // The amount this correction is allowed to record as a replacement: the
  // refund due AS IF the mistaken row did not count (it will not, the
  // instant this correction is saved) — i.e. current due + the row being
  // corrected, since that row's own amount is about to stop counting.
  const replacementCap = refundDue + (refund?.amount ?? 0);

  const submit = useMutation({
    mutationFn: () => {
      if (refund === null) {
        throw new Error('No refund selected.');
      }

      return apiPost<CorrectRefundResponse>(`/orders/${orderId}/refunds/${refund.id}/correct`, {
        correctionReason: correctionReason.trim(),
        replacement: withReplacement ? {
          amount: Number(amount),
          payoutDate,
          method,
          reference: reference.trim(),
          notes: notes.trim() === '' ? undefined : notes.trim(),
          creditNoteId: refund.creditNoteId ?? undefined,
          idempotencyKey: idempotencyKeyRef.current,
        } : undefined,
      });
    },
    onSuccess: async () => {
      toast.success(withReplacement ? 'Refund corrected and replaced.' : 'Refund voided.');
      onOpenChange(false);
      idempotencyKeyRef.current = crypto.randomUUID();
      await onCorrected();
      await queryClient.invalidateQueries({ queryKey: ['orders', orderId, 'payments'] });
    },
    onError: (error) => toast.error(parseApiError(error).message),
  });

  const parsedAmount = Number(amount);
  const referenceMissing = reference.trim() === '';
  const reasonMissing = correctionReason.trim() === '';
  const replacementInvalid = withReplacement && (amount === '' || parsedAmount <= 0 || parsedAmount > replacementCap || referenceMissing);
  const canSubmit = refund !== null && !reasonMissing && !replacementInvalid;

  if (refund === null) return null;

  return (
    <Dialog open={open} onOpenChange={onOpenChange}>
      <DialogContent size="sm">
        <DialogHeader>
          <DialogTitle>Correct refund</DialogTitle>
          <DialogDescription>
            Correcting the {formatCurrency(refund.amount)} refund recorded {refund.payoutDate}. The original
            entry is kept, marked corrected — never edited or deleted.
          </DialogDescription>
        </DialogHeader>
        <DialogBody className="space-y-3">
          <Field label="Reason for correction" htmlFor="correct-reason" required error={reasonMissing && correctionReason !== '' ? 'Required.' : undefined}>
            <textarea
              id="correct-reason"
              rows={2}
              maxLength={500}
              value={correctionReason}
              onChange={(event) => setCorrectionReason(event.target.value)}
              placeholder="e.g. Typed the wrong amount"
              className="flex w-full rounded-md border border-input bg-background px-3 py-2 text-sm shadow-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
            />
          </Field>

          <label className="flex items-start gap-2 text-sm">
            <input
              type="checkbox"
              className="mt-0.5 size-4 accent-primary"
              checked={withReplacement}
              onChange={(event) => setWithReplacement(event.target.checked)}
            />
            <span>
              Record the correct payout instead of just voiding this entry
              <span className="block text-xs text-muted-foreground">Leave unchecked if no payout was actually made — this entry was simply wrong.</span>
            </span>
          </label>

          {withReplacement && (
            <div className="space-y-3 rounded-md border border-border p-3">
              <Field label="Correct amount" htmlFor="correct-amount" required>
                <Input
                  id="correct-amount"
                  type="number"
                  min={0.01}
                  max={replacementCap}
                  step="0.01"
                  inputMode="decimal"
                  value={amount}
                  onChange={(event) => setAmount(event.target.value)}
                  placeholder={`up to ${replacementCap.toFixed(2)}`}
                />
              </Field>
              <Field label="Method" htmlFor="correct-method" required>
                <Select id="correct-method" value={method} onChange={(event) => setMethod(event.target.value as RefundMethod)}>
                  {METHODS.map((m) => <option key={m.value} value={m.value}>{m.label}</option>)}
                </Select>
              </Field>
              <Field label="Payout date" htmlFor="correct-date" required>
                <Input id="correct-date" type="date" max={today()} value={payoutDate} onChange={(event) => setPayoutDate(event.target.value)} />
              </Field>
              <Field
                label={REFERENCE_LABEL[method]}
                htmlFor="correct-reference"
                required
                hint={`${REFERENCE_HINT[method]} Pre-filled from the record being corrected.`}
                error={referenceMissing ? 'Enter the reference of the actual payout.' : undefined}
              >
                <Input id="correct-reference" value={reference} maxLength={120} onChange={(event) => setReference(event.target.value)} />
              </Field>
              <Field label="Notes" htmlFor="correct-notes" hint="Optional.">
                <Input id="correct-notes" value={notes} onChange={(event) => setNotes(event.target.value)} />
              </Field>
            </div>
          )}
        </DialogBody>
        <DialogFooter>
          <Button variant="outline" onClick={() => onOpenChange(false)} disabled={submit.isPending}>Cancel</Button>
          <Button loading={submit.isPending} disabled={!canSubmit} onClick={() => submit.mutate()}>
            {withReplacement ? 'Save correction' : 'Void entry'}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}
