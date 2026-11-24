import { formatCurrency, formatNumber } from '@sfa/shared';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import * as React from 'react';
import {
  Badge, Button, Card, CardContent, Column, DataTable, EmptyState, Field, Input, Pagination, Select,
} from '@/components/ui';
import { useDebounced } from '@/hooks/useListParams';
import { useOptions } from '@/hooks/useOptions';
import { SalespersonMultiSelect, type SalespersonOption } from '@/components/vehiclePlans/SalespersonMultiSelect';
import { screenLocale, statusLabel, useT } from '@/i18n';
import { apiGet, apiList, parseApiError } from '@/lib/api';
import { normalizeEligibleOrder, type LegacyEligibleOrder } from '@/lib/legacyContract';
import type { EligibleOrder } from '@/types/vehiclePlans';

/**
 * Eligible-order filter + multi-select table — reused by VehiclePlanCreatePage (initial selection) and
 * VehiclePlanDetailPage's add-orders dialog (adding to an existing DRAFT).
 *
 * P35 — "Ready for Vehicle Assignment": the list is the server's one shared rule (Packed, not on any draft, planned or
 * running plan); the same rule is re-checked when the plan is saved. Order date From/To (India dates, default today)
 * filter the ORDERS and are independent of the plan's own date — before P35 a "Plan date" field here was sent to the
 * server as an order-date filter, so choosing one hid every ready order booked on another day. Released re-plan orders
 * are a separate view, never mixed into the normal list.
 *
 * P37 — Salesperson is a searchable multi-select (by id, any selected; none = all). The order date is either a From/To range
 * or a list of specific dates (explicit dateMode, only the active mode is sent). Today / Yesterday / All dates switch back to
 * range mode and clear the specific dates.
 *
 * `selected` lives in the PARENT so it survives paging. When the filters change, selected orders that no longer match
 * are removed from the selection (one request for every matching id), and the screen says how many.
 */

/** A date in India (yyyy-mm-dd), today plus `offsetDays`, whatever the device's own time zone. */
export function istDate(offsetDays = 0): string {
  const today = new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Kolkata', year: 'numeric', month: '2-digit', day: '2-digit' }).format(new Date());
  if (offsetDays === 0) return today;
  const [y, m, d] = today.split('-').map(Number) as [number, number, number];
  return new Date(Date.UTC(y, m - 1, d + offsetDays)).toISOString().slice(0, 10);
}

/** The most rows one "select all matching" request returns (VehiclePlanService::SELECT_ALL_LIMIT). */
export const SELECT_ALL_LIMIT = 500;

type Mode = 'ready' | 'replan';
/** P37 — explicit order-date mode: a From/To range OR a list of specific dates, never both. */
type DateMode = 'range' | 'specific';

/** A stored UTC timestamp ("2026-10-28 05:10:00.000") as an India calendar date. */
function orderDateLabel(value: string | null | undefined): string {
  if (!value) return '—';
  const iso = value.replace(' ', 'T') + (/[zZ]|[+-]\d\d:?\d\d$/.test(value) ? '' : 'Z');
  const d = new Date(iso);
  return Number.isNaN(d.getTime()) ? value : d.toLocaleDateString(screenLocale(), { timeZone: 'Asia/Kolkata', day: '2-digit', month: 'short', year: 'numeric' });
}

interface EligibleOrdersPickerProps {
  selected: Map<string, EligibleOrder>;
  onChange: (next: Map<string, EligibleOrder>) => void;
  /**
   * Area/Route are lifted to the caller when it needs them beyond filtering — VehiclePlanCreatePage captures whichever
   * one is set as the plan's primaryAreaId/primaryRouteId. Uninitialised (both undefined) falls back to purely-internal
   * filter state, which is all the add-orders-to-an-existing-draft use on VehiclePlanDetailPage needs.
   */
  areaId?: string;
  onAreaChange?: (areaId: string) => void;
  routeId?: string;
  onRouteChange?: (routeId: string) => void;
  /** Bumped by the parent after a save conflict, so the list is fetched again. */
  refreshKey?: number;
}

export function EligibleOrdersPicker({
  selected, onChange, areaId: controlledAreaId, onAreaChange, routeId: controlledRouteId, onRouteChange, refreshKey = 0,
}: EligibleOrdersPickerProps) {
  const t = useT();
  const queryClient = useQueryClient();
  const [mode, setMode] = React.useState<Mode>('ready');
  const [dateFrom, setDateFrom] = React.useState(() => istDate());
  const [dateTo, setDateTo] = React.useState(() => istDate());
  const [dateMode, setDateMode] = React.useState<DateMode>('range');
  const [specificDates, setSpecificDates] = React.useState<string[]>([]);
  const [dateToAdd, setDateToAdd] = React.useState('');
  const [internalAreaId, setInternalAreaId] = React.useState('');
  const [internalRouteId, setInternalRouteId] = React.useState('');
  const areaId = controlledAreaId ?? internalAreaId;
  const setAreaId = onAreaChange ?? setInternalAreaId;
  const routeId = controlledRouteId ?? internalRouteId;
  const setRouteId = onRouteChange ?? setInternalRouteId;
  const [salesExecutiveIds, setSalesExecutiveIds] = React.useState<string[]>([]);
  const [retailerId, setRetailerId] = React.useState('');
  const [searchInput, setSearchInput] = React.useState('');
  const [page, setPage] = React.useState(1);
  const [notice, setNotice] = React.useState<string | null>(null);
  const [selectingAll, setSelectingAll] = React.useState(false);

  const debouncedSearch = useDebounced(searchInput);
  const rangeInvalid = dateMode === 'range' && dateFrom !== '' && dateTo !== '' && dateFrom > dateTo;

  const areas = useOptions('/masters/areas');
  const routes = useOptions('/masters/routes');
  // P37 — active salespersons plus inactive/deleted ones that still own candidate orders (flagged), by id.
  const executives = useQuery({
    queryKey: ['vehicle-plans', 'eligible-salespersons'],
    queryFn: () => apiGet<SalespersonOption[]>('/vehicle-plans/eligible-salespersons'),
    staleTime: 60_000,
  });
  const retailers = useOptions('/retailers');

  // Everything except paging: the set of matching orders.
  const filters = React.useMemo(() => {
    const f: Record<string, string> = { mode };
    // Only the active date mode's values are ever sent, so a range and specific dates cannot conflict.
    if (dateMode === 'specific') {
      f.dateMode = 'specific';
      if (specificDates.length > 0) f.orderDates = specificDates.join(',');
    } else {
      if (dateFrom) f.orderDateFrom = dateFrom;
      if (dateTo) f.orderDateTo = dateTo;
    }
    if (areaId) f.areaId = areaId;
    if (routeId) f.routeId = routeId;
    if (salesExecutiveIds.length > 0) f.salesExecutiveIds = salesExecutiveIds.join(',');
    if (retailerId) f.retailerId = retailerId;
    if (debouncedSearch) f.search = debouncedSearch;
    return f;
  }, [mode, dateMode, specificDates, dateFrom, dateTo, areaId, routeId, salesExecutiveIds, retailerId, debouncedSearch]);
  const filtersKey = JSON.stringify(filters);

  React.useEffect(() => { setPage(1); }, [filtersKey]);

  const eligible = useQuery({
    queryKey: ['vehicle-plans', 'eligible-orders', filters, page, refreshKey],
    queryFn: () => apiList<LegacyEligibleOrder>('/vehicle-plans/eligible-orders', { ...filters, page: String(page), perPage: '25' }),
    // Vehicle Planning Phase 7G4 — an older backend omits the 7E3D/7E3G planning*/remaining*/previousPlanNumber fields; normalize here.
    select: (result) => ({ ...result, data: result.data.map(normalizeEligibleOrder) }),
    placeholderData: (previous) => previous,
    enabled: !rangeInvalid,
  });

  const fetchAllMatching = React.useCallback(
    () => queryClient.fetchQuery({
      queryKey: ['vehicle-plans', 'eligible-orders', 'all', filters, refreshKey],
      queryFn: () => apiList<LegacyEligibleOrder>('/vehicle-plans/eligible-orders', { ...filters, all: '1' }),
      staleTime: 0,
    }).then((r) => r.data.map(normalizeEligibleOrder)),
    [queryClient, filters, refreshKey],
  );

  // Selected orders that no longer match the filters leave the selection (said on screen, never silently).
  const selectedRef = React.useRef(selected);
  selectedRef.current = selected;
  React.useEffect(() => {
    if (rangeInvalid || selectedRef.current.size === 0) return;
    let cancelled = false;
    fetchAllMatching().then((all) => {
      if (cancelled) return;
      const matching = new Set(all.map((r) => r.orderId));
      const current = selectedRef.current;
      const next = new Map([...current].filter(([id]) => matching.has(id)));
      if (next.size !== current.size) {
        setNotice(t('vp.selectionPruned', { n: current.size - next.size }));
        onChange(next);
      }
    }).catch(() => { /* too many matches or offline: keep the selection; the save re-checks every order */ });
    return () => { cancelled = true; };
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [filtersKey, refreshKey]);

  const rows = eligible.data?.data ?? [];
  const total = eligible.data?.meta.total ?? 0;
  const pageAllSelected = rows.length > 0 && rows.every((r) => selected.has(r.orderId));

  function toggle(row: EligibleOrder) {
    const next = new Map(selected);
    if (next.has(row.orderId)) next.delete(row.orderId); else next.set(row.orderId, row);
    setNotice(null);
    onChange(next);
  }

  function togglePage() {
    const next = new Map(selected);
    if (pageAllSelected) rows.forEach((r) => next.delete(r.orderId)); else rows.forEach((r) => next.set(r.orderId, r));
    setNotice(null);
    onChange(next);
  }

  async function selectAllMatching() {
    setSelectingAll(true);
    setNotice(null);
    try {
      const all = await fetchAllMatching();
      const next = new Map(selected);
      all.forEach((r) => next.set(r.orderId, r));
      onChange(next);
    } catch (error) {
      setNotice(parseApiError(error).message);
    } finally {
      setSelectingAll(false);
    }
  }

  /** Today / Yesterday / All dates always switch to range mode and drop any specific dates (no hidden leftovers). */
  function quick(kind: 'today' | 'yesterday' | 'all') {
    setDateMode('range');
    setSpecificDates([]);
    setDateToAdd('');
    if (kind === 'all') { setDateFrom(''); setDateTo(''); return; }
    const d = istDate(kind === 'today' ? 0 : -1);
    setDateFrom(d); setDateTo(d);
  }
  const quickActive = dateMode !== 'range' ? null
    : dateFrom === '' && dateTo === '' ? 'all'
      : dateFrom === dateTo && dateFrom === istDate() ? 'today'
        : dateFrom === dateTo && dateFrom === istDate(-1) ? 'yesterday' : null;

  function addSpecificDate() {
    if (!/^\d{4}-\d{2}-\d{2}$/.test(dateToAdd)) return;
    setSpecificDates((prev) => (prev.includes(dateToAdd) ? prev : [...prev, dateToAdd].sort()));
    setDateToAdd('');
  }
  function chooseDateMode(next: DateMode) {
    if (next === dateMode) return;
    setDateMode(next);
    setNotice(null);
    // Entering a mode starts it clean: the other mode's values are cleared, never silently kept.
    if (next === 'specific') { setDateFrom(''); setDateTo(''); } else { setSpecificDates([]); setDateToAdd(''); }
  }

  const columns: Column<EligibleOrder>[] = [
    {
      key: 'select',
      header: '',
      render: (row) => (
        <input
          type="checkbox" className="size-4 accent-primary" checked={selected.has(row.orderId)} onChange={() => toggle(row)}
          aria-label={t('vp.selectOrder', { order: row.orderNumber })}
        />
      ),
    },
    { key: 'orderNo', header: t('vp.col.orderNo'), render: (row) => <span className="font-mono text-xs">{row.orderNumber}</span> },
    { key: 'orderDate', header: t('vp.col.orderDate'), render: (row) => orderDateLabel(row.orderDate) },
    { key: 'retailer', header: t('vp.col.retailer'), render: (row) => row.retailerName },
    { key: 'route', header: t('vp.col.route'), render: (row) => row.routeName ?? <span className="text-muted-foreground">—</span> },
    { key: 'area', header: t('vp.col.area'), render: (row) => row.areaName ?? <span className="text-muted-foreground">—</span> },
    { key: 'salesperson', header: t('vp.col.salesperson'), render: (row) => row.salespersonName ?? <span className="text-muted-foreground">—</span> },
    { key: 'status', header: t('vp.col.status'), render: (row) => <Badge tone="outline">{statusLabel(row.status)}</Badge> },
    /**
     * Vehicle Planning Phase 7E3D — Qty/Weight/Volume render planningQuantity/planningWeightKg/planningVolumeLtr: equal to
     * the totals for a first-time row; for a re-plan row only the remaining amount that will actually go on the plan.
     */
    { key: 'qty', header: t('vp.col.qty'), align: 'right', render: (row) => formatNumber(row.planningQuantity) },
    { key: 'weight', header: t('vp.col.weight'), align: 'right', render: (row) => `${formatNumber(row.planningWeightKg, 3)} KG` },
    { key: 'volume', header: t('vp.col.volume'), align: 'right', render: (row) => `${formatNumber(row.planningVolumeLtr, 3)} L` },
    { key: 'value', header: t('vp.col.value'), align: 'right', render: (row) => formatCurrency(row.totalAmount) },
    ...(mode === 'replan' ? [{
      key: 'previousPlan',
      header: t('vp.col.previousPlan'),
      render: (row: EligibleOrder) => (row.previousPlanNumber ? <Badge tone="warning">{row.previousPlanNumber}</Badge> : <span className="text-muted-foreground">—</span>),
    }] : []),
  ];

  return (
    <Card>
      <CardContent className="space-y-3 border-b border-border">
        <div className="flex flex-wrap items-start justify-between gap-2">
          <div className="min-w-0">
            <h3 className="text-base font-semibold">{mode === 'ready' ? t('vp.readyTitle') : t('vp.replanTitle')}</h3>
            <p className="text-xs text-muted-foreground">{mode === 'ready' ? t('vp.readyHelp') : t('vp.replanHelp')}</p>
          </div>
          <Field label={t('vp.show')} htmlFor="ep-mode" className="w-auto">
            <Select id="ep-mode" value={mode} onChange={(e) => { setMode(e.target.value as Mode); setNotice(null); }}>
              <option value="ready">{t('vp.readyTitle')}</option>
              <option value="replan">{t('vp.replanTitle')}</option>
            </Select>
          </Field>
        </div>

        <div className="flex flex-wrap items-end gap-3">
          <div className="flex flex-wrap gap-1.5 pb-0.5" role="group" aria-label={t('vp.dateMode')}>
            <Button size="sm" variant={dateMode === 'range' ? 'default' : 'outline'} aria-pressed={dateMode === 'range'} onClick={() => chooseDateMode('range')}>{t('vp.dateModeRange')}</Button>
            <Button size="sm" variant={dateMode === 'specific' ? 'default' : 'outline'} aria-pressed={dateMode === 'specific'} onClick={() => chooseDateMode('specific')}>{t('vp.dateModeSpecific')}</Button>
          </div>
          {dateMode === 'range' ? (
            <>
              <Field label={t('vp.orderDateFrom')} htmlFor="ep-date-from" className="w-auto">
                <Input id="ep-date-from" type="date" value={dateFrom} max={dateTo || undefined} onChange={(e) => setDateFrom(e.target.value)} />
              </Field>
              <Field label={t('vp.orderDateTo')} htmlFor="ep-date-to" className="w-auto" error={rangeInvalid ? t('vp.dateRangeInvalid') : undefined}>
                <Input id="ep-date-to" type="date" value={dateTo} min={dateFrom || undefined} onChange={(e) => setDateTo(e.target.value)} />
              </Field>
            </>
          ) : (
            <Field label={t('vp.pickDate')} htmlFor="ep-date-add" className="w-auto">
              <div className="flex gap-2">
                <Input id="ep-date-add" type="date" value={dateToAdd} onChange={(e) => setDateToAdd(e.target.value)}
                  onKeyDown={(e) => { if (e.key === 'Enter') { e.preventDefault(); addSpecificDate(); } }} />
                <Button type="button" size="sm" variant="outline" onClick={addSpecificDate} disabled={dateToAdd === ''}>{t('vp.addDate')}</Button>
              </div>
            </Field>
          )}
          <div className="flex flex-wrap gap-1.5 pb-0.5" role="group" aria-label={t('vp.quickDates')}>
            <Button size="sm" variant={quickActive === 'today' ? 'default' : 'outline'} onClick={() => quick('today')}>{t('vp.quickToday')}</Button>
            <Button size="sm" variant={quickActive === 'yesterday' ? 'default' : 'outline'} onClick={() => quick('yesterday')}>{t('vp.quickYesterday')}</Button>
            <Button size="sm" variant={quickActive === 'all' ? 'default' : 'outline'} onClick={() => quick('all')}>{t('vp.quickAll')}</Button>
          </div>
        </div>
        {dateMode === 'specific' && (
          <div className="flex flex-wrap items-center gap-1.5" data-testid="ep-date-chips">
            {specificDates.length === 0 && <span className="text-xs text-muted-foreground">{t('vp.noDatesPicked')}</span>}
            {specificDates.map((d) => (
              <span key={d} className="inline-flex items-center gap-1 rounded-full border border-border bg-muted px-2 py-0.5 text-xs">
                {orderDateLabel(`${d} 12:00:00`)}
                <button type="button" aria-label={t('vp.removeDate', { date: d })} onClick={() => setSpecificDates((prev) => prev.filter((x) => x !== d))} className="rounded-full p-0.5 hover:bg-background">×</button>
              </span>
            ))}
            {specificDates.length > 0 && <Button type="button" size="sm" variant="ghost" onClick={() => setSpecificDates([])}>{t('vp.clearDates')}</Button>}
          </div>
        )}

        <div className="flex flex-wrap items-end gap-3">
          <Field label={t('vp.area')} htmlFor="ep-area" className="min-w-[150px]">
            <Select id="ep-area" value={areaId} onChange={(e) => setAreaId(e.target.value)}>
              <option value="">{t('vp.allAreas')}</option>
              {areas.asSelect().map((o) => <option key={o.value} value={o.value}>{o.label}</option>)}
            </Select>
          </Field>
          <Field label={t('vp.route')} htmlFor="ep-route" className="min-w-[150px]">
            <Select id="ep-route" value={routeId} onChange={(e) => setRouteId(e.target.value)}>
              <option value="">{t('vp.allRoutes')}</option>
              {routes.asSelect().map((o) => <option key={o.value} value={o.value}>{o.label}</option>)}
            </Select>
          </Field>
          <Field label={t('vp.salesperson')} htmlFor="ep-se" className="min-w-[220px] flex-1 sm:max-w-md">
            <SalespersonMultiSelect options={executives.data ?? []} value={salesExecutiveIds} onChange={setSalesExecutiveIds} />
          </Field>
          <Field label={t('vp.retailer')} htmlFor="ep-retailer" className="min-w-[150px]">
            <Select id="ep-retailer" value={retailerId} onChange={(e) => setRetailerId(e.target.value)}>
              <option value="">{t('vp.allRetailers')}</option>
              {retailers.asSelect().map((o) => <option key={o.value} value={o.value}>{o.label}</option>)}
            </Select>
          </Field>
          <Field label={t('vp.search')} htmlFor="ep-search" className="min-w-[200px] flex-1">
            <Input id="ep-search" value={searchInput} onChange={(e) => setSearchInput(e.target.value)} placeholder={t('vp.searchPlaceholder')} />
          </Field>
        </div>
      </CardContent>

      <div className="flex flex-wrap items-center justify-between gap-2 border-b border-border px-4 py-2 text-sm">
        <span className="font-medium" data-testid="ep-counts">{t('vp.counts', { eligible: rangeInvalid ? 0 : total, selected: selected.size })}</span>
        <div className="flex flex-wrap gap-2">
          <Button size="sm" variant="outline" onClick={togglePage} disabled={rows.length === 0 || rangeInvalid}>
            {pageAllSelected ? t('vp.unselectPage', { n: rows.length }) : t('vp.selectPage', { n: rows.length })}
          </Button>
          <Button size="sm" variant="outline" onClick={selectAllMatching} loading={selectingAll}
            disabled={total === 0 || total > SELECT_ALL_LIMIT || rangeInvalid}
            title={total > SELECT_ALL_LIMIT ? t('vp.selectAllTooMany', { limit: SELECT_ALL_LIMIT }) : undefined}>
            {t('vp.selectAllMatching', { n: total })}
          </Button>
          <Button size="sm" variant="ghost" onClick={() => { onChange(new Map()); setNotice(null); }} disabled={selected.size === 0}>
            {t('vp.clearSelection')}
          </Button>
        </div>
      </div>
      {notice && <div className="border-b border-border bg-amber-50 px-4 py-2 text-xs text-amber-800 dark:bg-amber-950/30 dark:text-amber-200" role="status">{notice}</div>}

      <DataTable
        columns={columns}
        rows={rangeInvalid ? [] : rows}
        rowKey={(row) => row.orderId}
        loading={eligible.isLoading}
        error={eligible.isError ? parseApiError(eligible.error).message : null}
        empty={<EmptyState title={t('vp.empty')} description={mode === 'ready' ? t('vp.emptyHint') : t('vp.replanEmptyHint')} />}
      />

      {eligible.data?.meta && !rangeInvalid && (
        <Pagination
          page={eligible.data.meta.page}
          perPage={eligible.data.meta.perPage}
          total={eligible.data.meta.total}
          totalPages={eligible.data.meta.totalPages}
          onPageChange={setPage}
        />
      )}
    </Card>
  );
}
