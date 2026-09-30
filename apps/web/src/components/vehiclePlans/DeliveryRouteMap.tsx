import { formatCurrency } from '@sfa/shared';
import L from 'leaflet';
import 'leaflet/dist/leaflet.css';
import * as React from 'react';
import { buildGoogleMapsNavUrl, isValidCoordinatePair } from '@/lib/googleMapsNav';
import { cn } from '@/lib/utils';

/**
 * Reusable delivery-route map — Vehicle Planning Phase 5C (Admin) and
 * Phase 5D (Driver, future). Deliberately built on raw Leaflet, not
 * react-leaflet — this session installed only `leaflet`/`@types/leaflet`,
 * matching the explicit Phase 5C scope.
 *
 * Numbered markers are plain Leaflet DivIcons (a styled <span>, Tailwind
 * classes only), never L.icon()'s default pin images — that sidesteps the
 * well-known Leaflet-under-Vite problem entirely (the default marker PNGs
 * resolve to broken paths after bundling unless manually re-pointed) rather
 * than working around it.
 *
 * Free-tier usage only: public OpenStreetMap tiles, visible attribution,
 * no bulk/automated tile fetching, no offline caching — this component
 * only ever requests the tiles the visible viewport needs, exactly like
 * any normal interactive map page. See OSM's tile usage policy:
 * https://operations.osmfoundation.org/policies/tiles/ — it is a
 * best-effort shared service, not a guaranteed SLA; a production
 * deployment with meaningful traffic should plan to move to a paid tile
 * provider (MapTiler, Stadia Maps, etc.) using the same tileLayer URL
 * swap, which is out of scope for this phase.
 */

export interface DeliveryRouteMapStop {
  id: string;
  sequence: number;
  retailerName: string;
  retailerCode: string;
  deliveryAddress: string | null;
  latitude: number | null;
  longitude: number | null;
  orderCount: number;
  orderValue: number;
}

/** A plan's starting/dispatch godown (Vehicle Planning Phase 5E) — never a delivery stop, never counted in stop sequencing. */
export interface DeliveryRouteMapGodown {
  name: string;
  address: string | null;
  latitude: number | null;
  longitude: number | null;
}

interface DeliveryRouteMapProps {
  stops: DeliveryRouteMapStop[];
  godown?: DeliveryRouteMapGodown | null;
  className?: string;
}

const DEFAULT_CENTER: L.LatLngTuple = [20.5937, 78.9629]; // India, geographic centroid — fallback only
const DEFAULT_ZOOM = 5;

function buildPopupContent(stop: DeliveryRouteMapStop): HTMLElement {
  // Built via createElement/textContent throughout, never innerHTML with
  // interpolated strings — retailer name/address/code are user-entered
  // data and must never be parsed as markup.
  const wrap = document.createElement('div');
  wrap.className = 'min-w-40 space-y-1 text-sm';

  const title = document.createElement('div');
  title.className = 'font-medium text-foreground';
  title.textContent = `${stop.sequence}. ${stop.retailerName}`;
  wrap.appendChild(title);

  const code = document.createElement('div');
  code.className = 'font-mono text-xs text-muted-foreground';
  code.textContent = stop.retailerCode;
  wrap.appendChild(code);

  if (stop.deliveryAddress) {
    const addr = document.createElement('div');
    addr.className = 'text-xs text-muted-foreground';
    addr.textContent = stop.deliveryAddress;
    wrap.appendChild(addr);
  }

  const meta = document.createElement('div');
  meta.className = 'text-xs';
  meta.textContent = `${stop.orderCount} order${stop.orderCount === 1 ? '' : 's'} · ${formatCurrency(stop.orderValue)}`;
  wrap.appendChild(meta);

  const url = buildGoogleMapsNavUrl(stop.latitude, stop.longitude);
  if (url !== null) {
    const link = document.createElement('a');
    link.href = url;
    link.target = '_blank';
    link.rel = 'noopener noreferrer';
    link.className = 'mt-1 inline-block text-xs font-semibold text-primary underline underline-offset-2';
    link.textContent = 'Navigate →';
    wrap.appendChild(link);
  }

  return wrap;
}

function buildGodownPopupContent(godown: DeliveryRouteMapGodown & { latitude: number; longitude: number }): HTMLElement {
  const wrap = document.createElement('div');
  wrap.className = 'min-w-40 space-y-1 text-sm';

  const title = document.createElement('div');
  title.className = 'font-medium text-foreground';
  title.textContent = `Start: ${godown.name}`;
  wrap.appendChild(title);

  if (godown.address) {
    const addr = document.createElement('div');
    addr.className = 'text-xs text-muted-foreground';
    addr.textContent = godown.address;
    wrap.appendChild(addr);
  }

  const url = buildGoogleMapsNavUrl(godown.latitude, godown.longitude);
  if (url !== null) {
    const link = document.createElement('a');
    link.href = url;
    link.target = '_blank';
    link.rel = 'noopener noreferrer';
    link.className = 'mt-1 inline-block text-xs font-semibold text-primary underline underline-offset-2';
    link.textContent = 'Navigate →';
    wrap.appendChild(link);
  }

  return wrap;
}

export function DeliveryRouteMap({ stops, godown, className }: DeliveryRouteMapProps) {
  const containerRef = React.useRef<HTMLDivElement | null>(null);
  const mapRef = React.useRef<L.Map | null>(null);
  const markersRef = React.useRef<L.Marker[]>([]);
  const godownMarkerRef = React.useRef<L.Marker | null>(null);

  // Stop snapshot coordinates are authoritative (Phase 5B design) — this
  // component only ever reads stop.latitude/stop.longitude, never a
  // retailer's live/current location. Re-validated with the same range/
  // placeholder rule the backend applies (isValidCoordinatePair) rather
  // than a bare non-null check — defense in depth against a future stop
  // source that doesn't go through VehiclePlanService::validCoordinates().
  const validStops = React.useMemo(
    () => stops.filter((s): s is DeliveryRouteMapStop & { latitude: number; longitude: number } =>
      isValidCoordinatePair(s.latitude, s.longitude)),
    [stops],
  );

  // Same GPS-availability rule as stops (defense in depth against an
  // out-of-range value slipping past the backend's own godown validation)
  // — a godown is a starting point, never a delivery stop, so it is kept
  // entirely out of stop sequencing/counting even when it renders.
  const validGodown = React.useMemo(() => {
    if (!godown || !isValidCoordinatePair(godown.latitude, godown.longitude)) return null;
    return godown as DeliveryRouteMapGodown & { latitude: number; longitude: number };
  }, [godown]);

  const hasAnyStops = stops.length > 0;
  const hasValidStops = validStops.length > 0;
  const hasValidGodown = validGodown !== null;
  const shouldMountMap = hasValidStops || hasValidGodown;

  React.useEffect(() => {
    if (!shouldMountMap || !containerRef.current || mapRef.current) return;

    const map = L.map(containerRef.current, {
      center: DEFAULT_CENTER,
      zoom: DEFAULT_ZOOM,
      scrollWheelZoom: false,
    });

    L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
      attribution:
        '&copy; <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener noreferrer">OpenStreetMap</a> contributors',
      maxZoom: 19,
    }).addTo(map);

    mapRef.current = map;

    // The container can still be at its pre-layout size (e.g. a freshly
    // mounted tab) on the very first paint — one deferred invalidateSize()
    // covers that without needing a ResizeObserver just for mount timing.
    const initialSizeFix = window.setTimeout(() => map.invalidateSize(), 0);

    return () => {
      window.clearTimeout(initialSizeFix);
      map.remove();
      mapRef.current = null;
      markersRef.current = [];
      godownMarkerRef.current = null;
    };
    // Intentionally mount/unmount only on shouldMountMap flipping — see the
    // marker-sync effect below for what runs on every stops[]/godown change.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [shouldMountMap]);

  React.useEffect(() => {
    const map = mapRef.current;
    if (!map) return;

    markersRef.current.forEach((marker) => marker.remove());
    markersRef.current = [];
    godownMarkerRef.current?.remove();
    godownMarkerRef.current = null;

    if (validStops.length === 0 && !validGodown) return;

    const bounds = L.latLngBounds([]);

    if (validGodown) {
      // A distinct square marker (not a numbered circle) — the godown is
      // the plan's starting point, never a delivery stop, and must never
      // be mistaken for one at a glance.
      const icon = L.divIcon({
        html: '<span class="flex h-7 w-7 items-center justify-center rounded-md border-2 border-white bg-emerald-600 text-xs font-bold text-white shadow-md">S</span>',
        className: '',
        iconSize: [28, 28],
        iconAnchor: [14, 14],
        popupAnchor: [0, -14],
      });

      const marker = L.marker([validGodown.latitude, validGodown.longitude], { icon, alt: `Start: ${validGodown.name}` });
      marker.bindPopup(buildGodownPopupContent(validGodown));
      marker.addTo(map);
      godownMarkerRef.current = marker;
      bounds.extend([validGodown.latitude, validGodown.longitude]);
    }

    for (const stop of validStops) {
      const icon = L.divIcon({
        html: `<span class="flex h-7 w-7 items-center justify-center rounded-full border-2 border-white bg-primary text-xs font-bold text-primary-foreground shadow-md">${stop.sequence}</span>`,
        className: '',
        iconSize: [28, 28],
        iconAnchor: [14, 14],
        popupAnchor: [0, -14],
      });

      const marker = L.marker([stop.latitude, stop.longitude], { icon, alt: `Stop ${stop.sequence}: ${stop.retailerName}` });
      marker.bindPopup(buildPopupContent(stop));
      marker.addTo(map);
      markersRef.current.push(marker);
      bounds.extend([stop.latitude, stop.longitude]);
    }

    const markerCount = validStops.length + (validGodown ? 1 : 0);
    if (markerCount === 1) {
      map.setView(bounds.getCenter(), 15);
    } else {
      map.fitBounds(bounds, { padding: [32, 32] });
    }
  }, [validStops, validGodown]);

  // A ResizeObserver, not a fixed timer — the container can change size
  // for reasons that have nothing to do with mount (a collapsed sidebar, a
  // tab becoming visible, a mobile viewport rotation), and Leaflet's own
  // internal size cache goes stale every time that happens.
  React.useEffect(() => {
    if (!shouldMountMap || !containerRef.current) return;

    const observer = new ResizeObserver(() => mapRef.current?.invalidateSize());
    observer.observe(containerRef.current);

    return () => observer.disconnect();
  }, [shouldMountMap]);

  if (!hasAnyStops && !hasValidGodown) {
    return (
      <div className={className ?? 'flex h-64 items-center justify-center rounded-md border bg-muted/30 text-sm text-muted-foreground sm:h-96'}>
        No delivery stops yet.
      </div>
    );
  }

  if (!hasValidStops && !hasValidGodown) {
    return (
      <div className={className ?? 'flex h-64 items-center justify-center rounded-md border bg-muted/30 text-sm text-muted-foreground sm:h-96'}>
        None of this plan&apos;s stops have GPS coordinates yet.
      </div>
    );
  }

  return (
    <div
      ref={containerRef}
      // `isolate` is load-bearing, not decorative: Leaflet's own stylesheet
      // gives its panes/controls z-index up to 1000 (leaflet.css — tile
      // pane 200, marker pane 600, popup pane 700, .leaflet-top/-bottom
      // controls 1000), and Leaflet's JS sets only `position: relative` on
      // this container (no z-index), which does NOT by itself create a new
      // stacking context. Without `isolate` here, those z-index values
      // compete directly with the rest of the app at the document root —
      // including a Radix Dialog's z-50 overlay/content, which the map then
      // renders on top of even though it sits in a completely different
      // part of the DOM. `isolation: isolate` forces every Leaflet z-index
      // to resolve inside this one box, so it can never outrank anything
      // outside it, however high Leaflet's own internal values go.
      className={cn('isolate', className ?? 'h-64 w-full rounded-md border sm:h-96')}
      data-testid="delivery-route-map"
    />
  );
}
