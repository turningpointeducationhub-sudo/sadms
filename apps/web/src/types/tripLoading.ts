/** P28d — GET /vehicle-plans/{id}/loading-checks (TripLoadingService::state). */
export type LoadingCheckResult = 'MATCHED' | 'SHORT';
export type LoadingEvidence = 'CONFIRMED' | 'EMERGENCY_BYPASS' | 'NOT_RECORDED' | 'NOT_DISPATCHED';

export interface LoadingCheckSummary {
  id: string;
  checkNo: number;
  label: string;
  result: LoadingCheckResult;
  checkedAt: string;
  checkedByName: string | null;
  note: string | null;
  planContentVersion: number;
  active: boolean;
  supersededAt: string | null;
  supersededReason: 'NEWER_CHECK' | 'PLAN_REOPENED' | 'PLAN_EDITED' | 'PLAN_CANCELLED' | null;
  supersededText: string | null;
  usedForDispatchAt: string | null;
  shortLines: { orderNumber: string; productName: string; unit: string; plannedQty: number; loadedQty: number }[];
  lineCount: number;
}

export interface LoadingPlannedLine {
  vehiclePlanOrderItemId: string;
  orderId: string;
  orderNumber: string;
  retailerName: string | null;
  productName: string;
  sku: string | null;
  unit: string;
  unitDecimals: number;
  plannedQty: number;
}

export interface LoadingState {
  planId: string;
  planNumber: string;
  planStatus: string;
  contentVersion: number;
  gate: { live: boolean; goLiveAt: string | null };
  bypass: { id: string; enabledAt: string; expiresAt: string; reason: string; authorisedBy: string } | null;
  canRecordCheck: boolean;
  goneOrders: string[];
  lines: LoadingPlannedLine[];
  activeCheck: (LoadingCheckSummary & { applies: boolean; reasons: string[] }) | null;
  dispatchable: boolean;
  dispatchRequiresCheck: boolean;
  dispatchBlockedReason: string | null;
  history: LoadingCheckSummary[];
  evidence: { evidence: LoadingEvidence; label: string; checkLabel?: string; checkedAt?: string | null; checkedByName?: string | null };
  replayed: boolean;
}
