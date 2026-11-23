import { formatCurrency, formatNumber, ORDER_STATUS_LABELS, ORDER_STATUS_TONE, type OrderStatus } from '@sfa/shared';
import { useInfiniteQuery, useQuery } from '@tanstack/react-query';
import { ChevronDown, ChevronRight, CircleAlert, FileSpreadsheet, Printer, Search, Store, Table2 } from 'lucide-react';
import * as React from 'react';
import { createPortal } from 'react-dom';
import { Link } from 'react-router-dom';
import { toast } from 'sonner';
import {
  Badge, Button, Card, CardContent, EmptyState, ErrorState, Field, Input, LoadingBlock, PageHeader, Pagination, Select,
  StatCard,
} from '@/components/ui';
import { useDebounced, useListParams } from '@/hooks/useListParams';
import { apiGet, getAccessToken, parseApiError } from '@/lib/api';
import { cn } from '@/lib/utils';

/**
 * P29 — Shop-wise Order Report (SUPER_ADMIN only; the API enforces the same on every route).
 *
 * One shop, one period (This Month / Last Month / a chosen month / a custom range), optional status filter. Applied
 * filters live in the URL, so the Retailers screen can open this page with the shop preselected (?shopId=…) and a
 * filtered view can be shared. Every figure — screen, Summary Excel, Complete Details Excel — comes from the same
 * server service (ShopOrderReportService); this page never recomputes totals from rows.
 */

export type PeriodMode = 'thisMonth' | 'lastMonth' | 'month' | 'custom';

export interface ShopOption {
  id: string;
  name: string;
  code: string;
  ownerName: string | null;
  isActive: boolean;
  isDeleted: boolean;
}

interface OrderLine {
  id: string;
  productName: string;
  sku: string;
  unitCode: string;
  quantity: string;
  rate: string;
  discountPercent: string;
  discountAmount: string;
  taxRate: string;
  taxAmount: string;
  lineTotal: string;
  isFreeItem: boolean;
}

interface ReportOrder {
  id: string;
  orderNumber: string;
  orderDate: string;
  status: OrderStatus;
  source: string;
  salesperson: { name: string; employeeCode: string | null } | null;
  placedBy: string | null;
  itemCount: number;
  totalAmount: string;
  items: OrderLine[];
}

export interface ShopOrderReport {
  filter: {
    shop: ShopOption;
    from: string;
    to: string;
    month: string | null;
    statuses: OrderStatus[];
    periodLabel: string;
    statusLabel: string;
  };
  definitions: { dateBasis: string; valueBasis: string };
  summary: {
    totalOrders: number;
    byStatus: Array<{ status: OrderStatus; orders: number; value: string }>;
    cancelledOrders: number;
    cancelledValue: string;
    rejectedOrders: number;
    rejectedValue: string;
    valuedOrders: number;
    orderValue: string;
    quantityByUnit: Array<{ unitCode: string; quantity: string; lines: number }>;
  };
  orders: { items: ReportOrder[]; total: number; page: number; perPage: number; totalPages: number };
  fileNames: { summary: string; details: string };
  generatedAt: string;
  businessTimezone: string;
}

const STATUSES: OrderStatus[] = ['PENDING', 'APPROVED', 'PACKED', 'DISPATCHED', 'OUT_FOR_DELIVERY', 'DELIVERED', 'CANCELLED', 'REJECTED'];
const MONTHS = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
const BUSINESS_TZ = 'Asia/Kolkata';

/** Today's business date (India), whatever timezone the browser is in. */
export function businessToday(now: Date = new Date()): string {
  return new Intl.DateTimeFormat('en-CA', { timeZone: BUSINESS_TZ, year: 'numeric', month: '2-digit', day: '2-digit' }).format(now);
}

/** The API query for a period choice. This Month = 1st to today; Last Month and a chosen month = the whole month. */
export function periodQuery(
  mode: PeriodMode, values: { from?: string; to?: string; month?: string }, now: Date = new Date(),
): Record<string, string> {
  const today = businessToday(now);
  if (mode === 'thisMonth') return { from: `${today.slice(0, 7)}-01`, to: today };
  if (mode === 'lastMonth') {
    const [y, m] = today.split('-').map(Number);
    const prev = m === 1 ? `${y - 1}-12` : `${y}-${String(m - 1).padStart(2, '0')}`;
    return { month: prev };
  }
  if (mode === 'month') return { month: values.month ?? today.slice(0, 7) };
  return { from: values.from ?? `${today.slice(0, 7)}-01`, to: values.to ?? today };
}

function formatIstDateTime(local: string | null | undefined): string {
  if (!local) return '—';
  const [d, t = ''] = local.split(' ');
  const [y, m, day] = d.split('-');
  return `${day}-${m}-${y} ${t.slice(0, 5)}`.trim();
}

function formatUtc(utc: string): string {
  const date = new Date(`${utc.replace(' ', 'T')}Z`);
  return new Intl.DateTimeFormat('en-GB', {
    timeZone: BUSINESS_TZ, day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit', hour12: false,
  }).format(date).replace(',', '');
}

const QTY_FORMAT = new Intl.NumberFormat('en-IN', { maximumFractionDigits: 3 });

/** "2.5 LTR", "15 KG" — always with its own unit, never added across units. */
function qty(value: string, unit: string): string {
  return `${QTY_FORMAT.format(Number(value))} ${unit}`;
}

// ---------------------------------------------------------------------------------------------- shop picker

export interface ShopsPage {
  items: ShopOption[];
  total: number;
  page: number;
  perPage: number;
  totalPages: number;
  search: string;
}

const SHOPS_PER_PAGE = 50;

/**
 * P29a — every shop of the company is reachable: alphabetical pages of 50 with the total ("Showing X of Y retailers"),
 * "Load more" and loading on scroll; search runs on the server over ALL shops (name, code, owner). The list does not depend
 * on the report's dates or status. The selected shop stays shown (pinned at the top while the list is open) until another
 * one is chosen; closing without choosing keeps it.
 */
export function ShopPicker({ value, onChange, error }: {
  value: ShopOption | null;
  onChange: (shop: ShopOption | null) => void;
  error?: string;
}) {
  const [text, setText] = React.useState('');
  const [open, setOpen] = React.useState(false);
  const [active, setActive] = React.useState(0);
  const search = useDebounced(text.trim(), 300);
  const listId = React.useId();
  const rootRef = React.useRef<HTMLDivElement>(null);
  const listRef = React.useRef<HTMLUListElement>(null);

  const shops = useInfiniteQuery({
    queryKey: ['shop-order-report-shops', search],
    queryFn: ({ pageParam }) => apiGet<ShopsPage>('/reports/shop-orders/shops', { search, page: pageParam, perPage: SHOPS_PER_PAGE }),
    initialPageParam: 1,
    getNextPageParam: (last) => (last.page < last.totalPages ? last.page + 1 : undefined),
    enabled: open,
    staleTime: 30_000,
  });
  const options = React.useMemo(() => shops.data?.pages.flatMap((p) => p.items) ?? [], [shops.data]);
  const total = shops.data?.pages[0]?.total ?? 0;
  const loadMore = React.useCallback(() => {
    if (shops.hasNextPage && !shops.isFetchingNextPage) void shops.fetchNextPage();
  }, [shops]);

  // Close only on a tap/click outside (not on blur), so scrolling the list on a phone never closes it.
  React.useEffect(() => {
    if (!open) return undefined;
    const onDown = (e: PointerEvent) => { if (!rootRef.current?.contains(e.target as Node)) setOpen(false); };
    document.addEventListener('pointerdown', onDown);
    return () => document.removeEventListener('pointerdown', onDown);
  }, [open]);
  React.useEffect(() => { setActive(0); }, [search]);
  React.useEffect(() => {
    listRef.current?.querySelector<HTMLElement>(`[data-index="${active}"]`)?.scrollIntoView({ block: 'nearest' });
  }, [active]);

  const choose = (shop: ShopOption) => {
    onChange(shop);
    setText('');
    setOpen(false);
  };
  const onScroll = (e: React.UIEvent<HTMLUListElement>) => {
    const el = e.currentTarget;
    if (el.scrollHeight - el.scrollTop - el.clientHeight < 120) loadMore();
  };

  return (
    <Field label="Shop" htmlFor="shop-search" error={error} required className="min-w-[260px] flex-1">
      <div className="relative" ref={rootRef}>
        {value && !open ? (
          <button
            type="button"
            id="shop-search"
            onClick={() => setOpen(true)}
            className="flex h-9 w-full items-center gap-2 rounded-md border border-input bg-background px-3 text-left text-sm shadow-sm"
          >
            <Store className="size-4 shrink-0 text-muted-foreground" />
            <span className="truncate font-medium">{value.name}</span>
            <span className="shrink-0 text-muted-foreground">· {value.code}</span>
            {value.isDeleted && <Badge tone="danger">Deleted</Badge>}
            {!value.isDeleted && !value.isActive && <Badge tone="neutral">Inactive</Badge>}
            <ChevronDown className="ml-auto size-4 shrink-0 text-muted-foreground" />
          </button>
        ) : (
          <div className="relative">
            <Search className="pointer-events-none absolute left-2.5 top-2.5 size-4 text-muted-foreground" />
            <Input
              id="shop-search"
              role="combobox"
              aria-expanded={open}
              aria-controls={listId}
              aria-autocomplete="list"
              autoComplete="off"
              className="pl-8"
              placeholder="Search shop name, code or owner"
              value={text}
              autoFocus={open && value !== null}
              onFocus={() => setOpen(true)}
              onChange={(e) => { setText(e.target.value); setOpen(true); }}
              onKeyDown={(e) => {
                if (e.key === 'ArrowDown') {
                  e.preventDefault();
                  if (active >= options.length - 1) loadMore(); else setActive((i) => i + 1);
                }
                if (e.key === 'ArrowUp') { e.preventDefault(); setActive((i) => Math.max(i - 1, 0)); }
                if (e.key === 'Enter' && options[active]) { e.preventDefault(); choose(options[active]); }
                if (e.key === 'Escape') setOpen(false);
              }}
            />
          </div>
        )}
        {open && (
          <div className="absolute z-30 mt-1 w-full overflow-hidden rounded-md border border-border bg-popover text-sm shadow-lg">
            {value && (
              <div className="flex items-center gap-2 border-b border-border bg-muted/40 px-3 py-2 text-xs">
                <span className="text-muted-foreground">Selected:</span>
                <span className="truncate font-medium">{value.name}</span>
                <span className="shrink-0 text-muted-foreground">· {value.code}</span>
              </div>
            )}
            <ul
              id={listId}
              ref={listRef}
              role="listbox"
              aria-label="Shops"
              onScroll={onScroll}
              className="max-h-[min(60vh,22rem)] overflow-y-auto overscroll-contain p-1"
            >
              {shops.isLoading && <li className="px-3 py-2 text-muted-foreground">Loading shops…</li>}
              {shops.isError && <li className="px-3 py-2 text-destructive">Could not load shops.</li>}
              {!shops.isLoading && !shops.isError && options.length === 0 && (
                <li className="px-3 py-2 text-muted-foreground">{search ? `No shop matches “${search}”.` : 'No shops found.'}</li>
              )}
              {options.map((shop, i) => (
                <li
                  key={shop.id}
                  data-index={i}
                  role="option"
                  aria-selected={value?.id === shop.id}
                  onMouseDown={(e) => e.preventDefault()}
                  onClick={() => choose(shop)}
                  onMouseEnter={() => setActive(i)}
                  className={cn(
                    'flex min-h-11 cursor-pointer items-center gap-2 rounded px-3 py-2',
                    i === active && 'bg-accent',
                    value?.id === shop.id && 'font-semibold',
                  )}
                >
                  <span className="min-w-0 flex-1">
                    <span className="block truncate">{shop.name}</span>
                    <span className="block truncate text-xs font-normal text-muted-foreground">
                      Code {shop.code}{shop.ownerName ? ` · ${shop.ownerName}` : ''}
                    </span>
                  </span>
                  {shop.isDeleted && <Badge tone="danger">Deleted</Badge>}
                  {!shop.isDeleted && !shop.isActive && <Badge tone="neutral">Inactive</Badge>}
                </li>
              ))}
            </ul>
            {!shops.isLoading && !shops.isError && total > 0 && (
              <div className="flex items-center justify-between gap-2 border-t border-border px-3 py-2 text-xs text-muted-foreground">
                <span aria-live="polite">
                  Showing {formatNumber(options.length)} of {formatNumber(total)} {search ? `shops matching “${search}”` : 'retailers'}
                </span>
                {shops.hasNextPage && (
                  <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    className="h-7"
                    onMouseDown={(e) => e.preventDefault()}
                    onClick={loadMore}
                    disabled={shops.isFetchingNextPage}
                  >
                    {shops.isFetchingNextPage ? 'Loading…' : 'Load more'}
                  </Button>
                )}
              </div>
            )}
          </div>
        )}
      </div>
    </Field>
  );
}

// ---------------------------------------------------------------------------------------------- print

const PRINT_CSS = `
@media screen { .sor-print-root { display: none; } }
@media print {
  @page { size: A4 portrait; margin: 12mm; }
  body > *:not(.sor-print-root) { display: none !important; }
  .sor-print-root { display: block; color: #000; background: #fff; font-size: 10pt; }
  .sor-print-root table { width: 100%; border-collapse: collapse; margin: 2mm 0 4mm; }
  .sor-print-root th, .sor-print-root td { border: 1px solid #000; padding: 1.2mm 2mm; text-align: left; }
  .sor-print-root th { background: #e5e7eb; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
  .sor-print-root td.n { text-align: right; }
  .sor-print-root h1 { font-size: 13pt; margin: 0 0 1mm; } .sor-print-root h2 { font-size: 11pt; margin: 4mm 0 1mm; }
  .sor-print-root p { margin: 1mm 0; }
}`;

function PrintSummary({ data }: { data: ShopOrderReport }) {
  const s = data.summary;
  return (
    <div className="sor-print-root">
      <h1>Shop-wise Order Report — Summary</h1>
      <p>Shop: <b>{data.filter.shop.name}</b> (code {data.filter.shop.code}) · Period: {data.filter.periodLabel} · Status filter: {data.filter.statusLabel}</p>
      <p>Generated {formatUtc(data.generatedAt)} ({data.businessTimezone}, IST)</p>
      <table>
        <tbody>
          <tr><td>Total orders</td><td className="n">{s.totalOrders}</td></tr>
          <tr><td><b>Order value — excl. Cancelled &amp; Rejected</b> ({s.valuedOrders} orders)</td><td className="n"><b>{formatCurrency(s.orderValue)}</b></td></tr>
          <tr><td>Cancelled orders / value</td><td className="n">{s.cancelledOrders} / {formatCurrency(s.cancelledValue)}</td></tr>
          <tr><td>Rejected orders / value</td><td className="n">{s.rejectedOrders} / {formatCurrency(s.rejectedValue)}</td></tr>
        </tbody>
      </table>
      <h2>By status</h2>
      <table>
        <thead><tr><th>Status</th><th>Orders</th><th>Recorded value</th><th>In order value?</th></tr></thead>
        <tbody>
          {s.byStatus.map((row) => (
            <tr key={row.status}>
              <td>{ORDER_STATUS_LABELS[row.status]}</td><td className="n">{row.orders}</td>
              <td className="n">{formatCurrency(row.value)}</td>
              <td>{row.status === 'CANCELLED' || row.status === 'REJECTED' ? 'No' : 'Yes'}</td>
            </tr>
          ))}
        </tbody>
      </table>
      {s.quantityByUnit.length > 0 && (
        <p>Ordered quantity (excl. Cancelled &amp; Rejected): {s.quantityByUnit.map((u) => qty(u.quantity, u.unitCode)).join(' · ')}</p>
      )}
      <p>{data.definitions.dateBasis}</p>
      <p>{data.definitions.valueBasis}</p>
    </div>
  );
}

/** Lines of one order, as recorded — shared by the desktop table and the phone cards. */
function OrderItems({ order: o, compact = false }: { order: ReportOrder; compact?: boolean }) {
  if (compact) {
    return (
      <ul className="mt-1 space-y-2 text-xs">
        {o.items.map((it) => (
          <li key={it.id} className="rounded-md bg-muted/40 px-2 py-1.5">
            <div className="flex justify-between gap-2">
              <span className="font-medium">{it.productName}{it.isFreeItem && <Badge tone="info" className="ml-1">Free</Badge>}</span>
              <span className="tabular font-medium">{formatCurrency(it.lineTotal)}</span>
            </div>
            <div className="text-muted-foreground">
              {it.sku} · {qty(it.quantity, it.unitCode)} × {formatCurrency(it.rate)} / {it.unitCode}
              {Number(it.discountAmount) > 0 && ` · discount ${formatCurrency(it.discountAmount)}`} · GST {formatCurrency(it.taxAmount)} ({Number(it.taxRate)}%)
            </div>
          </li>
        ))}
        <li className="text-[11px] text-muted-foreground">Rates, discount and GST as recorded on the order. Line totals exclude the order-level round-off.</li>
      </ul>
    );
  }

  return (
    <>
      <table className="w-full text-xs">
        <thead>
          <tr className="text-left text-muted-foreground">
            <th className="py-1 pr-3">Product</th><th className="py-1 pr-3">SKU</th>
            <th className="py-1 pr-3 text-right">Quantity</th><th className="py-1 pr-3 text-right">Rate (as ordered)</th>
            <th className="py-1 pr-3 text-right">Discount</th><th className="py-1 pr-3 text-right">GST</th>
            <th className="py-1 text-right">Line total</th>
          </tr>
        </thead>
        <tbody>
          {o.items.map((it) => (
            <tr key={it.id}>
              <td className="py-1 pr-3">{it.productName}{it.isFreeItem && <Badge tone="info" className="ml-1">Free</Badge>}</td>
              <td className="py-1 pr-3 text-muted-foreground">{it.sku}</td>
              <td className="whitespace-nowrap py-1 pr-3 text-right tabular">{qty(it.quantity, it.unitCode)}</td>
              <td className="whitespace-nowrap py-1 pr-3 text-right tabular">{formatCurrency(it.rate)} / {it.unitCode}</td>
              <td className="whitespace-nowrap py-1 pr-3 text-right tabular">
                {Number(it.discountAmount) > 0 ? `${formatCurrency(it.discountAmount)} (${Number(it.discountPercent)}%)` : '—'}
              </td>
              <td className="whitespace-nowrap py-1 pr-3 text-right tabular">{formatCurrency(it.taxAmount)} ({Number(it.taxRate)}%)</td>
              <td className="whitespace-nowrap py-1 text-right tabular">{formatCurrency(it.lineTotal)}</td>
            </tr>
          ))}
        </tbody>
      </table>
      <p className="mt-1 text-[11px] text-muted-foreground">Rates, discount and GST as recorded on the order. Line totals exclude the order-level round-off.</p>
    </>
  );
}

// ---------------------------------------------------------------------------------------------- page

export function ShopOrderReportPage() {
  const params = useListParams({ perPage: 25 });
  const applied = params.filters;
  const appliedMode = (applied.mode as PeriodMode | undefined) ?? 'thisMonth';

  // Draft filters: edited freely, sent to the URL (and so to the server) only on Apply.
  const [shop, setShop] = React.useState<ShopOption | null>(null);
  const [mode, setMode] = React.useState<PeriodMode>(appliedMode);
  const [from, setFrom] = React.useState(applied.from ?? '');
  const [to, setTo] = React.useState(applied.to ?? '');
  const [month, setMonth] = React.useState(applied.month ?? businessToday().slice(0, 7));
  const [status, setStatus] = React.useState(applied.status ?? '');
  const [shopError, setShopError] = React.useState<string | undefined>();
  const [exporting, setExporting] = React.useState<'summary' | 'details' | null>(null);
  const [printing, setPrinting] = React.useState(false);
  const [expanded, setExpanded] = React.useState<Set<string>>(new Set());

  const appliedQuery = React.useMemo(() => {
    if (!applied.shopId) return null;
    const q: Record<string, string> = {
      shopId: applied.shopId,
      ...periodQuery(appliedMode, { from: applied.from, to: applied.to, month: applied.month }),
    };
    if (applied.status) q.status = applied.status;
    return q;
  }, [applied.shopId, applied.from, applied.to, applied.month, applied.status, appliedMode]);

  // P29a — what the filter controls would request now. When it differs from the applied query the report on screen (and
  // every download and print, which always use appliedQuery) is out of step with the controls: say so plainly.
  const draftQuery = React.useMemo(() => {
    if (!shop) return null;
    const q: Record<string, string> = { shopId: shop.id, ...periodQuery(mode, { from, to, month }) };
    if (status) q.status = status;
    return q;
  }, [shop, mode, from, to, month, status]);
  const pendingChanges = appliedQuery !== null && JSON.stringify(draftQuery) !== JSON.stringify(appliedQuery);

  const report = useQuery({
    queryKey: ['shop-order-report', appliedQuery, params.page],
    queryFn: () => apiGet<ShopOrderReport>('/reports/shop-orders', { ...appliedQuery, page: params.page, perPage: params.perPage }),
    enabled: appliedQuery !== null,
    placeholderData: (previous) => previous,
    retry: false,
  });
  const data = appliedQuery ? report.data : undefined;

  // A shop preselected through the URL (Retailers shortcut, shared link, reload) is looked up by its id on its own, so it
  // stays selected even when the report itself is refused (e.g. a rejected date range) and can be corrected in place.
  const preselected = useQuery({
    queryKey: ['shop-order-report-shop', applied.shopId],
    queryFn: () => apiGet<ShopOption[]>('/reports/shop-orders/shops', { shopId: applied.shopId }),
    enabled: Boolean(applied.shopId) && shop === null,
    retry: false,
  });
  React.useEffect(() => {
    if (shop !== null || !preselected.data) return;
    const found = preselected.data.find((s) => s.id === applied.shopId);
    if (found) setShop(found);
    else setShopError('That shop was not found. Select a shop.');
  }, [preselected.data, applied.shopId, shop]);

  React.useEffect(() => {
    if (!printing) return undefined;
    const done = () => setPrinting(false);
    window.addEventListener('afterprint', done);
    const frame = window.requestAnimationFrame(() => window.print());
    return () => { window.cancelAnimationFrame(frame); window.removeEventListener('afterprint', done); };
  }, [printing]);

  const draftErrors: Record<string, string> = {};
  if (mode === 'custom') {
    if (!from) draftErrors.from = 'Choose a From date.';
    if (!to) draftErrors.to = 'Choose a To date.';
    if (from && to && from > to) draftErrors.to = 'The To date must be on or after the From date.';
  }

  function apply() {
    if (!shop) {
      setShopError('Select a shop to generate the report.');
      return;
    }
    if (Object.keys(draftErrors).length > 0) return;
    setShopError(undefined);
    setExpanded(new Set());
    params.update({
      shopId: shop.id, mode,
      from: mode === 'custom' ? from : null,
      to: mode === 'custom' ? to : null,
      month: mode === 'month' ? month : null,
      status: status || null,
    });
  }

  function reset() {
    setShop(null);
    setMode('thisMonth');
    setFrom('');
    setTo('');
    setMonth(businessToday().slice(0, 7));
    setStatus('');
    setShopError(undefined);
    setExpanded(new Set());
    params.reset();
  }

  async function download(kind: 'summary' | 'details') {
    if (!appliedQuery || !data) return;
    setExporting(kind);
    try {
      const url = `${import.meta.env.VITE_API_URL}/reports/shop-orders/${kind}.xlsx?${new URLSearchParams(appliedQuery)}`;
      const response = await fetch(url, { headers: { Authorization: `Bearer ${getAccessToken() ?? ''}` }, credentials: 'include' });
      if (!response.ok) {
        const body = await response.json().catch(() => null);
        throw new Error(body?.error?.message ?? 'Could not generate the Excel file.');
      }
      const blob = await response.blob();
      const objectUrl = URL.createObjectURL(blob);
      const link = document.createElement('a');
      link.href = objectUrl;
      link.download = data.fileNames[kind];
      link.click();
      URL.revokeObjectURL(objectUrl);
    } catch (error) {
      toast.error(error instanceof Error ? error.message : parseApiError(error).message);
    } finally {
      setExporting(null);
    }
  }

  const toggle = (id: string) => setExpanded((prev) => {
    const next = new Set(prev);
    if (next.has(id)) next.delete(id); else next.add(id);
    return next;
  });

  const today = businessToday();
  const years = Array.from({ length: 4 }, (_, i) => Number(today.slice(0, 4)) - i);
  const [monthYear, monthNumber] = month.split('-');
  const apiError = report.isError ? parseApiError(report.error) : null;
  const s = data?.summary;
  const hasRows = (s?.totalOrders ?? 0) > 0;

  return (
    <>
      <PageHeader
        title="Shop-wise Order Report"
        description="All orders one shop placed in a period — summary, order list and items. Read-only."
        actions={data && (
          <>
            <Button variant="outline" onClick={() => setPrinting(true)} disabled={exporting !== null}>
              <Printer /> Print Summary
            </Button>
            <Button variant="outline" onClick={() => void download('summary')} disabled={exporting !== null}>
              <FileSpreadsheet /> {exporting === 'summary' ? 'Preparing…' : 'Download Summary — Excel'}
            </Button>
            <Button onClick={() => void download('details')} disabled={exporting !== null || !hasRows}>
              <Table2 /> {exporting === 'details' ? 'Preparing…' : 'Download Complete Details — Excel'}
            </Button>
          </>
        )}
      />

      <Card className="mb-4">
        <CardContent className="flex flex-col gap-3">
          <div className="flex flex-wrap items-end gap-3">
            <ShopPicker value={shop} onChange={(next) => { setShop(next); setShopError(undefined); }} error={shopError} />
            <Field label="Status" htmlFor="sor-status" className="min-w-[170px]">
              <Select id="sor-status" value={status} onChange={(e) => setStatus(e.target.value)}>
                <option value="">All statuses</option>
                {STATUSES.map((st) => <option key={st} value={st}>{ORDER_STATUS_LABELS[st]}</option>)}
              </Select>
            </Field>
          </div>

          <div className="flex flex-wrap items-end gap-3">
            <Field label="Period (order placed date)" className="w-auto">
              <div className="inline-flex flex-wrap rounded-md border border-input p-0.5" role="group" aria-label="Period">
                {([['thisMonth', 'This Month'], ['lastMonth', 'Last Month'], ['month', 'Month & Year'], ['custom', 'Custom Range']] as const).map(([m, label]) => (
                  <button
                    key={m}
                    type="button"
                    aria-pressed={mode === m}
                    onClick={() => setMode(m)}
                    className={cn(
                      'rounded px-3 py-1.5 text-sm font-medium transition-colors',
                      mode === m ? 'bg-primary text-primary-foreground shadow-sm' : 'text-muted-foreground hover:text-foreground',
                    )}
                  >
                    {label}
                  </button>
                ))}
              </div>
            </Field>

            {mode === 'month' && (
              <>
                <Field label="Month" htmlFor="sor-month" className="w-auto">
                  <Select id="sor-month" value={monthNumber} onChange={(e) => setMonth(`${monthYear}-${e.target.value}`)}>
                    {MONTHS.map((name, i) => <option key={name} value={String(i + 1).padStart(2, '0')}>{name}</option>)}
                  </Select>
                </Field>
                <Field label="Year" htmlFor="sor-year" className="w-auto">
                  <Select id="sor-year" value={monthYear} onChange={(e) => setMonth(`${e.target.value}-${monthNumber}`)}>
                    {years.map((y) => <option key={y} value={String(y)}>{y}</option>)}
                  </Select>
                </Field>
              </>
            )}

            {mode === 'custom' && (
              <>
                <Field label="From date" htmlFor="sor-from" error={draftErrors.from} className="w-auto">
                  <Input id="sor-from" type="date" value={from} max={today} onChange={(e) => setFrom(e.target.value)} />
                </Field>
                <Field label="To date (included)" htmlFor="sor-to" error={draftErrors.to} className="w-auto">
                  <Input id="sor-to" type="date" value={to} max={today} onChange={(e) => setTo(e.target.value)} />
                </Field>
              </>
            )}

            <div className="flex gap-2">
              <Button onClick={apply} className={cn(pendingChanges && 'ring-2 ring-amber-400 ring-offset-1')}>
                Apply Filters{pendingChanges && <span aria-hidden className="ml-1 text-amber-300">•</span>}
              </Button>
              <Button variant="outline" onClick={reset}>Reset</Button>
            </div>
          </div>
          <p className="text-xs text-muted-foreground">
            Dates are the day the order was <b>placed</b> (India time) — not invoice, dispatch or delivery date. This Month = 1st to today.
          </p>
          {pendingChanges && (
            <div role="status" className="rounded-md border border-amber-300 bg-amber-50 px-3 py-2 text-sm text-amber-900 dark:border-amber-700 dark:bg-amber-950/40 dark:text-amber-200">
              <b>Filters changed — not applied yet.</b> The report below, its downloads and print still use
              {data ? <> {data.filter.shop.name} · {data.filter.shop.code} · {data.filter.periodLabel} · {data.filter.statusLabel}</> : ' the previous filters'}.
              {' '}Press <b>Apply Filters</b> to update, or <b>Reset</b>.
            </div>
          )}
        </CardContent>
      </Card>

      {!appliedQuery && (
        <Card>
          <EmptyState
            icon={<Store className="size-8" />}
            title="Select a shop to see its orders"
            description="Choose a shop and a period, then Apply Filters. Shops can be searched by name, code or owner."
          />
        </Card>
      )}

      {appliedQuery && report.isLoading && <Card><LoadingBlock label="Preparing the report…" /></Card>}

      {/* A refused filter is the user's to correct (shop and filters stay as entered); anything else may be retried. */}
      {appliedQuery && apiError && (
        <Card>
          {apiError.details ? (
            <EmptyState
              icon={<CircleAlert className="size-8 text-destructive" />}
              title="Check the filters"
              description={Object.values(apiError.details).flat().join(' ')}
            />
          ) : (
            <ErrorState message={apiError.message} onRetry={() => void report.refetch()} />
          )}
        </Card>
      )}

      {data && s && !apiError && (
        <>
          <div className="mb-3 flex flex-wrap items-center gap-2 text-sm">
            <span className="font-semibold">{data.filter.shop.name}</span>
            <Badge tone="neutral">Code {data.filter.shop.code}</Badge>
            {data.filter.shop.isDeleted && <Badge tone="danger">Deleted shop</Badge>}
            {!data.filter.shop.isDeleted && !data.filter.shop.isActive && <Badge tone="neutral">Inactive shop</Badge>}
            <span className="text-muted-foreground">· {data.filter.periodLabel} · {data.filter.statusLabel}</span>
            {report.isFetching && <span className="text-xs text-muted-foreground">Updating…</span>}
          </div>

          <div className="mb-4 grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
            <StatCard label="Total orders" value={formatNumber(s.totalOrders)} hint="Distinct orders, all statuses shown" />
            <StatCard
              tone="primary"
              label="Order value (excl. cancelled & rejected)"
              value={formatCurrency(s.orderValue)}
              hint={`${formatNumber(s.valuedOrders)} orders · recorded order totals`}
              wrapLabel
            />
            <StatCard tone="danger" label="Cancelled" value={`${formatNumber(s.cancelledOrders)} · ${formatCurrency(s.cancelledValue)}`} hint="Not in order value" />
            <StatCard label="Rejected" value={`${formatNumber(s.rejectedOrders)} · ${formatCurrency(s.rejectedValue)}`} hint="Not in order value" />
          </div>

          <Card className="mb-4">
            <CardContent className="flex flex-col gap-3">
              <div>
                <p className="eyebrow mb-2 text-muted-foreground">Orders by status</p>
                <div className="flex flex-wrap gap-2">
                  {s.byStatus.map((row) => (
                    <Badge key={row.status} tone={row.orders > 0 ? ORDER_STATUS_TONE[row.status] : 'neutral'} className="tabular">
                      {ORDER_STATUS_LABELS[row.status]}: {row.orders} · {formatCurrency(row.value)}
                    </Badge>
                  ))}
                </div>
              </div>
              <div>
                <p className="eyebrow mb-2 text-muted-foreground">Ordered quantity by unit (excl. cancelled &amp; rejected)</p>
                {s.quantityByUnit.length === 0 ? (
                  <span className="text-sm text-muted-foreground">—</span>
                ) : (
                  <div className="flex flex-wrap gap-2">
                    {s.quantityByUnit.map((u) => <Badge key={u.unitCode} tone="info" className="tabular">{qty(u.quantity, u.unitCode)}</Badge>)}
                  </div>
                )}
              </div>
              <p className="text-xs text-muted-foreground">{data.definitions.dateBasis} {data.definitions.valueBasis}</p>
            </CardContent>
          </Card>

          <Card>
            <CardContent className="p-0">
              {!hasRows ? (
                <EmptyState title="No orders for this shop in this period" description="Try another period or status, or check the shop selected." />
              ) : (
                <>
                {/* Phone: one card per order, so status and total stay visible without sideways scrolling. */}
                <ul className="divide-y divide-border sm:hidden" aria-label="Orders">
                  {data.orders.items.map((o) => {
                    const isOpen = expanded.has(o.id);
                    const excluded = o.status === 'CANCELLED' || o.status === 'REJECTED';
                    return (
                      <li key={o.id} className="px-4 py-3">
                        <div className="flex items-center justify-between gap-2">
                          <Link to={`/orders/${o.id}`} className="font-medium text-primary hover:underline">{o.orderNumber}</Link>
                          <Badge tone={ORDER_STATUS_TONE[o.status]}>{ORDER_STATUS_LABELS[o.status]}</Badge>
                        </div>
                        <div className="mt-1 flex items-center justify-between gap-2 text-xs text-muted-foreground">
                          <span>{formatIstDateTime(o.orderDate)} · {o.itemCount} {o.itemCount === 1 ? 'line' : 'lines'}</span>
                          <span className={cn('tabular text-sm font-semibold text-foreground', excluded && 'text-muted-foreground line-through')}>{formatCurrency(o.totalAmount)}</span>
                        </div>
                        <div className="mt-0.5 text-xs text-muted-foreground">
                          {o.salesperson ? o.salesperson.name : `— ${o.placedBy ? `by ${o.placedBy}` : ''}`}
                        </div>
                        <Button variant="ghost" size="sm" className="mt-1 h-7 px-2" aria-expanded={isOpen} onClick={() => toggle(o.id)}>
                          {isOpen ? <ChevronDown className="size-4" /> : <ChevronRight className="size-4" />} {isOpen ? 'Hide items' : 'Show items'}
                        </Button>
                        {isOpen && <OrderItems order={o} compact />}
                      </li>
                    );
                  })}
                </ul>
                <div className="scrollbar-thin hidden w-full overflow-x-auto sm:block">
                  <table className="w-full text-sm">
                    <thead className="bg-muted/70">
                      <tr className="border-b border-border text-left">
                        <th scope="col" className="w-8 px-2 py-3"><span className="sr-only">Items</span></th>
                        {['Order No.', 'Order date (IST)', 'Shop', 'Salesperson', 'Status', 'Lines', 'Order total'].map((h, i) => (
                          <th key={i} scope="col" className={cn('eyebrow whitespace-nowrap px-3 py-3 text-muted-foreground', (h === 'Lines' || h === 'Order total') && 'text-right')}>{h}</th>
                        ))}
                      </tr>
                    </thead>
                    <tbody>
                      {data.orders.items.map((o) => {
                        const isOpen = expanded.has(o.id);
                        return (
                          <React.Fragment key={o.id}>
                            <tr className="border-b border-border/50 hover:bg-accent/40">
                              <td className="px-2 py-2">
                                <Button
                                  variant="ghost"
                                  size="icon"
                                  aria-expanded={isOpen}
                                  aria-label={`${isOpen ? 'Hide' : 'Show'} items of ${o.orderNumber}`}
                                  onClick={() => toggle(o.id)}
                                >
                                  {isOpen ? <ChevronDown className="size-4" /> : <ChevronRight className="size-4" />}
                                </Button>
                              </td>
                              <td className="whitespace-nowrap px-3 py-2 font-medium">
                                <Link to={`/orders/${o.id}`} className="text-primary hover:underline" title="Open the order">{o.orderNumber}</Link>
                              </td>
                              <td className="whitespace-nowrap px-3 py-2">{formatIstDateTime(o.orderDate)}</td>
                              <td className="whitespace-nowrap px-3 py-2">{data.filter.shop.name} <span className="text-muted-foreground">· {data.filter.shop.code}</span></td>
                              <td className="whitespace-nowrap px-3 py-2">
                                {o.salesperson ? o.salesperson.name : (
                                  <span className="text-muted-foreground">—{o.placedBy && <span className="ml-1 text-xs">by {o.placedBy}</span>}</span>
                                )}
                              </td>
                              <td className="whitespace-nowrap px-3 py-2"><Badge tone={ORDER_STATUS_TONE[o.status]}>{ORDER_STATUS_LABELS[o.status]}</Badge></td>
                              <td className="px-3 py-2 text-right tabular">{o.itemCount}</td>
                              <td className={cn('whitespace-nowrap px-3 py-2 text-right tabular', (o.status === 'CANCELLED' || o.status === 'REJECTED') && 'text-muted-foreground line-through')}>
                                {formatCurrency(o.totalAmount)}
                              </td>
                            </tr>
                            {isOpen && (
                              <tr className="border-b border-border/50 bg-muted/30">
                                <td />
                                <td colSpan={7} className="px-3 py-2">
                                  <OrderItems order={o} />
                                </td>
                              </tr>
                            )}
                          </React.Fragment>
                        );
                      })}
                    </tbody>
                  </table>
                </div>
                </>
              )}
              {hasRows && (
                <div className="border-t border-border">
                  <Pagination
                    page={data.orders.page}
                    perPage={data.orders.perPage}
                    total={data.orders.total}
                    totalPages={data.orders.totalPages}
                    onPageChange={(p) => { setExpanded(new Set()); params.setPage(p); }}
                  />
                </div>
              )}
            </CardContent>
          </Card>

          {printing && createPortal(<><style>{PRINT_CSS}</style><PrintSummary data={data} /></>, document.body)}
        </>
      )}
    </>
  );
}
