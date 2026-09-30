import { formatCurrency, formatNumber } from '@sfa/shared';
import { useQuery } from '@tanstack/react-query';
import * as React from 'react';
import {
  Badge, Card, CardContent, Column, DataTable, EmptyState, Field, Input, Pagination, Select,
} from '@/components/ui';
import { useDebounced } from '@/hooks/useListParams';
import { useOptions } from '@/hooks/useOptions';
import { apiList, parseApiError } from '@/lib/api';
import { normalizeEligibleOrder, type LegacyEligibleOrder } from '@/lib/legacyContract';
import type { EligibleOrder } from '@/types/vehiclePlans';

/**
 * Eligible-order filter + multi-select table — reused by
 * VehiclePlanCreatePage (initial selection) and VehiclePlanDetailPage's
 * add-orders dialog (adding to an existing DRAFT). One GET per filter
 * change, never a per-row call.
 *
 * `selected` lives in the PARENT so it survives this component re-querying
 * on every filter/page change — an order picked under one route filter
 * stays picked after switching to another, exactly the "don't silently
 * discard selection" requirement.
 */

interface EligibleOrdersPickerProps {
  selected: Map<string, EligibleOrder>;
  onChange: (next: Map<string, EligibleOrder>) => void;
  /**
   * Area/Route are lifted to the caller when it needs them beyond
   * filtering — VehiclePlanCreatePage captures whichever one is set as the
   * plan's primaryAreaId/primaryRouteId, matching "Default planning
   * dimension should emphasize Area → Route/Beat." Uninitialised (both
   * undefined) falls back to purely-internal filter state, which is all the
   * add-orders-to-an-existing-draft use on VehiclePlanDetailPage needs.
   */
  areaId?: string;
  onAreaChange?: (areaId: string) => void;
  routeId?: string;
  onRouteChange?: (routeId: string) => void;
}

export function EligibleOrdersPicker({
  selected, onChange, areaId: controlledAreaId, onAreaChange, routeId: controlledRouteId, onRouteChange,
}: EligibleOrdersPickerProps) {
  const [planDate, setPlanDate] = React.useState('');
  const [internalAreaId, setInternalAreaId] = React.useState('');
  const [internalRouteId, setInternalRouteId] = React.useState('');
  const areaId = controlledAreaId ?? internalAreaId;
  const setAreaId = onAreaChange ?? setInternalAreaId;
  const routeId = controlledRouteId ?? internalRouteId;
  const setRouteId = onRouteChange ?? setInternalRouteId;
  const [salesExecutiveId, setSalesExecutiveId] = React.useState('');
  const [retailerId, setRetailerId] = React.useState('');
  const [status, setStatus] = React.useState('');
  const [searchInput, setSearchInput] = React.useState('');
  const [page, setPage] = React.useState(1);

  const debouncedSearch = useDebounced(searchInput);

  React.useEffect(() => {
    setPage(1);
    // Reacting to filter changes only, not `page` itself.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [planDate, areaId, routeId, salesExecutiveId, retailerId, status, debouncedSearch]);

  const areas = useOptions('/masters/areas');
  const routes = useOptions('/masters/routes');
  const executives = useOptions('/sales-executives');
  const retailers = useOptions('/retailers');

  const queryFilters: Record<string, string> = { page: String(page), perPage: '25' };
  if (planDate) queryFilters.planDate = planDate;
  if (areaId) queryFilters.areaId = areaId;
  if (routeId) queryFilters.routeId = routeId;
  if (salesExecutiveId) queryFilters.salesExecutiveId = salesExecutiveId;
  if (retailerId) queryFilters.retailerId = retailerId;
  if (status) queryFilters.status = status;
  if (debouncedSearch) queryFilters.search = debouncedSearch;

  const eligible = useQuery({
    queryKey: ['vehicle-plans', 'eligible-orders', queryFilters],
    queryFn: () => apiList<LegacyEligibleOrder>('/vehicle-plans/eligible-orders', queryFilters),
    // Vehicle Planning Phase 7G4 — an older backend omits the 7E3D/7E3G
    // planning*/remaining*/previousPlanNumber fields; normalize here.
    select: (result) => ({ ...result, data: result.data.map(normalizeEligibleOrder) }),
    placeholderData: (previous) => previous,
  });

  function toggle(row: EligibleOrder) {
    const next = new Map(selected);
    if (next.has(row.orderId)) {
      next.delete(row.orderId);
    } else {
      next.set(row.orderId, row);
    }
    onChange(next);
  }

  const columns: Column<EligibleOrder>[] = [
    {
      key: 'select',
      header: '',
      render: (row) => (
        <input
          type="checkbox"
          className="size-4 accent-primary"
          checked={selected.has(row.orderId)}
          onChange={() => toggle(row)}
          aria-label={`Select ${row.orderNumber}`}
        />
      ),
    },
    { key: 'orderNo', header: 'Order No', render: (row) => <span className="font-mono text-xs">{row.orderNumber}</span> },
    { key: 'retailer', header: 'Retailer', render: (row) => row.retailerName },
    { key: 'route', header: 'Route / Beat', render: (row) => row.routeName ?? <span className="text-muted-foreground">—</span> },
    { key: 'area', header: 'Area', render: (row) => row.areaName ?? <span className="text-muted-foreground">—</span> },
    { key: 'salesperson', header: 'Salesperson', render: (row) => row.salespersonName ?? <span className="text-muted-foreground">—</span> },
    { key: 'status', header: 'Status', render: (row) => <Badge tone="outline">{row.status}</Badge> },
    /**
     * Vehicle Planning Phase 7E3D — Qty/Weight/Volume render
     * planningQuantity/planningWeightKg/planningVolumeLtr, never
     * totalQuantity/totalWeightKg/totalVolumeLtr directly: for a
     * FIRST_TIME row these are numerically identical (no visible change),
     * but for a REPLAN row (a released, OUT_FOR_DELIVERY order) the
     * planning* fields correctly show only the current remaining amount —
     * rendering the original total* here would make an Admin think the
     * full original order is being re-planned when only a partial
     * remainder actually will be.
     */
    { key: 'qty', header: 'Qty', align: 'right', render: (row) => formatNumber(row.planningQuantity) },
    { key: 'weight', header: 'Weight', align: 'right', render: (row) => `${formatNumber(row.planningWeightKg, 3)} KG` },
    { key: 'volume', header: 'Volume', align: 'right', render: (row) => `${formatNumber(row.planningVolumeLtr, 3)} L` },
    { key: 'value', header: 'Value', align: 'right', render: (row) => formatCurrency(row.totalAmount) },
    {
      key: 'previousPlan',
      header: 'Previous Plan',
      render: (row) =>
        row.previousPlanNumber ? (
          <Badge tone="warning">{row.previousPlanNumber}</Badge>
        ) : (
          <span className="text-muted-foreground">—</span>
        ),
    },
  ];

  return (
    <Card>
      <CardContent className="flex flex-wrap items-end gap-3 border-b border-border">
        <Field label="Plan date" htmlFor="ep-plan-date" className="w-auto">
          <Input id="ep-plan-date" type="date" value={planDate} onChange={(e) => setPlanDate(e.target.value)} />
        </Field>
        <Field label="Area" htmlFor="ep-area" className="min-w-[150px]">
          <Select id="ep-area" value={areaId} onChange={(e) => setAreaId(e.target.value)}>
            <option value="">All areas</option>
            {areas.asSelect().map((o) => <option key={o.value} value={o.value}>{o.label}</option>)}
          </Select>
        </Field>
        <Field label="Route / Beat" htmlFor="ep-route" className="min-w-[150px]">
          <Select id="ep-route" value={routeId} onChange={(e) => setRouteId(e.target.value)}>
            <option value="">All routes</option>
            {routes.asSelect().map((o) => <option key={o.value} value={o.value}>{o.label}</option>)}
          </Select>
        </Field>
        <Field label="Salesperson" htmlFor="ep-se" className="min-w-[150px]">
          <Select id="ep-se" value={salesExecutiveId} onChange={(e) => setSalesExecutiveId(e.target.value)}>
            <option value="">All salespeople</option>
            {executives.asSelect().map((o) => <option key={o.value} value={o.value}>{o.label}</option>)}
          </Select>
        </Field>
        <Field label="Retailer" htmlFor="ep-retailer" className="min-w-[150px]">
          <Select id="ep-retailer" value={retailerId} onChange={(e) => setRetailerId(e.target.value)}>
            <option value="">All retailers</option>
            {retailers.asSelect().map((o) => <option key={o.value} value={o.value}>{o.label}</option>)}
          </Select>
        </Field>
        <Field label="Order status" htmlFor="ep-status" className="min-w-[140px]">
          <Select id="ep-status" value={status} onChange={(e) => setStatus(e.target.value)}>
            <option value="">All eligible</option>
            <option value="APPROVED">Approved</option>
            <option value="PACKED">Packed</option>
            {/* Vehicle Planning Phase 7E3D — a released, unresolved
                OUT_FOR_DELIVERY order is now a genuine eligible category
                (re-plan), not just Approved/Packed first-time orders. */}
            <option value="OUT_FOR_DELIVERY">Out for Delivery (Released)</option>
          </Select>
        </Field>
        <Field label="Search" htmlFor="ep-search" className="min-w-[200px] flex-1">
          <Input
            id="ep-search" value={searchInput} onChange={(e) => setSearchInput(e.target.value)}
            placeholder="Order number, retailer name or code…"
          />
        </Field>
      </CardContent>

      <div className="flex items-center justify-between border-b border-border px-4 py-2 text-sm">
        <span className="font-medium">
          {selected.size} order{selected.size === 1 ? '' : 's'} selected
        </span>
      </div>

      <DataTable
        columns={columns}
        rows={eligible.data?.data ?? []}
        rowKey={(row) => row.orderId}
        loading={eligible.isLoading}
        error={eligible.isError ? parseApiError(eligible.error).message : null}
        empty={
          <EmptyState
            title="No eligible orders found for this route."
            description="Try widening the filters — orders must be Approved, Packed, or a released Out for Delivery order, and not already on another vehicle plan."
          />
        }
      />

      {eligible.data?.meta && (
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
