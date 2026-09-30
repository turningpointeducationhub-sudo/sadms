import { formatCurrency, formatNumber } from '@sfa/shared';
import { useQuery } from '@tanstack/react-query';
import { CheckCircle2, CircleDollarSign, Clock, IndianRupee, Wallet } from 'lucide-react';
import * as React from 'react';
import {
  Badge, Button, Card, CardContent, Column, DataTable, EmptyState, Field, Input, PageHeader,
  Pagination, Select, StatCard,
} from '@/components/ui';
import { useDebounced, useListParams } from '@/hooks/useListParams';
import { useOptions } from '@/hooks/useOptions';
import { apiGet, parseApiError } from '@/lib/api';
import { useAuth } from '@/store/auth';
import { PAYMENT_STATUS_OPTIONS, type PaymentStatus, paymentStatusLabel, paymentStatusTone } from '@/lib/paymentStatus';

/**
 * Payment / Collection Summary.
 *
 * A flat, one-row-per-order report — its own page rather than a tab bolted
 * onto Sales Reports (ReportsPage.tsx), which groups order_items into
 * dimension buckets and has no per-order grain to show. Same relationship
 * to Order Summary: a sibling top-level route, not a mode of an existing
 * page, matching how /order-summary already sits beside /reports rather
 * than inside it.
 *
 * Every payment figure here comes straight from GET /reports/payment-summary
 * (PaymentReportController.php), which itself reads orders.paid_amount /
 * orders.payment_status — the cache PaymentService keeps in sync — never a
 * fresh per-row payments aggregation.
 */


const ORDER_STATUSES = [
  'PENDING', 'APPROVED', 'PACKED', 'DISPATCHED', 'OUT_FOR_DELIVERY', 'DELIVERED', 'CANCELLED', 'REJECTED',
];

interface SummaryRow {
  orderId: string;
  orderNumber: string;
  orderDate: string;
  retailerId: string;
  retailerName: string;
  salespersonId: string | null;
  salespersonName: string | null;
  orderStatus: string;
  totalAmount: number;
  paidAmount: number;
  balance: number;
  paymentStatus: PaymentStatus;
  lastPaymentDate: string | null;
}

interface SummaryResponse {
  summary: {
    totalSales: number;
    totalReceived: number;
    totalOutstanding: number;
    paidCount: number;
    partialCount: number;
    unpaidCount: number;
    /** Settlement-status backend (2026-09-26) only. */
    refundDueCount?: number;
    creditedCount?: number;
  };
  rows: SummaryRow[];
  pagination: { page: number; perPage: number; total: number; totalPages: number };
}

function firstOfMonth(): string {
  const now = new Date();

  return new Date(now.getFullYear(), now.getMonth(), 1).toISOString().slice(0, 10);
}

export function PaymentCollectionSummaryPage() {
  const params = useListParams({ sort: 'orderDate', order: 'desc' });
  const isAdmin = useAuth((state) => state.user?.role === 'SUPER_ADMIN');

  const from = params.filters.from ?? firstOfMonth();
  const to = params.filters.to ?? new Date().toISOString().slice(0, 10);
  const paymentStatus = params.filters.paymentStatus ?? 'ALL';
  const status = params.filters.status ?? '';
  const salesExecutiveId = params.filters.salesExecutiveId ?? '';
  const retailerId = params.filters.retailerId ?? '';

  // Salesperson filter is admin-only UI, same convention OrdersPage.tsx
  // already uses — a Sales Executive is already scoped server-side to their
  // own orders regardless (Auth::orderScope() inside OrderFilter::build()),
  // so the picker would only ever offer a choice that changes nothing.
  const executives = useOptions('/sales-executives', { enabled: isAdmin });
  const retailers = useOptions('/retailers');

  const [searchInput, setSearchInput] = React.useState(params.search);
  const debouncedSearch = useDebounced(searchInput);

  React.useEffect(() => {
    if (debouncedSearch !== params.search) params.setSearch(debouncedSearch);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [debouncedSearch]);

  const queryFilters: Record<string, string> = {
    from, to,
    page: String(params.page),
    perPage: String(params.perPage),
  };
  if (paymentStatus !== 'ALL') queryFilters.paymentStatus = paymentStatus;
  if (status) queryFilters.status = status;
  if (salesExecutiveId) queryFilters.salesExecutiveId = salesExecutiveId;
  if (retailerId) queryFilters.retailerId = retailerId;
  if (params.search) queryFilters.search = params.search;
  if (params.sort) {
    queryFilters.sort = params.sort;
    queryFilters.order = params.order;
  }

  const report = useQuery({
    queryKey: ['payment-summary', queryFilters],
    queryFn: () => apiGet<SummaryResponse>('/reports/payment-summary', queryFilters),
    placeholderData: (previous) => previous,
  });

  const data = report.data;
  const summary = data?.summary;

  function formatLastPayment(value: string | null): string {
    if (!value) return '—';

    return new Date(value).toLocaleDateString('en-IN', { day: '2-digit', month: 'short', year: 'numeric' });
  }

  const columns: Column<SummaryRow>[] = [
    {
      key: 'order',
      header: 'Order No',
      sortKey: 'orderNumber',
      render: (row) => (
        <div className="min-w-0">
          <p className="truncate font-mono text-xs font-medium">{row.orderNumber}</p>
          <p className="truncate text-xs text-muted-foreground">
            {new Date(row.orderDate).toLocaleDateString('en-IN', { day: '2-digit', month: 'short', year: 'numeric' })}
          </p>
        </div>
      ),
    },
    {
      key: 'retailer',
      header: 'Retailer',
      sortKey: 'retailerName',
      render: (row) => <span className="truncate font-medium">{row.retailerName}</span>,
    },
    {
      key: 'salesperson',
      header: 'Salesperson',
      sortKey: 'salespersonName',
      render: (row) => row.salespersonName ?? <span className="text-muted-foreground">—</span>,
    },
    {
      key: 'orderStatus',
      header: 'Order Status',
      render: (row) => <Badge tone="outline">{row.orderStatus.replace(/_/g, ' ')}</Badge>,
    },
    {
      key: 'total',
      header: 'Total',
      sortKey: 'totalAmount',
      align: 'right',
      render: (row) => <span className="font-medium">{formatCurrency(row.totalAmount)}</span>,
    },
    {
      key: 'received',
      header: 'Received',
      sortKey: 'paidAmount',
      align: 'right',
      render: (row) => formatCurrency(row.paidAmount),
    },
    {
      key: 'balance',
      header: 'Balance',
      sortKey: 'balance',
      align: 'right',
      render: (row) => (
        <span className={row.balance > 0 ? 'font-medium text-destructive' : ''}>{formatCurrency(row.balance)}</span>
      ),
    },
    {
      key: 'paymentStatus',
      header: 'Payment Status',
      sortKey: 'paymentStatus',
      render: (row) => <Badge tone={paymentStatusTone(row.paymentStatus)}>{paymentStatusLabel(row.paymentStatus)}</Badge>,
    },
    {
      key: 'lastPayment',
      header: 'Last Payment',
      sortKey: 'lastPaymentDate',
      render: (row) => <span className="text-xs text-muted-foreground">{formatLastPayment(row.lastPaymentDate)}</span>,
    },
  ];

  return (
    <>
      <PageHeader
        title="Payment / Collection Summary"
        description="Which orders are paid, partially paid, or still outstanding — across the same fulfilled-order scope Sales Reports uses."
      />

      <div className="mb-4 grid grid-cols-2 gap-3 lg:grid-cols-3 2xl:grid-cols-6">
        <StatCard
          tone="primary" label="Total Sales" value={formatCurrency(summary?.totalSales ?? 0)}
          icon={<IndianRupee className="size-5" />} loading={report.isLoading}
          wrapLabel wrapValue
        />
        <StatCard
          tone="success" label="Total Received" value={formatCurrency(summary?.totalReceived ?? 0)}
          icon={<Wallet className="size-5" />} loading={report.isLoading}
          wrapLabel wrapValue
        />
        <StatCard
          tone="danger" label="Total Outstanding" value={formatCurrency(summary?.totalOutstanding ?? 0)}
          icon={<CircleDollarSign className="size-5" />} loading={report.isLoading}
          wrapLabel wrapValue
        />
        <StatCard
          tone="success" label="Fully Paid" value={formatNumber(summary?.paidCount ?? 0)}
          hint="orders" icon={<CheckCircle2 className="size-5" />} loading={report.isLoading}
          wrapLabel wrapValue
        />
        <StatCard
          tone="warning" label="Partially Paid" value={formatNumber(summary?.partialCount ?? 0)}
          hint="orders" icon={<Clock className="size-5" />} loading={report.isLoading}
          wrapLabel wrapValue
        />
        <StatCard
          tone="default" label="Unpaid" value={formatNumber(summary?.unpaidCount ?? 0)}
          hint="orders" loading={report.isLoading}
          wrapLabel wrapValue
        />
        {(summary?.refundDueCount ?? 0) > 0 && (
          <StatCard
            tone="danger" label="Refund Due" value={formatNumber(summary?.refundDueCount ?? 0)}
            hint="orders owed money back" loading={report.isLoading}
            wrapLabel wrapValue
          />
        )}
        {(summary?.creditedCount ?? 0) > 0 && (
          <StatCard
            tone="default" label="Fully Credited" value={formatNumber(summary?.creditedCount ?? 0)}
            hint="orders" loading={report.isLoading}
            wrapLabel wrapValue
          />
        )}
      </div>

      <Card className="mb-4">
        <CardContent className="flex flex-wrap items-end gap-3">
          <Field label="From" htmlFor="from" className="w-auto">
            <Input id="from" type="date" value={from} onChange={(e) => params.update({ from: e.target.value })} />
          </Field>
          <Field label="To" htmlFor="to" className="w-auto">
            <Input id="to" type="date" value={to} onChange={(e) => params.update({ to: e.target.value })} />
          </Field>

          <Field label="Payment status" htmlFor="paymentStatus" className="min-w-[150px]">
            <Select
              id="paymentStatus" value={paymentStatus}
              onChange={(e) => params.update({ paymentStatus: e.target.value === 'ALL' ? undefined : e.target.value })}
            >
              <option value="ALL">All</option>
              {PAYMENT_STATUS_OPTIONS.map((o) => <option key={o.value} value={o.value}>{o.label}</option>)}
            </Select>
          </Field>

          <Field label="Order status" htmlFor="status" className="min-w-[170px]">
            <Select id="status" value={status} onChange={(e) => params.update({ status: e.target.value })}>
              <option value="">Fulfilled statuses (default)</option>
              {ORDER_STATUSES.map((s) => (
                <option key={s} value={s}>{s.replace(/_/g, ' ')}</option>
              ))}
            </Select>
          </Field>

          {isAdmin && (
            <Field label="Salesperson" htmlFor="se" className="min-w-[170px]">
              <Select id="se" value={salesExecutiveId} onChange={(e) => params.update({ salesExecutiveId: e.target.value })}>
                <option value="">All salespeople</option>
                {executives.asSelect().map((o) => (
                  <option key={o.value} value={o.value}>{o.label}</option>
                ))}
              </Select>
            </Field>
          )}

          <Field label="Retailer" htmlFor="retailer" className="min-w-[170px]">
            <Select id="retailer" value={retailerId} onChange={(e) => params.update({ retailerId: e.target.value })}>
              <option value="">All retailers</option>
              {retailers.asSelect().map((o) => (
                <option key={o.value} value={o.value}>{o.label}</option>
              ))}
            </Select>
          </Field>

          <Field label="Search" htmlFor="search" className="min-w-[200px] flex-1">
            <Input
              id="search" value={searchInput} onChange={(e) => setSearchInput(e.target.value)}
              placeholder="Order number or retailer…"
            />
          </Field>

          <Button variant="outline" onClick={() => { setSearchInput(''); params.reset(); }}>Reset</Button>
        </CardContent>
      </Card>

      <Card>
        <DataTable
          columns={columns}
          rows={data?.rows ?? []}
          rowKey={(row) => row.orderId}
          loading={report.isLoading}
          error={report.isError ? parseApiError(report.error).message : null}
          sort={params.sort}
          order={params.order}
          onSort={params.setSort}
          empty={
            <EmptyState
              title="No orders match these filters"
              description="Try widening the date range or clearing a filter."
            />
          }
        />
        {data?.pagination && (
          <Pagination
            page={data.pagination.page}
            perPage={data.pagination.perPage}
            total={data.pagination.total}
            totalPages={data.pagination.totalPages}
            onPageChange={params.setPage}
          />
        )}
      </Card>
    </>
  );
}
