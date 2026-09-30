import * as React from 'react';
import { toast } from 'sonner';
import { useMutation } from '@tanstack/react-query';
import { formatCurrency, formatNumber } from '@sfa/shared';
import {
  Button, Field, Input,
} from '@/components/ui';
import {
  Dialog, DialogBody, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle,
} from '@/components/ui/dialog';
import { apiPost, parseApiError } from '@/lib/api';
import type { CreditNoteEligibilityItem, IssuedCreditNote } from '@/types/creditNote';

const REASON_PLACEHOLDER = 'Permanent delivery shortfall';
const REASON_MAX = 500;

/** Rejects anything that isn't a plain non-negative decimal with at most 3 fractional digits — order_items/credit_note_items quantities are DECIMAL(14,3) on the backend. */
const QTY_PATTERN = /^\d+(\.\d{1,3})?$/;

/**
 * Lexical canonicalization only — no Number()/parseFloat()/arithmetic of
 * any kind, so there is no floating-point representation to worry about.
 * "1", "1.5", "1.50", "1.500" all canonicalize to "1.500"; "0.125" stays
 * "0.125". Input is assumed already QTY_PATTERN-valid (>3dp is rejected
 * before this ever runs, never rounded here).
 */
function canonicalizeQty(raw: string): string {
  const trimmed = raw.trim();
  const [intPartRaw, fracPart = ''] = trimmed.split('.');
  const intPart = intPartRaw.replace(/^0+(?=\d)/, '') || '0';
  const paddedFrac = `${fracPart}000`.slice(0, 3);

  return `${intPart}.${paddedFrac}`;
}

interface SelectedRow {
  orderItemId: string;
  quantity: string; // raw, validated, as typed -- never coerced through parseFloat/toFixed
}

/** Deterministic UI-change fingerprint — detects whether the form payload changed since the last attempted submission, for idempotency-key lifecycle purposes only. This is NOT the backend's own SHA-256 fingerprint and needs no cryptographic property, only determinism. */
function fingerprintOf(reason: string, rows: SelectedRow[]): string {
  const sorted = rows
    .map((r) => ({ orderItemId: r.orderItemId, quantity: canonicalizeQty(r.quantity) }))
    .sort((a, b) => a.orderItemId.localeCompare(b.orderItemId));

  return JSON.stringify({ reason: reason.trim(), items: sorted });
}

/**
 * Order Detail — Issue Credit Note (Vehicle Planning Phase 7G3B).
 *
 * Modelled directly on AddPaymentDialog.tsx's proven idempotency-key
 * lifecycle (fresh key on open, stable key across an unchanged retry, a
 * new key only once the submitted values actually change before the next
 * click, pending-disables-double-click, fresh key again after success) —
 * see that file's own doc comment for the full reasoning this repeats
 * verbatim for credit notes.
 *
 * The server remains authoritative on every rule here (creditable
 * quantity, historical integrity, the exact monetary allocation) — this
 * dialog performs zero money/tax arithmetic. The only preview value shown
 * (creditablePreview.totalAmount) is the backend's own full-remaining-
 * quantity figure, always labelled as such, never presented as the exact
 * amount for a smaller selected quantity.
 */
export function IssueCreditNoteDialog({
  open,
  onOpenChange,
  orderId,
  items,
  onIssued,
}: {
  open: boolean;
  onOpenChange: (open: boolean) => void;
  orderId: string;
  items: CreditNoteEligibilityItem[];
  onIssued: () => void | Promise<void>;
}) {
  const eligibleItems = items.filter((item) => item.creditableQty > 0);

  const [quantities, setQuantities] = React.useState<Record<string, string>>({});
  const [reason, setReason] = React.useState('');
  const [step, setStep] = React.useState<'entry' | 'confirm'>('entry');
  const idempotencyKeyRef = React.useRef(crypto.randomUUID());
  const submittedFingerprintRef = React.useRef<string | null>(null);

  React.useEffect(() => {
    if (open) {
      setQuantities({});
      setReason('');
      setStep('entry');
      idempotencyKeyRef.current = crypto.randomUUID();
      submittedFingerprintRef.current = null;
    }
  }, [open]);

  const submit = useMutation({
    mutationFn: () => {
      const selected = selectedRows();

      return apiPost<IssuedCreditNote>(`/orders/${orderId}/credit-notes`, {
        reason: reason.trim(),
        idempotencyKey: idempotencyKeyRef.current,
        items: selected.map((row) => ({ orderItemId: row.orderItemId, quantity: canonicalizeQty(row.quantity) })),
      });
    },
    onSuccess: async (note) => {
      toast.success(`Credit note ${note.creditNoteNumber} issued.`);
      onOpenChange(false);
      idempotencyKeyRef.current = crypto.randomUUID();
      submittedFingerprintRef.current = null;
      await onIssued();
    },
    onError: (error) => toast.error(parseApiError(error).message),
  });

  function selectedRows(): SelectedRow[] {
    return eligibleItems
      .map((item) => ({ orderItemId: item.orderItemId, quantity: (quantities[item.orderItemId] ?? '').trim() }))
      .filter((row) => row.quantity !== '');
  }

  function qtyError(item: CreditNoteEligibilityItem): string | undefined {
    const raw = (quantities[item.orderItemId] ?? '').trim();
    if (raw === '') return undefined;
    if (!QTY_PATTERN.test(raw)) return 'Up to 3 decimal places only.';
    // Number() here is a QUANTITY range check, not a monetary calculation,
    // and is safe for this backend's actual range: order_items/
    // credit_note_items.quantity is DECIMAL(14,3) — at most 11 integer
    // digits + 3 fractional, i.e. values under 10^11, far inside JS's exact
    // safe-integer range (2^53 ≈ 9x10^15) once treated as an integer of
    // thousandths. Never used for the outgoing value, which stays the raw
    // string untouched, and never applied to any monetary field.
    if (Number(raw) <= 0) return 'Must be greater than zero.';
    if (Number(raw) > item.creditableQty) return `Cannot exceed ${formatNumber(item.creditableQty, 3)}.`;

    return undefined;
  }

  const selected = selectedRows();
  const hasAnySelection = selected.length > 0;
  const hasAnyError = eligibleItems.some((item) => qtyError(item) !== undefined);
  const trimmedReason = reason.trim();
  const reasonError = trimmedReason === '' ? 'A reason is required.' : undefined;
  const canProceedToConfirm = hasAnySelection && !hasAnyError && reasonError === undefined;

  function handleReviewClick() {
    setStep('confirm');
  }

  function handleIssueClick() {
    const fingerprint = fingerprintOf(reason, selected);

    // A changed payload since the last attempted click earns a new key --
    // an unchanged retry (network failure, timeout) keeps the current one.
    if (submittedFingerprintRef.current !== null && submittedFingerprintRef.current !== fingerprint) {
      idempotencyKeyRef.current = crypto.randomUUID();
    }
    submittedFingerprintRef.current = fingerprint;

    submit.mutate();
  }

  function selectedItemDetails(): Array<{ item: CreditNoteEligibilityItem; quantity: string }> {
    return selected
      .map((row) => {
        const item = eligibleItems.find((i) => i.orderItemId === row.orderItemId);

        return item ? { item, quantity: row.quantity } : null;
      })
      .filter((row): row is { item: CreditNoteEligibilityItem; quantity: string } => row !== null);
  }

  return (
    <Dialog open={open} onOpenChange={onOpenChange}>
      <DialogContent size="lg">
        <DialogHeader>
          <DialogTitle>Issue credit note</DialogTitle>
          <DialogDescription>
            {step === 'entry'
              ? 'Select the quantity to credit for each item and enter a reason.'
              : 'Review before issuing — the final amount and tax values are calculated by the server.'}
          </DialogDescription>
        </DialogHeader>

        {step === 'entry' && (
          <DialogBody className="space-y-4">
            <div className="space-y-3">
              {eligibleItems.map((item) => {
                const error = qtyError(item);

                return (
                  <Field
                    key={item.orderItemId}
                    label={`${item.productName} (${item.sku})`}
                    htmlFor={`cn-qty-${item.orderItemId}`}
                    hint={`Available to credit: ${formatNumber(item.creditableQty, 3)} ${item.unit}`}
                    error={error}
                  >
                    <Input
                      id={`cn-qty-${item.orderItemId}`}
                      type="number"
                      step="0.001"
                      min="0"
                      max={item.creditableQty}
                      inputMode="decimal"
                      value={quantities[item.orderItemId] ?? ''}
                      onChange={(event) => setQuantities((prev) => ({ ...prev, [item.orderItemId]: event.target.value }))}
                      placeholder="0.000"
                      aria-invalid={error !== undefined}
                    />
                  </Field>
                );
              })}
            </div>

            <Field label="Reason" htmlFor="cn-reason" required hint="Recorded on the credit note.">
              <Input
                id="cn-reason"
                value={reason}
                onChange={(event) => setReason(event.target.value)}
                placeholder={REASON_PLACEHOLDER}
                maxLength={REASON_MAX}
                aria-invalid={reason !== '' && trimmedReason === ''}
              />
              {reason !== '' && trimmedReason === '' && (
                <p className="text-xs font-medium text-destructive">A reason is required.</p>
              )}
            </Field>
          </DialogBody>
        )}

        {step === 'confirm' && (
          <DialogBody className="space-y-3">
            <div className="space-y-2 rounded-md border border-border p-3">
              {selectedItemDetails().map(({ item, quantity }) => (
                <div key={item.orderItemId} className="flex items-center justify-between text-sm">
                  <span>{item.productName} <span className="text-xs text-muted-foreground">({item.sku})</span></span>
                  <span className="tabular font-medium">{quantity} {item.unit}</span>
                </div>
              ))}
            </div>
            <div>
              <p className="text-xs text-muted-foreground">Reason</p>
              <p className="text-sm">{trimmedReason}</p>
            </div>
            <div className="rounded-md border border-border bg-muted/40 p-3 text-xs text-muted-foreground">
              <p className="mb-1.5">
                Full-remaining preview per item (context only — not the amount for the quantity selected above,
                and never combined into a single figure here):
              </p>
              <ul className="space-y-0.5">
                {selectedItemDetails().map(({ item }) => (
                  <li key={item.orderItemId} className="flex items-center justify-between">
                    <span>{item.productName}</span>
                    <span className="tabular">{formatCurrency(item.creditablePreview.totalAmount)}</span>
                  </li>
                ))}
              </ul>
              <p className="mt-1.5 font-medium text-foreground">
                The final credit-note amount and tax values are calculated by the server when the note is issued.
              </p>
            </div>
          </DialogBody>
        )}

        <DialogFooter>
          {step === 'entry' ? (
            <>
              <Button variant="outline" onClick={() => onOpenChange(false)}>Cancel</Button>
              <Button disabled={!canProceedToConfirm} onClick={handleReviewClick}>Review</Button>
            </>
          ) : (
            <>
              <Button variant="outline" onClick={() => setStep('entry')} disabled={submit.isPending}>Back</Button>
              <Button loading={submit.isPending} onClick={handleIssueClick}>Issue credit note</Button>
            </>
          )}
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}
