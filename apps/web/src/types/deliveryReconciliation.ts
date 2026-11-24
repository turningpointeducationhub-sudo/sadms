/**
 * Vehicle Planning Phase 7E1 — read-only Admin delivery reconciliation.
 *
 * Mirrored exactly against DeliveryReconciliationService::forOrder()'s
 * actual return array (apps/api-php/src/Domain/DeliveryReconciliationService.php)
 * — never guessed, never reused from an unrelated shape. That method
 * deliberately never includes idempotencyKey/requestFingerprint in any row
 * it returns, and this type mirrors that omission exactly.
 */

export type DeliveryProgress = 'NONE' | 'PENDING' | 'PARTIAL' | 'FULL';
export type ResolutionState = 'OPEN' | 'PARTIAL' | 'FULLY_DELIVERED' | 'CLOSED_WITH_SHORTFALL';
export type ReturnStatus = 'NONE' | 'PENDING_RETURN' | 'RETURN_CONFIRMED' | 'WRITTEN_OFF';

/** Vehicle Planning Phase 7F1/7F3 — the only two disposition values DeliveryReturnService::receiveReturn() accepts. */
export type ReturnDisposition = 'RESTOCK' | 'WRITTEN_OFF' | 'DAMAGED_RECEIVED';

/** Vehicle Planning Phase 7E3G — no single shared Vehicle Plan status type exists across domains today (driverPortal.ts's own VehiclePlanStatus is Driver-scoped); defined locally here rather than importing across an unrelated domain boundary. */
export type ActiveVehiclePlanStatus = 'DRAFT' | 'PLANNED' | 'DISPATCHED' | 'COMPLETED' | 'CANCELLED';

export interface ReconciliationItem {
  orderItemId: string;
  productName: string;
  sku: string;
  unit: string;
  /** P28a — whole-unit rule for this line's unit (units.decimal_places, default 3, capped 0..3). Absent from an older backend. */
  unitDecimals?: number;
  orderedQty: number;
  cumulativeDeliveredQty: number;
  cumulativeRejectedQty: number;
  activeClosedQty: number;
  remainingQty: number;
  unresolvedPendingReturnQty: number;
  /** True only when historical data made delivered+closed exceed ordered — see the service's own doc comment: never masked, always surfaced. */
  dataInconsistent: boolean;
}

export interface ReconciliationAttemptItem {
  /** Vehicle Planning Phase 7F3 — the exact id the return-receipt POST requires per line; always present (the backend always returns it now). */
  deliveryEventItemId: string;
  orderItemId: string;
  productName: string | null;
  deliveredQty: number;
  rejectedQty: number;
  rejectionReason: string | null;
  returnStatus: ReturnStatus;
  /** Vehicle Planning Phase 7F3 — authoritative outstanding physical-return quantity for THIS event alone (fact-based once any delivery_rejection_returns row exists for it, legacy return_status fallback otherwise) — never derived on the frontend from rejectedQty/returnStatus alone. */
  pendingReturnQty: number;
}

export interface ReconciliationAttempt {
  eventId: string;
  eventType: 'ARRIVED' | 'DELIVERED' | 'FAILED' | 'SKIPPED';
  occurredAt: string;
  driverName: string | null;
  driverCode: string | null;
  vehiclePlanId: string | null;
  vehiclePlanNumber: string | null;
  recipientName: string | null;
  notes: string | null;
  failureReason: string | null;
  items: ReconciliationAttemptItem[];
}

/**
 * Vehicle Planning Phase 7E4/7E5 — permanent shortfall closure history.
 * Mirrored exactly against DeliveryReconciliationService::forOrder()'s
 * `closures` array — deliberately never includes idempotencyKey or
 * requestFingerprint, matching the backend's own omission. `qty` is a
 * number here (not a string) because the backend already converts it via
 * Money::toFloat() before returning it, the same convention every other
 * quantity field in this file already uses.
 */
export interface ClosureHistoryEntry {
  id: string;
  orderItemId: string;
  qty: number;
  reason: string;
  closedByUserName: string | null;
  createdAt: string;
  reversedAt: string | null;
}

/**
 * Vehicle Planning Phase 7F1/7F3 — physical-return/write-off history.
 * Mirrored exactly against DeliveryReconciliationService::forOrder()'s
 * `returnHistory` array — deliberately never includes idempotencyKey or
 * requestFingerprint, matching the backend's own omission (same convention
 * ClosureHistoryEntry above already documents). reconsumedQty/unconsumedQty
 * are always present (computed via a batched aggregate the backend already
 * does at zero extra query cost), even though the primary v1 UI may choose
 * not to surface both by default.
 */
export interface ReturnHistoryEntry {
  id: string;
  /** null for a record of a never-attempted (expected) return — P28b. */
  deliveryEventItemId: string | null;
  tripReturnExpectationId?: string | null;
  receivingGodownName?: string | null;
  orderItemId: string;
  productId: string;
  returnedQty: number;
  disposition: ReturnDisposition;
  reason: string;
  receivedByUserName: string | null;
  createdAt: string;
  reversedAt: string | null;
  stockMovementId: string | null;
  reconsumedQty: number;
  unconsumedQty: number;
  /** P28a — recorded before the whole-unit check (e.g. 0.5 BAG); shown exactly as recorded, never modified. */
  breaksWholeUnitRule?: boolean;
}

/**
 * Vehicle Planning Phase 7F1/7F3 — mirrored exactly against
 * DeliveryReconciliationService::forOrder()'s `returnDataInconsistencies`
 * array. Two structurally different shapes exist, discriminated by `type`
 * (never merged into dataInconsistencies[] above, which has its own fixed
 * delivered/closed/ordered shape for an unrelated check) — read directly
 * from the backend's own two literal array shapes, nothing invented.
 */
export type ReturnDataInconsistency =
  | {
      type: 'OVER_RESOLVED_RETURN';
      deliveryEventItemId: string;
      orderItemId: string;
      rejectedQty: number;
      activeReturnedQty: number;
    }
  | {
      type: 'OVER_ALLOCATED_RECONSUMPTION';
      deliveryRejectionReturnId: string;
      returnedQty: number;
      reconsumedQty: number;
    };

export interface DeliveryReconciliation {
  orderId: string;
  orderNumber: string;
  orderStatus: string;
  deliveryProgress: DeliveryProgress;
  resolutionState: ResolutionState;
  orderedQtyTotal: number;
  deliveredQtyTotal: number;
  closedQtyTotal: number;
  remainingQtyTotal: number;
  items: ReconciliationItem[];
  attempts: ReconciliationAttempt[];
  /** Vehicle Planning Phase 7E4 — the 7E4 GET response always includes this array (empty when no closure has ever been made), so it is required here rather than optional. */
  closures: ClosureHistoryEntry[];
  /**
   * Phase 7 staged-release capability map: which mutation routes the backend
   * actually exposes. Absent on an older backend (the key-presence rule then
   * applies alone). When present, an action needs BOTH its capability AND the
   * data it depends on — a backend that ships ahead of a route must not turn
   * on a button whose endpoint returns 404.
   */
  capabilities?: { closeRemaining: boolean; receiveReturn: boolean; releaseForReplan: boolean };
  dataInconsistencies: Array<{
    orderItemId: string;
    orderedQty: number;
    deliveredQty: number;
    closedQty: number;
    rawRemainingQty: number;
  }>;
  /** Vehicle Planning Phase 7F1/7F3 — the 7F1 GET response always includes this array (empty when no physical return has ever been received), required rather than optional, matching closures[]'s own convention. */
  returnHistory: ReturnHistoryEntry[];
  /** Vehicle Planning Phase 7F1/7F3 — always present, empty in the overwhelming common case. See ReturnDataInconsistency's own doc comment for why this is a separate array from dataInconsistencies above. */
  returnDataInconsistencies: ReturnDataInconsistency[];
  /** P28b — goods planned on a trip but never attempted, recorded at Complete Plan. Absent on an older backend. */
  expectedReturns?: ExpectedReturn[];
  /** P28b recovery mode — set while the office has paused receipts (Receive Rejected Return refuses). */
  receiptsPausedMessage?: string | null;
  /**
   * Vehicle Planning Phase 7E3G — additive planning/release metadata only,
   * never affecting deliveryProgress/resolutionState/any quantity total
   * above. The SAME field triple serves two different points in the
   * release/re-plan lifecycle: before a release it identifies the
   * just-COMPLETED source plan (the exact vehicle plan id the Release
   * POST needs); after Admin re-adds the order to a new plan, it points at
   * that new plan instead — activeVehiclePlanStatus alone distinguishes
   * which situation it is. null/null/null when no active membership exists
   * (released, not yet re-added).
   */
  activeVehiclePlanId: string | null;
  activeVehiclePlanNumber: string | null;
  activeVehiclePlanStatus: ActiveVehiclePlanStatus | null;
  /**
   * The MOST RECENT release across every historical membership this order
   * has ever had — a repeated re-plan chain (A -> B -> C) always shows the
   * latest one, never the original release. Independent of
   * activeVehiclePlanId/Number/Status above: this can be non-null even
   * when an active membership currently exists (a prior plan's own release
   * stays visible as history even after a later re-plan). All four null
   * together when this order has never been released.
   */
  releasedForReplanAt: string | null;
  releaseReason: string | null;
  releasedByUserName: string | null;
  releasedFromPlanNumber: string | null;
}

/** P28b — an expected return: planned on a trip, never actioned, recorded when the trip was completed. */
export interface ExpectedReturn {
  tripReturnExpectationId: string;
  orderItemId: string;
  vehiclePlanId: string;
  vehiclePlanNumber: string;
  expectedQty: number;
  pendingReturnQty: number;
  recordedAt: string;
  basis: 'PLANNED_LOADING_NOT_RECORDED';
}
