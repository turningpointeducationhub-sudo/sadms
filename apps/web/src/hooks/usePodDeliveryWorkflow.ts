import * as React from 'react';
import axios from 'axios';
import { apiPost, parseApiError } from '@/lib/api';
import { finalizePodEvidence, resolveDeliveredEventId, stagePodEvidence } from '@/lib/podEvidenceApi';
import { clearPodRecovery, savePodRecovery } from '@/lib/podRecovery';
import type {
  CompletionItemPayload, CompletionPaymentPayload, DeliveryActionResult, DeliveryCompletionResult, DeliveryItemProgress,
  DeliveryOutcome, DeliveryProgress,
} from '@/types/driverPortal';
import type { PodEvidenceType } from '@/types/podEvidence';

/**
 * Proof of Delivery upload orchestration — Vehicle Planning Phase 6E2.
 *
 * A small, testable module, not networking logic embedded in the page —
 * this hook owns the entire "capture → deliver once → exact eventId →
 * stage/finalize evidence → refetch" sequence and every recovery path
 * around it, so DriverPlanDetailPage/OrderDeliveryRow only ever render
 * whatever `phase` this hook reports.
 *
 * ---------------------------------------------------------------------
 * Why staging happens AFTER Delivered, not before
 *
 * The deployed Phase 6E1 API requires an EXACT `deliveryEventId` at stage
 * time (POdEvidenceService::stage()'s own signature) — there is no
 * "stage first, link later" contract to call into. That makes the only
 * actually-possible sequence: capture → deliver (existing, unmodified,
 * exactly-once) → read the exact eventId the server just committed →
 * stage/finalize evidence against THAT id → refetch. No protected write
 * method is touched to make this true; it is simply the shape of the API
 * as deployed.
 *
 * ---------------------------------------------------------------------
 * Exact event identity, never guessed
 *
 * `eventId` comes from exactly one of two places, both server-verified:
 *   1. The Delivered response's own `eventId` field, when non-null (the
 *      common case — this exact request's own committed row, or an
 *      exact idempotency-key replay match).
 *   2. resolveDeliveredEventId() (GET .../delivered-event) when the
 *      response reported `eventId: null` — safe ONLY because the server
 *      asserts at most one DELIVERED row can ever exist for an order and
 *      fails loudly rather than guessing if that is ever violated.
 * This hook never falls back to "the latest event" or any client-side
 * substitute for either of those two.
 *
 * ---------------------------------------------------------------------
 * Delivery idempotency, preserved
 *
 * One idempotency key is generated the first time `confirmDelivery()` is
 * called after a `reset()`, and is REUSED for every retry of that same
 * deliberate action (`retryDeliver()`), exactly like the pre-existing
 * `deliverKeyRef` pattern in DriverPlanDetailPage.tsx — never regenerated
 * on retry, and Delivered is never called again once the server has
 * already confirmed success (`hasConfirmedDelivery` below guards this:
 * every entry point that might otherwise re-deliver routes through
 * `runEvidencePipeline()` instead once that flag is set).
 */

export type PodWorkflowPhase =
  | 'idle'
  | 'delivering'
  | 'delivery_ambiguous'
  | 'delivery_failed'
  | 'attaching_evidence'
  | 'pod_pending'
  | 'completed';

export type EvidenceItemStatus = 'pending' | 'staging' | 'staged' | 'finalizing' | 'attached' | 'error';

export interface EvidenceItemInput {
  localId: string;
  evidenceType: PodEvidenceType;
  file: File | Blob;
  filename: string;
}

export interface EvidenceItemState {
  localId: string;
  evidenceType: PodEvidenceType;
  uploadToken: string;
  evidenceId: string | null;
  status: EvidenceItemStatus;
  error: string | null;
}

/**
 * Vehicle Planning Phase 6E3A — structured POD evidence exceptions,
 * replacing the Phase 6E2 convention of folding "I could not capture a
 * delivery photo"/"Recipient unable to sign" into a magic-string-prefixed
 * line inside `notes`. `notes` now carries only the Driver's own free-text
 * delivery notes, exactly as its name always implied.
 */
export interface DeliveryExceptionInput {
  photoExceptionFlag: boolean;
  photoExceptionReason: string | null;
  signatureExceptionFlag: boolean;
  signatureExceptionReason: string | null;
}

/**
 * Vehicle Planning Phase 7D — one order_item's outcome for THIS delivery
 * attempt, exactly the shape DriverPortalService::assertAndNormalizeItemsPayload()
 * expects. `deliveredQty`/`rejectedQty` are already-normalized numeric
 * strings (never a raw, un-normalized user-typed string) — normalization
 * happens once, in the dialog, before this object is ever frozen here.
 */
export interface DeliveryItemPayload {
  orderItemId: string;
  deliveredQty: string;
  rejectedQty: string;
  reason: string | null;
}

/**
 * P21 — the Delivered screen's confirmed review (Full / Partial Delivery + payment choice). When present, the delivery
 * is sent to POST .../complete-delivery (quantities + payment in one server transaction) instead of .../delivered.
 * Frozen with the rest of the payload, so a retry resends exactly what the driver confirmed.
 */
export interface CompletionInput {
  outcome: Exclude<DeliveryOutcome, 'CANCELLED'>;
  reason: string | null;
  items: CompletionItemPayload[];
  payment: CompletionPaymentPayload;
  reviewedCollectibleAmount: string;
}

export interface ConfirmDeliveryInput {
  recipientName: string | null;
  notes: string | null;
  exceptions: DeliveryExceptionInput;
  evidence: EvidenceItemInput[];
  /**
   * Vehicle Planning Phase 7D — always sent (the new Driver UI never uses
   * the legacy whole-order contract). Frozen alongside recipientName/
   * notes/exceptions the same way, in `lastPayloadRef` below: a retry of
   * an ambiguous/failed delivery attempt reuses this EXACT array, never
   * recomputed from possibly-changed dialog state.
   */
  items: DeliveryItemPayload[];
  completion?: CompletionInput;
}

type FrozenPayload = { recipientName: string | null; notes: string | null; exceptions: DeliveryExceptionInput; items: DeliveryItemPayload[]; completion?: CompletionInput };

function newToken(): string {
  return crypto.randomUUID();
}

/** No response at all (timeout, dropped connection) — genuinely ambiguous, distinct from a clear server rejection. */
function isAmbiguousNetworkError(error: unknown): boolean {
  return axios.isAxiosError(error) && (error.code === 'ECONNABORTED' || !error.response);
}

export function usePodDeliveryWorkflow(planId: string, orderId: string, onDeliverySuccess: () => Promise<void> | void) {
  const [phase, setPhase] = React.useState<PodWorkflowPhase>('idle');
  const [items, setItems] = React.useState<Record<string, EvidenceItemState>>({});
  const [errorMessage, setErrorMessage] = React.useState<string | null>(null);
  // Vehicle Planning Phase 7D — the last successful Delivered response's
  // quantity-aware fields, for the page to pick its success message from
  // (deliveryProgress) and to show immediately (deliveryItems) without
  // waiting on a refetch. Never invented client-side — set only from a
  // real server response, cleared on reset().
  const [deliveryProgress, setDeliveryProgress] = React.useState<DeliveryProgress | null>(null);
  const [orderStatus, setOrderStatus] = React.useState<string | null>(null);
  const [deliveryItems, setDeliveryItems] = React.useState<DeliveryItemProgress[] | null>(null);

  const idempotencyKeyRef = React.useRef<string | null>(null);
  const lastPayloadRef = React.useRef<FrozenPayload | null>(null);
  // P21 — the complete-delivery response (outcome + payment choice), for the confirmation screen.
  const [completionResult, setCompletionResult] = React.useState<DeliveryCompletionResult | null>(null);
  const eventIdRef = React.useRef<string | null>(null);
  const hasConfirmedDeliveryRef = React.useRef(false);
  // Evidence carried across retries by localId — the actual File/Blob, kept
  // only in memory for the life of this hook instance (never persisted;
  // see podRecovery.ts's own doc comment on why that is correct, not a gap).
  const evidenceFilesRef = React.useRef<Record<string, EvidenceItemInput>>({});

  function reset() {
    idempotencyKeyRef.current = null;
    lastPayloadRef.current = null;
    eventIdRef.current = null;
    hasConfirmedDeliveryRef.current = false;
    evidenceFilesRef.current = {};
    setItems({});
    setErrorMessage(null);
    setPhase('idle');
    setDeliveryProgress(null);
    setOrderStatus(null);
    setDeliveryItems(null);
    setCompletionResult(null);
  }

  /** Stage (if needed) then finalize one evidence item — retry-safe: an already-staged/attached item is never re-staged. */
  async function processItem(eventId: string, item: EvidenceItemInput, current: EvidenceItemState | undefined): Promise<EvidenceItemState> {
    const uploadToken = current?.uploadToken ?? newToken();
    let evidenceId = current?.evidenceId ?? null;

    try {
      if (current?.status !== 'attached') {
        if (evidenceId === null) {
          setItems((prev) => ({ ...prev, [item.localId]: { localId: item.localId, evidenceType: item.evidenceType, uploadToken, evidenceId: null, status: 'staging', error: null } }));
          const staged = await stagePodEvidence(planId, orderId, eventId, item.evidenceType, uploadToken, item.file, item.filename);
          evidenceId = staged.evidenceId;

          if (staged.status === 'ATTACHED') {
            const done: EvidenceItemState = { localId: item.localId, evidenceType: item.evidenceType, uploadToken, evidenceId, status: 'attached', error: null };
            setItems((prev) => ({ ...prev, [item.localId]: done }));

            return done;
          }
        }

        setItems((prev) => ({ ...prev, [item.localId]: { localId: item.localId, evidenceType: item.evidenceType, uploadToken, evidenceId, status: 'finalizing', error: null } }));
        await finalizePodEvidence(evidenceId);
      }

      const done: EvidenceItemState = { localId: item.localId, evidenceType: item.evidenceType, uploadToken, evidenceId, status: 'attached', error: null };
      setItems((prev) => ({ ...prev, [item.localId]: done }));

      return done;
    } catch (error) {
      const failed: EvidenceItemState = {
        localId: item.localId, evidenceType: item.evidenceType, uploadToken, evidenceId,
        status: 'error', error: parseApiError(error).message,
      };
      setItems((prev) => ({ ...prev, [item.localId]: failed }));

      return failed;
    }
  }

  /** Runs (or resumes) staging/finalizing for every not-yet-attached tracked evidence item. Never calls Delivered. */
  async function runEvidencePipeline(eventIdInput: string | null) {
    setPhase('attaching_evidence');
    setErrorMessage(null);

    let eventId = eventIdInput;
    if (eventId === null) {
      try {
        eventId = await resolveDeliveredEventId(planId, orderId);
        eventIdRef.current = eventId;
      } catch (error) {
        setPhase('pod_pending');
        setErrorMessage(
          'Delivery was recorded, but we could not confirm exactly which delivery to attach evidence to. '
          + 'Please try again — this never guesses, so it will only proceed once it is certain. ('
          + parseApiError(error).message + ')',
        );

        return;
      }
    }

    savePodRecovery({ planId, orderId, eventType: 'DELIVERED', eventId, savedAt: new Date().toISOString() });

    const pending = Object.values(evidenceFilesRef.current);
    const results = await Promise.all(pending.map((item) => processItem(eventId!, item, items[item.localId])));

    const anyFailed = results.some((r) => r.status === 'error');
    if (anyFailed) {
      setPhase('pod_pending');
      setErrorMessage('Delivery recorded — some evidence could not be attached. You can retry without re-delivering.');

      return;
    }

    clearPodRecovery(orderId);
    setPhase('completed');
    await onDeliverySuccess();
  }

  async function deliverOnce(payload: FrozenPayload) {
    idempotencyKeyRef.current ??= newToken();
    lastPayloadRef.current = payload;
    setPhase('delivering');
    setErrorMessage(null);

    try {
      const result = payload.completion
        ? await apiPost<DeliveryCompletionResult>(`/driver/vehicle-plans/${planId}/orders/${orderId}/complete-delivery`, {
          idempotencyKey: idempotencyKeyRef.current,
          outcome: payload.completion.outcome,
          reason: payload.completion.reason,
          notes: payload.notes,
          recipientName: payload.recipientName,
          items: payload.completion.items,
          payment: payload.completion.payment,
          reviewedCollectibleAmount: payload.completion.reviewedCollectibleAmount,
          photoExceptionFlag: payload.exceptions.photoExceptionFlag,
          photoExceptionReason: payload.exceptions.photoExceptionReason,
          signatureExceptionFlag: payload.exceptions.signatureExceptionFlag,
          signatureExceptionReason: payload.exceptions.signatureExceptionReason,
        })
        : await apiPost<DeliveryActionResult>(`/driver/vehicle-plans/${planId}/orders/${orderId}/delivered`, {
        idempotencyKey: idempotencyKeyRef.current,
        recipientName: payload.recipientName,
        notes: payload.notes,
        // Vehicle Planning Phase 6E3A — always sent explicitly (never
        // omitted), including when both are false/null: the idempotency
        // fingerprint is built server-side from this exact request body
        // (DriverPortalService::attemptDeliverOrder()'s own
        // `buildFingerprint(['action'=>..., 'orderId'=>...] + $payload)`),
        // so a key reused with a genuinely different exception declaration
        // must always resolve to a different fingerprint, never an
        // accidentally-identical one from an omitted key.
        photoExceptionFlag: payload.exceptions.photoExceptionFlag,
        photoExceptionReason: payload.exceptions.photoExceptionReason,
        signatureExceptionFlag: payload.exceptions.signatureExceptionFlag,
        signatureExceptionReason: payload.exceptions.signatureExceptionReason,
        // Vehicle Planning Phase 7D — always present (the frozen,
        // already-normalized items this attempt committed to). Sending
        // the exact same array on every retry of this same attempt is
        // what keeps the server-side idempotency fingerprint stable.
        items: payload.items,
      });

      hasConfirmedDeliveryRef.current = true;
      eventIdRef.current = result.eventId;
      if (payload.completion) setCompletionResult(result as DeliveryCompletionResult);
      setDeliveryProgress(result.deliveryProgress ?? null);
      setOrderStatus(result.status);
      setDeliveryItems(result.items ?? null);
      await runEvidencePipeline(result.eventId);
    } catch (error) {
      if (isAmbiguousNetworkError(error)) {
        setPhase('delivery_ambiguous');
        setErrorMessage('We could not confirm whether the delivery was recorded. Please check your connection and try again — this will never record it twice.');
      } else {
        setPhase('delivery_failed');
        setErrorMessage(parseApiError(error).message);
      }
    }
  }

  async function confirmDelivery(input: ConfirmDeliveryInput) {
    if (phase === 'delivering' || phase === 'attaching_evidence') return; // duplicate-submission guard

    evidenceFilesRef.current = Object.fromEntries(input.evidence.map((e) => [e.localId, e]));

    // Never re-deliver once the server has already confirmed success —
    // resume the evidence pipeline directly instead.
    if (hasConfirmedDeliveryRef.current) {
      await runEvidencePipeline(eventIdRef.current);

      return;
    }

    await deliverOnce({ recipientName: input.recipientName, notes: input.notes, exceptions: input.exceptions, items: input.items, completion: input.completion });
  }

  /** Ambiguous-timeout / clear-failure recovery — the SAME cached key and payload, never a new one. */
  async function retryDeliver() {
    if (hasConfirmedDeliveryRef.current) {
      await runEvidencePipeline(eventIdRef.current);

      return;
    }
    if (!lastPayloadRef.current) return;
    await deliverOnce(lastPayloadRef.current);
  }

  /** POD-pending recovery — resumes staging/finalizing only; never touches Delivered. */
  async function retryPod() {
    if (!hasConfirmedDeliveryRef.current) return;
    await runEvidencePipeline(eventIdRef.current);
  }

  /**
   * Resumes a POD-pending state discovered via session-scoped recovery
   * metadata (a refresh/navigate-away, not a fresh dialog) — never used to
   * skip a real Delivered call; only ever primed with an eventId already
   * confirmed by an EARLIER successful response in this browser session.
   * Evidence itself (File/Blob objects) cannot survive a real reload, so
   * the caller must re-capture it before retryPod() can complete anything.
   */
  function resumeFromRecovery(recoveredEventId: string) {
    hasConfirmedDeliveryRef.current = true;
    eventIdRef.current = recoveredEventId;
    setPhase('pod_pending');
    setErrorMessage('Delivery was already recorded. Please re-capture the photo/signature to finish attaching evidence.');
  }

  return {
    phase,
    items,
    errorMessage,
    // Vehicle Planning Phase 7D — from the last successful Delivered
    // response only; null until then and after reset().
    deliveryProgress,
    orderStatus,
    deliveryItems,
    completionResult,
    confirmDelivery,
    retryDeliver,
    retryPod,
    resumeFromRecovery,
    reset,
  };
}
