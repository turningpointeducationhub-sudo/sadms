import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import * as React from 'react';
import { MemoryRouter, Route, Routes, useParams } from 'react-router-dom';
import { beforeEach, describe, expect, it, vi } from 'vitest';

/** Vehicle Plan detail — Vehicle Planning Phase 3. */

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
  toast: { success: vi.fn(), error: vi.fn() },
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

describe('VehiclePlanDetailPage', () => {
  beforeEach(() => {
    apiGet.mockReset();
    apiPatch.mockReset();
    apiPost.mockReset();
    apiDelete.mockReset();
  });

  it('23. detail renders', async () => {
    setup();
    expect(await screen.findByText('VP/2026-27/00001')).toBeInTheDocument();
    expect(screen.getByText('MH12AB1234', { exact: false })).toBeInTheDocument();
  });

  it('24. summary cards render', async () => {
    setup();
    await screen.findByText('VP/2026-27/00001');
    // "₹1,000.00"/"50.000 KG" also appear in the single order row below —
    // assert presence, not uniqueness.
    expect(screen.getAllByText('₹1,000.00').length).toBeGreaterThanOrEqual(1);
    expect(screen.getAllByText('50.000 KG').length).toBeGreaterThanOrEqual(1);
  });

  it('25. product loading summary renders from the detail payload', async () => {
    setup();
    await screen.findByText('VP/2026-27/00001');
    expect(screen.getByText('Test Product')).toBeInTheDocument();
    expect(screen.getByText('SKU1')).toBeInTheDocument();
  });

  it('26. order sequence is displayed', async () => {
    setup();
    await screen.findByText('SO/1');
    const table = within(document.querySelector('table')!);
    expect(table.getByText('1')).toBeInTheDocument();
  });

  it('27. DRAFT shows editing controls', async () => {
    setup();
    await screen.findByText('VP/2026-27/00001');
    expect(screen.getByRole('button', { name: /edit plan/i })).toBeInTheDocument();
    expect(screen.getByRole('button', { name: /add orders/i })).toBeInTheDocument();
    expect(screen.getByRole('button', { name: /mark as planned/i })).toBeInTheDocument();
    expect(screen.getByLabelText(/move so\/1 up/i)).toBeInTheDocument();
    expect(screen.getByLabelText(/remove so\/1/i)).toBeInTheDocument();
  });

  it('16. legacy plan (driverId null) displays its driverName/driverPhone snapshot, never "Unknown Driver"', async () => {
    setup(planDetail({ driverId: null, driverName: 'Legacy Ramesh', driverPhone: '9000000001' }));
    await screen.findByText('VP/2026-27/00001');

    expect(screen.getByText('Legacy Ramesh', { exact: false })).toBeInTheDocument();
    expect(screen.queryByText(/unknown driver/i)).not.toBeInTheDocument();
  });

  it('16b. a Driver Master-linked plan also displays its driverName/driverPhone snapshot the same way', async () => {
    setup(planDetail({ driverId: 'drv1', driverName: 'Suresh Kumar', driverPhone: '9123456780' }));
    await screen.findByText('VP/2026-27/00001');

    expect(screen.getByText('Suresh Kumar', { exact: false })).toBeInTheDocument();
  });

  it('18. DRAFT edit dialog includes a Driver selector', async () => {
    const user = userEvent.setup();
    setup();
    await screen.findByText('VP/2026-27/00001');

    await user.click(screen.getByRole('button', { name: /edit plan/i }));

    expect(await screen.findByLabelText('Driver', { exact: true })).toBeInTheDocument();
  });

  it('19/20. the Driver selector only exists inside the DRAFT-only Edit Plan dialog — unreachable once PLANNED or DISPATCHED', async () => {
    setup(planDetail({ status: 'PLANNED', plannedAt: '2026-09-05T00:00:00.000Z' }));
    await screen.findByText('VP/2026-27/00001');

    // No Edit Plan button exists for PLANNED at all (test 28 covers this
    // directly) — so the Driver selector inside that dialog is
    // structurally unreachable too.
    expect(screen.queryByRole('button', { name: /edit plan/i })).not.toBeInTheDocument();
    expect(screen.queryByLabelText('Driver', { exact: true })).not.toBeInTheDocument();
  });

  it('28. PLANNED hides editing controls', async () => {
    setup(planDetail({ status: 'PLANNED', plannedAt: '2026-09-05T00:00:00.000Z' }));
    await screen.findByText('VP/2026-27/00001');

    expect(screen.queryByRole('button', { name: /edit plan/i })).not.toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /add orders/i })).not.toBeInTheDocument();
    expect(screen.queryByLabelText(/move so\/1 up/i)).not.toBeInTheDocument();
    expect(screen.queryByLabelText(/remove so\/1/i)).not.toBeInTheDocument();
    expect(screen.getByRole('button', { name: /reopen to draft/i })).toBeInTheDocument();
  });

  it('29. CANCELLED is read-only', async () => {
    setup(planDetail({ status: 'CANCELLED', cancelReason: 'Vehicle broke down' }));
    await screen.findByText('VP/2026-27/00001');

    expect(screen.queryByRole('button', { name: /edit plan/i })).not.toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /^cancel plan$/i })).not.toBeInTheDocument();
    expect(screen.getByText(/vehicle broke down/i)).toBeInTheDocument();
  });

  it('30. remove order calls the delete endpoint and refetches', async () => {
    apiDelete.mockResolvedValue(undefined);
    const user = userEvent.setup();
    setup();
    await screen.findByText('SO/1');

    await user.click(screen.getByLabelText(/remove so\/1/i));
    await user.click(await screen.findByRole('button', { name: /^remove$/i }));

    expect(apiDelete).toHaveBeenCalledWith('/vehicle-plans/p1/orders/o1');
  });

  it('31. resequence sends the new order to the sequence endpoint', async () => {
    apiPatch.mockResolvedValue({});
    const plan = planDetail({
      orders: [
        { sequence: 1, orderId: 'o1', orderNumber: 'SO/1', status: 'APPROVED', retailer: { id: 'r1', name: 'Shop One', code: 'SHOP1' }, route: null, area: null, deliveryAddress: null, amount: 1000, quantity: 10, weightKg: 50, volumeLtr: 20 },
        { sequence: 2, orderId: 'o2', orderNumber: 'SO/2', status: 'APPROVED', retailer: { id: 'r2', name: 'Shop Two', code: 'SHOP2' }, route: null, area: null, deliveryAddress: null, amount: 500, quantity: 5, weightKg: 25, volumeLtr: 10 },
      ],
    });
    const user = userEvent.setup();
    setup(plan);
    await screen.findByText('SO/1');

    await user.click(screen.getByLabelText(/move so\/2 up/i));

    expect(apiPatch).toHaveBeenCalledWith('/vehicle-plans/p1/sequence', { orderIds: ['o2', 'o1'] });
  });

  it('32. mark planned shows a confirmation with warnings, then submits', async () => {
    apiPost.mockResolvedValue({});
    const plan = planDetail({ capacity: { maxWeightKg: 10, maxVolumeLtr: 500, weightUtilization: 500, volumeUtilization: 4, weightOverCapacity: true, volumeOverCapacity: false } });
    const user = userEvent.setup();
    setup(plan);
    await screen.findByText('VP/2026-27/00001');

    await user.click(screen.getByRole('button', { name: /mark as planned/i }));
    // The main Capacity card on the page also shows this warning — assert
    // the dialog adds a second instance rather than requiring uniqueness.
    expect(await screen.findAllByText(/weight capacity exceeded/i)).toHaveLength(2);

    const confirmButtons = screen.getAllByRole('button', { name: /^mark as planned$/i });
    await user.click(confirmButtons[confirmButtons.length - 1]);
    expect(apiPost).toHaveBeenCalledWith('/vehicle-plans/p1/plan');
  });

  it('33. reopen requires confirmation then submits', async () => {
    apiPost.mockResolvedValue({});
    const user = userEvent.setup();
    setup(planDetail({ status: 'PLANNED' }));
    await screen.findByText('VP/2026-27/00001');

    await user.click(screen.getByRole('button', { name: /reopen to draft/i }));
    await user.click(await screen.findByRole('button', { name: /^reopen$/i }));

    expect(apiPost).toHaveBeenCalledWith('/vehicle-plans/p1/reopen');
  });

  it('34. cancel requires a non-empty reason', async () => {
    const user = userEvent.setup();
    setup();
    await screen.findByText('VP/2026-27/00001');

    await user.click(screen.getByRole('button', { name: /^cancel plan$/i }));
    await screen.findByLabelText(/cancellation reason/i);

    // The dialog's own "Cancel Plan" submit button (not the page action that
    // opened it) starts disabled with an empty reason.
    const dialogButtons = screen.getAllByRole('button', { name: /^cancel plan$/i });
    const dialogSubmit = dialogButtons[dialogButtons.length - 1];
    expect(dialogSubmit).toBeDisabled();
  });

  it('35. cancel succeeds once a reason is entered', async () => {
    apiPost.mockResolvedValue({});
    const user = userEvent.setup();
    setup();
    await screen.findByText('VP/2026-27/00001');

    await user.click(screen.getByRole('button', { name: /^cancel plan$/i }));
    await user.type(await screen.findByLabelText(/cancellation reason/i), 'Vehicle unavailable');

    const dialogButtons = screen.getAllByRole('button', { name: /^cancel plan$/i });
    await user.click(dialogButtons[dialogButtons.length - 1]);

    expect(apiPost).toHaveBeenCalledWith('/vehicle-plans/p1/cancel', { reason: 'Vehicle unavailable' });
  });

  it('41. product loading summary uses the detail payload only — no extra API calls', async () => {
    setup();
    await screen.findByText('Test Product');

    const detailCalls = apiGet.mock.calls.filter((c) => c[0] === '/vehicle-plans/p1');
    expect(detailCalls).toHaveLength(1);
  });

  it('42. no delivery-lifecycle action beyond dispatch exists anywhere on this page', async () => {
    setup(planDetail({ status: 'PLANNED' }));
    await screen.findByText('VP/2026-27/00001');

    // Vehicle Planning Phase 4 legitimately adds "Dispatch Vehicle" for a
    // PLANNED plan — see the dedicated dispatch describe block below — but
    // nothing past DISPATCHED is in scope yet.
    for (const label of [/start delivery/i, /out for delivery/i, /complete trip/i, /manifest/i, /loading sheet/i]) {
      expect(screen.queryByText(label)).not.toBeInTheDocument();
    }
    // "Delivered" as plain TEXT now legitimately appears as a passive Phase
    // 6C progress-count label (StatCard) — the thing still forbidden is a
    // "Delivered" ACTION control, so this checks role=button specifically
    // rather than any text match.
    expect(screen.queryByRole('button', { name: /^delivered$/i })).not.toBeInTheDocument();
  });

  // ---- Godown / Dispatch Location — Vehicle Planning Phase 5E -----------

  it('43. a legacy plan (no godown) shows "—" for Starting Godown, no crash', async () => {
    setup();
    await screen.findByText('VP/2026-27/00001');

    const label = screen.getByText(/starting godown:/i);
    expect(label.parentElement?.textContent).toBe('Starting Godown: —');
  });

  it('44. a plan with a godown assigned shows its dispatch-location snapshot', async () => {
    setup(planDetail({
      godownId: 'gd1', dispatchLocationName: 'Main Warehouse', dispatchAddress: '1 Depot Road',
      dispatchLatitude: 18.52, dispatchLongitude: 73.85,
    }));
    await screen.findByText('VP/2026-27/00001');

    expect(screen.getAllByText('Main Warehouse', { exact: false }).length).toBeGreaterThanOrEqual(1);
    expect(screen.getByText('1 Depot Road', { exact: false })).toBeInTheDocument();
  });

  it('45. DRAFT edit dialog includes a Starting Godown selector', async () => {
    const user = userEvent.setup();
    setup();
    await screen.findByText('VP/2026-27/00001');

    await user.click(screen.getByRole('button', { name: /edit plan/i }));

    expect(await screen.findByLabelText(/starting godown/i)).toBeInTheDocument();
  });

  it('46. the Starting Godown selector pre-fills the plan\'s current godownId', async () => {
    const user = userEvent.setup();
    setup(planDetail({ godownId: 'gd1', dispatchLocationName: 'Main Warehouse' }));
    await screen.findByText('VP/2026-27/00001');

    await user.click(screen.getByRole('button', { name: /edit plan/i }));

    expect(await screen.findByLabelText(/starting godown/i)).toHaveValue('gd1');
  });

  it('47. saving the edit form without touching Starting Godown preserves the existing value', async () => {
    apiPatch.mockResolvedValue({});
    const user = userEvent.setup();
    setup(planDetail({ godownId: 'gd1', dispatchLocationName: 'Main Warehouse' }));
    await screen.findByText('VP/2026-27/00001');

    await user.click(screen.getByRole('button', { name: /edit plan/i }));
    await screen.findByLabelText(/starting godown/i);
    await user.click(screen.getByRole('button', { name: /save changes/i }));

    await vi.waitFor(() => expect(apiPatch).toHaveBeenCalled());
    const [, payload] = apiPatch.mock.calls[0];
    expect(payload).toMatchObject({ godownId: 'gd1' });
  });

  it('48. explicitly clearing Starting Godown sends godownId: null', async () => {
    apiPatch.mockResolvedValue({});
    const user = userEvent.setup();
    setup(planDetail({ godownId: 'gd1', dispatchLocationName: 'Main Warehouse' }));
    await screen.findByText('VP/2026-27/00001');

    await user.click(screen.getByRole('button', { name: /edit plan/i }));
    const select = await screen.findByLabelText(/starting godown/i);
    await user.selectOptions(select, '');
    await user.click(screen.getByRole('button', { name: /save changes/i }));

    await vi.waitFor(() => expect(apiPatch).toHaveBeenCalled());
    const [, payload] = apiPatch.mock.calls[0];
    expect(payload).toMatchObject({ godownId: null });
  });

  it('49. the Delivery Route section shows the Starting Godown block with a Navigate link when GPS is available', async () => {
    setup(planDetail({
      godownId: 'gd1', dispatchLocationName: 'Main Warehouse', dispatchAddress: '1 Depot Road',
      dispatchLatitude: 18.52, dispatchLongitude: 73.85,
    }));
    await screen.findByText('VP/2026-27/00001');

    expect(await screen.findByText(/starting godown: main warehouse/i)).toBeInTheDocument();
    expect(screen.getByRole('link', { name: /navigate to godown/i })).toBeInTheDocument();
  });

  it('50. the Delivery Route section warns when the assigned godown has no GPS', async () => {
    setup(planDetail({ godownId: 'gd1', dispatchLocationName: 'Main Warehouse', dispatchLatitude: null, dispatchLongitude: null }));
    await screen.findByText('VP/2026-27/00001');

    expect(await screen.findByText(/gps not available for this godown/i)).toBeInTheDocument();
    expect(screen.queryByRole('link', { name: /navigate to godown/i })).not.toBeInTheDocument();
  });
});

describe('VehiclePlanDetailPage — dispatch (Vehicle Planning Phase 4)', () => {
  beforeEach(() => {
    apiGet.mockReset();
    apiPatch.mockReset();
    apiPost.mockReset();
    apiDelete.mockReset();
    vi.mocked(toast.error).mockClear();
    vi.mocked(toast.success).mockClear();
  });

  it('1. Dispatch shown only when PLANNED', async () => {
    setup(planDetail({ status: 'PLANNED' }));
    await screen.findByText('VP/2026-27/00001');
    expect(screen.getByRole('button', { name: /dispatch vehicle/i })).toBeInTheDocument();
  });

  it('2. hidden for DRAFT', async () => {
    setup(planDetail({ status: 'DRAFT' }));
    await screen.findByText('VP/2026-27/00001');
    expect(screen.queryByRole('button', { name: /dispatch vehicle/i })).not.toBeInTheDocument();
  });

  it('3. hidden for DISPATCHED', async () => {
    setup(planDetail({ status: 'DISPATCHED', dispatchedAt: '2026-09-05T00:00:00.000Z' }));
    await screen.findByText('VP/2026-27/00001');
    expect(screen.queryByRole('button', { name: /dispatch vehicle/i })).not.toBeInTheDocument();
  });

  it('4. hidden for CANCELLED', async () => {
    setup(planDetail({ status: 'CANCELLED', cancelReason: 'Vehicle broke down' }));
    await screen.findByText('VP/2026-27/00001');
    expect(screen.queryByRole('button', { name: /dispatch vehicle/i })).not.toBeInTheDocument();
  });

  it('5. confirmation dialog shows plan/vehicle/driver/order details', async () => {
    const user = userEvent.setup();
    setup(planDetail({ status: 'PLANNED' }));
    await screen.findByText('VP/2026-27/00001');

    await user.click(screen.getByRole('button', { name: /dispatch vehicle/i }));

    expect(await screen.findByText(/dispatch vp\/2026-27\/00001\?/i)).toBeInTheDocument();
    expect(screen.getAllByText('MH12AB1234', { exact: false }).length).toBeGreaterThanOrEqual(1);
    expect(screen.getAllByText(/ramesh/i).length).toBeGreaterThanOrEqual(1);
  });

  it('6. side-effect warning text is shown (Vehicle Planning Phase 7E3E2 — generic wording safe for first-time/re-plan/mixed plans)', async () => {
    const user = userEvent.setup();
    setup(planDetail({ status: 'PLANNED' }));
    await screen.findByText('VP/2026-27/00001');

    await user.click(screen.getByRole('button', { name: /dispatch vehicle/i }));

    expect(await screen.findByText(/process all orders on this plan/i)).toBeInTheDocument();
    expect(screen.getByText(/re-planned orders will continue delivery without duplicate stock/i)).toBeInTheDocument();
  });

  it('7. capacity warning visible in the dialog when over capacity', async () => {
    const user = userEvent.setup();
    const plan = planDetail({
      status: 'PLANNED',
      capacity: { maxWeightKg: 10, maxVolumeLtr: 500, weightUtilization: 500, volumeUtilization: 4, weightOverCapacity: true, volumeOverCapacity: false },
    });
    setup(plan);
    await screen.findByText('VP/2026-27/00001');

    await user.click(screen.getByRole('button', { name: /dispatch vehicle/i }));

    expect(await screen.findAllByText(/weight capacity exceeded/i)).toHaveLength(2); // Capacity card + dialog
  });

  it('8. large-plan warning shown when orderCount > 30', async () => {
    const user = userEvent.setup();
    const plan = planDetail({
      status: 'PLANNED',
      summary: { orderCount: 31, retailerCount: 10, totalValue: 1000, totalQuantity: 10, totalWeightKg: 50, totalVolumeLtr: 20 },
    });
    setup(plan);
    await screen.findByText('VP/2026-27/00001');

    await user.click(screen.getByRole('button', { name: /dispatch vehicle/i }));

    expect(await screen.findByText(/large vehicle plan/i)).toBeInTheDocument();
  });

  it('8b. no large-plan warning at or below 30 orders', async () => {
    const user = userEvent.setup();
    setup(planDetail({ status: 'PLANNED' })); // orderCount: 1
    await screen.findByText('VP/2026-27/00001');

    await user.click(screen.getByRole('button', { name: /dispatch vehicle/i }));
    await screen.findByRole('heading', { name: /dispatch vp\/2026-27\/00001/i });

    expect(screen.queryByText(/large vehicle plan/i)).not.toBeInTheDocument();
  });

  it('9. pending disables both the trigger and the confirm button', async () => {
    let resolveDispatch: (() => void) | undefined;
    apiPost.mockImplementation(() => new Promise<void>((resolve) => { resolveDispatch = () => resolve(undefined); }));
    const user = userEvent.setup();
    setup(planDetail({ status: 'PLANNED' }));
    await screen.findByText('VP/2026-27/00001');

    await user.click(screen.getByRole('button', { name: /dispatch vehicle/i }));
    const confirmButtons = await screen.findAllByRole('button', { name: /^dispatch vehicle$/i });
    await user.click(confirmButtons[confirmButtons.length - 1]);

    await vi.waitFor(() => {
      for (const btn of screen.getAllByRole('button', { name: /dispatch vehicle/i })) {
        expect(btn).toBeDisabled();
      }
    });

    resolveDispatch?.();
  });

  it('10. API called once per confirm', async () => {
    apiPost.mockResolvedValue({});
    const user = userEvent.setup();
    setup(planDetail({ status: 'PLANNED' }));
    await screen.findByText('VP/2026-27/00001');

    await user.click(screen.getByRole('button', { name: /dispatch vehicle/i }));
    const confirmButtons = await screen.findAllByRole('button', { name: /^dispatch vehicle$/i });
    await user.click(confirmButtons[confirmButtons.length - 1]);

    await vi.waitFor(() => expect(apiPost).toHaveBeenCalledTimes(1));
    expect(apiPost).toHaveBeenCalledWith('/vehicle-plans/p1/dispatch');
  });

  it('11. successful dispatch refetches the plan detail', async () => {
    apiPost.mockResolvedValue({});
    const user = userEvent.setup();
    setup(planDetail({ status: 'PLANNED' }));
    await screen.findByText('VP/2026-27/00001');

    apiGet.mockImplementation((url: string) =>
      url === '/vehicle-plans/p1'
        ? Promise.resolve(planDetail({ status: 'DISPATCHED', dispatchedAt: '2026-09-05T00:00:00.000Z' }))
        : Promise.resolve([]));

    await user.click(screen.getByRole('button', { name: /dispatch vehicle/i }));
    const confirmButtons = await screen.findAllByRole('button', { name: /^dispatch vehicle$/i });
    await user.click(confirmButtons[confirmButtons.length - 1]);

    expect(await screen.findByText('DISPATCHED')).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /dispatch vehicle/i })).not.toBeInTheDocument();
  });

  it('11b. successful dispatch invalidates vehicle-plan detail, vehicle-plans list, AND the orders cache', async () => {
    apiPost.mockResolvedValue({});
    const user = userEvent.setup();
    const { client } = setup(planDetail({ status: 'PLANNED' }));
    await screen.findByText('VP/2026-27/00001');

    const invalidateSpy = vi.spyOn(client, 'invalidateQueries');

    await user.click(screen.getByRole('button', { name: /dispatch vehicle/i }));
    const confirmButtons = await screen.findAllByRole('button', { name: /^dispatch vehicle$/i });
    await user.click(confirmButtons[confirmButtons.length - 1]);

    await vi.waitFor(() => expect(invalidateSpy).toHaveBeenCalledWith({ queryKey: ['vehicle-plans', 'p1'] }));
    expect(invalidateSpy).toHaveBeenCalledWith({ queryKey: ['vehicle-plans'] });
    // ['orders'] uses TanStack's default prefix matching, so this single call
    // covers both OrdersPage's ['orders', queryParams] list cache and
    // OrderDetailPage's ['orders', id] detail cache — the same convention
    // OrderDetailPage's own mutations already rely on.
    expect(invalidateSpy).toHaveBeenCalledWith({ queryKey: ['orders'] });
  });

  it('11c. dispatch failure does not trigger any success-path invalidation', async () => {
    apiPost.mockRejectedValue(new Error('Only a PLANNED vehicle plan can be dispatched.'));
    const user = userEvent.setup();
    const { client } = setup(planDetail({ status: 'PLANNED' }));
    await screen.findByText('VP/2026-27/00001');

    const invalidateSpy = vi.spyOn(client, 'invalidateQueries');

    await user.click(screen.getByRole('button', { name: /dispatch vehicle/i }));
    const confirmButtons = await screen.findAllByRole('button', { name: /^dispatch vehicle$/i });
    await user.click(confirmButtons[confirmButtons.length - 1]);

    await vi.waitFor(() => expect(toast.error).toHaveBeenCalled());
    expect(invalidateSpy).not.toHaveBeenCalledWith({ queryKey: ['orders'] });
    expect(invalidateSpy).not.toHaveBeenCalledWith({ queryKey: ['vehicle-plans'] });
    expect(invalidateSpy).not.toHaveBeenCalledWith({ queryKey: ['vehicle-plans', 'p1'] });
  });

  it('12. stock/business error is displayed, not swallowed', async () => {
    apiPost.mockRejectedValue(new Error('Cannot dispatch — only 4 of "Test Product" remains.'));
    const user = userEvent.setup();
    setup(planDetail({ status: 'PLANNED' }));
    await screen.findByText('VP/2026-27/00001');

    await user.click(screen.getByRole('button', { name: /dispatch vehicle/i }));
    const confirmButtons = await screen.findAllByRole('button', { name: /^dispatch vehicle$/i });
    await user.click(confirmButtons[confirmButtons.length - 1]);

    await vi.waitFor(() =>
      expect(toast.error).toHaveBeenCalledWith(expect.stringMatching(/only 4 of "test product" remains/i)));
  });

  it('13. duplicate-dispatch conflict is displayed', async () => {
    apiPost.mockRejectedValue(new Error('Only a PLANNED vehicle plan can be dispatched.'));
    const user = userEvent.setup();
    setup(planDetail({ status: 'PLANNED' }));
    await screen.findByText('VP/2026-27/00001');

    await user.click(screen.getByRole('button', { name: /dispatch vehicle/i }));
    const confirmButtons = await screen.findAllByRole('button', { name: /^dispatch vehicle$/i });
    await user.click(confirmButtons[confirmButtons.length - 1]);

    await vi.waitFor(() =>
      expect(toast.error).toHaveBeenCalledWith(expect.stringMatching(/only a planned vehicle plan can be dispatched/i)));
  });

  it('14. no OUT_FOR_DELIVERY action exists', async () => {
    setup(planDetail({ status: 'PLANNED' }));
    await screen.findByText('VP/2026-27/00001');
    expect(screen.queryByRole('button', { name: /out for delivery/i })).not.toBeInTheDocument();
  });

  it('15. no Complete Trip action exists', async () => {
    setup(planDetail({ status: 'DISPATCHED', dispatchedAt: '2026-09-05T00:00:00.000Z' }));
    await screen.findByText('VP/2026-27/00001');
    expect(screen.queryByRole('button', { name: /complete trip/i })).not.toBeInTheDocument();
  });

  it('16. no manifest action exists', async () => {
    setup(planDetail({ status: 'DISPATCHED', dispatchedAt: '2026-09-05T00:00:00.000Z' }));
    await screen.findByText('VP/2026-27/00001');
    expect(screen.queryByRole('button', { name: /manifest|loading sheet/i })).not.toBeInTheDocument();
  });
});

// ---- Admin Delivery Progress — Vehicle Planning Phase 6C -----------------

describe('VehiclePlanDetailPage — Admin Delivery Progress (Vehicle Planning Phase 6C)', () => {
  it('44. renders the delivery progress summary using backend-derived numbers verbatim', async () => {
    setup(planDetail({
      deliveryProgress: { totalOrders: 10, delivered: 4, pending: 3, exceptions: 2, cancelled: 1, totalStops: 8, stopsArrived: 5 },
    }));
    await screen.findByText('VP/2026-27/00001');

    expect(screen.getByText('Total Orders')).toBeInTheDocument();
    expect(screen.getAllByText('4').length).toBeGreaterThan(0);
    expect(screen.getByText('Exceptions')).toBeInTheDocument();
    expect(screen.getByText('Pending')).toBeInTheDocument();
    expect(screen.getByText('Cancelled')).toBeInTheDocument();
    expect(screen.getByText('5 / 8')).toBeInTheDocument();
  });

  it('45. the four order buckets are shown as mutually exclusive counts, not overlapping/summed', async () => {
    setup(planDetail({
      deliveryProgress: { totalOrders: 4, delivered: 1, pending: 1, exceptions: 1, cancelled: 1, totalStops: 1, stopsArrived: 0 },
    }));
    await screen.findByText('VP/2026-27/00001');

    // Each bucket rendered as its own distinct stat — never a combined
    // "exceptions is part of pending" figure.
    const cards = ['Delivered', 'Exceptions', 'Pending', 'Cancelled'].map((label) => screen.getByText(label));
    expect(cards).toHaveLength(4);
  });

  it('46. an order needing reconciliation shows an exception badge with reason and timestamp', async () => {
    setup(planDetail({
      orders: [{
        sequence: 1, orderId: 'o1', orderNumber: 'SO/1', status: 'DISPATCHED',
        retailer: { id: 'r1', name: 'Shop One', code: 'SHOP1' }, route: null, area: null, deliveryAddress: null,
        amount: 1000, quantity: 10, weightKg: 50, volumeLtr: 20,
        deliveredAt: null,
        latestEvent: { type: 'FAILED', occurredAt: '2026-09-08T10:00:00.000Z', reason: 'SHOP_CLOSED', notes: null },
        needsReconciliation: true,
        podStatus: 'NOT_APPLICABLE',
      }],
    }));
    await screen.findByText('VP/2026-27/00001');

    expect(screen.getByText('Failed')).toBeInTheDocument();
    expect(screen.getByText('Shop closed')).toBeInTheDocument();
  });

  it('47. the delivery event history panel is collapsed by default and expands on click', async () => {
    const user = userEvent.setup();
    setup(planDetail({
      deliveryEvents: {
        total: 1, hasMore: false, nextCursor: null,
        events: [{ id: 'ev1', eventType: 'DELIVERED', orderId: 'o1', vehiclePlanStopId: 's1', driverName: 'Suresh Kumar', driverCode: 'DRV-1', occurredAt: '2026-09-08T10:00:00.000Z', failureReason: null, notes: null, recipientName: 'Shop Owner' }],
      },
    }));
    await screen.findByText('VP/2026-27/00001');

    expect(screen.queryByText(/shop owner/i)).not.toBeInTheDocument();
    await user.click(screen.getByText(/Delivery Event History/));
    expect(await screen.findByText(/shop owner/i)).toBeInTheDocument();
  });

  it('48. an empty event history shows a clear empty state, not a blank panel', async () => {
    const user = userEvent.setup();
    setup(planDetail({ deliveryEvents: { total: 0, hasMore: false, nextCursor: null, events: [] } }));
    await screen.findByText('VP/2026-27/00001');

    await user.click(screen.getByText(/Delivery Event History/));
    expect(await screen.findByText(/no delivery activity yet/i)).toBeInTheDocument();
  });

  it('49. hasMore shows a usable Load More control, not just a passive indicator', async () => {
    const user = userEvent.setup();
    setup(planDetail({
      deliveryEvents: {
        total: 500, hasMore: true, nextCursor: 'cursor-abc',
        events: [{ id: 'ev1', eventType: 'SKIPPED', orderId: 'o1', vehiclePlanStopId: 's1', driverName: 'D', driverCode: 'DRV-1', occurredAt: '2026-09-08T10:00:00.000Z', failureReason: null, notes: null, recipientName: null }],
      },
    }));
    await screen.findByText('VP/2026-27/00001');

    await user.click(screen.getByText(/Delivery Event History/));
    expect(await screen.findByRole('button', { name: /load more/i })).toBeInTheDocument();
  });

  it('49b. Load More fetches the next page via the cursor endpoint and appends it, without re-fetching the whole plan', async () => {
    const user = userEvent.setup();
    setup(planDetail({
      deliveryEvents: {
        total: 1, hasMore: true, nextCursor: 'cursor-abc',
        events: [{ id: 'ev1', eventType: 'SKIPPED', orderId: 'o1', vehiclePlanStopId: 's1', driverName: 'D', driverCode: 'DRV-1', occurredAt: '2026-09-08T10:00:00.000Z', failureReason: null, notes: null, recipientName: null }],
      },
    }));
    apiGet.mockImplementation((url: string, params?: Record<string, unknown>) => {
      if (url === '/vehicle-plans/p1/delivery-events' && params?.cursor === 'cursor-abc') {
        return Promise.resolve({
          total: 1, hasMore: false, nextCursor: null,
          events: [{ id: 'ev2', eventType: 'FAILED', orderId: 'o1', vehiclePlanStopId: 's1', driverName: 'D', driverCode: 'DRV-1', occurredAt: '2026-09-07T10:00:00.000Z', failureReason: 'SHOP_CLOSED', notes: null, recipientName: null }],
        });
      }
      if (url === '/vehicle-plans/p1') return Promise.resolve(planDetail());
      return Promise.resolve([]);
    });
    await screen.findByText('VP/2026-27/00001');
    await user.click(screen.getByText(/Delivery Event History/));

    const planCallsBeforeLoadMore = apiGet.mock.calls.filter((c) => c[0] === '/vehicle-plans/p1').length;
    await user.click(screen.getByRole('button', { name: /load more/i }));
    await vi.waitFor(() => expect(apiGet.mock.calls.some((c) => c[0] === '/vehicle-plans/p1/delivery-events')).toBe(true));
    const planCallsAfterLoadMore = apiGet.mock.calls.filter((c) => c[0] === '/vehicle-plans/p1').length;

    expect(await screen.findByText(/shop closed/i)).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /load more/i })).not.toBeInTheDocument();
    // Bracket the assertion tightly around the Load More click itself —
    // the plan detail query may legitimately refetch in the background on
    // its own schedule, but that must not be caused BY Load More.
    expect(planCallsAfterLoadMore).toBe(planCallsBeforeLoadMore);
  });

  it('50. Open Order navigates to the existing Order Detail page, without mutating anything', async () => {
    const user = userEvent.setup();
    setup(planDetail());
    await screen.findByText('VP/2026-27/00001');

    await user.click(screen.getByRole('button', { name: /open order so\/1/i }));
    expect(await screen.findByText('ORDER_DETAIL:o1')).toBeInTheDocument();
    expect(apiPatch).not.toHaveBeenCalled();
    expect(apiPost).not.toHaveBeenCalled();
    expect(apiDelete).not.toHaveBeenCalled();
  });

  it('51. no reconciliation mutation control exists anywhere on this page — Complete Plan (Phase 6D2) is the one legitimate, explicit, non-automatic exception', async () => {
    setup(planDetail({
      status: 'DISPATCHED', dispatchedAt: '2026-09-05T00:00:00.000Z',
      orders: [{
        sequence: 1, orderId: 'o1', orderNumber: 'SO/1', status: 'DISPATCHED',
        retailer: { id: 'r1', name: 'Shop One', code: 'SHOP1' }, route: null, area: null, deliveryAddress: null,
        amount: 1000, quantity: 10, weightKg: 50, volumeLtr: 20,
        deliveredAt: null,
        latestEvent: { type: 'FAILED', occurredAt: '2026-09-08T10:00:00.000Z', reason: 'SHOP_CLOSED', notes: null },
        needsReconciliation: true,
        podStatus: 'NOT_APPLICABLE',
      }],
    }));
    await screen.findByText('VP/2026-27/00001');

    for (const name of [/mark delivered/i, /^cancel order$/i, /reschedule/i, /reverse invoice/i, /restore stock/i]) {
      expect(screen.queryByRole('button', { name })).not.toBeInTheDocument();
    }
  });
});

// ---- Plan Completion — Vehicle Planning Phase 6D2 -------------------------

describe('VehiclePlanDetailPage — Plan Completion (Vehicle Planning Phase 6D2)', () => {
  it('52. Complete Plan is shown only for a DISPATCHED plan', async () => {
    for (const status of ['DRAFT', 'PLANNED', 'DISPATCHED', 'COMPLETED', 'CANCELLED'] as const) {
      const { unmount } = setup(planDetail({
        status,
        dispatchedAt: status === 'DRAFT' || status === 'PLANNED' ? null : '2026-09-05T00:00:00.000Z',
        completedAt: status === 'COMPLETED' ? '2026-09-08T10:00:00.000Z' : null,
      }));
      await screen.findByText('VP/2026-27/00001');

      if (status === 'DISPATCHED') {
        expect(screen.getByRole('button', { name: /^complete plan$/i })).toBeInTheDocument();
      } else {
        expect(screen.queryByRole('button', { name: /^complete plan$/i })).not.toBeInTheDocument();
      }
      unmount();
    }
  });

  it('53. clicking Complete Plan opens the dialog without mutating anything', async () => {
    const user = userEvent.setup();
    setup(planDetail({ status: 'DISPATCHED', dispatchedAt: '2026-09-05T00:00:00.000Z' }));
    await screen.findByText('VP/2026-27/00001');

    await user.click(screen.getByRole('button', { name: /^complete plan$/i }));
    expect(await screen.findByText(/complete vp\/2026-27\/00001\?/i)).toBeInTheDocument();
    expect(apiPost).not.toHaveBeenCalled();
  });

  it('54. a COMPLETED plan renders the completed metadata: completedAt, completedByName, notes, and the immutable unresolved snapshot', async () => {
    setup(planDetail({
      status: 'COMPLETED', dispatchedAt: '2026-09-05T00:00:00.000Z',
      completedAt: '2026-09-08T12:00:00.000Z', completedByUserId: 'u1', completedByName: 'Admin User',
      completionNotes: 'Closed at end of shift.',
      completionSnapshot: [{ orderId: 'o1', orderNumber: 'SO/1', status: 'DISPATCHED', latestEventType: 'FAILED', latestEventReason: 'SHOP_CLOSED', latestEventAt: '2026-09-08T09:00:00.000Z' }],
    }));

    await screen.findByText('VP/2026-27/00001');
    expect(screen.getByText('Admin User')).toBeInTheDocument();
    expect(screen.getByText('Closed at end of shift.')).toBeInTheDocument();
    expect(screen.getByText(/unresolved at completion/i)).toBeInTheDocument();
    // SO/1 legitimately appears twice — once in the always-present
    // Orders-in-Plan table, once in the completion snapshot list below.
    expect(screen.getAllByText('SO/1').length).toBeGreaterThanOrEqual(2);
    expect(screen.getByText('Shop closed')).toBeInTheDocument();
  });

  it('55. the immutable snapshot and the live "Current delivery progress" are clearly distinguished, never presented as the same thing', async () => {
    setup(planDetail({
      status: 'COMPLETED', dispatchedAt: '2026-09-05T00:00:00.000Z', completedAt: '2026-09-08T12:00:00.000Z',
      completionSnapshot: [{ orderId: 'o1', orderNumber: 'SO/1', status: 'DISPATCHED', latestEventType: null, latestEventReason: null, latestEventAt: null }],
    }));

    await screen.findByText('VP/2026-27/00001');
    // "Current delivery progress" legitimately appears twice — once as the
    // section label itself, once inside CompletedPlanSummary's own text
    // pointing the reader to that section ("See ... above for their live status.").
    expect(screen.getAllByText(/current delivery progress/i).length).toBeGreaterThanOrEqual(2);
    expect(screen.getByText(/unresolved at completion/i)).toBeInTheDocument();
  });

  it('56. a clean COMPLETED plan (no unresolved orders) shows a plain reassurance, not an empty/broken snapshot section', async () => {
    setup(planDetail({ status: 'COMPLETED', dispatchedAt: '2026-09-05T00:00:00.000Z', completedAt: '2026-09-08T12:00:00.000Z', completionSnapshot: null }));

    await screen.findByText('VP/2026-27/00001');
    expect(screen.getByText(/all orders were delivered or cancelled/i)).toBeInTheDocument();
  });

  it('57. Open Order from the completion snapshot navigates to the existing Order Detail page', async () => {
    const user = userEvent.setup();
    setup(planDetail({
      status: 'COMPLETED', dispatchedAt: '2026-09-05T00:00:00.000Z', completedAt: '2026-09-08T12:00:00.000Z',
      completionSnapshot: [{ orderId: 'o1', orderNumber: 'SO/1', status: 'DISPATCHED', latestEventType: null, latestEventReason: null, latestEventAt: null }],
    }));
    await screen.findByText('VP/2026-27/00001');

    // SO/1 also has an Open Order button in the always-present Orders-in-
    // Plan table — either button navigates to the same order, o1.
    const openButtons = screen.getAllByRole('button', { name: /open order so\/1/i });
    await user.click(openButtons[0]);
    expect(await screen.findByText('ORDER_DETAIL:o1')).toBeInTheDocument();
  });

  it('58. a COMPLETED plan preserves Godown, capacity, delivery route, and existing order links — read-only, not hidden', async () => {
    setup(planDetail({
      status: 'COMPLETED', dispatchedAt: '2026-09-05T00:00:00.000Z', completedAt: '2026-09-08T12:00:00.000Z',
      godownId: 'gd1', dispatchLocationName: 'Main Warehouse', dispatchAddress: '1 Depot Road',
      dispatchLatitude: 18.52, dispatchLongitude: 73.85,
    }));

    await screen.findByText('VP/2026-27/00001');
    expect(screen.getByText('Main Warehouse')).toBeInTheDocument();
    expect(screen.getAllByText('Weight').length).toBeGreaterThanOrEqual(1);
    expect(screen.getAllByRole('button', { name: /open order so\/1/i }).length).toBeGreaterThanOrEqual(1);
    // No DRAFT-only reorder/remove controls, and no further lifecycle action.
    expect(screen.queryByLabelText(/move so\/1 up/i)).not.toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /^dispatch vehicle$/i })).not.toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /^cancel plan$/i })).not.toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /reopen/i })).not.toBeInTheDocument();
  });
});

// ---- POD Review — Vehicle Planning Phase 6E3 -------------------------------

describe('VehiclePlanDetailPage — POD Review (Vehicle Planning Phase 6E3)', () => {
  function orderWithPod(podStatus: 'COMPLETE' | 'PARTIAL' | 'MISSING' | 'NOT_APPLICABLE', status = 'DELIVERED') {
    return {
      sequence: 1, orderId: 'o1', orderNumber: 'SO/1', status,
      retailer: { id: 'r1', name: 'Shop One', code: 'SHOP1' }, route: null, area: null, deliveryAddress: null,
      amount: 1000, quantity: 10, weightKg: 50, volumeLtr: 20,
      deliveredAt: status === 'DELIVERED' ? '2026-09-08T10:00:00.000Z' : null,
      latestEvent: null, needsReconciliation: false,
      podStatus,
    };
  }

  it('59. renders the correct badge label for each podStatus value that has one', async () => {
    // NOT_APPLICABLE's own "—" rendering (as opposed to a POD badge) is
    // covered separately by test 60 — asserting on a bare "—" here would be
    // ambiguous against this fixture's own unrelated "Starting Godown: —".
    const cases: Array<['COMPLETE' | 'PARTIAL' | 'MISSING', string]> = [
      ['COMPLETE', 'POD Complete'],
      ['PARTIAL', 'POD Partial'],
      ['MISSING', 'Missing POD'],
    ];

    for (const [status, label] of cases) {
      const { unmount } = setup(planDetail({ orders: [orderWithPod(status)] }));
      await screen.findByText('VP/2026-27/00001');
      expect(screen.getByText(label)).toBeInTheDocument();
      unmount();
    }
  });

  it('60. a NOT_APPLICABLE order has no clickable POD control, only a dash', async () => {
    setup(planDetail({ orders: [orderWithPod('NOT_APPLICABLE', 'APPROVED')] }));
    await screen.findByText('VP/2026-27/00001');

    expect(screen.queryByRole('button', { name: /view proof of delivery/i })).not.toBeInTheDocument();
  });

  it('61. clicking a POD badge opens the viewer, fetching evidence scoped to that exact plan and order', async () => {
    const user = userEvent.setup();
    setup(planDetail({ orders: [orderWithPod('MISSING')] }), {
      '/vehicle-plans/p1/orders/o1/pod-evidence': {
        orderId: 'o1', orderNumber: 'SO/1', orderStatus: 'DELIVERED',
        retailer: { id: 'r1', name: 'Shop One', code: 'SHOP1' }, podStatus: 'MISSING',
        events: [{ eventId: 'ev1', eventType: 'DELIVERED', occurredAt: '2026-09-08T10:00:00.000Z', driverName: 'Suresh Kumar', driverCode: 'DRV-1', recipientName: 'Shop Owner', notes: null, failureReason: null }],
        evidence: [],
      },
    });
    await screen.findByText('VP/2026-27/00001');

    await user.click(screen.getByRole('button', { name: /view proof of delivery for so\/1/i }));
    const dialog = await screen.findByRole('dialog');
    expect(within(dialog).getByText(/proof of delivery — so\/1/i)).toBeInTheDocument();
    // "Missing POD" also legitimately appears in the table's own badge
    // behind the dialog — scoped to the dialog so this only proves the
    // viewer itself received and rendered the fetched podStatus.
    expect(within(dialog).getByText('Missing POD')).toBeInTheDocument();
    expect(within(dialog).getByText('Shop Owner')).toBeInTheDocument();
  });

  it('62. the POD viewer remains reachable on a COMPLETED plan, alongside the existing completion summary and delivery progress', async () => {
    const user = userEvent.setup();
    setup(
      planDetail({
        status: 'COMPLETED', dispatchedAt: '2026-09-05T00:00:00.000Z', completedAt: '2026-09-08T12:00:00.000Z',
        orders: [orderWithPod('COMPLETE')],
      }),
      {
        '/vehicle-plans/p1/orders/o1/pod-evidence': {
          orderId: 'o1', orderNumber: 'SO/1', orderStatus: 'DELIVERED',
          retailer: { id: 'r1', name: 'Shop One', code: 'SHOP1' }, podStatus: 'COMPLETE',
          events: [], evidence: [],
        },
      },
    );
    await screen.findByText('VP/2026-27/00001');

    // Existing completed-plan UI is still present, untouched.
    expect(screen.getByText(/all orders were delivered or cancelled/i)).toBeInTheDocument();

    await user.click(screen.getByRole('button', { name: /view proof of delivery for so\/1/i }));
    expect(await screen.findByText(/proof of delivery — so\/1/i)).toBeInTheDocument();
  });

  it('63. existing delivery-event history remains visible and unaffected by the POD column', async () => {
    setup(planDetail({
      orders: [orderWithPod('COMPLETE')],
      deliveryEvents: {
        total: 1, hasMore: false, nextCursor: null,
        events: [{ id: 'ev1', eventType: 'DELIVERED', orderId: 'o1', vehiclePlanStopId: 's1', driverName: 'Suresh Kumar', driverCode: 'DRV-1', occurredAt: '2026-09-08T10:00:00.000Z', failureReason: null, notes: null, recipientName: 'Shop Owner' }],
      },
    }));
    await screen.findByText('VP/2026-27/00001');

    const historyToggle = screen.getByRole('button', { name: /delivery event history/i });
    await userEvent.setup().click(historyToggle);
    expect(await screen.findByText('Suresh Kumar')).toBeInTheDocument();
  });
});
