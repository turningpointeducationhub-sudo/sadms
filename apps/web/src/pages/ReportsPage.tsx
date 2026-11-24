import { formatCurrency, formatNumber } from '@sfa/shared';
import { keepPreviousData, useQuery } from '@tanstack/react-query';
import { BarChart3, Download, FileSpreadsheet, Filter, Info, RotateCcw, X } from 'lucide-react';
import * as React from 'react';
import { useSearchParams } from 'react-router-dom';
import {
  Bar, BarChart, CartesianGrid, Cell, ResponsiveContainer, Tooltip, XAxis, YAxis,
} from 'recharts';
import { toast } from 'sonner';
import { optionLabel, ReportFilterPicker, StatusBadge, type FilterOption } from '@/components/reports/ReportFilterPicker';
import {
  Badge, Button, Card, CardContent, CardHeader, CardTitle, EmptyState, ErrorState, Field,
  Input, LoadingBlock, PageHeader, Pagination, Select, StatCard,
} from '@/components/ui';
import { screenLocale, useT, type MessageKey } from '@/i18n';
import { apiGet, getAccessToken, parseApiError } from '@/lib/api';
import { cn } from '@/lib/utils';

/**
 * Sales reports (P34: separate filters).
 *
 * One screen covers every "… wise" report: "Group by" says how the matching sales are organised and "Measure by" which
 * figure ranks them (both apply at once and keep the applied filters). The nine filters and the period are a DRAFT until
 * Apply filters: the cards, chart, table and downloads always show the last applied filters, which are what the chips
 * list (taken from the server's own answer, so a label can never describe other numbers). Filtering, grouping, totals,
 * option lists, CSV and Excel all run on the server (GET /reports/sales-report*).
 *
 * The applied state lives in the URL, so a report can be bookmarked or shared. Old bookmarks with only from/to still open
 * as a custom range.
 */

type Metric = 'revenue' | 'weightKg' | 'volumeLtr' | 'quantity' | 'orders';
type Period = 'today' | 'yesterday' | 'thisWeek' | 'thisMonth' | 'lastMonth' | 'custom';
type UnitQty = { unitCode: string; quantity: number };

interface ReportRow {
  key: string;
  name: string;
  detail: string | null;
  status: FilterOption['status'];
  periodStart: string | null;
  periodEnd: string | null;
  orders: number;
  /** Quantity in the ONE unit being compared (quantityUnit); null when no single unit applies. Never a sum across units. */
  quantity: number | null;
  quantityByUnitCode: UnitQty[];
  weightKg: number;
  volumeLtr: number;
  revenue: number;
  taxable: number;
  tax: number;
  sharePercent: number;
}

interface AppliedFilter {
  param: FilterParam;
  type: string;
  label: string;
  values: Array<FilterOption & { found: boolean }>;
}

interface ReportResult {
  dimension: string;
  dimensionLabel: string;
  metric: Metric;
  period: Period;
  from: string;
  to: string;
  quantityUnit: string | null;
  quantityUnits: string[];
  quantityUnitRequired: boolean;
  appliedFilters: AppliedFilter[];
  revenueBasis: 'orderTotal' | 'matchingLines';
  rows: ReportRow[];
  chart: Array<{ key: string; name: string; value: number }>;
  totals: Omit<ReportRow, 'key' | 'name' | 'detail' | 'status' | 'periodStart' | 'periodEnd' | 'sharePercent'> & { roundOffExcluded: number };
  pagination: { page: number; perPage: number; totalGroups: number; totalPages: number };
  generatedAt: string;
}

export const FILTERS = [
  { param: 'retailerIds', type: 'retailer', label: 'sr.f.retailer', search: 'sr.search.retailer' },
  { param: 'productIds', type: 'product', label: 'sr.f.product', search: 'sr.search.product' },
  { param: 'categoryIds', type: 'category', label: 'sr.f.category', search: 'sr.search.other' },
  { param: 'brandIds', type: 'brand', label: 'sr.f.brand', search: 'sr.search.other' },
  { param: 'areaIds', type: 'area', label: 'sr.f.area', search: 'sr.search.other' },
  { param: 'routeIds', type: 'route', label: 'sr.f.route', search: 'sr.search.other' },
  { param: 'salesExecutiveIds', type: 'salesExecutive', label: 'sr.f.salesExecutive', search: 'sr.search.other' },
  { param: 'shopTypes', type: 'shopType', label: 'sr.f.shopType', search: 'sr.search.other' },
  { param: 'stateCodes', type: 'state', label: 'sr.f.state', search: 'sr.search.other' },
] as const satisfies ReadonlyArray<{ param: string; type: string; label: MessageKey; search: MessageKey }>;
type FilterParam = (typeof FILTERS)[number]['param'];

/**
 * `by` is the whole "… wise" phrase in each language. It is a separate message, not "{label}" + a suffix, because Hindi
 * and Marathi change the word itself (तारीख → तारखेनुसार, महीना → महीने के अनुसार).
 */
const DIMENSIONS: Array<{ value: string; label: MessageKey; by: MessageKey; time?: boolean }> = [
  { value: 'retailer', label: 'sr.f.retailer', by: 'sr.by.retailer' }, { value: 'product', label: 'sr.f.product', by: 'sr.by.product' },
  { value: 'category', label: 'sr.f.category', by: 'sr.by.category' }, { value: 'brand', label: 'sr.f.brand', by: 'sr.by.brand' },
  { value: 'area', label: 'sr.f.area', by: 'sr.by.area' }, { value: 'route', label: 'sr.f.route', by: 'sr.by.route' },
  { value: 'salesExecutive', label: 'sr.f.salesExecutive', by: 'sr.by.salesExecutive' },
  { value: 'shopType', label: 'sr.f.shopType', by: 'sr.by.shopType' }, { value: 'state', label: 'sr.f.state', by: 'sr.by.state' },
  { value: 'date', label: 'sr.g.date', by: 'sr.by.date', time: true }, { value: 'week', label: 'sr.g.week', by: 'sr.by.week', time: true },
  { value: 'month', label: 'sr.g.month', by: 'sr.by.month', time: true },
];

/** `by` = "by revenue" etc. as one phrase per language (Marathi: विक्री रकमेनुसार, not विक्री रक्कमनुसार). */
const METRICS: Array<{ value: Metric; label: MessageKey; by: MessageKey; format: (v: number) => string }> = [
  { value: 'revenue', label: 'sr.m.revenue', by: 'sr.byM.revenue', format: (v) => formatCurrency(v) },
  { value: 'weightKg', label: 'sr.m.weightKg', by: 'sr.byM.weightKg', format: (v) => `${formatNumber(v, 3)} KG` },
  { value: 'volumeLtr', label: 'sr.m.volumeLtr', by: 'sr.byM.volumeLtr', format: (v) => `${formatNumber(v, 2)} L` },
  { value: 'quantity', label: 'sr.m.quantity', by: 'sr.byM.quantity', format: (v) => qty(v) },
  { value: 'orders', label: 'sr.m.orders', by: 'sr.byM.orders', format: (v) => formatNumber(v) },
];

const PERIODS: Array<{ value: Period; label: MessageKey }> = [
  { value: 'today', label: 'sr.p.today' }, { value: 'yesterday', label: 'sr.p.yesterday' },
  { value: 'thisWeek', label: 'sr.p.thisWeek' }, { value: 'thisMonth', label: 'sr.p.thisMonth' },
  { value: 'lastMonth', label: 'sr.p.lastMonth' }, { value: 'custom', label: 'sr.p.custom' },
];

/** The documented defaults Reset returns to (the server applies the same when a parameter is absent). */
export const DEFAULTS = { period: 'thisMonth' as Period, dimension: 'retailer', metric: 'revenue' as Metric };
const PER_PAGE = 50;

function qty(v: number): string {
  return Number(v ?? 0).toLocaleString('en-IN', { maximumFractionDigits: 3 });
}


/** Today's date in India, whatever the device's own time zone. */
export function istToday(now: Date = new Date()): string {
  return new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Kolkata', year: 'numeric', month: '2-digit', day: '2-digit' }).format(now);
}

function shift(date: string, days: number): string {
  const d = new Date(`${date}T00:00:00Z`);
  d.setUTCDate(d.getUTCDate() + days);

  return d.toISOString().slice(0, 10);
}

/** Same calendar arithmetic as SalesReportService::periodRange (Monday–Sunday weeks, India dates). */
export function presetRange(period: Exclude<Period, 'custom'>, today: string): [string, string] {
  const [y, m] = today.split('-').map(Number) as [number, number];
  const weekday = (new Date(`${today}T00:00:00Z`).getUTCDay() + 6) % 7; // Monday = 0
  switch (period) {
    case 'today': return [today, today];
    case 'yesterday': return [shift(today, -1), shift(today, -1)];
    case 'thisWeek': return [shift(today, -weekday), today];
    case 'thisMonth': return [`${today.slice(0, 7)}-01`, today];
    case 'lastMonth':
      return [new Date(Date.UTC(y, m - 2, 1)).toISOString().slice(0, 10), new Date(Date.UTC(y, m - 1, 0)).toISOString().slice(0, 10)];
  }
}

function fmtDate(date: string, opts: Intl.DateTimeFormatOptions = { day: '2-digit', month: 'short', year: 'numeric' }): string {
  return new Date(`${date}T00:00:00Z`).toLocaleDateString(screenLocale(), { ...opts, timeZone: 'UTC' });
}

function isDate(v: string): boolean {
  if (!/^\d{4}-\d{2}-\d{2}$/.test(v)) return false;
  const d = new Date(`${v}T00:00:00Z`);

  return !Number.isNaN(d.getTime()) && d.toISOString().slice(0, 10) === v;
}

/** Period bounds of a chart key (date / week / month), so it can be written in the interface language. */
function periodOf(key: string, dimension: string): { periodStart: string | null; periodEnd: string | null } {
  if (dimension === 'date') return { periodStart: key, periodEnd: key };
  if (dimension === 'week') return { periodStart: key, periodEnd: shift(key, 6) };
  if (dimension === 'month' && /^\d{4}-\d{2}$/.test(key)) return { periodStart: `${key}-01`, periodEnd: null };

  return { periodStart: null, periodEnd: null };
}

/** A row's name on screen: period rows in the interface language; everything else exactly as stored. */
function rowName(row: { key: string; name: string; periodStart?: string | null; periodEnd?: string | null }, dimension: string, t: ReturnType<typeof useT>): string {
  if (row.key === '__unassigned__') return t('sr.unassigned');
  if (dimension === 'date' && row.periodStart) return fmtDate(row.periodStart, { day: '2-digit', month: 'short', year: 'numeric', weekday: 'short' });
  if (dimension === 'week' && row.periodStart && row.periodEnd) return `${fmtDate(row.periodStart, { day: '2-digit', month: 'short' })} – ${fmtDate(row.periodEnd)}`;
  if (dimension === 'month' && row.periodStart) return fmtDate(row.periodStart, { month: 'long', year: 'numeric' });

  return row.name;
}

// ------------------------------------------------------------------------------------------------ applied state (URL)

interface Applied {
  dimension: string;
  metric: Metric;
  /** Measure by Quantity only: the one unit to rank and chart by ('' = none chosen). */
  unit: string;
  period: Period;
  from: string;
  to: string;
  filters: Partial<Record<FilterParam, string[]>>;
  page: number;
}

function readApplied(sp: URLSearchParams): Applied {
  const filters: Applied['filters'] = {};
  for (const f of FILTERS) {
    const values = sp.getAll(f.param).filter(Boolean);
    if (values.length) filters[f.param] = values;
  }
  const from = sp.get('from') ?? '';
  const to = sp.get('to') ?? '';

  return {
    dimension: sp.get('dimension') ?? DEFAULTS.dimension,
    metric: (sp.get('metric') as Metric | null) ?? DEFAULTS.metric,
    unit: sp.get('unit') ?? '',
    period: (sp.get('period') as Period | null) ?? (from || to ? 'custom' : DEFAULTS.period),
    from,
    to,
    filters,
    page: Math.max(1, Number(sp.get('page') ?? 1) || 1),
  };
}

function writeApplied(a: Applied): URLSearchParams {
  const sp = new URLSearchParams();
  if (a.dimension !== DEFAULTS.dimension) sp.set('dimension', a.dimension);
  if (a.metric !== DEFAULTS.metric) sp.set('metric', a.metric);
  if (a.metric === 'quantity' && a.unit) sp.set('unit', a.unit);
  if (a.period !== DEFAULTS.period) sp.set('period', a.period);
  if (a.period === 'custom') { sp.set('from', a.from); sp.set('to', a.to); }
  for (const f of FILTERS) for (const v of a.filters[f.param] ?? []) sp.append(f.param, v);
  if (a.page > 1) sp.set('page', String(a.page));

  return sp;
}

/** The query the server gets — the same for the screen and the downloads (minus paging). */
function apiQuery(a: Applied): Record<string, string | string[]> {
  const q: Record<string, string | string[]> = { dimension: a.dimension, metric: a.metric, period: a.period };
  if (a.metric === 'quantity' && a.unit) q.unit = a.unit;
  if (a.period === 'custom') { q.from = a.from; q.to = a.to; }
  for (const f of FILTERS) if (a.filters[f.param]?.length) q[f.param] = a.filters[f.param]!;

  return q;
}

function toSearch(q: Record<string, string | string[]>): string {
  const sp = new URLSearchParams();
  for (const [k, v] of Object.entries(q)) {
    if (Array.isArray(v)) v.forEach((x) => sp.append(`${k}[]`, x)); else sp.set(k, v);
  }

  return sp.toString();
}

// ------------------------------------------------------------------------------------------------ draft

interface Draft {
  period: Period;
  from: string;
  to: string;
  filters: Partial<Record<FilterParam, string[]>>;
}

const draftOf = (a: Applied): Draft => ({ period: a.period, from: a.from, to: a.to, filters: a.filters });
const draftKey = (d: Draft): string => JSON.stringify([d.period, d.period === 'custom' ? [d.from, d.to] : null,
  FILTERS.map((f) => [...(d.filters[f.param] ?? [])].sort())]);

export function ReportsPage() {
  const t = useT();
  const [searchParams, setSearchParams] = useSearchParams();
  const applied = React.useMemo(() => readApplied(searchParams), [searchParams]);
  const appliedDraftKey = draftKey(draftOf(applied));
  const [draft, setDraft] = React.useState<Draft>(() => draftOf(applied));
  const [labels, setLabels] = React.useState<Record<string, FilterOption & { found?: boolean }>>({});
  const [showErrors, setShowErrors] = React.useState(false);
  const [panelOpen, setPanelOpen] = React.useState(false);
  const [exporting, setExporting] = React.useState<'csv' | 'xlsx' | null>(null);

  // A new applied state (Apply, Reset, a removed chip, back/forward) becomes the draft. Group by, Measure by and paging
  // do not touch an unapplied draft.
  React.useEffect(() => { setDraft(draftOf(readApplied(searchParams))); setShowErrors(false); }, [appliedDraftKey]); // eslint-disable-line react-hooks/exhaustive-deps

  const query = apiQuery(applied);
  const report = useQuery({
    queryKey: ['sales-report', query, applied.page],
    queryFn: () => apiGet<ReportResult>('/reports/sales-report', { ...query, page: applied.page, perPage: PER_PAGE }),
    placeholderData: keepPreviousData,
  });
  const data = report.data;
  const stale = report.isPlaceholderData;

  // The server's labels for applied values, so the draft pickers can name them.
  React.useEffect(() => {
    if (!data) return;
    setLabels((prev) => {
      const next = { ...prev };
      for (const f of data.appliedFilters) for (const v of f.values) next[`${f.param}|${v.id}`] = v;

      return next;
    });
  }, [data]);

  const dirty = draftKey(draft) !== appliedDraftKey;
  const today = istToday();
  const draftRange: [string, string] | null = draft.period === 'custom' ? null : presetRange(draft.period, today);
  const dateErrors: { from?: string; to?: string } = {};
  if (draft.period === 'custom') {
    if (!isDate(draft.from)) dateErrors.from = t('sr.dateError.missing');
    if (!isDate(draft.to)) dateErrors.to = t('sr.dateError.missing');
    if (!dateErrors.from && !dateErrors.to && draft.from > draft.to) dateErrors.to = t('sr.dateError.order');
  }
  const serverErrors = report.isError ? (parseApiError(report.error).details ?? {}) : {};

  const go = (next: Partial<Applied>) => setSearchParams(writeApplied({ ...applied, ...next }));

  function apply() {
    if (dateErrors.from || dateErrors.to) { setShowErrors(true); return; }
    go({ period: draft.period, from: draft.from, to: draft.to, filters: draft.filters, page: 1 });
    setPanelOpen(false);
  }

  function reset() {
    setSearchParams(new URLSearchParams());
    setDraft({ period: DEFAULTS.period, from: '', to: '', filters: {} });
    setShowErrors(false);
  }

  function removeApplied(param: FilterParam, id: string) {
    const values = (applied.filters[param] ?? []).filter((v) => v !== id);
    go({ filters: { ...applied.filters, [param]: values.length ? values : undefined }, page: 1 });
  }

  function setPeriod(period: Period) {
    // Switching to Custom starts from the range that was showing, so From/To are never blank by surprise.
    if (period === 'custom' && draft.period !== 'custom') {
      const [from, to] = presetRange(draft.period, today);
      setDraft((d) => ({ ...d, period, from: d.from || from, to: d.to || to }));
    } else {
      setDraft((d) => ({ ...d, period }));
    }
  }

  const pickerValue = (param: FilterParam): FilterOption[] =>
    (draft.filters[param] ?? []).map((id) => labels[`${param}|${id}`] ?? { id, label: '…', detail: null, status: null });

  function setPicker(param: FilterParam, options: FilterOption[]) {
    setLabels((prev) => {
      const next = { ...prev };
      for (const o of options) next[`${param}|${o.id}`] = o;

      return next;
    });
    setDraft((d) => ({ ...d, filters: { ...d.filters, [param]: options.length ? options.map((o) => o.id) : undefined } }));
  }

  /**
   * Downloads go through fetch, not a link: the access token is in memory, not a cookie, and must stay out of URLs.
   * They always use the APPLIED filters, and are disabled while the draft differs, so a download is always what is on
   * screen.
   */
  async function download(format: 'csv' | 'xlsx') {
    setExporting(format);
    try {
      const url = `${import.meta.env.VITE_API_URL}/reports/sales-report/export.${format}?${toSearch(query)}`;
      const response = await fetch(url, { headers: { Authorization: `Bearer ${getAccessToken() ?? ''}` }, credentials: 'include' });
      if (!response.ok) {
        const body = await response.json().catch(() => null);
        throw new Error(body?.error?.message ?? t('sr.downloadError'));
      }
      const blob = await response.blob();
      const objectUrl = URL.createObjectURL(blob);
      const link = document.createElement('a');
      link.href = objectUrl;
      link.download = `sales-report-${applied.dimension}-${data?.from ?? ''}-to-${data?.to ?? ''}.${format}`;
      link.click();
      URL.revokeObjectURL(objectUrl);
    } catch (error) {
      toast.error(error instanceof Error ? error.message : t('sr.downloadError'));
    } finally {
      setExporting(null);
    }
  }

  const dim = DIMENSIONS.find((d) => d.value === applied.dimension) ?? DIMENSIONS[0]!;
  const activeMetric = METRICS.find((m) => m.value === applied.metric) ?? METRICS[0]!;
  const dimLabel = t(dim.label);
  const dimBy = t(dim.by);
  // Quantity is always shown in one named unit; with several units and none chosen nothing is ranked or charted.
  const quantityUnit = applied.metric === 'quantity' ? data?.quantityUnit ?? null : null;
  const metricLabel = quantityUnit ? `${t(activeMetric.label)} (${quantityUnit})` : t(activeMetric.label);
  const metricBy = quantityUnit ? `${t(activeMetric.by)} (${quantityUnit})` : t(activeMetric.by);
  const formatValue = (v: number) => (quantityUnit ? `${qty(v)} ${quantityUnit}` : activeMetric.format(v));
  const needsUnit = applied.metric === 'quantity' && !!data?.quantityUnitRequired;
  const canExport = !!data && !stale && !dirty && data.rows.length > 0 && !exporting;
  const draftFilterCount = FILTERS.reduce((n, f) => n + (draft.filters[f.param]?.length ? 1 : 0), 0);
  const chartData = data ? data.chart.map((c) => {
    const name = rowName({ key: c.key, name: c.name, ...periodOf(c.key, data.dimension) }, data.dimension, t);

    return { name: name.length > 18 ? `${name.slice(0, 17)}…` : name, full: name, value: c.value };
  }) : [];
  const periodName = (p: Period) => t(PERIODS.find((x) => x.value === p)?.label ?? 'sr.p.custom');
  const exportTitle = dirty ? t('sr.exportBlocked') : undefined;

  return (
    <>
      <PageHeader
        title={t('sr.title')}
        description={t('sr.subtitle')}
        actions={
          <>
            <Button variant="outline" onClick={() => void download('csv')} disabled={!canExport} title={exportTitle}>
              <Download /> {exporting === 'csv' ? t('sr.loading') : 'CSV'}
            </Button>
            <Button onClick={() => void download('xlsx')} disabled={!canExport} title={exportTitle}>
              <FileSpreadsheet /> {exporting === 'xlsx' ? t('sr.loading') : 'Excel'}
            </Button>
          </>
        }
      />

      {/* ------------------------------------------------------------------ filters (a draft until Apply) */}
      <Card className="mb-4">
        <CardHeader className="flex flex-row items-center justify-between gap-2 space-y-0 pb-2">
          <CardTitle className="flex items-center gap-2 text-base">
            <Filter className="size-4" /> {t('sr.filters')}
            {draftFilterCount > 0 && <Badge tone="info">{draftFilterCount}</Badge>}
          </CardTitle>
          <Button
            type="button"
            variant="outline"
            size="sm"
            className="md:hidden"
            aria-expanded={panelOpen}
            aria-controls="sr-filter-panel"
            onClick={() => setPanelOpen((o) => !o)}
          >
            {panelOpen ? t('sr.hideFilters') : t('sr.showFilters')}
          </Button>
        </CardHeader>
        <CardContent id="sr-filter-panel" className={cn('space-y-4 md:block', panelOpen ? 'block' : 'hidden')}>
          <div className="grid gap-3 sm:grid-cols-3">
            <Field label={t('sr.period')} htmlFor="sr-period" hint={draftRange ? `${fmtDate(draftRange[0])} – ${fmtDate(draftRange[1])}` : undefined}>
              <Select id="sr-period" value={draft.period} onChange={(e) => setPeriod(e.target.value as Period)}>
                {PERIODS.map((p) => <option key={p.value} value={p.value}>{t(p.label)}</option>)}
              </Select>
            </Field>
            <Field label={t('sr.from')} htmlFor="sr-from" error={showErrors ? dateErrors.from : serverErrors.from?.[0]}>
              <Input id="sr-from" type="date" value={draft.period === 'custom' ? draft.from : draftRange?.[0] ?? ''}
                disabled={draft.period !== 'custom'} max={draft.to || undefined}
                onChange={(e) => setDraft((d) => ({ ...d, from: e.target.value }))} />
            </Field>
            <Field label={t('sr.to')} htmlFor="sr-to" error={showErrors ? dateErrors.to : serverErrors.to?.[0]}>
              <Input id="sr-to" type="date" value={draft.period === 'custom' ? draft.to : draftRange?.[1] ?? ''}
                disabled={draft.period !== 'custom'} min={draft.from || undefined}
                onChange={(e) => setDraft((d) => ({ ...d, to: e.target.value }))} />
            </Field>
          </div>

          <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
            {FILTERS.map((f) => (
              <ReportFilterPicker
                key={f.param}
                type={f.type}
                label={t(f.label)}
                placeholder={t(f.search)}
                value={pickerValue(f.param)}
                onChange={(next) => setPicker(f.param, next)}
              />
            ))}
          </div>

          <div className="sticky bottom-[calc(3.5rem+env(safe-area-inset-bottom))] z-20 -mx-5 flex flex-wrap items-center gap-2 border-t border-border bg-card px-5 py-3 md:static md:mx-0 md:border-0 md:px-0 md:py-0">
            <Button type="button" onClick={apply} disabled={!dirty && !report.isError}>{t('sr.apply')}</Button>
            <Button type="button" variant="outline" onClick={reset}><RotateCcw /> {t('sr.reset')}</Button>
            {dirty && <p role="status" className="min-w-0 basis-full text-xs font-medium text-warning sm:basis-auto sm:flex-1">{t('sr.unapplied')}</p>}
          </div>
        </CardContent>
        {dirty && !panelOpen && (
          <p role="status" className="px-5 pb-3 text-xs font-medium text-warning md:hidden">{t('sr.unapplied')}</p>
        )}
      </Card>

      {/* ------------------------------------------------------------------ view: group / measure, applied range + chips */}
      <Card className="mb-4">
        <CardContent className="space-y-3 pt-4">
          <div className="grid gap-3 sm:flex sm:flex-wrap sm:items-end">
            <Field label={t('sr.groupBy')} htmlFor="dimension" className="sm:min-w-[190px]">
              <Select id="dimension" value={applied.dimension} onChange={(e) => go({ dimension: e.target.value, page: 1 })}>
                {DIMENSIONS.map((d) => <option key={d.value} value={d.value}>{t(d.by)}</option>)}
              </Select>
            </Field>
            <Field label={t('sr.measureBy')} htmlFor="metric" className="sm:min-w-[170px]">
              <Select id="metric" value={applied.metric} onChange={(e) => go({ metric: e.target.value as Metric, unit: '', page: 1 })}>
                {METRICS.map((m) => <option key={m.value} value={m.value}>{t(m.label)}</option>)}
              </Select>
            </Field>
            {/* Unit only for Quantity: one unit is used automatically and shown; several need a choice */}
            {applied.metric === 'quantity' && data && data.quantityUnits.length === 1 && (
              <Field label={t('sr.quantityUnit')} htmlFor="unit" className="sm:w-[140px]">
                <Input id="unit" value={data.quantityUnits[0]} readOnly title={t('sr.quantityOnlyUnit')} className="bg-muted" />
              </Field>
            )}
            {applied.metric === 'quantity' && data && data.quantityUnits.length > 1 && (
              <Field label={t('sr.quantityUnit')} htmlFor="unit" className="sm:min-w-[140px]">
                <Select id="unit" value={data.quantityUnit ?? ''} onChange={(e) => go({ unit: e.target.value, page: 1 })}>
                  <option value="" disabled>{t('sr.quantityPick')}</option>
                  {data.quantityUnits.map((u) => <option key={u} value={u}>{u}</option>)}
                </Select>
              </Field>
            )}
          </div>
          <p className="text-xs text-muted-foreground">{t('sr.viewHelp')}</p>

          {data && (
            <div className="space-y-2 text-sm" aria-live="polite">
              <p>
                <span className="text-muted-foreground">{t('sr.reportFor')} </span>
                <span className="font-semibold" data-testid="applied-range">{fmtDate(data.from)} – {fmtDate(data.to)}</span>
                <span className="text-muted-foreground"> · {periodName(data.period)} · {t('sr.indiaTime')}</span>
                {stale && <span className="ml-2 text-xs text-muted-foreground">{t('sr.updating')}</span>}
              </p>
              <div className="flex flex-wrap items-center gap-1.5" data-testid="active-filters">
                <span className="text-xs text-muted-foreground">{t('sr.activeFilters')}:</span>
                {data.appliedFilters.length === 0 && <span className="text-xs">{t('sr.noFilters')}</span>}
                {data.appliedFilters.flatMap((f) => f.values.map((v) => {
                  const fl = FILTERS.find((x) => x.param === f.param);
                  const text = `${fl ? t(fl.label) : f.label}: ${optionLabel(v, t)}`;

                  return (
                    <span key={`${f.param}|${v.id}`} className="inline-flex max-w-full items-center gap-1 rounded-full border border-primary/40 bg-primary/5 py-0.5 pl-2.5 pr-1 text-xs">
                      <span className="truncate">{text}</span>
                      <StatusBadge status={v.status} />
                      <button type="button" className="rounded-full p-0.5 hover:bg-muted" aria-label={t('sr.removeFilter', { label: text })}
                        onClick={() => removeApplied(f.param, v.id)} disabled={stale}>
                        <X className="size-3" />
                      </button>
                    </span>
                  );
                }))}
              </div>
            </div>
          )}
        </CardContent>
      </Card>

      {report.isError && !data ? (
        <ErrorState message={parseApiError(report.error).message} onRetry={() => void report.refetch()} />
      ) : (
        <div className={cn('transition-opacity', stale && 'pointer-events-none opacity-50')} aria-busy={stale}>
          {report.isError && (
            <p role="alert" className="mb-3 rounded-md border border-destructive/40 bg-destructive/5 px-3 py-2 text-sm text-destructive">
              {parseApiError(report.error).message} {t('sr.lastGoodShown')}
            </p>
          )}
          <div className="mb-4 grid gap-3 sm:grid-cols-2 xl:grid-cols-5">
            <StatCard tone="primary" label={t('sr.card.revenue')} value={formatCurrency(data?.totals.revenue)}
              hint={t('sr.card.orders', { n: formatNumber(data?.totals.orders ?? 0) })} loading={report.isLoading} />
            <StatCard tone="success" label={t('sr.card.weight')} value={`${formatNumber(data?.totals.weightKg ?? 0, 1)} KG`}
              wrapLabel loading={report.isLoading} />
            {/* One line per unit (KG, LTR, PCS, BAG …): quantities of different units are never added together. */}
            <StatCard label={t('sr.card.quantity')} wrapLabel wrapValue loading={report.isLoading}
              value={data && data.totals.quantityByUnitCode.length > 0 ? (
                <span className="flex flex-wrap gap-x-3 gap-y-0.5 text-lg leading-snug">
                  {data.totals.quantityByUnitCode.map((u) => (
                    <span key={u.unitCode} className="whitespace-nowrap tabular">{qty(u.quantity)} {u.unitCode}</span>
                  ))}
                </span>
              ) : '—'} />
            <StatCard label={t('sr.card.volume')} wrapLabel value={`${formatNumber(data?.totals.volumeLtr ?? 0, 2)} L`}
              hint={t('sr.card.volumeHint')} loading={report.isLoading} />
            <StatCard label={t('sr.card.tax')} value={formatCurrency(data?.totals.tax)}
              hint={t('sr.card.taxable', { amount: formatCurrency(data?.totals.taxable) })} loading={report.isLoading} />
          </div>

          {data?.revenueBasis === 'matchingLines' && (
            <p className="mb-4 flex items-start gap-2 text-xs text-muted-foreground">
              <Info className="mt-0.5 size-3.5 shrink-0" />
              <span>
                {t('sr.lineBasis')}
                {data.totals.roundOffExcluded !== 0 && ` ${t('sr.roundOff', { amount: formatCurrency(data.totals.roundOffExcluded) })}`}
              </span>
            </p>
          )}

          <Card className="mb-4">
            <CardHeader>
              <CardTitle>
                {dim.time ? t('sr.chartTime', { metric: metricLabel, byDim: dimBy }) : t('sr.chartTop', { dim: dimLabel, byMetric: metricBy })}
              </CardTitle>
            </CardHeader>
            <CardContent className="pt-2">
              {report.isLoading ? (
                <LoadingBlock />
              ) : needsUnit && data ? (
                <div role="status" className="rounded-md border border-warning/40 bg-warning/5 p-4 text-sm">
                  <p className="mb-3">{t('sr.quantityChooseUnit', { units: data.quantityUnits.join(', ') })}</p>
                  <div className="flex flex-wrap gap-2">
                    {data.quantityUnits.map((u) => (
                      <Button key={u} type="button" size="sm" variant="outline" onClick={() => go({ unit: u, page: 1 })}>{u}</Button>
                    ))}
                  </div>
                </div>
              ) : chartData.length === 0 ? (
                <EmptyState icon={<BarChart3 className="size-8" />} title={t('sr.empty')} description={t('sr.emptyHint')} />
              ) : (
                <ResponsiveContainer width="100%" height={300}>
                  <BarChart data={chartData} margin={{ top: 8, right: 8, left: 0, bottom: 40 }}>
                    <CartesianGrid strokeDasharray="3 3" stroke="hsl(var(--border))" vertical={false} />
                    <XAxis dataKey="name" tick={{ fontSize: 11, fill: 'hsl(var(--muted-foreground))' }} axisLine={false} tickLine={false}
                      angle={-35} textAnchor="end" height={60} interval={chartData.length > 16 ? 'preserveStartEnd' : 0} />
                    <YAxis tick={{ fontSize: 11, fill: 'hsl(var(--muted-foreground))' }} axisLine={false} tickLine={false} width={70}
                      tickFormatter={(value: number) =>
                        value >= 100000 ? `${(value / 100000).toFixed(1)}L` : value >= 1000 ? `${Math.round(value / 1000)}k` : String(value)} />
                    <Tooltip
                      cursor={{ fill: 'hsl(var(--muted))', opacity: 0.4 }}
                      content={({ active, payload }) =>
                        active && payload?.length ? (
                          <div className="rounded-md border border-border bg-popover p-2.5 text-xs shadow-lg">
                            <p className="mb-0.5 font-medium">{(payload[0]!.payload as { full: string }).full}</p>
                            <p className="tabular">{formatValue(Number(payload[0]!.value))}</p>
                          </div>
                        ) : null}
                    />
                    <Bar dataKey="value" radius={[3, 3, 0, 0]}>
                      {chartData.map((_, index) => (
                        // A ranking highlights its leader; a time series reads as one tone.
                        <Cell key={index} fill={!dim.time && index === 0 ? 'hsl(var(--primary))' : 'hsl(var(--primary) / 0.45)'} />
                      ))}
                    </Bar>
                  </BarChart>
                </ResponsiveContainer>
              )}
            </CardContent>
          </Card>

          <Card>
            <CardHeader>
              <CardTitle>{t('sr.breakdown', { byDim: dimBy })}</CardTitle>
            </CardHeader>
            <CardContent className="p-0">
              {report.isLoading ? (
                <LoadingBlock />
              ) : !data || data.rows.length === 0 ? (
                <EmptyState title={t('sr.empty')} description={t('sr.emptyHint')} />
              ) : (
                <>
                  <div className="scrollbar-thin overflow-x-auto">
                    <table className="w-full text-sm">
                      <thead className="sticky top-0 bg-muted/60">
                        <tr className="eyebrow border-b border-border text-muted-foreground">
                          <th className="min-w-[11rem] px-3 py-2.5 text-left">{dimLabel}</th>
                          <th className="px-3 py-2.5 text-right">{t('sr.t.orders')}</th>
                          <th className="px-3 py-2.5 text-right">{t('sr.t.quantity')}</th>
                          <th className="px-3 py-2.5 text-right">{t('sr.t.weight')}</th>
                          <th className="px-3 py-2.5 text-right">{t('sr.t.volume')}</th>
                          <th className="px-3 py-2.5 text-right">{t('sr.t.taxable')}</th>
                          <th className="px-3 py-2.5 text-right">{t('sr.t.tax')}</th>
                          <th className="px-3 py-2.5 text-right">{t('sr.t.revenue')}</th>
                          <th className="px-3 py-2.5 text-right">{t('sr.t.share')}</th>
                        </tr>
                      </thead>
                      <tbody>
                        {data.rows.map((row) => (
                          <tr key={row.key} className="border-b border-border/60 last:border-0 hover:bg-muted/40">
                            <td className="px-3 py-2">
                              <p className="flex flex-wrap items-center gap-1.5 font-medium">
                                <span className={cn(row.key === '__unassigned__' && 'italic')}>{rowName(row, data.dimension, t)}</span>
                                <StatusBadge status={row.status} />
                              </p>
                              {row.detail && <p className="text-xs text-muted-foreground">{row.detail}</p>}
                            </td>
                            <td className="px-3 py-2 text-right tabular">{formatNumber(row.orders)}</td>
                            <td className="px-3 py-2 text-right tabular">
                              {row.quantityByUnitCode.map((u) => (
                                <span key={u.unitCode} className="block whitespace-nowrap">{qty(u.quantity)} {u.unitCode}</span>
                              ))}
                            </td>
                            <td className="px-3 py-2 text-right tabular">{formatNumber(row.weightKg, 3)}</td>
                            <td className="px-3 py-2 text-right tabular">
                              {row.volumeLtr > 0 ? formatNumber(row.volumeLtr, 2) : <span className="text-muted-foreground">—</span>}
                            </td>
                            <td className="px-3 py-2 text-right tabular">{formatCurrency(row.taxable, false)}</td>
                            <td className="px-3 py-2 text-right tabular">{formatCurrency(row.tax, false)}</td>
                            <td className="px-3 py-2 text-right font-medium tabular">{formatCurrency(row.revenue)}</td>
                            <td className="px-3 py-2 text-right tabular text-muted-foreground">{row.sharePercent.toFixed(1)}%</td>
                          </tr>
                        ))}
                      </tbody>
                      <tfoot>
                        <tr className="border-t-2 border-border bg-muted/50 font-semibold">
                          <td className="px-3 py-2.5">{t('sr.t.total')}</td>
                          <td className="px-3 py-2.5 text-right tabular">{formatNumber(data.totals.orders)}</td>
                          <td className="px-3 py-2.5 text-right tabular">
                            {data.totals.quantityByUnitCode.map((u) => (
                              <span key={u.unitCode} className="block whitespace-nowrap">{qty(u.quantity)} {u.unitCode}</span>
                            ))}
                          </td>
                          <td className="px-3 py-2.5 text-right tabular">{formatNumber(data.totals.weightKg, 3)}</td>
                          <td className="px-3 py-2.5 text-right tabular">{formatNumber(data.totals.volumeLtr, 2)}</td>
                          <td className="px-3 py-2.5 text-right tabular">{formatCurrency(data.totals.taxable, false)}</td>
                          <td className="px-3 py-2.5 text-right tabular">{formatCurrency(data.totals.tax, false)}</td>
                          <td className="px-3 py-2.5 text-right tabular">{formatCurrency(data.totals.revenue)}</td>
                          <td className="px-3 py-2.5 text-right tabular">100%</td>
                        </tr>
                      </tfoot>
                    </table>
                  </div>
                  <Pagination
                    page={data.pagination.page}
                    perPage={data.pagination.perPage}
                    total={data.pagination.totalGroups}
                    totalPages={data.pagination.totalPages}
                    onPageChange={(page) => go({ page })}
                  />
                </>
              )}
            </CardContent>
          </Card>
          {data && <p className="mt-3 text-xs text-muted-foreground">{t('sr.rule')}</p>}
        </div>
      )}
    </>
  );
}
