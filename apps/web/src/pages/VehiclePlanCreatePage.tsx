import { formatCurrency, formatNumber } from '@sfa/shared';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { ArrowLeft } from 'lucide-react';
import * as React from 'react';
import { useNavigate } from 'react-router-dom';
import { toast } from 'sonner';
import { CapacityRow } from '@/components/vehiclePlans/CapacityRow';
import { EligibleOrdersPicker, istDate } from '@/components/vehiclePlans/EligibleOrdersPicker';
import {
  Button, Card, CardContent, CardHeader, CardTitle, Field, Input, PageHeader, Select, StatCard,
} from '@/components/ui';
import { useT } from '@/i18n';
import { apiGet, apiPost, parseApiError } from '@/lib/api';
import type { DriverOption } from '@/types/drivers';
import type { GodownOption } from '@/types/godowns';
import type { EligibleOrder, VehicleOption } from '@/types/vehiclePlans';

/**
 * New Vehicle Plan — Vehicle Planning Phase 3.
 *
 * One page, not a multi-step wizard: eligible-order selection, vehicle/
 * driver, and the capacity/summary preview are all visible and editable
 * together, matching how NewOrderPage.tsx keeps its picker and cart on one
 * screen rather than behind "next" buttons.
 *
 * Every total shown before Save is computed CLIENT-SIDE from the selected
 * eligible-order rows already in memory — no extra request. Once the plan
 * exists, VehiclePlanDetailPage switches to the backend's own authoritative
 * summary/capacity/productLoadingSummary from GET /vehicle-plans/{id}.
 *
 * P35 — the plan date (default: today in India) is the day of the delivery run only; the order list filters by its own
 * order dates. Saving re-checks every selected order on the server: when any changed after the list loaded, nothing is
 * saved, the conflicting orders are listed here, removed from the selection, and the list is fetched again.
 */

export function VehiclePlanCreatePage() {
  const navigate = useNavigate();
  const queryClient = useQueryClient();
  const t = useT();

  const [selected, setSelected] = React.useState<Map<string, EligibleOrder>>(new Map());
  const [areaId, setAreaId] = React.useState('');
  const [routeId, setRouteId] = React.useState('');
  const [planDate, setPlanDate] = React.useState(() => istDate());
  const [vehicleId, setVehicleId] = React.useState('');
  const [godownId, setGodownId] = React.useState('');
  const [godownTouched, setGodownTouched] = React.useState(false);
  const [driverId, setDriverId] = React.useState('');
  const [driverName, setDriverName] = React.useState('');
  const [driverPhone, setDriverPhone] = React.useState('');
  const [driverEdited, setDriverEdited] = React.useState(false);
  const [notes, setNotes] = React.useState('');
  const [formError, setFormError] = React.useState<string | null>(null);
  const [conflicts, setConflicts] = React.useState<string[]>([]);
  const [refreshKey, setRefreshKey] = React.useState(0);

  const vehicles = useQuery({
    queryKey: ['vehicles', 'options'],
    queryFn: () => apiGet<VehicleOption[]>('/vehicles/options'),
  });

  const drivers = useQuery({
    queryKey: ['drivers', 'options'],
    queryFn: () => apiGet<DriverOption[]>('/drivers/options'),
  });

  const godowns = useQuery({
    queryKey: ['godowns', 'options'],
    queryFn: () => apiGet<GodownOption[]>('/godowns/options'),
  });

  // Pre-select the tenant's default godown on first load — but only until
  // the admin actually touches the field, so an explicit "no godown" choice
  // is never silently overwritten by a background refetch.
  React.useEffect(() => {
    if (godownTouched || godownId !== '' || !godowns.data) return;
    const defaultGodown = godowns.data.find((g) => g.isDefault);
    if (defaultGodown) setGodownId(defaultGodown.id);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [godowns.data]);

  const selectedVehicle = vehicles.data?.find((v) => v.id === vehicleId) ?? null;
  const selectedGodown = godowns.data?.find((g) => g.id === godownId) ?? null;

  function handleVehicleChange(id: string) {
    setVehicleId(id);
    const vehicle = vehicles.data?.find((v) => v.id === id);
    if (vehicle && !driverEdited && !driverId) {
      setDriverName(vehicle.defaultDriverName ?? '');
      setDriverPhone(vehicle.defaultDriverPhone ?? '');
    }
  }

  /**
   * A selected Driver Master becomes authoritative the moment one is
   * picked — its name/phone are shown here as a preview of what the
   * backend will actually snapshot (VehiclePlanService::resolveDriverAssignment()
   * ignores free-text driverName/driverPhone once driverId is supplied), so
   * the fields below switch to read-only rather than staying independently
   * editable and silently diverging from what gets saved.
   */
  function handleDriverChange(id: string) {
    setDriverId(id);
    if (id === '') return;
    const driver = drivers.data?.find((d) => d.id === id);
    if (driver) {
      setDriverName(driver.name);
      setDriverPhone(driver.phone);
    }
  }

  const summary = React.useMemo(() => {
    const rows = Array.from(selected.values());
    return {
      orderCount: rows.length,
      retailerCount: new Set(rows.map((r) => r.retailerId)).size,
      // Vehicle Planning Phase 7E3D — totalValue stays sourced from
      // totalAmount (never prorated); quantity/weight/volume are summed
      // from planningQuantity/planningWeightKg/planningVolumeLtr, never
      // totalQuantity/totalWeightKg/totalVolumeLtr directly. For a
      // FIRST_TIME order these are numerically identical to the totals
      // (no visible change); for a REPLAN order (a released,
      // OUT_FOR_DELIVERY order) this correctly sums only the current
      // remaining amount that will actually be snapshotted onto the new
      // plan — summing the original totals here would overstate the real
      // vehicle load.
      totalValue: rows.reduce((sum, r) => sum + r.totalAmount, 0),
      totalQuantity: rows.reduce((sum, r) => sum + r.planningQuantity, 0),
      totalWeightKg: rows.reduce((sum, r) => sum + r.planningWeightKg, 0),
      totalVolumeLtr: rows.reduce((sum, r) => sum + r.planningVolumeLtr, 0),
    };
  }, [selected]);

  const maxWeight = selectedVehicle?.maxWeightKg ?? 0;
  const maxVolume = selectedVehicle?.maxVolumeLtr ?? 0;
  const weightUtilization = maxWeight > 0 ? (summary.totalWeightKg / maxWeight) * 100 : null;
  const volumeUtilization = maxVolume > 0 ? (summary.totalVolumeLtr / maxVolume) * 100 : null;
  const weightOverCapacity = maxWeight > 0 && summary.totalWeightKg > maxWeight;
  const volumeOverCapacity = maxVolume > 0 && summary.totalVolumeLtr > maxVolume;

  const create = useMutation({
    mutationFn: (payload: Record<string, unknown>) => apiPost<{ id: string }>('/vehicle-plans', payload),
    onSuccess: async (plan) => {
      toast.success('Plan created successfully');
      await queryClient.invalidateQueries({ queryKey: ['vehicle-plans'] });
      navigate(`/vehicle-plans/${plan.id}`);
    },
    onError: (error) => {
      const parsed = parseApiError(error);
      const conflictIds = parsed.details?.conflictOrderIds ?? [];
      if (conflictIds.length > 0) {
        setConflicts(parsed.details?.conflicts ?? []);
        setSelected((prev) => new Map([...prev].filter(([orderId]) => !conflictIds.includes(orderId))));
        setRefreshKey((k) => k + 1);
        void queryClient.invalidateQueries({ queryKey: ['vehicle-plans', 'eligible-orders'] });
        toast.error(t('vp.conflictTitle'));
        return;
      }
      setFormError(parsed.message);
      toast.error(parsed.message);
    },
  });

  function handleSubmit() {
    setFormError(null);
    setConflicts([]);

    if (selected.size === 0) {
      setFormError(t('vp.selectOrders'));
      return;
    }
    if (!vehicleId) {
      setFormError(t('vp.vehicleRequired'));
      return;
    }
    // A Driver Master, or a name + phone (typed, or the vehicle's default driver filled in above). The server checks again.
    if (!driverId && (driverName.trim() === '' || !/^\d{10}$/.test(driverPhone.trim()))) {
      setFormError(t('vp.driverRequired'));
      return;
    }

    create.mutate({
      planDate,
      vehicleId,
      godownId: godownId || null,
      driverId: driverId || null,
      driverName: driverName || null,
      driverPhone: driverPhone || null,
      primaryRouteId: routeId || null,
      primaryAreaId: areaId || null,
      notes: notes || null,
      orderIds: Array.from(selected.keys()),
    });
  }

  return (
    <>
      <PageHeader
        title="New Vehicle Plan"
        description="Select the orders for this run, then assign a vehicle and driver."
        actions={
          <Button variant="outline" onClick={() => navigate('/vehicle-plans')}>
            <ArrowLeft /> Back to Vehicle Plans
          </Button>
        }
      />

      {conflicts.length > 0 && (
        <div className="mb-4 rounded-md border border-destructive/30 bg-destructive/10 px-4 py-3 text-sm text-destructive" role="alert">
          <p className="font-medium">{t('vp.conflictTitle')}</p>
          <ul className="mt-1 list-disc pl-5">
            {conflicts.map((line) => <li key={line}>{line}</li>)}
          </ul>
          <p className="mt-1 text-xs">{t('vp.conflictHelp')}</p>
        </div>
      )}

      {formError && (
        <div className="mb-4 rounded-md border border-destructive/30 bg-destructive/10 px-4 py-3 text-sm text-destructive">
          {formError}
        </div>
      )}

      <div className="mb-4">
        <EligibleOrdersPicker
          selected={selected}
          onChange={setSelected}
          areaId={areaId}
          onAreaChange={setAreaId}
          routeId={routeId}
          onRouteChange={setRouteId}
          refreshKey={refreshKey}
        />
      </div>

      <div className="mb-4 grid grid-cols-2 gap-3 lg:grid-cols-3 xl:grid-cols-6">
        <StatCard label="Selected Orders" value={formatNumber(summary.orderCount)} />
        <StatCard label="Retailers" value={formatNumber(summary.retailerCount)} />
        <StatCard label="Total Value" value={formatCurrency(summary.totalValue)} />
        <StatCard label="Total Quantity" value={formatNumber(summary.totalQuantity)} />
        <StatCard label="Total Weight" value={`${formatNumber(summary.totalWeightKg, 3)} KG`} />
        <StatCard label="Total Volume" value={`${formatNumber(summary.totalVolumeLtr, 3)} L`} />
      </div>

      <div className="grid grid-cols-1 gap-4 lg:grid-cols-2">
        <Card>
          <CardHeader><CardTitle>Vehicle &amp; Driver</CardTitle></CardHeader>
          <CardContent className="grid grid-cols-1 gap-3.5 sm:grid-cols-2">
            <Field label={t('vp.planDate')} htmlFor="cp-plan-date" required hint={t('vp.planDateHint')}>
              <Input id="cp-plan-date" type="date" value={planDate} onChange={(e) => setPlanDate(e.target.value)} />
            </Field>
            <Field label="Vehicle" htmlFor="cp-vehicle" required>
              <Select id="cp-vehicle" value={vehicleId} onChange={(e) => handleVehicleChange(e.target.value)}>
                <option value="">Select a vehicle…</option>
                {(vehicles.data ?? []).map((v) => (
                  <option key={v.id} value={v.id}>{v.code} — {v.registrationNumber}</option>
                ))}
              </Select>
            </Field>

            {selectedVehicle && (
              <div className="col-span-full rounded-md border border-border bg-muted/30 p-3 text-xs text-muted-foreground">
                <span className="font-mono">{selectedVehicle.registrationNumber}</span>
                {selectedVehicle.vehicleType && <span> · {selectedVehicle.vehicleType}</span>}
                <span> · Max {formatNumber(selectedVehicle.maxWeightKg, 3)} KG</span>
                <span> · Max {formatNumber(selectedVehicle.maxVolumeLtr, 3)} L</span>
              </div>
            )}

            <Field label="Starting godown" htmlFor="cp-godown" className="col-span-full"
              hint="The plan's dispatch location — captured as a snapshot, so a later change to the godown itself won't affect this plan.">
              <Select
                id="cp-godown" value={godownId}
                onChange={(e) => { setGodownId(e.target.value); setGodownTouched(true); }}
              >
                <option value="">No godown selected…</option>
                {(godowns.data ?? []).map((g) => (
                  <option key={g.id} value={g.id}>{g.name}{g.isDefault ? ' (Default)' : ''}</option>
                ))}
              </Select>
            </Field>

            {selectedGodown && (
              <div className="col-span-full rounded-md border border-border bg-muted/30 p-3 text-xs text-muted-foreground">
                {selectedGodown.address && <span>{selectedGodown.address}</span>}
                <span>{selectedGodown.address ? ' · ' : ''}{selectedGodown.latitude !== null && selectedGodown.longitude !== null ? 'GPS available' : 'GPS not captured'}</span>
              </div>
            )}

            <Field label="Driver" htmlFor="cp-driver" className="col-span-full">
              <Select id="cp-driver" value={driverId} onChange={(e) => handleDriverChange(e.target.value)}>
                <option value="">No driver selected — use name/phone below…</option>
                {(drivers.data ?? []).map((d) => (
                  <option key={d.id} value={d.id}>{d.code} — {d.name}</option>
                ))}
              </Select>
            </Field>

            <Field label="Driver name" htmlFor="cp-driver-name">
              <Input
                id="cp-driver-name" value={driverName} disabled={driverId !== ''}
                onChange={(e) => { setDriverName(e.target.value); setDriverEdited(true); }}
              />
            </Field>
            <Field label="Driver phone" htmlFor="cp-driver-phone">
              <Input
                id="cp-driver-phone" type="tel" inputMode="numeric" value={driverPhone} disabled={driverId !== ''}
                onChange={(e) => { setDriverPhone(e.target.value); setDriverEdited(true); }}
              />
            </Field>

            <Field label="Notes" htmlFor="cp-notes" className="col-span-full">
              <textarea
                id="cp-notes" rows={2} value={notes} onChange={(e) => setNotes(e.target.value)}
                className="flex w-full rounded-md border border-input bg-background px-3 py-2 text-sm shadow-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
              />
            </Field>
          </CardContent>
        </Card>

        <Card>
          <CardHeader><CardTitle>Capacity Preview</CardTitle></CardHeader>
          <CardContent className="space-y-4">
            <CapacityRow
              label="Weight"
              planned={summary.totalWeightKg}
              max={maxWeight}
              utilization={weightUtilization}
              overCapacity={weightOverCapacity}
              unit="KG"
            />
            <CapacityRow
              label="Volume"
              planned={summary.totalVolumeLtr}
              max={maxVolume}
              utilization={volumeUtilization}
              overCapacity={volumeOverCapacity}
              unit="L"
            />
          </CardContent>
        </Card>
      </div>

      <div className="mt-4 flex justify-end">
        <Button onClick={handleSubmit} loading={create.isPending}>Save Draft</Button>
      </div>
    </>
  );
}
