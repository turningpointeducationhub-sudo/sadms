import { formatNumber } from '@sfa/shared';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { AlertTriangle, ArrowLeft, Check, MapPin, MapPinCheck, Navigation, Phone, Truck, Warehouse, X } from 'lucide-react';
import * as React from 'react';
import { useNavigate, useParams } from 'react-router-dom';
import { toast } from 'sonner';
import { Badge, Button, Card, CardContent, ErrorState, LoadingBlock, PageHeader } from '@/components/ui';
import {
  Dialog, DialogBody, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle,
} from '@/components/ui/dialog';
import { DeliveryFlowSheet } from '@/components/driver/DeliveryFlowSheet';
import { DeliveryPhotoCapture, type CapturedPhoto } from '@/components/driver/DeliveryPhotoCapture';
import { SignatureCanvas } from '@/components/driver/SignatureCanvas';
import { DeliveryRouteMap } from '@/components/vehiclePlans/DeliveryRouteMap';
import { type EvidenceItemInput, usePodDeliveryWorkflow } from '@/hooks/usePodDeliveryWorkflow';
import { apiPost, apiGet, parseApiError } from '@/lib/api';
import { normalizeDriverTripDetail, type LegacyDriverTripDetail } from '@/lib/legacyContract';
import { buildTelHref } from '@/lib/callLink';
import { reasonLabel } from '@/lib/deliveryReasons';
import { buildGoogleMapsNavUrl } from '@/lib/googleMapsNav';
import { clearPodRecovery, loadPodRecovery, type PodRecoveryRecord } from '@/lib/podRecovery';
import type { DriverTripOrder, DriverTripStop } from '@/types/driverPortal';

/**
 * Vehicle Planning Phase 6E2 — Proof of Delivery consent text.
 *
 * APPROVED by the business owner (Phase 6E2 Deployment Gate) — this exact
 * wording, not the earlier proposed draft, is what shipped to production,
 * and Phase 7D's own instruction is explicit: do not change it. A
 * captured signature remains an operational delivery record only, never
 * described anywhere in this UI as a legally verified digital signature.
 *
 * Vehicle Planning Phase 7D — the wording already reads correctly for
 * quantity-level partial delivery without any change: "the goods and
 * quantities recorded as delivered in this delivery" already scopes the
 * acknowledgement to exactly what this specific attempt records (which,
 * as of this phase, may be less than the full order) — it was never a
 * claim that the whole order was necessarily delivered, only that
 * whatever this delivery's own recorded quantities are were received.
 * The now-outdated "no quantity-level partial-delivery capability" framing
 * that used to live in this comment is corrected here, not the text
 * itself.
 */
const SIGNATURE_ACKNOWLEDGEMENT_APPROVED =
  'By signing, I acknowledge receipt of the goods and quantities recorded as delivered in this delivery. This signature confirms receipt only and does not confirm payment or settlement of any outstanding balance.';

/** Matches PodEvidenceService::MAX_DELIVERY_PHOTOS exactly — see that constant's own doc comment. */
const MAX_DELIVERY_PHOTOS = 3;

/**
 * Driver's own Vehicle Plan detail — Vehicle Planning Phase 5D (read) +
 * Phase 6B (delivery actions).
 *
 * Opening this page, or tapping Navigate/Call, must never change an
 * order's status by itself — every status-changing action here is an
 * explicit Arrived/Delivered/Failed/Skipped tap the driver deliberately
 * made, confirmed where the action is hard to undo. Stops are labelled
 * purely by sequence ("Stop 1", "Stop 2"...) — never "Current Stop", since
 * no operational stop-status model exists beyond arrivedAt.
 *
 * Every mutation here is non-optimistic: the UI never marks anything
 * Delivered/Failed/Skipped/Arrived on the client before the server
 * actually confirms it — success always means "refetch the authoritative
 * detail and show what it now says", exactly like every other mutation in
 * this app.
 */

const STATUS_BANNER: Record<string, { tone: 'warning' | 'success' | 'danger' | 'neutral'; label: string; description: string } | undefined> = {
  PLANNED: {
    tone: 'warning',
    label: 'Upcoming · Not Dispatched',
    description: 'This trip has not been dispatched yet. You can review the route to prepare, but it is not yet ready for delivery.',
  },
  DISPATCHED: {
    tone: 'success',
    label: 'Ready for Delivery',
    description: 'This trip has been dispatched.',
  },
  COMPLETED: {
    tone: 'success',
    label: 'Completed',
    description: 'This trip is complete. Shown here as a historical record.',
  },
  CANCELLED: {
    tone: 'danger',
    label: 'Cancelled',
    description: 'This trip was cancelled and is no longer an active delivery.',
  },
};

const ORDER_STATUS_LABELS: Record<string, string> = {
  DELIVERED: 'Delivered',
  CANCELLED: 'Cancelled',
  REJECTED: 'Rejected',
};

/** A UUID v4 — browser-native, no extra dependency. */
function newIdempotencyKey(): string {
  return crypto.randomUUID();
}

export function DriverPlanDetailPage() {
  const { id = '' } = useParams();
  const navigate = useNavigate();
  const queryClient = useQueryClient();

  const detail = useQuery({
    queryKey: ['driver', 'vehicle-plans', id],
    queryFn: () => apiGet<LegacyDriverTripDetail>(`/driver/vehicle-plans/${id}`),
    // Vehicle Planning Phase 7G4 — an older backend omits the 7E3F thisTrip*
    // item fields; normalize here so nothing downstream ever sees undefined.
    select: normalizeDriverTripDetail,
  });

  const refreshDetail = React.useCallback(async () => {
    await queryClient.invalidateQueries({ queryKey: ['driver', 'vehicle-plans', id] });
  }, [queryClient, id]);

  if (detail.isLoading) return <LoadingBlock label="Loading route…" />;
  if (detail.isError) return <ErrorState message={parseApiError(detail.error).message} onRetry={() => void detail.refetch()} />;

  const plan = detail.data;
  if (!plan) return null;

  const banner = STATUS_BANNER[plan.status];
  const mapStops = plan.stops.map((stop) => ({
    id: stop.id,
    sequence: stop.sequence,
    retailerName: stop.retailer.name,
    retailerCode: stop.retailer.code,
    deliveryAddress: stop.deliveryAddress,
    latitude: stop.latitude,
    longitude: stop.longitude,
    orderCount: stop.orderCount,
    orderValue: stop.value,
  }));
  const startingLocation = plan.startingLocation;
  const godownNavUrl = startingLocation ? buildGoogleMapsNavUrl(startingLocation.latitude, startingLocation.longitude) : null;

  return (
    <div className="mx-auto max-w-2xl space-y-4 px-1 pb-8">
      <PageHeader
        title={plan.planNumber}
        description={new Date(plan.planDate).toLocaleDateString('en-IN', { day: '2-digit', month: 'short', year: 'numeric' })}
        actions={
          <Button variant="outline" onClick={() => navigate('/driver')}>
            <ArrowLeft /> Back to My Deliveries
          </Button>
        }
      />

      {banner && (
        <div className={`rounded-lg border p-3 text-sm ${
          banner.tone === 'warning' ? 'border-amber-300 bg-amber-50 text-amber-900 dark:border-amber-800 dark:bg-amber-950 dark:text-amber-200'
          : banner.tone === 'danger' ? 'border-destructive/40 bg-destructive/10 text-destructive'
          : 'border-emerald-300 bg-emerald-50 text-emerald-900 dark:border-emerald-800 dark:bg-emerald-950 dark:text-emerald-200'
        }`}
        >
          <p className="font-medium">{banner.label}</p>
          <p className="mt-0.5">{banner.description}</p>
        </div>
      )}

      <Card>
        <CardContent className="grid grid-cols-1 gap-2 p-4 text-sm sm:grid-cols-2">
          <div className="flex items-center gap-2">
            <Truck className="size-4 text-muted-foreground" />
            <span className="font-mono">{plan.vehicleRegistrationNumber}</span>
            {plan.vehicleType && <span className="text-muted-foreground">({plan.vehicleType})</span>}
          </div>
          <div><span className="text-muted-foreground">Driver: </span>{plan.driverName} · {plan.driverPhone}</div>
          {(plan.routeName || plan.areaName) && (
            <div className="flex items-center gap-2 sm:col-span-2">
              <MapPin className="size-4 text-muted-foreground" />
              <span>{[plan.routeName, plan.areaName].filter(Boolean).join(' · ')}</span>
            </div>
          )}
        </CardContent>
      </Card>

      <div className="grid grid-cols-2 gap-3">
        <div className="rounded-lg border border-border bg-card px-4 py-3 text-center">
          <p className="text-2xl font-semibold">{plan.stopCount}</p>
          <p className="text-xs text-muted-foreground">Stops</p>
        </div>
        <div className="rounded-lg border border-border bg-card px-4 py-3 text-center">
          <p className="text-2xl font-semibold">{plan.orderCount}</p>
          <p className="text-xs text-muted-foreground">Orders</p>
        </div>
      </div>

      {startingLocation && (
        <Card>
          <CardContent className="flex items-start justify-between gap-3 p-4">
            <div className="flex items-start gap-2">
              <Warehouse className="mt-0.5 size-4 shrink-0 text-muted-foreground" />
              <div className="text-sm">
                <p className="text-xs font-semibold uppercase tracking-wide text-muted-foreground">Starting Point</p>
                <p className="font-medium">{startingLocation.name}</p>
                {startingLocation.address && <p className="text-muted-foreground">{startingLocation.address}</p>}
                {!startingLocation.locationAvailable && <p className="text-xs text-amber-600">GPS not available for this location.</p>}
              </div>
            </div>
            {godownNavUrl && (
              <a href={godownNavUrl} target="_blank" rel="noopener noreferrer">
                <Button variant="outline" size="sm"><Navigation className="size-3.5" /> Navigate to Godown</Button>
              </a>
            )}
          </CardContent>
        </Card>
      )}

      <DeliveryRouteMap
        stops={mapStops}
        godown={startingLocation ? { name: startingLocation.name, address: startingLocation.address, latitude: startingLocation.latitude, longitude: startingLocation.longitude } : null}
        className="h-64 w-full rounded-md border sm:h-80"
      />

      <div className="space-y-3">
        {plan.stops.map((stop) => (
          <StopCard key={stop.id} planId={plan.id} stop={stop} onActionSuccess={refreshDetail} />
        ))}
      </div>
    </div>
  );
}

function StopCard({ planId, stop, onActionSuccess }: { planId: string; stop: DriverTripStop; onActionSuccess: () => Promise<void> }) {
  const navUrl = buildGoogleMapsNavUrl(stop.latitude, stop.longitude);
  const telHref = buildTelHref(stop.retailerPhone);

  // A fresh key per deliberate "Arrived" tap; a retry of the SAME tap
  // (the button remains visible/enabled after a failed attempt) reuses
  // this same value — only cleared once the action actually succeeds.
  const arrivalKeyRef = React.useRef<string | null>(null);

  const arrive = useMutation({
    mutationFn: () => {
      arrivalKeyRef.current ??= newIdempotencyKey();

      return apiPost(`/driver/vehicle-plans/${planId}/stops/${stop.id}/arrived`, { idempotencyKey: arrivalKeyRef.current });
    },
    onSuccess: async () => {
      arrivalKeyRef.current = null;
      toast.success('Arrival recorded.');
      await onActionSuccess();
    },
    onError: (error) => toast.error(parseApiError(error).message),
  });

  return (
    <Card>
      <CardContent className="space-y-3 p-4">
        <div className="flex items-start justify-between gap-2">
          <div>
            <p className="text-xs font-semibold uppercase tracking-wide text-muted-foreground">Stop {stop.sequence}</p>
            <p className="text-base font-semibold">{stop.retailer.name}</p>
            <p className="font-mono text-xs text-muted-foreground">{stop.retailer.code}</p>
          </div>
          {!stop.locationAvailable && <Badge tone="danger">Location Missing</Badge>}
        </div>

        {stop.deliveryAddress && <p className="text-sm text-muted-foreground">{stop.deliveryAddress}</p>}

        {stop.arrivedAt ? (
          <Badge tone="success" className="gap-1">
            <MapPinCheck className="size-3" /> Arrived {new Date(stop.arrivedAt).toLocaleTimeString('en-IN', { hour: '2-digit', minute: '2-digit' })}
          </Badge>
        ) : stop.canRecordArrival ? (
          <Button size="lg" className="w-full" loading={arrive.isPending} disabled={arrive.isPending} onClick={() => arrive.mutate()}>
            <MapPinCheck className="size-4" /> Arrived at This Stop
          </Button>
        ) : null}

        <div className="grid grid-cols-2 gap-2">
          {navUrl ? (
            <a href={navUrl} target="_blank" rel="noopener noreferrer">
              <Button className="w-full" size="lg" variant="outline">
                <Navigation className="size-4" /> Navigate
              </Button>
            </a>
          ) : (
            <Button className="w-full" size="lg" variant="outline" disabled>
              <Navigation className="size-4" /> No Location
            </Button>
          )}

          {telHref ? (
            <a href={telHref}>
              <Button className="w-full" size="lg" variant="outline">
                <Phone className="size-4" /> Call Retailer
              </Button>
            </a>
          ) : (
            <Button className="w-full" size="lg" variant="outline" disabled>
              <Phone className="size-4" /> Call Unavailable
            </Button>
          )}
        </div>

        <div className="space-y-3 border-t border-border pt-3">
          {stop.orders.map((order) => (
            <OrderDeliveryRow key={order.orderId} planId={planId} order={order} retailerName={stop.retailer.name} onActionSuccess={onActionSuccess} />
          ))}
        </div>
      </CardContent>
    </Card>
  );
}

/**
 * P21 — one order on the route: what it contains, its status, and ONE "Delivered" button. Tapping it only opens the
 * Delivered screen (DeliveryFlowSheet: Full / Partial / Cancel Delivery); nothing is recorded until the driver confirms
 * there. The older Failed/Skip buttons are gone from this screen, but every historical Failed/Skipped attempt is still
 * shown (OrderStatusBadge) and the server endpoints stay for app versions still in use.
 */
function OrderDeliveryRow({ planId, order, retailerName, onActionSuccess }: { planId: string; order: DriverTripOrder; retailerName: string; onActionSuccess: () => Promise<void> }) {
  const [sheetOpen, setSheetOpen] = React.useState(false);
  const [recoveryBanner, setRecoveryBanner] = React.useState<PodRecoveryRecord | null>(null);
  const [recoveryOpen, setRecoveryOpen] = React.useState(false);

  // Vehicle Planning Phase 6E2 — session-scoped recovery: a refresh/navigate-away after a delivery was saved but before
  // its photo/signature finished uploading is discovered here, cross-checked against the order's own status.
  React.useEffect(() => {
    const record = loadPodRecovery(order.orderId);
    const savedHere = order.status === 'DELIVERED' || order.latestEvent?.type === 'DELIVERED';
    if (record && record.eventType === 'DELIVERED' && savedHere) {
      setRecoveryBanner(record);
    } else if (record) {
      clearPodRecovery(order.orderId);
    }
  }, [order.orderId, order.status, order.latestEvent?.type]);

  const canDeliver = order.allowedActions.includes('DELIVERED');
  // A display hint only — the server decides (DriverPortalService::resolveOutcomeQuantities).
  const workLeftThisTrip = order.items.some((i) => Math.min(i.remainingQty, i.thisTripRemainingQty) > 0);

  return (
    <div className="space-y-2">
      <div className="flex items-start justify-between gap-2">
        <div className="text-sm">
          <p className="font-medium">{order.orderNumber}</p>
          <ul className="mt-0.5 space-y-0.5 text-xs text-muted-foreground">
            {order.items.map((item, index) => (
              <li key={index}>{item.productName} — {formatNumber(item.quantity, Number.isInteger(item.quantity) ? 0 : 3)} {item.unit}</li>
            ))}
          </ul>
        </div>
        <OrderStatusBadge order={order} />
      </div>

      {recoveryBanner && (
        <div className="flex items-center justify-between gap-2 rounded-md border border-amber-300 bg-amber-50 p-2 text-xs text-amber-900 dark:border-amber-800 dark:bg-amber-950 dark:text-amber-200">
          <span>Delivery saved — photo/signature still to upload.</span>
          <Button size="sm" variant="outline" onClick={() => setRecoveryOpen(true)}>Finish proof</Button>
        </div>
      )}

      {canDeliver && workLeftThisTrip && (
        <Button size="lg" className="h-12 w-full text-base" onClick={() => setSheetOpen(true)} data-testid="open-delivered">
          <Check className="size-5" /> Delivered
        </Button>
      )}
      {canDeliver && !workLeftThisTrip && (
        <p className="rounded-md bg-muted/50 p-2 text-xs text-muted-foreground">Nothing left to deliver for this order on this trip. The office will follow up.</p>
      )}

      <DeliveryFlowSheet planId={planId} order={order} retailerName={retailerName} open={sheetOpen} onOpenChange={setSheetOpen} onCompleted={onActionSuccess} />

      {recoveryBanner && (
        <ProofRecoveryDialog
          planId={planId}
          orderId={order.orderId}
          orderNumber={order.orderNumber}
          eventId={recoveryBanner.eventId}
          open={recoveryOpen}
          onOpenChange={setRecoveryOpen}
          onDone={async () => { setRecoveryBanner(null); setRecoveryOpen(false); await onActionSuccess(); }}
        />
      )}
    </div>
  );
}

/**
 * Vehicle Planning Phase 6E2 recovery, kept: the delivery itself is already saved (exact eventId from this browser
 * session); this only re-captures and uploads the photo/signature against it. It never records a delivery again.
 */
function ProofRecoveryDialog({ planId, orderId, orderNumber, eventId, open, onOpenChange, onDone }: {
  planId: string; orderId: string; orderNumber: string; eventId: string; open: boolean;
  onOpenChange: (open: boolean) => void; onDone: () => Promise<void>;
}) {
  const [photos, setPhotos] = React.useState<CapturedPhoto[]>([]);
  const [signatureBlob, setSignatureBlob] = React.useState<Blob | null>(null);
  const pod = usePodDeliveryWorkflow(planId, orderId, onDone);

  React.useEffect(() => {
    if (open) {
      pod.reset();
      pod.resumeFromRecovery(eventId);
      setPhotos([]);
      setSignatureBlob(null);
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [open, eventId]);

  const busy = pod.phase === 'attaching_evidence';
  const evidence: EvidenceItemInput[] = [
    ...photos.map((p) => ({ localId: p.id, evidenceType: 'DELIVERY_PHOTO' as const, file: p.file, filename: p.file.name || 'photo.jpg' })),
    ...(signatureBlob ? [{ localId: 'signature', evidenceType: 'SIGNATURE' as const, file: signatureBlob, filename: 'signature.png' }] : []),
  ];

  return (
    <Dialog open={open} onOpenChange={(next) => { if (!busy) onOpenChange(next); }}>
      <DialogContent size="sm">
        <DialogHeader>
          <DialogTitle>Finish proof for {orderNumber}</DialogTitle>
          <DialogDescription>The delivery is already saved. Take the photo and signature again to upload them.</DialogDescription>
        </DialogHeader>
        <DialogBody className="space-y-4">
          <DeliveryPhotoCapture photos={photos} onChange={setPhotos} max={MAX_DELIVERY_PHOTOS} disabled={busy} label="Delivery photo" />
          <div className="space-y-2">
            <p className="text-xs text-muted-foreground">{SIGNATURE_ACKNOWLEDGEMENT_APPROVED}</p>
            <SignatureCanvas onChange={setSignatureBlob} disabled={busy} />
          </div>
          {pod.errorMessage && <p className="text-xs text-amber-700 dark:text-amber-300">{pod.errorMessage}</p>}
        </DialogBody>
        <DialogFooter>
          <Button variant="outline" onClick={() => onOpenChange(false)} disabled={busy}>Close</Button>
          <Button loading={busy} disabled={busy || evidence.length === 0} onClick={() => void pod.confirmDelivery({
            recipientName: null, notes: null, items: [], evidence,
            exceptions: { photoExceptionFlag: false, photoExceptionReason: null, signatureExceptionFlag: false, signatureExceptionReason: null },
          })}>Upload</Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}

function OrderStatusBadge({ order }: { order: DriverTripOrder }) {
  if (order.status === 'DELIVERED') {
    return <Badge tone="success" className="gap-1"><Check className="size-3" /> Delivered</Badge>;
  }
  if (order.status === 'CANCELLED' || order.status === 'REJECTED') {
    return <Badge tone="neutral">{ORDER_STATUS_LABELS[order.status]}</Badge>;
  }
  // P21 outcomes first; older events (no outcome) keep their original Failed/Skipped display.
  if (order.latestEvent?.outcome === 'PARTIAL') {
    return <Badge tone="warning" className="gap-1"><AlertTriangle className="size-3" /> Partly delivered</Badge>;
  }
  if (order.latestEvent?.outcome === 'CANCELLED') {
    const r = order.latestEvent.outcomeReason ?? order.latestEvent.reason;

    return <Badge tone="danger" className="gap-1"><X className="size-3" /> Delivery cancelled{r ? `: ${reasonLabel(r)}` : ''}</Badge>;
  }
  if (order.latestEvent?.type === 'FAILED') {
    return (
      <Badge tone="danger" className="gap-1">
        <AlertTriangle className="size-3" /> Failed{order.latestEvent.reason ? `: ${reasonLabel(order.latestEvent.reason)}` : ''}
      </Badge>
    );
  }
  if (order.latestEvent?.type === 'SKIPPED') {
    return <Badge tone="warning" className="gap-1"><AlertTriangle className="size-3" /> Skipped</Badge>;
  }

  return null;
}
