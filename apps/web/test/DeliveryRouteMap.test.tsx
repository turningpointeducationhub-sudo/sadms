import { render, screen } from '@testing-library/react';
import * as React from 'react';
import { beforeEach, describe, expect, it, vi } from 'vitest';

/**
 * DeliveryRouteMap — Vehicle Planning Phase 5C.
 *
 * Leaflet is mocked rather than exercised against real jsdom layout: jsdom
 * has no real box model (getBoundingClientRect is all zeros), so asserting
 * on actual pixel positions/tile requests would be both slow and
 * meaningless. Instead this asserts on the CALLS this component makes to
 * Leaflet's imperative API — marker count/position/numbering, bounds
 * fitting, tile attribution, cleanup — which is what this component is
 * actually responsible for getting right.
 */

const mapInstance = {
  setView: vi.fn(),
  fitBounds: vi.fn(),
  invalidateSize: vi.fn(),
  remove: vi.fn(),
};

const tileLayerInstance = { addTo: vi.fn() };

const markerInstances: { latlng: unknown; opts: unknown; icon: unknown; popupContent: unknown; addTo: ReturnType<typeof vi.fn>; bindPopup: ReturnType<typeof vi.fn>; remove: ReturnType<typeof vi.fn> }[] = [];

const boundsInstance = { extend: vi.fn(), getCenter: vi.fn(() => ({ lat: 0, lng: 0 })) };

const mapFn = vi.fn(() => mapInstance);
const tileLayerFn = vi.fn(() => tileLayerInstance);
const divIconFn = vi.fn((opts: { html: string }) => opts);
const markerFn = vi.fn((latlng: unknown, opts: { icon: unknown }) => {
  const instance = {
    latlng,
    opts,
    icon: opts.icon,
    popupContent: null as unknown,
    addTo: vi.fn(),
    bindPopup: vi.fn(function (this: typeof instance, content: unknown) {
      this.popupContent = content;
      return this;
    }),
    remove: vi.fn(),
  };
  markerInstances.push(instance);
  return instance;
});
const latLngBoundsFn = vi.fn(() => boundsInstance);

vi.mock('leaflet', () => ({
  default: {
    map: (...args: unknown[]) => mapFn(...args),
    tileLayer: (...args: unknown[]) => tileLayerFn(...args),
    marker: (...args: [unknown, { icon: unknown }]) => markerFn(...args),
    divIcon: (...args: [{ html: string }]) => divIconFn(...args),
    latLngBounds: (...args: unknown[]) => latLngBoundsFn(...args),
  },
}));

vi.mock('leaflet/dist/leaflet.css', () => ({}));

const { DeliveryRouteMap } = await import('@/components/vehiclePlans/DeliveryRouteMap');

function stop(overrides: Partial<{
  id: string; sequence: number; retailerName: string; retailerCode: string; deliveryAddress: string | null;
  latitude: number | null; longitude: number | null; orderCount: number; orderValue: number;
}> = {}) {
  return {
    id: 's1', sequence: 1, retailerName: 'Shop One', retailerCode: 'SHOP1', deliveryAddress: '123 Main St',
    latitude: 18.52, longitude: 73.85, orderCount: 2, orderValue: 5000,
    ...overrides,
  };
}

describe('DeliveryRouteMap', () => {
  beforeEach(() => {
    mapFn.mockClear();
    tileLayerFn.mockClear();
    markerFn.mockClear();
    divIconFn.mockClear();
    latLngBoundsFn.mockClear();
    mapInstance.setView.mockClear();
    mapInstance.fitBounds.mockClear();
    mapInstance.invalidateSize.mockClear();
    mapInstance.remove.mockClear();
    tileLayerInstance.addTo.mockClear();
    boundsInstance.extend.mockClear();
    markerInstances.length = 0;
  });

  it('1. empty state when there are no stops at all', () => {
    render(<DeliveryRouteMap stops={[]} />);
    expect(screen.getByText('No delivery stops yet.')).toBeInTheDocument();
    expect(mapFn).not.toHaveBeenCalled();
  });

  it('2. empty state when stops exist but none have GPS', () => {
    render(<DeliveryRouteMap stops={[stop({ latitude: null, longitude: null })]} />);
    expect(screen.getByText(/none of this plan's stops have gps/i)).toBeInTheDocument();
    expect(mapFn).not.toHaveBeenCalled();
  });

  it('3. renders one marker per stop with valid GPS', () => {
    render(<DeliveryRouteMap stops={[stop({ id: 's1' }), stop({ id: 's2', sequence: 2, latitude: 18.6, longitude: 73.9 })]} />);
    expect(markerFn).toHaveBeenCalledTimes(2);
  });

  it('4. missing-GPS stops are excluded from the map even when mixed with valid ones', () => {
    render(
      <DeliveryRouteMap
        stops={[stop({ id: 's1' }), stop({ id: 's2', sequence: 2, latitude: null, longitude: null })]}
      />,
    );
    expect(markerFn).toHaveBeenCalledTimes(1);
  });

  it('5. invalid coordinates (out of range) are excluded, never handed to Leaflet', () => {
    render(<DeliveryRouteMap stops={[stop({ id: 's1', latitude: 999, longitude: 73.85 })]} />);
    // isValidCoordinatePair() re-checks range client-side (defense in
    // depth) — an out-of-range value renders the missing-GPS empty state,
    // exactly as if latitude/longitude were null.
    expect(screen.getByText(/none of this plan's stops have gps/i)).toBeInTheDocument();
    expect(mapFn).not.toHaveBeenCalled();
    expect(markerFn).not.toHaveBeenCalled();
  });

  it('5b. a (0,0) placeholder stop is treated as missing GPS, not a real marker at the equator/prime meridian', () => {
    render(<DeliveryRouteMap stops={[stop({ id: 's1', latitude: 0, longitude: 0 })]} />);
    expect(markerFn).not.toHaveBeenCalled();
  });

  it('6. marker numbering matches each stop\'s sequence, in the numbered DivIcon html', () => {
    render(
      <DeliveryRouteMap
        stops={[stop({ id: 's1', sequence: 3 }), stop({ id: 's2', sequence: 7, latitude: 18.6, longitude: 73.9 })]}
      />,
    );
    const htmls = divIconFn.mock.calls.map((call) => (call[0] as { html: string }).html);
    expect(htmls.some((h) => h.includes('>3<'))).toBe(true);
    expect(htmls.some((h) => h.includes('>7<'))).toBe(true);
  });

  it('7. map fits bounds when multiple valid stops exist', () => {
    render(
      <DeliveryRouteMap stops={[stop({ id: 's1' }), stop({ id: 's2', sequence: 2, latitude: 18.6, longitude: 73.9 })]} />,
    );
    expect(mapInstance.fitBounds).toHaveBeenCalled();
    expect(mapInstance.setView).not.toHaveBeenCalled();
  });

  it('8. map centers via setView (not fitBounds) for exactly one valid stop', () => {
    render(<DeliveryRouteMap stops={[stop({ id: 's1' })]} />);
    expect(mapInstance.setView).toHaveBeenCalled();
    expect(mapInstance.fitBounds).not.toHaveBeenCalled();
  });

  it('9. OSM attribution is present in the tile layer config', () => {
    render(<DeliveryRouteMap stops={[stop()]} />);
    const [, options] = tileLayerFn.mock.calls[0] as [string, { attribution: string }];
    expect(options.attribution).toContain('OpenStreetMap');
  });

  it('10. tile layer uses the free OSM tile URL, no API key in the template', () => {
    render(<DeliveryRouteMap stops={[stop()]} />);
    const [url] = tileLayerFn.mock.calls[0] as [string];
    expect(url).toBe('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png');
    expect(url).not.toContain('key=');
  });

  it('11. popup content includes a safe (non-innerHTML) Navigate link when GPS is valid', () => {
    render(<DeliveryRouteMap stops={[stop()]} />);
    const popupContent = markerInstances[0].popupContent as HTMLElement;
    const link = popupContent.querySelector('a');
    expect(link).not.toBeNull();
    expect(link?.getAttribute('target')).toBe('_blank');
    expect(link?.getAttribute('rel')).toBe('noopener noreferrer');
    expect(link?.getAttribute('href')).toContain('https://www.google.com/maps/dir/?api=1&destination=');
  });

  it('12. popup content uses textContent for retailer name/address, never raw HTML interpolation', () => {
    render(<DeliveryRouteMap stops={[stop({ retailerName: '<script>alert(1)</script>' })]} />);
    const popupContent = markerInstances[0].popupContent as HTMLElement;
    // If this were ever built via innerHTML with a raw string, this would
    // parse as a real <script> element instead of literal text.
    expect(popupContent.querySelector('script')).toBeNull();
    expect(popupContent.textContent).toContain('<script>alert(1)</script>');
  });

  it('13. map is torn down on unmount', () => {
    const { unmount } = render(<DeliveryRouteMap stops={[stop()]} />);
    unmount();
    expect(mapInstance.remove).toHaveBeenCalled();
  });

  it('14. rendering container carries responsive height classes by default', () => {
    render(<DeliveryRouteMap stops={[stop()]} />);
    const el = screen.getByTestId('delivery-route-map');
    expect(el.className).toContain('h-64');
    expect(el.className).toContain('sm:h-96');
  });

  // ---- Godown / Dispatch Location marker — Vehicle Planning Phase 5E ----

  function godown(overrides: Partial<{ name: string; address: string | null; latitude: number | null; longitude: number | null }> = {}) {
    return { name: 'Main Warehouse', address: '1 Depot Road', latitude: 18.5, longitude: 73.8, ...overrides };
  }

  it('15. a valid godown renders one additional marker, never counted as a stop', () => {
    render(<DeliveryRouteMap stops={[stop({ id: 's1' })]} godown={godown()} />);
    // 1 stop marker + 1 godown marker.
    expect(markerFn).toHaveBeenCalledTimes(2);
  });

  it('16. the godown marker uses a distinct "S" square icon, not a numbered circle', () => {
    render(<DeliveryRouteMap stops={[stop({ id: 's1' })]} godown={godown()} />);
    const htmls = divIconFn.mock.calls.map((call) => (call[0] as { html: string }).html);
    expect(htmls.some((h) => h.includes('>S<') && h.includes('rounded-md'))).toBe(true);
  });

  it('17. a godown with missing GPS is silently omitted, no marker, no crash', () => {
    render(<DeliveryRouteMap stops={[stop({ id: 's1' })]} godown={godown({ latitude: null, longitude: null })} />);
    expect(markerFn).toHaveBeenCalledTimes(1); // stop only
  });

  it('18. an out-of-range godown coordinate is excluded (defense in depth)', () => {
    render(<DeliveryRouteMap stops={[stop({ id: 's1' })]} godown={godown({ latitude: 999, longitude: 73.8 })} />);
    expect(markerFn).toHaveBeenCalledTimes(1);
  });

  it('19. a (0,0) godown placeholder is treated as missing GPS', () => {
    render(<DeliveryRouteMap stops={[stop({ id: 's1' })]} godown={godown({ latitude: 0, longitude: 0 })} />);
    expect(markerFn).toHaveBeenCalledTimes(1);
  });

  it('20. bounds are extended to include the godown alongside every stop', () => {
    render(<DeliveryRouteMap stops={[stop({ id: 's1' }), stop({ id: 's2', sequence: 2, latitude: 18.6, longitude: 73.9 })]} godown={godown()} />);
    // 2 stops + 1 godown = 3 bounds.extend() calls.
    expect(boundsInstance.extend).toHaveBeenCalledTimes(3);
    expect(mapInstance.fitBounds).toHaveBeenCalled();
  });

  it('21. a map renders for a godown alone, with zero delivery stops', () => {
    render(<DeliveryRouteMap stops={[]} godown={godown()} />);
    expect(mapFn).toHaveBeenCalled();
    expect(markerFn).toHaveBeenCalledTimes(1);
    expect(screen.queryByText('No delivery stops yet.')).not.toBeInTheDocument();
  });

  it('22. no godown prop at all renders exactly as before (backward compatible)', () => {
    render(<DeliveryRouteMap stops={[stop()]} />);
    expect(markerFn).toHaveBeenCalledTimes(1);
  });

  it('23. the godown popup includes a safe Navigate link built from textContent, never innerHTML', () => {
    render(<DeliveryRouteMap stops={[]} godown={godown({ name: '<script>alert(1)</script>' })} />);
    const popupContent = markerInstances[0].popupContent as HTMLElement;
    expect(popupContent.querySelector('script')).toBeNull();
    expect(popupContent.textContent).toContain('<script>alert(1)</script>');
    const link = popupContent.querySelector('a');
    expect(link?.getAttribute('href')).toContain('https://www.google.com/maps/dir/?api=1&destination=');
  });

  // ---- Stacking-context isolation regression (map bleeding through dialogs) ----
  //
  // Leaflet's own stylesheet gives its panes/controls z-index up to 1000
  // (tile pane 200, marker pane 600, popup pane 700, .leaflet-top/-bottom
  // controls 1000), and Leaflet only sets `position: relative` on its
  // container — never a z-index — which does NOT by itself create a new
  // stacking context. Left unguarded, those values compete directly with
  // the rest of the app, including a Radix Dialog's z-50 overlay/content,
  // and the map renders on top of an open dialog even though it lives in a
  // completely different part of the DOM. `isolation: isolate` on the
  // map's own rendering container is what prevents that — jsdom cannot
  // verify the resulting paint order, but it can and must verify the class
  // that produces it is actually present, on every rendered path.

  it('24. the map container is isolated from outside stacking contexts by default', () => {
    render(<DeliveryRouteMap stops={[stop()]} />);
    expect(screen.getByTestId('delivery-route-map').className).toContain('isolate');
  });

  it('25. a caller-supplied className (both real call sites pass one) never drops the isolation class', () => {
    render(<DeliveryRouteMap stops={[stop()]} className="h-64 w-full rounded-md border sm:h-80" />);
    const el = screen.getByTestId('delivery-route-map');
    expect(el.className).toContain('isolate');
    // And the caller's own sizing is still honoured, not silently replaced.
    expect(el.className).toContain('h-64');
    expect(el.className).toContain('sm:h-80');
  });
});
