import {
  formatCurrency, formatNumber, ORDER_STATUS_LABELS, ORDER_STATUS_TONE, type OrderStatus,
} from '@sfa/shared';
import { useQuery } from '@tanstack/react-query';
import { CalendarCheck, Download, Plus, Search, ShoppingCart, X } from 'lucide-react';
import * as React from 'react';
import { useNavigate } from 'react-router-dom';
import { toast } from 'sonner';
import {
  Badge, Button, Card, Column, DataTable, EmptyState, Input, PageHeader, Pagination, Select,
} from '@/components/ui';
import { RateRequestsQueue, useRateRequestsPendingCount } from '@/components/orders/RateRequestsQueue';
import { PodEvidenceViewer, PodStatusBadge } from '@/components/vehiclePlans/PodEvidenceViewer';
import type { PodStatus } from '@/types/podEvidence';
import { useDebounced, useListParams } from '@/hooks/useListParams';
import { useOptions } from '@/hooks/useOptions';
import { apiList, parseApiError } from '@/lib/api';
import { exportOrdersCsv, exportOrdersXlsx } from '@/lib/exportOrders';
import { useAuth } from '@/store/auth';
import { cn } from '@/lib/utils';
import { type PaymentStatus, paymentStatusLabel, paymentStatusTone } from '@/lib/paymentStatus';


interface OrderRow {
  id: string;
  orderNumber: string;
  status: OrderStatus;
  source: string;
  orderDate: string;
  totalAmount: number;
  totalWeightKg: number;
  totalVolumeLtr: number;
  itemCount: number;
  paymentStatus: PaymentStatus;
  /** Already returned by GET /orders (Payment V1 Phase 7) — no extra
   *  request per row, no extra request at all. */
  paidAmount: number;
  balance: number;
  retailer: { id: string; code: string; shopName: string };
  salesExecutive: { id: string; employeeCode: string; user: { name: string } } | null;
  /** Who created the order (placed_by_user_id) — P32 shows it as the salesperson of a salesperson booking. */
  placedBy?: { id: string | null; name: string };
  invoice: { invoiceNumber: string } | null;
  /** Computed server-side (OrderController.php) — never truncated the way a
   *  client-side cross-reference against a capped request list would be. */
  hasPendingRateRequest: boolean;
  /** Vehicle Planning Phase 6E3B — Admin only; absent entirely (never
   *  present as undefined/null) for any other role. Never computed here —
   *  always the server's own already-derived value. */
  podStatus?: PodStatus;
}

/**
 * order_date arrives as the stored UTC value without a zone ("2026-10-24 00:30:00.000"); `new Date()` on that string
 * reads it as the browser's local time. Parsed as UTC and shown in India time, so a 00:30 IST booking shows on its
 * own day (P32).
 */
function bookingDateTime(utc: string): string {
  const d = new Date(utc.includes('T') || utc.endsWith('Z') ? utc : `${utc.replace(' ', 'T')}Z`);
  if (Number.isNaN(d.getTime())) return utc;
  return d.toLocaleString('en-IN', {
    timeZone: 'Asia/Kolkata', day: '2-digit', month: 'short', year: 'numeric', hour: 'numeric', minute: '2-digit',
  });
}

/** "2026-10-24" -> "24 Oct 2026" (a calendar date, no time zone involved). */
function bookingDayLabel(date: string): string {
  const [y, m, d] = date.split('-').map(Number);
  if (!y || !m || !d) return date;
  return new Date(Date.UTC(y, m - 1, d)).toLocaleDateString('en-IN', {
    timeZone: 'UTC', day: '2-digit', month: 'short', year: 'numeric',
  });
}

const STATUSES: OrderStatus[] = [
  'PENDING', 'APPROVED', 'PACKED', 'DISPATCHED', 'OUT_FOR_DELIVERY', 'DELIVERED', 'CANCELLED', 'REJECTED',
];

export function OrdersPage() {
  const params = useListParams({ sort: 'orderDate', order: 'desc' });
  const navigate = useNavigate();
  const user = useAuth((state) => state.user);
  const isRetailer = user?.role === 'RETAILER';
  const isAdmin = user?.role === 'SUPER_ADMIN';

  // Rate Requests lives as a tab here rather than a new nav module — Rule 3
  // of the rate-approval workflow spec.
  const [tab, setTab] = React.useState<'orders' | 'rateRequests'>('orders');
  const pendingRateRequestCount = useRateRequestsPendingCount(isAdmin);

  // Only an Admin sees every executive's orders in the first place, so this
  // is the one role a "filter by salesperson" picker means anything for — a
  // Sales Executive is already scoped server-side to their own rows.
  const executives = useOptions('/sales-executives', { enabled: isAdmin });

  const [exporting, setExporting] = React.useState<'csv' | 'xlsx' | null>(null);
  // Vehicle Planning Phase 6E3B — Admin POD discoverability.
  const [podViewerOrder, setPodViewerOrder] = React.useState<OrderRow | null>(null);

  // Same filters currently applied to the on-screen list (search, status,
  // date range) — export never silently exports something the user isn't
  // looking at. page/perPage are stripped: the export functions walk every
  // page themselves rather than exporting only what's currently on screen.
  async function handleExport(kind: 'csv' | 'xlsx') {
    const { page: _page, perPage: _perPage, ...filters } = params.queryParams as Record<string, unknown>;

    setExporting(kind);

    try {
      const count = kind === 'csv'
        ? await exportOrdersCsv(filters, user?.name ?? 'orders', params.filters.from ?? '', params.filters.to ?? '')
        : await exportOrdersXlsx(filters, user?.name ?? 'orders', params.filters.from ?? '', params.filters.to ?? '');

      toast.success(count === 0 ? 'No orders match the current filters.' : `Exported ${count} order${count === 1 ? '' : 's'}.`);
    } catch (error) {
      toast.error(parseApiError(error).message);
    } finally {
      setExporting(null);
    }
  }

  const [searchInput, setSearchInput] = React.useState(params.search);
  const debouncedSearch = useDebounced(searchInput);

  React.useEffect(() => {
    if (debouncedSearch !== params.search) params.setSearch(debouncedSearch);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [debouncedSearch]);

  const orders = useQuery({
    queryKey: ['orders', params.queryParams],
    queryFn: () => apiList<OrderRow>('/orders', params.queryParams),
    placeholderData: (previous) => previous,
  });

  /*
   * P32 — the dashboard's "Today's Bookings" cards open this list with ?bookedOn=<IST date>&bookedBy=SALES_EXECUTIVE
   * (orders a salesperson booked that day, any status — the same rule the cards count). The server returns the
   * count and the combined saved order value of EVERY matching order (meta.total / meta.totalAmount), not just this
   * page, so the banner always equals the card. Other filters, when someone adds them, narrow both figures alike.
   */
  const bookedOn = params.filters.bookedOn;
  const bySalesperson = params.filters.bookedBy === 'SALES_EXECUTIVE';
  const meta = orders.data?.meta as (NonNullable<typeof orders.data>['meta'] & { totalAmount?: number }) | undefined;
  const narrowed = ['status', 'salesExecutiveId', 'from', 'to'].some((key) => !!params.filters[key]) || !!params.search;

  const columns: Column<OrderRow>[] = [
    {
      key: 'orderNumber',
      header: 'Order',
      sortKey: 'orderNumber',
      render: (row) => (
        <div className="min-w-0">
          <p className="truncate font-mono text-xs font-medium">{row.orderNumber}</p>
          <p className="truncate text-xs text-muted-foreground">{bookingDateTime(row.orderDate)}</p>
        </div>
      ),
    },
    {
      key: 'retailer',
      header: 'Retailer',
      render: (row) => (
        <div className="min-w-0">
          <p className="truncate font-medium">{row.retailer.shopName}</p>
          <p className="truncate text-xs text-muted-foreground">{row.retailer.code}</p>
        </div>
      ),
    },
    {
      key: 'executive',
      header: 'Salesperson',
      // A salesperson booking shows the salesperson who booked it (the creator), which stays right even if the
      // order's assigned executive is later changed or cleared.
      render: (row) => (
        <span className="text-sm">
          {(bySalesperson ? row.placedBy?.name : null) ?? row.salesExecutive?.user.name ?? <span className="text-muted-foreground">—</span>}
        </span>
      ),
    },
    {
      key: 'items',
      header: 'Lines',
      align: 'right',
      render: (row) => formatNumber(row.itemCount),
    },
    {
      key: 'weight',
      header: 'Weight',
      sortKey: 'totalWeightKg',
      align: 'right',
      render: (row) => <span className="text-sm">{formatNumber(row.totalWeightKg, 3)} KG</span>,
    },
    {
      key: 'volume',
      header: 'Volume',
      align: 'right',
      render: (row) =>
        row.totalVolumeLtr > 0
          ? <span className="text-sm">{formatNumber(row.totalVolumeLtr, 2)} L</span>
          : <span className="text-xs text-muted-foreground">—</span>,
    },
    {
      key: 'total',
      header: 'Value',
      sortKey: 'totalAmount',
      align: 'right',
      render: (row) => <span className="font-medium">{formatCurrency(row.totalAmount)}</span>,
    },
    {
      key: 'received',
      header: 'Received',
      sortKey: 'paidAmount',
      align: 'right',
      render: (row) => <span className="text-sm">{formatCurrency(row.paidAmount)}</span>,
    },
    {
      key: 'balance',
      header: 'Balance',
      align: 'right',
      render: (row) => (
        <span className={cn('text-sm', row.balance > 0 && 'font-medium')}>
          {formatCurrency(row.balance)}
        </span>
      ),
    },
    {
      key: 'paymentStatus',
      header: 'Payment',
      render: (row) => <Badge tone={paymentStatusTone(row.paymentStatus)}>{paymentStatusLabel(row.paymentStatus)}</Badge>,
    },
    {
      key: 'status',
      header: 'Status',
      sortKey: 'status',
      render: (row) => (
        <div className="flex flex-wrap items-center gap-1">
          <Badge tone={ORDER_STATUS_TONE[row.status]}>{ORDER_STATUS_LABELS[row.status]}</Badge>
          {row.hasPendingRateRequest && <Badge tone="warning">Rate approval pending</Badge>}
        </div>
      ),
    },
    {
      key: 'invoice',
      header: 'Invoice',
      render: (row) =>
        row.invoice
          ? <span className="font-mono text-xs">{row.invoice.invoiceNumber}</span>
          : <span className="text-xs text-muted-foreground">—</span>,
    },
    // Vehicle Planning Phase 6E3B — Admin-only discoverability; the backend
    // itself never attaches podStatus for any other role (see
    // OrderController::index()'s own Auth::role() === 'SUPER_ADMIN' guard),
    // so gating the column here too is belt-and-suspenders, not the actual
    // security boundary.
    ...(isAdmin ? [{
      key: 'pod',
      header: 'POD',
      render: (row: OrderRow) =>
        !row.podStatus || row.podStatus === 'NOT_APPLICABLE' ? (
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
    } satisfies Column<OrderRow>] : []),
  ];

  return (
    <>
      <PageHeader
        title="Orders"
        description={`${formatNumber(orders.data?.meta.total ?? 0)} order(s)`}
        actions={
          <>
            <Button
              loading={exporting === 'csv'}
              disabled={exporting !== null}
              onClick={() => void handleExport('csv')}
            >
              <Download /> Export CSV
            </Button>
            <Button
              loading={exporting === 'xlsx'}
              disabled={exporting !== null}
              onClick={() => void handleExport('xlsx')}
            >
              <Download /> Export Excel
            </Button>
            <Button onClick={() => navigate('/orders/new')}>
              <Plus /> New order
            </Button>
          </>
        }
      />

      {isAdmin && (
        <div className="mb-4 flex gap-1 border-b border-border">
          <button
            type="button"
            onClick={() => setTab('orders')}
            className={cn(
              'border-b-2 px-3 py-2 text-sm font-medium transition-colors',
              tab === 'orders'
                ? 'border-primary text-foreground'
                : 'border-transparent text-muted-foreground hover:text-foreground',
            )}
          >
            Orders
          </button>
          <button
            type="button"
            onClick={() => setTab('rateRequests')}
            className={cn(
              'flex items-center gap-1.5 border-b-2 px-3 py-2 text-sm font-medium transition-colors',
              tab === 'rateRequests'
                ? 'border-primary text-foreground'
                : 'border-transparent text-muted-foreground hover:text-foreground',
            )}
          >
            Rate requests
            {!!pendingRateRequestCount.data && (
              <Badge tone="warning">{pendingRateRequestCount.data}</Badge>
            )}
          </button>
        </div>
      )}

      {tab === 'rateRequests' && isAdmin ? (
        <Card>
          <RateRequestsQueue />
        </Card>
      ) : (
      <Card>
        <div className="flex flex-wrap items-end gap-2.5 border-b border-border p-4">
          <div className="relative min-w-[200px] flex-1">
            <Search className="pointer-events-none absolute left-2.5 top-2.5 size-4 text-muted-foreground" />
            <Input
              className="pl-8"
              placeholder="Search order number or shop…"
              value={searchInput}
              onChange={(event) => setSearchInput(event.target.value)}
              aria-label="Search orders"
            />
          </div>

          <Select
            className="w-auto min-w-[150px]"
            value={params.filters.status ?? ''}
            onChange={(event) => params.update({ status: event.target.value })}
            aria-label="Filter by status"
          >
            <option value="">All statuses</option>
            {STATUSES.map((status) => (
              <option key={status} value={status}>{ORDER_STATUS_LABELS[status]}</option>
            ))}
          </Select>

          {isAdmin && (
            <Select
              className="w-auto min-w-[150px]"
              value={params.filters.salesExecutiveId ?? ''}
              onChange={(event) => params.update({ salesExecutiveId: event.target.value })}
              aria-label="Filter by salesperson"
            >
              <option value="">All Salespersons</option>
              {executives.asSelect().map((option) => (
                <option key={option.value} value={option.value}>{option.label}</option>
              ))}
            </Select>
          )}

          <div className="flex flex-col gap-1.5">
            <label className="text-xs font-medium text-muted-foreground" htmlFor="from">From</label>
            <Input
              id="from"
              type="date"
              className="w-auto"
              value={params.filters.from ?? ''}
              onChange={(event) => params.update({ from: event.target.value })}
            />
          </div>

          <div className="flex flex-col gap-1.5">
            <label className="text-xs font-medium text-muted-foreground" htmlFor="to">To</label>
            <Input
              id="to"
              type="date"
              className="w-auto"
              value={params.filters.to ?? ''}
              onChange={(event) => params.update({ to: event.target.value })}
            />
          </div>

          <Button variant="outline" onClick={params.reset}>Reset</Button>
        </div>

        {bookedOn && (
          <div
            className="flex flex-wrap items-center justify-between gap-3 border-b border-border bg-primary/5 px-4 py-3"
            role="status"
            aria-live="polite"
          >
            <div className="flex min-w-0 items-start gap-2.5">
              <CalendarCheck className="mt-0.5 size-4 shrink-0 text-primary" aria-hidden />
              <div className="min-w-0">
                <p className="text-sm font-medium">
                  Booked on {bookingDayLabel(bookedOn)} <span className="font-normal text-muted-foreground">(India time)</span>
                </p>
                <p className="text-xs text-muted-foreground">
                  {narrowed
                    ? 'Other filters applied — totals cover the filtered orders'
                    : bySalesperson ? 'All sales personnel · All statuses' : 'All bookings (any creator) · All statuses'}
                </p>
              </div>
            </div>
            <div className="flex items-center gap-4">
              {orders.isError ? (
                <p className="text-sm text-destructive">Totals unavailable</p>
              ) : (
                <dl className="flex items-baseline gap-4 text-right">
                  <div>
                    <dt className="eyebrow text-muted-foreground">Bookings</dt>
                    <dd className="metric text-lg" data-testid="booked-total-count">
                      {meta ? formatNumber(meta.total) : '…'}
                    </dd>
                  </div>
                  <div>
                    <dt className="eyebrow text-muted-foreground">Booking amount</dt>
                    <dd className="metric text-lg" data-testid="booked-total-amount">
                      {meta && typeof meta.totalAmount === 'number' ? formatCurrency(meta.totalAmount) : '…'}
                    </dd>
                  </div>
                </dl>
              )}
              <Button variant="ghost" size="sm" onClick={() => params.update({ bookedOn: '', bookedBy: '' })} aria-label="Clear booking date filter">
                <X /> Clear
              </Button>
            </div>
          </div>
        )}

        <DataTable
          columns={columns}
          rows={orders.data?.data ?? []}
          rowKey={(row) => row.id}
          loading={orders.isLoading}
          error={orders.isError ? parseApiError(orders.error).message : null}
          sort={params.sort}
          order={params.order}
          onSort={params.setSort}
          onRowClick={(row) => navigate(`/orders/${row.id}`)}
          empty={
            <EmptyState
              icon={<ShoppingCart className="size-8" />}
              title="No orders found"
              description={isRetailer ? 'Place your first order from the catalogue.' : 'Adjust your filters, or capture a new order.'}
            />
          }
        />

        {orders.data && (
          <div className="border-t border-border">
            <Pagination
              page={orders.data.meta.page}
              perPage={orders.data.meta.perPage}
              total={orders.data.meta.total}
              totalPages={orders.data.meta.totalPages}
              onPageChange={params.setPage}
            />
          </div>
        )}
      </Card>
      )}

      {isAdmin && (
        <PodEvidenceViewer
          orderId={podViewerOrder?.id ?? null}
          orderNumber={podViewerOrder?.orderNumber ?? ''}
          onOpenChange={(open) => !open && setPodViewerOrder(null)}
        />
      )}
    </>
  );
}
