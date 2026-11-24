import { formatNumber } from '@sfa/shared';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { ClipboardList, ExternalLink } from 'lucide-react';
import * as React from 'react';
import { useNavigate } from 'react-router-dom';
import { toast } from 'sonner';
import { Badge, Button, Card, CardContent, CardHeader, CardTitle, EmptyState, ErrorState, Input, LoadingBlock, Select } from '@/components/ui';
import { Dialog, DialogBody, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { PodEvidenceViewer } from '@/components/vehiclePlans/PodEvidenceViewer';
import { apiGet, apiPost, parseApiError } from '@/lib/api';
import type { DeliveryProgress, DeliveryReconciliation, ResolutionState, ReturnDisposition } from '@/types/deliveryReconciliation';

/**
 * Order Detail — Delivery Reconciliation — Vehicle Planning Phase 7E1,
 * extended by Phase 7E3G with the Release Remaining for Re-planning action
 * and the release/active-re-plan state display.
 *
 * Admin-only (the parent page gates rendering this at all, mirroring
 * ProofOfDeliverySection's own `isAdmin` check) — the release button below
 * relies entirely on that existing gate, adding no redundant role check of
 * its own. POD is shown by reusing PodEvidenceViewer completely unmodified,
 * in its existing order-scoped mode — that viewer already resolves every
 * attempt's own evidence by exact delivery_event_id (no "latest POD"
 * guessing), so this component never duplicates that lookup; every attempt
 * row's own "View POD" button just opens the same shared viewer.
 *
 * Vehicle Planning Phase 7E3G — release button visibility and the released/
 * re-planned displays are ALL derived from the reconciliation API's own
 * activeVehiclePlanId/Number/Status + releasedForReplanAt/releaseReason/
 * releasedByUserName/releasedFromPlanNumber fields; no separate
 * "alreadyReleased"/"hasActiveReplan" flag is ever computed or trusted —
 * see the field-level doc comments on DeliveryReconciliation for why one
 * field triple naturally represents both "the plan to release from" and,
 * later, "the plan this order was re-planned into."
 */

const PROGRESS_TONE: Record<DeliveryProgress, 'neutral' | 'warning' | 'success'> = {
  NONE: 'neutral',
  PENDING: 'warning',
  PARTIAL: 'warning',
  FULL: 'success',
};

const RESOLUTION_TONE: Record<ResolutionState, 'neutral' | 'warning' | 'success' | 'danger'> = {
  OPEN: 'neutral',
  PARTIAL: 'warning',
  FULLY_DELIVERED: 'success',
  CLOSED_WITH_SHORTFALL: 'danger',
};

const EVENT_TONE: Record<string, 'neutral' | 'success' | 'danger' | 'warning'> = {
  ARRIVED: 'neutral',
  DELIVERED: 'success',
  FAILED: 'danger',
  SKIPPED: 'warning',
};

const RETURN_STATUS_LABEL: Record<string, string> = {
  NONE: '—',
  PENDING_RETURN: 'Pending return',
  RETURN_CONFIRMED: 'Return confirmed',
  WRITTEN_OFF: 'Written off',
};

/** Vehicle Planning Phase 7F3 — dialog select option labels for the two disposition values Receive Rejected Return accepts. */
const DISPOSITION_LABEL: Record<ReturnDisposition, string> = {
  RESTOCK: 'Restock',
  DAMAGED_RECEIVED: 'Damaged (held)',
  WRITTEN_OFF: 'Write Off',
};

/** Vehicle Planning Phase 7F3 — helper copy shown once a disposition is chosen for a row, per the audit's own recommended wording. */
const DISPOSITION_HELP: Record<ReturnDisposition, string> = {
  RESTOCK: 'Goods received in sellable condition; added back to stock.',
  DAMAGED_RECEIVED: 'Physically received but damaged; held outside saleable stock awaiting a decision.',
  WRITTEN_OFF: 'Goods not sellable; stock is not increased.',
};

/** Vehicle Planning Phase 7F3 — Rejected Return History disposition badge label, distinct from DISPOSITION_LABEL's dialog-select wording (history is past-tense, the dialog is an instruction). */
const DISPOSITION_HISTORY_LABEL: Record<ReturnDisposition, string> = {
  RESTOCK: 'Restocked',
  DAMAGED_RECEIVED: 'Damaged — held',
  WRITTEN_OFF: 'Written Off',
};

function formatDateTime(value: string): string {
  return new Date(value).toLocaleString('en-IN', { day: '2-digit', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' });
}

/** Vehicle Planning Phase 7E3G — one request idempotency key per user submit attempt, never regenerated on a same-session retry. See openRelease()'s own call site below for exactly when a fresh one is drawn. */
function newReleaseIdempotencyKey(): string {
  return crypto.randomUUID();
}

/**
 * Vehicle Planning Phase 7E5 — Close Remaining Quantity's own idempotency
 * draft/attempt state machine (deliberately distinct from the 7E3G release
 * dialog's simpler "one key per dialog session" rule, because a closure
 * request can be edited and resubmitted several times within one open
 * dialog):
 *
 *  - openClose() draws a fresh key and resets hasSubmittedCloseRef to false.
 *  - Every submit sets hasSubmittedCloseRef to true immediately before the
 *    mutation fires, using whatever key is currently held.
 *  - A failed attempt followed by ANOTHER submit with NO edit in between
 *    must reuse the exact same key — that is what makes the retry a true
 *    backend-level replay.
 *  - Any edit (reason, a quantity, or Close All) that happens while
 *    hasSubmittedCloseRef is true means "this is now a different draft than
 *    the one the backend already saw" — markCloseEdited() below draws
 *    exactly one new key and flips the flag back to false. Further edits
 *    before the next submit see the flag already false and change nothing,
 *    so typing does not mint a new UUID per keystroke.
 */

/**
 * P28a — same whole-unit rule as the driver's Delivered screen: BAG/PCS whole numbers, KG at most 3 decimals. The exact
 * remaining pending quantity is let through here only when that pending figure is itself fractional; the server
 * (DeliveryReturnService) additionally requires an existing fractional record on the same line, so this is never a
 * general bypass for new fractional BAG/PCS returns.
 */
function fitsUnitDecimals(raw: string, decimals: number, pendingQty: number): boolean {
  const trimmed = raw.trim();
  if (!trimmed.includes('.')) return true;
  if (Math.abs(Number(trimmed) - pendingQty) < 0.0005) return true;

  return trimmed.slice(trimmed.indexOf('.') + 1).replace(/0+$/, '').length <= decimals;
}

function isPositiveWithinRemaining(raw: string, remainingQty: number): boolean {
  const trimmed = raw.trim();
  if (trimmed === '') return false;
  const parsed = Number(trimmed);

  return Number.isFinite(parsed) && parsed > 0 && parsed <= remainingQty;
}

export function DeliveryReconciliationSection({ orderId, orderNumber }: { orderId: string; orderNumber: string }) {
  const [podOpen, setPodOpen] = React.useState(false);
  const [releaseOpen, setReleaseOpen] = React.useState(false);
  const [releaseReason, setReleaseReason] = React.useState('');
  const navigate = useNavigate();
  const queryClient = useQueryClient();

  // Vehicle Planning Phase 7E3G — drawn once when the dialog OPENS, reused
  // across a retry of the same open dialog (a failed submit followed by
  // another Confirm click must reuse this exact key, never generate a new
  // one — that is what makes the retry idempotent). A fresh key is drawn
  // only the next time the dialog is opened, after being closed/reset.
  const releaseKeyRef = React.useRef<string | null>(null);

  // Vehicle Planning Phase 7E5 — Close Remaining Quantity dialog state.
  const [closeOpen, setCloseOpen] = React.useState(false);
  const [closeReason, setCloseReason] = React.useState('');
  const [closeQtyByItem, setCloseQtyByItem] = React.useState<Record<string, string>>({});
  const closeKeyRef = React.useRef<string | null>(null);
  const hasSubmittedCloseRef = React.useRef(false);

  /**
   * Vehicle Planning Phase 7F3 — Receive Rejected Return dialog state.
   * Idempotency follows the exact same proven state machine as Close
   * Remaining Quantity above (openReturn() draws a fresh key and resets
   * hasSubmittedReturnRef; every submit reuses the current key unless a
   * payload-bearing field — qty, disposition, or reason — was edited after
   * a submit, in which case markReturnEdited() draws exactly one new key).
   * Rows are keyed by deliveryEventItemId, never orderItemId — one order
   * item can have multiple outstanding rejection events from different
   * trips, each needing its own quantity/disposition.
   */
  const [returnOpen, setReturnOpen] = React.useState(false);
  const [returnReason, setReturnReason] = React.useState('');
  const [returnQtyByEvent, setReturnQtyByEvent] = React.useState<Record<string, string>>({});
  const [returnDispositionByEvent, setReturnDispositionByEvent] = React.useState<Record<string, ReturnDisposition | ''>>({});
  const returnKeyRef = React.useRef<string | null>(null);
  const hasSubmittedReturnRef = React.useRef(false);

  // Vehicle Planning Phase 7F3 — Rejected Return History per-row "Details"
  // expand toggle (reconsumedQty/unconsumedQty), purely local display state.
  const [expandedReturnHistoryIds, setExpandedReturnHistoryIds] = React.useState<Set<string>>(new Set());

  const query = useQuery({
    queryKey: ['delivery-reconciliation', orderId],
    queryFn: () => apiGet<DeliveryReconciliation>(`/orders/${orderId}/delivery-reconciliation`),
    // The currently-deployed production backend predates the 7E4/7F1/7F3/7E3G
    // fields below and omits them from the response entirely (not null — the
    // key is simply absent) rather than sending empty/null values as this type
    // documents. Normalize here, at the single point data enters the
    // component, so every downstream read below can keep assuming the fields
    // this type declares are always present. Once the matching backend is
    // deployed, real values pass through this unchanged.
    //
    // Defaulting alone is not a capability signal: several of the *action*
    // gates below (canRelease/canClose/canReceiveReturn) combine one of
    // these normalized fields with other fields the OLDER backend already
    // sends today (remainingQtyTotal, orderStatus, dataInconsistencies,
    // items[].unresolvedPendingReturnQty), so an ordinary, currently-live
    // order can satisfy them even against a backend that has never heard of
    // release/close/return. supportsRelease/supportsClose/supportsReturn
    // are computed from hasOwnProperty on the RAW, pre-normalization
    // response — the only way to tell "backend doesn't have this feature"
    // apart from "backend has it and the value happens to be empty" — and
    // gate those three actions below so unreleased UI never becomes
    // reachable against the older contract.
    select: (raw): DeliveryReconciliation & {
      supportsRelease: boolean;
      supportsClose: boolean;
      supportsReturn: boolean;
    } => ({
      ...raw,
      closures: raw.closures ?? [],
      returnHistory: raw.returnHistory ?? [],
      returnDataInconsistencies: raw.returnDataInconsistencies ?? [],
      activeVehiclePlanId: raw.activeVehiclePlanId ?? null,
      activeVehiclePlanNumber: raw.activeVehiclePlanNumber ?? null,
      activeVehiclePlanStatus: raw.activeVehiclePlanStatus ?? null,
      releasedForReplanAt: raw.releasedForReplanAt ?? null,
      releaseReason: raw.releaseReason ?? null,
      releasedByUserName: raw.releasedByUserName ?? null,
      releasedFromPlanNumber: raw.releasedFromPlanNumber ?? null,
      // Key presence (the 7G3 rule) is still required. Phase 7 staged release
      // adds a second, stricter condition: when the backend reports a
      // capability map, the action's own capability must ALSO be true. A
      // response with no map (older backend) behaves exactly as before.
      supportsRelease: Object.prototype.hasOwnProperty.call(raw, 'activeVehiclePlanId')
        && (raw.capabilities === undefined || raw.capabilities.releaseForReplan === true),
      supportsClose: Object.prototype.hasOwnProperty.call(raw, 'closures')
        && (raw.capabilities === undefined || raw.capabilities.closeRemaining === true),
      supportsReturn: Object.prototype.hasOwnProperty.call(raw, 'returnHistory')
        && (raw.capabilities === undefined || raw.capabilities.receiveReturn === true),
    }),
  });

  const data = query.data;

  function openRelease() {
    releaseKeyRef.current = newReleaseIdempotencyKey();
    setReleaseReason('');
    setReleaseOpen(true);
  }

  const release = useMutation({
    mutationFn: (payload: { activeVehiclePlanId: string; reason: string; idempotencyKey: string }) =>
      apiPost(`/vehicle-plans/${payload.activeVehiclePlanId}/orders/${orderId}/release-for-replan`, {
        reason: payload.reason,
        idempotencyKey: payload.idempotencyKey,
      }),
    onSuccess: async () => {
      toast.success('Remaining quantity released for re-planning.');
      setReleaseOpen(false);
      setReleaseReason('');
      releaseKeyRef.current = null;
      // Let the refetch return authoritative state — never fabricate the
      // released/active-plan fields locally from the mutation's own
      // response shape.
      await queryClient.invalidateQueries({ queryKey: ['delivery-reconciliation', orderId] });
      await queryClient.invalidateQueries({ queryKey: ['orders', orderId] });
    },
    onError: (error) => toast.error(parseApiError(error).message),
  });

  function openClose() {
    closeKeyRef.current = crypto.randomUUID();
    hasSubmittedCloseRef.current = false;
    setCloseReason('');
    setCloseQtyByItem({});
    setCloseOpen(true);
  }

  /** See the idempotency state-machine doc comment above newReleaseIdempotencyKey(). */
  function markCloseEdited() {
    if (hasSubmittedCloseRef.current) {
      closeKeyRef.current = crypto.randomUUID();
      hasSubmittedCloseRef.current = false;
    }
  }

  function setCloseQty(orderItemId: string, value: string) {
    markCloseEdited();
    setCloseQtyByItem((prev) => ({ ...prev, [orderItemId]: value }));
  }

  function handleCloseReasonChange(value: string) {
    markCloseEdited();
    setCloseReason(value);
  }

  function fillCloseAll() {
    if (!data) return;
    markCloseEdited();
    const next: Record<string, string> = {};
    for (const item of data.items) {
      if (item.remainingQty > 0) next[item.orderItemId] = String(item.remainingQty);
    }
    setCloseQtyByItem(next);
  }

  const closeMutation = useMutation({
    mutationFn: (payload: { reason: string; items: Array<{ orderItemId: string; closeQty: string }>; idempotencyKey: string }) =>
      apiPost(`/orders/${orderId}/delivery-reconciliation/close-remaining`, payload),
    onSuccess: async () => {
      toast.success('Remaining quantity closed successfully.');
      setCloseOpen(false);
      setCloseReason('');
      setCloseQtyByItem({});
      closeKeyRef.current = null;
      hasSubmittedCloseRef.current = false;
      await queryClient.invalidateQueries({ queryKey: ['delivery-reconciliation', orderId] });
      await queryClient.invalidateQueries({ queryKey: ['orders', orderId] });
    },
    onError: async (error) => {
      toast.error(parseApiError(error).message);
      // Quantity/plan ownership may have changed concurrently — refetch so
      // the still-open dialog reflects authoritative current state (an
      // entered quantity that now exceeds the refreshed remainingQty is
      // caught by the same per-item validation used for Confirm below).
      await queryClient.invalidateQueries({ queryKey: ['delivery-reconciliation', orderId] });
    },
  });

  // Vehicle Planning Phase 7E3G — the full visibility rule. No separate
  // "alreadyReleased"/"hasActiveReplan" check: an already-released
  // membership can never be the active one (activeVehiclePlanId would be
  // null), and a membership already re-added to a new plan shows a
  // non-COMPLETED status — both cases are structurally excluded by the
  // activeVehiclePlanStatus==='COMPLETED' condition alone.
  // P26 (finding L-02) — a first-trip "Cancel Delivery" leaves the order
  // DISPATCHED with nothing delivered (resolutionState OPEN). The backend now
  // lets the office close or release such an order once its trip is
  // completed, moving it to OUT_FOR_DELIVERY as part of that action — the
  // same mirror of the backend precondition (DISPATCHED + a recorded attempt).
  const isDispatchedWithAttempt = data !== undefined
    && data.orderStatus === 'DISPATCHED'
    // P28b — or an expected return recorded at the completion of a trip that never attempted this order.
    && (data.attempts.length > 0 || (data.expectedReturns ?? []).length > 0);

  const canRelease = data !== undefined
    && data.supportsRelease
    && ((data.orderStatus === 'OUT_FOR_DELIVERY' && data.resolutionState === 'PARTIAL')
      || (isDispatchedWithAttempt && data.resolutionState === 'OPEN'))
    && data.remainingQtyTotal > 0
    && data.activeVehiclePlanId !== null
    && data.activeVehiclePlanStatus === 'COMPLETED';

  // Vehicle Planning Phase 7E5 — deliberately does NOT require
  // resolutionState==='PARTIAL': the backend closure endpoint also allows
  // closure on the released/no-active-plan path (activeVehiclePlanId ===
  // null), which is a legitimate, independent precondition set from
  // canRelease's own.
  const isFullyClosed = data !== undefined && data.resolutionState === 'CLOSED_WITH_SHORTFALL';

  const canClose = data !== undefined
    && data.supportsClose
    && (data.orderStatus === 'OUT_FOR_DELIVERY' || isDispatchedWithAttempt)
    && data.remainingQtyTotal > 0
    && (data.activeVehiclePlanId === null || data.activeVehiclePlanStatus === 'COMPLETED')
    && data.dataInconsistencies.length === 0;

  // Vehicle Planning Phase 7E5 — once the order reaches CLOSED_WITH_SHORTFALL
  // (remainingQtyTotal is necessarily 0 at that point), the release-history
  // block switches from "operational, awaiting a re-plan" framing to a
  // subdued historical one — see isReleasedHistoricalAfterClose below.
  const isReleasedAwaitingReplan = data !== undefined
    && data.releasedForReplanAt !== null
    && data.activeVehiclePlanId === null
    && data.remainingQtyTotal > 0;

  const isReleasedHistoricalAfterClose = isFullyClosed
    && data !== undefined
    && data.releasedForReplanAt !== null;

  const isActiveReplan = data !== undefined
    && data.activeVehiclePlanId !== null
    && data.releasedForReplanAt !== null
    && (data.activeVehiclePlanStatus === 'DRAFT' || data.activeVehiclePlanStatus === 'PLANNED' || data.activeVehiclePlanStatus === 'DISPATCHED');

  const reasonTrimmed = releaseReason.trim();
  const releaseReasonValid = reasonTrimmed !== '' && reasonTrimmed.length <= 500;

  const closeReasonTrimmed = closeReason.trim();
  const closeReasonValid = closeReasonTrimmed !== '' && closeReasonTrimmed.length <= 500;

  const closeActionableItems = data ? data.items.filter((item) => item.remainingQty > 0) : [];

  /** True when an entered (non-empty) quantity for this item fails validation — used to block Confirm and show an inline error, never to silently drop the value. */
  function hasInvalidCloseQty(item: { orderItemId: string; remainingQty: number }): boolean {
    const raw = closeQtyByItem[item.orderItemId] ?? '';

    return raw.trim() !== '' && !isPositiveWithinRemaining(raw, item.remainingQty);
  }

  const closeItemsPayload = closeActionableItems
    .filter((item) => isPositiveWithinRemaining(closeQtyByItem[item.orderItemId] ?? '', item.remainingQty))
    .map((item) => ({ orderItemId: item.orderItemId, closeQty: (closeQtyByItem[item.orderItemId] ?? '').trim() }));

  const closeHasInvalidEntry = closeActionableItems.some(hasInvalidCloseQty);

  const closeQtyTotal = closeItemsPayload.reduce((sum, entry) => sum + Number(entry.closeQty), 0);

  const canSubmitClose = closeItemsPayload.length > 0
    && !closeHasInvalidEntry
    && closeReasonValid
    && !closeMutation.isPending;

  // ---------------------------------------------------------------------
  // Vehicle Planning Phase 7F3 — Receive Rejected Return.
  // ---------------------------------------------------------------------

  // Order-wide total is a client-side sum of the already-authoritative,
  // already-rounded per-item figures — a single order's item count is
  // small enough that this carries no meaningful float-drift risk, and the
  // backend deliberately does not return a separate total field for this
  // (see the 7F3 pre-implementation audit's own PENDING_RETURN_TOTAL_SOURCE
  // decision).
  const pendingReturnQtyTotal = data ? data.items.reduce((sum, item) => sum + item.unresolvedPendingReturnQty, 0) : 0;

  // Deliberately independent of remainingQtyTotal/resolutionState/
  // orderStatus/activeVehiclePlanStatus — physical return is orthogonal to
  // delivery/commercial resolution (may occur after CLOSED_WITH_SHORTFALL
  // or FULLY_DELIVERED alike).
  //
  // P26 (finding G2) — the one exception: a CANCELLED order. Cancelling a
  // dispatched order already credited its full ordered quantity back to
  // stock, so the backend refuses any return against it; the button is
  // hidden to match and isCancelledWithPendingReturn explains why.
  const isCancelledWithPendingReturn = data !== undefined
    && data.orderStatus === 'CANCELLED'
    && pendingReturnQtyTotal > 0;

  const canReceiveReturn = data !== undefined
    && data.supportsReturn
    && pendingReturnQtyTotal > 0
    && !isCancelledWithPendingReturn
    && data.returnDataInconsistencies.length === 0;

  const hasReturnDataInconsistency = data !== undefined && data.returnDataInconsistencies.length > 0;

  interface ReturnEventRow {
    /** The source id: an attempt line (deliveryEventItemId) or, P28b, an expected return (tripReturnExpectationId). */
    deliveryEventItemId: string;
    sourceKind: 'ATTEMPT_LINE' | 'EXPECTATION';
    productName: string | null;
    vehiclePlanNumber: string | null;
    occurredAt: string;
    pendingReturnQty: number;
    unit: string;
    unitDecimals: number;
  }

  // Flattened from attempts[].items[] — never derived by splitting
  // item-level unresolvedPendingReturnQty across events, which would be
  // incorrect the moment more than one rejection event exists for the same
  // order item (see the 7F3 pre-implementation audit's own §57).
  const returnEventRows: ReturnEventRow[] = data
    ? data.attempts.flatMap((attempt) =>
        attempt.items
          .filter((line) => line.pendingReturnQty > 0)
          .map((line) => ({
            deliveryEventItemId: line.deliveryEventItemId,
            sourceKind: 'ATTEMPT_LINE' as ReturnEventRow['sourceKind'],
            productName: line.productName,
            vehiclePlanNumber: attempt.vehiclePlanNumber,
            occurredAt: attempt.occurredAt,
            pendingReturnQty: line.pendingReturnQty,
            unit: data.items.find((item) => item.orderItemId === line.orderItemId)?.unit ?? '',
            unitDecimals: data.items.find((item) => item.orderItemId === line.orderItemId)?.unitDecimals ?? 3,
          })),
      ).concat((data.expectedReturns ?? [])
        .filter((e) => e.pendingReturnQty > 0)
        .map((e) => {
          const item = data.items.find((i) => i.orderItemId === e.orderItemId);

          return {
            deliveryEventItemId: e.tripReturnExpectationId,
            sourceKind: 'EXPECTATION' as ReturnEventRow['sourceKind'],
            productName: item?.productName ?? null,
            vehiclePlanNumber: `${e.vehiclePlanNumber} (never attempted)`,
            occurredAt: e.recordedAt,
            pendingReturnQty: e.pendingReturnQty,
            unit: item?.unit ?? '',
            unitDecimals: item?.unitDecimals ?? 3,
          };
        }))
    : [];

  function openReturn() {
    returnKeyRef.current = crypto.randomUUID();
    hasSubmittedReturnRef.current = false;
    setReturnReason('');
    setReturnQtyByEvent({});
    setReturnDispositionByEvent({});
    setReturnOpen(true);
  }

  const returnMutation = useMutation({
    mutationFn: (payload: {
      reason: string;
      items: Array<{ deliveryEventItemId?: string; tripReturnExpectationId?: string; returnQty: string; disposition: ReturnDisposition }>;
      idempotencyKey: string;
    }) => apiPost(`/orders/${orderId}/delivery-reconciliation/returns`, payload),
    onSuccess: async () => {
      // One generic message covers RESTOCK-only, WRITTEN_OFF-only, and
      // mixed-disposition requests alike — the 7F3 audit's own explicit
      // recommendation, since a single request can legitimately contain
      // both dispositions at once.
      toast.success('Rejected return resolution saved successfully.');
      setReturnOpen(false);
      setReturnReason('');
      setReturnQtyByEvent({});
      setReturnDispositionByEvent({});
      returnKeyRef.current = null;
      hasSubmittedReturnRef.current = false;
      // Refetch authoritative state — never fabricate return history or
      // pending figures locally from the mutation's own response shape.
      await queryClient.invalidateQueries({ queryKey: ['delivery-reconciliation', orderId] });
      await queryClient.invalidateQueries({ queryKey: ['orders', orderId] });
    },
    onError: async (error) => {
      toast.error(parseApiError(error).message);
      // Pending quantities may have changed concurrently — refetch so the
      // still-open dialog reflects authoritative current state (an entered
      // quantity that now exceeds the refreshed pendingReturnQty is caught
      // by the same per-row validation used for Confirm below; it is never
      // silently rewritten).
      await queryClient.invalidateQueries({ queryKey: ['delivery-reconciliation', orderId] });
    },
  });

  /** See the idempotency state-machine doc comment above newReleaseIdempotencyKey()/markCloseEdited(). */
  function markReturnEdited() {
    if (hasSubmittedReturnRef.current) {
      returnKeyRef.current = crypto.randomUUID();
      hasSubmittedReturnRef.current = false;
    }
  }

  function setReturnQty(deliveryEventItemId: string, value: string) {
    markReturnEdited();
    setReturnQtyByEvent((prev) => ({ ...prev, [deliveryEventItemId]: value }));
  }

  function setReturnDisposition(deliveryEventItemId: string, value: ReturnDisposition | '') {
    markReturnEdited();
    setReturnDispositionByEvent((prev) => ({ ...prev, [deliveryEventItemId]: value }));
  }

  function handleReturnReasonChange(value: string) {
    markReturnEdited();
    setReturnReason(value);
  }

  /** True when this row has a non-empty entered quantity that fails validation (qty out of range, or valid qty but no disposition chosen) — used to block Confirm and show an inline error, never to silently drop the value. A row with an empty quantity is simply not selected, and is never "invalid" on its own (a disposition chosen with no quantity does not block Confirm). */
  function isInvalidReturnRow(row: ReturnEventRow): boolean {
    const raw = returnQtyByEvent[row.deliveryEventItemId] ?? '';
    if (raw.trim() === '') return false;
    if (!isPositiveWithinRemaining(raw, row.pendingReturnQty)) return true;
    if (!fitsUnitDecimals(raw, row.unitDecimals, row.pendingReturnQty)) return true;

    return !returnDispositionByEvent[row.deliveryEventItemId];
  }

  const returnHasInvalidEntry = returnEventRows.some(isInvalidReturnRow);

  const returnItemsPayload = returnEventRows
    .filter((row) => {
      const raw = returnQtyByEvent[row.deliveryEventItemId] ?? '';

      return isPositiveWithinRemaining(raw, row.pendingReturnQty) && fitsUnitDecimals(raw, row.unitDecimals, row.pendingReturnQty)
        && Boolean(returnDispositionByEvent[row.deliveryEventItemId]);
    })
    .map((row) => ({
      ...(row.sourceKind === 'EXPECTATION'
        ? { tripReturnExpectationId: row.deliveryEventItemId }
        : { deliveryEventItemId: row.deliveryEventItemId }),
      returnQty: (returnQtyByEvent[row.deliveryEventItemId] ?? '').trim(),
      disposition: returnDispositionByEvent[row.deliveryEventItemId] as ReturnDisposition,
    }));

  const returnReasonTrimmed = returnReason.trim();
  const returnReasonValid = returnReasonTrimmed !== '' && returnReasonTrimmed.length <= 500;

  const canSubmitReturn = returnItemsPayload.length > 0
    && !returnHasInvalidEntry
    && returnReasonValid
    && !returnMutation.isPending;

  function toggleReturnHistoryDetails(id: string) {
    setExpandedReturnHistoryIds((prev) => {
      const next = new Set(prev);
      if (next.has(id)) next.delete(id); else next.add(id);

      return next;
    });
  }

  return (
    <Card>
      <CardHeader>
        <CardTitle className="flex items-center gap-2">
          <ClipboardList className="size-4 text-muted-foreground" /> Delivery Reconciliation
        </CardTitle>
      </CardHeader>
      <CardContent className="space-y-4">
        {query.isLoading && <LoadingBlock />}
        {query.isError && <ErrorState message={parseApiError(query.error).message} />}

        {data && (
          <>
            {data.dataInconsistencies.length > 0 && (
              <div className="rounded-md border border-destructive/40 bg-destructive/5 p-3 text-xs text-destructive">
                Data inconsistency detected on {data.dataInconsistencies.length} item(s) — delivered + closed exceeds
                ordered quantity. Remaining is shown as 0 for the affected line(s) rather than a negative number.
                Please investigate before relying on this order&apos;s figures. Close Remaining Quantity is
                unavailable until this is resolved.
              </div>
            )}

            {/* ---- Vehicle Planning Phase 7F3 — return-domain data inconsistency ---- */}
            {hasReturnDataInconsistency && (
              <div className="rounded-md border border-destructive/40 bg-destructive/5 p-3 text-xs text-destructive">
                Rejected return data is inconsistent. Return processing is unavailable until this is resolved.
              </div>
            )}

            <div className="flex flex-wrap items-center gap-2">
              <Badge tone={PROGRESS_TONE[data.deliveryProgress]}>Progress: {data.deliveryProgress}</Badge>
              <Badge tone={RESOLUTION_TONE[data.resolutionState]}>{data.resolutionState.replace(/_/g, ' ')}</Badge>
            </div>

            {/* ---- Vehicle Planning Phase 7E5 — Closed with Shortfall is the primary final state ---- */}
            {isFullyClosed && (
              <div className="space-y-1 rounded-md border border-destructive/40 bg-destructive/5 p-3 text-sm">
                <Badge tone="danger">Closed with Shortfall</Badge>
                <p className="text-xs text-muted-foreground">
                  Delivery reconciliation finalized with undelivered quantity closed.
                </p>
              </div>
            )}

            {/* ---- Vehicle Planning Phase 7E5 — release history demoted to secondary/historical once fully closed ---- */}
            {isReleasedHistoricalAfterClose && (
              <div className="space-y-1 rounded-md border border-border bg-muted/20 p-3 text-sm text-muted-foreground">
                <Badge tone="neutral">Previously released for re-planning</Badge>
                <dl className="mt-1 grid grid-cols-1 gap-x-4 gap-y-0.5 text-xs sm:grid-cols-2">
                  {data.releasedFromPlanNumber && (
                    <div><dt className="inline font-medium">Released From: </dt><dd className="inline">{data.releasedFromPlanNumber}</dd></div>
                  )}
                  {data.releasedByUserName && (
                    <div><dt className="inline font-medium">Released By: </dt><dd className="inline">{data.releasedByUserName}</dd></div>
                  )}
                  {data.releasedForReplanAt && (
                    <div><dt className="inline font-medium">Released At: </dt><dd className="inline">{formatDateTime(data.releasedForReplanAt)}</dd></div>
                  )}
                  {data.releaseReason && (
                    <div className="sm:col-span-2"><dt className="inline font-medium">Reason: </dt><dd className="inline">{data.releaseReason}</dd></div>
                  )}
                </dl>
              </div>
            )}

            {/* ---- Vehicle Planning Phase 7E3G — release / re-plan state ---- */}
            {isActiveReplan && (
              <div className="flex flex-wrap items-center gap-2 rounded-md border border-border bg-muted/40 p-3 text-sm">
                <Badge tone="warning">Re-planned in {data.activeVehiclePlanNumber}</Badge>
                <Button
                  variant="outline" size="sm"
                  onClick={() => navigate(`/vehicle-plans/${data.activeVehiclePlanId}`)}
                >
                  <ExternalLink className="size-3.5" /> View Vehicle Plan
                </Button>
              </div>
            )}

            {isReleasedAwaitingReplan && (
              <div className="space-y-1 rounded-md border border-border bg-muted/40 p-3 text-sm">
                <Badge tone="warning">Released for Re-planning</Badge>
                <dl className="mt-1 grid grid-cols-1 gap-x-4 gap-y-0.5 text-xs text-muted-foreground sm:grid-cols-2">
                  {data.releasedFromPlanNumber && (
                    <div><dt className="inline font-medium text-foreground">Released From: </dt><dd className="inline">{data.releasedFromPlanNumber}</dd></div>
                  )}
                  {data.releasedByUserName && (
                    <div><dt className="inline font-medium text-foreground">Released By: </dt><dd className="inline">{data.releasedByUserName}</dd></div>
                  )}
                  {data.releasedForReplanAt && (
                    <div><dt className="inline font-medium text-foreground">Released At: </dt><dd className="inline">{formatDateTime(data.releasedForReplanAt)}</dd></div>
                  )}
                  {data.releaseReason && (
                    <div className="sm:col-span-2"><dt className="inline font-medium text-foreground">Reason: </dt><dd className="inline">{data.releaseReason}</dd></div>
                  )}
                </dl>
              </div>
            )}

            {/* ---- Vehicle Planning Phase 7E5 — Release and Close are independent business decisions; both may render together ---- */}
            {!isFullyClosed && (canRelease || canClose) && (
              <div className="space-y-2">
                <p className="text-xs text-muted-foreground">
                  Choose how to handle the undelivered balance: schedule it for another trip, or close it permanently.
                </p>
                <div className="flex flex-wrap items-center gap-2">
                  {canRelease && (
                    <Button variant="outline" onClick={openRelease}>Release Remaining for Re-planning</Button>
                  )}
                  {canClose && (
                    <Button variant="outline" onClick={openClose}>Close Remaining Quantity</Button>
                  )}
                </div>
              </div>
            )}

            {/*
              ---- Vehicle Planning Phase 7F3 — Receive Rejected Return.
              Deliberately rendered independently of isFullyClosed/canRelease/
              canClose above: physical return is orthogonal to delivery and
              commercial resolution, and must remain visible under
              CLOSED_WITH_SHORTFALL and FULLY_DELIVERED alike — see
              canReceiveReturn's own doc comment.
            ---- */}
            {canReceiveReturn && (
              <div className="flex flex-wrap items-center gap-2">
                <Button variant="outline" onClick={openReturn} disabled={Boolean(data.receiptsPausedMessage)}>Receive Rejected Return</Button>
                {data.receiptsPausedMessage && <p className="text-xs text-muted-foreground" role="status">{data.receiptsPausedMessage}</p>}
              </div>
            )}

            {isCancelledWithPendingReturn && (
              <p className="text-xs text-muted-foreground">
                This order was cancelled, so its full quantity was already returned to stock. Nothing can be
                received back against it again — record damaged or missing goods as a stock adjustment instead.
              </p>
            )}

            <div className="grid grid-cols-2 gap-3 sm:grid-cols-5">
              <SummaryStat label="Ordered" value={data.orderedQtyTotal} />
              <SummaryStat label="Delivered" value={data.deliveredQtyTotal} />
              <SummaryStat label="Pending Return" value={pendingReturnQtyTotal} emphasize={pendingReturnQtyTotal > 0} />
              <SummaryStat label="Closed" value={data.closedQtyTotal} />
              <SummaryStat label="Remaining" value={data.remainingQtyTotal} emphasize={data.remainingQtyTotal > 0} />
            </div>

            <div className="overflow-x-auto rounded-md border border-border">
              <table className="w-full text-sm">
                <thead className="bg-muted/50 text-xs text-muted-foreground">
                  <tr>
                    <th className="px-3 py-2 text-left font-medium">Product</th>
                    <th className="px-3 py-2 text-right font-medium">Ordered</th>
                    <th className="px-3 py-2 text-right font-medium">Delivered</th>
                    <th className="px-3 py-2 text-right font-medium">Rejected</th>
                    <th className="px-3 py-2 text-right font-medium">Pending Return</th>
                    <th className="px-3 py-2 text-right font-medium">Closed</th>
                    <th className="px-3 py-2 text-right font-medium">Remaining</th>
                  </tr>
                </thead>
                <tbody>
                  {data.items.map((item) => (
                    <tr key={item.orderItemId} className="border-t border-border/60">
                      <td className="px-3 py-2">
                        <p className="font-medium">{item.productName}</p>
                        <p className="text-xs text-muted-foreground">{item.sku}</p>
                        {/* ---- Vehicle Planning Phase 7F3 — item-scoped, never order-wide ---- */}
                        {item.unresolvedPendingReturnQty > 0 && (
                          <p className="text-xs text-muted-foreground">
                            Rejected quantity must be resolved before this item can be added to a future re-plan.
                          </p>
                        )}
                      </td>
                      <td className="px-3 py-2 text-right tabular">{formatNumber(item.orderedQty, 3)} {item.unit}</td>
                      <td className="px-3 py-2 text-right tabular">{formatNumber(item.cumulativeDeliveredQty, 3)}</td>
                      <td className="px-3 py-2 text-right tabular">{formatNumber(item.cumulativeRejectedQty, 3)}</td>
                      <td className={`px-3 py-2 text-right tabular ${item.unresolvedPendingReturnQty > 0 ? 'text-warning' : ''}`}>
                        {formatNumber(item.unresolvedPendingReturnQty, 3)}
                      </td>
                      <td className="px-3 py-2 text-right tabular">{formatNumber(item.activeClosedQty, 3)}</td>
                      <td className={`px-3 py-2 text-right font-medium tabular ${item.remainingQty > 0 ? 'text-warning' : ''}`}>
                        {formatNumber(item.remainingQty, 3)}
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>

            <div>
              <h4 className="mb-2 text-sm font-semibold">Delivery Attempts</h4>
              {data.attempts.length === 0 ? (
                <EmptyState
                  title="No delivery attempts yet"
                  description="Arrived/Delivered/Failed/Skipped events recorded by the Driver will appear here."
                />
              ) : (
                <ul className="divide-y divide-border rounded-md border border-border text-sm">
                  {data.attempts.map((attempt) => (
                    <li key={attempt.eventId} className="space-y-2 p-3">
                      <div className="flex flex-wrap items-center justify-between gap-2">
                        <div className="flex items-center gap-2">
                          <Badge tone={EVENT_TONE[attempt.eventType] ?? 'neutral'}>{attempt.eventType}</Badge>
                          <span>{attempt.driverName ?? 'Unknown driver'}</span>
                          {attempt.vehiclePlanNumber && (
                            <span className="font-mono text-xs text-muted-foreground">{attempt.vehiclePlanNumber}</span>
                          )}
                        </div>
                        <span className="text-xs text-muted-foreground">{formatDateTime(attempt.occurredAt)}</span>
                      </div>

                      {attempt.items.length > 0 && (
                        <div className="overflow-x-auto">
                          <table className="w-full text-xs">
                            <thead className="text-muted-foreground">
                              <tr>
                                <th className="py-1 pr-3 text-left font-medium">Product</th>
                                <th className="py-1 pr-3 text-right font-medium">Delivered</th>
                                <th className="py-1 pr-3 text-right font-medium">Rejected</th>
                                <th className="py-1 pr-3 text-left font-medium">Reason</th>
                                <th className="py-1 text-left font-medium">Return status</th>
                              </tr>
                            </thead>
                            <tbody>
                              {attempt.items.map((line, i) => (
                                <tr key={`${attempt.eventId}-${line.orderItemId}-${i}`} className="border-t border-border/40">
                                  <td className="py-1 pr-3">{line.productName ?? '—'}</td>
                                  <td className="py-1 pr-3 text-right tabular">{formatNumber(line.deliveredQty, 3)}</td>
                                  <td className="py-1 pr-3 text-right tabular">{formatNumber(line.rejectedQty, 3)}</td>
                                  <td className="py-1 pr-3">{line.rejectionReason ?? '—'}</td>
                                  <td className="py-1">{RETURN_STATUS_LABEL[line.returnStatus] ?? line.returnStatus}</td>
                                </tr>
                              ))}
                            </tbody>
                          </table>
                        </div>
                      )}

                      <div className="flex flex-wrap items-center justify-between gap-2 text-xs text-muted-foreground">
                        <div className="space-x-3">
                          {attempt.recipientName && <span>Recipient: {attempt.recipientName}</span>}
                          {attempt.failureReason && <span>Reason: {attempt.failureReason}</span>}
                          {attempt.notes && <span>Notes: {attempt.notes}</span>}
                        </div>
                        {attempt.eventType === 'DELIVERED' && (
                          <Button variant="outline" size="sm" onClick={() => setPodOpen(true)}>
                            View POD
                          </Button>
                        )}
                      </div>
                    </li>
                  ))}
                </ul>
              )}
            </div>

            {/* ---- Vehicle Planning Phase 7E5 — permanent shortfall closure history ---- */}
            {data.closures.length > 0 && (
              <div>
                <h4 className="mb-2 text-sm font-semibold">Closed Quantity History</h4>
                <ul className="divide-y divide-border rounded-md border border-border text-sm">
                  {data.closures.map((closure) => {
                    const item = data.items.find((i) => i.orderItemId === closure.orderItemId);

                    return (
                      <li key={closure.id} className="flex flex-wrap items-center justify-between gap-2 p-3">
                        <div>
                          <p className="font-medium">
                            {item ? item.productName : `Order item ${closure.orderItemId.slice(0, 8)}`}
                            {item?.sku && <span className="ml-1 text-xs text-muted-foreground">({item.sku})</span>}
                          </p>
                          <p className="text-xs text-muted-foreground">
                            {formatNumber(closure.qty, 3)} closed — {closure.reason}
                          </p>
                          <p className="text-xs text-muted-foreground">
                            {closure.closedByUserName ?? 'Unknown user'} · {formatDateTime(closure.createdAt)}
                          </p>
                        </div>
                        {closure.reversedAt !== null && <Badge tone="neutral">Reversed</Badge>}
                      </li>
                    );
                  })}
                </ul>
              </div>
            )}

            {/* ---- Vehicle Planning Phase 7F3 — physical-return/write-off history ---- */}
            {data.returnHistory.length > 0 && (
              <div>
                <h4 className="mb-2 text-sm font-semibold">Rejected Return History</h4>
                <ul className="divide-y divide-border rounded-md border border-border text-sm">
                  {data.returnHistory.map((entry) => {
                    const item = data.items.find((i) => i.orderItemId === entry.orderItemId);
                    const expanded = expandedReturnHistoryIds.has(entry.id);

                    return (
                      <li key={entry.id} className="space-y-1 p-3">
                        <div className="flex flex-wrap items-center justify-between gap-2">
                          <div>
                            <p className="font-medium">
                              {item ? item.productName : `Order item ${entry.orderItemId.slice(0, 8)}`}
                              {item?.sku && <span className="ml-1 text-xs text-muted-foreground">({item.sku})</span>}
                            </p>
                            <p className="text-xs text-muted-foreground">
                              {/* Vehicle Planning Phase 7F3 — neutral "Qty" label, never "Returned Qty": a
                                  WRITTEN_OFF row never re-entered sellable stock, so "returned" would mislead. */}
                              Qty {formatNumber(entry.returnedQty, 3)} {item?.unit ?? ''} — {entry.reason}
                            </p>
                            {entry.breaksWholeUnitRule && (
                              <p className="text-xs text-amber-700 dark:text-amber-400">
                                Recorded before whole-unit checking was added — shown exactly as recorded.
                              </p>
                            )}
                            <p className="text-xs text-muted-foreground">
                              {entry.receivedByUserName ?? 'Unknown user'} · {formatDateTime(entry.createdAt)}
                            </p>
                          </div>
                          <div className="flex items-center gap-2">
                            <Badge tone={entry.disposition === 'RESTOCK' ? 'success' : entry.disposition === 'DAMAGED_RECEIVED' ? 'warning' : 'neutral'}>
                              {DISPOSITION_HISTORY_LABEL[entry.disposition]}
                            </Badge>
                            {entry.reversedAt !== null && <Badge tone="neutral">Reversed</Badge>}
                          </div>
                        </div>
                        <button
                          type="button"
                          onClick={() => toggleReturnHistoryDetails(entry.id)}
                          className="text-xs font-medium text-muted-foreground underline-offset-2 hover:underline"
                        >
                          {expanded ? 'Hide details' : 'Details'}
                        </button>
                        {expanded && (
                          <dl className="grid grid-cols-2 gap-x-4 gap-y-0.5 text-xs text-muted-foreground sm:grid-cols-2">
                            <div><dt className="inline font-medium">Reconsumed Qty: </dt><dd className="inline">{formatNumber(entry.reconsumedQty, 3)}</dd></div>
                            <div><dt className="inline font-medium">Unconsumed Qty: </dt><dd className="inline">{formatNumber(entry.unconsumedQty, 3)}</dd></div>
                          </dl>
                        )}
                      </li>
                    );
                  })}
                </ul>
              </div>
            )}
          </>
        )}
      </CardContent>

      <PodEvidenceViewer orderId={podOpen ? orderId : null} orderNumber={orderNumber} onOpenChange={setPodOpen} />

      {/* ---- Vehicle Planning Phase 7E3G — Release Remaining for Re-planning ---- */}
      <Dialog open={releaseOpen} onOpenChange={(open) => { if (!release.isPending) setReleaseOpen(open); }}>
        <DialogContent size="sm">
          <DialogHeader>
            <DialogTitle>Release remaining quantity for re-planning?</DialogTitle>
            <DialogDescription>
              The remaining undelivered quantity on this order will become available to add to a new vehicle plan.
              This trip&apos;s own delivery history stays exactly as it is — nothing here is undone, and no stock or
              invoice is reversed or recreated.
            </DialogDescription>
          </DialogHeader>
          <DialogBody>
            <label className="flex flex-col gap-1.5 text-sm">
              <span className="font-medium">Reason *</span>
              <textarea
                rows={3} value={releaseReason} onChange={(e) => setReleaseReason(e.target.value)}
                maxLength={500}
                placeholder="Why is this being released? (e.g. retailer requested a later delivery date)"
                disabled={release.isPending}
                className="flex w-full rounded-md border border-input bg-background px-3 py-2 text-sm shadow-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
              />
            </label>
          </DialogBody>
          <DialogFooter>
            <Button variant="outline" onClick={() => setReleaseOpen(false)} disabled={release.isPending}>Back</Button>
            <Button
              loading={release.isPending} disabled={!releaseReasonValid}
              onClick={() => {
                if (!data?.activeVehiclePlanId || releaseKeyRef.current === null) return;
                release.mutate({
                  activeVehiclePlanId: data.activeVehiclePlanId,
                  reason: reasonTrimmed,
                  idempotencyKey: releaseKeyRef.current,
                });
              }}
            >
              Release Remaining for Re-planning
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>

      {/* ---- Vehicle Planning Phase 7E5 — Close Remaining Quantity ---- */}
      <Dialog open={closeOpen} onOpenChange={(open) => { if (!closeMutation.isPending) setCloseOpen(open); }}>
        <DialogContent size="md">
          <DialogHeader>
            <DialogTitle>Close remaining quantity permanently?</DialogTitle>
            <DialogDescription>
              The undelivered quantity you select will be permanently marked as not deliverable. It will no longer
              be available for re-planning or Driver delivery, and this action cannot be undone from this screen.
              <br /><br />
              This does not mark the quantity as delivered, and does not change stock, invoices, or payments. Any
              financial adjustment for the shortfall is handled separately.
            </DialogDescription>
          </DialogHeader>
          <DialogBody className="space-y-4">
            <div className="flex items-center justify-between">
              <h4 className="text-sm font-semibold">Items</h4>
              <Button variant="outline" size="sm" onClick={fillCloseAll} disabled={closeMutation.isPending}>
                Close All Remaining
              </Button>
            </div>

            <div className="overflow-x-auto rounded-md border border-border">
              <table className="w-full text-sm">
                <thead className="bg-muted/50 text-xs text-muted-foreground">
                  <tr>
                    <th className="px-3 py-2 text-left font-medium">Product</th>
                    <th className="px-3 py-2 text-right font-medium">Delivered</th>
                    <th className="px-3 py-2 text-right font-medium">Closed</th>
                    <th className="px-3 py-2 text-right font-medium">Remaining</th>
                    <th className="px-3 py-2 text-right font-medium">Close Qty</th>
                  </tr>
                </thead>
                <tbody>
                  {data?.items.map((item) => {
                    const actionable = item.remainingQty > 0;
                    const invalid = actionable && hasInvalidCloseQty(item);
                    const inputId = `close-qty-${item.orderItemId}`;

                    return (
                      <tr key={item.orderItemId} className="border-t border-border/60">
                        <td className="px-3 py-2">
                          <p className="font-medium">{item.productName}</p>
                          <p className="text-xs text-muted-foreground">{item.sku}</p>
                        </td>
                        <td className="px-3 py-2 text-right tabular">{formatNumber(item.cumulativeDeliveredQty, 3)}</td>
                        <td className="px-3 py-2 text-right tabular">{formatNumber(item.activeClosedQty, 3)}</td>
                        <td className="px-3 py-2 text-right tabular">{formatNumber(item.remainingQty, 3)}</td>
                        <td className="px-3 py-2 text-right">
                          {actionable ? (
                            <>
                              <label htmlFor={inputId} className="sr-only">Close quantity for {item.productName}</label>
                              <Input
                                id={inputId}
                                type="number" step="0.001" min="0" max={item.remainingQty}
                                value={closeQtyByItem[item.orderItemId] ?? ''}
                                onChange={(e) => setCloseQty(item.orderItemId, e.target.value)}
                                disabled={closeMutation.isPending}
                                aria-invalid={invalid}
                                className="ml-auto w-24 text-right"
                              />
                              {invalid && (
                                <p className="mt-1 text-xs text-destructive">Max {formatNumber(item.remainingQty, 3)}</p>
                              )}
                            </>
                          ) : (
                            <span className="text-xs text-muted-foreground">—</span>
                          )}
                        </td>
                      </tr>
                    );
                  })}
                </tbody>
              </table>
            </div>

            {closeItemsPayload.length > 0 && (
              <p className="text-xs text-muted-foreground">
                Total selected to close: <span className="font-medium tabular">{formatNumber(closeQtyTotal, 3)}</span>
              </p>
            )}

            <label className="flex flex-col gap-1.5 text-sm">
              <span className="font-medium">Reason *</span>
              <textarea
                rows={3} value={closeReason} onChange={(e) => handleCloseReasonChange(e.target.value)}
                maxLength={500}
                placeholder="e.g. Customer refused remaining quantity"
                disabled={closeMutation.isPending}
                className="flex w-full rounded-md border border-input bg-background px-3 py-2 text-sm shadow-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
              />
            </label>
          </DialogBody>
          <DialogFooter>
            <Button variant="outline" onClick={() => setCloseOpen(false)} disabled={closeMutation.isPending}>Back</Button>
            <Button
              loading={closeMutation.isPending} disabled={!canSubmitClose}
              onClick={() => {
                if (closeKeyRef.current === null) return;
                hasSubmittedCloseRef.current = true;
                closeMutation.mutate({
                  reason: closeReasonTrimmed,
                  items: closeItemsPayload,
                  idempotencyKey: closeKeyRef.current,
                });
              }}
            >
              Close Remaining Quantity
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>

      {/* ---- Vehicle Planning Phase 7F3 — Receive Rejected Return ---- */}
      <Dialog open={returnOpen} onOpenChange={(open) => { if (!returnMutation.isPending) setReturnOpen(open); }}>
        <DialogContent size="lg">
          <DialogHeader>
            <DialogTitle>Receive Rejected Return</DialogTitle>
            <DialogDescription>
              Record rejected goods that have physically returned to the warehouse — restocked, or held as damaged.
              Goods that have not come back are not recorded here. This does not mark the order delivered, and does
              not change stock, invoices, or payments beyond the sellable-stock increase for any quantity you restock.
            </DialogDescription>
          </DialogHeader>
          <DialogBody className="space-y-4">
            {returnEventRows.length === 0 ? (
              <p className="text-sm text-muted-foreground">No rejection events are currently pending return.</p>
            ) : (
              <div className="overflow-x-auto rounded-md border border-border">
                <table className="w-full text-sm">
                  <thead className="bg-muted/50 text-xs text-muted-foreground">
                    <tr>
                      <th className="px-3 py-2 text-left font-medium">Product</th>
                      <th className="px-3 py-2 text-left font-medium">Trip</th>
                      <th className="px-3 py-2 text-right font-medium">Pending</th>
                      <th className="px-3 py-2 text-right font-medium">Receive Qty</th>
                      <th className="px-3 py-2 text-left font-medium">Disposition</th>
                    </tr>
                  </thead>
                  <tbody>
                    {returnEventRows.map((row) => {
                      const invalid = isInvalidReturnRow(row);
                      const qtyInputId = `return-qty-${row.deliveryEventItemId}`;
                      const dispositionId = `return-disposition-${row.deliveryEventItemId}`;
                      const disposition = returnDispositionByEvent[row.deliveryEventItemId] ?? '';
                      const label = `${row.productName ?? 'Item'} — ${row.vehiclePlanNumber ?? 'No plan'}, ${formatDateTime(row.occurredAt)}`;

                      return (
                        <tr key={row.deliveryEventItemId} className="border-t border-border/60 align-top">
                          <td className="px-3 py-2">{row.productName ?? '—'}</td>
                          <td className="px-3 py-2 text-xs text-muted-foreground">
                            {row.vehiclePlanNumber ?? '—'}
                            <br />
                            {formatDateTime(row.occurredAt)}
                          </td>
                          <td className="px-3 py-2 text-right tabular">{formatNumber(row.pendingReturnQty, Math.max(row.unitDecimals, Number.isInteger(row.pendingReturnQty) ? 0 : 3))} <span className="text-xs text-muted-foreground">{row.unit}</span></td>
                          <td className="px-3 py-2 text-right">
                            <label htmlFor={qtyInputId} className="sr-only">Receive quantity for {label}</label>
                            <Input
                              id={qtyInputId}
                              type="number" step={row.unitDecimals === 0 ? '1' : '0.001'} min="0" max={row.pendingReturnQty}
                              value={returnQtyByEvent[row.deliveryEventItemId] ?? ''}
                              onChange={(e) => setReturnQty(row.deliveryEventItemId, e.target.value)}
                              disabled={returnMutation.isPending}
                              aria-invalid={invalid}
                              className="ml-auto w-24 text-right"
                            />
                            {invalid && (
                              <p className="mt-1 text-xs text-destructive">
                                {!isPositiveWithinRemaining(returnQtyByEvent[row.deliveryEventItemId] ?? '', row.pendingReturnQty)
                                  ? `Max ${formatNumber(row.pendingReturnQty, Math.max(row.unitDecimals, Number.isInteger(row.pendingReturnQty) ? 0 : 3))} ${row.unit}`
                                  : !fitsUnitDecimals(returnQtyByEvent[row.deliveryEventItemId] ?? '', row.unitDecimals, row.pendingReturnQty)
                                    ? (row.unitDecimals === 0 ? `${row.unit}: whole numbers only` : `${row.unit}: at most ${row.unitDecimals} decimals`)
                                    : 'Disposition required'}
                              </p>
                            )}
                          </td>
                          <td className="px-3 py-2">
                            <label htmlFor={dispositionId} className="sr-only">Disposition for {label}</label>
                            <Select
                              id={dispositionId}
                              value={disposition}
                              onChange={(e) => setReturnDisposition(row.deliveryEventItemId, e.target.value as ReturnDisposition | '')}
                              disabled={returnMutation.isPending}
                              className="w-32"
                            >
                              <option value="">Select…</option>
                              <option value="RESTOCK">{DISPOSITION_LABEL.RESTOCK}</option>
                              <option value="DAMAGED_RECEIVED">{DISPOSITION_LABEL.DAMAGED_RECEIVED}</option>
                              {/* P28c (O1): no direct Write Off — goods that did not come back are declared as a shortage and the
                                  loss approved on Trip Stock Reconciliation (the server refuses WRITTEN_OFF here too). */}
                            </Select>
                            {disposition !== '' && (
                              <p className="mt-1 text-xs text-muted-foreground">{DISPOSITION_HELP[disposition]}</p>
                            )}
                          </td>
                        </tr>
                      );
                    })}
                  </tbody>
                </table>
                <p className="mt-2 text-xs text-muted-foreground">Goods not back? <b>Declare a shortage</b> on the trip’s Trip Stock Reconciliation — a loss can only be approved there. Earlier write-offs stay as recorded.</p>
              </div>
            )}

            <label className="flex flex-col gap-1.5 text-sm">
              <span className="font-medium">Reason *</span>
              <textarea
                rows={3} value={returnReason} onChange={(e) => handleReturnReasonChange(e.target.value)}
                maxLength={500}
                placeholder="Returned to warehouse in good condition"
                disabled={returnMutation.isPending}
                className="flex w-full rounded-md border border-input bg-background px-3 py-2 text-sm shadow-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
              />
            </label>
          </DialogBody>
          <DialogFooter>
            <Button variant="outline" onClick={() => setReturnOpen(false)} disabled={returnMutation.isPending}>Back</Button>
            <Button
              loading={returnMutation.isPending} disabled={!canSubmitReturn}
              onClick={() => {
                if (returnKeyRef.current === null) return;
                hasSubmittedReturnRef.current = true;
                returnMutation.mutate({
                  reason: returnReasonTrimmed,
                  items: returnItemsPayload,
                  idempotencyKey: returnKeyRef.current,
                });
              }}
            >
              Receive Rejected Return
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </Card>
  );
}

function SummaryStat({ label, value, emphasize }: { label: string; value: number; emphasize?: boolean }) {
  return (
    <div className="rounded-md border border-border p-2.5">
      <p className="text-xs text-muted-foreground">{label}</p>
      <p className={`text-lg font-semibold tabular ${emphasize ? 'text-warning' : ''}`}>{formatNumber(value, 3)}</p>
    </div>
  );
}
