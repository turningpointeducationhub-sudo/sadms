import { formatCurrency, formatNumber } from '@sfa/shared';
import { useQuery } from '@tanstack/react-query';
import { Download, FileSpreadsheet, PackageSearch, Table2 } from 'lucide-react';
import * as React from 'react';
import { toast } from 'sonner';
import {
  Badge, Button, Card, CardContent, Column, DataTable, Field, Input, PageHeader, Pagination, Select, StatCard,
} from '@/components/ui';
import { useListParams } from '@/hooks/useListParams';
import { useOptions } from '@/hooks/useOptions';
import { apiGet, getAccessToken, parseApiError } from '@/lib/api';
import { cn } from '@/lib/utils';

/**
 * Order Summary — SUPER_ADMIN only.
 *
 * Deliberately not a rebuild of the sales-reports engine: this calls the
 * exact same GET /reports/sales that ReportsPage.tsx does (dimension=
 * retailer|product|salesExecutive), just narrowed to 3 tabs instead of 12
 * dimensions, and presented as a Value/Volume toggle instead of a
 * per-column metric picker. One SQL engine (ReportController::run()), two
 * front ends — see ReportsPage.tsx for the other one.
 *
 * quantityByUnitCode/averageOrderValue are additive fields the backend now
 * returns alongside every field ReportsPage.tsx already reads; nothing here
 * recomputes revenue, weight or quantity from raw rows.
 */

type View = 'retailer' | 'product' | 'salesExecutive';
type Metric = 'value' | 'volume';

interface UnitQuantity {
  unitCode: string;
  quantity: number;
}

interface SummaryRow {
  key: string;
  name: string;
  detail: string | null;
  orders: number;
  quantity: number;
  weightKg: number;
  volumeLtr: number;
  revenue: number;
  averageOrderValue: number;
  quantityByUnitCode: UnitQuantity[];
}

interface SummaryTotals {
  orders: number;
  quantity: number;
  weightKg: number;
  volumeLtr: number;
  revenue: number;
  averageOrderValue: number;
  quantityByUnitCode: UnitQuantity[];
}

interface SummaryPagination {
  page: number;
  perPage: number;
  totalGroups: number;
  totalPages: number;
}

interface SummaryResult {
  dimension: string;
  dimensionLabel: string;
  from: string;
  to: string;
  rows: SummaryRow[];
  totals: SummaryTotals;
  generatedAt: string;
  /** Present only because this page always sends page/perPage — see queryFilters below. */
  pagination?: SummaryPagination;
}

const VIEWS: Array<{ value: View; label: string }> = [
  { value: 'retailer', label: 'By Retailer' },
  { value: 'product', label: 'By Product' },
  { value: 'salesExecutive', label: 'By Salesperson' },
];

const STATUSES = ['APPROVED', 'PACKED', 'DISPATCHED', 'OUT_FOR_DELIVERY', 'DELIVERED', 'PENDING', 'CANCELLED', 'REJECTED'];

function firstOfMonth(): string {
  const now = new Date();
  return new Date(now.getFullYear(), now.getMonth(), 1).toISOString().slice(0, 10);
}

/** "120 KG · 50 PCS" — never one combined number across units. */
function UomChips({ entries, emphasize = false }: { entries: UnitQuantity[]; emphasize?: boolean }) {
  if (entries.length === 0) {
    return <span className="text-muted-foreground">—</span>;
  }

  return (
    <div className="flex flex-wrap items-center gap-1">
      {entries.map((entry) => (
        <Badge key={entry.unitCode} tone={emphasize ? 'info' : 'neutral'} className="tabular">
          {`${formatNumber(entry.quantity, entry.unitCode === 'LTR' ? 2 : 0)} ${entry.unitCode}`}
        </Badge>
      ))}
    </div>
  );
}

export function OrderSummaryPage() {
  const params = useListParams({ perPage: 25 });

  const view = (params.filters.view as View) ?? 'retailer';
  const metric = (params.filters.metric as Metric) ?? 'value';
  const from = params.filters.from ?? firstOfMonth();
  const to = params.filters.to ?? new Date().toISOString().slice(0, 10);
  const status = params.filters.status ?? '';
  const salesExecutiveId = params.filters.salesExecutiveId ?? '';
  const retailerId = params.filters.retailerId ?? '';
  const routeId = params.filters.routeId ?? '';

  const salesExecutives = useOptions('/sales-executives');
  const retailers = useOptions('/retailers');
  const routes = useOptions('/masters/routes');

  // Shared by the live query and the export — everything except page/perPage,
  // since an export always covers the full filtered set, not one page.
  const baseFilters: Record<string, string> = { dimension: view, from, to };
  if (status) baseFilters.status = status;
  if (salesExecutiveId) baseFilters.salesExecutiveId = salesExecutiveId;
  if (retailerId) baseFilters.retailerId = retailerId;
  if (routeId) baseFilters.routeId = routeId;
  baseFilters.sortBy = metric === 'value' ? 'revenue' : 'quantity';

  // Always paginated (page/perPage always sent) — the backend's LIMIT 500
  // legacy fallback only applies to a caller that omits both, which this
  // page never does, so the table can never silently truncate past 500
  // groups the way it could before this hardening pass.
  const queryFilters: Record<string, string> = {
    ...baseFilters,
    page: String(params.page),
    perPage: String(params.perPage),
  };

  const report = useQuery({
    queryKey: ['order-summary', queryFilters],
    queryFn: () => apiGet<SummaryResult>('/reports/sales', queryFilters),
    placeholderData: (previous) => previous,
  });

  const data = report.data;

  const [exporting, setExporting] = React.useState<'csv' | 'xlsx' | 'detailed' | null>(null);

  /**
   * Same authenticated-fetch-to-blob approach as ReportsPage.tsx: the access
   * token lives in memory, not a cookie, so a plain <a href> would arrive
   * unauthenticated, and a bare download link is inert inside this preview
   * sandbox regardless — this always goes through fetch.
   *
   * Uses baseFilters, not queryFilters: an export is the whole filtered
   * report, not whatever page happens to be on screen.
   */
  async function download(format: 'csv' | 'xlsx') {
    setExporting(format);
    try {
      const query = new URLSearchParams({ ...baseFilters, limit: '1000' });
      const url = `${import.meta.env.VITE_API_URL}/reports/sales/export.${format}?${query}`;
      const response = await fetch(url, {
        headers: { Authorization: `Bearer ${getAccessToken() ?? ''}` },
        credentials: 'include',
      });
      if (!response.ok) return;
      const blob = await response.blob();
      const objectUrl = URL.createObjectURL(blob);
      const link = document.createElement('a');
      link.href = objectUrl;
      link.download = `order-summary-${view}-${to}.${format}`;
      link.click();
      URL.revokeObjectURL(objectUrl);
    } finally {
      setExporting(null);
    }
  }

  /**
   * The detailed order×product matrix — a different endpoint and a
   * different row shape from the view/dimension export above (one row per
   * order, not one row per retailer/product/salesperson), so it gets its
   * own filter set: whatever the page's date/status/salesperson/retailer/
   * route filters currently are, deliberately without `dimension`,
   * `sortBy`, or `page`/`perPage` — the export always covers every matching
   * order, never just the page currently on screen, and the backend
   * enforces its own safety cap (rejecting outright past 5,000 orders
   * rather than silently truncating) so this never needs to duplicate that
   * check client-side.
   */
  async function downloadDetailedExcel() {
    setExporting('detailed');
    try {
      const filters: Record<string, string> = { from, to };
      if (status) filters.status = status;
      if (salesExecutiveId) filters.salesExecutiveId = salesExecutiveId;
      if (retailerId) filters.retailerId = retailerId;
      if (routeId) filters.routeId = routeId;

      const query = new URLSearchParams(filters);
      const url = `${import.meta.env.VITE_API_URL}/order-summary/export.xlsx?${query}`;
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
      link.download = `Order-Summary-${from}-to-${to}.xlsx`;
      link.click();
      URL.revokeObjectURL(objectUrl);
    } catch (error) {
      toast.error(error instanceof Error ? error.message : parseApiError(error).message);
    } finally {
      setExporting(null);
    }
  }

  const valueColumns: Column<SummaryRow>[] = React.useMemo(() => {
    if (view === 'product') {
      return [
        { key: 'name', header: 'Product', render: (row) => <p className="font-medium">{row.name}</p> },
        { key: 'sku', header: 'SKU', render: (row) => row.detail ?? '—' },
        {
          key: 'unit', header: 'Unit', align: 'center',
          render: (row) => row.quantityByUnitCode[0]?.unitCode ?? '—',
        },
        { key: 'orders', header: 'Orders', align: 'right', render: (row) => formatNumber(row.orders) },
        { key: 'quantity', header: 'Quantity', align: 'right', render: (row) => formatNumber(row.quantity) },
        { key: 'revenue', header: 'Total Value', align: 'right', render: (row) => formatCurrency(row.revenue) },
      ];
    }

    const labelCol: Column<SummaryRow> = view === 'salesExecutive'
      ? { key: 'name', header: 'Salesperson', render: (row) => <p className="font-medium">{row.name}</p> }
      : { key: 'name', header: 'Retailer', render: (row) => <p className="font-medium">{row.name}</p> };
    const detailCol: Column<SummaryRow> = view === 'salesExecutive'
      ? { key: 'detail', header: 'Employee Code', render: (row) => row.detail ?? '—' }
      : { key: 'detail', header: 'Retailer Code', render: (row) => row.detail ?? '—' };

    return [
      labelCol,
      detailCol,
      { key: 'orders', header: 'Orders', align: 'right', render: (row) => formatNumber(row.orders) },
      { key: 'revenue', header: 'Total Value', align: 'right', render: (row) => formatCurrency(row.revenue) },
      { key: 'aov', header: 'Average Order Value', align: 'right', render: (row) => formatCurrency(row.averageOrderValue) },
    ];
  }, [view]);

  const volumeColumns: Column<SummaryRow>[] = React.useMemo(() => {
    if (view === 'product') {
      return [
        { key: 'name', header: 'Product', render: (row) => <p className="font-medium">{row.name}</p> },
        { key: 'sku', header: 'SKU', render: (row) => row.detail ?? '—' },
        {
          key: 'unit', header: 'Unit', align: 'center',
          render: (row) => row.quantityByUnitCode[0]?.unitCode ?? '—',
        },
        { key: 'quantity', header: 'Quantity', align: 'right', render: (row) => formatNumber(row.quantity) },
        { key: 'weightKg', header: 'Weight (KG)', align: 'right', render: (row) => formatNumber(row.weightKg, 3) },
        {
          key: 'volumeLtr', header: 'Volume (L)', align: 'right',
          render: (row) => (row.volumeLtr > 0 ? formatNumber(row.volumeLtr, 2) : <span className="text-muted-foreground">0</span>),
        },
      ];
    }

    const labelCol: Column<SummaryRow> = view === 'salesExecutive'
      ? { key: 'name', header: 'Salesperson', render: (row) => <p className="font-medium">{row.name}</p> }
      : { key: 'name', header: 'Retailer', render: (row) => <p className="font-medium">{row.name}</p> };
    const detailCol: Column<SummaryRow> = view === 'salesExecutive'
      ? { key: 'detail', header: 'Employee Code', render: (row) => row.detail ?? '—' }
      : { key: 'detail', header: 'Retailer Code', render: (row) => row.detail ?? '—' };

    return [
      labelCol,
      detailCol,
      { key: 'weightKg', header: 'Weight (KG)', align: 'right', render: (row) => formatNumber(row.weightKg, 3) },
      {
        key: 'volumeLtr', header: 'Volume (L)', align: 'right',
        render: (row) => (row.volumeLtr > 0 ? formatNumber(row.volumeLtr, 2) : <span className="text-muted-foreground">0</span>),
      },
      { key: 'uom', header: 'Quantity by UOM', render: (row) => <UomChips entries={row.quantityByUnitCode} /> },
    ];
  }, [view]);

  return (
    <>
      <PageHeader
        title="Order Summary"
        description="Retailer, product and salesperson totals — value and volume, for admins only."
        actions={
          <>
            <Button variant="outline" onClick={() => void download('csv')} disabled={!data?.rows.length || exporting !== null}>
              <Download /> CSV
            </Button>
            <Button variant="outline" onClick={() => void download('xlsx')} disabled={!data?.rows.length || exporting !== null}>
              <FileSpreadsheet /> Excel
            </Button>
            <Button onClick={() => void downloadDetailedExcel()} disabled={exporting !== null}>
              <Table2 /> {exporting === 'detailed' ? 'Preparing…' : 'Download Detailed Excel'}
            </Button>
          </>
        }
      />

      {/* ---- View tabs ---- */}
      <div className="mb-4 flex flex-wrap items-center gap-4 border-b border-border">
        {VIEWS.map((v) => (
          <button
            key={v.value}
            type="button"
            onClick={() => params.update({ view: v.value })}
            className={cn(
              'border-b-2 px-1 py-2 text-sm font-medium transition-colors',
              view === v.value
                ? 'border-primary text-foreground'
                : 'border-transparent text-muted-foreground hover:text-foreground',
            )}
          >
            {v.label}
          </button>
        ))}
      </div>

      {/* ---- Metric toggle + filters ---- */}
      <Card className="mb-4">
        <CardContent className="flex flex-wrap items-end gap-3">
          <Field label="Metric" htmlFor="metric" className="w-auto">
            <div className="inline-flex rounded-md border border-input p-0.5">
              {(['value', 'volume'] as Metric[]).map((m) => (
                <button
                  key={m}
                  type="button"
                  onClick={() => params.update({ metric: m })}
                  className={cn(
                    'rounded px-3 py-1.5 text-sm font-medium capitalize transition-colors',
                    metric === m ? 'bg-primary text-primary-foreground shadow-sm' : 'text-muted-foreground hover:text-foreground',
                  )}
                >
                  {m}
                </button>
              ))}
            </div>
          </Field>

          <Field label="From" htmlFor="from" className="w-auto">
            <Input id="from" type="date" value={from} onChange={(e) => params.update({ from: e.target.value })} />
          </Field>
          <Field label="To" htmlFor="to" className="w-auto">
            <Input id="to" type="date" value={to} onChange={(e) => params.update({ to: e.target.value })} />
          </Field>

          <Field label="Status" htmlFor="status" className="min-w-[160px]">
            <Select id="status" value={status} onChange={(e) => params.update({ status: e.target.value })}>
              <option value="">Fulfilled statuses (default)</option>
              {STATUSES.map((s) => (
                <option key={s} value={s}>{s.replace(/_/g, ' ')}</option>
              ))}
            </Select>
          </Field>

          <Field label="Salesperson" htmlFor="se" className="min-w-[170px]">
            <Select id="se" value={salesExecutiveId} onChange={(e) => params.update({ salesExecutiveId: e.target.value })}>
              <option value="">All salespeople</option>
              {salesExecutives.asSelect().map((o) => (
                <option key={o.value} value={o.value}>{o.label}</option>
              ))}
            </Select>
          </Field>

          <Field label="Retailer" htmlFor="retailer" className="min-w-[170px]">
            <Select id="retailer" value={retailerId} onChange={(e) => params.update({ retailerId: e.target.value })}>
              <option value="">All retailers</option>
              {retailers.asSelect().map((o) => (
                <option key={o.value} value={o.value}>{o.label}</option>
              ))}
            </Select>
          </Field>

          <Field label="Route / Beat" htmlFor="route" className="min-w-[160px]">
            <Select id="route" value={routeId} onChange={(e) => params.update({ routeId: e.target.value })}>
              <option value="">All routes</option>
              {routes.asSelect().map((o) => (
                <option key={o.value} value={o.value}>{o.label}</option>
              ))}
            </Select>
          </Field>

          <Button variant="outline" onClick={params.reset}>Reset</Button>
        </CardContent>
      </Card>

      {/* ---- KPI row ---- */}
      {metric === 'value' ? (
        <div className="mb-4 grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
          <StatCard tone="primary" label="Total Value" value={formatCurrency(data?.totals.revenue)} loading={report.isLoading} />
          <StatCard label="Orders" value={formatNumber(data?.totals.orders ?? 0)} loading={report.isLoading} />
          <StatCard tone="success" label="Average Order Value" value={formatCurrency(data?.totals.averageOrderValue)} loading={report.isLoading} />
        </div>
      ) : (
        <div className="mb-4 grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
          <StatCard label="Weight (KG)" value={`${formatNumber(data?.totals.weightKg ?? 0, 1)} KG`} loading={report.isLoading} />
          <StatCard
            label="Volume (L)"
            value={`${formatNumber(data?.totals.volumeLtr ?? 0, 2)} L`}
            hint={(data?.totals.volumeLtr ?? 0) === 0 ? 'No liquid-UOM lines in this range' : undefined}
            loading={report.isLoading}
          />
          <Card className="p-4">
            <p className="eyebrow mb-2 text-muted-foreground">Quantity by unit</p>
            {report.isLoading ? (
              <span className="text-sm text-muted-foreground">Loading…</span>
            ) : (
              <UomChips entries={data?.totals.quantityByUnitCode ?? []} emphasize />
            )}
          </Card>
        </div>
      )}

      {/* ---- Table ---- */}
      <Card>
        <CardContent className="p-0">
          <DataTable
            columns={metric === 'value' ? valueColumns : volumeColumns}
            rows={data?.rows ?? []}
            rowKey={(row) => row.key}
            loading={report.isLoading}
            error={report.isError ? 'Could not load the order summary.' : null}
            empty={
              <div className="flex flex-col items-center gap-2 p-10 text-center text-muted-foreground">
                <PackageSearch className="size-8" />
                <p>No orders in this range.</p>
              </div>
            }
          />
          {data?.pagination && (
            <div className="border-t border-border">
              <Pagination
                page={data.pagination.page}
                perPage={data.pagination.perPage}
                total={data.pagination.totalGroups}
                totalPages={data.pagination.totalPages}
                onPageChange={params.setPage}
              />
            </div>
          )}
        </CardContent>
      </Card>
    </>
  );
}
