import { formatCurrency, formatNumber } from '@sfa/shared';
import { useQuery } from '@tanstack/react-query';
import { BarChart3, Download, FileSpreadsheet } from 'lucide-react';
import {
  Bar, BarChart, CartesianGrid, Cell, ResponsiveContainer, Tooltip, XAxis, YAxis,
} from 'recharts';
import {
  Button, Card, CardContent, CardHeader, CardTitle, EmptyState, ErrorState, Field,
  Input, LoadingBlock, PageHeader, Select, StatCard,
} from '@/components/ui';
import { useListParams } from '@/hooks/useListParams';
import { apiGet, getAccessToken, parseApiError } from '@/lib/api';

/**
 * Sales reports.
 *
 * One screen covers every "… wise" report: the dimension is a dropdown rather
 * than a separate page, because retailer-wise and category-wise differ only in
 * what the rows are grouped by. The metric picker doubles as the sort, so
 * "KG wise" and "volume wise" are one click apart.
 */

type Metric = 'revenue' | 'weightKg' | 'volumeLtr' | 'quantity' | 'orders';

interface ReportRow {
  key: string;
  name: string;
  detail: string | null;
  orders: number;
  quantity: number;
  weightKg: number;
  volumeLtr: number;
  revenue: number;
  taxable: number;
  tax: number;
  sharePercent: number;
}

interface ReportResult {
  dimension: string;
  dimensionLabel: string;
  rows: ReportRow[];
  totals: Omit<ReportRow, 'key' | 'name' | 'detail' | 'sharePercent'>;
  generatedAt: string;
}

const METRICS: Array<{ value: Metric; label: string; format: (value: number) => string }> = [
  { value: 'revenue', label: 'Revenue', format: (v) => formatCurrency(v) },
  { value: 'weightKg', label: 'Weight (KG)', format: (v) => `${formatNumber(v, 3)} KG` },
  { value: 'volumeLtr', label: 'Volume (LTR)', format: (v) => `${formatNumber(v, 2)} L` },
  { value: 'quantity', label: 'Quantity', format: (v) => formatNumber(v) },
  { value: 'orders', label: 'Orders', format: (v) => formatNumber(v) },
];

function firstOfMonth(): string {
  const now = new Date();

  return new Date(now.getFullYear(), now.getMonth(), 1).toISOString().slice(0, 10);
}

export function ReportsPage() {
  const params = useListParams();

  const dimension = params.filters.dimension ?? 'retailer';
  const metric = (params.filters.metric as Metric) ?? 'revenue';
  const from = params.filters.from ?? firstOfMonth();
  const to = params.filters.to ?? new Date().toISOString().slice(0, 10);

  const dimensions = useQuery({
    queryKey: ['reports', 'dimensions'],
    queryFn: () => apiGet<Array<{ value: string; label: string }>>('/reports/dimensions'),
    staleTime: Infinity,
  });

  const report = useQuery({
    queryKey: ['reports', 'sales', dimension, metric, from, to],
    queryFn: () => apiGet<ReportResult>('/reports/sales', { dimension, from, to, sortBy: metric, limit: 200 }),
    placeholderData: (previous) => previous,
  });

  const activeMetric = METRICS.find((entry) => entry.value === metric) ?? METRICS[0]!;

  /**
   * Downloads go through fetch rather than a plain link.
   *
   * The access token lives in memory, not a cookie, so a bare <a href> would
   * arrive unauthenticated. Fetching with the header and handing the browser
   * a blob keeps the token out of the URL, where it would otherwise be logged
   * by every proxy in the path.
   */
  async function download(format: 'xlsx' | 'csv') {
    const query = new URLSearchParams({ dimension, from, to, sortBy: metric, limit: '1000' });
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
    link.download = `sales-${dimension}-${to}.${format}`;
    link.click();

    URL.revokeObjectURL(objectUrl);
  }

  const data = report.data;
  const chartData = (data?.rows ?? []).slice(0, 12).map((row) => ({
    name: row.name.length > 18 ? `${row.name.slice(0, 17)}…` : row.name,
    value: row[metric],
  }));

  return (
    <>
      <PageHeader
        title="Sales reports"
        description="Retailer, product, category, brand, area, salesperson and period — by KG, volume, quantity or revenue."
        actions={
          <>
            <Button variant="outline" onClick={() => void download('csv')} disabled={!data?.rows.length}>
              <Download /> CSV
            </Button>
            <Button onClick={() => void download('xlsx')} disabled={!data?.rows.length}>
              <FileSpreadsheet /> Excel
            </Button>
          </>
        }
      />

      <Card className="mb-4">
        <CardContent className="flex flex-wrap items-end gap-3">
          <Field label="Group by" htmlFor="dimension" className="min-w-[170px]">
            <Select
              id="dimension"
              value={dimension}
              onChange={(event) => params.update({ dimension: event.target.value })}
            >
              {(dimensions.data ?? []).map((entry) => (
                <option key={entry.value} value={entry.value}>{entry.label} wise</option>
              ))}
            </Select>
          </Field>

          <Field label="Measure by" htmlFor="metric" className="min-w-[160px]">
            <Select
              id="metric"
              value={metric}
              onChange={(event) => params.update({ metric: event.target.value })}
            >
              {METRICS.map((entry) => (
                <option key={entry.value} value={entry.value}>{entry.label}</option>
              ))}
            </Select>
          </Field>

          <Field label="From" htmlFor="from" className="w-auto">
            <Input id="from" type="date" value={from} onChange={(event) => params.update({ from: event.target.value })} />
          </Field>

          <Field label="To" htmlFor="to" className="w-auto">
            <Input id="to" type="date" value={to} onChange={(event) => params.update({ to: event.target.value })} />
          </Field>

          <Button variant="outline" onClick={params.reset}>Reset</Button>
        </CardContent>
      </Card>

      {report.isError ? (
        <ErrorState message={parseApiError(report.error).message} onRetry={() => void report.refetch()} />
      ) : (
        <>
          <div className="mb-4 grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
            <StatCard
              tone="primary"
              label="Revenue"
              value={formatCurrency(data?.totals.revenue)}
              hint={`${formatNumber(data?.totals.orders ?? 0)} orders`}
              loading={report.isLoading}
            />
            <StatCard
              tone="success"
              label="Weight sold"
              value={`${formatNumber(data?.totals.weightKg ?? 0, 1)} KG`}
              hint={`${formatNumber(data?.totals.quantity ?? 0)} units`}
              loading={report.isLoading}
            />
            <StatCard
              label="Volume sold"
              value={`${formatNumber(data?.totals.volumeLtr ?? 0, 2)} L`}
              hint="Liquid lines only"
              loading={report.isLoading}
            />
            <StatCard
              label="Tax collected"
              value={formatCurrency(data?.totals.tax)}
              hint={`Taxable ${formatCurrency(data?.totals.taxable)}`}
              loading={report.isLoading}
            />
          </div>

          <Card className="mb-4">
            <CardHeader>
              <CardTitle>
                Top {data?.dimensionLabel.toLowerCase() ?? ''} by {activeMetric.label.toLowerCase()}
              </CardTitle>
            </CardHeader>
            <CardContent className="pt-2">
              {report.isLoading ? (
                <LoadingBlock />
              ) : chartData.length === 0 ? (
                <EmptyState icon={<BarChart3 className="size-8" />} title="No data in this period" />
              ) : (
                <ResponsiveContainer width="100%" height={300}>
                  <BarChart data={chartData} margin={{ top: 8, right: 8, left: 0, bottom: 40 }}>
                    <CartesianGrid strokeDasharray="3 3" stroke="hsl(var(--border))" vertical={false} />
                    <XAxis
                      dataKey="name"
                      tick={{ fontSize: 11, fill: 'hsl(var(--muted-foreground))' }}
                      axisLine={false}
                      tickLine={false}
                      angle={-35}
                      textAnchor="end"
                      height={60}
                      interval={0}
                    />
                    <YAxis
                      tick={{ fontSize: 11, fill: 'hsl(var(--muted-foreground))' }}
                      axisLine={false}
                      tickLine={false}
                      width={70}
                      tickFormatter={(value: number) =>
                        value >= 100000 ? `${(value / 100000).toFixed(1)}L`
                          : value >= 1000 ? `${Math.round(value / 1000)}k` : String(value)
                      }
                    />
                    <Tooltip
                      cursor={{ fill: 'hsl(var(--muted))', opacity: 0.4 }}
                      content={({ active, payload, label }) =>
                        active && payload?.length ? (
                          <div className="rounded-md border border-border bg-popover p-2.5 text-xs shadow-lg">
                            <p className="mb-0.5 font-medium">{label}</p>
                            <p className="tabular">{activeMetric.format(Number(payload[0]!.value))}</p>
                          </div>
                        ) : null
                      }
                    />
                    <Bar dataKey="value" radius={[3, 3, 0, 0]}>
                      {chartData.map((_, index) => (
                        // The leading bar is highlighted; the rest share one
                        // tone so the chart reads as a ranking, not a palette.
                        <Cell key={index} fill={index === 0 ? 'hsl(var(--primary))' : 'hsl(var(--primary) / 0.45)'} />
                      ))}
                    </Bar>
                  </BarChart>
                </ResponsiveContainer>
              )}
            </CardContent>
          </Card>

          <Card>
            <CardHeader>
              <CardTitle>{data?.dimensionLabel ?? 'Report'} breakdown</CardTitle>
            </CardHeader>
            <CardContent className="p-0">
              {report.isLoading ? (
                <LoadingBlock />
              ) : (data?.rows.length ?? 0) === 0 ? (
                <EmptyState title="No sales in this period" description="Try widening the date range." />
              ) : (
                <div className="scrollbar-thin overflow-x-auto">
                  <table className="w-full text-sm">
                    <thead className="sticky top-0 bg-muted/60">
                      <tr className="eyebrow border-b border-border text-muted-foreground">
                        <th className="px-3 py-2.5 text-left">{data?.dimensionLabel}</th>
                        <th className="px-3 py-2.5 text-right">Orders</th>
                        <th className="px-3 py-2.5 text-right">Quantity</th>
                        <th className="px-3 py-2.5 text-right">Weight (KG)</th>
                        <th className="px-3 py-2.5 text-right">Volume (L)</th>
                        <th className="px-3 py-2.5 text-right">Taxable</th>
                        <th className="px-3 py-2.5 text-right">Tax</th>
                        <th className="px-3 py-2.5 text-right">Revenue</th>
                        <th className="px-3 py-2.5 text-right">Share</th>
                      </tr>
                    </thead>
                    <tbody>
                      {data?.rows.map((row) => (
                        <tr key={row.key} className="border-b border-border/60 last:border-0 hover:bg-muted/40">
                          <td className="px-3 py-2">
                            <p className="font-medium">{row.name}</p>
                            {row.detail && <p className="text-xs text-muted-foreground">{row.detail}</p>}
                          </td>
                          <td className="px-3 py-2 text-right tabular">{formatNumber(row.orders)}</td>
                          <td className="px-3 py-2 text-right tabular">{formatNumber(row.quantity)}</td>
                          <td className="px-3 py-2 text-right tabular">{formatNumber(row.weightKg, 3)}</td>
                          <td className="px-3 py-2 text-right tabular">
                            {row.volumeLtr > 0 ? formatNumber(row.volumeLtr, 2) : <span className="text-muted-foreground">—</span>}
                          </td>
                          <td className="px-3 py-2 text-right tabular">{formatCurrency(row.taxable, false)}</td>
                          <td className="px-3 py-2 text-right tabular">{formatCurrency(row.tax, false)}</td>
                          <td className="px-3 py-2 text-right font-medium tabular">{formatCurrency(row.revenue)}</td>
                          <td className="px-3 py-2 text-right tabular text-muted-foreground">
                            {row.sharePercent.toFixed(1)}%
                          </td>
                        </tr>
                      ))}
                    </tbody>
                    <tfoot>
                      <tr className="border-t-2 border-border bg-muted/50 font-semibold">
                        <td className="px-3 py-2.5">Total</td>
                        <td className="px-3 py-2.5 text-right tabular">{formatNumber(data?.totals.orders ?? 0)}</td>
                        <td className="px-3 py-2.5 text-right tabular">{formatNumber(data?.totals.quantity ?? 0)}</td>
                        <td className="px-3 py-2.5 text-right tabular">{formatNumber(data?.totals.weightKg ?? 0, 3)}</td>
                        <td className="px-3 py-2.5 text-right tabular">{formatNumber(data?.totals.volumeLtr ?? 0, 2)}</td>
                        <td className="px-3 py-2.5 text-right tabular">{formatCurrency(data?.totals.taxable, false)}</td>
                        <td className="px-3 py-2.5 text-right tabular">{formatCurrency(data?.totals.tax, false)}</td>
                        <td className="px-3 py-2.5 text-right tabular">{formatCurrency(data?.totals.revenue)}</td>
                        <td className="px-3 py-2.5 text-right tabular">100%</td>
                      </tr>
                    </tfoot>
                  </table>
                </div>
              )}
            </CardContent>
          </Card>
        </>
      )}
    </>
  );
}
