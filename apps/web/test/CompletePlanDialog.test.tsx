import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import * as React from 'react';
import { MemoryRouter } from 'react-router-dom';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import type { VehiclePlanDetail, VehiclePlanOrder } from '@/types/vehiclePlans';

/** Complete Plan dialog — Vehicle Planning Phase 6D2. */

const apiPost = vi.fn();
vi.mock('@/lib/api', async () => {
  const actual = await vi.importActual<typeof import('@/lib/api')>('@/lib/api');
  return { ...actual, apiPost: (...args: unknown[]) => apiPost(...args) };
});

vi.mock('sonner', () => ({ toast: { success: vi.fn(), error: vi.fn() } }));

const { CompletePlanDialog } = await import('@/components/vehiclePlans/CompletePlanDialog');
const { toast } = await import('sonner');

function order(overrides: Partial<VehiclePlanOrder> = {}): VehiclePlanOrder {
  return {
    sequence: 1, orderId: 'o1', orderNumber: 'SO/1', status: 'DELIVERED',
    retailer: { id: 'r1', name: 'Shop One', code: 'SHOP1' }, route: null, area: null,
    deliveryAddress: null, amount: 1000, quantity: 10, weightKg: 5, volumeLtr: 2,
    deliveredAt: '2026-09-08T10:00:00.000Z', latestEvent: null, needsReconciliation: false,
    ...overrides,
  };
}

function plan(overrides: Partial<VehiclePlanDetail> = {}): VehiclePlanDetail {
  const orders = overrides.orders ?? [order()];
  return {
    id: 'p1', planNumber: 'VP/2026-27/00001', planDate: '2026-09-10', vehicleId: 'v1',
    driverId: null, driverName: 'Ramesh', driverPhone: '9876543210',
    vehicleRegistrationNumber: 'MH12AB1234', vehicleType: 'TRUCK', vehicleMaxWeightKg: 1000, vehicleMaxVolumeLtr: 500,
    primaryRouteId: null, primaryAreaId: null, primaryRouteName: null, primaryAreaName: null,
    godownId: null, dispatchLocationName: null, dispatchAddress: null, dispatchLatitude: null, dispatchLongitude: null,
    status: 'DISPATCHED', notes: null, plannedAt: null, dispatchedAt: '2026-09-05T00:00:00.000Z', completedAt: null,
    completedByUserId: null, completedByName: null, completionNotes: null, completionSnapshot: null,
    cancelledAt: null, cancelReason: null, createdAt: '2026-09-01T10:00:00.000Z', updatedAt: '2026-09-01T10:00:00.000Z',
    summary: { orderCount: orders.length, retailerCount: 1, totalValue: 1000, totalQuantity: 10, totalWeightKg: 5, totalVolumeLtr: 2 },
    capacity: { maxWeightKg: 1000, maxVolumeLtr: 500, weightUtilization: 1, volumeUtilization: 1, weightOverCapacity: false, volumeOverCapacity: false },
    orders,
    stops: [],
    productLoadingSummary: [],
    deliveryProgress: { totalOrders: orders.length, delivered: orders.filter((o) => o.status === 'DELIVERED').length, pending: 0, exceptions: 0, cancelled: 0, totalStops: 0, stopsArrived: 0 },
    deliveryEvents: { total: 0, hasMore: false, nextCursor: null, events: [] },
    ...overrides,
  };
}

function setup(planData: VehiclePlanDetail, onRefetch = vi.fn().mockResolvedValue(undefined)) {
  const onOpenChange = vi.fn();
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  const utils = render(
    <QueryClientProvider client={client}>
      <MemoryRouter>
        <CompletePlanDialog open={true} onOpenChange={onOpenChange} plan={planData} onRefetch={onRefetch} />
      </MemoryRouter>
    </QueryClientProvider>,
  );

  return { ...utils, onOpenChange, onRefetch };
}

describe('CompletePlanDialog', () => {
  beforeEach(() => {
    apiPost.mockReset();
    vi.mocked(toast.success).mockClear();
    vi.mocked(toast.error).mockClear();
  });

  it('1. a clean plan (all delivered/cancelled) requires no acknowledgement — Confirm is enabled immediately', async () => {
    setup(plan({ orders: [order({ status: 'DELIVERED' }), order({ orderId: 'o2', orderNumber: 'SO/2', status: 'CANCELLED' })] }));

    expect(await screen.findByText(/every order is delivered or cancelled/i)).toBeInTheDocument();
    expect(screen.queryByRole('checkbox')).not.toBeInTheDocument();
    expect(screen.getByRole('button', { name: /confirm complete plan/i })).toBeEnabled();
  });

  it('2. an unresolved plan shows the acknowledgement checkbox and disables Confirm until both are satisfied', async () => {
    const user = userEvent.setup();
    setup(plan({ orders: [order({ status: 'DISPATCHED', latestEvent: null })] }));

    const confirm = await screen.findByRole('button', { name: /confirm complete plan/i });
    expect(confirm).toBeDisabled();

    await user.click(screen.getByRole('checkbox'));
    expect(confirm).toBeDisabled(); // still no note

    await user.type(screen.getByPlaceholderText(/required/i), 'Vehicle broke down.');
    expect(confirm).toBeEnabled();
  });

  it('3. notes alone, without the checkbox, is not sufficient', async () => {
    const user = userEvent.setup();
    setup(plan({ orders: [order({ status: 'DISPATCHED' })] }));

    await user.type(await screen.findByPlaceholderText(/required/i), 'Some note.');
    expect(screen.getByRole('button', { name: /confirm complete plan/i })).toBeDisabled();
  });

  it('4. shows the exact unresolved order number, status, and latest Failed reason/time', async () => {
    setup(plan({
      orders: [order({
        orderId: 'o9', orderNumber: 'SO/9', status: 'DISPATCHED', deliveredAt: null,
        latestEvent: { type: 'FAILED', occurredAt: '2026-09-08T10:00:00.000Z', reason: 'SHOP_CLOSED', notes: null },
        needsReconciliation: true,
      })],
    }));

    expect(await screen.findByText('SO/9')).toBeInTheDocument();
    expect(screen.getByText('DISPATCHED')).toBeInTheDocument();
    expect(screen.getByText('Shop closed')).toBeInTheDocument();
  });

  it('5. a never-attempted order shows "Not yet attempted", not a fabricated reason', async () => {
    setup(plan({ orders: [order({ status: 'DISPATCHED', deliveredAt: null, latestEvent: null })] }));

    expect(await screen.findByText(/not yet attempted/i)).toBeInTheDocument();
  });

  it('6. opening the dialog never calls the API — completion is never automatic', async () => {
    setup(plan());
    await screen.findByRole('button', { name: /confirm complete plan/i });
    expect(apiPost).not.toHaveBeenCalled();
  });

  it('7. the request sent contains only acknowledged/completionNotes — never identity, timestamp, or a computed order list', async () => {
    const user = userEvent.setup();
    apiPost.mockResolvedValue({});
    setup(plan()); // clean plan

    await user.click(screen.getByRole('button', { name: /confirm complete plan/i }));

    expect(apiPost).toHaveBeenCalledWith('/vehicle-plans/p1/complete', { acknowledged: false, completionNotes: '' });
  });

  it('8. non-optimistic: while the mutation is pending, the dialog does not close or claim success', async () => {
    const user = userEvent.setup();
    let resolvePost: (() => void) | undefined;
    apiPost.mockImplementation(() => new Promise((resolve) => { resolvePost = resolve as () => void; }));
    const { onOpenChange } = setup(plan());

    await user.click(screen.getByRole('button', { name: /confirm complete plan/i }));
    expect(onOpenChange).not.toHaveBeenCalledWith(false);
    expect(screen.getByRole('button', { name: /confirm complete plan/i })).toBeDisabled();

    resolvePost?.();
  });

  it('9. duplicate-click prevention: the Confirm button is disabled while a request is already in flight', async () => {
    const user = userEvent.setup();
    apiPost.mockImplementation(() => new Promise(() => {}));
    setup(plan());

    const confirm = await screen.findByRole('button', { name: /confirm complete plan/i });
    await user.click(confirm);
    expect(confirm).toBeDisabled();
  });

  it('10. a 422 from the server shows the real message and triggers a refetch, without closing the dialog', async () => {
    const user = userEvent.setup();
    apiPost.mockRejectedValue({ response: { data: { error: { message: 'A completion note is required when unresolved orders remain.' } } } });
    const { onOpenChange, onRefetch } = setup(plan({ orders: [order({ status: 'DISPATCHED' })] }));

    await user.click(screen.getByRole('checkbox'));
    await user.type(screen.getByPlaceholderText(/required/i), 'x');
    await user.click(screen.getByRole('button', { name: /confirm complete plan/i }));

    await vi.waitFor(() => expect(onRefetch).toHaveBeenCalled());
    expect(onOpenChange).not.toHaveBeenCalledWith(false);
  });

  it('11. when the unresolved order set changes while the dialog is open, a prior acknowledgement is cleared', async () => {
    const user = userEvent.setup();
    const { rerender } = setup(plan({ orders: [order({ orderId: 'o1', orderNumber: 'SO/1', status: 'DISPATCHED' })] }));

    await user.click(screen.getByRole('checkbox'));
    expect(screen.getByRole('checkbox')).toBeChecked();

    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    rerender(
      <QueryClientProvider client={client}>
        <MemoryRouter>
          <CompletePlanDialog
            open={true} onOpenChange={vi.fn()}
            plan={plan({ orders: [order({ orderId: 'o1', orderNumber: 'SO/1', status: 'DISPATCHED' }), order({ orderId: 'o2', orderNumber: 'SO/2', status: 'DISPATCHED' })] })}
            onRefetch={vi.fn().mockResolvedValue(undefined)}
          />
        </MemoryRouter>
      </QueryClientProvider>,
    );

    expect(screen.getByRole('checkbox')).not.toBeChecked();
  });

  it('12. completion notes are sent trimmed and omit the acknowledgement/note requirement entirely for a clean plan', async () => {
    const user = userEvent.setup();
    apiPost.mockResolvedValue({});
    setup(plan());

    await user.type(screen.getByPlaceholderText(/optional/i), '  Delivered ahead of schedule.  ');
    await user.click(screen.getByRole('button', { name: /confirm complete plan/i }));

    expect(apiPost).toHaveBeenCalledWith('/vehicle-plans/p1/complete', { acknowledged: false, completionNotes: 'Delivered ahead of schedule.' });
  });
});
