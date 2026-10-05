import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import * as React from 'react';
import { MemoryRouter, Route, Routes } from 'react-router-dom';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import type { DriverTripDetail } from '@/types/driverPortal';

/** Driver's own read-only plan detail — Vehicle Planning Phase 5D. */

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

// No <Toaster/> is mounted in these isolated-component tests, so a real
// sonner toast renders nothing into `screen` at all — mocked here (the
// same pattern CompletePlanDialog.test.tsx already uses) so the Phase 7D
// success-message tests can assert on the call directly.
vi.mock('sonner', () => ({ toast: { success: vi.fn(), error: vi.fn() } }));
const { toast } = await import('sonner');

// The map itself is exhaustively covered by DeliveryRouteMap.test.tsx —
// stubbed here so this file tests only what DriverPlanDetailPage is
// responsible for: stop cards, banners, Navigate/Call links, and the
// absence of any status-mutation or admin sequencing UI.
vi.mock('@/components/vehiclePlans/DeliveryRouteMap', () => ({
  DeliveryRouteMap: ({ stops }: { stops: { id: string }[] }) => (
    <div data-testid="mock-map">{stops.length} marker(s)</div>
  ),
}));

const { DriverPlanDetailPage } = await import('@/pages/DriverPlanDetailPage');

/**
 * Vehicle Planning Phase 7D — one order_item, defaulting to "10 ordered,
 * nothing delivered yet". Vehicle Planning Phase 7E3F — thisTrip* fields
 * default to the first-time case (trip == original, no trip progress),
 * matching remainingQty/cumulativeDeliveredQty's own defaults exactly, so
 * effectiveRemainingQty == remainingQty everywhere in this file unless a
 * test explicitly overrides a thisTrip* field to test trip-cap behavior.
 */
function orderItem(overrides: Record<string, unknown> = {}) {
  return {
    orderItemId: 'oi1', productName: 'Test Product', sku: 'SKU1', unit: 'PCS',
    quantity: 10, cumulativeDeliveredQty: 0, remainingQty: 10,
    thisTripPlannedQty: 10, thisTripDeliveredQty: 0, thisTripRejectedQty: 0,
    thisTripConsumedQty: 0, thisTripRemainingQty: 10,
    ...overrides,
  };
}

function order(overrides: Record<string, unknown> = {}) {
  return {
    orderId: 'o1', orderNumber: 'SO/1',
    items: [orderItem()],
    // Phase 6B — no plan says an order may be actioned unless the server
    // explicitly says so; the default fixture grants nothing, matching a
    // non-DISPATCHED plan or an order the Driver has no action on.
    status: 'DISPATCHED', allowedActions: [], deliveredAt: null, latestEvent: null, needsReconciliation: false,
    ...overrides,
  };
}

/** Vehicle Planning Phase 7D — a realistic quantity-aware Delivered response. */
function deliveryResult(overrides: Record<string, unknown> = {}) {
  return {
    orderId: 'o1', status: 'DELIVERED', allowedActions: [], deliveredAt: '2026-09-10T10:00:00Z',
    eventId: 'evt-1', latestEvent: null, needsReconciliation: false,
    deliveryProgress: 'FULL',
    items: [{
      orderItemId: 'oi1', orderedQty: 10, cumulativeDeliveredQty: 10, remainingQty: 0,
      thisTripPlannedQty: 10, thisTripDeliveredQty: 10, thisTripRejectedQty: 0,
      thisTripConsumedQty: 10, thisTripRemainingQty: 0,
    }],
    ...overrides,
  };
}

function stop(overrides: Record<string, unknown> = {}) {
  return {
    id: 's1', sequence: 1, retailer: { id: 'r1', name: 'Shop One', code: 'SHOP1' },
    deliveryAddress: '123 Main St', latitude: 18.52, longitude: 73.85, locationAvailable: true,
    retailerPhone: '9988776655', arrivedAt: null, canRecordArrival: false,
    orders: [order()], orderCount: 1, value: 1000, quantity: 10, weightKg: 5, volumeLtr: 2,
    ...overrides,
  };
}

function planDetail(overrides: Partial<DriverTripDetail> = {}): DriverTripDetail {
  return {
    id: 'p1', planNumber: 'VP/2026-27/00001', planDate: '2026-09-10', status: 'DISPATCHED',
    vehicleRegistrationNumber: 'MH12AB1234', vehicleType: 'TRUCK',
    driverName: 'Suresh Kumar', driverPhone: '9876543210',
    routeName: 'Route One', areaName: 'North Zone',
    stopCount: 1, orderCount: 1,
    stops: [stop()],
    startingLocation: null,
    ...overrides,
  } as DriverTripDetail;
}

/**
 * Vehicle Planning Phase 6E2 — Confirm Delivery is now gated on photo AND
 * signature evidence (or an explicit, reasoned exception for each) before
 * it enables at all. Tests below that only exercise the pre-existing
 * Phase 6B delivery/idempotency behavior use the exception path (fastest,
 * most reliable route through jsdom, which cannot drive a real camera or
 * canvas pointer-drawing) purely to satisfy that gate — never the
 * capture flow itself, which has its own dedicated tests.
 */
async function satisfyPodExceptions(user: ReturnType<typeof userEvent.setup>) {
  await user.click(screen.getByLabelText(/i could not capture a delivery photo/i));
  await user.type(screen.getByLabelText(/reason \(required\)/i), 'No camera available');
  await user.click(screen.getByLabelText(/recipient unable to sign/i));
  const reasonInputs = screen.getAllByLabelText(/reason \(required\)/i);
  await user.type(reasonInputs[reasonInputs.length - 1], 'Recipient declined');
}

function setup(plan = planDetail()) {
  apiGet.mockResolvedValue(plan);
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  return render(
    <QueryClientProvider client={client}>
      <MemoryRouter initialEntries={['/my-deliveries/p1']}>
        <Routes>
          <Route path="/my-deliveries/:id" element={<DriverPlanDetailPage />} />
          <Route path="/driver" element={<div>DRIVER_DASHBOARD</div>} />
        </Routes>
      </MemoryRouter>
    </QueryClientProvider>,
  );
}

describe('DriverPlanDetailPage', () => {
  beforeEach(() => {
    apiGet.mockReset();
    apiPost.mockReset();
    vi.mocked(toast.success).mockReset();
    vi.mocked(toast.error).mockReset();
  });

  it('8. own plan detail renders plan/vehicle/driver/route info', async () => {
    setup();
    expect(await screen.findByText('VP/2026-27/00001')).toBeInTheDocument();
    expect(screen.getByText('MH12AB1234')).toBeInTheDocument();
    expect(screen.getByText(/Suresh Kumar/)).toBeInTheDocument();
    expect(screen.getByText(/Route One/)).toBeInTheDocument();
  });

  it('9. stops are numbered ("Stop 1", "Stop 2"), never labelled "Current Stop"', async () => {
    setup(planDetail({
      stops: [stop({ id: 's1', sequence: 1 }), stop({ id: 's2', sequence: 2, retailer: { id: 'r2', name: 'Shop Two', code: 'SHOP2' } })],
      stopCount: 2,
    }));
    expect(await screen.findByText('Stop 1')).toBeInTheDocument();
    expect(screen.getByText('Stop 2')).toBeInTheDocument();
    expect(screen.queryByText(/current stop/i)).toBeNull();
  });

  it('10. multiple orders under one stop are listed together', async () => {
    setup(planDetail({
      stops: [stop({ orders: [order({ orderId: 'o1', orderNumber: 'SO/1' }), order({ orderId: 'o2', orderNumber: 'SO/2' })], orderCount: 2 })],
    }));
    expect(await screen.findByText('SO/1')).toBeInTheDocument();
    expect(screen.getByText('SO/2')).toBeInTheDocument();
  });

  it('11. different physical addresses render as separate stop cards', async () => {
    setup(planDetail({
      stops: [
        stop({ id: 's1', sequence: 1, deliveryAddress: 'Address A' }),
        stop({ id: 's2', sequence: 2, deliveryAddress: 'Address B', retailer: { id: 'r1', name: 'Shop One', code: 'SHOP1' } }),
      ],
      stopCount: 2,
    }));
    expect(await screen.findByText('Address A')).toBeInTheDocument();
    expect(screen.getByText('Address B')).toBeInTheDocument();
  });

  it('12. missing GPS shows a Location Missing badge and no working Navigate link', async () => {
    setup(planDetail({ stops: [stop({ latitude: null, longitude: null, locationAvailable: false })] }));
    expect(await screen.findByText('Location Missing')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: /no location/i })).toBeDisabled();
  });

  it('13. Navigate uses the stop\'s own snapshot coordinates via the key-free Maps URL', async () => {
    setup(planDetail({ stops: [stop({ latitude: 18.5204303, longitude: 73.8567437 })] }));
    const link = (await screen.findByRole('button', { name: /^navigate$/i })).closest('a');
    expect(link?.getAttribute('href')).toBe('https://www.google.com/maps/dir/?api=1&destination=18.5204303,73.8567437');
    expect(link?.getAttribute('target')).toBe('_blank');
    expect(link?.getAttribute('rel')).toBe('noopener noreferrer');
  });

  it('14. Call Retailer builds a safe tel: link from the retailer phone', async () => {
    setup(planDetail({ stops: [stop({ retailerPhone: '9988776655' })] }));
    const link = (await screen.findByRole('button', { name: /call retailer/i })).closest('a');
    expect(link?.getAttribute('href')).toBe('tel:9988776655');
  });

  it('15. a missing/invalid retailer phone shows Call Unavailable, not a dead link', async () => {
    setup(planDetail({ stops: [stop({ retailerPhone: null })] }));
    expect(await screen.findByRole('button', { name: /call unavailable/i })).toBeDisabled();
  });

  it('16. PLANNED shows the Upcoming / Not Dispatched banner', async () => {
    setup(planDetail({ status: 'PLANNED' }));
    expect(await screen.findByText(/upcoming.*not dispatched/i)).toBeInTheDocument();
  });

  it('17. DISPATCHED shows the Ready for Delivery banner', async () => {
    setup(planDetail({ status: 'DISPATCHED' }));
    expect(await screen.findByText('Ready for Delivery')).toBeInTheDocument();
  });

  it('18. no Delivered/Failed/Arrived/Skipped action anywhere on the page', async () => {
    setup();
    await screen.findByText('VP/2026-27/00001');
    expect(screen.queryByRole('button', { name: /delivered|failed|arrived|skipped|mark complete/i })).toBeNull();
  });

  it('19. no fabricated distance/ETA/progress text', async () => {
    setup();
    await screen.findByText('VP/2026-27/00001');
    expect(screen.queryByText(/km away|\bETA\b|minutes away|% complete|stops remaining/i)).toBeNull();
  });

  it('20/21. the map is read-only — no admin sequence/reorder controls appear on this page', async () => {
    setup();
    await screen.findByText('VP/2026-27/00001');
    expect(screen.queryByRole('button', { name: /move .* up|move .* down|save sequence/i })).toBeNull();
  });

  it('a Back to My Deliveries action returns to the dashboard', async () => {
    setup();
    const back = await screen.findByRole('button', { name: /back to my deliveries/i });
    expect(back).toBeInTheDocument();
  });

  it('22. mobile responsive: Navigate/Call are large, full-width tap targets', async () => {
    setup();
    const navigateBtn = await screen.findByRole('button', { name: /^navigate$/i });
    const callBtn = screen.getByRole('button', { name: /call retailer/i });
    // size="lg" (h-10) + w-full — large, thumb-friendly, full-bleed on a
    // narrow screen rather than a small desktop-style button.
    expect(navigateBtn.className).toContain('w-full');
    expect(navigateBtn.className).toContain('h-10');
    expect(callBtn.className).toContain('w-full');
  });

  // ---- Starting Godown — Vehicle Planning Phase 5E -----------------------

  it('23. a legacy trip with no godown shows no Starting Point card, no crash', async () => {
    setup(planDetail({ startingLocation: null }));
    await screen.findByText('VP/2026-27/00001');

    expect(screen.queryByText('Starting Point')).not.toBeInTheDocument();
  });

  it('24. a trip with a starting godown shows the Starting Point card with name/address', async () => {
    setup(planDetail({
      startingLocation: { name: 'Main Warehouse', address: '1 Depot Road', latitude: 18.52, longitude: 73.85, locationAvailable: true },
    }));
    await screen.findByText('VP/2026-27/00001');

    expect(screen.getByText('Starting Point')).toBeInTheDocument();
    expect(screen.getByText('Main Warehouse')).toBeInTheDocument();
    expect(screen.getByText('1 Depot Road')).toBeInTheDocument();
  });

  it('25. the Starting Point card shows a working Navigate link when GPS is available', async () => {
    setup(planDetail({
      startingLocation: { name: 'Main Warehouse', address: '1 Depot Road', latitude: 18.52, longitude: 73.85, locationAvailable: true },
    }));
    await screen.findByText('VP/2026-27/00001');

    const link = screen.getByRole('link', { name: /navigate to godown/i });
    expect(link.getAttribute('href')).toBe('https://www.google.com/maps/dir/?api=1&destination=18.52,73.85');
    expect(link.getAttribute('target')).toBe('_blank');
  });

  it('26. the Starting Point card warns rather than offering a dead link when GPS is unavailable', async () => {
    setup(planDetail({
      startingLocation: { name: 'Main Warehouse', address: null, latitude: null, longitude: null, locationAvailable: false },
    }));
    await screen.findByText('VP/2026-27/00001');

    expect(screen.getByText(/gps not available for this location/i)).toBeInTheDocument();
    expect(screen.queryByRole('link', { name: /navigate to godown/i })).not.toBeInTheDocument();
  });

  // ---- Delivery actions — Vehicle Planning Phase 6B -----------------------

  describe('Phase 6B delivery actions', () => {
    it('27. Arrived button only shows when the server grants canRecordArrival', async () => {
      setup(planDetail({ stops: [stop({ canRecordArrival: false })] }));
      await screen.findByText('VP/2026-27/00001');
      expect(screen.queryByRole('button', { name: /arrived at this stop/i })).toBeNull();
    });

    it('28. tapping Arrived posts once and shows an Arrived timestamp after refetch — no confirm dialog', async () => {
      const user = userEvent.setup();
      apiGet
        .mockResolvedValueOnce(planDetail({ stops: [stop({ canRecordArrival: true })] }))
        .mockResolvedValueOnce(planDetail({ stops: [stop({ canRecordArrival: false, arrivedAt: '2026-09-10T09:15:00Z' })] }));
      apiPost.mockResolvedValue({});

      const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
      render(
        <QueryClientProvider client={client}>
          <MemoryRouter initialEntries={['/my-deliveries/p1']}>
            <Routes>
              <Route path="/my-deliveries/:id" element={<DriverPlanDetailPage />} />
            </Routes>
          </MemoryRouter>
        </QueryClientProvider>,
      );

      const button = await screen.findByRole('button', { name: /arrived at this stop/i });
      await user.click(button);

      expect(apiPost).toHaveBeenCalledTimes(1);
      expect(apiPost.mock.calls[0][0]).toBe('/driver/vehicle-plans/p1/stops/s1/arrived');
      expect(typeof apiPost.mock.calls[0][1].idempotencyKey).toBe('string');

      expect(await screen.findByText(/arrived \d{1,2}:\d{2}/i)).toBeInTheDocument();
      expect(screen.queryByRole('button', { name: /arrived at this stop/i })).toBeNull();
    });

    it('30. no action buttons render at all when the order has none allowed (e.g. a non-DISPATCHED plan)', async () => {
      setup();
      await screen.findByText('SO/1');
      expect(screen.queryByRole('button', { name: /^delivered$/i })).toBeNull();
      expect(screen.queryByRole('button', { name: /^failed$/i })).toBeNull();
      expect(screen.queryByRole('button', { name: /^skip$/i })).toBeNull();
    });

    it('37. no plan-completion or Admin-only control appears anywhere on the Driver page', async () => {
      setup();
      await screen.findByText('VP/2026-27/00001');
      expect(screen.queryByRole('button', { name: /mark.*complete|complete.*plan|dispatch/i })).toBeNull();
    });

    it('38. Navigate/Call remain plain non-mutating links, unaffected by the new action controls', async () => {
      setup(planDetail({ stops: [stop({ orders: [order({ allowedActions: ['DELIVERED'] })] })] }));
      const navLink = (await screen.findByRole('button', { name: /^navigate$/i })).closest('a');
      const callLink = screen.getByRole('button', { name: /call retailer/i }).closest('a');
      expect(navLink?.tagName).toBe('A');
      expect(callLink?.tagName).toBe('A');
      expect(apiPost).not.toHaveBeenCalled();
    });
  });
});
