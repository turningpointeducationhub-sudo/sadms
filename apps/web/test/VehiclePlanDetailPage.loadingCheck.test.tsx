import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import * as React from 'react';
import { MemoryRouter, Route, Routes, useParams } from 'react-router-dom';
import { beforeEach, describe, expect, it, vi } from 'vitest';

/** P28d — Vehicle Plan detail: loading check card, gated Dispatch, dispatch review and emergency bypass (fixture from VehiclePlanDetailPage.test.tsx). */

const apiGet = vi.fn();
const apiPatch = vi.fn();
const apiPost = vi.fn();
const apiDelete = vi.fn();

vi.mock('@/lib/api', async () => {
  const actual = await vi.importActual<typeof import('@/lib/api')>('@/lib/api');
  return {
    ...actual,
    apiGet: (...args: unknown[]) => apiGet(...args),
    apiPatch: (...args: unknown[]) => apiPatch(...args),
    apiPost: (...args: unknown[]) => apiPost(...args),
    apiDelete: (...args: unknown[]) => apiDelete(...args),
  };
});

vi.mock('sonner', () => ({
  toast: { success: vi.fn(), error: vi.fn(), warning: vi.fn() },
}));

const { VehiclePlanDetailPage } = await import('@/pages/VehiclePlanDetailPage');
const { toast } = await import('sonner');

const DRIVER_1 = { id: 'drv1', code: 'DRV-1', name: 'Suresh Kumar', phone: '9123456780', licenseNumber: null };
const GODOWN_1 = { id: 'gd1', code: 'GDN-1', name: 'Main Warehouse', address: '1 Depot Road', latitude: 18.52, longitude: 73.85, isDefault: true };

function planDetail(overrides: Record<string, unknown> = {}) {
  return {
    id: 'p1', planNumber: 'VP/2026-27/00001', planDate: '2026-09-10',
    vehicleId: 'veh1', driverId: null, driverName: 'Ramesh', driverPhone: '9876543210',
    vehicleRegistrationNumber: 'MH12AB1234', vehicleType: 'TRUCK',
    vehicleMaxWeightKg: 1000, vehicleMaxVolumeLtr: 500,
    primaryRouteId: 'rt1', primaryAreaId: 'a1', primaryRouteName: 'Route One', primaryAreaName: 'North Zone',
    godownId: null, dispatchLocationName: null, dispatchAddress: null, dispatchLatitude: null, dispatchLongitude: null,
    status: 'DRAFT', notes: 'Handle with care', plannedAt: null, dispatchedAt: null, completedAt: null,
    // Vehicle Planning Phase 6D1/6D2
    completedByUserId: null, completedByName: null, completionNotes: null, completionSnapshot: null,
    cancelledAt: null, cancelReason: null, createdAt: '2026-09-01T10:00:00.000Z', updatedAt: '2026-09-01T10:00:00.000Z',
    summary: { orderCount: 1, retailerCount: 1, totalValue: 1000, totalQuantity: 10, totalWeightKg: 50, totalVolumeLtr: 20 },
    capacity: { maxWeightKg: 1000, maxVolumeLtr: 500, weightUtilization: 5, volumeUtilization: 4, weightOverCapacity: false, volumeOverCapacity: false },
    orders: [
      {
        sequence: 1, orderId: 'o1', orderNumber: 'SO/1', status: 'APPROVED',
        retailer: { id: 'r1', name: 'Shop One', code: 'SHOP1' }, route: { id: 'rt1', name: 'Route One' },
        area: { id: 'a1', name: 'North Zone' }, deliveryAddress: null,
        amount: 1000, quantity: 10, weightKg: 50, volumeLtr: 20,
        // Vehicle Planning Phase 6C — default fixture has no delivery
        // activity yet, matching a plan that has never been dispatched.
        deliveredAt: null, latestEvent: null, needsReconciliation: false,
        // Vehicle Planning Phase 6E3 — default fixture order is APPROVED,
        // never delivered, so podStatus is NOT_APPLICABLE by default.
        podStatus: 'NOT_APPLICABLE',
      },
    ],
    stops: [],
    productLoadingSummary: [
      { productId: 'prod1', productName: 'Test Product', sku: 'SKU1', unit: 'KG', totalQuantity: 10, totalWeightKg: 50, totalVolumeLtr: 20 },
    ],
    // Vehicle Planning Phase 6C
    deliveryProgress: { totalOrders: 1, delivered: 0, pending: 1, exceptions: 0, cancelled: 0, totalStops: 0, stopsArrived: 0 },
    deliveryEvents: { total: 0, hasMore: false, nextCursor: null, events: [] },
    ...overrides,
  };
}

/** Stands in for OrderDetailPage — only proves navigation landed on the right order id, never renders the real page. */
function OrderDetailStub() {
  const { id } = useParams();
  return <div>{`ORDER_DETAIL:${id}`}</div>;
}

/**
 * extraGet — Vehicle Planning Phase 6E3: an optional map of additional
 * exact-URL responses (e.g. the pod-evidence endpoint), merged in without
 * disturbing the four pre-existing branches every other test in this file
 * already relies on.
 */
function setup(plan = planDetail(), extraGet: Record<string, unknown> = {}) {
  apiGet.mockImplementation((url: string) => {
    if (url === '/vehicle-plans/p1') return Promise.resolve(plan);
    if (url === '/vehicles/options') return Promise.resolve([]);
    if (url === '/drivers/options') return Promise.resolve([DRIVER_1]);
    if (url === '/godowns/options') return Promise.resolve([GODOWN_1]);
    if (Object.prototype.hasOwnProperty.call(extraGet, url)) return Promise.resolve(extraGet[url]);
    return Promise.resolve([]);
  });

  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  return {
    client,
    ...render(
    <QueryClientProvider client={client}>
      <MemoryRouter initialEntries={['/vehicle-plans/p1']}>
        <Routes>
          <Route path="/vehicle-plans/:id" element={<VehiclePlanDetailPage />} />
          <Route path="/orders/:id" element={<OrderDetailStub />} />
        </Routes>
      </MemoryRouter>
    </QueryClientProvider>,
    ),
  };
}

const T_CHECKED = new Date(Date.now() - 15 * 60000).toISOString().replace('T', ' ').replace('Z', '');
function lstate(overrides: Record<string, unknown> = {}) {
  return {
    planId: 'p1', planNumber: 'VP/2026-27/00001', planStatus: 'PLANNED', contentVersion: 3,
    gate: { live: true, goLiveAt: '2026-10-22 04:00:00.000' }, bypass: null, canRecordCheck: true, goneOrders: [],
    lines: [
      { vehiclePlanOrderItemId: 'vpoi1', orderId: 'o1', orderNumber: 'SO/1', retailerName: 'Shop One', productName: 'Fictional Rice', sku: 'F-R', unit: 'KG', unitDecimals: 3, plannedQty: 10 },
      { vehiclePlanOrderItemId: 'vpoi2', orderId: 'o1', orderNumber: 'SO/1', retailerName: 'Shop One', productName: 'Fictional Atta', sku: 'F-A', unit: 'BAG', unitDecimals: 0, plannedQty: 3 },
    ],
    activeCheck: null, dispatchable: false, dispatchRequiresCheck: true,
    dispatchBlockedReason: 'Confirm loaded quantities first: no loading check has been recorded for this plan.',
    history: [], evidence: { evidence: 'NOT_DISPATCHED', label: 'Planned quantities — loading is checked before dispatch' }, replayed: false,
    ...overrides,
  };
}
const matched = (applies = true, reasons: string[] = []) => ({
  id: 'lc2', checkNo: 2, label: 'LC-2', result: 'MATCHED', checkedAt: T_CHECKED, checkedByName: 'Admin One', note: null, planContentVersion: 3,
  active: true, supersededAt: null, supersededReason: null, supersededText: null, usedForDispatchAt: null, shortLines: [], lineCount: 2, applies, reasons,
});
const planned = () => planDetail({ status: 'PLANNED', plannedAt: '2026-10-22T04:00:00.000Z', orders: planDetail().orders.map((o) => ({ ...o, status: 'PACKED' })) });

describe('VehiclePlanDetailPage — P28d loading check before dispatch', () => {
  beforeEach(() => { apiGet.mockReset(); apiPatch.mockReset(); apiPost.mockReset(); apiDelete.mockReset(); });

  it('no check yet: "Loading not checked", Dispatch Vehicle disabled with the reason, Confirm Loaded Quantities offered', async () => {
    setup(planned(), { '/vehicle-plans/p1/loading-checks': lstate() });
    expect(await screen.findByText('Loading not checked')).toBeInTheDocument();
    const dispatch = screen.getByRole('button', { name: /^dispatch vehicle$/i });
    expect(dispatch).toBeDisabled();
    expect(dispatch.getAttribute('title')).toMatch(/Confirm loaded quantities first/);
    expect(screen.getByRole('button', { name: /confirm loaded quantities/i })).toBeEnabled();
  });

  it('never checked: says no check has been recorded (and nothing about an earlier check)', async () => {
    setup(planned(), { '/vehicle-plans/p1/loading-checks': lstate() });
    expect(await screen.findByText('Dispatch is blocked: Confirm loaded quantities first: no loading check has been recorded for this plan.')).toBeInTheDocument();
    expect(screen.queryByText(/No current valid/)).toBeNull();
    expect(screen.queryByRole('heading', { name: 'History' })).toBeNull();
  });

  it('reopened after earlier checks: "No current valid loading check …", never "no loading check has been recorded"; history still listed', async () => {
    const lc1 = { ...matched(false), id: 'lc1', checkNo: 1, label: 'LC-1', result: 'SHORT', active: false, supersededReason: 'NEWER_CHECK', supersededText: 'replaced by LC-2' };
    const lc2 = { ...matched(false), active: false, supersededReason: 'PLAN_REOPENED', supersededText: 'the plan was reopened to Draft' };
    const reason = 'No current valid loading check. Confirm loaded quantities again before dispatch.';
    setup(planned(), { '/vehicle-plans/p1/loading-checks': lstate({ history: [lc2, lc1], dispatchBlockedReason: reason }) });
    expect(await screen.findByText('No current valid check')).toBeInTheDocument();
    expect(screen.getByText(`Dispatch is blocked: ${reason}`)).toBeInTheDocument();
    expect(screen.queryByText(/no loading check has been recorded/i)).toBeNull();
    expect(screen.queryByText('Loading not checked')).toBeNull();
    expect(screen.getByText(/the plan was reopened to Draft/)).toBeInTheDocument();
    const dispatch = screen.getByRole('button', { name: /^dispatch vehicle$/i });
    expect(dispatch).toBeDisabled();
    expect(dispatch.getAttribute('title')).toBe(reason);
    expect(screen.getByRole('button', { name: /confirm loaded quantities/i })).toBeEnabled();
  });

  it('a current Matched check: dispatch review shows who confirmed, when and how long ago; posts the exact check with a retry key', async () => {
    apiPost.mockResolvedValue({});
    setup(planned(), { '/vehicle-plans/p1/loading-checks': lstate({ activeCheck: matched(), dispatchable: true, dispatchBlockedReason: null }) });
    expect(await screen.findByText('Loading matched · LC-2')).toBeInTheDocument();
    await userEvent.setup().click(screen.getByRole('button', { name: /^dispatch vehicle$/i }));
    const dialog = await screen.findByRole('dialog');
    expect(within(dialog).getByText(/LC-2 · matched · 2 line\(s\)/)).toBeInTheDocument();
    expect(within(dialog).getByText(/Admin One/)).toBeInTheDocument();
    expect(within(dialog).getByText(/checked 15 min ago/)).toBeInTheDocument();
    await userEvent.setup().click(within(dialog).getByRole('button', { name: /^dispatch vehicle$/i }));
    expect(apiPost).toHaveBeenCalledWith('/vehicle-plans/p1/dispatch', expect.objectContaining({ loadingCheckId: 'lc2', idempotencyKey: expect.stringMatching(/^[0-9a-f-]{36}$/) }));
    expect(apiPost.mock.calls[0][1].emergencyBypass).toBeUndefined();
  });

  it('a check that no longer applies (order cancelled after it) is shown as out of date, never as the current Matched check', async () => {
    setup(planned(), { '/vehicle-plans/p1/loading-checks': lstate({
      activeCheck: matched(false, ['LC-2 is no longer valid: order SO/1 was cancelled after loading was confirmed. Reopen the plan to Draft and remove it.']),
      dispatchBlockedReason: 'LC-2 is no longer valid: order SO/1 was cancelled after loading was confirmed. Reopen the plan to Draft and remove it. Check loading again before dispatch.',
      goneOrders: ['SO/1'], canRecordCheck: false }) });
    expect(await screen.findByText('LC-2 out of date — recheck required')).toBeInTheDocument();
    expect(screen.queryByText('Loading matched · LC-2')).toBeNull();
    expect(screen.queryByText(/Loading confirmed\./)).toBeNull();
    expect(screen.getByRole('button', { name: /^dispatch vehicle$/i })).toBeDisabled();
    expect(screen.getByRole('button', { name: /confirm loaded quantities/i })).toBeDisabled();
  });

  it('a SHORT check: kept as history, dispatch blocked, the two ways forward, and no automatic reduction', async () => {
    const short = { ...matched(false, ['LC-1 is short (Fictional Atta 2 of 3 BAG).']), id: 'lc1', checkNo: 1, label: 'LC-1', result: 'SHORT',
      shortLines: [{ orderNumber: 'SO/1', productName: 'Fictional Atta', unit: 'BAG', plannedQty: 3, loadedQty: 2 }] };
    setup(planned(), { '/vehicle-plans/p1/loading-checks': lstate({ activeCheck: short, history: [short], dispatchBlockedReason: 'LC-1 is short (Fictional Atta 2 of 3 BAG). Check loading again before dispatch.' }) });
    expect(await screen.findByText('Short · LC-1')).toBeInTheDocument();
    expect(screen.getByText(/Wait until the goods are in the godown/)).toBeInTheDocument();
    expect(screen.getByText(/reopen the plan to Draft and change it/i)).toBeInTheDocument();
    expect(screen.getByText(/never reduces an order or invoice/)).toBeInTheDocument();
    expect(screen.getByText(/Fictional Atta 2 of 3 BAG/, { selector: 'li' })).toBeInTheDocument();
    expect(screen.getByRole('button', { name: /^dispatch vehicle$/i })).toBeDisabled();
  });

  it('emergency bypass in force and no current check: clear warning; the dialog offers only "Dispatch under emergency bypass", which says so in the request', async () => {
    apiPost.mockResolvedValue({});
    const bypass = { id: 'w1', enabledAt: '2026-10-22 05:00:00.000', expiresAt: '2026-10-22 07:00:00.000', reason: 'loading screen defect', authorisedBy: 'Owner' };
    setup(planned(), { '/vehicle-plans/p1/loading-checks': lstate({ bypass }) });
    expect((await screen.findAllByText(/Emergency mode: loading-check bypass is in force/)).length).toBeGreaterThan(0);
    expect(screen.getAllByText(/Loading not verified — emergency bypass/).length).toBeGreaterThan(0);
    expect(screen.queryByText(/^Dispatch is blocked/)).toBeNull();
    expect(screen.getByText(/only while the\s+emergency bypass is in force/)).toBeInTheDocument();
    await userEvent.setup().click(screen.getByRole('button', { name: /^dispatch vehicle$/i }));
    const dialog = await screen.findByRole('dialog');
    expect(within(dialog).queryByRole('button', { name: /^dispatch vehicle$/i })).toBeNull();
    await userEvent.setup().click(within(dialog).getByRole('button', { name: /dispatch under emergency bypass/i }));
    expect(apiPost).toHaveBeenCalledWith('/vehicle-plans/p1/dispatch', expect.objectContaining({ emergencyBypass: true, loadingCheckId: undefined }));
  });

  it('an older backend without the loading endpoint (404): no card, dispatch exactly as before (no body)', async () => {
    apiPost.mockResolvedValue({});
    const err = Object.assign(new Error('Not found'), { isAxiosError: true, response: { status: 404 } });
    setup(planned());
    apiGet.mockImplementation((url: string) => (url === '/vehicle-plans/p1/loading-checks' ? Promise.reject(err) : url === '/vehicle-plans/p1' ? Promise.resolve(planned()) : Promise.resolve([])));
    await screen.findByText('VP/2026-27/00001');
    expect(screen.queryByText('Loading check')).toBeNull();
    await userEvent.setup().click(screen.getByRole('button', { name: /^dispatch vehicle$/i }));
    await userEvent.setup().click(within(await screen.findByRole('dialog')).getByRole('button', { name: /^dispatch vehicle$/i }));
    expect(apiPost).toHaveBeenCalledWith('/vehicle-plans/p1/dispatch');
  });

  it('after dispatch: the card shows what was recorded (confirmed check)', async () => {
    setup(planDetail({ status: 'DISPATCHED', dispatchedAt: '2026-10-22T05:00:00.000Z' }), { '/vehicle-plans/p1/loading-checks': lstate({ planStatus: 'DISPATCHED',
      evidence: { evidence: 'CONFIRMED', label: 'Loaded: confirmed LC-3 by Admin One — every line as planned', checkLabel: 'LC-3' } }) });
    expect(await screen.findByText('Loaded: confirmed LC-3 by Admin One — every line as planned')).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /confirm loaded quantities/i })).toBeNull();
  });
});
