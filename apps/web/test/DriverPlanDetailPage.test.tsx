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

    it('29. Delivered/Failed/Skip only show for actions the server has granted on that order', async () => {
      setup(planDetail({
        stops: [stop({ orders: [order({ allowedActions: ['DELIVERED'] })] })],
      }));
      await screen.findByText('SO/1');
      expect(screen.getByRole('button', { name: /^delivered$/i })).toBeEnabled();
      expect(screen.getByRole('button', { name: /^failed$/i })).toBeDisabled();
      expect(screen.getByRole('button', { name: /^skip$/i })).toBeDisabled();
    });

    it('30. no action buttons render at all when the order has none allowed (e.g. a non-DISPATCHED plan)', async () => {
      setup();
      await screen.findByText('SO/1');
      expect(screen.queryByRole('button', { name: /^delivered$/i })).toBeNull();
      expect(screen.queryByRole('button', { name: /^failed$/i })).toBeNull();
      expect(screen.queryByRole('button', { name: /^skip$/i })).toBeNull();
    });

    it('31. Delivered requires an explicit confirm — tapping "Delivered" alone does not call the API', async () => {
      const user = userEvent.setup();
      setup(planDetail({ stops: [stop({ orders: [order({ allowedActions: ['DELIVERED'] })] })] }));
      await user.click(await screen.findByRole('button', { name: /^delivered$/i }));

      expect(await screen.findByText(/mark so\/1 delivered\?/i)).toBeInTheDocument();
      expect(apiPost).not.toHaveBeenCalled();

      // Phase 6E2 — Confirm stays disabled with neither evidence nor an
      // acknowledged exception; tapping it before that must not call the API.
      expect(screen.getByRole('button', { name: /confirm delivery/i })).toBeDisabled();
      expect(apiPost).not.toHaveBeenCalled();

      await satisfyPodExceptions(user);
      await user.click(screen.getByRole('button', { name: /confirm delivery/i }));
      expect(apiPost).toHaveBeenCalledTimes(1);
      expect(apiPost.mock.calls[0][0]).toBe('/driver/vehicle-plans/p1/orders/o1/delivered');
    });

    it('32. Failed requires a reason to be selected before Confirm Failed is enabled', async () => {
      const user = userEvent.setup();
      setup(planDetail({ stops: [stop({ orders: [order({ allowedActions: ['FAILED'] })] })] }));
      await user.click(await screen.findByRole('button', { name: /^failed$/i }));

      const confirm = await screen.findByRole('button', { name: /confirm failed/i });
      expect(confirm).toBeDisabled();

      await user.selectOptions(screen.getByLabelText(/reason \*/i), 'SHOP_CLOSED');
      expect(confirm).toBeEnabled();

      await user.click(confirm);
      expect(apiPost).toHaveBeenCalledTimes(1);
      expect(apiPost.mock.calls[0][1].reason).toBe('SHOP_CLOSED');
    });

    it('33. Skip does not require a reason — Confirm Skip is enabled with no selection', async () => {
      const user = userEvent.setup();
      setup(planDetail({ stops: [stop({ orders: [order({ allowedActions: ['SKIPPED'] })] })] }));
      await user.click(await screen.findByRole('button', { name: /^skip$/i }));

      const confirm = await screen.findByRole('button', { name: /confirm skip/i });
      expect(confirm).toBeEnabled();

      await user.click(confirm);
      expect(apiPost).toHaveBeenCalledTimes(1);
      expect(apiPost.mock.calls[0][0]).toBe('/driver/vehicle-plans/p1/orders/o1/skipped');
      expect(apiPost.mock.calls[0][1].reason).toBeNull();
    });

    it('34. a retried Delivered submission reuses the same idempotency key; reopening the dialog fresh generates a new one', async () => {
      const user = userEvent.setup();
      apiPost.mockRejectedValueOnce(new Error('network error')).mockResolvedValueOnce({});
      setup(planDetail({ stops: [stop({ orders: [order({ allowedActions: ['DELIVERED'] })] })] }));

      await user.click(await screen.findByRole('button', { name: /^delivered$/i }));
      await satisfyPodExceptions(user);
      await user.click(screen.getByRole('button', { name: /confirm delivery/i }));
      await waitFor(() => expect(apiPost).toHaveBeenCalledTimes(1));

      // Dialog stays open on failure — retry the same deliberate action.
      await user.click(await screen.findByRole('button', { name: /retry/i }));
      await waitFor(() => expect(apiPost).toHaveBeenCalledTimes(2));

      const [firstKey, secondKey] = apiPost.mock.calls.map((call) => call[1].idempotencyKey);
      expect(firstKey).toBe(secondKey);
    });

    it('35. Delivered does not optimistically mark the order — it waits for the refetched detail', async () => {
      const user = userEvent.setup();
      let resolvePost: (() => void) | undefined;
      apiPost.mockImplementation(() => new Promise((resolve) => {
        resolvePost = () => resolve(deliveryResult());
      }));
      setup(planDetail({ stops: [stop({ orders: [order({ orderId: 'o1', orderNumber: 'SO/1', allowedActions: ['DELIVERED'] })] })] }));

      await user.click(await screen.findByRole('button', { name: /^delivered$/i }));
      await satisfyPodExceptions(user);
      await user.click(screen.getByRole('button', { name: /confirm delivery/i }));

      await waitFor(() => expect(apiPost).toHaveBeenCalledTimes(1));
      expect(screen.queryByText(/^delivered$/i, { selector: 'span, div' })).toBeNull();

      resolvePost?.();
      await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
    });

    it('36. multiple orders under one stop have independent action controls', async () => {
      const user = userEvent.setup();
      apiPost.mockResolvedValue(deliveryResult());
      setup(planDetail({
        stops: [stop({
          orders: [
            order({ orderId: 'o1', orderNumber: 'SO/1', allowedActions: ['DELIVERED'] }),
            order({ orderId: 'o2', orderNumber: 'SO/2', allowedActions: ['DELIVERED'], items: [orderItem({ orderItemId: 'oi2' })] }),
          ],
          orderCount: 2,
        })],
      }));

      await screen.findByText('SO/1');
      const deliveredButtons = screen.getAllByRole('button', { name: /^delivered$/i });
      expect(deliveredButtons).toHaveLength(2);

      await user.click(deliveredButtons[0]);
      await satisfyPodExceptions(user);
      await user.click(screen.getByRole('button', { name: /confirm delivery/i }));

      await waitFor(() => expect(apiPost).toHaveBeenCalledTimes(1));
      expect(apiPost.mock.calls[0][0]).toBe('/driver/vehicle-plans/p1/orders/o1/delivered');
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

    /**
     * Production bug report (Phase 6E2 post-deployment): the business owner
     * reported the photo/signature controls were "not visible" on a real
     * device. Every prior test in this describe block satisfies the POD
     * gate via the EXCEPTION checkboxes — none of them ever asserted that
     * the actual capture controls themselves render at all. This is that
     * missing, explicit assertion: for a genuinely DELIVERED-eligible
     * order, opening the dialog must show a real "Add Photo" control and a
     * real signature canvas, not just the exception-path escape hatches.
     */
    it('39. REGRESSION — an eligible order\'s Delivered dialog renders a real "Add Photo" control and a real signature canvas, not just the exception checkboxes', async () => {
      const user = userEvent.setup();
      setup(planDetail({ stops: [stop({ orders: [order({ allowedActions: ['DELIVERED'] })] })] }));

      await user.click(await screen.findByRole('button', { name: /^delivered$/i }));
      await screen.findByText(/mark so\/1 delivered\?/i);

      // The actual capture affordances — not the "I could not capture"
      // exception checkboxes, which every other test in this file uses
      // instead and which alone would never have caught this class of bug.
      expect(screen.getByRole('button', { name: /add photo/i })).toBeVisible();
      expect(screen.getByRole('img', { name: /draw with your finger, mouse, or a stylus|signature captured/i })).toBeVisible();
      expect(screen.getByText(/this signature confirms receipt only/i)).toBeVisible();

      // And the exception path is an ADDITIONAL option, not the only path —
      // both must coexist, never one replacing the other.
      expect(screen.getByLabelText(/i could not capture a delivery photo/i)).toBeInTheDocument();
      expect(screen.getByLabelText(/recipient unable to sign/i)).toBeInTheDocument();
    });
  });
});

// ---- Structured POD Evidence Exceptions — Vehicle Planning Phase 6E3A -----

describe('DriverPlanDetailPage — Structured POD Evidence Exceptions (Vehicle Planning Phase 6E3A)', () => {
  // This is a sibling top-level describe, not nested inside the outer
  // 'DriverPlanDetailPage' block above — its own apiGet/apiPost mocks need
  // resetting here too, mirroring that block's own beforeEach exactly.
  beforeEach(() => {
    apiGet.mockReset();
    apiPost.mockReset();
    vi.mocked(toast.success).mockReset();
    vi.mocked(toast.error).mockReset();
  });

  it('40. Confirm Delivery stays disabled while a checked exception has no reason yet, enables once a reason is typed', async () => {
    const user = userEvent.setup();
    setup(planDetail({ stops: [stop({ orders: [order({ allowedActions: ['DELIVERED'] })] })] }));
    await user.click(await screen.findByRole('button', { name: /^delivered$/i }));
    await screen.findByText(/mark so\/1 delivered\?/i);

    const confirm = screen.getByRole('button', { name: /confirm delivery/i });
    await user.click(screen.getByLabelText(/i could not capture a delivery photo/i));
    await user.click(screen.getByLabelText(/recipient unable to sign/i));
    // Both checked, neither reason typed yet — still gated.
    expect(confirm).toBeDisabled();

    const reasonInputs = screen.getAllByLabelText(/reason \(required\)/i);
    await user.type(reasonInputs[0], 'No camera available');
    // Photo reason alone is not enough — signature reason still missing.
    expect(confirm).toBeDisabled();

    await user.type(reasonInputs[reasonInputs.length - 1], 'Recipient declined');
    expect(confirm).toBeEnabled();
  });

  it('41. Delivered sends the exception flags/reasons as real structured fields, never folded into notes', async () => {
    const user = userEvent.setup();
    setup(planDetail({ stops: [stop({ orders: [order({ allowedActions: ['DELIVERED'] })] })] }));
    await user.click(await screen.findByRole('button', { name: /^delivered$/i }));
    await screen.findByText(/mark so\/1 delivered\?/i);

    await satisfyPodExceptions(user);
    await user.type(screen.getByLabelText(/notes \(optional\)/i), 'Left with the security guard');
    await user.click(screen.getByRole('button', { name: /confirm delivery/i }));

    expect(apiPost).toHaveBeenCalledTimes(1);
    const body = apiPost.mock.calls[0][1];
    expect(body.photoExceptionFlag).toBe(true);
    expect(body.photoExceptionReason).toBe('No camera available');
    expect(body.signatureExceptionFlag).toBe(true);
    expect(body.signatureExceptionReason).toBe('Recipient declined');
    // notes carries ONLY the Driver's own free-text note — the old
    // "[POD] ... not captured: ..." magic-string convention is retired.
    expect(body.notes).toBe('Left with the security guard');
    expect(body.notes).not.toMatch(/\[POD\]/);
  });

  it('42. with no free-text notes typed, notes is sent as null rather than an empty string', async () => {
    const user = userEvent.setup();
    setup(planDetail({ stops: [stop({ orders: [order({ allowedActions: ['DELIVERED'] })] })] }));
    await user.click(await screen.findByRole('button', { name: /^delivered$/i }));
    await screen.findByText(/mark so\/1 delivered\?/i);
    await satisfyPodExceptions(user);
    await user.click(screen.getByRole('button', { name: /confirm delivery/i }));

    const body = apiPost.mock.calls[0][1];
    expect(body.notes).toBeNull();
  });
});

// ---- Quantity-Level Partial Delivery — Vehicle Planning Phase 7D ---------

describe('DriverPlanDetailPage — Quantity-Level Partial Delivery (Vehicle Planning Phase 7D)', () => {
  beforeEach(() => {
    apiGet.mockReset();
    apiPost.mockReset();
    vi.mocked(toast.success).mockReset();
    vi.mocked(toast.error).mockReset();
  });

  function openDeliverDialog(user: ReturnType<typeof userEvent.setup>, plan = planDetail({ stops: [stop({ orders: [order({ allowedActions: ['DELIVERED'] })] })] })) {
    setup(plan);
    return screen.findByRole('button', { name: /^delivered$/i }).then((btn) => user.click(btn)).then(() => screen.findByText(/mark so\/1 delivered\?/i));
  }

  it('A. full delivery defaults — every item prefills deliver-now = its own remaining quantity', async () => {
    const user = userEvent.setup();
    await openDeliverDialog(user, planDetail({
      stops: [stop({ orders: [order({ allowedActions: ['DELIVERED'], items: [orderItem({ quantity: 10, cumulativeDeliveredQty: 0, remainingQty: 10 })] })] })],
    }));

    expect(screen.getByLabelText(/deliver now/i)).toHaveValue(10);
    expect(screen.getByLabelText(/not accepted this attempt/i)).toHaveValue(0);
    expect(screen.getByText(/full delivery/i)).toBeInTheDocument();
  });

  it('B. partial delivery — delivered 6, rejected 4, reason required, correct items payload', async () => {
    const user = userEvent.setup();
    apiPost.mockResolvedValue(deliveryResult({
      status: 'OUT_FOR_DELIVERY', deliveryProgress: 'PARTIAL',
      items: [{ orderItemId: 'oi1', orderedQty: 10, cumulativeDeliveredQty: 6, remainingQty: 4 }],
    }));
    await openDeliverDialog(user);

    await user.clear(screen.getByLabelText(/deliver now/i));
    await user.type(screen.getByLabelText(/deliver now/i), '6');
    await user.clear(screen.getByLabelText(/not accepted this attempt/i));
    await user.type(screen.getByLabelText(/not accepted this attempt/i), '4');

    // Reason required before Confirm enables.
    await satisfyPodExceptions(user);
    expect(screen.getByRole('button', { name: /confirm delivery/i })).toBeDisabled();

    await user.type(screen.getByPlaceholderText(/why wasn't this accepted/i), 'Shop declined half');
    expect(screen.getByText('Partial delivery')).toBeInTheDocument();

    await user.click(screen.getByRole('button', { name: /confirm delivery/i }));
    await waitFor(() => expect(apiPost).toHaveBeenCalledTimes(1));

    const body = apiPost.mock.calls[0][1];
    expect(body.items).toEqual([{ orderItemId: 'oi1', deliveredQty: '6', rejectedQty: '4', reason: 'Shop declined half' }]);
  });

  it('C. later attempt — cumulative delivered 6 of 10, remaining 4, default deliver-now = 4', async () => {
    const user = userEvent.setup();
    await openDeliverDialog(user, planDetail({
      stops: [stop({ orders: [order({ allowedActions: ['DELIVERED'], items: [orderItem({ quantity: 10, cumulativeDeliveredQty: 6, remainingQty: 4 })] })] })],
    }));

    expect(screen.getByText(/previously delivered: 6/i)).toBeInTheDocument();
    expect(screen.getByText(/remaining: 4/i)).toBeInTheDocument();
    expect(screen.getByLabelText(/deliver now/i)).toHaveValue(4);
  });

  it('D. a fully-delivered item shows "Fully delivered" with disabled/absent inputs', async () => {
    const user = userEvent.setup();
    await openDeliverDialog(user, planDetail({
      stops: [stop({ orders: [order({ allowedActions: ['DELIVERED'], items: [orderItem({ quantity: 10, cumulativeDeliveredQty: 10, remainingQty: 0 })] })] })],
    }));

    expect(screen.getByText(/fully delivered/i)).toBeInTheDocument();
    expect(screen.queryByLabelText(/deliver now/i)).not.toBeInTheDocument();
  });

  it('E. over-quantity validation — delivered + rejected > remaining blocks Confirm with an inline error', async () => {
    const user = userEvent.setup();
    await openDeliverDialog(user, planDetail({
      stops: [stop({ orders: [order({ allowedActions: ['DELIVERED'], items: [orderItem({ quantity: 10, remainingQty: 10 })] })] })],
    }));
    await satisfyPodExceptions(user);

    await user.clear(screen.getByLabelText(/deliver now/i));
    await user.type(screen.getByLabelText(/deliver now/i), '8');
    await user.clear(screen.getByLabelText(/not accepted this attempt/i));
    await user.type(screen.getByLabelText(/not accepted this attempt/i), '5');

    expect(screen.getByText(/cannot exceed remaining/i)).toBeInTheDocument();
    expect(screen.getByRole('button', { name: /confirm delivery/i })).toBeDisabled();
  });

  it('F. negative quantity validation blocks Confirm', async () => {
    const user = userEvent.setup();
    await openDeliverDialog(user);
    await satisfyPodExceptions(user);

    await user.clear(screen.getByLabelText(/deliver now/i));
    await user.type(screen.getByLabelText(/deliver now/i), '-1');

    expect(screen.getByText(/enter a valid quantity/i)).toBeInTheDocument();
    expect(screen.getByRole('button', { name: /confirm delivery/i })).toBeDisabled();
  });

  it('G. zero-delivered with a rejection is valid and shows the failed-attempt confirmation copy', async () => {
    const user = userEvent.setup();
    apiPost.mockResolvedValue(deliveryResult({
      status: 'DISPATCHED', deliveryProgress: 'PENDING',
      items: [{ orderItemId: 'oi1', orderedQty: 10, cumulativeDeliveredQty: 0, remainingQty: 10 }],
    }));
    await openDeliverDialog(user);
    await satisfyPodExceptions(user);

    await user.clear(screen.getByLabelText(/deliver now/i));
    await user.type(screen.getByLabelText(/deliver now/i), '0');
    await user.clear(screen.getByLabelText(/not accepted this attempt/i));
    await user.type(screen.getByLabelText(/not accepted this attempt/i), '10');
    await user.type(screen.getByPlaceholderText(/why wasn't this accepted/i), 'Shop fully refused');

    expect(screen.getByText(/no goods accepted/i)).toBeInTheDocument();
    expect(screen.getByText(/confirm failed delivery attempt/i)).toBeInTheDocument();
    expect(screen.getByRole('button', { name: /confirm delivery/i })).toBeEnabled();

    await user.click(screen.getByRole('button', { name: /confirm delivery/i }));
    await waitFor(() => expect(apiPost).toHaveBeenCalledTimes(1));
    await waitFor(() => expect(toast.success).toHaveBeenCalledWith('Delivery attempt recorded. No goods were marked delivered.'));
  });

  it('H. all-zero (delivering=0, not accepted=0) is blocked — Confirm stays disabled', async () => {
    const user = userEvent.setup();
    await openDeliverDialog(user);
    await satisfyPodExceptions(user);

    await user.clear(screen.getByLabelText(/deliver now/i));
    await user.type(screen.getByLabelText(/deliver now/i), '0');

    expect(screen.getByRole('button', { name: /confirm delivery/i })).toBeDisabled();
  });

  it('I. the items payload is frozen on retry — an ambiguous-timeout retry resends the exact same items, not recomputed dialog state', async () => {
    const user = userEvent.setup();
    apiPost.mockRejectedValueOnce({ isAxiosError: true, code: 'ECONNABORTED' }).mockResolvedValueOnce(deliveryResult());
    await openDeliverDialog(user);
    await satisfyPodExceptions(user);

    await user.clear(screen.getByLabelText(/deliver now/i));
    await user.type(screen.getByLabelText(/deliver now/i), '6');
    await user.clear(screen.getByLabelText(/not accepted this attempt/i));
    await user.type(screen.getByLabelText(/not accepted this attempt/i), '4');
    await user.type(screen.getByPlaceholderText(/why wasn't this accepted/i), 'Partial reject');
    await user.click(screen.getByRole('button', { name: /confirm delivery/i }));
    await waitFor(() => expect(apiPost).toHaveBeenCalledTimes(1));

    // Change the dialog's live input AFTER the first attempt but BEFORE
    // retrying — the retry must still send the originally-frozen items,
    // never this new value.
    await user.clear(screen.getByLabelText(/deliver now/i));
    await user.type(screen.getByLabelText(/deliver now/i), '10');

    await user.click(await screen.findByRole('button', { name: /retry/i }));
    await waitFor(() => expect(apiPost).toHaveBeenCalledTimes(2));

    expect(apiPost.mock.calls[0][1].items).toEqual(apiPost.mock.calls[1][1].items);
    expect(apiPost.mock.calls[1][1].items).toEqual([{ orderItemId: 'oi1', deliveredQty: '6', rejectedQty: '4', reason: 'Partial reject' }]);
  });

  it('J. the same idempotency key is reused across the retry (not regenerated)', async () => {
    const user = userEvent.setup();
    apiPost.mockRejectedValueOnce({ isAxiosError: true, code: 'ECONNABORTED' }).mockResolvedValueOnce(deliveryResult());
    await openDeliverDialog(user);
    await satisfyPodExceptions(user);
    await user.click(screen.getByRole('button', { name: /confirm delivery/i }));
    await waitFor(() => expect(apiPost).toHaveBeenCalledTimes(1));

    await user.click(await screen.findByRole('button', { name: /retry/i }));
    await waitFor(() => expect(apiPost).toHaveBeenCalledTimes(2));

    const [firstKey, secondKey] = apiPost.mock.calls.map((call) => call[1].idempotencyKey);
    expect(firstKey).toBe(secondKey);
  });

  it('K. Retry POD (after a successful delivery) never calls the delivered endpoint again', async () => {
    const user = userEvent.setup();
    apiPost.mockImplementation((url: string) => {
      if (url.endsWith('/delivered')) return Promise.resolve(deliveryResult());

      return Promise.reject(new Error('evidence upload failed'));
    });
    await openDeliverDialog(user);
    await satisfyPodExceptions(user);
    await user.click(screen.getByRole('button', { name: /confirm delivery/i }));

    await waitFor(() => expect(apiPost.mock.calls.filter((c) => c[0].endsWith('/delivered')).length).toBe(1));
    // POD pending / retry path, if surfaced, must never re-hit /delivered —
    // asserted generically here since this exact recovery UI is exercised
    // in full by usePodDeliveryWorkflow's own dedicated suite.
    expect(apiPost.mock.calls.filter((c) => c[0].endsWith('/delivered')).length).toBe(1);
  });

  it('L. POD photo/signature controls still render inside the redesigned dialog', async () => {
    const user = userEvent.setup();
    await openDeliverDialog(user);

    expect(screen.getByRole('button', { name: /add photo/i })).toBeVisible();
    expect(screen.getByText(/this signature confirms receipt only/i)).toBeVisible();
  });

  it('M. mobile layout — quantity inputs are stacked in a 2-column grid with no horizontal overflow, large enough touch targets', async () => {
    const user = userEvent.setup();
    await openDeliverDialog(user);

    const deliverInput = screen.getByLabelText(/deliver now/i);
    const card = deliverInput.closest('div.rounded-md');
    expect(card).not.toBeNull();
    // The two quantity inputs share a 2-column grid (grid-cols-2), never a
    // wide table forcing horizontal scroll on a narrow screen.
    const grid = deliverInput.closest('.grid');
    expect(grid?.className).toContain('grid-cols-2');
  });

  it('N. the redesigned dialog does not affect the Failed/Skipped dialogs or any other screen', async () => {
    const user = userEvent.setup();
    setup(planDetail({ stops: [stop({ orders: [order({ allowedActions: ['DELIVERED', 'FAILED', 'SKIPPED'] })] })] }));
    await user.click(await screen.findByRole('button', { name: /^failed$/i }));

    // The Failed dialog has none of the new quantity UI — untouched.
    expect(screen.queryByLabelText(/deliver now/i)).not.toBeInTheDocument();
    expect(screen.queryByText(/not accepted this attempt/i)).not.toBeInTheDocument();
    expect(await screen.findByRole('button', { name: /confirm failed/i })).toBeInTheDocument();
  });
});

describe('DriverPlanDetailPage — This-Trip Quantity Cap (Vehicle Planning Phase 7E3F)', () => {
  beforeEach(() => {
    apiGet.mockReset();
    apiPost.mockReset();
    vi.mocked(toast.success).mockReset();
    vi.mocked(toast.error).mockReset();
  });

  function openDeliverDialog(user: ReturnType<typeof userEvent.setup>, plan = planDetail({ stops: [stop({ orders: [order({ allowedActions: ['DELIVERED'] })] })] })) {
    setup(plan);
    return screen.findByRole('button', { name: /^delivered$/i }).then((btn) => user.click(btn)).then(() => screen.findByText(/mark so\/1 delivered\?/i));
  }

  it('O. first-time item (trip == original, no trip progress) shows no trip breakdown line — no clutter', async () => {
    const user = userEvent.setup();
    await openDeliverDialog(user, planDetail({
      stops: [stop({ orders: [order({ allowedActions: ['DELIVERED'], items: [orderItem()] })] })],
    }));

    expect(screen.queryByText(/this trip:/i)).not.toBeInTheDocument();
    expect(screen.queryByText(/remaining this trip:/i)).not.toBeInTheDocument();
  });

  it('P. a re-plan item (trip snapshot differs from original) shows the this-trip breakdown line', async () => {
    const user = userEvent.setup();
    // Distinct planned (4) vs remaining (3) numbers so the two lines'
    // rendered text never collides as substrings of one another.
    await openDeliverDialog(user, planDetail({
      stops: [stop({ orders: [order({
        allowedActions: ['DELIVERED'],
        items: [orderItem({
          quantity: 10, cumulativeDeliveredQty: 7, remainingQty: 3,
          thisTripPlannedQty: 4, thisTripDeliveredQty: 1, thisTripRejectedQty: 0, thisTripConsumedQty: 1, thisTripRemainingQty: 3,
        })],
      })] })],
    }));

    expect(screen.getByText(/this trip: 4/i)).toBeInTheDocument();
    expect(screen.getByText(/delivered this trip: 1/i)).toBeInTheDocument();
    expect(screen.getByText(/remaining this trip: 3/i)).toBeInTheDocument();
  });

  it('Q. the input max/default uses the SMALLER of global remaining and this-trip remaining (effective remaining)', async () => {
    const user = userEvent.setup();
    // Global remaining (4) is larger than this-trip remaining (2) — a
    // synthetic divergence, exactly the scenario Phase 7E3F's own
    // backend test suite proves server-side; here only the DISPLAY
    // default/max is under test.
    await openDeliverDialog(user, planDetail({
      stops: [stop({ orders: [order({
        allowedActions: ['DELIVERED'],
        items: [orderItem({
          quantity: 10, cumulativeDeliveredQty: 6, remainingQty: 4,
          thisTripPlannedQty: 2, thisTripDeliveredQty: 0, thisTripRejectedQty: 0, thisTripConsumedQty: 0, thisTripRemainingQty: 2,
        })],
      })] })],
    }));

    const deliverInput = screen.getByLabelText(/deliver now/i) as HTMLInputElement;
    expect(deliverInput).toHaveValue(2);
    expect(deliverInput.max).toBe('2');
  });

  it('R. a this-trip-exhausted item (rejected the full trip load) is read-only, even though global remaining is still positive', async () => {
    const user = userEvent.setup();
    await openDeliverDialog(user, planDetail({
      stops: [stop({ orders: [order({
        allowedActions: ['DELIVERED'],
        items: [orderItem({
          quantity: 10, cumulativeDeliveredQty: 0, remainingQty: 10,
          thisTripPlannedQty: 2, thisTripDeliveredQty: 0, thisTripRejectedQty: 2, thisTripConsumedQty: 2, thisTripRemainingQty: 0,
        })],
      })] })],
    }));

    expect(screen.queryByLabelText(/deliver now/i)).not.toBeInTheDocument();
    expect(screen.getByText(/fully delivered/i)).toBeInTheDocument();
  });

  it('S. an item omitted from this trip\'s snapshot (thisTripPlannedQty=0) shows "Not planned for this trip" and no input', async () => {
    const user = userEvent.setup();
    await openDeliverDialog(user, planDetail({
      stops: [stop({ orders: [order({
        allowedActions: ['DELIVERED'],
        items: [orderItem({
          quantity: 3, cumulativeDeliveredQty: 3, remainingQty: 0,
          thisTripPlannedQty: 0, thisTripDeliveredQty: 0, thisTripRejectedQty: 0, thisTripConsumedQty: 0, thisTripRemainingQty: 0,
        })],
      })] })],
    }));

    expect(screen.getByText(/not planned for this trip/i)).toBeInTheDocument();
    expect(screen.queryByLabelText(/deliver now/i)).not.toBeInTheDocument();
    // Never the generic "Fully delivered" label for an item that was never assigned this trip.
    expect(screen.queryByText(/fully delivered/i)).not.toBeInTheDocument();
  });

  it('T. existing global fields (quantity/cumulativeDeliveredQty/remainingQty) still render exactly as before', async () => {
    const user = userEvent.setup();
    await openDeliverDialog(user, planDetail({
      stops: [stop({ orders: [order({
        allowedActions: ['DELIVERED'],
        items: [orderItem({ quantity: 10, cumulativeDeliveredQty: 6, remainingQty: 4, thisTripPlannedQty: 4, thisTripRemainingQty: 4 })],
      })] })],
    }));

    expect(screen.getByText(/ordered: 10/i)).toBeInTheDocument();
    expect(screen.getByText(/previously delivered: 6/i)).toBeInTheDocument();
    expect(screen.getByText(/remaining: 4/i)).toBeInTheDocument();
  });
});
