import { formatCurrency } from '@sfa/shared';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Check, X } from 'lucide-react';
import * as React from 'react';
import { toast } from 'sonner';
import {
  Badge, Button, Column, DataTable, EmptyState, Input, Pagination, Select,
} from '@/components/ui';
import {
  Dialog, DialogBody, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle,
} from '@/components/ui/dialog';
import { useOptions } from '@/hooks/useOptions';
import { apiList, apiPatch, parseApiError } from '@/lib/api';

/**
 * Admin's review queue for order-specific rate requests — SUPER_ADMIN only
 * (RateChangeRequestController.php enforces the same server-side; this is
 * display only). Deliberately independent filter/page state rather than
 * reusing OrdersPage's own useListParams: both tabs share one route, and a
 * URL-driven ?status= meant for one would otherwise leak into the other.
 */

interface RateRequestRow {
  id: string;
  orderId: string;
  orderItemId: string;
  originalRate: number;
  requestedRate: number;
  reason: string | null;
  status: 'PENDING' | 'APPROVED' | 'REJECTED';
  requestedAt: string;
  decidedByName: string | null;
  decidedAt: string | null;
  remarks: string | null;
  orderNumber: string;
  orderStatus: string;
  retailerName: string;
  executiveName: string;
  productName: string;
  sku: string;
}

const STATUSES: Array<RateRequestRow['status']> = ['PENDING', 'APPROVED', 'REJECTED'];

export function RateRequestsQueue() {
  const [page, setPage] = React.useState(1);
  const [status, setStatus] = React.useState<string>('PENDING');
  const [salesExecutiveId, setSalesExecutiveId] = React.useState('');
  const [from, setFrom] = React.useState('');
  const [to, setTo] = React.useState('');
  const [deciding, setDeciding] = React.useState<{ row: RateRequestRow; approve: boolean } | null>(null);
  const [remarks, setRemarks] = React.useState('');

  const executives = useOptions('/sales-executives');
  const queryClient = useQueryClient();

  const filters = {
    page, perPage: 20,
    ...(status ? { status } : {}),
    ...(salesExecutiveId ? { salesExecutiveId } : {}),
    ...(from ? { from } : {}),
    ...(to ? { to } : {}),
  };

  const requests = useQuery({
    queryKey: ['rate-requests', filters],
    queryFn: () => apiList<RateRequestRow>('/rate-requests', filters),
    placeholderData: (previous) => previous,
  });

  const decide = useMutation({
    mutationFn: ({ id, approve, remarks }: { id: string; approve: boolean; remarks: string }) =>
      apiPatch(`/rate-requests/${id}/${approve ? 'approve' : 'reject'}`, remarks.trim() === '' ? {} : { remarks: remarks.trim() }),
    onSuccess: async (_data, variables) => {
      toast.success(variables.approve ? 'Rate change approved.' : 'Rate change rejected.');
      setDeciding(null);
      setRemarks('');
      await queryClient.invalidateQueries({ queryKey: ['rate-requests'] });
      await queryClient.invalidateQueries({ queryKey: ['orders'] });
    },
    onError: (error) => toast.error(parseApiError(error).message),
  });

  const resetFilters = () => {
    setPage(1);
    setStatus('PENDING');
    setSalesExecutiveId('');
    setFrom('');
    setTo('');
  };

  const columns: Column<RateRequestRow>[] = [
    {
      key: 'order',
      header: 'Order',
      render: (row) => <span className="font-mono text-xs font-medium">{row.orderNumber}</span>,
    },
    {
      key: 'retailer',
      header: 'Retailer',
      render: (row) => <span className="text-sm">{row.retailerName}</span>,
    },
    {
      key: 'executive',
      header: 'Salesperson',
      render: (row) => <span className="text-sm">{row.executiveName}</span>,
    },
    {
      key: 'product',
      header: 'Product',
      render: (row) => (
        <div className="min-w-0">
          <p className="truncate font-medium">{row.productName}</p>
          <p className="truncate text-xs text-muted-foreground">{row.sku}</p>
        </div>
      ),
    },
    {
      key: 'original',
      header: 'Original rate',
      align: 'right',
      render: (row) => <span className="tabular">{formatCurrency(row.originalRate)}</span>,
    },
    {
      key: 'requested',
      header: 'Requested rate',
      align: 'right',
      render: (row) => <span className="font-medium tabular">{formatCurrency(row.requestedRate)}</span>,
    },
    {
      key: 'difference',
      header: 'Difference',
      align: 'right',
      render: (row) => {
        const diff = row.requestedRate - row.originalRate;

        return (
          <span className={`tabular ${diff < 0 ? 'text-destructive' : 'text-success'}`}>
            {diff > 0 ? '+' : ''}{formatCurrency(diff)}
          </span>
        );
      },
    },
    {
      key: 'reason',
      header: 'Reason',
      render: (row) => (
        <span className="text-xs text-muted-foreground">{row.reason ?? '—'}</span>
      ),
    },
    {
      key: 'status',
      header: 'Status',
      render: (row) => (
        <Badge tone={row.status === 'APPROVED' ? 'success' : row.status === 'REJECTED' ? 'danger' : 'warning'}>
          {row.status === 'PENDING' ? 'Pending' : row.status === 'APPROVED' ? 'Approved' : 'Rejected'}
        </Badge>
      ),
    },
    {
      key: 'actions',
      header: '',
      align: 'right',
      render: (row) =>
        row.status === 'PENDING' && row.orderStatus === 'PENDING' ? (
          <div className="flex justify-end gap-1">
            <Button size="sm" onClick={() => setDeciding({ row, approve: true })}>
              <Check className="size-3.5" /> Approve
            </Button>
            <Button size="sm" variant="outline" className="text-destructive" onClick={() => setDeciding({ row, approve: false })}>
              <X className="size-3.5" /> Reject
            </Button>
          </div>
        ) : row.status === 'PENDING' ? (
          <span className="text-xs text-muted-foreground">Order no longer pending</span>
        ) : null,
    },
  ];

  return (
    <>
      <div className="flex flex-wrap items-end gap-2.5 border-b border-border p-4">
        <Select
          className="w-auto min-w-[140px]"
          value={status}
          onChange={(event) => { setStatus(event.target.value); setPage(1); }}
          aria-label="Filter by status"
        >
          <option value="">All statuses</option>
          {STATUSES.map((s) => (
            <option key={s} value={s}>{s === 'PENDING' ? 'Pending' : s === 'APPROVED' ? 'Approved' : 'Rejected'}</option>
          ))}
        </Select>

        <Select
          className="w-auto min-w-[150px]"
          value={salesExecutiveId}
          onChange={(event) => { setSalesExecutiveId(event.target.value); setPage(1); }}
          aria-label="Filter by salesperson"
        >
          <option value="">All Salespersons</option>
          {executives.asSelect().map((option) => (
            <option key={option.value} value={option.value}>{option.label}</option>
          ))}
        </Select>

        <div className="flex flex-col gap-1.5">
          <label className="text-xs font-medium text-muted-foreground" htmlFor="rr-from">From</label>
          <Input id="rr-from" type="date" className="w-auto" value={from} onChange={(event) => { setFrom(event.target.value); setPage(1); }} />
        </div>
        <div className="flex flex-col gap-1.5">
          <label className="text-xs font-medium text-muted-foreground" htmlFor="rr-to">To</label>
          <Input id="rr-to" type="date" className="w-auto" value={to} onChange={(event) => { setTo(event.target.value); setPage(1); }} />
        </div>

        <Button variant="outline" onClick={resetFilters}>Reset</Button>
      </div>

      <DataTable
        columns={columns}
        rows={requests.data?.data ?? []}
        rowKey={(row) => row.id}
        loading={requests.isLoading}
        error={requests.isError ? parseApiError(requests.error).message : null}
        empty={<EmptyState title="No rate requests" description="Requests raised by Sales Executives will show up here." />}
      />

      {requests.data && (
        <div className="border-t border-border">
          <Pagination
            page={requests.data.meta.page}
            perPage={requests.data.meta.perPage}
            total={requests.data.meta.total}
            totalPages={requests.data.meta.totalPages}
            onPageChange={setPage}
          />
        </div>
      )}

      <Dialog open={deciding !== null} onOpenChange={(open) => { if (!open) { setDeciding(null); setRemarks(''); } }}>
        <DialogContent size="sm">
          <DialogHeader>
            <DialogTitle>{deciding?.approve ? 'Approve' : 'Reject'} rate change?</DialogTitle>
            <DialogDescription>
              {deciding && (
                <>
                  {deciding.row.productName} on {deciding.row.orderNumber}:{' '}
                  {formatCurrency(deciding.row.originalRate)} → {formatCurrency(deciding.row.requestedRate)}
                </>
              )}
            </DialogDescription>
          </DialogHeader>
          <DialogBody>
            <label className="mb-1.5 block text-xs font-medium text-muted-foreground" htmlFor="decision-remarks">
              Remarks (optional)
            </label>
            <textarea
              id="decision-remarks"
              rows={3}
              maxLength={500}
              value={remarks}
              onChange={(event) => setRemarks(event.target.value)}
              className="flex w-full rounded-md border border-input bg-background px-3 py-2 text-sm shadow-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
            />
          </DialogBody>
          <DialogFooter>
            <Button variant="outline" onClick={() => { setDeciding(null); setRemarks(''); }} disabled={decide.isPending}>
              Cancel
            </Button>
            <Button
              variant={deciding?.approve ? 'default' : 'destructive'}
              loading={decide.isPending}
              onClick={() => deciding && decide.mutate({ id: deciding.row.id, approve: deciding.approve, remarks })}
            >
              {deciding?.approve ? 'Approve' : 'Reject'}
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </>
  );
}

/**
 * Pending-request count for the Orders tab badge — SUPER_ADMIN only
 * (matches the endpoint's own role gate). The per-row "Rate approval
 * pending" indicator on the Orders list does NOT use this: it reads
 * hasPendingRateRequest directly off each /orders row (OrderController.php),
 * computed server-side per row rather than cross-referenced against a
 * capped client-side list — a first attempt at this used a top-100
 * cross-reference and was replaced after review flagged the false-negative
 * risk past 100 tenant-wide pending requests.
 */
export function useRateRequestsPendingCount(enabled: boolean) {
  return useQuery({
    queryKey: ['rate-requests', 'pending-count'],
    queryFn: () => apiList<RateRequestRow>('/rate-requests', { status: 'PENDING', perPage: 1 }),
    select: (data) => data.meta.total,
    enabled,
  });
}
