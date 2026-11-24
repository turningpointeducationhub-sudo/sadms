import { formatCurrency } from '@sfa/shared';
import { useMutation } from '@tanstack/react-query';
import { ArrowLeft, Banknote, CheckCircle2, ClipboardList, Landmark, LifeBuoy, PackageCheck, PackageMinus, PackageX, Smartphone, Wallet } from 'lucide-react';
import * as React from 'react';
import { toast } from 'sonner';
import { AskSadmsPanel } from '@/components/assistant/AskSadms';
import { Badge, Button, Field, Input, Select } from '@/components/ui';
import { Dialog, DialogContent, DialogDescription, DialogTitle } from '@/components/ui/dialog';
import { DeliveryPhotoCapture, type CapturedPhoto } from '@/components/driver/DeliveryPhotoCapture';
import { UpiPayPanel } from '@/components/driver/UpiPayPanel';
import { SignatureCanvas } from '@/components/driver/SignatureCanvas';
import { useExceptionEvidenceUpload } from '@/hooks/useExceptionEvidenceUpload';
import { type EvidenceItemInput, usePodDeliveryWorkflow } from '@/hooks/usePodDeliveryWorkflow';
import { apiPost, parseApiError } from '@/lib/api';
import { FAILURE_REASONS, reasonLabel } from '@/lib/deliveryReasons';
import { acceptedQtyError, formatQty, notAcceptedFor, partialShape, todayIst } from '@/lib/driverDelivery';
import { cn } from '@/lib/utils';
import type {
  CollectionMethod, CompletionItemPayload, DeliveryCompletionResult, DeliveryOutcome, DeliveryQuote, DriverTripOrder,
} from '@/types/driverPortal';

/**
 * P21 — the screen behind the driver's single "Delivered" button.
 *
 *   Choose ─┬─ Full Delivery ──── Summary ─ Proof ─ Payment ─ Review ─ Confirm
 *           ├─ Partial Delivery ─ Quantities + reason ─ Summary ─ Proof ─ Payment ─ Review ─ Confirm
 *           └─ Cancel Delivery ── Reason ─ Review ─ "Confirm Cancel Delivery"
 *
 * Nothing is saved until the final confirm. Back keeps what was entered; Close (✕) leaves without saving. Every
 * quantity limit and every amount is the server's (POST …/delivery-quote); this screen only displays them. The final
 * confirm sends the reviewed quantities, payment and the amount due that was shown; if anything changed on the server
 * in between, the server refuses and the driver is sent back to review — never silently adjusted.
 *
 * Mobile: full-height sheet below any notification band (P20's --toast-reserve), large controls, the primary action
 * pinned at the bottom of the sheet, errors shown inside the sheet (not as toasts that could cover buttons).
 */

/** Matches the delivered-photo cap the server enforces (PodEvidenceService::MAX_DELIVERY_PHOTOS). */
const MAX_DELIVERY_PHOTOS = 3;

/** APPROVED wording (Vehicle Planning Phase 6E2) — unchanged. */
const SIGNATURE_ACKNOWLEDGEMENT_APPROVED =
  'By signing, I acknowledge receipt of the goods and quantities recorded as delivered in this delivery. This signature confirms receipt only and does not confirm payment or settlement of any outstanding balance.';

type Step = 'choose' | 'quantities' | 'summary' | 'proof' | 'payment' | 'review' | 'cancelReason' | 'cancelReview' | 'done';

const METHODS: Array<{ value: CollectionMethod; label: string; hint: string; icon: React.ComponentType<{ className?: string }> }> = [
  { value: 'UPI', label: 'UPI', hint: 'Customer paid by UPI', icon: Smartphone },
  { value: 'CASH', label: 'Cash', hint: 'You received cash', icon: Banknote },
  { value: 'CHEQUE', label: 'Cheque', hint: 'You received a cheque', icon: Landmark },
  { value: 'BALANCE', label: 'Balance', hint: 'Nothing collected now', icon: Wallet },
];

const OUTCOME_LABEL: Record<DeliveryOutcome, string> = { FULL: 'Full Delivery', PARTIAL: 'Partial Delivery', CANCELLED: 'Cancel Delivery' };

function newKey(): string {
  return crypto.randomUUID();
}

function money(value: number): string {
  return formatCurrency(value);
}

export interface DeliveryFlowSheetProps {
  planId: string;
  order: DriverTripOrder;
  retailerName: string;
  open: boolean;
  onOpenChange: (open: boolean) => void;
  /** Called after the server confirmed (and proof finished, or was left for later) — refetch the route. */
  onCompleted: () => Promise<void> | void;
}

export function DeliveryFlowSheet({ planId, order, retailerName, open, onOpenChange, onCompleted }: DeliveryFlowSheetProps) {
  // P22 — SADMS Help Assistant as a layer over this sheet: the sheet stays mounted, so quantities, reason, payment and
  // proof entries are kept exactly as they were when help is closed.
  const [helpOpen, setHelpOpen] = React.useState(false);
  const [step, setStep] = React.useState<Step>('choose');
  const [history, setHistory] = React.useState<Step[]>([]);
  const [outcome, setOutcome] = React.useState<DeliveryOutcome | null>(null);

  // server quotes: `base` = FULL quote (products, limits, money) loaded on open; `quote` = for the current choice
  const [base, setBase] = React.useState<DeliveryQuote | null>(null);
  const [quote, setQuote] = React.useState<DeliveryQuote | null>(null);
  const [loading, setLoading] = React.useState(false);
  const [error, setError] = React.useState<string | null>(null);

  const [accepted, setAccepted] = React.useState<Record<string, string>>({});
  const [reason, setReason] = React.useState('');
  const [notes, setNotes] = React.useState('');

  const [recipientName, setRecipientName] = React.useState('');
  const [photos, setPhotos] = React.useState<CapturedPhoto[]>([]);
  const [signatureBlob, setSignatureBlob] = React.useState<Blob | null>(null);
  const [signatureResetKey, setSignatureResetKey] = React.useState(0);
  const [photoException, setPhotoException] = React.useState(false);
  const [photoExceptionReason, setPhotoExceptionReason] = React.useState('');
  const [signatureException, setSignatureException] = React.useState(false);
  const [signatureExceptionReason, setSignatureExceptionReason] = React.useState('');

  const [method, setMethod] = React.useState<CollectionMethod | null>(null);
  const [amount, setAmount] = React.useState('');
  const [reference, setReference] = React.useState('');
  const [chequeBank, setChequeBank] = React.useState('');
  const [chequeDate, setChequeDate] = React.useState(todayIst());

  const [cancelPhoto, setCancelPhoto] = React.useState<CapturedPhoto[]>([]);
  const cancelKeyRef = React.useRef<string | null>(null);
  const [cancelResult, setCancelResult] = React.useState<DeliveryCompletionResult | null>(null);

  const completedRef = React.useRef(false);
  const pod = usePodDeliveryWorkflow(planId, order.orderId, async () => {
    completedRef.current = true;
  });
  const exceptionUpload = useExceptionEvidenceUpload(planId, order.orderId);

  const quoteUrl = `/driver/vehicle-plans/${planId}/orders/${order.orderId}/delivery-quote`;

  function resetAll() {
    setStep('choose'); setHistory([]); setOutcome(null); setBase(null); setQuote(null); setError(null); setLoading(false);
    setAccepted({}); setReason(''); setNotes('');
    setRecipientName(''); setPhotos([]); setSignatureBlob(null); setSignatureResetKey((k) => k + 1);
    setPhotoException(false); setPhotoExceptionReason(''); setSignatureException(false); setSignatureExceptionReason('');
    setMethod(null); setAmount(''); setReference(''); setChequeBank(''); setChequeDate(todayIst());
    setCancelPhoto([]); cancelKeyRef.current = null; setCancelResult(null);
    completedRef.current = false;
    pod.reset(); exceptionUpload.reset();
  }

  // Fresh every time the sheet opens: nothing from an earlier, abandoned attempt is ever reused.
  React.useEffect(() => {
    if (!open) return;
    // P20's notification band (--toast-reserve) is kept until the next scroll/route change/resize so the PAGE never
    // jumps under a finger. Opening this full-height sheet is such a moment: if no notification is on screen any
    // more, ask ToastDock to give the band back (its documented release trigger) so the sheet gets the full height.
    if (document.querySelector('[data-sonner-toast]') === null) window.dispatchEvent(new Event('resize'));
    resetAll();
    void loadBase();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [open]);

  async function loadBase() {
    setLoading(true); setError(null);
    try {
      setBase(await apiPost<DeliveryQuote>(quoteUrl, { outcome: 'FULL' }));
    } catch (e) {
      setError(parseApiError(e).message);
    } finally {
      setLoading(false);
    }
  }

  const eligibleLines = (base?.lines ?? []).filter((l) => l.eligibleQty > 0);

  function go(next: Step) {
    setError(null);
    setHistory((h) => [...h, step]);
    setStep(next);
  }

  const submitting = pod.phase === 'delivering' || pod.phase === 'attaching_evidence';
  const ambiguous = pod.phase === 'delivery_ambiguous';
  const delivered = pod.phase === 'pod_pending' || pod.phase === 'completed' || pod.phase === 'attaching_evidence';

  function back() {
    if (submitting || ambiguous || delivered || step === 'done') return;
    // Leaving the review means the content may change: a refused (not ambiguous) attempt starts a fresh key.
    if (step === 'review' && pod.phase === 'delivery_failed') pod.reset();
    if (step === 'cancelReview') cancelKeyRef.current = null;
    setError(null);
    setHistory((h) => {
      const prev = h[h.length - 1];
      if (prev) setStep(prev);

      return h.slice(0, -1);
    });
  }

  function close() {
    if (submitting || cancelMutation.isPending || exceptionUpload.status === 'uploading') return;
    if (ambiguous) {
      setError('We could not confirm whether this delivery was saved. Tap Retry — it will never be saved twice.');

      return;
    }
    const finished = step === 'done' || pod.phase === 'pod_pending' || completedRef.current;
    onOpenChange(false);
    if (finished) {
      announceCompletion(outcome);
      void onCompleted();
    }
  }

  // ---- choose -------------------------------------------------------------------------------------------------
  async function chooseFull() {
    setOutcome('FULL');
    setQuote(base);
    if (base) setAmount(base.money.collectibleNow > 0 ? String(base.money.collectibleNow) : '');
    go('summary');
  }

  function choosePartial() {
    setOutcome('PARTIAL');
    go('quantities');
  }

  function chooseCancel() {
    setOutcome('CANCELLED');
    go('cancelReason');
  }

  // ---- partial quantities -> server quote -----------------------------------------------------------------------
  const qtyErrors = Object.fromEntries(eligibleLines.map((l) => [l.orderItemId, acceptedQtyError(accepted[l.orderItemId] ?? '', l)]));
  const allQtyValid = eligibleLines.every((l) => qtyErrors[l.orderItemId] === null);
  const shape = allQtyValid
    ? partialShape(eligibleLines.map((l) => Number(accepted[l.orderItemId])), eligibleLines.map((l) => l.eligibleQty))
    : null;
  const reasonOk = reason !== '' && (reason !== 'OTHER' || notes.trim() !== '');

  async function quantitiesContinue() {
    if (!allQtyValid || shape !== 'partial' || !reasonOk) return;
    setLoading(true); setError(null);
    try {
      const q = await apiPost<DeliveryQuote>(quoteUrl, {
        outcome: 'PARTIAL',
        items: eligibleLines.map((l) => ({ orderItemId: l.orderItemId, acceptedQty: (accepted[l.orderItemId] ?? '').trim() })),
      });
      setQuote(q);
      setAmount(q.money.collectibleNow > 0 ? String(q.money.collectibleNow) : '');
      go('summary');
    } catch (e) {
      setError(parseApiError(e).message);
    } finally {
      setLoading(false);
    }
  }

  // ---- proof ----------------------------------------------------------------------------------------------------
  const photoOk = photos.length > 0 || (photoException && photoExceptionReason.trim() !== '');
  const signatureOk = signatureBlob !== null || (signatureException && signatureExceptionReason.trim() !== '');

  // ---- payment --------------------------------------------------------------------------------------------------
  const collectible = quote?.money.collectibleNow ?? 0;
  const nothingDue = collectible <= 0;
  const amountNum = Number(amount);
  const paymentError = (() => {
    if (!method) return 'Choose how the customer is paying.';
    if (method === 'BALANCE') return null;
    if (nothingDue) return 'Nothing is due for these goods — choose Balance.';
    if (!/^\d+(\.\d{1,2})?$/.test(amount.trim()) || amountNum <= 0) return 'Enter the amount collected (more than 0, up to 2 decimals).';
    if (amountNum > collectible + 1e-9) return `Cannot collect more than ${money(collectible)} now. Overpayment is not accepted here.`;
    if (method === 'CHEQUE') {
      if (reference.trim() === '') return 'Enter the cheque number.';
      if (chequeBank.trim() === '') return 'Enter the bank name.';
      if (!/^\d{4}-\d{2}-\d{2}$/.test(chequeDate)) return 'Enter the date written on the cheque.';
    }

    return null;
  })();
  const collectedNow = method && method !== 'BALANCE' && paymentError === null ? amountNum : 0;
  // The QR amount is only ever the validated amount being collected now — never the invoice total.
  const validatedAmount = method === 'UPI' && paymentError === null ? Number(amount).toFixed(2) : null;
  const responsibleName = quote?.responsiblePerson?.name ?? base?.responsiblePerson?.name ?? null;

  // ---- final confirm (Full / Partial) ---------------------------------------------------------------------------
  function completionItems(q: DeliveryQuote): CompletionItemPayload[] {
    return q.lines.filter((l) => l.eligibleQty > 0).map((l) => ({
      orderItemId: l.orderItemId, acceptedQty: String(l.acceptedQty), unacceptedQty: String(l.unacceptedQty),
    }));
  }

  async function confirm() {
    if (!quote || !method || paymentError || outcome === 'CANCELLED' || outcome === null) return;
    const evidence: EvidenceItemInput[] = [
      ...photos.map((p) => ({ localId: p.id, evidenceType: 'DELIVERY_PHOTO' as const, file: p.file, filename: p.file.name || 'photo.jpg' })),
      ...(signatureBlob ? [{ localId: 'signature', evidenceType: 'SIGNATURE' as const, file: signatureBlob, filename: 'signature.png' }] : []),
    ];
    await pod.confirmDelivery({
      recipientName: recipientName.trim() || null,
      notes: notes.trim() || null,
      exceptions: {
        photoExceptionFlag: photoException,
        photoExceptionReason: photoException ? photoExceptionReason.trim() : null,
        signatureExceptionFlag: signatureException,
        signatureExceptionReason: signatureException ? signatureExceptionReason.trim() : null,
      },
      evidence,
      items: [],
      completion: {
        outcome,
        reason: outcome === 'PARTIAL' ? reason : null,
        items: completionItems(quote),
        payment: method === 'BALANCE'
          ? { method: 'BALANCE', amount: '0' }
          : {
            method,
            amount: amount.trim(),
            reference: reference.trim() || null,
            chequeBank: method === 'CHEQUE' ? chequeBank.trim() : null,
            chequeDate: method === 'CHEQUE' ? chequeDate : null,
          },
        reviewedCollectibleAmount: String(quote.money.collectibleNow),
      },
    });
  }

  React.useEffect(() => {
    if (pod.phase === 'completed' && step === 'review') {
      setHistory([]);
      setStep('done');
    }
  }, [pod.phase, step]);

  async function reviewAgain() {
    pod.reset();
    setLoading(true); setError(null);
    try {
      const fresh = await apiPost<DeliveryQuote>(quoteUrl, { outcome: 'FULL' });
      setBase(fresh);
      if (outcome === 'FULL') {
        setQuote(fresh);
        setHistory(['choose']);
        setStep('summary');
      } else {
        setHistory(['choose']);
        setStep('quantities');
      }
    } catch (e) {
      setError(parseApiError(e).message);
    } finally {
      setLoading(false);
    }
  }

  // ---- cancel ---------------------------------------------------------------------------------------------------
  const cancelMutation = useMutation({
    mutationFn: async () => {
      if (!base) throw new Error('Products not loaded');
      cancelKeyRef.current ??= newKey();

      return apiPost<DeliveryCompletionResult>(`/driver/vehicle-plans/${planId}/orders/${order.orderId}/complete-delivery`, {
        idempotencyKey: cancelKeyRef.current,
        outcome: 'CANCELLED',
        reason,
        notes: notes.trim() || null,
        items: base.lines.filter((l) => l.eligibleQty > 0).map((l) => ({ orderItemId: l.orderItemId, acceptedQty: '0', unacceptedQty: String(l.eligibleQty) })),
        payment: null,
        photoExceptionFlag: false, photoExceptionReason: null, signatureExceptionFlag: false, signatureExceptionReason: null,
      });
    },
    onSuccess: async (result) => {
      setCancelResult(result);
      completedRef.current = true;
      const photo = cancelPhoto[0];
      if (photo && result.eventId) await exceptionUpload.upload(result.eventId, photo.file, photo.file.name || 'exception.jpg');
      setHistory([]);
      setStep('done');
    },
    onError: (e) => setError(parseApiError(e).message),
  });

  // ---- render ---------------------------------------------------------------------------------------------------
  const titles: Record<Step, string> = {
    choose: 'Delivered — choose what happened',
    quantities: 'Partial Delivery — quantities',
    summary: outcome === 'PARTIAL' ? 'Partial Delivery — summary' : 'Full Delivery — summary',
    proof: 'Proof of delivery',
    payment: 'Payment',
    review: 'Final review',
    cancelReason: 'Cancel Delivery — reason',
    cancelReview: 'Cancel Delivery — confirm',
    done: 'Saved',
  };

  let footer: React.ReactNode = null;
  if (step === 'quantities') {
    footer = <Button size="lg" className="h-12 w-full text-base" loading={loading} disabled={!allQtyValid || shape !== 'partial' || !reasonOk || loading} onClick={() => void quantitiesContinue()}>See amounts</Button>;
  } else if (step === 'summary') {
    footer = <Button size="lg" className="h-12 w-full text-base" onClick={() => go('proof')}>Continue to proof of delivery</Button>;
  } else if (step === 'proof') {
    footer = <Button size="lg" className="h-12 w-full text-base" disabled={!photoOk || !signatureOk} onClick={() => { if (nothingDue) setMethod('BALANCE'); go('payment'); }}>Continue to payment</Button>;
  } else if (step === 'payment') {
    footer = <Button size="lg" className="h-12 w-full text-base" disabled={paymentError !== null} onClick={() => go('review')}>Review before saving</Button>;
  } else if (step === 'review') {
    // A one-line recap right above the button, so the payment is visible even when the review needs scrolling
    // (short landscape screens).
    const recap = method === 'BALANCE' ? 'Payment: Balance — nothing collected'
      : `Payment: ${method === 'UPI' ? 'UPI' : method === 'CASH' ? 'Cash' : 'Cheque'} ${money(collectedNow)}${method === 'CHEQUE' ? ' (counts once cleared)' : ''}`;
    footer = pod.phase === 'pod_pending'
      ? <Button size="lg" variant="outline" className="h-12 w-full text-base" onClick={close}>Close — finish proof later</Button>
      : (
        <>
          <p className="mb-2 text-center text-sm font-medium" data-testid="review-recap">{recap}</p>
          <Button size="lg" className="h-12 w-full text-base" loading={submitting} disabled={submitting || ambiguous || pod.phase === 'delivery_failed'} onClick={() => void confirm()} data-testid="confirm-delivery">
            {outcome === 'PARTIAL' ? 'Confirm Partial Delivery' : 'Confirm Full Delivery'}
          </Button>
        </>
      );
  } else if (step === 'cancelReason') {
    footer = <Button size="lg" className="h-12 w-full text-base" disabled={!reasonOk} onClick={() => go('cancelReview')}>Review cancellation</Button>;
  } else if (step === 'cancelReview') {
    footer = <Button size="lg" variant="destructive" className="h-12 w-full text-base" loading={cancelMutation.isPending || exceptionUpload.status === 'uploading'} disabled={cancelMutation.isPending || !base} onClick={() => { setError(null); cancelMutation.mutate(); }} data-testid="confirm-cancel">Confirm Cancel Delivery</Button>;
  } else if (step === 'done') {
    footer = <Button size="lg" className="h-12 w-full text-base" onClick={close}>Done</Button>;
  }

  return (
    <Dialog open={open} onOpenChange={(next) => { if (!next) close(); }}>
      <DialogContent
        size="md"
        aria-describedby={undefined}
        onInteractOutside={(e) => e.preventDefault()}
        // Escape closes the help layer first, never the delivery behind it.
        onEscapeKeyDown={(e) => { if (helpOpen) { e.preventDefault(); setHelpOpen(false); } }}
        className={cn(
          // Phones: a full-height sheet below any notification band (P20). Wider screens: the normal centred dialog.
          'max-sm:left-0 max-sm:right-0 max-sm:bottom-0 max-sm:top-[var(--toast-reserve,0px)] max-sm:w-full max-sm:max-w-none',
          'max-sm:max-h-none max-sm:translate-x-0 max-sm:translate-y-0 max-sm:rounded-none max-sm:border-0',
        )}
        data-testid="delivery-sheet"
      >
        <div className="flex shrink-0 items-center gap-2 border-b border-border px-3 py-2.5 pr-12">
          {history.length > 0 && !submitting && !ambiguous && !delivered && step !== 'done' ? (
            <Button variant="ghost" size="icon" className="size-11 shrink-0" onClick={back} aria-label="Back">
              <ArrowLeft className="size-5" />
            </Button>
          ) : <span className="size-2 shrink-0" />}
          <div className="min-w-0">
            <DialogTitle className="truncate text-base">{titles[step]}</DialogTitle>
            <DialogDescription className="truncate text-xs">{order.orderNumber} · {retailerName}</DialogDescription>
          </div>
          <Button variant="ghost" size="sm" className="ml-auto h-11 shrink-0 gap-1.5 px-2" onClick={() => setHelpOpen(true)} aria-label="SADMS Help Assistant" data-testid="delivery-help">
            <LifeBuoy className="size-5" /> <span className="max-[380px]:sr-only">Help</span>
          </Button>
        </div>

        <div className="min-h-0 flex-1 space-y-4 overflow-y-auto overscroll-contain px-4 py-4">
          {error && (
            <div role="alert" className="rounded-md border border-destructive/40 bg-destructive/10 p-3 text-sm text-destructive">{error}</div>
          )}

          {step === 'choose' && (
            <ChooseStep
              loading={loading && !base}
              ready={!!base && eligibleLines.length > 0}
              nothingLeft={!!base && eligibleLines.length === 0}
              onFull={() => void chooseFull()}
              onPartial={choosePartial}
              onCancel={chooseCancel}
              onRetry={() => void loadBase()}
              failed={!base && !loading}
            />
          )}

          {step === 'quantities' && base && (
            <div className="space-y-3">
              <p className="text-sm text-muted-foreground">Enter how much the customer <strong>accepted</strong>. The rest is counted as not accepted on this attempt.</p>
              {eligibleLines.map((l) => {
                const raw = accepted[l.orderItemId] ?? '';
                const rest = notAcceptedFor(raw, l);
                const err = raw === '' ? null : qtyErrors[l.orderItemId];

                return (
                  <div key={l.orderItemId} className={cn('rounded-lg border p-3', err ? 'border-destructive/60' : 'border-border')} data-testid="partial-card">
                    <p className="font-medium leading-snug">{l.productName}</p>
                    <p className="text-xs text-muted-foreground">{l.sku} · sold in {l.unit}{l.unitDecimals > 0 ? ` (up to ${l.unitDecimals} decimals)` : ' (whole numbers)'}</p>
                    <dl className="mt-2 grid grid-cols-3 gap-2 text-center text-xs">
                      <div className="rounded bg-muted/50 p-1.5"><dt className="text-muted-foreground">Ordered</dt><dd className="text-sm font-semibold">{formatQty(l.orderedQty)}</dd></div>
                      <div className="rounded bg-muted/50 p-1.5"><dt className="text-muted-foreground">Delivered before</dt><dd className="text-sm font-semibold">{formatQty(l.previouslyDeliveredQty)}</dd></div>
                      <div className="rounded bg-primary/10 p-1.5"><dt className="text-muted-foreground">On this delivery</dt><dd className="text-sm font-semibold">{formatQty(l.eligibleQty)}</dd></div>
                    </dl>
                    <div className="mt-3 grid grid-cols-2 items-end gap-3">
                      <Field label={`Accepted now (${l.unit})`} htmlFor={`acc-${l.orderItemId}`}>
                        <Input
                          id={`acc-${l.orderItemId}`}
                          className="h-12 text-lg"
                          inputMode={l.unitDecimals > 0 ? 'decimal' : 'numeric'}
                          autoComplete="off"
                          value={raw}
                          placeholder={`0 – ${formatQty(l.eligibleQty)}`}
                          onChange={(e) => setAccepted((a) => ({ ...a, [l.orderItemId]: e.target.value }))}
                          aria-invalid={err !== null}
                        />
                      </Field>
                      <div className="pb-1">
                        <p className="text-xs text-muted-foreground">Not accepted this attempt</p>
                        <p className="text-lg font-semibold" data-testid="not-accepted">{rest === null ? '—' : `${formatQty(rest)} ${l.unit}`}</p>
                      </div>
                    </div>
                    {err && <p className="mt-1.5 text-sm font-medium text-destructive">{err}</p>}
                  </div>
                );
              })}

              {shape === 'all' && <Guidance>Everything was accepted. Go back and choose <strong>Full Delivery</strong> instead.</Guidance>}
              {shape === 'none' && <Guidance>Nothing was accepted. Go back and choose <strong>Cancel Delivery</strong> instead.</Guidance>}

              <ReasonFields reason={reason} setReason={setReason} notes={notes} setNotes={setNotes} label="Why was part of the order not accepted? *" />
            </div>
          )}

          {step === 'summary' && quote && <SummaryStep quote={quote} reason={reason} />}

          {step === 'proof' && (
            <div className="space-y-4">
              <Field label="Received by (optional)" htmlFor={`rcpt-${order.orderId}`}>
                <Input id={`rcpt-${order.orderId}`} className="h-11" value={recipientName} onChange={(e) => setRecipientName(e.target.value)} />
              </Field>
              <div className="space-y-2">
                <p className="text-sm font-medium">Delivery photo</p>
                <DeliveryPhotoCapture photos={photos} onChange={setPhotos} max={MAX_DELIVERY_PHOTOS} disabled={photoException} label="Delivery photo"
                  uploadStatus={Object.fromEntries(photos.map((p) => [p.id, pod.items[p.id]?.status === 'attached' ? 'staged' : pod.items[p.id]?.status === 'error' ? 'error' : pod.items[p.id]?.status ? 'uploading' : 'idle']))}
                  uploadError={Object.fromEntries(photos.filter((p) => pod.items[p.id]?.error).map((p) => [p.id, pod.items[p.id]!.error!]))} />
                <label className="flex min-h-11 items-center gap-2 text-sm text-muted-foreground">
                  <input type="checkbox" className="size-5 accent-primary" checked={photoException} onChange={(e) => { setPhotoException(e.target.checked); if (e.target.checked) setPhotos([]); }} />
                  I could not take a delivery photo
                </label>
                {photoException && (
                  <Field label="Reason (required)" htmlFor={`pex-${order.orderId}`}>
                    <Input id={`pex-${order.orderId}`} className="h-11" value={photoExceptionReason} onChange={(e) => setPhotoExceptionReason(e.target.value)} />
                  </Field>
                )}
              </div>
              <div className="space-y-2">
                <p className="text-sm font-medium">Customer signature</p>
                {!signatureException && (
                  <>
                    <p className="text-xs text-muted-foreground">{SIGNATURE_ACKNOWLEDGEMENT_APPROVED}</p>
                    <SignatureCanvas onChange={setSignatureBlob} resetKey={signatureResetKey} />
                  </>
                )}
                <label className="flex min-h-11 items-center gap-2 text-sm text-muted-foreground">
                  <input type="checkbox" className="size-5 accent-primary" checked={signatureException} onChange={(e) => { setSignatureException(e.target.checked); if (e.target.checked) setSignatureBlob(null); }} />
                  Customer unable to sign
                </label>
                {signatureException && (
                  <Field label="Reason (required)" htmlFor={`sex-${order.orderId}`}>
                    <Input id={`sex-${order.orderId}`} className="h-11" value={signatureExceptionReason} onChange={(e) => setSignatureExceptionReason(e.target.value)} />
                  </Field>
                )}
              </div>
            </div>
          )}

          {step === 'payment' && quote && (
            <div className="space-y-4">
              <ResponsiblePerson name={responsibleName} />
              <div className="rounded-lg border border-border bg-muted/30 p-3">
                <p className="text-sm text-muted-foreground">Due now for the goods delivered</p>
                <p className="text-2xl font-semibold tabular" data-testid="due-now">{money(collectible)}</p>
                {quote.money.moneyRetained > 0 && <p className="text-xs text-muted-foreground">Already received on this order: {money(quote.money.moneyRetained)} — not asked for again.</p>}
                {quote.money.pendingCheques > 0 && <p className="text-xs text-muted-foreground">Cheques waiting to clear: {money(quote.money.pendingCheques)}.</p>}
                {nothingDue && <p className="mt-1 text-sm font-medium">Nothing to collect now — choose Balance.</p>}
              </div>

              <div className="grid grid-cols-2 gap-2" role="radiogroup" aria-label="Payment method">
                {METHODS.map((m) => {
                  const disabled = nothingDue && m.value !== 'BALANCE';
                  const Icon = m.icon;

                  return (
                    <button
                      key={m.value}
                      type="button"
                      role="radio"
                      aria-checked={method === m.value}
                      disabled={disabled}
                      onClick={() => { setMethod(m.value); if (m.value !== 'BALANCE' && amount === '' && collectible > 0) setAmount(String(collectible)); }}
                      className={cn(
                        'flex min-h-16 flex-col items-start justify-center rounded-lg border-2 px-3 py-2 text-left transition-colors disabled:opacity-40',
                        method === m.value ? 'border-primary bg-primary/10' : 'border-border bg-card',
                      )}
                    >
                      <span className="flex items-center gap-2 text-base font-semibold"><Icon className="size-5" /> {m.label}</span>
                      <span className="text-xs text-muted-foreground">{m.hint}</span>
                    </button>
                  );
                })}
              </div>

              {method && method !== 'BALANCE' && (
                <div className="space-y-3">
                  <Field label="Amount collected (₹)" htmlFor="pay-amount">
                    <Input id="pay-amount" className="h-12 text-lg" inputMode="decimal" autoComplete="off" value={amount} onChange={(e) => setAmount(e.target.value)} />
                  </Field>
                  {method === 'UPI' && (
                    <>
                      <UpiPayPanel upi={quote.upi ?? null} amount={validatedAmount} orderNumber={quote.orderNumber} />
                      <Field label="UPI transaction ID / UTR (optional)" htmlFor="pay-ref"><Input id="pay-ref" className="h-11" value={reference} onChange={(e) => setReference(e.target.value)} /></Field>
                      <p className="text-xs text-muted-foreground">Saved as you enter it. It is not checked with the bank.</p>
                    </>
                  )}
                  {method === 'CHEQUE' && (
                    <>
                      <Field label="Cheque number *" htmlFor="pay-ref"><Input id="pay-ref" className="h-11" inputMode="numeric" value={reference} onChange={(e) => setReference(e.target.value)} /></Field>
                      <Field label="Bank *" htmlFor="pay-bank"><Input id="pay-bank" className="h-11" value={chequeBank} onChange={(e) => setChequeBank(e.target.value)} /></Field>
                      <Field label="Date on cheque *" htmlFor="pay-date"><Input id="pay-date" type="date" className="h-11" value={chequeDate} onChange={(e) => setChequeDate(e.target.value)} /></Field>
                      <p className="text-xs text-muted-foreground">The order counts as paid only after the office marks this cheque cleared.</p>
                    </>
                  )}
                  {method === 'CASH' && <p className="text-xs text-muted-foreground">Recorded as cash collected by you.</p>}
                </div>
              )}
              {method === 'BALANCE' && <p className="text-sm text-muted-foreground">No money is collected now. {collectible > 0 ? `${money(collectible)} stays due.` : ''}</p>}
              {method && paymentError && <p className="text-sm font-medium text-destructive">{paymentError}</p>}
              {method && !paymentError && method !== 'BALANCE' && amountNum < collectible && (
                <p className="text-sm">Still due after this collection: <strong>{money(Math.round((collectible - amountNum) * 100) / 100)}</strong></p>
              )}
            </div>
          )}

          {step === 'review' && quote && method && (
            <ReviewStep
              quote={quote} outcome={outcome!} reason={reason} notes={notes} method={method} collected={collectedNow}
              reference={reference} chequeBank={chequeBank} chequeDate={chequeDate} responsibleName={responsibleName}
              proof={{ photos: photos.length, photoException, signature: signatureBlob !== null, signatureException, recipientName }}
            />
          )}
          {step === 'review' && (
            <>
              {pod.phase === 'delivering' && <p className="text-sm text-muted-foreground">Saving delivery…</p>}
              {pod.phase === 'attaching_evidence' && <p className="text-sm text-muted-foreground">Delivery saved. Uploading photo and signature…</p>}
              {ambiguous && (
                <div role="alert" className="rounded-md border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900 dark:border-amber-800 dark:bg-amber-950 dark:text-amber-200">
                  <p>{pod.errorMessage}</p>
                  <Button className="mt-2 h-11" variant="outline" onClick={() => void pod.retryDeliver()}>Retry</Button>
                </div>
              )}
              {pod.phase === 'delivery_failed' && (
                <div role="alert" className="rounded-md border border-destructive/40 bg-destructive/10 p-3 text-sm text-destructive">
                  <p>{pod.errorMessage}</p>
                  <p className="mt-1 text-foreground">Nothing was saved.</p>
                  <Button className="mt-2 h-11" variant="outline" loading={loading} onClick={() => void reviewAgain()}>Review again</Button>
                </div>
              )}
              {pod.phase === 'pod_pending' && (
                <div role="alert" className="rounded-md border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900 dark:border-amber-800 dark:bg-amber-950 dark:text-amber-200">
                  <p className="font-medium">Delivery and payment are saved — photo/signature still uploading</p>
                  <p className="mt-0.5">{pod.errorMessage}</p>
                  <Button className="mt-2 h-11" variant="outline" onClick={() => void pod.retryPod()}>Retry upload</Button>
                </div>
              )}
            </>
          )}

          {step === 'cancelReason' && base && (
            <div className="space-y-4">
              <p className="text-sm text-muted-foreground">This cancels <strong>this delivery attempt only</strong>. The order itself is not cancelled — the goods go back to the godown and the office decides the next step.</p>
              <ReasonFields reason={reason} setReason={setReason} notes={notes} setNotes={setNotes} label="Why is this delivery being cancelled? *" />
              <div className="space-y-2">
                <p className="text-sm font-medium">Photo (optional)</p>
                <DeliveryPhotoCapture photos={cancelPhoto} onChange={setCancelPhoto} max={1} label="Exception photo" />
              </div>
            </div>
          )}

          {step === 'cancelReview' && base && (
            <div className="space-y-3">
              <div className="rounded-lg border border-destructive/40 bg-destructive/5 p-3 text-sm">
                <p className="font-semibold">Nothing will be marked delivered on this attempt.</p>
                <p className="mt-1">Reason: <strong>{reasonLabel(reason)}</strong>{notes.trim() ? ` — ${notes.trim()}` : ''}</p>
                <p className="mt-1 text-muted-foreground">No payment is collected. The order is not cancelled.</p>
              </div>
              <ProductList title="Going back to the godown" rows={eligibleLines.map((l) => ({ name: l.productName, qty: `${formatQty(l.eligibleQty)} ${l.unit}` }))} />
            </div>
          )}

          {step === 'done' && (
            <DoneStep outcome={outcome} result={pod.completionResult ?? cancelResult} podPending={pod.phase === 'pod_pending'} photoFailed={exceptionUpload.status === 'error'} />
          )}
        </div>

        {footer && <div className="shrink-0 border-t border-border bg-card px-4 pb-[max(0.75rem,env(safe-area-inset-bottom))] pt-3">{footer}</div>}
        <AskSadmsPanel open={helpOpen} onClose={() => setHelpOpen(false)} embedded={{ route: `/my-deliveries/${planId}`, orderId: order.orderId }} />
      </DialogContent>
    </Dialog>
  );
}

/** P21 — read-only: who the payment (or the Balance decision) is attributed to. The server records the logged-in user. */
function ResponsiblePerson({ name }: { name: string | null }) {
  return (
    <p className="rounded-md bg-muted/40 px-3 py-2 text-sm" data-testid="responsible-person">
      Payment responsible person: <strong>{name ?? '—'}</strong>
    </p>
  );
}

function Guidance({ children }: { children: React.ReactNode }) {
  return <div role="status" className="rounded-md border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900 dark:border-amber-800 dark:bg-amber-950 dark:text-amber-200">{children}</div>;
}

function ReasonFields({ reason, setReason, notes, setNotes, label }: { reason: string; setReason: (v: string) => void; notes: string; setNotes: (v: string) => void; label: string }) {
  return (
    <div className="space-y-3">
      <Field label={label} htmlFor="outcome-reason">
        <Select id="outcome-reason" className="h-12 text-base" value={reason} onChange={(e) => setReason(e.target.value)}>
          <option value="">Select a reason…</option>
          {FAILURE_REASONS.map((r) => <option key={r.value} value={r.value}>{r.label}</option>)}
        </Select>
      </Field>
      <Field label={reason === 'OTHER' ? 'Note (required for Other)' : 'Note (optional)'} htmlFor="outcome-notes">
        <textarea
          id="outcome-notes" rows={2} value={notes} maxLength={500} onChange={(e) => setNotes(e.target.value)}
          className="flex w-full rounded-md border border-input bg-background px-3 py-2 text-base shadow-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
        />
      </Field>
    </div>
  );
}

function ChooseStep({ loading, ready, nothingLeft, failed, onFull, onPartial, onCancel, onRetry }: {
  loading: boolean; ready: boolean; nothingLeft: boolean; failed: boolean;
  onFull: () => void; onPartial: () => void; onCancel: () => void; onRetry: () => void;
}) {
  if (loading) return <p className="text-sm text-muted-foreground">Loading products…</p>;
  if (failed) return <Button variant="outline" className="h-11" onClick={onRetry}>Try again</Button>;
  if (nothingLeft) return <Guidance>Nothing is left to deliver for this order on this trip. The office will follow up on any remaining quantity.</Guidance>;
  const options = [
    { label: 'Full Delivery', hint: 'Customer accepted everything on this delivery', icon: PackageCheck, onClick: onFull, id: 'choose-full' },
    { label: 'Partial Delivery', hint: 'Customer accepted only part of it', icon: PackageMinus, onClick: onPartial, id: 'choose-partial' },
    { label: 'Cancel Delivery', hint: 'Nothing delivered on this attempt', icon: PackageX, onClick: onCancel, id: 'choose-cancel' },
  ];

  return (
    <div className="space-y-3">
      {options.map((o) => (
        <button key={o.label} type="button" disabled={!ready} onClick={o.onClick} data-testid={o.id}
          className="flex min-h-20 w-full items-center gap-3 rounded-lg border-2 border-border bg-card px-4 py-3 text-left transition-colors hover:border-primary disabled:opacity-50">
          <o.icon className={cn('size-7 shrink-0', o.label === 'Cancel Delivery' ? 'text-destructive' : 'text-primary')} />
          <span>
            <span className="block text-base font-semibold">{o.label}</span>
            <span className="block text-sm text-muted-foreground">{o.hint}</span>
          </span>
        </button>
      ))}
      <p className="text-xs text-muted-foreground">Nothing is saved until you confirm on the last screen.</p>
    </div>
  );
}

function ProductList({ title, rows }: { title: string; rows: Array<{ name: string; qty: string; value?: string }> }) {
  if (rows.length === 0) return null;

  return (
    <div>
      <p className="mb-1 text-xs font-semibold uppercase tracking-wide text-muted-foreground">{title}</p>
      <ul className="divide-y divide-border rounded-lg border border-border">
        {rows.map((r, i) => (
          <li key={i} className="flex items-start justify-between gap-3 px-3 py-2 text-sm">
            <span className="min-w-0">{r.name}</span>
            <span className="shrink-0 text-right font-medium tabular">{r.qty}{r.value && <span className="block text-xs font-normal text-muted-foreground">{r.value}</span>}</span>
          </li>
        ))}
      </ul>
    </div>
  );
}

/** Server figures for the chosen quantities. Unaccepted value is shown separately and never as a reduced balance. */
function SummaryStep({ quote, reason }: { quote: DeliveryQuote; reason: string }) {
  const m = quote.money;
  const accepted = quote.lines.filter((l) => l.acceptedQty > 0);
  const notAccepted = quote.lines.filter((l) => l.unacceptedQty > 0);

  return (
    <div className="space-y-4" data-testid="delivery-summary">
      <div className="rounded-lg border border-border p-3 text-sm">
        <p className="font-semibold">{quote.retailer.name}</p>
        <p className="text-muted-foreground">{quote.orderNumber}{m.invoiceNumber ? ` · Invoice ${m.invoiceNumber}` : ''}</p>
        {quote.outcome === 'PARTIAL' && <p className="mt-1">Reason: <strong>{reasonLabel(reason)}</strong></p>}
      </div>

      <div>
        <p className="mb-1 text-xs font-semibold uppercase tracking-wide text-muted-foreground">Accepted now</p>
        <ul className="space-y-2">
          {accepted.map((l) => (
            <li key={l.orderItemId} className="rounded-lg border border-border p-3 text-sm">
              <div className="flex items-start justify-between gap-3">
                <span className="min-w-0 font-medium">{l.productName}</span>
                <span className="shrink-0 font-semibold tabular">{money(l.acceptedValue)}</span>
              </div>
              <p className="mt-0.5 text-xs text-muted-foreground">
                {formatQty(l.acceptedQty)} {l.unit} × {money(l.unitPrice)}
                {l.discountPercent > 0 ? ` · ${l.discountPercent}% off` : ''} · GST {l.taxRate}%
                {l.previouslyDeliveredQty > 0 ? ` · ${formatQty(l.previouslyDeliveredQty)} delivered before` : ''}
              </p>
            </li>
          ))}
        </ul>
      </div>

      {notAccepted.length > 0 && (
        <ProductList
          title="Not accepted this attempt (goes back to the godown)"
          rows={notAccepted.map((l) => ({ name: l.productName, qty: `${formatQty(l.unacceptedQty)} ${l.unit}`, value: money(l.unacceptedValue) }))}
        />
      )}

      <dl className="space-y-1.5 rounded-lg border border-border bg-muted/30 p-3 text-sm">
        <Row label="Value accepted now" value={money(quote.totals.acceptedValue)} strong />
        {quote.totals.unacceptedValue > 0 && <Row label="Value not accepted this attempt" value={money(quote.totals.unacceptedValue)} />}
        {m.paymentsReceived > 0 && <Row label="Already paid on this order" value={money(m.moneyRetained)} />}
        {m.creditNotesIssued > 0 && <Row label="Credit notes issued" value={money(m.creditNotesIssued)} />}
        {m.pendingCheques > 0 && <Row label="Cheques waiting to clear" value={money(m.pendingCheques)} />}
        <div className="border-t border-border pt-1.5"><Row label="Due now for goods delivered" value={money(m.collectibleNow)} strong /></div>
        <Row label={`Invoice balance${m.invoiceNumber ? ` (${m.invoiceNumber})` : ''}`} value={money(m.invoiceOutstanding)} />
      </dl>
      {m.notYetDeliveredValue > 0 && (
        <p className="text-xs text-muted-foreground">
          The invoice balance still includes {money(m.notYetDeliveredValue)} for goods not delivered. It is not reduced here — the
          office either redelivers them or issues a credit note.
        </p>
      )}
      {m.refundDue > 0 && <Guidance>Money received is more than this invoice. The office will handle the difference — do not pay anything back.</Guidance>}
    </div>
  );
}

function Row({ label, value, strong }: { label: string; value: string; strong?: boolean }) {
  return (
    <div className="flex items-start justify-between gap-3">
      <dt className="text-muted-foreground">{label}</dt>
      <dd className={cn('text-right tabular', strong && 'font-semibold text-foreground')}>{value}</dd>
    </div>
  );
}

function ReviewStep({ quote, outcome, reason, notes, method, collected, reference, chequeBank, chequeDate, responsibleName, proof }: {
  quote: DeliveryQuote; outcome: DeliveryOutcome; reason: string; notes: string; method: CollectionMethod; collected: number;
  reference: string; chequeBank: string; chequeDate: string; responsibleName: string | null;
  proof: { photos: number; photoException: boolean; signature: boolean; signatureException: boolean; recipientName: string };
}) {
  const m = quote.money;
  const outstandingAfter = method === 'CASH' || method === 'UPI' ? Math.round((m.invoiceOutstanding - collected) * 100) / 100 : m.invoiceOutstanding;

  return (
    <div className="space-y-4" data-testid="delivery-review">
      <div className="flex items-center gap-2">
        <ClipboardList className="size-5 text-primary" />
        <Badge tone={outcome === 'FULL' ? 'success' : 'warning'} className="text-sm">{OUTCOME_LABEL[outcome]}</Badge>
      </div>
      <ProductList
        title="Accepted"
        rows={quote.lines.filter((l) => l.acceptedQty > 0).map((l) => ({ name: l.productName, qty: `${formatQty(l.acceptedQty)} ${l.unit}`, value: money(l.acceptedValue) }))}
      />
      <ProductList
        title="Not accepted this attempt"
        rows={quote.lines.filter((l) => l.unacceptedQty > 0).map((l) => ({ name: l.productName, qty: `${formatQty(l.unacceptedQty)} ${l.unit}`, value: money(l.unacceptedValue) }))}
      />
      {outcome === 'PARTIAL' && <p className="text-sm">Reason: <strong>{reasonLabel(reason)}</strong>{notes.trim() ? ` — ${notes.trim()}` : ''}</p>}

      <dl className="space-y-1.5 rounded-lg border border-border bg-muted/30 p-3 text-sm">
        <Row label="Value accepted now" value={money(quote.totals.acceptedValue)} />
        <Row label="Due now" value={money(m.collectibleNow)} />
        <Row label="Payment" value={method === 'BALANCE' ? 'Balance — nothing collected' : `${method === 'UPI' ? 'UPI' : method === 'CASH' ? 'Cash' : 'Cheque'} ${money(collected)}`} strong />
        {method === 'UPI' && reference.trim() && <Row label="UPI reference" value={reference.trim()} />}
        {method === 'CHEQUE' && <Row label="Cheque" value={`No. ${reference.trim()} · ${chequeBank.trim()} · ${chequeDate}`} />}
        <Row label="Payment responsible person" value={responsibleName ?? '—'} />
        <div className="border-t border-border pt-1.5">
          <Row label={method === 'CHEQUE' ? 'Invoice balance (until the cheque clears)' : 'Invoice balance after this'} value={money(outstandingAfter)} strong />
        </div>
      </dl>
      <p className="text-xs text-muted-foreground">
        Proof: {proof.photos > 0 ? `${proof.photos} photo(s)` : proof.photoException ? 'no photo (reason given)' : 'no photo'} ·{' '}
        {proof.signature ? 'signed' : proof.signatureException ? 'not signed (reason given)' : 'not signed'}
        {proof.recipientName.trim() ? ` · received by ${proof.recipientName.trim()}` : ''}
      </p>
    </div>
  );
}

function DoneStep({ outcome, result, podPending, photoFailed }: { outcome: DeliveryOutcome | null; result: DeliveryCompletionResult | null; podPending: boolean; photoFailed: boolean }) {
  const c = result?.collection ?? null;

  return (
    <div className="space-y-3 text-sm" data-testid="delivery-done">
      <div className="flex items-center gap-2 text-base font-semibold">
        <CheckCircle2 className="size-6 text-success" />
        {outcome === 'CANCELLED' ? 'Delivery attempt cancelled' : outcome === 'PARTIAL' ? 'Partial delivery saved' : 'Delivery saved'}
      </div>
      {outcome === 'CANCELLED' && <p>Nothing was marked delivered. The goods go back to the godown and the office will follow up. The order is not cancelled.</p>}
      {c && (
        <dl className="space-y-1.5 rounded-lg border border-border bg-muted/30 p-3">
          <Row label="Payment" value={c.method === 'BALANCE' ? 'Balance — nothing collected' : `${c.method} ${money(c.amount)}`} strong />
          {c.responsiblePersonName && <Row label="Payment responsible person" value={c.responsiblePersonName} />}
          {c.status === 'CHEQUE_PENDING' && <Row label="Cheque" value="Waiting for the office to confirm it cleared" />}
          <Row label="Invoice balance now" value={money(c.invoiceOutstandingAfter)} />
        </dl>
      )}
      {podPending && <p>Photo/signature are still uploading — you can finish that later from the route.</p>}
      {photoFailed && <p className="text-destructive">The photo could not be uploaded, but the cancellation was saved.</p>}
    </div>
  );
}

/** One short success message once the sheet closes (never while it is open, so it cannot cover the sheet's buttons). */
function announceCompletion(outcome: DeliveryOutcome | null) {
  toast.success(outcome === 'CANCELLED' ? 'Delivery attempt cancelled.' : outcome === 'PARTIAL' ? 'Partial delivery saved.' : 'Delivery saved.');
}
