import { describe, expect, it } from 'vitest';
import {
  normalizeDriverTripDetail,
  normalizeDriverTripItem,
  normalizeEligibleOrder,
  type LegacyDriverTripDetail,
  type LegacyEligibleOrder,
} from '@/lib/legacyContract';

/** Vehicle Planning Phase 7G4 — legacy-contract normalizers (older production backend shapes). */

// The EXACT item shape the currently-deployed production DriverPortalService returns: no thisTrip* keys.
const legacyItem = {
  orderItemId: 'oi1', productName: 'P', sku: 'S', unit: 'PCS',
  quantity: 10, cumulativeDeliveredQty: 4, remainingQty: 6,
};

describe('normalizeDriverTripItem', () => {
  it('collapses per-trip figures to the global figures when the backend omits them', () => {
    const out = normalizeDriverTripItem(legacyItem);
    expect(out.thisTripPlannedQty).toBe(10);
    expect(out.thisTripRemainingQty).toBe(6);
    expect(out.thisTripDeliveredQty).toBe(0);
    expect(out.thisTripRejectedQty).toBe(0);
    expect(out.thisTripConsumedQty).toBe(0);
    expect(Math.min(out.remainingQty, out.thisTripRemainingQty)).toBe(6); // never NaN
  });

  it('passes real values through unchanged — including a legitimate zero', () => {
    const out = normalizeDriverTripItem({
      ...legacyItem,
      thisTripPlannedQty: 0, thisTripDeliveredQty: 0, thisTripRejectedQty: 0,
      thisTripConsumedQty: 0, thisTripRemainingQty: 0,
    });
    expect(out.thisTripPlannedQty).toBe(0);
    expect(out.thisTripRemainingQty).toBe(0);
  });

  it('does not mutate its input', () => {
    const input = { ...legacyItem };
    normalizeDriverTripItem(input);
    expect(input).toEqual(legacyItem);
  });
});

describe('normalizeDriverTripDetail', () => {
  it('normalizes every item of every order of every stop and keeps everything else', () => {
    const raw = {
      id: 'p1', planNumber: 'VP/1', status: 'DISPATCHED',
      stops: [
        { id: 's1', orders: [{ orderId: 'o1', status: 'DISPATCHED', items: [legacyItem] }] },
        { id: 's2', orders: [{ orderId: 'o2', status: 'DISPATCHED', items: [{ ...legacyItem, orderItemId: 'oi2' }] }] },
      ],
    } as unknown as LegacyDriverTripDetail;
    const out = normalizeDriverTripDetail(raw);
    expect(out.id).toBe('p1');
    expect(out.stops[0].orders[0].items[0].thisTripRemainingQty).toBe(6);
    expect(out.stops[1].orders[0].items[0].thisTripPlannedQty).toBe(10);
    expect(out.stops[1].orders[0].orderId).toBe('o2');
  });
});

describe('normalizeEligibleOrder', () => {
  // The EXACT shape production eligible-orders returns today: totals only.
  const legacyRow = {
    orderId: 'o1', orderNumber: 'SO/1', totalAmount: 1000,
    totalQuantity: 10, totalWeightKg: 50, totalVolumeLtr: 20,
  } as unknown as LegacyEligibleOrder;

  it('defaults planning/remaining to the totals and previousPlanNumber to null', () => {
    const out = normalizeEligibleOrder(legacyRow);
    expect(out.planningQuantity).toBe(10);
    expect(out.planningWeightKg).toBe(50);
    expect(out.planningVolumeLtr).toBe(20);
    expect(out.remainingQuantity).toBe(10);
    expect(out.remainingWeightKg).toBe(50);
    expect(out.remainingVolumeLtr).toBe(20);
    expect(out.previousPlanNumber).toBeNull();
  });

  it('keeps a real re-plan row untouched (planning differs from total)', () => {
    const out = normalizeEligibleOrder({
      ...legacyRow,
      remainingQuantity: 4, remainingWeightKg: 20, remainingVolumeLtr: 8,
      planningQuantity: 4, planningWeightKg: 20, planningVolumeLtr: 8,
      previousPlanNumber: 'VP/2026-27/00007',
    });
    expect(out.planningQuantity).toBe(4);
    expect(out.planningWeightKg).toBe(20);
    expect(out.previousPlanNumber).toBe('VP/2026-27/00007');
  });
});
