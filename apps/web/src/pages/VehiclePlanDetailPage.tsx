import { formatCurrency, formatNumber } from '@sfa/shared';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { AlertTriangle, ArrowDown, ArrowLeft, ArrowUp, ExternalLink, Pencil, Plus, Trash2 } from 'lucide-react';
import * as React from 'react';
import { useNavigate, useParams } from 'react-router-dom';
import { toast } from 'sonner';
import { ConfirmDialog, ResourceForm, type FormFieldConfig } from '@/components/forms/ResourceForm';
import { CapacityRow } from '@/components/vehiclePlans/CapacityRow';
import { CompletedPlanSummary } from '@/components/vehiclePlans/CompletedPlanSummary';
import { CompletePlanDialog } from '@/components/vehiclePlans/CompletePlanDialog';
import { DeliveryEventHistory } from '@/components/vehiclePlans/DeliveryEventHistory';
import { DeliveryProgressSummary } from '@/components/vehiclePlans/DeliveryProgressSummary';
import { DeliveryRouteSection } from '@/components/vehiclePlans/DeliveryRouteSection';
import { EligibleOrdersPicker } from '@/components/vehiclePlans/EligibleOrdersPicker';
import { ageText, BypassWarning, LoadingCheckCard, loadingQueryKey, useLoadingState } from '@/components/vehiclePlans/LoadingCheckSection';
import { PodEvidenceViewer, PodStatusBadge } from '@/components/vehiclePlans/PodEvidenceViewer';
import { formatUtcAsIst, TripStockReconciliationSection } from '@/components/vehiclePlans/TripStockReconciliationSection';
import {
  Badge, Button, Card, CardContent, CardHeader, CardTitle, Column, DataTable, EmptyState,
  ErrorState, LoadingBlock, PageHeader, StatCard,
} from '@/components/ui';
import {
  Dialog, DialogBody, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle,
} from '@/components/ui/dialog';
import { useT } from '@/i18n';
import { apiGet, apiPatch, apiPost, apiDelete, parseApiError } from '@/lib/api';
import { reasonLabel } from '@/lib/deliveryReasons';
import type { DriverOption } from '@/types/drivers';
import type { GodownOption } from '@/types/godowns';
import type { EligibleOrder, VehicleOption, VehiclePlanDetail, VehiclePlanOrder } from '@/types/vehiclePlans';

/**
 * Vehicle Plan detail — Vehicle Planning Phase 3.
 *
 * Every total/capacity figure here comes from GET /vehicle-plans/{id}'s own
 * summary/capacity/productLoadingSummary — never recomputed client-side,
 * unlike VehiclePlanCreatePage's necessarily-client-side preview before a
 * plan exists at all.
 *
 * Vehicle Planning Phase 4 adds one further action: Dispatch, shown only for
 * a PLANNED plan. It moves every active member order PACKED -> DISPATCHED
 * via the backend's all-or-nothing VehiclePlanService::dispatchPlan() and
 * nothing else.
 *
 * Vehicle Planning Phase 6D2 adds Complete Plan, shown only for a
 * DISPATCHED plan (see CompletePlanDialog) — an explicit trip-closure
 * action via the existing, unmodified POST /vehicle-plans/{id}/complete.
 * A COMPLETED plan renders fully read-only (see CompletedPlanSummary):
 * no membership changes, no resequencing, no reassignment, no redispatch,
 * no reopen — the same as CANCELLED. No OUT_FOR_DELIVERY/DELIVERED/POD/
 * manifest action anywhere on this page (out of scope).
 */

const STATUS_TONE: Record<string, 'neutral' | 'warning' | 'success' | 'danger'> = {
  DRAFT: 'neutral',
  PLANNED: 'warning',
  DISPATCHED: 'success',
  COMPLETED: 'success',
  CANCELLED: 'danger',
};

export function VehiclePlanDetailPage() {
  const { id = '' } = useParams();
  const navigate = useNavigate();
  const queryClient = useQueryClient();

  const [editOpen, setEditOpen] = React.useState(false);
  const [addOrdersOpen, setAddOrdersOpen] = React.useState(false);
  const [addSelection, setAddSelection] = React.useState<Map<string, EligibleOrder>>(new Map());
  // P35 — orders the server refused (save or start), listed until the next attempt.
  const [addConflicts, setAddConflicts] = React.useState<string[]>([]);
  const [addRefreshKey, setAddRefreshKey] = React.useState(0);
  const [dispatchConflicts, setDispatchConflicts] = React.useState<string[]>([]);
  const t = useT();
  const [removing, setRemoving] = React.useState<VehiclePlanOrder | null>(null);
  // Vehicle Planning Phase 6E3 — Admin POD review.
  const [podViewerOrder, setPodViewerOrder] = React.useState<VehiclePlanOrder | null>(null);
  const [planConfirmOpen, setPlanConfirmOpen] = React.useState(false);
  const [dispatchConfirmOpen, setDispatchConfirmOpen] = React.useState(false);
  const [reopenConfirmOpen, setReopenConfirmOpen] = React.useState(false);
  const [cancelOpen, setCancelOpen] = React.useState(false);
  const [cancelReason, setCancelReason] = React.useState('');
  const [completePlanOpen, setCompletePlanOpen] = React.useState(false);

  // P28d — one retry key per opening of the dispatch dialog: a resent request is answered, never executed twice.
  const dispatchKeyRef = React.useRef<string>(crypto.randomUUID());

  const detail = useQuery({
    queryKey: ['vehicle-plans', id],
    queryFn: () => apiGet<VehiclePlanDetail>(`/vehicle-plans/${id}`),
  });

  const vehicles = useQuery({
    queryKey: ['vehicles', 'options'],
    queryFn: () => apiGet<VehicleOption[]>('/vehicles/options'),
    enabled: editOpen,
  });

  const drivers = useQuery({
    queryKey: ['drivers', 'options'],
    queryFn: () => apiGet<DriverOption[]>('/drivers/options'),
    enabled: editOpen,
  });

  const godowns = useQuery({
    queryKey: ['godowns', 'options'],
    queryFn: () => apiGet<GodownOption[]>('/godowns/options'),
    enabled: editOpen,
  });

  const invalidate = React.useCallback(async () => {
    await queryClient.invalidateQueries({ queryKey: ['vehicle-plans', id] });
    await queryClient.invalidateQueries({ queryKey: ['vehicle-plans'] });
  }, [queryClient, id]);

  const update = useMutation({
    mutationFn: (data: Record<string, unknown>) => apiPatch(`/vehicle-plans/${id}`, data),
    onSuccess: async () => { toast.success('Plan updated.'); await invalidate(); setEditOpen(false); },
    onError: (error) => toast.error(parseApiError(error).message),
  });

  // P35 — one request for the whole selection: the server adds all of them or none (never a partial add).
  const addOrders = useMutation({
    mutationFn: (orderIds: string[]) => apiPost(`/vehicle-plans/${id}/orders`, { orderIds }),
    onSuccess: async () => {
      toast.success('Orders added.');
      await invalidate();
      setAddOrdersOpen(false);
      setAddSelection(new Map());
      setAddConflicts([]);
    },
    onError: (error) => {
      const parsed = parseApiError(error);
      const conflictIds = parsed.details?.conflictOrderIds ?? [];
      if (conflictIds.length > 0) {
        setAddConflicts(parsed.details?.conflicts ?? []);
        setAddSelection((prev) => new Map([...prev].filter(([orderId]) => !conflictIds.includes(orderId))));
        setAddRefreshKey((k) => k + 1);
      }
      toast.error(conflictIds.length > 0 ? t('vp.conflictTitle') : parsed.message);
    },
  });

  const removeOrder = useMutation({
    mutationFn: (orderId: string) => apiDelete(`/vehicle-plans/${id}/orders/${orderId}`),
    onSuccess: async () => { toast.success('Order removed.'); await invalidate(); setRemoving(null); },
    onError: (error) => { toast.error(parseApiError(error).message); setRemoving(null); },
  });

  const resequence = useMutation({
    mutationFn: (orderIds: string[]) => apiPatch(`/vehicle-plans/${id}/sequence`, { orderIds }),
    onSuccess: () => invalidate(),
    onError: (error) => toast.error(parseApiError(error).message),
  });

  const markPlanned = useMutation({
    mutationFn: () => apiPost(`/vehicle-plans/${id}/plan`),
    onSuccess: async () => { toast.success('Plan marked as PLANNED.'); await invalidate(); setPlanConfirmOpen(false); },
    onError: (error) => { toast.error(parseApiError(error).message); setPlanConfirmOpen(false); },
  });

  // P28d — loading state (null from a backend without loading confirmation: dispatch then works exactly as before).
  const planStatus = detail.data?.status;
  const loading = useLoadingState(id, planStatus === 'PLANNED' || planStatus === 'DISPATCHED' || planStatus === 'COMPLETED');
  const loadingState = loading.data ?? null;

  const dispatch = useMutation({
    mutationFn: (opts: { emergencyBypass?: boolean } = {}) => (loadingState ? apiPost(`/vehicle-plans/${id}/dispatch`, {
      idempotencyKey: dispatchKeyRef.current,
      loadingCheckId: opts.emergencyBypass ? undefined : (loadingState.activeCheck?.id ?? undefined),
      emergencyBypass: opts.emergencyBypass ? true : undefined,
    }) : apiPost(`/vehicle-plans/${id}/dispatch`)),
    onSuccess: async () => {
      toast.success('Vehicle dispatched.');
      await invalidate();
      // Unlike every other vehicle-plan mutation, dispatch also changes the
      // member orders themselves (PACKED -> DISPATCHED) and mints their
      // invoices — an already-open Orders list/Order Detail view reads from
      // the ['orders', ...] cache, which nothing above touches, so it would
      // otherwise keep showing pre-dispatch data until a manual reload.
      await queryClient.invalidateQueries({ queryKey: ['orders'] });
      await queryClient.invalidateQueries({ queryKey: loadingQueryKey(id) });
      setDispatchConfirmOpen(false);
    },
    onError: async (error) => {
      const parsed = parseApiError(error);
      toast.error(parsed.message);
      // P35 — every order that blocks the start is listed on the page until it is resolved.
      setDispatchConflicts(parsed.details?.conflicts ?? []);
      setDispatchConfirmOpen(false);
      await queryClient.invalidateQueries({ queryKey: loadingQueryKey(id) });
    },
  });

  const reopen = useMutation({
    mutationFn: () => apiPost(`/vehicle-plans/${id}/reopen`),
    onSuccess: async () => { toast.success('Plan reopened to DRAFT.'); await invalidate(); setReopenConfirmOpen(false); },
    onError: (error) => { toast.error(parseApiError(error).message); setReopenConfirmOpen(false); },
  });

  const cancel = useMutation({
    mutationFn: (reason: string) => apiPost(`/vehicle-plans/${id}/cancel`, { reason }),
    onSuccess: async () => {
      toast.success('Plan cancelled.');
      await invalidate();
      setCancelOpen(false);
      setCancelReason('');
    },
    onError: (error) => toast.error(parseApiError(error).message),
  });

  if (detail.isLoading) return <LoadingBlock label="Loading vehicle plan…" />;
  if (detail.isError) return <ErrorState message={parseApiError(detail.error).message} />;

  const plan = detail.data;
  if (!plan) return null;

  const isDraft = plan.status === 'DRAFT';
  const isPlanned = plan.status === 'PLANNED';
  const isDispatched = plan.status === 'DISPATCHED';
  const isCompleted = plan.status === 'COMPLETED';
  const canCancel = isDraft || isPlanned;
  // P28d — after the loading gate's go-live, Dispatch needs the current Matched check (or the emergency bypass in force).
  const dispatchBlocked = Boolean(loadingState?.dispatchRequiresCheck && !loadingState.dispatchable && !loadingState.bypass);
  const activeCheck = loadingState?.activeCheck ?? null;
  const checkApplies = Boolean(activeCheck && activeCheck.applies);
  const openDispatch = () => { dispatchKeyRef.current = crypto.randomUUID(); setDispatchConflicts([]); setDispatchConfirmOpen(true); };

  function moveOrder(index: number, direction: -1 | 1) {
    const orderIds = plan!.orders.map((o) => o.orderId);
    const target = index + direction;
    if (target < 0 || target >= orderIds.length) return;
    [orderIds[index], orderIds[target]] = [orderIds[target], orderIds[index]];
    resequence.mutate(orderIds);
  }

  const orderColumns: Column<VehiclePlanOrder>[] = [
    { key: 'seq', header: 'Seq', render: (row) => row.sequence },
    { key: 'orderNo', header: 'Order No', render: (row) => <span className="font-mono text-xs">{row.orderNumber}</span> },
    {
      key: 'previousPlan',
      header: 'Previous Plan',
      // Vehicle Planning Phase 7E3G — same visual pattern already used by
      // EligibleOrdersPicker's own "Previous Plan" column: render only when
      // non-null (a first-time order shows no badge at all, no clutter).
      render: (row) =>
        row.previousPlanNumber ? (
          <Badge tone="warning">{row.previousPlanNumber}</Badge>
        ) : (
          <span className="text-muted-foreground">—</span>
        ),
    },
    { key: 'retailer', header: 'Retailer', render: (row) => row.retailer.name },
    { key: 'route', header: 'Route', render: (row) => row.route?.name ?? <span className="text-muted-foreground">—</span> },
    { key: 'area', header: 'Area', render: (row) => row.area?.name ?? <span className="text-muted-foreground">—</span> },
    {
      key: 'status',
      header: 'Status',
      render: (row) =>
        row.needsReconciliation ? (
          <div className="space-y-0.5">
            <Badge tone="danger" className="gap-1">
              <AlertTriangle className="size-3" /> {row.latestEvent?.type === 'FAILED' ? 'Failed' : 'Skipped'}
            </Badge>
            {row.latestEvent?.reason && <div className="text-xs text-muted-foreground">{reasonLabel(row.latestEvent.reason)}</div>}
            {row.latestEvent?.occurredAt && (
              <div className="text-xs text-muted-foreground">
                {new Date(row.latestEvent.occurredAt).toLocaleString('en-IN', { day: '2-digit', month: 'short', hour: '2-digit', minute: '2-digit' })}
              </div>
            )}
          </div>
        ) : (
          <Badge tone="outline">{row.status.replace(/_/g, ' ')}</Badge>
        ),
    },
    {
      key: 'pod',
      header: 'POD',
      render: (row) =>
        (row.podStatus ?? 'NOT_APPLICABLE') === 'NOT_APPLICABLE' ? (
          <span className="text-xs text-muted-foreground">—</span>
        ) : (
          <button
            type="button"
            className="cursor-pointer"
            aria-label={`View proof of delivery for ${row.orderNumber}`}
            onClick={(e) => { e.stopPropagation(); setPodViewerOrder(row); }}
          >
            <PodStatusBadge status={row.podStatus} />
          </button>
        ),
    },
    { key: 'value', header: 'Value', align: 'right', render: (row) => formatCurrency(row.amount) },
    { key: 'qty', header: 'Qty', align: 'right', render: (row) => formatNumber(row.quantity) },
    { key: 'weight', header: 'Weight', align: 'right', render: (row) => `${formatNumber(row.weightKg, 3)} KG` },
    { key: 'volume', header: 'Volume', align: 'right', render: (row) => `${formatNumber(row.volumeLtr, 3)} L` },
    {
      key: 'openOrder',
      header: '',
      align: 'right',
      render: (row) => (
        <Button
          variant="ghost" size="icon" aria-label={`Open order ${row.orderNumber}`}
          onClick={(e) => { e.stopPropagation(); navigate(`/orders/${row.orderId}`); }}
        >
          <ExternalLink className="size-4" />
        </Button>
      ),
    },
    ...(isDraft
      ? [{
          key: 'actions',
          header: '',
          align: 'right' as const,
          render: (row: VehiclePlanOrder) => {
            const index = plan.orders.findIndex((o) => o.orderId === row.orderId);
            return (
              <div className="flex justify-end gap-0.5">
                <Button variant="ghost" size="icon" aria-label={`Move ${row.orderNumber} up`}
                  disabled={index === 0} onClick={() => moveOrder(index, -1)}>
                  <ArrowUp className="size-4" />
                </Button>
                <Button variant="ghost" size="icon" aria-label={`Move ${row.orderNumber} down`}
                  disabled={index === plan.orders.length - 1} onClick={() => moveOrder(index, 1)}>
                  <ArrowDown className="size-4" />
                </Button>
                <Button variant="ghost" size="icon" aria-label={`Remove ${row.orderNumber}`}
                  className="text-destructive hover:bg-destructive/10" onClick={() => setRemoving(row)}>
                  <Trash2 className="size-4" />
                </Button>
              </div>
            );
          },
        }]
      : []),
  ];

  const editFields: FormFieldConfig[] = [
    { name: 'planDate', label: 'Plan date', type: 'date', required: true },
    { name: 'vehicleId', label: 'Vehicle', type: 'select', required: true,
      options: (vehicles.data ?? []).map((v) => ({ value: v.id, label: `${v.code} — ${v.registrationNumber}` })) },
    { name: 'godownId', label: 'Starting godown', type: 'select', emptyLabel: 'No godown selected…',
      options: (godowns.data ?? []).map((g) => ({ value: g.id, label: g.isDefault ? `${g.name} (Default)` : g.name })),
      hint: 'The plan\'s dispatch location — captured as a snapshot, so a later change to the godown itself won\'t affect this plan.' },
    { name: 'driverId', label: 'Driver', type: 'select', emptyLabel: 'No driver selected — use name/phone below…',
      options: (drivers.data ?? []).map((d) => ({ value: d.id, label: `${d.code} — ${d.name}` })),
      hint: 'Selecting a driver here uses their Driver Master name/phone once saved, overriding the fields below.' },
    { name: 'driverName', label: 'Driver name' },
    { name: 'driverPhone', label: 'Driver phone', type: 'tel', inputMode: 'numeric' },
    { name: 'notes', label: 'Notes', type: 'textarea', rows: 2, span: 'full' },
  ];

  return (
    <>
      <PageHeader
        title={plan.planNumber}
        description={`Plan date: ${new Date(plan.planDate).toLocaleDateString('en-IN', { day: '2-digit', month: 'short', year: 'numeric' })}`}
        actions={
          <div className="flex flex-wrap items-center gap-2">
            <Button variant="outline" onClick={() => navigate('/vehicle-plans')}><ArrowLeft /> Back</Button>
            {isDraft && (
              <>
                <Button variant="outline" onClick={() => setEditOpen(true)}><Pencil /> Edit Plan</Button>
                <Button variant="outline" onClick={() => setAddOrdersOpen(true)}><Plus /> Add Orders</Button>
                <Button onClick={() => setPlanConfirmOpen(true)} disabled={plan.orders.length === 0}>Mark as Planned</Button>
              </>
            )}
            {isPlanned && (
              <>
                <Button variant="outline" onClick={() => setReopenConfirmOpen(true)}>Reopen to Draft</Button>
                <Button onClick={openDispatch} disabled={dispatch.isPending || dispatchBlocked}
                  title={dispatchBlocked ? (loadingState?.dispatchBlockedReason ?? undefined) : undefined}>Dispatch Vehicle</Button>
              </>
            )}
            {isDispatched && (
              <Button onClick={() => setCompletePlanOpen(true)}>Complete Plan</Button>
            )}
            {canCancel && (
              <Button variant="destructive" onClick={() => setCancelOpen(true)}>Cancel Plan</Button>
            )}
          </div>
        }
      />

      <div className="mb-4 flex flex-wrap items-center gap-3">
        <Badge tone={STATUS_TONE[plan.status] ?? 'neutral'} className="text-sm">{plan.status}</Badge>
        {plan.status === 'CANCELLED' && plan.cancelReason && (
          <span className="text-sm text-muted-foreground">Reason: {plan.cancelReason}</span>
        )}
      </div>

      {isCompleted && <CompletedPlanSummary plan={plan} />}

      {dispatchConflicts.length > 0 && isPlanned && (
        <div className="mb-4 rounded-md border border-destructive/30 bg-destructive/10 px-4 py-3 text-sm text-destructive" role="alert">
          <ul className="list-disc pl-5">{dispatchConflicts.map((line) => <li key={line}>{line}</li>)}</ul>
          <p className="mt-1 text-xs">{t('vp.dispatchConflictHelp')}</p>
        </div>
      )}

      {/* P28d — loading check before dispatch; after dispatch, what was recorded about loading. */}
      {loadingState && (isPlanned || isDispatched || isCompleted) && <div className="mb-4"><LoadingCheckCard planId={plan.id} state={loadingState} /></div>}

      <div className="grid grid-cols-1 gap-4 lg:grid-cols-3">
        <Card className="lg:col-span-2">
          <CardHeader><CardTitle>Plan Details</CardTitle></CardHeader>
          <CardContent className="grid grid-cols-1 gap-x-6 gap-y-2 text-sm sm:grid-cols-2">
            <div><span className="text-muted-foreground">Vehicle: </span><span className="font-mono">{plan.vehicleRegistrationNumber}</span>{plan.vehicleType && ` (${plan.vehicleType})`}</div>
            <div><span className="text-muted-foreground">Driver: </span>{plan.driverName} · {plan.driverPhone}</div>
            <div><span className="text-muted-foreground">Route / Beat: </span>{plan.primaryRouteName ?? '—'}</div>
            <div><span className="text-muted-foreground">Area: </span>{plan.primaryAreaName ?? '—'}</div>
            <div><span className="text-muted-foreground">Starting Godown: </span>{plan.dispatchLocationName ?? '—'}</div>
            {plan.notes && <div className="sm:col-span-2"><span className="text-muted-foreground">Notes: </span>{plan.notes}</div>}
          </CardContent>
        </Card>

        <Card>
          <CardHeader><CardTitle>Capacity</CardTitle></CardHeader>
          <CardContent className="space-y-4">
            <CapacityRow label="Weight" planned={plan.summary.totalWeightKg} max={plan.capacity.maxWeightKg}
              utilization={plan.capacity.weightUtilization} overCapacity={plan.capacity.weightOverCapacity} unit="KG" />
            <CapacityRow label="Volume" planned={plan.summary.totalVolumeLtr} max={plan.capacity.maxVolumeLtr}
              utilization={plan.capacity.volumeUtilization} overCapacity={plan.capacity.volumeOverCapacity} unit="L" />
          </CardContent>
        </Card>
      </div>

      <div className="my-4 grid grid-cols-2 gap-3 lg:grid-cols-3 xl:grid-cols-6">
        <StatCard label="Orders" value={formatNumber(plan.summary.orderCount)} />
        <StatCard label="Retailers" value={formatNumber(plan.summary.retailerCount)} />
        <StatCard label="Total Value" value={formatCurrency(plan.summary.totalValue)} />
        <StatCard label="Total Quantity" value={formatNumber(plan.summary.totalQuantity)} />
        <StatCard label="Total Weight" value={`${formatNumber(plan.summary.totalWeightKg, 3)} KG`} />
        <StatCard label="Total Volume" value={`${formatNumber(plan.summary.totalVolumeLtr, 3)} L`} />
      </div>

      {isCompleted && <p className="mb-1 text-sm font-medium text-muted-foreground">Current delivery progress</p>}
      <DeliveryProgressSummary progress={plan.deliveryProgress} />

      <DeliveryRouteSection
        planId={plan.id} status={plan.status} stops={plan.stops} orders={plan.orders}
        dispatchLocationName={plan.dispatchLocationName} dispatchAddress={plan.dispatchAddress}
        dispatchLatitude={plan.dispatchLatitude} dispatchLongitude={plan.dispatchLongitude}
      />

      <Card className="mb-4">
        <CardHeader><CardTitle>Orders in Plan</CardTitle></CardHeader>
        <DataTable
          columns={orderColumns}
          rows={plan.orders}
          rowKey={(row) => row.orderId}
          empty={<EmptyState title="No orders in this plan" description="Add orders to this vehicle plan before marking it PLANNED." />}
        />
      </Card>

      <DeliveryEventHistory planId={plan.id} history={plan.deliveryEvents} />

      {/* P28a — read-only trip-wise stock reconciliation, once goods have left on this trip. */}
      {(isDispatched || isCompleted) && <TripStockReconciliationSection planId={plan.id} />}

      <Card>
        <CardHeader><CardTitle>Product Loading Summary</CardTitle></CardHeader>
        <DataTable
          columns={[
            { key: 'product', header: 'Product', render: (row) => row.productName },
            { key: 'sku', header: 'SKU', render: (row) => <span className="font-mono text-xs">{row.sku}</span> },
            { key: 'unit', header: 'Unit', render: (row) => row.unit },
            { key: 'qty', header: 'Total Qty', align: 'right', render: (row) => formatNumber(row.totalQuantity) },
            { key: 'weight', header: 'Total Weight', align: 'right', render: (row) => `${formatNumber(row.totalWeightKg, 3)} KG` },
            { key: 'volume', header: 'Total Volume', align: 'right', render: (row) => `${formatNumber(row.totalVolumeLtr, 3)} L` },
          ]}
          rows={plan.productLoadingSummary}
          rowKey={(row) => row.productId}
          empty={<EmptyState title="No product summary yet" description="Add orders to this plan to see the warehouse loading breakdown." />}
        />
      </Card>

      {/* ---- Edit Plan ---- */}
      <ResourceForm
        open={editOpen}
        onOpenChange={setEditOpen}
        recordKey={plan.id}
        title={`Edit ${plan.planNumber}`}
        fields={editFields}
        initialValues={{
          planDate: plan.planDate, vehicleId: plan.vehicleId, godownId: plan.godownId ?? '',
          driverId: plan.driverId ?? '', driverName: plan.driverName, driverPhone: plan.driverPhone,
          notes: plan.notes ?? '',
        }}
        isSaving={update.isPending}
        submitLabel="Save changes"
        onSubmit={(values) => update.mutate(values)}
      />

      {/* ---- Add Orders ---- */}
      <Dialog open={addOrdersOpen} onOpenChange={(open) => { setAddOrdersOpen(open); if (!open) { setAddSelection(new Map()); setAddConflicts([]); } }}>
        <DialogContent size="xl">
          <DialogHeader>
            <DialogTitle>Add Orders to {plan.planNumber}</DialogTitle>
            <DialogDescription>Select more ready orders to add to this DRAFT plan.</DialogDescription>
          </DialogHeader>
          <DialogBody>
            {addConflicts.length > 0 && (
              <div className="mb-3 rounded-md border border-destructive/30 bg-destructive/10 px-4 py-3 text-sm text-destructive" role="alert">
                <p className="font-medium">{t('vp.conflictTitle')}</p>
                <ul className="mt-1 list-disc pl-5">{addConflicts.map((line) => <li key={line}>{line}</li>)}</ul>
                <p className="mt-1 text-xs">{t('vp.conflictHelp')}</p>
              </div>
            )}
            <EligibleOrdersPicker selected={addSelection} onChange={setAddSelection} refreshKey={addRefreshKey} />
          </DialogBody>
          <DialogFooter>
            <Button variant="outline" onClick={() => setAddOrdersOpen(false)} disabled={addOrders.isPending}>Cancel</Button>
            <Button
              loading={addOrders.isPending}
              disabled={addSelection.size === 0}
              onClick={() => addOrders.mutate(Array.from(addSelection.keys()))}
            >
              Add {addSelection.size || ''} Order{addSelection.size === 1 ? '' : 's'}
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>

      {/* ---- Remove Order ---- */}
      <ConfirmDialog
        open={removing !== null}
        onOpenChange={(open) => !open && setRemoving(null)}
        title="Remove order?"
        description={`"${removing?.orderNumber}" will be removed from this vehicle plan and become eligible for another plan.`}
        confirmLabel="Remove"
        isPending={removeOrder.isPending}
        onConfirm={() => removing && removeOrder.mutate(removing.orderId)}
      />

      {/* ---- POD Evidence Viewer — Vehicle Planning Phase 6E3 ---- */}
      <PodEvidenceViewer
        planId={plan.id}
        orderId={podViewerOrder?.orderId ?? null}
        orderNumber={podViewerOrder?.orderNumber ?? ''}
        onOpenChange={(open) => !open && setPodViewerOrder(null)}
      />

      {/* ---- Mark as Planned ---- */}
      <Dialog open={planConfirmOpen} onOpenChange={setPlanConfirmOpen}>
        <DialogContent size="sm">
          <DialogHeader>
            <DialogTitle>Mark {plan.planNumber} as PLANNED?</DialogTitle>
            <DialogDescription>The plan's vehicle, driver and order list will be frozen until reopened to DRAFT.</DialogDescription>
          </DialogHeader>
          <DialogBody className="space-y-1.5 text-sm">
            <div><span className="text-muted-foreground">Vehicle: </span>{plan.vehicleRegistrationNumber}</div>
            <div><span className="text-muted-foreground">Driver: </span>{plan.driverName} · {plan.driverPhone}</div>
            <div><span className="text-muted-foreground">Orders: </span>{plan.summary.orderCount}</div>
            <div><span className="text-muted-foreground">Total weight: </span>{formatNumber(plan.summary.totalWeightKg, 3)} KG</div>
            <div><span className="text-muted-foreground">Total volume: </span>{formatNumber(plan.summary.totalVolumeLtr, 3)} L</div>
            {plan.capacity.weightOverCapacity && <p className="font-medium text-destructive">⚠ Weight capacity exceeded</p>}
            {plan.capacity.volumeOverCapacity && <p className="font-medium text-destructive">⚠ Volume capacity exceeded</p>}
          </DialogBody>
          <DialogFooter>
            <Button variant="outline" onClick={() => setPlanConfirmOpen(false)} disabled={markPlanned.isPending}>Cancel</Button>
            <Button loading={markPlanned.isPending} onClick={() => markPlanned.mutate()}>Mark as Planned</Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>

      {/* ---- Dispatch ---- */}
      <Dialog open={dispatchConfirmOpen} onOpenChange={(open) => { if (!dispatch.isPending) setDispatchConfirmOpen(open); }}>
        <DialogContent size="sm">
          <DialogHeader>
            <DialogTitle>Dispatch {plan.planNumber}?</DialogTitle>
            <DialogDescription>
              Dispatching this vehicle will process all orders on this plan. New orders will follow the standard
              stock and invoice workflow; re-planned orders will continue delivery without duplicate stock
              deductions or invoices.
            </DialogDescription>
          </DialogHeader>
          <DialogBody className="space-y-1.5 text-sm">
            <div><span className="text-muted-foreground">Plan number: </span>{plan.planNumber}</div>
            <div><span className="text-muted-foreground">Vehicle: </span>{plan.vehicleRegistrationNumber}</div>
            <div><span className="text-muted-foreground">Driver: </span>{plan.driverName} · {plan.driverPhone}</div>
            <div><span className="text-muted-foreground">Orders: </span>{plan.summary.orderCount}</div>
            <div><span className="text-muted-foreground">Total value: </span>{formatCurrency(plan.summary.totalValue)}</div>
            <div><span className="text-muted-foreground">Total weight: </span>{formatNumber(plan.summary.totalWeightKg, 3)} KG</div>
            <div><span className="text-muted-foreground">Total volume: </span>{formatNumber(plan.summary.totalVolumeLtr, 3)} L</div>
            {plan.capacity.weightOverCapacity && <p className="font-medium text-destructive">⚠ Weight capacity exceeded</p>}
            {plan.capacity.volumeOverCapacity && <p className="font-medium text-destructive">⚠ Volume capacity exceeded</p>}
            {plan.summary.orderCount > 30 && (
              <p className="font-medium text-amber-600">Large vehicle plan. Dispatch may take longer to complete.</p>
            )}
            {loadingState && loadingState.dispatchRequiresCheck && (
              <div className="mt-2 space-y-1.5 border-t border-border pt-2">
                {activeCheck && checkApplies ? (
                  <>
                    <div><span className="text-muted-foreground">Loading check: </span>{activeCheck.label} · matched · {activeCheck.lineCount} line(s)</div>
                    <div><span className="text-muted-foreground">Confirmed by: </span>{activeCheck.checkedByName ?? '—'}, {formatUtcAsIst(activeCheck.checkedAt)}</div>
                    <div><span className="text-muted-foreground">Age: </span>checked {ageText(activeCheck.checkedAt)}</div>
                    <p className="text-xs text-muted-foreground">If the plan or any quantity changed since {activeCheck.label}, dispatch is refused and you are asked to check loading again.</p>
                  </>
                ) : (
                  <p className="font-medium text-destructive">{loadingState.dispatchBlockedReason ?? 'No current Matched loading check.'}</p>
                )}
                {loadingState.bypass && !checkApplies && <BypassWarning bypass={loadingState.bypass} />}
              </div>
            )}
          </DialogBody>
          <DialogFooter>
            <Button variant="outline" onClick={() => setDispatchConfirmOpen(false)} disabled={dispatch.isPending}>Cancel</Button>
            {loadingState?.bypass && loadingState.dispatchRequiresCheck && !checkApplies ? (
              <Button variant="destructive" loading={dispatch.isPending} disabled={dispatch.isPending} onClick={() => dispatch.mutate({ emergencyBypass: true })}>
                Dispatch under emergency bypass
              </Button>
            ) : (
              <Button loading={dispatch.isPending} disabled={dispatch.isPending || dispatchBlocked} onClick={() => dispatch.mutate({})}>
                Dispatch Vehicle
              </Button>
            )}
          </DialogFooter>
        </DialogContent>
      </Dialog>

      {/* ---- Complete Plan ---- */}
      <CompletePlanDialog
        open={completePlanOpen}
        onOpenChange={setCompletePlanOpen}
        plan={plan}
        onRefetch={invalidate}
      />

      {/* ---- Reopen ---- */}
      <ConfirmDialog
        open={reopenConfirmOpen}
        onOpenChange={setReopenConfirmOpen}
        title="Reopen to DRAFT?"
        description="Vehicle, driver, orders and sequence become editable again."
        confirmLabel="Reopen"
        isPending={reopen.isPending}
        onConfirm={() => reopen.mutate()}
      />

      {/* ---- Cancel ---- */}
      <Dialog open={cancelOpen} onOpenChange={setCancelOpen}>
        <DialogContent size="sm">
          <DialogHeader>
            <DialogTitle>Cancel {plan.planNumber}?</DialogTitle>
            <DialogDescription>Every order on this plan is released and becomes eligible for another plan. This cannot be undone.</DialogDescription>
          </DialogHeader>
          <DialogBody>
            <label className="flex flex-col gap-1.5 text-sm">
              <span className="font-medium">Cancellation reason *</span>
              <textarea
                rows={3} value={cancelReason} onChange={(e) => setCancelReason(e.target.value)}
                className="flex w-full rounded-md border border-input bg-background px-3 py-2 text-sm shadow-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
              />
            </label>
          </DialogBody>
          <DialogFooter>
            <Button variant="outline" onClick={() => setCancelOpen(false)} disabled={cancel.isPending}>Back</Button>
            <Button
              variant="destructive" loading={cancel.isPending} disabled={cancelReason.trim() === ''}
              onClick={() => cancel.mutate(cancelReason.trim())}
            >
              Cancel Plan
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </>
  );
}
