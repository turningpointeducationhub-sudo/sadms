import { formatNumber } from '@sfa/shared';
import { useQuery } from '@tanstack/react-query';
import { Download, ListChecks, MapPin, Truck } from 'lucide-react';
import * as React from 'react';
import { toast } from 'sonner';
import {
  Badge, Button, Card, CardContent, Column, DataTable, EmptyState, Field, Input, PageHeader, Select, StatCard,
} from '@/components/ui';
import { OrderDetailsResponse, VehiclePlanOrderDetails } from '@/components/vehiclePlans/VehiclePlanOrderDetails';
import { useListParams } from '@/hooks/useListParams';
import { useT } from '@/i18n';
import { useOptions } from '@/hooks/useOptions';
import { apiGet, getAccessToken, parseApiError } from '@/lib/api';

/**
 * Vehicle Plan Summary — a date-wise operational report over Vehicle Plans
 * and the orders/items riding on them (GET /reports/vehicle-plan-summary,
 * VehiclePlanSummaryController.php).
 *
 * Entirely read-only, its own top-level route rather than a tab bolted onto
 * VehiclePlansPage.tsx — same relationship Order Summary and Payment/
 * Collection Summary already have to their own list pages. Introduced to
 * ship this report without touching Phase 7 partial-delivery work, which
 * stays paused (see VehiclePlanSummaryController's own doc comment on why
 * it never joins vehicles/drivers/godowns or calls VehiclePlanService).
 */

const STATUS_TONE: Record<string, 'neutral' | 'warning' | 'success' | 'danger'> = {
  DRAFT: 'neutral',
  PLANNED: 'warning',
  DISPATCHED: 'success',
  COMPLETED: 'success',
  CANCELLED: 'danger',
};

const STATUSES = ['DRAFT', 'PLANNED', 'DISPATCHED', 'COMPLETED', 'CANCELLED'];

interface SummaryRow {
  planId: string;
  /** P37 — which vehicle the plan is on (groups the per-vehicle downloads). */
  vehicleId?: string;
  planNumber: string;
  planDate: string;
  status: string;
  vehicleRegistrationNumber: string;
  vehicleType: string | null;
  driverName: string;
  driverPhone: string;
  startingGodown: string | null;
  stopCount: number;
  orderCount: number;
  totalQuantity: number;
  totalWeightKg: number;
  dispatchedAt: string | null;
  completedAt: string | null;
}

interface SummaryTotals {
  plans: number;
  orders: number;
  stops: number;
  quantity: number;
  weightKg: number;
}

interface SummaryResponse {
  from: string;
  to: string;
  totals: SummaryTotals;
  rows: SummaryRow[];
}

/**
 * The IST calendar date, independent of the browser's own timezone setting —
 * a plain `new Date().toISOString().slice(0,10)` reads the UTC date, which
 * runs up to 5.5 hours behind India between 00:00 and 05:30 IST and would
 * make "Today" silently point at yesterday during exactly that window. This
 * is the frontend half of the same rule VehiclePlanSummaryController.php
 * documents server-side: plan_date is a business date, not a UTC instant.
 */
function istDateString(daysOffset = 0): string {
  const now = new Date(Date.now() + daysOffset * 86_400_000);

  return new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Kolkata' }).format(now);
}

/** Calendar-day arithmetic anchored at UTC midnight so it never re-interprets the date through a local timezone. */
function shiftDateString(dateStr: string, days: number): string {
  const d = new Date(`${dateStr}T00:00:00Z`);
  d.setUTCDate(d.getUTCDate() + days);

  return d.toISOString().slice(0, 10);
}

function formatDateTime(value: string | null): string {
  if (!value) return '—';

  return new Date(value).toLocaleString('en-IN', { day: '2-digit', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' });
}

export function VehiclePlanSummaryPage() {
  const params = useListParams();
  const t = useT();
  const today = istDateString();

  const from = params.filters.from ?? today;
  const to = params.filters.to ?? today;
  const status = params.filters.status ?? '';
  const vehicleId = params.filters.vehicleId ?? '';
  const driverId = params.filters.driverId ?? '';
  const planId = params.filters.planId ?? '';

  const vehicles = useOptions('/vehicles');
  const drivers = useOptions('/drivers');

  const queryFilters: Record<string, string> = { from, to };
  if (status) queryFilters.status = status;
  if (vehicleId) queryFilters.vehicleId = vehicleId;
  if (driverId) queryFilters.driverId = driverId;
  if (vehicleId && planId) queryFilters.planId = planId;

  // P37 — the plans of the chosen vehicle in the period (without the plan narrowing), to offer "narrow to one plan".
  const vehiclePlanOptions = useQuery({
    queryKey: ['vehicle-plan-summary', 'vehicle-plans', { from, to, status, vehicleId }],
    queryFn: () => apiGet<SummaryResponse>('/reports/vehicle-plan-summary', { from, to, ...(status ? { status } : {}), vehicleId }),
    enabled: vehicleId !== '',
  });

  const report = useQuery({
    queryKey: ['vehicle-plan-summary', queryFilters],
    queryFn: () => apiGet<SummaryResponse>('/reports/vehicle-plan-summary', queryFilters),
    placeholderData: (previous) => previous,
  });

  const data = report.data;
  const totals = data?.totals;

  const orderDetails = useQuery({
    queryKey: ['vehicle-plan-summary-order-details', queryFilters],
    queryFn: () => apiGet<OrderDetailsResponse>('/reports/vehicle-plan-summary/order-details', queryFilters),
    placeholderData: (previous) => previous,
  });

  const [exporting, setExporting] = React.useState<string | null>(null);

  const rangeSuffix = from === to ? from : `${from}_to_${to}`;
  const downloadExcel = () => downloadWorkbook('summary', 'export.xlsx', `vehicle-plan-summary_${rangeSuffix}.xlsx`);
  const downloadClientExcel = () => downloadWorkbook('client', 'client-report.xlsx', `vehicle-plan-client-report_${rangeSuffix}.xlsx`);

  /** Same authenticated-fetch-to-blob approach as OrderSummaryPage.tsx/ReportsPage.tsx — the access token lives in memory, not a cookie. */
  async function downloadWorkbook(kind: string, file: string, filename: string, extra?: Record<string, string>) {
    setExporting(kind);
    try {
      const query = new URLSearchParams(extra ?? queryFilters);
      const url = `${import.meta.env.VITE_API_URL}/reports/vehicle-plan-summary/${file}?${query}`;
      const response = await fetch(url, {
        headers: { Authorization: `Bearer ${getAccessToken() ?? ''}` },
        credentials: 'include',
      });

      if (!response.ok) {
        const body = await response.json().catch(() => null);
        throw new Error(body?.error?.message ?? 'Could not generate the Excel file.');
      }

      const blob = await response.blob();
      const objectUrl = URL.createObjectURL(blob);
      const link = document.createElement('a');
      link.href = objectUrl;
      // The server names the file (vehicle + period); our own name is only the fallback.
      const served = /filename="([^"]+)"/.exec(response.headers.get('Content-Disposition') ?? '')?.[1];
      link.download = served ?? filename;
      link.click();
      URL.revokeObjectURL(objectUrl);
    } catch (error) {
      toast.error(error instanceof Error ? error.message : parseApiError(error).message);
    } finally {
      setExporting(null);
    }
  }

  /** P37 — one group per vehicle in the current view, each with its own download (all matching plans, not a page). */
  const vehicleGroups = React.useMemo(() => {
    const groups = new Map<string, { vehicleId: string; registration: string; vehicleType: string | null; rows: SummaryRow[] }>();
    for (const row of data?.rows ?? []) {
      const key = row.vehicleId ?? row.vehicleRegistrationNumber;
      const g = groups.get(key) ?? { vehicleId: row.vehicleId ?? '', registration: row.vehicleRegistrationNumber, vehicleType: row.vehicleType, rows: [] };
      g.rows.push(row);
      groups.set(key, g);
    }
    return [...groups.values()];
  }, [data]);

  function downloadVehicle(group: { vehicleId: string; registration: string }) {
    const extra: Record<string, string> = { from, to, vehicleId: group.vehicleId };
    if (status) extra.status = status;
    // When a single plan is chosen for this vehicle the file is narrowed to it as well.
    if (planId && vehicleId === group.vehicleId) extra.planId = planId;
    const safe = group.registration.replace(/[^A-Za-z0-9._-]+/g, '-');
    void downloadWorkbook(`vehicle:${group.vehicleId}`, 'vehicle-export.xlsx', `vehicle-plan-summary_${safe}_${rangeSuffix}.xlsx`, extra);
  }

  const columns: Column<SummaryRow>[] = [
    {
      key: 'plan',
      header: 'Vehicle Plan No',
      render: (row) => (
        <div className="min-w-0">
          <p className="truncate font-mono text-xs font-medium">{row.planNumber}</p>
          <p className="truncate text-xs text-muted-foreground">
            {new Date(row.planDate).toLocaleDateString('en-IN', { day: '2-digit', month: 'short', year: 'numeric' })}
          </p>
        </div>
      ),
    },
    { key: 'status', header: 'Status', render: (row) => <Badge tone={STATUS_TONE[row.status] ?? 'neutral'}>{row.status}</Badge> },
    {
      key: 'vehicle',
      header: 'Vehicle',
      render: (row) => (
        <div className="min-w-0">
          <p className="truncate font-medium">{row.vehicleRegistrationNumber}</p>
          {row.vehicleType && <p className="truncate text-xs text-muted-foreground">{row.vehicleType}</p>}
        </div>
      ),
    },
    {
      key: 'driver',
      header: 'Driver',
      render: (row) => (
        <div className="min-w-0">
          <p className="truncate font-medium">{row.driverName}</p>
          <p className="truncate text-xs text-muted-foreground">{row.driverPhone}</p>
        </div>
      ),
    },
    { key: 'godown', header: 'Starting Godown', render: (row) => row.startingGodown ?? <span className="text-muted-foreground">Not Set</span> },
    { key: 'stops', header: 'Stops', align: 'right', render: (row) => formatNumber(row.stopCount) },
    { key: 'orders', header: 'Orders', align: 'right', render: (row) => formatNumber(row.orderCount) },
    { key: 'quantity', header: 'Total Qty', align: 'right', render: (row) => formatNumber(row.totalQuantity) },
    { key: 'weight', header: 'Total Weight (KG)', align: 'right', render: (row) => formatNumber(row.totalWeightKg, 3) },
    { key: 'dispatchedAt', header: 'Dispatched At', render: (row) => <span className="text-xs text-muted-foreground">{formatDateTime(row.dispatchedAt)}</span> },
    { key: 'completedAt', header: 'Completed At', render: (row) => <span className="text-xs text-muted-foreground">{formatDateTime(row.completedAt)}</span> },
  ];

  return (
    <>
      <PageHeader
        title="Vehicle Plan Summary"
        description="Date-wise Vehicle Plans and the orders/items assigned to them — an operational planning report, not a partial-delivery reconciliation."
        actions={
          <Button onClick={() => void downloadExcel()} disabled={exporting === 'summary'}>
            <Download /> {exporting === 'summary' ? 'Preparing…' : 'Download Excel'}
          </Button>
        }
      />

      <div className="mb-4 grid grid-cols-2 gap-3 lg:grid-cols-3">
        <StatCard tone="primary" label="Vehicle Plans" value={formatNumber(totals?.plans ?? 0)} icon={<Truck className="size-5" />} loading={report.isLoading} />
        <StatCard tone="default" label="Orders" value={formatNumber(totals?.orders ?? 0)} icon={<ListChecks className="size-5" />} loading={report.isLoading} />
        <StatCard tone="default" label="Stops" value={formatNumber(totals?.stops ?? 0)} icon={<MapPin className="size-5" />} loading={report.isLoading} />
      </div>

      <Card className="mb-4">
        <CardContent className="flex flex-wrap items-end gap-3">
          <Field label="Quick range" htmlFor="preset" className="w-auto">
            <div className="flex gap-2">
              <Button
                type="button" variant="outline" size="sm"
                onClick={() => params.update({ from: today, to: today })}
              >
                Today
              </Button>
              <Button
                type="button" variant="outline" size="sm"
                onClick={() => { const y = shiftDateString(today, -1); params.update({ from: y, to: y }); }}
              >
                Yesterday
              </Button>
            </div>
          </Field>

          <Field label={`${t('vsum.planTripDate')} — From`} htmlFor="from" className="w-auto">
            <Input id="from" type="date" value={from} onChange={(e) => params.update({ from: e.target.value })} />
          </Field>
          <Field label="To" htmlFor="to" className="w-auto">
            <Input id="to" type="date" value={to} onChange={(e) => params.update({ to: e.target.value })} />
          </Field>

          <Field label="Status" htmlFor="status" className="min-w-[150px]">
            <Select id="status" value={status} onChange={(e) => params.update({ status: e.target.value })}>
              <option value="">All statuses</option>
              {STATUSES.map((s) => (
                <option key={s} value={s}>{s}</option>
              ))}
            </Select>
          </Field>

          <Field label="Vehicle" htmlFor="vehicleId" className="min-w-[170px]">
            <Select id="vehicleId" value={vehicleId} onChange={(e) => params.update({ vehicleId: e.target.value, planId: '' })}>
              <option value="">All vehicles</option>
              {vehicles.asSelect().map((o) => (
                <option key={o.value} value={o.value}>{o.label}</option>
              ))}
            </Select>
          </Field>

          {vehicleId !== '' && (
            <Field label={t('vsum.plan')} htmlFor="planId" className="min-w-[200px]">
              <Select id="planId" value={planId} onChange={(e) => params.update({ planId: e.target.value })}>
                <option value="">{t('vsum.allPlans')}</option>
                {(vehiclePlanOptions.data?.rows ?? []).map((p) => (
                  <option key={p.planId} value={p.planId}>{p.planNumber} · {p.planDate}</option>
                ))}
              </Select>
            </Field>
          )}

          <Field label="Driver" htmlFor="driverId" className="min-w-[170px]">
            <Select id="driverId" value={driverId} onChange={(e) => params.update({ driverId: e.target.value })}>
              <option value="">All drivers</option>
              {drivers.asSelect().map((o) => (
                <option key={o.value} value={o.value}>{o.label}</option>
              ))}
            </Select>
          </Field>

          <Button variant="outline" onClick={() => params.reset()}>Reset</Button>
        </CardContent>
      </Card>

      {vehicleId === '' && vehicleGroups.length > 1 && (
        <p className="mb-2 text-xs text-muted-foreground">{t('vsum.pickVehicleHint')}</p>
      )}

      {vehicleGroups.length > 0 && (
        <div className="mb-4 grid grid-cols-1 gap-3 md:grid-cols-2 xl:grid-cols-3" data-testid="vehicle-groups">
          {vehicleGroups.map((g) => (
            <Card key={g.vehicleId || g.registration}>
              <CardContent className="flex flex-wrap items-center justify-between gap-3">
                <div className="min-w-0">
                  <p className="truncate font-semibold">{g.registration}{g.vehicleType ? <span className="font-normal text-muted-foreground"> · {g.vehicleType}</span> : null}</p>
                  <p className="text-xs text-muted-foreground">
                    {t('vsum.plansInPeriod', { n: g.rows.length })} · {g.rows.map((x) => x.planNumber).join(', ')}
                  </p>
                </div>
                <Button size="sm" variant="outline" disabled={!g.vehicleId || exporting === `vehicle:${g.vehicleId}`} onClick={() => downloadVehicle(g)}>
                  <Download /> {exporting === `vehicle:${g.vehicleId}` ? 'Preparing…' : t('vsum.downloadVehicle')}
                </Button>
              </CardContent>
            </Card>
          ))}
        </div>
      )}

      <Card>
        <DataTable
          columns={columns}
          rows={data?.rows ?? []}
          rowKey={(row) => row.planId}
          loading={report.isLoading}
          error={report.isError ? parseApiError(report.error).message : null}
          empty={
            <EmptyState
              title="No vehicle plans found for the selected date range."
              description="Try a wider date range or clear a filter."
            />
          }
        />
      </Card>

      <VehiclePlanOrderDetails
        data={orderDetails.data}
        loading={orderDetails.isLoading}
        error={orderDetails.isError ? parseApiError(orderDetails.error).message : null}
        onDownloadClientExcel={() => void downloadClientExcel()}
        exporting={exporting === 'client'}
      />
    </>
  );
}
