/**
 * Driver Portal (Vehicle Planning Phase 5D) — shared response shapes.
 *
 * Mirrored exactly against DriverPortalService's actual return arrays, not
 * guessed and not reused from the Admin VehiclePlanDetail shape — the
 * Driver Portal backend is a deliberately separate, minimal projection
 * (see that service's own doc comment for why), so these types are their
 * own thing too.
 */

export type VehiclePlanStatus = 'DRAFT' | 'PLANNED' | 'DISPATCHED' | 'COMPLETED' | 'CANCELLED';

export interface DriverTripListItem {
  id: string;
  planNumber: string;
  planDate: string;
  status: VehiclePlanStatus;
  vehicleRegistrationNumber: string;
  vehicleType: string | null;
  driverName: string;
  driverPhone: string;
  routeName: string | null;
  areaName: string | null;
  stopCount: number;
  stopsWithGps: number;
  stopsMissingGps: number;
  orderCount: number;
  totalValue: number;
}

/**
 * Vehicle Planning Phase 7D — `orderItemId`/`cumulativeDeliveredQty`/
 * `remainingQty` are additive fields DriverPortalService::itemsByOrder()
 * now also returns (a read-only backend addition, Phase 7C's write logic
 * untouched). `remainingQty` is server-authoritative — never recomputed
 * client-side from `quantity` alone, since a prior delivery attempt may
 * already have reduced it. These three fields keep this EXACT global
 * (not closure-aware) meaning even after Phase 7E3F — see the five
 * `thisTrip*` fields below for the new, separate, THIS-PLAN-ONLY figures.
 *
 * Vehicle Planning Phase 7E3F — five additive `thisTrip*` fields:
 * membership-snapshot-derived planned qty for THIS vehicle plan, and
 * delivered/rejected/consumed/remaining scoped to delivery events recorded
 * against THIS plan only (a previous plan's own delivery never counts).
 * `thisTripConsumedQty = thisTripDeliveredQty + thisTripRejectedQty` — a
 * rejected unit still physically consumed capacity from this trip's
 * planned load, even though it was not globally "delivered". Server-
 * authoritative, always present on every item row (never optional) —
 * DriverPortalService::itemsByOrder()/presentQuantityAwareOutcome() always
 * populate them, including `0` for an omitted-from-snapshot item.
 */
export interface DriverTripOrderItem {
  orderItemId: string;
  productName: string;
  sku: string;
  unit: string;
  quantity: number;
  cumulativeDeliveredQty: number;
  remainingQty: number;
  thisTripPlannedQty: number;
  thisTripDeliveredQty: number;
  thisTripRejectedQty: number;
  thisTripConsumedQty: number;
  thisTripRemainingQty: number;
}

/** Vehicle Planning Phase 6B — one of the three deliberate order-level outcomes a Driver can record. */
export type DeliveryAction = 'DELIVERED' | 'FAILED' | 'SKIPPED';

/** The full event-type vocabulary, including the stop-level ARRIVED event this type alone never represents (see DriverTripStop.arrivedAt instead). */
export type DeliveryEventType = 'ARRIVED' | DeliveryAction;

export interface DeliveryLatestEvent {
  type: DeliveryEventType;
  occurredAt: string;
  reason: string | null;
  notes: string | null;
}

export interface DriverTripOrder {
  orderId: string;
  orderNumber: string;
  items: DriverTripOrderItem[];
  /** The order's own current, authoritative status (orders.status) — never a second, competing value. */
  status: string;
  /** Which of DELIVERED/FAILED/SKIPPED this order may currently be actioned with — a display hint only; the server independently re-derives and re-checks the same condition under lock. */
  allowedActions: DeliveryAction[];
  deliveredAt: string | null;
  latestEvent: DeliveryLatestEvent | null;
  /** True when the latest event is FAILED/SKIPPED and the order hasn't moved on — flags it as awaiting Admin reconciliation (a later phase), never resolved by the Driver. */
  needsReconciliation: boolean;
}

export interface DriverTripStop {
  id: string;
  sequence: number;
  retailer: { id: string; name: string; code: string };
  deliveryAddress: string | null;
  latitude: number | null;
  longitude: number | null;
  locationAvailable: boolean;
  retailerPhone: string | null;
  /** Server timestamp of the stop-level ARRIVED event, or null if not yet recorded. */
  arrivedAt: string | null;
  /** Whether recording an arrival is currently available — a display hint only, mirroring allowedActions above. */
  canRecordArrival: boolean;
  orders: DriverTripOrder[];
  orderCount: number;
  value: number;
  quantity: number;
  weightKg: number;
  volumeLtr: number;
}

/** The trip's starting/dispatch godown (Vehicle Planning Phase 5E) — null on a legacy plan with no godown assigned. */
export interface DriverTripStartingLocation {
  name: string;
  address: string | null;
  latitude: number | null;
  longitude: number | null;
  locationAvailable: boolean;
}

/**
 * Vehicle Planning Phase 6E1/6E2 — the exact shape DriverPortalService::
 * deliverOrder()/failOrder()/skipOrder() themselves return (the WRITE
 * response), mirrored against presentSingleOrderOutcome()'s real return
 * array — distinct from DriverTripOrder above, which is the READ-list/
 * detail shape and has no `eventId` field at all (only the write response
 * carries it).
 *
 * `eventId` is the exact, server-committed delivery_events.id this
 * specific request is responsible for — or explicitly `null` when this
 * call matched no row of its own (a new-key replay against an
 * already-DELIVERED order). Never treated as "the latest event" or
 * substituted with a guess when null — see usePodDeliveryWorkflow's own
 * doc comment for the safe recovery path.
 */
/**
 * Vehicle Planning Phase 7D — one order_item's quantity state as of THIS
 * response, mirrored against DriverPortalService::presentQuantityAwareOutcome()'s
 * real `items` array. Present only on a quantity-aware (items-bearing)
 * request's response.
 */
/**
 * Vehicle Planning Phase 7E3F — same five additive `thisTrip*` fields as
 * DriverTripOrderItem above, always present (server-authoritative, reflect
 * the event this response is reporting, never stale pre-write values).
 */
export interface DeliveryItemProgress {
  orderItemId: string;
  orderedQty: number;
  cumulativeDeliveredQty: number;
  remainingQty: number;
  thisTripPlannedQty: number;
  thisTripDeliveredQty: number;
  thisTripRejectedQty: number;
  thisTripConsumedQty: number;
  thisTripRemainingQty: number;
}

/** Vehicle Planning Phase 7D — the four values DeliveryItemProgressService::deliveryProgress() can return. */
export type DeliveryProgress = 'NONE' | 'PENDING' | 'PARTIAL' | 'FULL';

export interface DeliveryActionResult {
  orderId: string;
  status: string;
  allowedActions: DeliveryAction[];
  deliveredAt: string | null;
  eventId: string | null;
  latestEvent: DeliveryLatestEvent | null;
  needsReconciliation: boolean;
  /**
   * Vehicle Planning Phase 7D — present only when the request included
   * `items` (the quantity-aware path). Absent (undefined) for a legacy
   * whole-order response — never present-but-null, matching how the
   * backend only ever adds these keys inside the `items !== null` branch.
   */
  deliveryProgress?: DeliveryProgress;
  items?: DeliveryItemProgress[];
}

export interface DriverTripDetail {
  id: string;
  planNumber: string;
  planDate: string;
  status: VehiclePlanStatus;
  vehicleRegistrationNumber: string;
  vehicleType: string | null;
  driverName: string;
  driverPhone: string;
  routeName: string | null;
  areaName: string | null;
  stopCount: number;
  orderCount: number;
  stops: DriverTripStop[];
  startingLocation: DriverTripStartingLocation | null;
}
