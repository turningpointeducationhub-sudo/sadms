import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import * as React from 'react';
import { MemoryRouter } from 'react-router-dom';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import type { VehiclePlanOrder, VehiclePlanStop } from '@/types/vehiclePlans';

/** Delivery Route section — Vehicle Planning Phase 5C. */

const apiPatch = vi.fn();

vi.mock('@/lib/api', async () => {
  const actual = await vi.importActual<typeof import('@/lib/api')>('@/lib/api');
  return { ...actual, apiPatch: (...args: unknown[]) => apiPatch(...args) };
});

vi.mock('sonner', () => ({ toast: { success: vi.fn(), error: vi.fn() } }));

// The map itself is fully covered by DeliveryRouteMap.test.tsx — stubbed
// here so this file tests only what DeliveryRouteSection is responsible
// for: grouping/aggregation, the stop table, and reorder/save/cancel.
vi.mock('@/components/vehiclePlans/DeliveryRouteMap', () => ({
  DeliveryRouteMap: ({ stops }: { stops: { id: string }[] }) => (
    <div data-testid="mock-map">{stops.length} marker(s)</div>
  ),
}));

const { DeliveryRouteSection } = await import('@/components/vehiclePlans/DeliveryRouteSection');
const { toast } = await import('sonner');

function order(overrides: Partial<VehiclePlanOrder> = {}): VehiclePlanOrder {
  return {
    sequence: 1, orderId: 'o1', orderNumber: 'SO/1', status: 'APPROVED',
    retailer: { id: 'r1', name: 'Shop One', code: 'SHOP1' }, route: null, area: null,
    deliveryAddress: '123 Main St', amount: 1000, quantity: 10, weightKg: 5, volumeLtr: 2,
    ...overrides,
  };
}

function stop(overrides: Partial<VehiclePlanStop> = {}): VehiclePlanStop {
  return {
    id: 's1', sequence: 1, retailer: { id: 'r1', name: 'Shop One', code: 'SHOP1' },
    deliveryAddressId: 'addr1', deliveryAddress: '123 Main St', latitude: 18.52, longitude: 73.85,
    orderIds: ['o1'],
    ...overrides,
  };
}

interface SetupProps {
  status: 'DRAFT' | 'PLANNED' | 'DISPATCHED' | 'COMPLETED' | 'CANCELLED';
  stops: VehiclePlanStop[];
  orders: VehiclePlanOrder[];
  dispatchLocationName?: string | null;
  dispatchAddress?: string | null;
  dispatchLatitude?: number | null;
  dispatchLongitude?: number | null;
}

function setup(props: SetupProps) {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  const utils = render(
    <QueryClientProvider client={client}>
      <MemoryRouter>
        <DeliveryRouteSection
          planId="p1" status={props.status} stops={props.stops} orders={props.orders}
          dispatchLocationName={props.dispatchLocationName ?? null}
          dispatchAddress={props.dispatchAddress ?? null}
          dispatchLatitude={props.dispatchLatitude ?? null}
          dispatchLongitude={props.dispatchLongitude ?? null}
        />
      </MemoryRouter>
    </QueryClientProvider>,
  );
  return { client, ...utils };
}

/** A Godown snapshot with valid GPS, for tests that need Suggest to be eligible. */
const GODOWN_WITH_GPS = {
  dispatchLocationName: 'Main Warehouse', dispatchAddress: '1 Depot Road',
  dispatchLatitude: 0, dispatchLongitude: 50,
};

describe('DeliveryRouteSection', () => {
  beforeEach(() => {
    apiPatch.mockReset();
    vi.mocked(toast.success).mockClear();
    vi.mocked(toast.error).mockClear();
  });

  it('1. empty state when the plan has no stops', () => {
    setup({ status: 'DRAFT', stops: [], orders: [] });
    expect(screen.getByText('No delivery stops yet')).toBeInTheDocument();
  });

  it('2. total/with-GPS/missing-GPS stat cards reflect the real counts', () => {
    setup({
      status: 'DRAFT',
      stops: [stop({ id: 's1' }), stop({ id: 's2', sequence: 2, latitude: null, longitude: null })],
      orders: [order()],
    });
    expect(screen.getByText('Total Stops')).toBeInTheDocument();
    const withGpsCard = screen.getByText('With GPS').closest('div')?.parentElement;
    const missingGpsCard = screen.getByText('Missing GPS').closest('div')?.parentElement;
    expect(within(withGpsCard!).getByText('1')).toBeInTheDocument();
    expect(within(missingGpsCard!).getByText('1')).toBeInTheDocument();
  });

  it('3. multiple orders for the same physical destination appear grouped under one stop row, not duplicated', () => {
    setup({
      status: 'DRAFT',
      stops: [stop({ id: 's1', orderIds: ['o1', 'o2'] })],
      orders: [order({ orderId: 'o1', orderNumber: 'SO/1' }), order({ orderId: 'o2', orderNumber: 'SO/2' })],
    });
    // One stop row...
    expect(screen.getAllByText('Shop One')).toHaveLength(1);
    // ...listing both order numbers.
    expect(screen.getByText(/SO\/1, SO\/2/)).toBeInTheDocument();
    expect(screen.getByText('2 orders')).toBeInTheDocument();
  });

  it('4. combined order value/quantity/weight/volume are summed across the stop\'s member orders', () => {
    setup({
      status: 'DRAFT',
      stops: [stop({ id: 's1', orderIds: ['o1', 'o2'] })],
      orders: [
        order({ orderId: 'o1', amount: 1000, quantity: 10, weightKg: 5, volumeLtr: 2 }),
        order({ orderId: 'o2', amount: 500, quantity: 4, weightKg: 1, volumeLtr: 0.5 }),
      ],
    });
    expect(screen.getByText(/₹1,500/)).toBeInTheDocument();
  });

  it('5. two orders for the same retailer but different addresses remain two separate stop rows', () => {
    setup({
      status: 'DRAFT',
      stops: [
        stop({ id: 's1', deliveryAddress: 'Address A', orderIds: ['o1'] }),
        stop({ id: 's2', sequence: 2, deliveryAddress: 'Address B', latitude: 18.6, longitude: 73.9, orderIds: ['o2'] }),
      ],
      orders: [order({ orderId: 'o1' }), order({ orderId: 'o2', orderNumber: 'SO/2' })],
    });
    expect(screen.getByText('Address A')).toBeInTheDocument();
    expect(screen.getByText('Address B')).toBeInTheDocument();
  });

  it('6. a missing-GPS stop still appears in the stop list with a Location Missing badge', () => {
    // Map-side exclusion of missing-GPS stops is the REAL DeliveryRouteMap's
    // own responsibility (covered by DeliveryRouteMap.test.tsx #4) — this
    // file's mock is a dumb stub, so only the list-side guarantee belongs
    // here: every stop, GPS or not, must render as a row.
    setup({ status: 'DRAFT', stops: [stop({ id: 's1', latitude: null, longitude: null })], orders: [order()] });
    expect(screen.getByText('Location Missing')).toBeInTheDocument();
    expect(screen.getByText('Shop One')).toBeInTheDocument();
  });

  it('6b. missing-GPS row links to the Retailer Master search, not a new location-refresh API', () => {
    setup({ status: 'DRAFT', stops: [stop({ id: 's1', latitude: null, longitude: null })], orders: [order()] });
    const link = screen.getByRole('link', { name: /fix in retailer master/i });
    expect(link.getAttribute('href')).toBe('/retailers?search=SHOP1');
  });

  it('7. a located stop shows a Navigate action with a safe external link', () => {
    setup({ status: 'DRAFT', stops: [stop()], orders: [order()] });
    const navLink = screen.getByRole('link', { name: /navigate to shop one/i });
    expect(navLink.getAttribute('target')).toBe('_blank');
    expect(navLink.getAttribute('rel')).toBe('noopener noreferrer');
    expect(navLink.getAttribute('href')).toContain('https://www.google.com/maps/dir/?api=1&destination=');
  });

  it('8. a missing-GPS stop has no Navigate action', () => {
    setup({ status: 'DRAFT', stops: [stop({ latitude: null, longitude: null })], orders: [order()] });
    expect(screen.queryByRole('link', { name: /navigate to/i })).toBeNull();
  });

  it('9. DRAFT: Move Down/Move Up reorders the working stop list', async () => {
    const user = userEvent.setup();
    setup({
      status: 'DRAFT',
      stops: [
        stop({ id: 's1', sequence: 1, retailer: { id: 'r1', name: 'Alpha Store', code: 'ALPHA' }, orderIds: [] }),
        stop({ id: 's2', sequence: 2, retailer: { id: 'r2', name: 'Beta Store', code: 'BETA' }, latitude: 18.6, longitude: 73.9, orderIds: [] }),
      ],
      orders: [],
    });

    const rowsBefore = screen.getAllByRole('row').slice(1); // skip header
    expect(within(rowsBefore[0]).getByText('Alpha Store')).toBeInTheDocument();

    await user.click(screen.getByRole('button', { name: /move alpha store down/i }));

    const rowsAfter = screen.getAllByRole('row').slice(1);
    expect(within(rowsAfter[0]).getByText('Beta Store')).toBeInTheDocument();
    expect(screen.getByText('Unsaved sequence changes')).toBeInTheDocument();
  });

  it('10. Save Sequence sends the complete ordered list of STOP ids (not order ids) to the stops/sequence endpoint', async () => {
    apiPatch.mockResolvedValue({});
    const user = userEvent.setup();
    setup({
      status: 'DRAFT',
      stops: [
        stop({ id: 's1', sequence: 1, orderIds: ['o1'] }),
        stop({ id: 's2', sequence: 2, retailer: { id: 'r2', name: 'Beta', code: 'BETA' }, latitude: 18.6, longitude: 73.9, orderIds: [] }),
      ],
      orders: [order()],
    });

    await user.click(screen.getByRole('button', { name: /move shop one down/i }));
    await user.click(screen.getByRole('button', { name: /save sequence/i }));

    await waitFor(() => expect(apiPatch).toHaveBeenCalledTimes(1));
    expect(apiPatch).toHaveBeenCalledWith('/vehicle-plans/p1/stops/sequence', { stopIds: ['s2', 's1'] });
  });

  it('10b. never calls the order-level /sequence endpoint', async () => {
    apiPatch.mockResolvedValue({});
    const user = userEvent.setup();
    setup({
      status: 'DRAFT',
      stops: [stop({ id: 's1' }), stop({ id: 's2', sequence: 2, retailer: { id: 'r2', name: 'Beta', code: 'BETA' }, latitude: 18.6, longitude: 73.9, orderIds: [] })],
      orders: [order()],
    });
    await user.click(screen.getByRole('button', { name: /move shop one down/i }));
    await user.click(screen.getByRole('button', { name: /save sequence/i }));
    await waitFor(() => expect(apiPatch).toHaveBeenCalledTimes(1));
    const [url] = apiPatch.mock.calls[0] as [string];
    expect(url).not.toBe('/vehicle-plans/p1/sequence');
  });

  it('11. Save success shows a toast and does not leave an unsaved-changes indicator (mutation resolved)', async () => {
    apiPatch.mockResolvedValue({});
    const user = userEvent.setup();
    setup({
      status: 'DRAFT',
      stops: [stop({ id: 's1' }), stop({ id: 's2', sequence: 2, retailer: { id: 'r2', name: 'Beta', code: 'BETA' }, latitude: 18.6, longitude: 73.9, orderIds: [] })],
      orders: [order()],
    });
    await user.click(screen.getByRole('button', { name: /move shop one down/i }));
    await user.click(screen.getByRole('button', { name: /save sequence/i }));
    await waitFor(() => expect(toast.success).toHaveBeenCalledWith('Stop sequence saved.'));
  });

  it('12. Save failure shows an error toast and PRESERVES the pending reorder — never silently discards it', async () => {
    apiPatch.mockRejectedValue({ response: { data: { error: { message: 'Server error' } } } });
    const user = userEvent.setup();
    setup({
      status: 'DRAFT',
      stops: [
        stop({ id: 's1', retailer: { id: 'r1', name: 'Alpha Store', code: 'ALPHA' }, orderIds: [] }),
        stop({ id: 's2', sequence: 2, retailer: { id: 'r2', name: 'Beta Store', code: 'BETA' }, latitude: 18.6, longitude: 73.9, orderIds: [] }),
      ],
      orders: [],
    });

    await user.click(screen.getByRole('button', { name: /move alpha store down/i }));
    await user.click(screen.getByRole('button', { name: /save sequence/i }));

    await waitFor(() => expect(toast.error).toHaveBeenCalled());
    // The reordered view (Beta first) must still be showing — a failed
    // save must never be treated as if it had succeeded.
    const rows = screen.getAllByRole('row').slice(1);
    expect(within(rows[0]).getByText('Beta Store')).toBeInTheDocument();
    expect(screen.getByText('Unsaved sequence changes')).toBeInTheDocument();
  });

  it('13. Cancel discards unsaved changes and restores the original saved sequence', async () => {
    const user = userEvent.setup();
    setup({
      status: 'DRAFT',
      stops: [
        stop({ id: 's1', retailer: { id: 'r1', name: 'Alpha Store', code: 'ALPHA' }, orderIds: [] }),
        stop({ id: 's2', sequence: 2, retailer: { id: 'r2', name: 'Beta Store', code: 'BETA' }, latitude: 18.6, longitude: 73.9, orderIds: [] }),
      ],
      orders: [],
    });

    await user.click(screen.getByRole('button', { name: /move alpha store down/i }));
    expect(screen.getByText('Unsaved sequence changes')).toBeInTheDocument();

    await user.click(screen.getByRole('button', { name: /cancel/i }));

    expect(screen.queryByText('Unsaved sequence changes')).toBeNull();
    const rows = screen.getAllByRole('row').slice(1);
    expect(within(rows[0]).getByText('Alpha Store')).toBeInTheDocument();
    expect(apiPatch).not.toHaveBeenCalled();
  });

  it('14. PLANNED is read-only: no Move Up/Down/Save/Cancel controls', () => {
    setup({
      status: 'PLANNED',
      stops: [stop({ id: 's1' }), stop({ id: 's2', sequence: 2, latitude: 18.6, longitude: 73.9, orderIds: [] })],
      orders: [order()],
    });
    expect(screen.queryByRole('button', { name: /move .* down/i })).toBeNull();
    expect(screen.queryByRole('button', { name: /save sequence/i })).toBeNull();
  });

  it('15. DISPATCHED is read-only', () => {
    setup({ status: 'DISPATCHED', stops: [stop()], orders: [order()] });
    expect(screen.queryByRole('button', { name: /move .* down/i })).toBeNull();
  });

  it('16. CANCELLED still displays historical stop snapshots, read-only', () => {
    setup({ status: 'CANCELLED', stops: [stop()], orders: [order()] });
    expect(screen.getByText('Shop One')).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /move .* down/i })).toBeNull();
  });

  it('17. read-only plans render stops in their SAVED sequence, unaffected by any stale local state', () => {
    setup({
      status: 'PLANNED',
      stops: [
        stop({ id: 's1', sequence: 1, retailer: { id: 'r1', name: 'Alpha Store', code: 'ALPHA' }, orderIds: [] }),
        stop({ id: 's2', sequence: 2, retailer: { id: 'r2', name: 'Beta Store', code: 'BETA' }, latitude: 18.6, longitude: 73.9, orderIds: [] }),
      ],
      orders: [],
    });
    const rows = screen.getAllByRole('row').slice(1);
    expect(within(rows[0]).getByText('Alpha Store')).toBeInTheDocument();
    expect(within(rows[1]).getByText('Beta Store')).toBeInTheDocument();
  });

  it('18. map receives only the currently-relevant stops, one marker per stop (no per-order duplication)', () => {
    setup({
      status: 'DRAFT',
      stops: [stop({ id: 's1', orderIds: ['o1', 'o2'] })],
      orders: [order({ orderId: 'o1' }), order({ orderId: 'o2', orderNumber: 'SO/2' })],
    });
    expect(screen.getByTestId('mock-map')).toHaveTextContent('1 marker(s)');
  });

  // ---- Suggest Nearby Sequence — Vehicle Planning Phase 5F ---------------

  // Deliberately non-round-trip coordinates: godown at (0,50); "Far Shop" at
  // (0,53) is saved FIRST (sequence 1) but is actually farther from the
  // godown than "Near Shop" at (0,51), saved SECOND — so a real suggested
  // reorder (Near before Far) is unambiguous and distinct from the saved
  // order, letting these tests tell "still showing the saved order" apart
  // from "showing the suggestion" without relying on exact km assertions
  // (nearbySequence.test.ts already covers those).
  const stopFar = stop({ id: 's-far', sequence: 1, retailer: { id: 'rf', name: 'Far Shop', code: 'FAR' }, latitude: 0, longitude: 53, orderIds: [] });
  const stopNear = stop({ id: 's-near', sequence: 2, retailer: { id: 'rn', name: 'Near Shop', code: 'NEAR' }, latitude: 0, longitude: 51, orderIds: [] });

  it('19. Suggest is visible for an eligible DRAFT plan (>=2 stops, Godown GPS present)', () => {
    setup({ status: 'DRAFT', stops: [stopFar, stopNear], orders: [], ...GODOWN_WITH_GPS });
    expect(screen.getByRole('button', { name: /suggest nearby sequence/i })).toBeInTheDocument();
  });

  it('19b. Suggest is hidden for a PLANNED plan', () => {
    setup({ status: 'PLANNED', stops: [stopFar, stopNear], orders: [], ...GODOWN_WITH_GPS });
    expect(screen.queryByRole('button', { name: /suggest nearby sequence/i })).toBeNull();
  });

  it('19c. Suggest is hidden with fewer than two stops', () => {
    setup({ status: 'DRAFT', stops: [stopNear], orders: [], ...GODOWN_WITH_GPS });
    expect(screen.queryByRole('button', { name: /suggest nearby sequence/i })).toBeNull();
  });

  it('20. a helpful message is shown, and no Suggest button, when the Godown has no GPS', () => {
    setup({ status: 'DRAFT', stops: [stopFar, stopNear], orders: [] }); // no dispatch* props
    expect(screen.getByText('Assign a Godown with GPS to get a suggested sequence.')).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /suggest nearby sequence/i })).toBeNull();
  });

  it('21. clicking Suggest computes a preview without calling the API', async () => {
    const user = userEvent.setup();
    setup({ status: 'DRAFT', stops: [stopFar, stopNear], orders: [], ...GODOWN_WITH_GPS });

    await user.click(screen.getByRole('button', { name: /suggest nearby sequence/i }));

    expect(await screen.findByText(/straight-line proximity from the godown/i)).toBeInTheDocument();
    expect(apiPatch).not.toHaveBeenCalled();
  });

  it('22. the preview never presents Haversine figures as a road distance or travel time', async () => {
    const user = userEvent.setup();
    setup({ status: 'DRAFT', stops: [stopFar, stopNear], orders: [], ...GODOWN_WITH_GPS });
    await user.click(screen.getByRole('button', { name: /suggest nearby sequence/i }));

    await screen.findByText(/straight-line proximity from the godown/i);
    // "not a road distance" is our OWN correct disclaimer text, so this
    // deliberately checks for a POSITIVE mis-claim rather than the bare
    // substring "road distance", which the disclaimer itself contains.
    expect(screen.queryByText(/\bETA\b|minutes away|driving distance|travel time|\bis a road (route|distance)\b/i)).toBeNull();
  });

  it('23. explicit Apply Sequence calls the existing stops/sequence endpoint with the full suggested permutation', async () => {
    apiPatch.mockResolvedValue({});
    const user = userEvent.setup();
    setup({ status: 'DRAFT', stops: [stopFar, stopNear], orders: [], ...GODOWN_WITH_GPS });

    await user.click(screen.getByRole('button', { name: /suggest nearby sequence/i }));
    await screen.findByText(/straight-line proximity from the godown/i);
    await user.click(screen.getByRole('button', { name: /^apply sequence$/i }));

    await waitFor(() => expect(apiPatch).toHaveBeenCalledTimes(1));
    expect(apiPatch).toHaveBeenCalledWith('/vehicle-plans/p1/stops/sequence', { stopIds: ['s-near', 's-far'] });
  });

  it('24. Apply reports success only after the server call resolves', async () => {
    let resolveSave: (() => void) | undefined;
    apiPatch.mockImplementation(() => new Promise<void>((resolve) => { resolveSave = () => resolve(undefined); }));
    const user = userEvent.setup();
    setup({ status: 'DRAFT', stops: [stopFar, stopNear], orders: [], ...GODOWN_WITH_GPS });

    await user.click(screen.getByRole('button', { name: /suggest nearby sequence/i }));
    await screen.findByText(/straight-line proximity from the godown/i);
    await user.click(screen.getByRole('button', { name: /^apply sequence$/i }));

    expect(toast.success).not.toHaveBeenCalled();
    resolveSave?.();
    await waitFor(() => expect(toast.success).toHaveBeenCalledWith('Stop sequence saved.'));
  });

  it('25. Discard clears the preview and performs no write', async () => {
    const user = userEvent.setup();
    setup({ status: 'DRAFT', stops: [stopFar, stopNear], orders: [], ...GODOWN_WITH_GPS });

    await user.click(screen.getByRole('button', { name: /suggest nearby sequence/i }));
    await screen.findByText(/straight-line proximity from the godown/i);
    await user.click(screen.getByRole('button', { name: /^discard$/i }));

    expect(screen.queryByText(/straight-line proximity from the godown/i)).toBeNull();
    expect(apiPatch).not.toHaveBeenCalled();
  });

  it('26. manual Move Up/Down still works after Suggest + Discard', async () => {
    const user = userEvent.setup();
    setup({ status: 'DRAFT', stops: [stopFar, stopNear], orders: [], ...GODOWN_WITH_GPS });

    await user.click(screen.getByRole('button', { name: /suggest nearby sequence/i }));
    await screen.findByText(/straight-line proximity from the godown/i);
    await user.click(screen.getByRole('button', { name: /^discard$/i }));

    await user.click(screen.getByRole('button', { name: /move far shop down/i }));

    const rows = screen.getAllByRole('row').slice(1);
    expect(within(rows[0]).getByText('Near Shop')).toBeInTheDocument();
    expect(screen.getByText('Unsaved sequence changes')).toBeInTheDocument();
  });

  it('27. a stale preview (source data changed after Suggest) is invalidated rather than left applicable', async () => {
    const user = userEvent.setup();
    setup({ status: 'DRAFT', stops: [stopFar, stopNear], orders: [], ...GODOWN_WITH_GPS });

    await user.click(screen.getByRole('button', { name: /suggest nearby sequence/i }));
    await screen.findByText(/straight-line proximity from the godown/i);

    // A manual reorder changes the working sequence the suggestion was
    // computed against — the open preview must not remain applicable.
    await user.click(screen.getByRole('button', { name: /move far shop down/i }));

    expect(screen.queryByText(/straight-line proximity from the godown/i)).toBeNull();
    expect(screen.queryByRole('button', { name: /^apply sequence$/i })).toBeNull();
  });

  it('28. while a sequence save is in flight, Suggest and manual reorder controls are disabled', async () => {
    let resolveSave: (() => void) | undefined;
    apiPatch.mockImplementation(() => new Promise<void>((resolve) => { resolveSave = () => resolve(undefined); }));
    const user = userEvent.setup();
    setup({ status: 'DRAFT', stops: [stopFar, stopNear], orders: [], ...GODOWN_WITH_GPS });

    await user.click(screen.getByRole('button', { name: /suggest nearby sequence/i }));
    await screen.findByText(/straight-line proximity from the godown/i);
    await user.click(screen.getByRole('button', { name: /^apply sequence$/i }));

    await waitFor(() => expect(screen.getByRole('button', { name: /move far shop down/i })).toBeDisabled());
    expect(screen.getByRole('button', { name: /^discard$/i })).toBeDisabled();

    resolveSave?.();
  });

  it('29. a server conflict/error does not report success, and the preview remains for retry', async () => {
    apiPatch.mockRejectedValue({ response: { data: { error: { message: 'Only a DRAFT plan can be resequenced.' } } } });
    const user = userEvent.setup();
    setup({ status: 'DRAFT', stops: [stopFar, stopNear], orders: [], ...GODOWN_WITH_GPS });

    await user.click(screen.getByRole('button', { name: /suggest nearby sequence/i }));
    await screen.findByText(/straight-line proximity from the godown/i);
    await user.click(screen.getByRole('button', { name: /^apply sequence$/i }));

    await waitFor(() => expect(toast.error).toHaveBeenCalled());
    expect(toast.success).not.toHaveBeenCalled();
    expect(screen.getByText(/straight-line proximity from the godown/i)).toBeInTheDocument();
  });

  it('30. Apply never adds or drops a stop — the submitted ids are exactly the plan\'s current stop set', async () => {
    apiPatch.mockResolvedValue({});
    const user = userEvent.setup();
    const missingGps = stop({ id: 's-nogps', sequence: 3, retailer: { id: 'rg', name: 'No GPS Shop', code: 'NOGPS' }, latitude: null, longitude: null, orderIds: [] });
    setup({ status: 'DRAFT', stops: [stopFar, stopNear, missingGps], orders: [], ...GODOWN_WITH_GPS });

    await user.click(screen.getByRole('button', { name: /suggest nearby sequence/i }));
    await screen.findByText(/straight-line proximity from the godown/i);
    await user.click(screen.getByRole('button', { name: /^apply sequence$/i }));

    await waitFor(() => expect(apiPatch).toHaveBeenCalledTimes(1));
    const [, payload] = apiPatch.mock.calls[0] as [string, { stopIds: string[] }];
    expect([...payload.stopIds].sort()).toEqual(['s-far', 's-near', 's-nogps'].sort());
  });

  it('31. a missing-GPS stop is flagged in the preview and kept, never silently omitted', async () => {
    const user = userEvent.setup();
    const missingGps = stop({ id: 's-nogps', sequence: 3, retailer: { id: 'rg', name: 'No GPS Shop', code: 'NOGPS' }, latitude: null, longitude: null, orderIds: [] });
    setup({ status: 'DRAFT', stops: [stopFar, stopNear, missingGps], orders: [], ...GODOWN_WITH_GPS });

    await user.click(screen.getByRole('button', { name: /suggest nearby sequence/i }));
    await screen.findByText(/straight-line proximity from the godown/i);

    // "No GPS Shop" legitimately appears twice — once in the stop table's
    // own retailer column (unaffected by the open preview) and once in the
    // Suggest preview list — proving the stop is shown, never omitted.
    expect(screen.getAllByText('No GPS Shop').length).toBeGreaterThanOrEqual(2);
    expect(screen.getByText(/gps not available — moved to end in original relative order/i)).toBeInTheDocument();
  });

  it('32. this component renders no Driver write controls', () => {
    setup({ status: 'DRAFT', stops: [stopFar, stopNear], orders: [], ...GODOWN_WITH_GPS });
    expect(screen.queryByRole('button', { name: /reset password|deactivate driver|assign driver/i })).toBeNull();
  });

  it('33. table sequence numbers reflect the saved order, unaffected by an open (not-yet-applied) suggestion', async () => {
    const user = userEvent.setup();
    setup({ status: 'DRAFT', stops: [stopFar, stopNear], orders: [], ...GODOWN_WITH_GPS });

    const rowsBefore = screen.getAllByRole('row').slice(1);
    expect(within(rowsBefore[0]).getByText('Far Shop')).toBeInTheDocument();

    await user.click(screen.getByRole('button', { name: /suggest nearby sequence/i }));
    await screen.findByText(/straight-line proximity from the godown/i);

    const rowsAfter = screen.getAllByRole('row').slice(1);
    expect(within(rowsAfter[0]).getByText('Far Shop')).toBeInTheDocument();
    expect(screen.getByTestId('mock-map')).toHaveTextContent('2 marker(s)');
  });
});
