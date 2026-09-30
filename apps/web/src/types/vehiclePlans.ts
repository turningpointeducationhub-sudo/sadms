/**
 * Vehicle Planning (Phase 3) — shared response shapes.
 *
 * Mirrored exactly against VehiclePlanController.php's actual presenters
 * (presentListRow/presentEligibleRow) and VehiclePlanService::detail(), not
 * guessed — every field here is one this session's backend genuinely
 * returns.
 */

/**
 * Vehicle Planning Phase 6C — the four mutually exclusive order buckets
 * plus the separate stop-level arrival axis. Mirrored exactly against
 * DeliveryProgressClassifier's contract:
 *   totalOrders === delivered + cancelled + exceptions + pending
 * always holds — never recompute these client-side, always render the
 * backend's own numbers verbatim. stopsArrived/totalStops are a SEPARATE,
 * physical-location axis and must never be summed with the order buckets.
 */
export interface DeliveryProgress {
  totalOrders: number;
  delivered: number;
  pending: number;
  exceptions: number;
  cancelled: number;
  totalStops: number;
  stopsArrived: number;
}

export interface VehiclePlanListRow {
  planId: string;
  planNumber: string;
  planDate: string;
  vehicleId: string;
  registrationNumber: string;
  driverName: string;
  primaryRouteName: string | null;
  primaryAreaName: string | null;
  status: 'DRAFT' | 'PLANNED' | 'DISPATCHED' | 'COMPLETED' | 'CANCELLED';
  orderCount: number;
  retailerCount: number;
  totalValue: number;
  totalWeightKg: number;
  totalVolumeLtr: number;
  createdAt: string;
  /** Vehicle Planning Phase 6C — batched across the whole page, never one query per plan. */
  deliveryProgress: DeliveryProgress;
}

export interface EligibleOrder {
  orderId: string;
  orderNumber: string;
  orderDate: string;
  status: string;
  retailerId: string;
  retailerName: string;
  retailerCode: string;
  routeId: string | null;
  routeName: string | null;
  areaId: string | null;
  areaName: string | null;
  salesExecutiveId: string | null;
  salespersonName: string | null;
  totalAmount: number;
  totalQuantity: number;
  totalWeightKg: number;
  totalVolumeLtr: number;
  /**
   * Vehicle Planning Phase 7E2B/7E3D — additive-only closure-aware
   * remaining quantity/weight/volume, alongside (never replacing)
   * totalQuantity/totalWeightKg/totalVolumeLtr above. For a FIRST_TIME row
   * (status APPROVED/PACKED, never yet dispatched) these always equal the
   * total fields — a proven no-op. For a REPLAN row (status
   * OUT_FOR_DELIVERY, a released order being re-planned — Phase 7E3D) these
   * are the genuine current unresolved amount.
   */
  remainingQuantity: number;
  remainingWeightKg: number;
  remainingVolumeLtr: number;
  /**
   * Vehicle Planning Phase 7E3D — the single, unambiguous "what will
   * actually be snapshotted onto a new plan" figure: equal to the total
   * fields for a FIRST_TIME row, equal to the remaining fields for a
   * REPLAN row. Prefer these over the total/remaining fields directly for
   * capacity/picker display — the backend has already resolved which one
   * applies, so no isReplan/status branching is needed client-side.
   */
  planningQuantity: number;
  planningWeightKg: number;
  planningVolumeLtr: number;
  /**
   * Vehicle Planning Phase 7E3D — non-null only for a REPLAN row: the most
   * recently released historical plan's own plan number, for display only.
   * Always null for a FIRST_TIME row. `previousPlanNumber !== null` is the
   * intended re-plan signal — no separate isReplan/planningMode field
   * exists (deliberately, to avoid redundancy).
   */
  previousPlanNumber: string | null;
}

export interface VehicleOption {
  id: string;
  code: string;
  registrationNumber: string;
  vehicleType: string | null;
  maxWeightKg: number;
  maxVolumeLtr: number;
  defaultDriverName: string | null;
  defaultDriverPhone: string | null;
}

export interface VehiclePlanSummary {
  orderCount: number;
  retailerCount: number;
  totalValue: number;
  totalQuantity: number;
  totalWeightKg: number;
  totalVolumeLtr: number;
}

export interface VehiclePlanCapacity {
  maxWeightKg: number;
  maxVolumeLtr: number;
  /** null means "not configured" — never a divide-by-zero result. */
  weightUtilization: number | null;
  volumeUtilization: number | null;
  weightOverCapacity: boolean;
  volumeOverCapacity: boolean;
}

/** Vehicle Planning Phase 6C — the same shape driverPortal.ts's DeliveryLatestEvent already established for the Driver side, reused verbatim for the Admin side. */
export interface DeliveryLatestEvent {
  type: 'ARRIVED' | 'DELIVERED' | 'FAILED' | 'SKIPPED';
  occurredAt: string;
  reason: string | null;
  notes: string | null;
}

export interface VehiclePlanOrder {
  sequence: number;
  orderId: string;
  orderNumber: string;
  status: string;
  retailer: { id: string; name: string; code: string };
  route: { id: string; name: string | null } | null;
  area: { id: string; name: string | null } | null;
  deliveryAddress: string | null;
  amount: number;
  quantity: number;
  weightKg: number;
  volumeLtr: number;
  /** Vehicle Planning Phase 6C — orders.delivered_at, the authoritative source; never derived from latestEvent. */
  deliveredAt: string | null;
  /** The most recent delivery_events row for this order, or null if none has ever been recorded — supporting evidence only, never a second status. */
  latestEvent: DeliveryLatestEvent | null;
  /** True only while latestEvent is FAILED/SKIPPED AND status is still DISPATCHED/OUT_FOR_DELIVERY — a later Delivered or Cancelled resolves this automatically, without deleting the event history. */
  needsReconciliation: boolean;
  /**
   * Vehicle Planning Phase 6E3 — server-authoritative, evidence-count-based
   * only (see PodEvidenceService::derivePodStatus()'s own doc comment on
   * the backend for why an approved photo/signature exception is never
   * inferred from delivery_events.notes free text). Never compute this
   * client-side from other fields — always the value the server returned.
   */
  podStatus: PodStatus;
  /**
   * Vehicle Planning Phase 7E3G — null for a first-time order that was
   * never released/re-planned; the most recently released historical
   * plan's own plan_number otherwise (never the original Plan A in a
   * repeated re-plan chain — always the latest release). Purely additive
   * display; quantity/weightKg/volumeLtr above are already snapshot-aware
   * (Phase 7E3C1) regardless of this field.
   */
  previousPlanNumber: string | null;
}

/** Vehicle Planning Phase 6E3 — see VehiclePlanOrder.podStatus's own doc comment. */
export type PodStatus = 'COMPLETE' | 'PARTIAL' | 'MISSING' | 'NOT_APPLICABLE';

/** Vehicle Planning Phase 6C — one row of the Admin-facing delivery-event history panel. Deliberately excludes idempotencyKey/requestFingerprint/recordedByUserId/recipientPhone — see VehiclePlanService::deliveryEvents()'s own doc comment for why. */
export interface DeliveryEvent {
  id: string;
  eventType: 'ARRIVED' | 'DELIVERED' | 'FAILED' | 'SKIPPED';
  orderId: string | null;
  vehiclePlanStopId: string;
  driverName: string | null;
  driverCode: string | null;
  occurredAt: string;
  failureReason: string | null;
  notes: string | null;
  recipientName: string | null;
}

/** Ordered created_at DESC, id DESC (deterministic even for equal timestamps). `hasMore` is honest — the list is never silently truncated without saying so. */
/** Vehicle Planning Phase 6C history-pagination gate — pass verbatim as `cursor` to GET /vehicle-plans/{id}/delivery-events to retrieve the next page; never constructed client-side. */
export interface DeliveryEventHistory {
  total: number;
  hasMore: boolean;
  nextCursor: string | null;
  events: DeliveryEvent[];
}

/**
 * A physical delivery stop — Vehicle Planning Phase 5B/5C. Mirrored exactly
 * against VehiclePlanService::detail()'s actual `stops` array (read 2026-09-08
 * directly from source, not the earlier Phase 5B design doc, which described
 * a richer shape than what shipped): the backend returns only bare
 * `orderIds`, no per-stop aggregate/count/value/locationAvailable fields —
 * those are derived client-side in VehiclePlanDetailPage from the sibling
 * `orders[]` array, which already carries amount/quantity/weightKg/volumeLtr
 * per order.
 */
export interface VehiclePlanStop {
  id: string;
  sequence: number;
  retailer: { id: string; name: string; code: string };
  deliveryAddressId: string | null;
  deliveryAddress: string | null;
  latitude: number | null;
  longitude: number | null;
  orderIds: string[];
}

export interface ProductLoadingRow {
  productId: string;
  productName: string;
  sku: string;
  unit: string;
  totalQuantity: number;
  totalWeightKg: number;
  totalVolumeLtr: number;
}

/**
 * Vehicle Planning Phase 6D1 — one unresolved order as it stood AT THE
 * MOMENT a plan was completed. Frozen history, not live status: an order
 * listed here may since have been delivered or cancelled through the
 * ordinary Order Detail workflow — that's why VehiclePlanDetail also
 * carries its own always-live `deliveryProgress` separately, and this
 * snapshot is never re-derived or updated after completion.
 */
export interface CompletionSnapshotEntry {
  orderId: string;
  orderNumber: string;
  status: string;
  latestEventType: 'FAILED' | 'SKIPPED' | null;
  latestEventReason: string | null;
  latestEventAt: string | null;
}

export interface VehiclePlanDetail {
  id: string;
  planNumber: string;
  planDate: string;
  vehicleId: string;
  /** Present only when this plan is linked to a Driver Master row (Vehicle Planning Phase 5A) — legacy/historical plans have this null and rely purely on the driverName/driverPhone snapshot below, which is always the display source of truth regardless. */
  driverId: string | null;
  driverName: string;
  driverPhone: string;
  vehicleRegistrationNumber: string;
  vehicleType: string | null;
  vehicleMaxWeightKg: number;
  vehicleMaxVolumeLtr: number;
  primaryRouteId: string | null;
  primaryAreaId: string | null;
  primaryRouteName: string | null;
  primaryAreaName: string | null;
  /** Present only when a Godown Master row is assigned (Vehicle Planning Phase 5E) — the dispatch* fields below are a snapshot taken at assignment time and are the permanent display source of truth, never re-joined to the live godown row. */
  godownId: string | null;
  dispatchLocationName: string | null;
  dispatchAddress: string | null;
  dispatchLatitude: number | null;
  dispatchLongitude: number | null;
  status: 'DRAFT' | 'PLANNED' | 'DISPATCHED' | 'COMPLETED' | 'CANCELLED';
  notes: string | null;
  plannedAt: string | null;
  dispatchedAt: string | null;
  completedAt: string | null;
  /** Vehicle Planning Phase 6D1 — always server-derived (Auth::id() at completion time); never client-supplied. */
  completedByUserId: string | null;
  /** Resolved display name for completedByUserId, or null for a legacy plan with no completion recorded. */
  completedByName: string | null;
  /** Optional for a clean completion, required by the server when unresolved orders existed at completion time. */
  completionNotes: string | null;
  /** Null for a clean completion. Immutable once set — see CompletionSnapshotEntry's own doc comment. */
  completionSnapshot: CompletionSnapshotEntry[] | null;
  cancelledAt: string | null;
  cancelReason: string | null;
  createdAt: string;
  updatedAt: string;
  summary: VehiclePlanSummary;
  capacity: VehiclePlanCapacity;
  orders: VehiclePlanOrder[];
  stops: VehiclePlanStop[];
  productLoadingSummary: ProductLoadingRow[];
  /** Vehicle Planning Phase 6C — derived live from orders.status + delivery_events on every read, never a stored counter. */
  deliveryProgress: DeliveryProgress;
  deliveryEvents: DeliveryEventHistory;
}
