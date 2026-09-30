import { formatNumber } from '@sfa/shared';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { AlertTriangle, ArrowLeft, Check, MapPin, MapPinCheck, Navigation, Phone, Truck, Warehouse, X } from 'lucide-react';
import * as React from 'react';
import { useNavigate, useParams } from 'react-router-dom';
import { toast } from 'sonner';
import { Badge, Button, Card, CardContent, ErrorState, Field, Input, LoadingBlock, PageHeader, Select } from '@/components/ui';
import {
  Dialog, DialogBody, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle,
} from '@/components/ui/dialog';
import { DeliveryPhotoCapture, type CapturedPhoto } from '@/components/driver/DeliveryPhotoCapture';
import { SignatureCanvas } from '@/components/driver/SignatureCanvas';
import { DeliveryRouteMap } from '@/components/vehiclePlans/DeliveryRouteMap';
import { useExceptionEvidenceUpload } from '@/hooks/useExceptionEvidenceUpload';
import { type DeliveryItemPayload, type EvidenceItemInput, usePodDeliveryWorkflow } from '@/hooks/usePodDeliveryWorkflow';
import { apiPost, apiGet, parseApiError } from '@/lib/api';
import { normalizeDriverTripDetail, type LegacyDriverTripDetail } from '@/lib/legacyContract';
import { buildTelHref } from '@/lib/callLink';
import { FAILURE_REASONS, reasonLabel } from '@/lib/deliveryReasons';
import { buildGoogleMapsNavUrl } from '@/lib/googleMapsNav';
import { clearPodRecovery, loadPodRecovery, type PodRecoveryRecord } from '@/lib/podRecovery';
import type { DeliveryActionResult, DriverTripOrder, DriverTripOrderItem, DriverTripStop } from '@/types/driverPortal';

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

/**
 * Vehicle Planning Phase 7D — one order_item's quantity-entry state inside
 * the Delivered dialog. `deliveringNow`/`notAccepted` are raw controlled-
 * input strings (never parsed until submit/validation time) so a driver
 * can freely clear/retype a field without fighting a half-typed number.
 *
 * Vehicle Planning Phase 7E3F — `thisTripPlannedQty`/`thisTripDeliveredQty`/
 * `thisTripRejectedQty`/`thisTripRemainingQty` are the additive, this-
 * plan-only figures; `effectiveRemainingQty = min(remainingQty,
 * thisTripRemainingQty)` is what the input max/default and the "anything
 * left to action" checks use from here on — never `remainingQty` alone —
 * since once closures exist (Phase 7E4) the global figure can be smaller
 * than the trip figure too. The backend independently re-validates both
 * caps regardless of what this client computes.
 */
interface ItemFormState {
  orderItemId: string;
  productName: string;
  sku: string;
  unit: string;
  orderedQty: number;
  cumulativeDeliveredQty: number;
  /** Server-authoritative — never recomputed from orderedQty alone. */
  remainingQty: number;
  thisTripPlannedQty: number;
  thisTripDeliveredQty: number;
  thisTripRejectedQty: number;
  thisTripRemainingQty: number;
  /** min(remainingQty, thisTripRemainingQty) — the actual client-side ceiling. */
  effectiveRemainingQty: number;
  deliveringNow: string;
  notAccepted: string;
  reason: string;
}

/** Fresh attempt defaults (section 3): full remaining delivered, nothing rejected — preserves the fast full-delivery workflow. */
function buildInitialItemForms(items: DriverTripOrderItem[]): ItemFormState[] {
  return items.map((item) => {
    const effectiveRemainingQty = Math.min(item.remainingQty, item.thisTripRemainingQty);

    return {
      orderItemId: item.orderItemId,
      productName: item.productName,
      sku: item.sku,
      unit: item.unit,
      orderedQty: item.quantity,
      cumulativeDeliveredQty: item.cumulativeDeliveredQty,
      remainingQty: item.remainingQty,
      thisTripPlannedQty: item.thisTripPlannedQty,
      thisTripDeliveredQty: item.thisTripDeliveredQty,
      thisTripRejectedQty: item.thisTripRejectedQty,
      thisTripRemainingQty: item.thisTripRemainingQty,
      effectiveRemainingQty,
      deliveringNow: effectiveRemainingQty > 0 ? trimQtyDisplay(effectiveRemainingQty) : '0',
      notAccepted: '0',
      reason: '',
    };
  });
}

/** Whole numbers render without a trailing ".000" — fractional quantities keep exactly the precision they need. */
function trimQtyDisplay(value: number): string {
  return Number.isInteger(value) ? String(value) : String(Math.round(value * 1000) / 1000);
}

function parseQty(raw: string): number {
  const n = Number(raw);

  return Number.isFinite(n) ? n : NaN;
}

/** Canonical numeric string for the request payload/idempotency fingerprint — never the raw, possibly "04"/"4.0"-shaped user input. */
function normalizeQty(raw: string): string {
  const n = parseQty(raw);

  return String(Number.isFinite(n) && n > 0 ? n : 0);
}

const QTY_EPSILON = 1e-6;

/**
 * One item row's validation error, or null. Items with nothing left to
 * action (effectiveRemainingQty <= 0 — whether because globally resolved,
 * this trip's own planned load is exhausted, or the item was never planned
 * for this trip at all) are never validated — they have no inputs.
 */
function validateItemForm(item: ItemFormState): string | null {
  if (item.effectiveRemainingQty <= 0) return null;

  const delivering = parseQty(item.deliveringNow);
  const notAccepted = parseQty(item.notAccepted);

  if (!Number.isFinite(delivering) || delivering < 0) return 'Enter a valid quantity.';
  if (!Number.isFinite(notAccepted) || notAccepted < 0) return 'Enter a valid quantity.';
  if (delivering + notAccepted > item.effectiveRemainingQty + QTY_EPSILON) {
    return `Delivering + not accepted cannot exceed remaining (${trimQtyDisplay(item.effectiveRemainingQty)}).`;
  }
  if (notAccepted > QTY_EPSILON && item.reason.trim() === '') {
    return 'A reason is required when quantity is not accepted.';
  }

  return null;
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
            <OrderDeliveryRow key={order.orderId} planId={planId} order={order} onActionSuccess={onActionSuccess} />
          ))}
        </div>
      </CardContent>
    </Card>
  );
}

function OrderDeliveryRow({ planId, order, onActionSuccess }: { planId: string; order: DriverTripOrder; onActionSuccess: () => Promise<void> }) {
  const [deliverOpen, setDeliverOpen] = React.useState(false);
  const [reasonOpen, setReasonOpen] = React.useState<'FAILED' | 'SKIPPED' | null>(null);
  const [recipientName, setRecipientName] = React.useState('');
  const [notes, setNotes] = React.useState('');
  const [reason, setReason] = React.useState('');

  // ---- Phase 7D — quantity-level partial delivery state ----
  const [itemForms, setItemForms] = React.useState<ItemFormState[]>(() => buildInitialItemForms(order.items));
  // Captured at submit time, read once the attempt completes — the hook
  // itself only reports the ORDER's overall deliveryProgress (which can
  // still read PARTIAL even when THIS specific attempt delivered zero, if
  // an earlier attempt already delivered something) — the success message
  // needs to know what THIS attempt itself did, not just where the order
  // ended up.
  const lastAttemptZeroRef = React.useRef(false);

  // ---- Phase 6E2 — Proof of Delivery capture state ----
  const [photos, setPhotos] = React.useState<CapturedPhoto[]>([]);
  const [signatureBlob, setSignatureBlob] = React.useState<Blob | null>(null);
  const [signatureResetKey, setSignatureResetKey] = React.useState(0);
  const [photoException, setPhotoException] = React.useState(false);
  const [photoExceptionReason, setPhotoExceptionReason] = React.useState('');
  const [signatureException, setSignatureException] = React.useState(false);
  const [signatureExceptionReason, setSignatureExceptionReason] = React.useState('');
  const [recoveryBanner, setRecoveryBanner] = React.useState<PodRecoveryRecord | null>(null);
  const [exceptionPhoto, setExceptionPhoto] = React.useState<CapturedPhoto[]>([]);

  const pod = usePodDeliveryWorkflow(planId, order.orderId, onActionSuccess);
  const exceptionUpload = useExceptionEvidenceUpload(planId, order.orderId);

  // Vehicle Planning Phase 6E2 — session-scoped recovery: a refresh/
  // navigate-away after Delivered succeeded but before POD finished is
  // discovered here, cross-checked against the order's OWN authoritative
  // status (never trusted from storage alone) before being surfaced.
  React.useEffect(() => {
    const record = loadPodRecovery(order.orderId);
    if (record && record.eventType === 'DELIVERED' && order.status === 'DELIVERED') {
      setRecoveryBanner(record);
    } else if (record) {
      clearPodRecovery(order.orderId);
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [order.orderId, order.status]);

  // Auto-close only once POD is genuinely no longer pending — never before.
  React.useEffect(() => {
    if (pod.phase === 'completed') {
      // Vehicle Planning Phase 7D (section 11) — the exact three messages,
      // keyed off what THIS attempt itself submitted (lastAttemptZeroRef)
      // and where the order actually ended up (pod.deliveryProgress, from
      // the server response — never invented client-side).
      const message = lastAttemptZeroRef.current
        ? 'Delivery attempt recorded. No goods were marked delivered.'
        : pod.deliveryProgress === 'FULL'
          ? 'Delivery completed.'
          : 'Partial delivery recorded. Remaining quantity is still pending.';
      toast.success(message);
      setDeliverOpen(false);
      resetDeliverForm();
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [pod.phase]);

  const reasonKeyRef = React.useRef<string | null>(null);

  const canDeliver = order.allowedActions.includes('DELIVERED');
  const canFail = order.allowedActions.includes('FAILED');
  const canSkip = order.allowedActions.includes('SKIPPED');
  const anyActionAvailable = canDeliver || canFail || canSkip;

  const recordException = useMutation({
    mutationFn: () => {
      const action = reasonOpen === 'FAILED' ? 'failed' : 'skipped';

      return apiPost<DeliveryActionResult>(`/driver/vehicle-plans/${planId}/orders/${order.orderId}/${action}`, {
        idempotencyKey: reasonKeyRef.current,
        reason: reason || null,
        notes: notes.trim() || null,
      });
    },
    onSuccess: async (result) => {
      reasonKeyRef.current = null;
      toast.success(reasonOpen === 'FAILED' ? `${order.orderNumber} marked failed.` : `${order.orderNumber} skipped.`);

      // Vehicle Planning Phase 6E2 (Section 7) — an optional exception
      // photo, staged/finalized against the EXACT eventId this response
      // just returned. failOrder()/skipOrder() never return a null
      // eventId (see useExceptionEvidenceUpload's own doc comment), so
      // there is nothing to resolve here — only ever this exact id.
      const photo = exceptionPhoto[0];
      if (photo && result.eventId) {
        await exceptionUpload.upload(result.eventId, photo.file, photo.file.name || 'exception.jpg');
      }

      setReasonOpen(null);
      setReason('');
      setNotes('');
      setExceptionPhoto([]);
      exceptionUpload.reset();
      await onActionSuccess();
    },
    onError: (error) => toast.error(parseApiError(error).message),
  });

  function resetDeliverForm() {
    setRecipientName('');
    setNotes('');
    setPhotos([]);
    setSignatureBlob(null);
    setPhotoException(false);
    setPhotoExceptionReason('');
    setSignatureException(false);
    setSignatureExceptionReason('');
    setSignatureResetKey((k) => k + 1);
    // Rebuilt from the CURRENT order.items every time — after a partial
    // delivery, onActionSuccess() has already refetched the plan detail,
    // so order.items carries the server-authoritative post-attempt
    // remainingQty (section 4: never stale frontend state).
    setItemForms(buildInitialItemForms(order.items));
    pod.reset();
  }

  function openDeliver() {
    resetDeliverForm();
    setDeliverOpen(true);
  }

  function openRecoveredPod() {
    if (!recoveryBanner) return;
    resetDeliverForm();
    pod.resumeFromRecovery(recoveryBanner.eventId);
    setDeliverOpen(true);
    setRecoveryBanner(null);
  }

  function openReason(mode: 'FAILED' | 'SKIPPED') {
    reasonKeyRef.current = newIdempotencyKey();
    setReason('');
    setNotes('');
    setExceptionPhoto([]);
    exceptionUpload.reset();
    setReasonOpen(mode);
  }

  const photoOk = photos.length > 0 || (photoException && photoExceptionReason.trim() !== '');
  const signatureOk = signatureBlob !== null || (signatureException && signatureExceptionReason.trim() !== '');
  const podBusy = pod.phase === 'delivering' || pod.phase === 'attaching_evidence';

  // ---- Phase 7D/7E3F — per-item quantity derivation (section 2/4/6/14) ----
  // Items with nothing left to action this trip (effectiveRemainingQty <=
  // 0 — globally resolved, this-trip capacity exhausted, or never planned
  // for this trip) are excluded from editing, validation, totals, and the
  // submitted payload entirely.
  const editableItems = itemForms.filter((i) => i.effectiveRemainingQty > 0);
  const itemErrors = editableItems.map((i) => validateItemForm(i));
  const hasItemErrors = itemErrors.some((e) => e !== null);

  const totalDeliveringNow = editableItems.reduce((sum, i) => sum + (parseQty(i.deliveringNow) || 0), 0);
  const totalNotAccepted = editableItems.reduce((sum, i) => sum + (parseQty(i.notAccepted) || 0), 0);
  const totalRemainingAfter = editableItems.reduce(
    (sum, i) => sum + Math.max(0, i.effectiveRemainingQty - (parseQty(i.deliveringNow) || 0)), 0,
  );

  // Only items where the driver actually recorded an outcome this attempt
  // are submitted — an item left at 0/0 (still remaining, untouched) is
  // simply omitted, not sent as a meaningless zero row (the backend itself
  // rejects an included item with both quantities at 0).
  const itemsToSubmit = editableItems.filter(
    (i) => (parseQty(i.deliveringNow) || 0) > QTY_EPSILON || (parseQty(i.notAccepted) || 0) > QTY_EPSILON,
  );
  // Section 14 — an all-zero request records no meaningful attempt at all
  // and must be blocked before it ever reaches the server.
  const isAllZero = itemsToSubmit.length === 0;

  const outcomeKind: 'full' | 'partial' | 'failed' =
    totalDeliveringNow <= QTY_EPSILON ? 'failed' : totalRemainingAfter <= QTY_EPSILON ? 'full' : 'partial';

  const canConfirmDeliver = photoOk && signatureOk && !podBusy && !hasItemErrors && !isAllZero;

  function updateItem(orderItemId: string, patch: Partial<ItemFormState>) {
    setItemForms((prev) => prev.map((i) => (i.orderItemId === orderItemId ? { ...i, ...patch } : i)));
  }

  async function handleConfirmDelivery() {
    const evidence: EvidenceItemInput[] = [
      ...photos.map((p) => ({ localId: p.id, evidenceType: 'DELIVERY_PHOTO' as const, file: p.file, filename: p.file.name || 'photo.jpg' })),
      ...(signatureBlob ? [{ localId: 'signature', evidenceType: 'SIGNATURE' as const, file: signatureBlob, filename: 'signature.png' }] : []),
    ];

    // Vehicle Planning Phase 7D — frozen HERE, once, at the moment the
    // driver confirms. usePodDeliveryWorkflow freezes this exact array in
    // its own lastPayloadRef for any retry — it is never recomputed from
    // (possibly since-changed) dialog state on a retry.
    const itemsPayload: DeliveryItemPayload[] = itemsToSubmit.map((i) => ({
      orderItemId: i.orderItemId,
      deliveredQty: normalizeQty(i.deliveringNow),
      rejectedQty: normalizeQty(i.notAccepted),
      reason: (parseQty(i.notAccepted) || 0) > QTY_EPSILON ? i.reason.trim() : null,
    }));
    lastAttemptZeroRef.current = outcomeKind === 'failed';

    // Vehicle Planning Phase 6E3A — sent as structured fields, never folded
    // into `notes` (that magic-string convention is retired; `notes` now
    // carries only the Driver's own free-text delivery notes).
    await pod.confirmDelivery({
      recipientName: recipientName.trim() || null,
      notes: notes.trim() || null,
      exceptions: {
        photoExceptionFlag: photoException,
        photoExceptionReason: photoException ? photoExceptionReason.trim() : null,
        signatureExceptionFlag: signatureException,
        signatureExceptionReason: signatureException ? signatureExceptionReason.trim() : null,
      },
      evidence,
      items: itemsPayload,
    });
  }

  return (
    <div className="space-y-2">
      <div className="flex items-start justify-between gap-2">
        <div className="text-sm">
          <p className="font-medium">{order.orderNumber}</p>
          <ul className="mt-0.5 space-y-0.5 text-xs text-muted-foreground">
            {order.items.map((item, index) => (
              <li key={index}>{item.productName} — {formatNumber(item.quantity)} {item.unit}</li>
            ))}
          </ul>
        </div>
        <OrderStatusBadge order={order} />
      </div>

      {recoveryBanner && (
        <div className="flex items-center justify-between gap-2 rounded-md border border-amber-300 bg-amber-50 p-2 text-xs text-amber-900 dark:border-amber-800 dark:bg-amber-950 dark:text-amber-200">
          <span>Delivery recorded — proof of delivery still pending.</span>
          <Button size="sm" variant="outline" onClick={openRecoveredPod}>Finish POD</Button>
        </div>
      )}

      {anyActionAvailable && (
        <div className="grid grid-cols-3 gap-1.5">
          <Button size="sm" variant="outline" disabled={!canDeliver} onClick={openDeliver}>
            <Check className="size-3.5" /> Delivered
          </Button>
          <Button size="sm" variant="outline" disabled={!canFail} onClick={() => openReason('FAILED')}>
            <X className="size-3.5" /> Failed
          </Button>
          <Button size="sm" variant="outline" disabled={!canSkip} onClick={() => openReason('SKIPPED')}>
            Skip
          </Button>
        </div>
      )}

      {/* ---- Delivered confirmation + Proof of Delivery capture ---- */}
      <Dialog open={deliverOpen} onOpenChange={(open) => { if (!podBusy) setDeliverOpen(open); }}>
        <DialogContent size="sm">
          <DialogHeader>
            <DialogTitle>Mark {order.orderNumber} delivered?</DialogTitle>
            <DialogDescription>Record exactly what was delivered and what was not accepted. This cannot be undone from here.</DialogDescription>
          </DialogHeader>
          <DialogBody className="space-y-4">
            <div className="space-y-3">
              {itemForms.map((item, index) => (
                <ItemQuantityCard
                  key={item.orderItemId}
                  item={item}
                  error={item.effectiveRemainingQty > 0 ? itemErrors[editableItems.findIndex((e) => e.orderItemId === item.orderItemId)] ?? null : null}
                  disabled={podBusy}
                  onChange={(patch) => updateItem(item.orderItemId, patch)}
                  inputIdPrefix={`item-${order.orderId}-${index}`}
                />
              ))}
            </div>

            <DeliverySummary
              totalItems={editableItems.length}
              deliveringNow={totalDeliveringNow}
              notAccepted={totalNotAccepted}
              remainingAfter={totalRemainingAfter}
              outcomeKind={outcomeKind}
            />

            <Field label="Recipient name (optional)" htmlFor={`recipient-${order.orderId}`}>
              <Input id={`recipient-${order.orderId}`} value={recipientName} onChange={(e) => setRecipientName(e.target.value)} disabled={podBusy} />
            </Field>

            <div className="space-y-2 border-t border-border pt-3">
              <p className="text-sm font-medium">Delivery photo</p>
              <DeliveryPhotoCapture
                photos={photos}
                onChange={setPhotos}
                max={MAX_DELIVERY_PHOTOS}
                disabled={podBusy || photoException}
                label="Delivery photo"
                uploadStatus={Object.fromEntries(
                  photos.map((p) => [p.id, pod.items[p.id]?.status === 'attached' ? 'staged'
                    : pod.items[p.id]?.status === 'error' ? 'error'
                      : pod.items[p.id]?.status ? 'uploading' : 'idle']),
                )}
                uploadError={Object.fromEntries(photos.filter((p) => pod.items[p.id]?.error).map((p) => [p.id, pod.items[p.id]!.error!]))}
              />
              <label className="flex items-center gap-2 text-xs text-muted-foreground">
                <input
                  type="checkbox"
                  className="size-4 accent-primary"
                  checked={photoException}
                  disabled={podBusy}
                  onChange={(e) => { setPhotoException(e.target.checked); if (e.target.checked) setPhotos([]); }}
                />
                I could not capture a delivery photo
              </label>
              {photoException && (
                <Field label="Reason (required)" htmlFor={`photo-exception-${order.orderId}`}>
                  <Input
                    id={`photo-exception-${order.orderId}`} value={photoExceptionReason}
                    onChange={(e) => setPhotoExceptionReason(e.target.value)} disabled={podBusy}
                  />
                </Field>
              )}
            </div>

            <div className="space-y-2 border-t border-border pt-3">
              <p className="text-sm font-medium">Recipient signature</p>
              {!signatureException && (
                <>
                  <p className="text-xs text-muted-foreground">{SIGNATURE_ACKNOWLEDGEMENT_APPROVED}</p>
                  <SignatureCanvas onChange={setSignatureBlob} disabled={podBusy} resetKey={signatureResetKey} />
                </>
              )}
              <label className="flex items-center gap-2 text-xs text-muted-foreground">
                <input
                  type="checkbox"
                  className="size-4 accent-primary"
                  checked={signatureException}
                  disabled={podBusy}
                  onChange={(e) => { setSignatureException(e.target.checked); if (e.target.checked) setSignatureBlob(null); }}
                />
                Recipient unable to sign
              </label>
              {signatureException && (
                <Field label="Reason (required)" htmlFor={`signature-exception-${order.orderId}`}>
                  <Input
                    id={`signature-exception-${order.orderId}`} value={signatureExceptionReason}
                    onChange={(e) => setSignatureExceptionReason(e.target.value)} disabled={podBusy}
                  />
                </Field>
              )}
            </div>

            <Field label="Notes (optional)" htmlFor={`deliver-notes-${order.orderId}`}>
              <textarea
                id={`deliver-notes-${order.orderId}`} rows={2} value={notes} onChange={(e) => setNotes(e.target.value)}
                disabled={podBusy}
                className="flex w-full rounded-md border border-input bg-background px-3 py-2 text-sm shadow-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
              />
            </Field>

            {/* Vehicle Planning Phase 7D (section 7) — exact confirmation
                wording, reflecting the actual quantities about to be sent. */}
            <p className="rounded-md border border-border bg-muted/40 p-2 text-xs text-muted-foreground">
              {outcomeKind === 'full'
                ? 'Confirm delivery? All remaining quantities will be marked as delivered.'
                : outcomeKind === 'partial'
                  ? 'Confirm partial delivery? The accepted quantities will be recorded and any unaccepted quantity will remain pending for future delivery.'
                  : 'Confirm failed delivery attempt? No goods will be marked delivered. The rejected quantities and reasons will be recorded.'}
            </p>

            {pod.phase === 'delivering' && <p className="text-xs text-muted-foreground">Recording delivery…</p>}
            {pod.phase === 'attaching_evidence' && <p className="text-xs text-muted-foreground">Attaching delivery evidence…</p>}
            {pod.phase === 'delivery_ambiguous' && (
              <div className="rounded-md border border-amber-300 bg-amber-50 p-2 text-xs text-amber-900 dark:border-amber-800 dark:bg-amber-950 dark:text-amber-200">
                <p>{pod.errorMessage}</p>
                <Button size="sm" variant="outline" className="mt-2" onClick={() => void pod.retryDeliver()}>Retry</Button>
              </div>
            )}
            {pod.phase === 'delivery_failed' && (
              <div className="rounded-md border border-destructive/40 bg-destructive/10 p-2 text-xs text-destructive">
                <p>{pod.errorMessage}</p>
                <Button size="sm" variant="outline" className="mt-2" onClick={() => void pod.retryDeliver()}>Retry</Button>
              </div>
            )}
            {pod.phase === 'pod_pending' && (
              <div className="rounded-md border border-amber-300 bg-amber-50 p-2 text-xs text-amber-900 dark:border-amber-800 dark:bg-amber-950 dark:text-amber-200">
                <p className="font-medium">Delivery recorded — POD pending</p>
                <p className="mt-0.5">{pod.errorMessage}</p>
                <Button size="sm" variant="outline" className="mt-2" onClick={() => void pod.retryPod()}>Retry POD</Button>
              </div>
            )}
          </DialogBody>
          <DialogFooter>
            {pod.phase === 'pod_pending' ? (
              <Button variant="outline" onClick={() => setDeliverOpen(false)}>Close (finish later)</Button>
            ) : (
              <>
                <Button variant="outline" onClick={() => setDeliverOpen(false)} disabled={podBusy}>Cancel</Button>
                <Button loading={podBusy} disabled={!canConfirmDeliver} onClick={() => void handleConfirmDelivery()}>Confirm Delivery</Button>
              </>
            )}
          </DialogFooter>
        </DialogContent>
      </Dialog>

      {/* ---- Failed / Skipped ---- */}
      <Dialog open={reasonOpen !== null} onOpenChange={(open) => { if (!recordException.isPending && exceptionUpload.status !== 'uploading' && !open) setReasonOpen(null); }}>
        <DialogContent size="sm">
          <DialogHeader>
            <DialogTitle>{reasonOpen === 'FAILED' ? `Mark ${order.orderNumber} failed?` : `Skip ${order.orderNumber}?`}</DialogTitle>
            <DialogDescription>
              {reasonOpen === 'FAILED'
                ? 'This records a failed delivery attempt. The order is not cancelled — the office will follow up.'
                : 'This records that you skipped this order for now. The order is not cancelled — the office will follow up.'}
            </DialogDescription>
          </DialogHeader>
          <DialogBody className="space-y-3">
            <Field
              label={reasonOpen === 'FAILED' ? 'Reason *' : 'Reason (optional)'}
              htmlFor={`reason-${order.orderId}`}
            >
              <Select id={`reason-${order.orderId}`} value={reason} onChange={(e) => setReason(e.target.value)}>
                <option value="">{reasonOpen === 'FAILED' ? 'Select a reason…' : 'No reason given'}</option>
                {FAILURE_REASONS.map((r) => (
                  <option key={r.value} value={r.value}>{r.label}</option>
                ))}
              </Select>
            </Field>
            <Field label="Notes (optional)" htmlFor={`reason-notes-${order.orderId}`}>
              <textarea
                id={`reason-notes-${order.orderId}`} rows={2} value={notes} onChange={(e) => setNotes(e.target.value)}
                className="flex w-full rounded-md border border-input bg-background px-3 py-2 text-sm shadow-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
              />
            </Field>
            <div className="space-y-2 border-t border-border pt-3">
              <p className="text-sm font-medium">Photo (optional)</p>
              <DeliveryPhotoCapture
                photos={exceptionPhoto}
                onChange={setExceptionPhoto}
                max={1}
                disabled={recordException.isPending || exceptionUpload.status === 'uploading'}
                label="Exception photo"
              />
              {exceptionUpload.status === 'error' && (
                <p className="text-xs font-medium text-destructive">{exceptionUpload.error} — the {reasonOpen === 'FAILED' ? 'failed' : 'skipped'} status was still recorded.</p>
              )}
            </div>
          </DialogBody>
          <DialogFooter>
            <Button variant="outline" onClick={() => setReasonOpen(null)} disabled={recordException.isPending}>Cancel</Button>
            <Button
              variant={reasonOpen === 'FAILED' ? 'destructive' : 'default'}
              loading={recordException.isPending || exceptionUpload.status === 'uploading'}
              disabled={reasonOpen === 'FAILED' && reason === ''}
              onClick={() => recordException.mutate()}
            >
              {reasonOpen === 'FAILED' ? 'Confirm Failed' : 'Confirm Skip'}
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </div>
  );
}

/**
 * Vehicle Planning Phase 7D — one order_item's quantity entry, mobile-
 * first (section 13): stacked card, large inputs, numeric keyboard
 * (inputMode="decimal"), reason field directly below its own item, no
 * horizontal overflow (grid-cols-2 for the two number inputs, full-width
 * below it).
 */
function ItemQuantityCard({
  item, error, disabled, onChange, inputIdPrefix,
}: {
  item: ItemFormState;
  error: string | null;
  disabled: boolean;
  onChange: (patch: Partial<ItemFormState>) => void;
  inputIdPrefix: string;
}) {
  // Vehicle Planning Phase 7E3F — an item genuinely never planned for THIS
  // trip (omitted from a re-plan snapshot) is a distinct state from one
  // that simply has nothing left to action — same "no inputs" treatment,
  // different label, so the driver isn't told something is "delivered"
  // that was never assigned to them this trip at all.
  const isNotPlannedThisTrip = item.thisTripPlannedQty <= 0;
  const isDone = item.effectiveRemainingQty <= 0;
  const notAcceptedQty = parseQty(item.notAccepted) || 0;

  // Only shown when it actually differs from the common first-time case
  // (trip planned == original ordered qty, no trip progress yet) — avoids
  // clutter for the overwhelming majority of deliveries.
  const showTripBreakdown = !isNotPlannedThisTrip
    && (item.thisTripPlannedQty !== item.orderedQty || item.thisTripDeliveredQty > 0 || item.thisTripRejectedQty > 0);

  return (
    <div className={`rounded-md border p-3 text-sm ${error ? 'border-destructive/50' : 'border-border'}`}>
      <div className="flex items-start justify-between gap-2">
        <div className="min-w-0">
          <p className="truncate font-medium">{item.productName}</p>
          {item.sku && <p className="font-mono text-xs text-muted-foreground">{item.sku}</p>}
        </div>
        {isNotPlannedThisTrip
          ? <Badge tone="neutral" className="shrink-0">Not planned for this trip</Badge>
          : isDone && <Badge tone="success" className="shrink-0">Fully delivered</Badge>}
      </div>

      <div className="mt-1.5 flex flex-wrap gap-x-3 gap-y-0.5 text-xs text-muted-foreground">
        <span>Ordered: {trimQtyDisplay(item.orderedQty)} {item.unit}</span>
        {item.cumulativeDeliveredQty > 0 && <span>Previously delivered: {trimQtyDisplay(item.cumulativeDeliveredQty)}</span>}
        <span className="font-medium text-foreground">Remaining: {trimQtyDisplay(item.remainingQty)}</span>
      </div>

      {showTripBreakdown && (
        <div className="mt-1 flex flex-wrap gap-x-3 gap-y-0.5 text-xs text-muted-foreground">
          <span>This trip: {trimQtyDisplay(item.thisTripPlannedQty)}</span>
          {item.thisTripDeliveredQty > 0 && <span>Delivered this trip: {trimQtyDisplay(item.thisTripDeliveredQty)}</span>}
          {item.thisTripRejectedQty > 0 && <span>Rejected this trip: {trimQtyDisplay(item.thisTripRejectedQty)}</span>}
          <span className="font-medium text-foreground">Remaining this trip: {trimQtyDisplay(item.thisTripRemainingQty)}</span>
        </div>
      )}

      {!isDone && !isNotPlannedThisTrip && (
        <>
          <div className="mt-2 grid grid-cols-2 gap-2">
            <Field label="Deliver now" htmlFor={`${inputIdPrefix}-deliver`}>
              <Input
                id={`${inputIdPrefix}-deliver`}
                type="number" inputMode="decimal" min={0} max={item.effectiveRemainingQty} step="any"
                value={item.deliveringNow}
                onChange={(e) => onChange({ deliveringNow: e.target.value })}
                disabled={disabled}
                aria-invalid={error !== null}
              />
            </Field>
            <Field label="Not accepted this attempt" htmlFor={`${inputIdPrefix}-reject`}>
              <Input
                id={`${inputIdPrefix}-reject`}
                type="number" inputMode="decimal" min={0} max={item.effectiveRemainingQty} step="any"
                value={item.notAccepted}
                onChange={(e) => onChange({ notAccepted: e.target.value })}
                disabled={disabled}
                aria-invalid={error !== null}
              />
            </Field>
          </div>

          {notAcceptedQty > QTY_EPSILON && (
            <Field label="Reason not accepted (required)" htmlFor={`${inputIdPrefix}-reason`} className="mt-2">
              <Input
                id={`${inputIdPrefix}-reason`}
                value={item.reason}
                onChange={(e) => onChange({ reason: e.target.value })}
                disabled={disabled}
                placeholder="Why wasn't this accepted?"
                aria-invalid={error !== null}
              />
            </Field>
          )}

          {error && <p className="mt-1.5 text-xs font-medium text-destructive">{error}</p>}
        </>
      )}
    </div>
  );
}

/** Vehicle Planning Phase 7D (section 6) — the pre-confirmation summary, classified full/partial/failed. */
function DeliverySummary({
  totalItems, deliveringNow, notAccepted, remainingAfter, outcomeKind,
}: {
  totalItems: number;
  deliveringNow: number;
  notAccepted: number;
  remainingAfter: number;
  outcomeKind: 'full' | 'partial' | 'failed';
}) {
  const label = outcomeKind === 'full' ? 'Full delivery'
    : outcomeKind === 'partial' ? 'Partial delivery'
      : 'Delivery attempt failed / no goods accepted';
  const tone = outcomeKind === 'full' ? 'success' : outcomeKind === 'partial' ? 'warning' : 'danger';

  return (
    <div className="rounded-md border border-border bg-muted/30 p-3 text-xs">
      <Badge tone={tone}>{label}</Badge>
      <dl className="mt-2 grid grid-cols-2 gap-x-3 gap-y-1 text-muted-foreground">
        <dt>Total items</dt><dd className="text-right text-foreground">{totalItems}</dd>
        <dt>Delivering now</dt><dd className="text-right text-foreground">{trimQtyDisplay(deliveringNow)}</dd>
        <dt>Not accepted this attempt</dt><dd className="text-right text-foreground">{trimQtyDisplay(notAccepted)}</dd>
        <dt>Remaining after this attempt</dt><dd className="text-right text-foreground">{trimQtyDisplay(remainingAfter)}</dd>
      </dl>
    </div>
  );
}

function OrderStatusBadge({ order }: { order: DriverTripOrder }) {
  if (order.status === 'DELIVERED') {
    return <Badge tone="success" className="gap-1"><Check className="size-3" /> Delivered</Badge>;
  }
  if (order.status === 'CANCELLED' || order.status === 'REJECTED') {
    return <Badge tone="neutral">{ORDER_STATUS_LABELS[order.status]}</Badge>;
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
