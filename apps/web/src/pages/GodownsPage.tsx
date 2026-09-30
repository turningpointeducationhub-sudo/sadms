import { formatNumber } from '@sfa/shared';
import { Pencil, Plus, Search, Trash2, Warehouse } from 'lucide-react';
import * as React from 'react';
import { useQuery } from '@tanstack/react-query';
import { ConfirmDialog, ResourceForm, type FormFieldConfig } from '@/components/forms/ResourceForm';
import {
  Badge, Button, Card, Column, DataTable, EmptyState, Input, PageHeader, Pagination, Select,
} from '@/components/ui';
import { useCrud } from '@/hooks/useCrud';
import { useDebounced, useListParams } from '@/hooks/useListParams';
import { apiList, parseApiError } from '@/lib/api';
import type { GodownRow } from '@/types/godowns';

/**
 * Godown / Dispatch Location Master — Vehicle Planning Phase 5E.
 *
 * Same list/form/delete shape as DriversPage.tsx: config-driven ResourceForm
 * + useCrud + DataTable, SUPER_ADMIN only. GPS is manual-entry (latitude/
 * longitude number fields, both optional) rather than a device-capture
 * control — this is direct master-data entry for a fixed logistics point,
 * not a "stand here now" reading, so a typed-in coordinate pair is the
 * primary and only path; the backend enforces both-or-neither and rejects
 * (0, 0) as "unavailable" (GodownController::assertValidCoordinatePair()).
 */

export function GodownsPage() {
  const params = useListParams({ sort: 'code' });

  const [searchInput, setSearchInput] = React.useState(params.search);
  const debouncedSearch = useDebounced(searchInput);

  const [formOpen, setFormOpen] = React.useState(false);
  const [editing, setEditing] = React.useState<GodownRow | null>(null);
  const [deleting, setDeleting] = React.useState<GodownRow | null>(null);

  React.useEffect(() => {
    if (debouncedSearch !== params.search) params.setSearch(debouncedSearch);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [debouncedSearch]);

  const godowns = useQuery({
    queryKey: ['godowns', params.queryParams],
    queryFn: () => apiList<GodownRow>('/godowns', params.queryParams),
    placeholderData: (previous) => previous,
  });

  const crud = useCrud<GodownRow>({
    endpoint: '/godowns',
    queryKey: ['godowns'],
    label: 'Godown',
    onSuccess: () => {
      setFormOpen(false);
      setEditing(null);
      setDeleting(null);
    },
  });

  const godownFields: FormFieldConfig[] = [
    { name: 'code', label: 'Code', required: true, maxLength: 50, uppercase: true, section: 'Identity' },
    { name: 'name', label: 'Name', required: true, maxLength: 160, section: 'Identity' },
    { name: 'address', label: 'Address', type: 'textarea', maxLength: 400, rows: 2, span: 'full', section: 'Identity' },
    { name: 'isDefault', label: 'Default godown', type: 'checkbox', section: 'Identity',
      hint: 'Pre-selected on a new Vehicle Plan. Setting this clears the default flag off any other godown.' },
    { name: 'isActive', label: 'Active', type: 'checkbox', section: 'Identity' },

    { name: 'latitude', label: 'Latitude', type: 'number', step: 'any', min: -90, max: 90, section: 'GPS (optional)',
      hint: 'Leave both latitude and longitude blank if GPS is not available yet.' },
    { name: 'longitude', label: 'Longitude', type: 'number', step: 'any', min: -180, max: 180, section: 'GPS (optional)' },

    { name: 'notes', label: 'Notes', type: 'textarea', maxLength: 1000, rows: 2, span: 'full' },
  ];

  const columns: Column<GodownRow>[] = [
    {
      key: 'code',
      header: 'Code',
      sortKey: 'code',
      render: (row) => <span className="code text-xs font-medium">{row.code}</span>,
    },
    {
      key: 'name',
      header: 'Name',
      sortKey: 'name',
      render: (row) => (
        <div className="flex items-center gap-1.5">
          {row.name}
          {row.isDefault && <Badge tone="outline">Default</Badge>}
        </div>
      ),
    },
    {
      key: 'address',
      header: 'Address',
      render: (row) => row.address ?? <span className="text-muted-foreground">—</span>,
    },
    {
      key: 'gps',
      header: 'GPS',
      render: (row) =>
        row.latitude !== null && row.longitude !== null
          ? <Badge tone="success">Located</Badge>
          : <span className="text-xs text-muted-foreground">Not captured</span>,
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
        title="Godown master"
        description={`${formatNumber(godowns.data?.meta.total ?? 0)} dispatch locations for delivery planning`}
        actions={
          <Button
            onClick={() => {
              crud.clearFieldErrors();
              setEditing(null);
              setFormOpen(true);
            }}
          >
            <Plus /> New godown
          </Button>
        }
      />

      <Card>
        <div className="flex flex-wrap items-end gap-2.5 border-b border-border p-4">
          <div className="relative min-w-[220px] flex-1">
            <Search className="pointer-events-none absolute left-2.5 top-2.5 size-4 text-muted-foreground" />
            <Input
              className="pl-8"
              placeholder="Search code, name or address…"
              value={searchInput}
              onChange={(event) => setSearchInput(event.target.value)}
              aria-label="Search godowns"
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
          rows={godowns.data?.data ?? []}
          rowKey={(row) => row.id}
          loading={godowns.isLoading}
          error={godowns.isError ? parseApiError(godowns.error).message : null}
          sort={params.sort}
          order={params.order}
          onSort={params.setSort}
          empty={
            <EmptyState
              icon={<Warehouse className="size-8" />}
              title="No godowns found"
              description="Try clearing your filters, or add the first dispatch location for delivery planning."
            />
          }
        />

        {godowns.data && (
          <div className="border-t border-border">
            <Pagination
              page={godowns.data.meta.page}
              perPage={godowns.data.meta.perPage}
              total={godowns.data.meta.total}
              totalPages={godowns.data.meta.totalPages}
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
        title={editing ? `Edit ${editing.code}` : 'New godown'}
        size="lg"
        fields={godownFields}
        initialValues={
          editing
            ? {
                code: editing.code,
                name: editing.name,
                address: editing.address ?? '',
                latitude: editing.latitude ?? '',
                longitude: editing.longitude ?? '',
                notes: editing.notes ?? '',
                isDefault: editing.isDefault,
                isActive: editing.isActive,
              }
            : { isActive: true, isDefault: false }
        }
        fieldErrors={crud.fieldErrors}
        isSaving={crud.isSaving}
        submitLabel={editing ? 'Save changes' : 'Create godown'}
        onSubmit={(values) =>
          editing ? crud.update.mutate({ id: editing.id, data: values }) : crud.create.mutate(values)
        }
      />

      <ConfirmDialog
        open={deleting !== null}
        onOpenChange={(open) => !open && setDeleting(null)}
        title="Delete godown?"
        description={`"${deleting?.code}" will be removed from the godown master. Historical vehicle plans keep their own snapshot of this location's name, address and GPS, and the code becomes free to reuse.`}
        isPending={crud.remove.isPending}
        onConfirm={() => deleting && crud.remove.mutate({ id: deleting.id })}
      />
    </>
  );
}
