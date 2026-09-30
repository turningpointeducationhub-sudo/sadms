import { formatCurrency, formatNumber } from '@sfa/shared';
import { useQuery } from '@tanstack/react-query';
import { Plus, Truck } from 'lucide-react';
import * as React from 'react';
import { useNavigate } from 'react-router-dom';
import {
  Badge, Button, Card, Column, DataTable, EmptyState, Input, PageHeader, Pagination, Select,
} from '@/components/ui';
import { useDebounced, useListParams } from '@/hooks/useListParams';
import { apiList, parseApiError } from '@/lib/api';
import type { VehiclePlanListRow } from '@/types/vehiclePlans';

/**
 * Vehicle Plans list — Vehicle Planning Phase 3.
 *
 * Same list-page shape as every other SADMS list screen (PaymentCollection
 * SummaryPage.tsx is the closest sibling): useListParams for URL-backed
 * filter/sort/page state, a single GET per render, DataTable + Pagination.
 *
 * No Dispatch action anywhere — Phase 3 stops at PLANNED. DISPATCHED/
 * COMPLETED can exist in the status enum from a future phase, but this page
 * only ever shows them as a plain read-only badge, never an action.
 */

const STATUS_TONE: Record<string, 'neutral' | 'warning' | 'success' | 'danger'> = {
  DRAFT: 'neutral',
  PLANNED: 'warning',
  DISPATCHED: 'success',
  COMPLETED: 'success',
  CANCELLED: 'danger',
};

export function VehiclePlansPage() {
  const navigate = useNavigate();
  const params = useListParams({ sort: 'plan_date', order: 'desc' });

  const [searchInput, setSearchInput] = React.useState(params.search);
  const debouncedSearch = useDebounced(searchInput);

  React.useEffect(() => {
    if (debouncedSearch !== params.search) params.setSearch(debouncedSearch);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [debouncedSearch]);

  const queryFilters: Record<string, string> = {
    page: String(params.page),
    perPage: String(params.perPage),
  };
  if (params.filters.from) queryFilters.from = params.filters.from;
  if (params.filters.to) queryFilters.to = params.filters.to;
  if (params.filters.status) queryFilters.status = params.filters.status;
  if (params.filters.vehicleId) queryFilters.vehicleId = params.filters.vehicleId;
  if (params.filters.routeId) queryFilters.routeId = params.filters.routeId;
  if (params.filters.areaId) queryFilters.areaId = params.filters.areaId;
  if (params.search) queryFilters.search = params.search;
  if (params.sort) {
    queryFilters.sort = params.sort;
    queryFilters.order = params.order;
  }

  const plans = useQuery({
    queryKey: ['vehicle-plans', queryFilters],
    queryFn: () => apiList<VehiclePlanListRow>('/vehicle-plans', queryFilters),
    placeholderData: (previous) => previous,
  });

  const columns: Column<VehiclePlanListRow>[] = [
    {
      key: 'planNumber',
      header: 'Plan No',
      sortKey: 'plan_number',
      render: (row) => <span className="font-mono text-xs font-medium">{row.planNumber}</span>,
    },
    {
      key: 'planDate',
      header: 'Plan Date',
      sortKey: 'plan_date',
      render: (row) => new Date(row.planDate).toLocaleDateString('en-IN', { day: '2-digit', month: 'short', year: 'numeric' }),
    },
    { key: 'vehicle', header: 'Vehicle', render: (row) => <span className="font-mono text-xs">{row.registrationNumber}</span> },
    { key: 'driver', header: 'Driver', render: (row) => row.driverName },
    { key: 'route', header: 'Route / Beat', render: (row) => row.primaryRouteName ?? <span className="text-muted-foreground">—</span> },
    { key: 'area', header: 'Area', render: (row) => row.primaryAreaName ?? <span className="text-muted-foreground">—</span> },
    { key: 'orders', header: 'Orders', align: 'right', render: (row) => formatNumber(row.orderCount) },
    { key: 'retailers', header: 'Retailers', align: 'right', render: (row) => formatNumber(row.retailerCount) },
    { key: 'value', header: 'Total Value', align: 'right', render: (row) => formatCurrency(row.totalValue) },
    { key: 'weight', header: 'Weight', align: 'right', render: (row) => `${formatNumber(row.totalWeightKg, 3)} KG` },
    { key: 'volume', header: 'Volume', align: 'right', render: (row) => `${formatNumber(row.totalVolumeLtr, 3)} L` },
    {
      key: 'deliveryProgress',
      header: 'Delivery Progress',
      render: (row) => {
        const p = row.deliveryProgress;
        if (p.totalOrders === 0) return <span className="text-muted-foreground">—</span>;

        return (
          <div className="flex flex-wrap items-center gap-1 text-xs">
            <Badge tone="success">{p.delivered} delivered</Badge>
            {p.exceptions > 0 && <Badge tone="danger">{p.exceptions} exception{p.exceptions === 1 ? '' : 's'}</Badge>}
            {p.pending > 0 && <Badge tone="warning">{p.pending} pending</Badge>}
          </div>
        );
      },
    },
    {
      key: 'status',
      header: 'Status',
      render: (row) => <Badge tone={STATUS_TONE[row.status] ?? 'neutral'}>{row.status}</Badge>,
    },
    {
      key: 'actions',
      header: '',
      align: 'right',
      render: (row) => (
        <Button variant="outline" size="sm" onClick={() => navigate(`/vehicle-plans/${row.planId}`)}>
          View
        </Button>
      ),
    },
  ];

  return (
    <>
      <PageHeader
        title="Vehicle Plans"
        description={`${formatNumber(plans.data?.meta.total ?? 0)} vehicle plans`}
        actions={
          <Button onClick={() => navigate('/vehicle-plans/new')}>
            <Plus /> New Vehicle Plan
          </Button>
        }
      />

      <Card>
        <div className="flex flex-wrap items-end gap-2.5 border-b border-border p-4">
          <Input
            className="min-w-[220px] flex-1"
            placeholder="Search plan number, vehicle or route…"
            value={searchInput}
            onChange={(event) => setSearchInput(event.target.value)}
            aria-label="Search vehicle plans"
          />

          <label className="flex flex-col gap-1 text-xs">
            <span className="text-muted-foreground">From</span>
            <Input
              type="date" className="w-auto" value={params.filters.from ?? ''}
              onChange={(e) => params.update({ from: e.target.value })}
            />
          </label>
          <label className="flex flex-col gap-1 text-xs">
            <span className="text-muted-foreground">To</span>
            <Input
              type="date" className="w-auto" value={params.filters.to ?? ''}
              onChange={(e) => params.update({ to: e.target.value })}
            />
          </label>

          <Select
            className="w-auto min-w-[140px]"
            value={params.filters.status ?? ''}
            onChange={(e) => params.update({ status: e.target.value })}
            aria-label="Filter by status"
          >
            <option value="">Any status</option>
            <option value="DRAFT">Draft</option>
            <option value="PLANNED">Planned</option>
            <option value="CANCELLED">Cancelled</option>
          </Select>

          <Button variant="outline" onClick={() => { setSearchInput(''); params.reset(); }}>Reset</Button>
        </div>

        <DataTable
          columns={columns}
          rows={plans.data?.data ?? []}
          rowKey={(row) => row.planId}
          loading={plans.isLoading}
          error={plans.isError ? parseApiError(plans.error).message : null}
          sort={params.sort}
          order={params.order}
          onSort={params.setSort}
          onRowClick={(row) => navigate(`/vehicle-plans/${row.planId}`)}
          empty={
            <EmptyState
              icon={<Truck className="size-8" />}
              title="No vehicle plans yet"
              description="Create a vehicle plan to group approved orders onto a delivery run."
              action={<Button onClick={() => navigate('/vehicle-plans/new')}><Plus /> New Vehicle Plan</Button>}
            />
          }
        />

        {plans.data?.meta && (
          <Pagination
            page={plans.data.meta.page}
            perPage={plans.data.meta.perPage}
            total={plans.data.meta.total}
            totalPages={plans.data.meta.totalPages}
            onPageChange={params.setPage}
          />
        )}
      </Card>
    </>
  );
}
