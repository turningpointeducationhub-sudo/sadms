import { formatNumber } from '@sfa/shared';
import { useMutation, useQuery } from '@tanstack/react-query';
import { KeyRound, Pencil, Plus, Search, Trash2, User } from 'lucide-react';
import * as React from 'react';
import { toast } from 'sonner';
import { ConfirmDialog, ResourceForm, type FormFieldConfig } from '@/components/forms/ResourceForm';
import {
  Badge, Button, Card, Column, DataTable, EmptyState, Field, Input, PageHeader, Pagination, Select,
} from '@/components/ui';
import {
  Dialog, DialogBody, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle,
} from '@/components/ui/dialog';
import { useCrud } from '@/hooks/useCrud';
import { useDebounced, useListParams } from '@/hooks/useListParams';
import { apiList, apiPost, parseApiError } from '@/lib/api';
import type { DriverRow } from '@/types/drivers';

/**
 * Driver Master — Vehicle Planning Phase 5A.
 *
 * Same list/form/delete shape as VehiclesPage.tsx: config-driven ResourceForm
 * + useCrud + DataTable. The one difference is the optional login section —
 * email/password only appear when CREATING a driver (visible predicate keyed
 * off `editing === null`), since DriverController never accepts a password
 * through update() (a password can only be set at creation; changing one
 * later is a deliberately separate, not-yet-built action, matching
 * SalesExecutiveController's own resetPassword() being distinct from its
 * update()). A driver created with neither email nor password stays a
 * profile-only record — perfectly valid, assignable to Vehicle Plans, with
 * no login of its own.
 */

export function DriversPage() {
  const params = useListParams({ sort: 'code' });

  const [searchInput, setSearchInput] = React.useState(params.search);
  const debouncedSearch = useDebounced(searchInput);

  const [formOpen, setFormOpen] = React.useState(false);
  const [editing, setEditing] = React.useState<DriverRow | null>(null);
  const [deleting, setDeleting] = React.useState<DriverRow | null>(null);
  const [resetting, setResetting] = React.useState<DriverRow | null>(null);
  const [newPassword, setNewPassword] = React.useState('');

  React.useEffect(() => {
    if (debouncedSearch !== params.search) params.setSearch(debouncedSearch);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [debouncedSearch]);

  const drivers = useQuery({
    queryKey: ['drivers', params.queryParams],
    queryFn: () => apiList<DriverRow>('/drivers', params.queryParams),
    placeholderData: (previous) => previous,
  });

  const crud = useCrud<DriverRow>({
    endpoint: '/drivers',
    queryKey: ['drivers'],
    label: 'Driver',
    onSuccess: () => {
      setFormOpen(false);
      setEditing(null);
      setDeleting(null);
    },
  });

  const resetPassword = useMutation({
    mutationFn: ({ id, password }: { id: string; password: string }) =>
      apiPost(`/drivers/${id}/reset-password`, { password }),
    onSuccess: () => {
      toast.success('Password reset. Ask them to change it after signing in.');
      setResetting(null);
      setNewPassword('');
    },
    onError: (error) => toast.error(parseApiError(error).message),
  });

  const digitsPhoneError = (value: unknown): string | null =>
    typeof value === 'string' && !/^[0-9]{10}$/.test(value) ? 'Phone number must be exactly 10 digits.' : null;

  const driverFields: FormFieldConfig[] = [
    { name: 'code', label: 'Code', required: true, maxLength: 30, uppercase: true, section: 'Identity' },
    { name: 'name', label: 'Name', required: true, maxLength: 160, section: 'Identity' },
    { name: 'phone', label: 'Phone', required: true, type: 'tel', inputMode: 'numeric', maxLength: 10,
      section: 'Identity', validate: digitsPhoneError },
    { name: 'licenseNumber', label: 'License number', maxLength: 40, section: 'Identity' },
    { name: 'isActive', label: 'Active', type: 'checkbox', section: 'Identity' },

    { name: 'email', label: 'Login email (optional)', type: 'email', maxLength: 191, section: 'Login access',
      visible: () => editing === null,
      hint: 'Leave both fields blank to create a profile-only driver with no login of their own.' },
    { name: 'password', label: 'Initial password (optional)', type: 'password', maxLength: 200,
      section: 'Login access', visible: () => editing === null,
      hint: 'The driver must change this at first sign-in, same as any other staff account.' },

    { name: 'notes', label: 'Notes', type: 'textarea', maxLength: 1000, rows: 2, span: 'full' },
  ];

  const columns: Column<DriverRow>[] = [
    {
      key: 'code',
      header: 'Driver Code',
      sortKey: 'code',
      render: (row) => <span className="code text-xs font-medium">{row.code}</span>,
    },
    {
      key: 'name',
      header: 'Driver Name',
      sortKey: 'name',
      render: (row) => row.name,
    },
    {
      key: 'phone',
      header: 'Phone',
      render: (row) => <span className="font-mono text-xs">{row.phone}</span>,
    },
    {
      key: 'licenseNumber',
      header: 'License Number',
      render: (row) => row.licenseNumber ?? <span className="text-muted-foreground">—</span>,
    },
    {
      key: 'login',
      header: 'Login',
      render: (row) => (
        row.user
          ? <Badge tone={row.user.status === 'ACTIVE' ? 'success' : 'neutral'}>{row.user.status ?? 'ACTIVE'}</Badge>
          : <span className="text-xs text-muted-foreground">No login</span>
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
          {row.user && (
            <Button
              variant="ghost"
              size="icon"
              aria-label={`Reset password for ${row.name}`}
              onClick={() => {
                setNewPassword('');
                setResetting(row);
              }}
            >
              <KeyRound className="size-4" />
            </Button>
          )}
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
        title="Driver master"
        description={`${formatNumber(drivers.data?.meta.total ?? 0)} drivers registered for delivery planning`}
        actions={
          <Button
            onClick={() => {
              crud.clearFieldErrors();
              setEditing(null);
              setFormOpen(true);
            }}
          >
            <Plus /> New driver
          </Button>
        }
      />

      <Card>
        <div className="flex flex-wrap items-end gap-2.5 border-b border-border p-4">
          <div className="relative min-w-[220px] flex-1">
            <Search className="pointer-events-none absolute left-2.5 top-2.5 size-4 text-muted-foreground" />
            <Input
              className="pl-8"
              placeholder="Search code, name or phone…"
              value={searchInput}
              onChange={(event) => setSearchInput(event.target.value)}
              aria-label="Search drivers"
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
          rows={drivers.data?.data ?? []}
          rowKey={(row) => row.id}
          loading={drivers.isLoading}
          error={drivers.isError ? parseApiError(drivers.error).message : null}
          sort={params.sort}
          order={params.order}
          onSort={params.setSort}
          empty={
            <EmptyState
              icon={<User className="size-8" />}
              title="No drivers found"
              description="Try clearing your filters, or add the first driver for delivery planning."
            />
          }
        />

        {drivers.data && (
          <div className="border-t border-border">
            <Pagination
              page={drivers.data.meta.page}
              perPage={drivers.data.meta.perPage}
              total={drivers.data.meta.total}
              totalPages={drivers.data.meta.totalPages}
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
        title={editing ? `Edit ${editing.code}` : 'New driver'}
        size="lg"
        fields={driverFields}
        initialValues={
          editing
            ? {
                code: editing.code,
                name: editing.name,
                phone: editing.phone,
                licenseNumber: editing.licenseNumber ?? '',
                notes: editing.notes ?? '',
                isActive: editing.isActive,
              }
            : { isActive: true }
        }
        fieldErrors={crud.fieldErrors}
        isSaving={crud.isSaving}
        submitLabel={editing ? 'Save changes' : 'Create driver'}
        onSubmit={(values) =>
          editing ? crud.update.mutate({ id: editing.id, data: values }) : crud.create.mutate(values)
        }
      />

      <ConfirmDialog
        open={deleting !== null}
        onOpenChange={(open) => !open && setDeleting(null)}
        title="Delete driver?"
        description={`"${deleting?.code}" will be removed from the driver master. Historical vehicle plans keep their own snapshot of this driver's name and phone, and the code becomes free to reuse.`}
        isPending={crud.remove.isPending}
        onConfirm={() => deleting && crud.remove.mutate({ id: deleting.id })}
      />

      {/* Password reset — a dedicated dialog rather than a field on the edit
          form, because it revokes every session and is not something to do by
          accident while renaming someone. Only reachable for a driver that
          already has login access (row.user !== null) — a profile-only driver
          has nothing here to reset. */}
      <Dialog open={resetting !== null} onOpenChange={(open) => !open && setResetting(null)}>
        <DialogContent size="sm">
          <DialogHeader>
            <DialogTitle>Reset password</DialogTitle>
            <DialogDescription>
              {resetting?.name} ({resetting?.code}) will be signed out of every device and must
              change this password on their next sign-in.
            </DialogDescription>
          </DialogHeader>
          <DialogBody>
            <Field label="New password" htmlFor="driver-reset-password" required hint="At least 10 characters, with a letter and a number.">
              <Input
                id="driver-reset-password"
                type="password"
                autoComplete="new-password"
                value={newPassword}
                onChange={(event) => setNewPassword(event.target.value)}
              />
            </Field>
          </DialogBody>
          <DialogFooter>
            <Button variant="outline" onClick={() => setResetting(null)}>Cancel</Button>
            <Button
              loading={resetPassword.isPending}
              disabled={newPassword.length < 10}
              onClick={() => resetting && resetPassword.mutate({ id: resetting.id, password: newPassword })}
            >
              Reset password
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </>
  );
}
