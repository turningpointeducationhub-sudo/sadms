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

describe('DriverPlanDetailPage — legacy production payload (no thisTrip* fields), P21 Delivered button', () => {
  beforeEach(() => {
    apiGet.mockReset();
    apiPost.mockReset();
  });

  it('L1. an item with remaining quantity shows the single Delivered button (no NaN, no Failed/Skip)', async () => {
    setup(legacyPlan());
    expect(await screen.findByRole('button', { name: /^delivered$/i })).toBeEnabled();
    expect(screen.queryByRole('button', { name: /^failed$/i })).toBeNull();
    expect(screen.queryByRole('button', { name: /^skip$/i })).toBeNull();
    expect(document.body.textContent).not.toMatch(/NaN/);
  });

  it('L2. tapping Delivered opens the screen and asks the server for the quantities — nothing is written', async () => {
    const user = userEvent.setup();
    apiPost.mockResolvedValue({
      orderId: 'o1', orderNumber: 'SO/1', planNumber: 'VP/1', retailer: { name: 'Shop One', code: 'SHOP1' }, outcome: 'FULL',
      lines: [], totals: { acceptedQty: 0, unacceptedQty: 0, acceptedValue: 0, unacceptedValue: 0 },
      money: { invoiced: true, invoiceNumber: null, billedAmount: 0, creditNotesIssued: 0, paymentsReceived: 0, refundsPaid: 0, moneyRetained: 0, pendingCheques: 0, invoiceOutstanding: 0, refundDue: 0, deliveredValueToDate: 0, notYetDeliveredValue: 0, collectibleNow: 0 },
      paymentAllowed: true, fullyDeliveredAfter: true,
    });
    setup(legacyPlan());
    await user.click(await screen.findByRole('button', { name: /^delivered$/i }));
    await screen.findByTestId('delivery-sheet');
    expect(apiPost).toHaveBeenCalledTimes(1);
    expect(apiPost.mock.calls[0][0]).toBe('/driver/vehicle-plans/p1/orders/o1/delivery-quote');
  });

  it('L3. a partly-delivered legacy item (6 of 10) still offers Delivered for the rest', async () => {
    setup(legacyPlan({ cumulativeDeliveredQty: 6, remainingQty: 4 }));
    expect(await screen.findByRole('button', { name: /^delivered$/i })).toBeInTheDocument();
  });

  it('L4. a fully delivered legacy item leaves nothing to deliver — a note, not a button', async () => {
    setup(legacyPlan({ cumulativeDeliveredQty: 10, remainingQty: 0 }));
    expect(await screen.findByText(/nothing left to deliver for this order on this trip/i)).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /^delivered$/i })).toBeNull();
  });
});
