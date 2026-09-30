import { formatNumber } from '@sfa/shared';
import { useQuery } from '@tanstack/react-query';
import { Pencil, Plus, Search, Trash2, Truck } from 'lucide-react';
import * as React from 'react';
import { ConfirmDialog, ResourceForm, type FormFieldConfig } from '@/components/forms/ResourceForm';
import {
  Badge, Button, Card, Column, DataTable, EmptyState, Input, PageHeader, Pagination, Select,
} from '@/components/ui';
import { useCrud } from '@/hooks/useCrud';
import { useDebounced, useListParams } from '@/hooks/useListParams';
import { apiList, parseApiError } from '@/lib/api';

/**
 * Vehicle Master — Vehicle Planning Phase 1.
 *
 * Same list/form/delete shape as ProductsPage.tsx: a config-driven
 * ResourceForm dialog plus useCrud for the mutations, DataTable for the grid.
 * No FK dropdowns and no per-row extra actions (no stock-adjust equivalent
 * yet), so this is the plain case of that pattern rather than Products'
 * fuller one.
 */

interface VehicleRow {
  id: string;
  code: string;
  registrationNumber: string;
  vehicleType: string | null;
  maxWeightKg: number;
  maxVolumeLtr: number;
  defaultDriverName: string | null;
  defaultDriverPhone: string | null;
  notes: string | null;
  isActive: boolean;
}

export function VehiclesPage() {
  const params = useListParams({ sort: 'code' });

  const [searchInput, setSearchInput] = React.useState(params.search);
  const debouncedSearch = useDebounced(searchInput);

  const [formOpen, setFormOpen] = React.useState(false);
  const [editing, setEditing] = React.useState<VehicleRow | null>(null);
  const [deleting, setDeleting] = React.useState<VehicleRow | null>(null);

  React.useEffect(() => {
    if (debouncedSearch !== params.search) params.setSearch(debouncedSearch);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [debouncedSearch]);

  const vehicles = useQuery({
    queryKey: ['vehicles', params.queryParams],
    queryFn: () => apiList<VehicleRow>('/vehicles', params.queryParams),
    placeholderData: (previous) => previous,
  });

  const crud = useCrud<VehicleRow>({
    endpoint: '/vehicles',
    queryKey: ['vehicles'],
    label: 'Vehicle',
    onSuccess: () => {
      setFormOpen(false);
      setEditing(null);
      setDeleting(null);
    },
  });

  const digitsPhoneError = (value: unknown): string | null =>
    typeof value === 'string' && !/^[0-9]{10}$/.test(value) ? 'Phone number must be exactly 10 digits.' : null;

  const vehicleFields: FormFieldConfig[] = [
    { name: 'code', label: 'Code', required: true, maxLength: 30, uppercase: true, section: 'Identity' },
    { name: 'registrationNumber', label: 'Registration number', required: true, maxLength: 20, uppercase: true,
      section: 'Identity' },
    { name: 'vehicleType', label: 'Vehicle type', maxLength: 40, section: 'Identity',
      placeholder: 'e.g. Truck, Tempo, Van' },
    { name: 'isActive', label: 'Active', type: 'checkbox', section: 'Identity' },

    { name: 'maxWeightKg', label: 'Max weight (KG)', type: 'number', min: 0, step: '0.001', section: 'Capacity',
      hint: '0 means capacity is not yet configured — not that the vehicle can carry nothing.' },
    { name: 'maxVolumeLtr', label: 'Max volume (LTR)', type: 'number', min: 0, step: '0.001', section: 'Capacity' },

    { name: 'defaultDriverName', label: 'Default driver name', maxLength: 160, section: 'Default driver',
      hint: 'Prefills a Vehicle Plan’s trip driver — editable per trip.' },
    { name: 'defaultDriverPhone', label: 'Default driver phone', type: 'tel', inputMode: 'numeric', maxLength: 10,
      section: 'Default driver', validate: digitsPhoneError },

    { name: 'notes', label: 'Notes', type: 'textarea', maxLength: 1000, rows: 2, span: 'full' },
  ];

  const columns: Column<VehicleRow>[] = [
    {
      key: 'code',
      header: 'Code',
      sortKey: 'code',
      render: (row) => <span className="code text-xs font-medium">{row.code}</span>,
    },
    {
      key: 'registration',
      header: 'Registration No.',
      sortKey: 'registration_number',
      render: (row) => <span className="font-mono text-xs">{row.registrationNumber}</span>,
    },
    {
      key: 'vehicleType',
      header: 'Vehicle Type',
      sortKey: 'vehicle_type',
      render: (row) => row.vehicleType ?? <span className="text-muted-foreground">—</span>,
    },
    {
      key: 'maxWeight',
      header: 'Max Weight',
      align: 'right',
      render: (row) => <span className="text-sm">{formatNumber(row.maxWeightKg, 3)} KG</span>,
    },
    {
      key: 'maxVolume',
      header: 'Max Volume',
      align: 'right',
      render: (row) => <span className="text-sm">{formatNumber(row.maxVolumeLtr, 3)} L</span>,
    },
    {
      key: 'driver',
      header: 'Default Driver',
      render: (row) => row.defaultDriverName ?? <span className="text-muted-foreground">—</span>,
    },
    {
      key: 'driverPhone',
      header: 'Driver Phone',
      render: (row) => (
        row.defaultDriverPhone
          ? <span className="font-mono text-xs">{row.defaultDriverPhone}</span>
          : <span className="text-muted-foreground">—</span>
      ),
    },
    {
      key: 'status',
      header: 'Status',
      render: (row) => (
        <Badge tone={row.isActive ? 'success' : 'neutral'}>{row.isActive ? 'Active' : 'Inactive'}</Badge>
      ),
    },
    {
      key: 'actions',
      header: '',
      align: 'right',
      render: (row) => (
        <div className="flex justify-end gap-1">
          <Button
            variant="ghost"
            size="icon"
            aria-label={`Edit ${row.code}`}
            onClick={() => {
              crud.clearFieldErrors();
              setEditing(row);
              setFormOpen(true);
            }}
          >
            <Pencil className="size-4" />
          </Button>
          <Button
            variant="ghost"
            size="icon"
            aria-label={`Delete ${row.code}`}
            className="text-destructive hover:bg-destructive/10"
            onClick={() => setDeleting(row)}
          >
            <Trash2 className="size-4" />
          </Button>
        </div>
      ),
    },
  ];

  return (
    <>
      <PageHeader
        title="Vehicle master"
        description={`${formatNumber(vehicles.data?.meta.total ?? 0)} vehicles registered for delivery planning`}
        actions={
          <Button
            onClick={() => {
              crud.clearFieldErrors();
              setEditing(null);
              setFormOpen(true);
            }}
          >
            <Plus /> New vehicle
          </Button>
        }
      />

      <Card>
        <div className="flex flex-wrap items-end gap-2.5 border-b border-border p-4">
          <div className="relative min-w-[220px] flex-1">
            <Search className="pointer-events-none absolute left-2.5 top-2.5 size-4 text-muted-foreground" />
            <Input
              className="pl-8"
              placeholder="Search code, registration or driver…"
              value={searchInput}
              onChange={(event) => setSearchInput(event.target.value)}
              aria-label="Search vehicles"
            />
          </div>

          <Select
            className="w-auto min-w-[130px]"
            value={params.filters.isActive ?? ''}
            onChange={(event) => params.update({ isActive: event.target.value })}
            aria-label="Filter by status"
          >
            <option value="">Any status</option>
            <option value="true">Active</option>
            <option value="false">Inactive</option>
          </Select>
        </div>

        <DataTable
          columns={columns}
          rows={vehicles.data?.data ?? []}
          rowKey={(row) => row.id}
          loading={vehicles.isLoading}
          error={vehicles.isError ? parseApiError(vehicles.error).message : null}
          sort={params.sort}
          order={params.order}
          onSort={params.setSort}
          empty={
            <EmptyState
              icon={<Truck className="size-8" />}
              title="No vehicles found"
              description="Try clearing your filters, or add the first vehicle for delivery planning."
            />
          }
        />

        {vehicles.data && (
          <div className="border-t border-border">
            <Pagination
              page={vehicles.data.meta.page}
              perPage={vehicles.data.meta.perPage}
              total={vehicles.data.meta.total}
              totalPages={vehicles.data.meta.totalPages}
              onPageChange={params.setPage}
            />
          </div>
        )}
      </Card>

      <ResourceForm
        open={formOpen}
        onOpenChange={(open) => {
          setFormOpen(open);
          if (!open) setEditing(null);
        }}
        recordKey={editing?.id ?? null}
        title={editing ? `Edit ${editing.code}` : 'New vehicle'}
        size="lg"
        fields={vehicleFields}
        initialValues={
          editing
            ? {
                code: editing.code,
                registrationNumber: editing.registrationNumber,
                vehicleType: editing.vehicleType ?? '',
                maxWeightKg: editing.maxWeightKg,
                maxVolumeLtr: editing.maxVolumeLtr,
                defaultDriverName: editing.defaultDriverName ?? '',
                defaultDriverPhone: editing.defaultDriverPhone ?? '',
                notes: editing.notes ?? '',
                isActive: editing.isActive,
              }
            : { isActive: true, maxWeightKg: 0, maxVolumeLtr: 0 }
        }
        fieldErrors={crud.fieldErrors}
        isSaving={crud.isSaving}
        submitLabel={editing ? 'Save changes' : 'Create vehicle'}
        onSubmit={(values) =>
          editing ? crud.update.mutate({ id: editing.id, data: values }) : crud.create.mutate(values)
        }
      />

      <ConfirmDialog
        open={deleting !== null}
        onOpenChange={(open) => !open && setDeleting(null)}
        title="Delete vehicle?"
        description={`"${deleting?.code}" will be removed from the vehicle master. Historical vehicle plans keep their own snapshot of this vehicle's details, and the code/registration number become free to reuse.`}
        isPending={crud.remove.isPending}
        onConfirm={() => deleting && crud.remove.mutate({ id: deleting.id })}
      />
    </>
  );
}
