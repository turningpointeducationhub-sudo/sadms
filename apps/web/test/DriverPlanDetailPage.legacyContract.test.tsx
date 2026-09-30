import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import * as React from 'react';
import { MemoryRouter, Route, Routes } from 'react-router-dom';
import { beforeEach, describe, expect, it, vi } from 'vitest';

/**
 * Vehicle Planning Phase 7G4 — DriverPlanDetailPage against the payload the
 * currently-deployed production backend actually returns: NO 7E3F thisTrip*
 * item fields. Regression for the proven live defect (max=NaN, Confirm
 * delivery permanently disabled). Every fixture in DriverPlanDetailPage.test.tsx
 * includes those fields, which is exactly why that suite could not see it.
 */

const apiGet = vi.fn();
const apiPost = vi.fn();
vi.mock('@/lib/api', async () => {
  const actual = await vi.importActual<typeof import('@/lib/api')>('@/lib/api');
  return {
    ...actual,
    apiGet: (...args: unknown[]) => apiGet(...args),
    apiPost: (...args: unknown[]) => apiPost(...args),
  };
});
vi.mock('sonner', () => ({ toast: { success: vi.fn(), error: vi.fn() } }));
vi.mock('@/components/vehiclePlans/DeliveryRouteMap', () => ({
  DeliveryRouteMap: () => <div data-testid="mock-map" />,
}));

const { DriverPlanDetailPage } = await import('@/pages/DriverPlanDetailPage');

function legacyPlan(item: Record<string, unknown> = {}) {
  return {
    id: 'p1', planNumber: 'VP/2026-27/00001', planDate: '2026-09-19', status: 'DISPATCHED',
    vehicleRegistrationNumber: 'MH12AB1234', vehicleType: 'TRUCK',
    driverName: 'Suresh Kumar', driverPhone: '9876543210', routeName: 'R', areaName: 'A',
    stopCount: 1, orderCount: 1, startingLocation: null,
    stops: [{
      id: 's1', sequence: 1, retailer: { id: 'r1', name: 'Shop One', code: 'SHOP1' },
      deliveryAddress: '123 Main St', latitude: 18.52, longitude: 73.85, locationAvailable: true,
      retailerPhone: '9988776655', arrivedAt: '2026-09-19T10:00:00Z', canRecordArrival: false,
      orderCount: 1, value: 1000, quantity: 10, weightKg: 5, volumeLtr: 2,
      orders: [{
        orderId: 'o1', orderNumber: 'SO/1', status: 'OUT_FOR_DELIVERY',
        allowedActions: ['DELIVERED', 'FAILED', 'SKIPPED'], deliveredAt: null, latestEvent: null, needsReconciliation: false,
        // Production shape: 7C/7D fields only, NO thisTrip* keys.
        items: [{
          orderItemId: 'oi1', productName: 'Test Product', sku: 'SKU1', unit: 'PCS',
          quantity: 10, cumulativeDeliveredQty: 0, remainingQty: 10,
          ...item,
        }],
      }],
    }],
  };
}

function setup(plan: unknown) {
  apiGet.mockResolvedValue(plan);
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  return render(
    <QueryClientProvider client={client}>
      <MemoryRouter initialEntries={['/my-deliveries/p1']}>
        <Routes>
          <Route path="/my-deliveries/:id" element={<DriverPlanDetailPage />} />
        </Routes>
      </MemoryRouter>
    </QueryClientProvider>,
  );
}

async function satisfyPodExceptions(user: ReturnType<typeof userEvent.setup>) {
  await user.click(screen.getByLabelText(/i could not capture a delivery photo/i));
  await user.type(screen.getByLabelText(/reason \(required\)/i), 'No camera available');
  await user.click(screen.getByLabelText(/recipient unable to sign/i));
  const reasonInputs = screen.getAllByLabelText(/reason \(required\)/i);
  await user.type(reasonInputs[reasonInputs.length - 1], 'Recipient declined');
}

describe('DriverPlanDetailPage — legacy production payload (no thisTrip* fields)', () => {
  beforeEach(() => {
    apiGet.mockReset();
    apiPost.mockReset();
  });

  it('L1. quantity inputs have a finite max and default to the full remaining quantity', async () => {
    const user = userEvent.setup();
    setup(legacyPlan());
    await user.click(await screen.findByRole('button', { name: /^delivered$/i }));
    await screen.findByText(/mark so\/1 delivered\?/i);

    const inputs = screen.getAllByRole('spinbutton') as HTMLInputElement[];
    expect(inputs.length).toBe(2);
    expect(inputs[0].max).toBe('10');
    expect(inputs[0].value).toBe('10');
    expect(inputs[1].max).toBe('10');
    expect(document.body.textContent).not.toMatch(/NaN/);
  });

  it('L2. Confirm delivery enables once proof-of-delivery is satisfied, and submits the full remaining quantity', async () => {
    const user = userEvent.setup();
    apiPost.mockResolvedValue({
      orderId: 'o1', status: 'DELIVERED', allowedActions: [], deliveredAt: '2026-09-19T10:00:00Z',
      eventId: 'evt-1', latestEvent: null, needsReconciliation: false, deliveryProgress: 'FULL',
      // Production write response: no thisTrip* either.
      items: [{ orderItemId: 'oi1', orderedQty: 10, cumulativeDeliveredQty: 10, remainingQty: 0 }],
    });
    setup(legacyPlan());
    await user.click(await screen.findByRole('button', { name: /^delivered$/i }));
    await screen.findByText(/mark so\/1 delivered\?/i);
    await satisfyPodExceptions(user);

    const confirm = screen.getByRole('button', { name: /confirm delivery/i });
    expect(confirm).toBeEnabled();
    await user.click(confirm);

    expect(apiPost).toHaveBeenCalledTimes(1);
    expect(apiPost.mock.calls[0][0]).toBe('/driver/vehicle-plans/p1/orders/o1/delivered');
    expect(apiPost.mock.calls[0][1].items).toEqual([
      expect.objectContaining({ orderItemId: 'oi1', deliveredQty: '10' }),
    ]);
  });

  it('L3. a partly-delivered item caps at the global remaining quantity (6 of 10)', async () => {
    const user = userEvent.setup();
    setup(legacyPlan({ cumulativeDeliveredQty: 4, remainingQty: 6 }));
    await user.click(await screen.findByRole('button', { name: /^delivered$/i }));
    await screen.findByText(/mark so\/1 delivered\?/i);

    const inputs = screen.getAllByRole('spinbutton') as HTMLInputElement[];
    expect(inputs[0].max).toBe('6');
    expect(inputs[0].value).toBe('6');
  });

  it('L4. the per-trip breakdown row stays hidden (no misleading "This trip" figures)', async () => {
    const user = userEvent.setup();
    setup(legacyPlan());
    await user.click(await screen.findByRole('button', { name: /^delivered$/i }));
    await screen.findByText(/mark so\/1 delivered\?/i);
    expect(screen.queryByText(/this trip:/i)).toBeNull();
    expect(screen.queryByText(/remaining this trip/i)).toBeNull();
  });

  it('L5. an item that is already fully delivered renders no inputs (nothing left to action)', async () => {
    const user = userEvent.setup();
    setup(legacyPlan({ cumulativeDeliveredQty: 10, remainingQty: 0 }));
    await user.click(await screen.findByRole('button', { name: /^delivered$/i }));
    await screen.findByText(/mark so\/1 delivered\?/i);
    expect(screen.queryAllByRole('spinbutton').length).toBe(0);
    expect(document.body.textContent).not.toMatch(/NaN/);
  });
});
