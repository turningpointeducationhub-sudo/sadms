import type { DriverTripDetail, DriverTripOrder, DriverTripOrderItem, DriverTripStop } from '@/types/driverPortal';
import type { EligibleOrder } from '@/types/vehiclePlans';

/**
 * Vehicle Planning Phase 7G4 — legacy-contract compatibility.
 *
 * The production backend can be OLDER than the frontend build (the frontend
 * ships first; some backend phases are intentionally undeployed). The types
 * in this codebase document the NEWER contract, where these fields are
 * always present, so a response from an older backend must be normalized at
 * the single point it enters the app (a query `select`) — never patched at
 * each read site. Same approach as the Phase 7G3 reconciliation hotfix.
 *
 * Rules:
 *   - Every fallback applies ONLY when the field is absent (`??`). A real
 *     value from a newer backend always passes through unchanged, zero
 *     included.
 *   - A fallback reproduces exactly what the older backend enforces, so the
 *     UI never claims a tighter or looser limit than the server: an older
 *     backend only enforces the global cumulative cap, so "this trip" limits
 *     collapse to the global figures.
 *   - No money or stock value is computed here.
 */

type DriverTripItemNewKeys =
  | 'thisTripPlannedQty'
  | 'thisTripDeliveredQty'
  | 'thisTripRejectedQty'
  | 'thisTripConsumedQty'
  | 'thisTripRemainingQty';

/** Phase 7E3F fields are absent from an older Driver Portal backend. */
type LegacyDriverTripOrderItem = Omit<DriverTripOrderItem, DriverTripItemNewKeys>
  & Partial<Pick<DriverTripOrderItem, DriverTripItemNewKeys>>;
type LegacyDriverTripOrder = Omit<DriverTripOrder, 'items'> & { items: LegacyDriverTripOrderItem[] };
type LegacyDriverTripStop = Omit<DriverTripStop, 'orders'> & { orders: LegacyDriverTripOrder[] };
export type LegacyDriverTripDetail = Omit<DriverTripDetail, 'stops'> & { stops: LegacyDriverTripStop[] };

/**
 * An older backend has no per-trip snapshot, so it is enforcing only the
 * global cap: planned = ordered quantity, remaining = the global remaining,
 * nothing attributed to this trip yet. That also makes the per-trip
 * breakdown row (which only shows when trip figures differ from the global
 * ones) correctly stay hidden.
 */
export function normalizeDriverTripItem(item: LegacyDriverTripOrderItem): DriverTripOrderItem {
  return {
    ...item,
    thisTripPlannedQty: item.thisTripPlannedQty ?? item.quantity,
    thisTripDeliveredQty: item.thisTripDeliveredQty ?? 0,
    thisTripRejectedQty: item.thisTripRejectedQty ?? 0,
    thisTripConsumedQty: item.thisTripConsumedQty ?? 0,
    thisTripRemainingQty: item.thisTripRemainingQty ?? item.remainingQty,
  };
}

export function normalizeDriverTripDetail(raw: LegacyDriverTripDetail): DriverTripDetail {
  return {
    ...raw,
    stops: raw.stops.map((stop) => ({
      ...stop,
      orders: stop.orders.map((order) => ({
        ...order,
        items: order.items.map(normalizeDriverTripItem),
      })),
    })),
  };
}

type EligibleOrderNewKeys =
  | 'remainingQuantity'
  | 'remainingWeightKg'
  | 'remainingVolumeLtr'
  | 'planningQuantity'
  | 'planningWeightKg'
  | 'planningVolumeLtr'
  | 'previousPlanNumber';

/** Phase 7E3D/7E3G fields are absent from an older eligible-orders backend. */
export type LegacyEligibleOrder = Omit<EligibleOrder, EligibleOrderNewKeys>
  & Partial<Pick<EligibleOrder, EligibleOrderNewKeys>>;

/**
 * An older backend only ever lists never-dispatched (FIRST_TIME) orders, for
 * which the newer contract defines remaining == planning == total and
 * previousPlanNumber == null — so those are exactly the fallbacks.
 */
export function normalizeEligibleOrder(row: LegacyEligibleOrder): EligibleOrder {
  return {
    ...row,
    remainingQuantity: row.remainingQuantity ?? row.totalQuantity,
    remainingWeightKg: row.remainingWeightKg ?? row.totalWeightKg,
    remainingVolumeLtr: row.remainingVolumeLtr ?? row.totalVolumeLtr,
    planningQuantity: row.planningQuantity ?? row.totalQuantity,
    planningWeightKg: row.planningWeightKg ?? row.totalWeightKg,
    planningVolumeLtr: row.planningVolumeLtr ?? row.totalVolumeLtr,
    previousPlanNumber: row.previousPlanNumber ?? null,
  };
}
