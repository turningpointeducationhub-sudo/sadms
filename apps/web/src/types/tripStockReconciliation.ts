/** P28a — mirrors TripStockReconciliationService::forPlan() exactly (read-only). */

export type TripLineState =
  | 'DELIVERED'
  | 'ACCOUNTED'
  | 'AWAITING_RETURN'
  | 'NOT_ATTEMPTED'
  | 'ON_VEHICLE'
  | 'ORDER_CANCELLED'
  | 'INCONSISTENT'
  /** P28c — declared shortage, under investigation (not written off). */
  | 'MISSING'
  /** P28c — damaged goods held outside stock, awaiting a decision. */
  | 'DAMAGED_UNDECIDED';

export type TripReconciliationState = 'NOT_DISPATCHED' | 'IN_TRANSIT' | 'OUTSTANDING' | 'ALL_ACCOUNTED' | 'INCONSISTENT' | 'SIGNED_OFF';

/** P28c — per-line action data and quantities (optional: older responses omit them). */
export interface TripShortageSource { sourceType: 'ATTEMPT_LINE' | 'EXPECTATION'; sourceId: string; awaitingQty: number; label: string }
export interface TripLineShortage {
  id: string; sourceType: 'ATTEMPT_LINE' | 'EXPECTATION'; sourceId: string; declaredQty: number; approvedQty: number; withdrawnQty: number; openQty: number;
  stillMissingQty: number; recoveredBeforeApprovalQty: number; driverExplanation: string; explanationSource: 'TOLD_TO_ADMIN'; adminReason: string;
  declaredAt: string; declaredByName: string | null;
}
export interface TripLineLoss { factId: string; qty: number; historical: boolean; shortageId: string | null; recoveredQty: number; netQty: number; approvedAt: string; reason: string }
export interface TripDamagedItem { refType: 'RECEIPT' | 'RECOVERY'; refId: string; qty: number; undecidedQty: number; label: string; recordedAt: string }

export interface TripLine {
  orderItemId: string;
  productId: string;
  productName: string;
  sku: string;
  unit: string;
  unitDecimals: number;
  bagSizeKg: number | null;
  orderedQty: number;
  plannedQty: number;
  plannedSource: 'TRIP_SNAPSHOT' | 'ORDER_QUANTITY_LEGACY';
  plannedWeightKg: number;
  deliveredQty: number;
  notAcceptedQty: number;
  restockedQty: number;
  /** P28b — physically received damaged, held outside saleable stock. */
  damagedQty: number;
  /** P28b — never-attempted quantity recorded at Complete Plan (a real return source). */
  expectedNotAttemptedQty: number;
  notAttemptedRecorded: boolean;
  /** P28b — what can be received now on this line, one entry per source. */
  receivableSources: TripReceivableSource[];
  writtenOffQty: number;
  legacyResolvedQty: number;
  pendingReturnQty: number;
  /** Not attempted WITHOUT a return record (trip still out, or completed before P28b): a calculation only. */
  notAttemptedQty: number;
  state: TripLineState;
  outstanding: boolean;
  awaitingReturnQty?: number;
  missingQty?: number;
  damagedUndecidedQty?: number;
  damagedDisposedQty?: number;
  damagedRestockedQty?: number;
  lostQty?: number;
  recoveredSaleableQty?: number;
  recoveredDamagedQty?: number;
  netLostQty?: number;
  shortageSources?: TripShortageSource[];
  shortages?: TripLineShortage[];
  losses?: TripLineLoss[];
  damagedItems?: TripDamagedItem[];
}

export interface TripReceivableSource {
  sourceType: 'ATTEMPT_LINE' | 'EXPECTATION';
  sourceId: string;
  pendingQty: number;
  label: string;
  occurredAt: string;
}

export interface TripAttemptLine {
  deliveryEventItemId: string;
  orderItemId: string;
  productName: string | null;
  unit: string | null;
  deliveredQty: number;
  notAcceptedQty: number;
  reason: string | null;
  pendingReturnQty: number;
}

export interface TripAttempt {
  eventId: string;
  eventType: 'DELIVERED' | 'FAILED' | 'SKIPPED' | 'ARRIVED';
  outcome: 'FULL' | 'PARTIAL' | 'CANCELLED' | null;
  reason: string | null;
  notes: string | null;
  recipientName: string | null;
  occurredAt: string;
  driverName: string | null;
  driverCode: string | null;
  lines: TripAttemptLine[];
}

export interface TripOrder {
  orderId: string;
  orderNumber: string;
  orderStatus: string;
  retailerName: string;
  retailerCode: string;
  stopSequence: number;
  releasedForReplanAt: string | null;
  cancelledAfterDispatch: boolean;
  lines: TripLine[];
  attempts: TripAttempt[];
}

export interface TripProductTotal {
  productId: string;
  productName: string;
  sku: string;
  unit: string;
  unitDecimals: number;
  plannedQty: number;
  plannedWeightKg: number;
  deliveredQty: number;
  notAcceptedQty: number;
  restockedQty: number;
  damagedQty: number;
  expectedNotAttemptedQty: number;
  writtenOffQty: number;
  legacyResolvedQty: number;
  pendingReturnQty: number;
  notAttemptedQty: number;
  cancelledOrderQty: number;
  orderCount: number;
  outstandingLines: number;
  awaitingReturnQty?: number;
  missingQty?: number;
  damagedUndecidedQty?: number;
  damagedDisposedQty?: number;
  damagedRestockedQty?: number;
  lostQty?: number;
  recoveredSaleableQty?: number;
  recoveredDamagedQty?: number;
  netLostQty?: number;
}

export interface TripReturn {
  id: string;
  deliveryEventItemId: string;
  orderId: string;
  orderNumber: string | null;
  orderItemId: string;
  productName: string | null;
  unit: string | null;
  returnedQty: number;
  disposition: 'RESTOCK' | 'WRITTEN_OFF' | 'DAMAGED_RECEIVED';
  tripReturnExpectationId?: string | null;
  receiptBatchId?: string | null;
  receivingGodownName?: string | null;
  reason: string;
  receivedByUserName: string | null;
  createdAt: string;
  reversedAt: string | null;
  stockMovementId: string | null;
  breaksWholeUnitRule: boolean;
  shortageId?: string | null;
  /** P28c — a write-off recorded before P28c (no shortage declaration): kept as recorded, not correctable. */
  historicalWriteOff?: boolean;
  reversalReason?: string | null;
  sourceId?: string;
}

export interface TripReconciliationHistoryEntry { id: string; action: 'SIGN_OFF' | 'REOPEN'; note: string | null; createdAt: string; actorName: string | null }
export interface TripShortageRecord {
  id: string; orderId: string; orderItemId: string; sourceId: string; declaredQty: number; approvedQty: number; withdrawnQty: number; openQty: number;
  driverExplanation: string; explanationSource: 'TOLD_TO_ADMIN'; adminReason: string; declaredAt: string; declaredByName: string | null;
  withdrawals: Array<{ qty: string | number; reason: string; createdAt: string; actorName: string | null }>;
}
export interface TripDecisionRecord {
  id: string; refType: 'RECEIPT' | 'RECOVERY'; refId: string; orderId: string; decision: 'DISPOSED' | 'RESTOCKED_AFTER_INSPECTION'; qty: number; reason: string;
  inspectionNote: string | null; createdAt: string; actorName: string | null; reversedAt: string | null; reversalReason: string | null; stockMovementId: string | null;
}
export interface TripRecoveryRecord {
  id: string; lossFactId: string; orderId: string; orderItemId: string; saleableQty: number; damagedQty: number; afterRedispatch: boolean; reason: string;
  createdAt: string; actorName: string | null; reversedAt: string | null; reversalReason: string | null; stockMovementId: string | null;
}
export interface TripCommercialOrder {
  orderId: string; orderNumber: string; orderStatus: string; paymentStatus: string | null;
  lines: Array<{ orderItemId: string; productName: string; unit: string; orderedQty: number; deliveredQty: number; closedQty: number; creditedQty: number }>;
}

export interface TripStockReconciliation {
  plan: {
    id: string;
    planNumber: string;
    planDate: string;
    status: 'DRAFT' | 'PLANNED' | 'DISPATCHED' | 'COMPLETED' | 'CANCELLED';
    vehicleRegistrationNumber: string;
    vehicleType: string | null;
    driverName: string;
    driverPhone: string;
    godownName: string | null;
    godownCode: string | null;
    dispatchedAt: string | null;
    completedAt: string | null;
    completedByName: string | null;
    completionNotes: string | null;
    godownId?: string | null;
    /** P28b — completed under trip stock reconciliation (never-attempted goods recorded). */
    returnsRecorded?: boolean;
  };
  /** P28b — receipts can be recorded for this trip (DISPATCHED or COMPLETED). */
  receiptsAllowed?: boolean;
  /** P28b recovery mode — set while the office has paused receipts; reads continue. */
  receiptsPausedMessage?: string | null;
  /** P28d adds CONFIRMED, EMERGENCY_BYPASS and NOT_DISPATCHED (server-worded label). */
  loading: { evidence: 'NOT_RECORDED' | 'CONFIRMED' | 'EMERGENCY_BYPASS' | 'NOT_DISPATCHED'; label: string; checkLabel?: string };
  tripState: TripReconciliationState;
  counts: { lines: number; linesOutstanding: number; awaitingReturnLines: number; notAttemptedLines: number; inconsistentLines: number };
  products: TripProductTotal[];
  orders: TripOrder[];
  returns: TripReturn[];
  unitRuleExceptions: Array<{ kind: 'LINE' | 'RETURN'; orderNumber: string | null; productName: string | null; unit: string | null; field: string; qty: number; returnId?: string }>;
  readOnly: true;
  /** P28c — physical stock reconciliation (never a financial settlement). */
  reconciliation?: {
    legacy: boolean; signedOff: boolean; signedOffAt: string | null; signedOffByName: string | null;
    signOffBlockers: string[]; canSignOff: boolean; history: TripReconciliationHistoryEntry[];
  };
  actions?: { stockWritesAllowed: boolean; otherWritesAllowed: boolean; reopenAllowed: boolean; pausedMessage: string | null };
  shortages?: TripShortageRecord[];
  decisions?: TripDecisionRecord[];
  recoveries?: TripRecoveryRecord[];
  corrections?: Array<{ id: string; entryType: 'RETURN_FACT' | 'DECISION' | 'RECOVERY'; entryId: string; orderId: string; reason: string; stockReducedQty: string | number; createdAt: string; actorName: string | null }>;
  commercial?: TripCommercialOrder[];
}
