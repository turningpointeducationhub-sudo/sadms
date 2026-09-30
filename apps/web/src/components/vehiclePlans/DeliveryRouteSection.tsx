import { formatCurrency, formatNumber } from '@sfa/shared';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { ArrowDown, ArrowUp, MapPin, MapPinOff, Navigation, Sparkles, Warehouse, X } from 'lucide-react';
import * as React from 'react';
import { Link } from 'react-router-dom';
import { toast } from 'sonner';
import {
  Badge, Button, Card, CardContent, CardHeader, CardTitle, Column, DataTable, EmptyState, StatCard,
} from '@/components/ui';
import { apiPatch, parseApiError } from '@/lib/api';
import { buildGoogleMapsNavUrl, isValidCoordinatePair } from '@/lib/googleMapsNav';
import { suggestNearbySequence, type NearbySequenceResult } from '@/lib/nearbySequence';
import type { VehiclePlanOrder, VehiclePlanStop } from '@/types/vehiclePlans';
import { DeliveryRouteMap } from './DeliveryRouteMap';

/**
 * Delivery Route — Vehicle Planning Phase 5C.
 *
 * Every figure shown here is either persisted (stop count, GPS
 * availability, sequence) or derived by summing the sibling `orders[]`
 * array's own persisted amount/quantity/weightKg/volumeLtr for the order
 * ids listed on each stop — Phase 5B's `stops[]` response carries only bare
 * `orderIds`, no server-computed aggregates, so that summation happens
 * once here rather than being duplicated per caller. Deliberately absent:
 * any distance, duration, ETA, live driver position, or delivered/
 * remaining count — this phase has no road-routing engine and no
 * delivery-progress model, and inventing placeholder numbers for any of
 * those would be worse than omitting them.
 *
 * Vehicle Planning Phase 5F adds "Suggest Nearby Sequence": a free,
 * client-side-only straight-line proximity suggestion (see
 * lib/nearbySequence.ts for the algorithm). It never calls an API on its
 * own — Preview is pure computation, and Apply reuses the exact same
 * saveSequence mutation the manual reorder controls already use. The
 * manual sequence stays authoritative at all times; nothing here ever
 * reorders a saved plan without an explicit Apply click.
 */

interface StopAggregate {
  stop: VehiclePlanStop;
  orderNumbers: string[];
  orderCount: number;
  value: number;
  quantity: number;
  weightKg: number;
  volumeLtr: number;
  hasLocation: boolean;
}

function aggregateStops(stops: VehiclePlanStop[], orders: VehiclePlanOrder[]): StopAggregate[] {
  const ordersById = new Map(orders.map((o) => [o.orderId, o]));

  return stops.map((stop) => {
    const memberOrders = stop.orderIds.map((id) => ordersById.get(id)).filter((o): o is VehiclePlanOrder => o !== undefined);

    return {
      stop,
      orderNumbers: memberOrders.map((o) => o.orderNumber),
      orderCount: memberOrders.length,
      value: memberOrders.reduce((sum, o) => sum + o.amount, 0),
      quantity: memberOrders.reduce((sum, o) => sum + o.quantity, 0),
      weightKg: memberOrders.reduce((sum, o) => sum + o.weightKg, 0),
      volumeLtr: memberOrders.reduce((sum, o) => sum + o.volumeLtr, 0),
      hasLocation: stop.latitude !== null && stop.longitude !== null,
    };
  });
}

interface DeliveryRouteSectionProps {
  planId: string;
  status: 'DRAFT' | 'PLANNED' | 'DISPATCHED' | 'COMPLETED' | 'CANCELLED';
  stops: VehiclePlanStop[];
  orders: VehiclePlanOrder[];
  /** The plan's own dispatch-location snapshot (Vehicle Planning Phase 5E) — null (or omitted) on legacy/unassigned plans. */
  dispatchLocationName?: string | null;
  dispatchAddress?: string | null;
  dispatchLatitude?: number | null;
  dispatchLongitude?: number | null;
}

export function DeliveryRouteSection({
  planId, status, stops, orders,
  dispatchLocationName = null, dispatchAddress = null, dispatchLatitude = null, dispatchLongitude = null,
}: DeliveryRouteSectionProps) {
  const queryClient = useQueryClient();
  const isDraft = status === 'DRAFT';

  const savedOrder = React.useMemo(() => [...stops].sort((a, b) => a.sequence - b.sequence).map((s) => s.id), [stops]);
  const [localOrder, setLocalOrder] = React.useState<string[]>(savedOrder);

  // The plan's own stops[] can change out from under an in-progress reorder
  // (a background refetch, another admin's edit) — only ever reset the
  // working copy when there is nothing unsaved to lose.
  const isDirty = React.useMemo(
    () => localOrder.length !== savedOrder.length || localOrder.some((id, i) => id !== savedOrder[i]),
    [localOrder, savedOrder],
  );
  React.useEffect(() => {
    if (!isDirty) setLocalOrder(savedOrder);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [savedOrder]);

  const saveSequence = useMutation({
    mutationFn: (stopIds: string[]) => apiPatch(`/vehicle-plans/${planId}/stops/sequence`, { stopIds }),
    onSuccess: async () => {
      toast.success('Stop sequence saved.');
      await queryClient.invalidateQueries({ queryKey: ['vehicle-plans', planId] });
    },
    onError: (error) => toast.error(parseApiError(error).message),
  });

  const stopsById = React.useMemo(() => new Map(stops.map((s) => [s.id, s])), [stops]);
  const aggregatesById = React.useMemo(() => {
    const agg = aggregateStops(stops, orders);
    return new Map(agg.map((a) => [a.stop.id, a]));
  }, [stops, orders]);

  // Rendered in the WORKING order while DRAFT (so a pending reorder is
  // visible before it's saved), but always in the SAVED order otherwise —
  // a read-only plan has no "working" sequence to show.
  const displayOrder = isDraft ? localOrder : savedOrder;
  const displayStops = displayOrder.map((id) => stopsById.get(id)).filter((s): s is VehiclePlanStop => s !== undefined);

  const withGps = stops.filter((s) => s.latitude !== null && s.longitude !== null).length;
  const missingGps = stops.length - withGps;

  const hasGodown = dispatchLocationName !== null;
  const godownHasGps = isValidCoordinatePair(dispatchLatitude, dispatchLongitude);
  const godown = hasGodown
    ? { name: dispatchLocationName, address: dispatchAddress, latitude: dispatchLatitude, longitude: dispatchLongitude }
    : null;
  const godownNavUrl = buildGoogleMapsNavUrl(dispatchLatitude, dispatchLongitude);

  function moveStop(index: number, direction: -1 | 1) {
    const target = index + direction;
    if (target < 0 || target >= localOrder.length) return;
    const next = [...localOrder];
    [next[index], next[target]] = [next[target], next[index]];
    setLocalOrder(next);
  }

  function cancelChanges() {
    setLocalOrder(savedOrder);
  }

  function saveChanges() {
    saveSequence.mutate(localOrder);
  }

  // ---- Suggest Nearby Sequence — Vehicle Planning Phase 5F ---------------
  //
  // Preview is pure client-side computation only — it never calls the API.
  // Apply reuses saveSequence unchanged. A "signature" of everything the
  // suggestion was computed from (the working stop order, each stop's own
  // GPS snapshot, and the Godown's GPS snapshot) is captured alongside the
  // suggestion; Apply refuses to submit — and any relevant change while a
  // suggestion is open silently clears it — the moment that signature no
  // longer matches current data, so a stale suggestion (computed against a
  // manual reorder or a GPS value that has since changed) can never
  // silently overwrite a newer sequence. This is a client-side safeguard
  // only, not optimistic-concurrency versioning — the source data here
  // only ever changes via this admin's own actions in this same session
  // (a manual reorder, a fresh refetch after Apply/Cancel), so it does not
  // need a backend-issued version token to be effective.
  const [suggestion, setSuggestion] = React.useState<(NearbySequenceResult & { signature: string }) | null>(null);

  const hasEnoughStops = stops.length >= 2;
  const canSuggest = isDraft && hasEnoughStops && godownHasGps && !saveSequence.isPending;

  const buildSignature = React.useCallback((order: string[]): string => {
    const stopsPart = order
      .map((id) => {
        const stop = stopsById.get(id);
        return `${id}:${stop?.latitude ?? 'x'}:${stop?.longitude ?? 'x'}`;
      })
      .join('|');

    return `${dispatchLatitude ?? 'x'},${dispatchLongitude ?? 'x'}::${stopsPart}`;
  }, [stopsById, dispatchLatitude, dispatchLongitude]);

  // Any change to the working order, the stops' own GPS, or the Godown's
  // GPS invalidates an open suggestion — "require a fresh preview" rather
  // than silently keep showing (or worse, letting Apply submit) a
  // suggestion computed against data that no longer exists.
  React.useEffect(() => {
    if (suggestion === null) return;
    if (buildSignature(localOrder) !== suggestion.signature) setSuggestion(null);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [localOrder, buildSignature]);

  function handleSuggest() {
    const inputStops = localOrder
      .map((id) => stopsById.get(id))
      .filter((s): s is VehiclePlanStop => s !== undefined)
      .map((s) => ({ id: s.id, latitude: s.latitude, longitude: s.longitude }));

    const result = suggestNearbySequence({ latitude: dispatchLatitude, longitude: dispatchLongitude }, inputStops);
    if (result === null) return; // defensive — canSuggest already gates the real preconditions

    setSuggestion({ ...result, signature: buildSignature(localOrder) });
  }

  function discardSuggestion() {
    setSuggestion(null);
  }

  function applySuggestion() {
    if (suggestion === null) return;

    if (buildSignature(localOrder) !== suggestion.signature) {
      toast.error('This suggestion is out of date. Please suggest again.');
      setSuggestion(null);
      return;
    }

    saveSequence.mutate(suggestion.orderedStopIds, { onSuccess: () => setSuggestion(null) });
  }

  const totalSuggestedDistanceKm = suggestion?.legs.reduce((sum, leg) => sum + leg.distanceKm, 0) ?? 0;

  const mapStops = displayStops.map((stop, index) => {
    const agg = aggregatesById.get(stop.id);
    return {
      id: stop.id,
      sequence: index + 1,
      retailerName: stop.retailer.name,
      retailerCode: stop.retailer.code,
      deliveryAddress: stop.deliveryAddress,
      latitude: stop.latitude,
      longitude: stop.longitude,
      orderCount: agg?.orderCount ?? 0,
      orderValue: agg?.value ?? 0,
    };
  });

  const columns: Column<{ stop: VehiclePlanStop; displaySequence: number }>[] = [
    { key: 'seq', header: 'Seq', render: (row) => row.displaySequence },
    {
      key: 'retailer',
      header: 'Retailer',
      render: (row) => (
        <div>
          <div className="font-medium">{row.stop.retailer.name}</div>
          <div className="font-mono text-xs text-muted-foreground">{row.stop.retailer.code}</div>
        </div>
      ),
    },
    {
      key: 'address',
      header: 'Delivery Address',
      render: (row) => row.stop.deliveryAddress ?? <span className="text-muted-foreground">—</span>,
    },
    {
      key: 'location',
      header: 'Location',
      render: (row) => {
        const hasLocation = row.stop.latitude !== null && row.stop.longitude !== null;
        return hasLocation ? (
          <Badge tone="success" className="gap-1"><MapPin className="size-3" /> Located</Badge>
        ) : (
          <div className="space-y-1">
            <Badge tone="danger" className="gap-1"><MapPinOff className="size-3" /> Location Missing</Badge>
            <Link
              to={`/retailers?search=${encodeURIComponent(row.stop.retailer.code)}`}
              className="block text-xs text-primary underline underline-offset-2"
            >
              Fix in Retailer Master
            </Link>
          </div>
        );
      },
    },
    {
      key: 'orders',
      header: 'Orders',
      render: (row) => {
        const agg = aggregatesById.get(row.stop.id);
        if (!agg || agg.orderCount === 0) return <span className="text-muted-foreground">—</span>;
        return (
          <div className="text-xs">
            <div className="font-medium">{agg.orderCount} order{agg.orderCount === 1 ? '' : 's'}</div>
            <div className="font-mono text-muted-foreground">{agg.orderNumbers.join(', ')}</div>
          </div>
        );
      },
    },
    { key: 'value', header: 'Value', align: 'right', render: (row) => formatCurrency(aggregatesById.get(row.stop.id)?.value ?? 0) },
    { key: 'qty', header: 'Qty', align: 'right', render: (row) => formatNumber(aggregatesById.get(row.stop.id)?.quantity ?? 0) },
    { key: 'weight', header: 'Weight', align: 'right', render: (row) => `${formatNumber(aggregatesById.get(row.stop.id)?.weightKg ?? 0, 3)} KG` },
    { key: 'volume', header: 'Volume', align: 'right', render: (row) => `${formatNumber(aggregatesById.get(row.stop.id)?.volumeLtr ?? 0, 3)} L` },
    {
      key: 'navigate',
      header: '',
      align: 'right',
      render: (row) => {
        const url = buildGoogleMapsNavUrl(row.stop.latitude, row.stop.longitude);
        if (url === null) return null;
        return (
          <a href={url} target="_blank" rel="noopener noreferrer" aria-label={`Navigate to ${row.stop.retailer.name}`}>
            <Button variant="ghost" size="icon"><Navigation className="size-4" /></Button>
          </a>
        );
      },
    },
    ...(isDraft
      ? [{
          key: 'reorder',
          header: '',
          align: 'right' as const,
          render: (row: { stop: VehiclePlanStop; displaySequence: number }) => {
            const index = localOrder.indexOf(row.stop.id);
            return (
              <div className="flex justify-end gap-0.5">
                <Button variant="ghost" size="icon" aria-label={`Move ${row.stop.retailer.name} up`}
                  disabled={index <= 0 || saveSequence.isPending} onClick={() => moveStop(index, -1)}>
                  <ArrowUp className="size-4" />
                </Button>
                <Button variant="ghost" size="icon" aria-label={`Move ${row.stop.retailer.name} down`}
                  disabled={index === -1 || index === localOrder.length - 1 || saveSequence.isPending} onClick={() => moveStop(index, 1)}>
                  <ArrowDown className="size-4" />
                </Button>
              </div>
            );
          },
        }]
      : []),
  ];

  const tableRows = displayStops.map((stop, i) => ({ stop, displaySequence: i + 1 }));

  return (
    <Card className="mb-4">
      <CardHeader className="flex flex-row items-center justify-between">
        <CardTitle>Delivery Route</CardTitle>
        {isDraft && isDirty && (
          <div className="flex items-center gap-2">
            <span className="text-xs text-amber-600">Unsaved sequence changes</span>
            <Button variant="outline" size="sm" onClick={cancelChanges} disabled={saveSequence.isPending}>
              <X className="size-3.5" /> Cancel
            </Button>
            <Button size="sm" loading={saveSequence.isPending} onClick={saveChanges}>Save Sequence</Button>
          </div>
        )}
      </CardHeader>
      <CardContent>
        {stops.length === 0 && !hasGodown ? (
          <EmptyState
            icon={<MapPinOff className="size-8" />}
            title="No delivery stops yet"
            description="Add orders to this plan — a stop is created automatically for each distinct delivery destination."
          />
        ) : (
          <>
            {hasGodown && (
              <div className="mb-4 flex items-start justify-between gap-3 rounded-md border bg-muted/20 p-3">
                <div className="flex items-start gap-2">
                  <Warehouse className="mt-0.5 size-4 shrink-0 text-muted-foreground" />
                  <div>
                    <div className="text-sm font-medium">Starting Godown: {dispatchLocationName}</div>
                    {dispatchAddress && <div className="text-xs text-muted-foreground">{dispatchAddress}</div>}
                    {!godownHasGps && <div className="text-xs text-amber-600">GPS not available for this godown.</div>}
                  </div>
                </div>
                {godownNavUrl && (
                  <a href={godownNavUrl} target="_blank" rel="noopener noreferrer">
                    <Button variant="outline" size="sm"><Navigation className="size-3.5" /> Navigate to Godown</Button>
                  </a>
                )}
              </div>
            )}

            {stops.length > 0 && (
              <div className="mb-4 grid grid-cols-3 gap-3">
                <StatCard label="Total Stops" value={formatNumber(stops.length)} />
                <StatCard label="With GPS" value={formatNumber(withGps)} />
                <StatCard label="Missing GPS" value={formatNumber(missingGps)} tone={missingGps > 0 ? 'warning' : 'default'} />
              </div>
            )}

            {isDraft && hasEnoughStops && (
              <div className="mb-4 rounded-md border p-3">
                <div className="flex flex-wrap items-center justify-between gap-2">
                  <div className="flex items-center gap-2 text-sm font-medium">
                    <Sparkles className="size-4 text-muted-foreground" /> Suggest Nearby Sequence
                  </div>
                  {godownHasGps ? (
                    <Button variant="outline" size="sm" onClick={handleSuggest} disabled={!canSuggest}>
                      {suggestion ? 'Re-suggest' : 'Suggest Nearby Sequence'}
                    </Button>
                  ) : (
                    <span className="text-xs text-muted-foreground">Assign a Godown with GPS to get a suggested sequence.</span>
                  )}
                </div>

                {suggestion && (
                  <div className="mt-3 space-y-2 rounded-md bg-muted/30 p-3">
                    <p className="text-xs font-medium text-amber-700 dark:text-amber-400">
                      Straight-line proximity from the Godown — not an optimized road route.
                    </p>
                    <ol className="space-y-1 text-sm">
                      {suggestion.orderedStopIds.map((id, i) => {
                        const stop = stopsById.get(id);
                        const isUnlocated = suggestion.unlocatedStopIds.includes(id);
                        const currentIndex = localOrder.indexOf(id);
                        return (
                          <li key={id} className="flex flex-wrap items-center justify-between gap-x-3 gap-y-1">
                            <span>
                              <span className="font-mono text-xs text-muted-foreground">#{currentIndex + 1} → #{i + 1}</span>{' '}
                              {stop?.retailer.name ?? id}
                              {stop && <span className="ml-1 font-mono text-xs text-muted-foreground">({stop.retailer.code})</span>}
                            </span>
                            {isUnlocated && (
                              <Badge tone="danger" className="gap-1">
                                <MapPinOff className="size-3" /> GPS not available — moved to end in original relative order
                              </Badge>
                            )}
                          </li>
                        );
                      })}
                    </ol>
                    {suggestion.legs.length > 0 && (
                      <p className="text-xs text-muted-foreground">
                        ≈ {formatNumber(totalSuggestedDistanceKm, 1)} km straight-line total (not a road distance)
                      </p>
                    )}
                    <div className="flex justify-end gap-2 pt-1">
                      <Button variant="outline" size="sm" onClick={discardSuggestion} disabled={saveSequence.isPending}>
                        Discard
                      </Button>
                      <Button size="sm" loading={saveSequence.isPending} onClick={applySuggestion}>
                        Apply Sequence
                      </Button>
                    </div>
                  </div>
                )}
              </div>
            )}

            <DeliveryRouteMap stops={mapStops} godown={godown} className="mb-4 h-64 w-full rounded-md border sm:h-96" />

            {stops.length > 0 && <DataTable columns={columns} rows={tableRows} rowKey={(row) => row.stop.id} />}
          </>
        )}
      </CardContent>
    </Card>
  );
}
