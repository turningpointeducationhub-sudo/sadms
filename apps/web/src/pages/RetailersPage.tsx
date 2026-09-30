import { formatCurrency, formatNumber, GST_STATE_CODES } from '@sfa/shared';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { ImageOff, Pencil, Plus, Search, Store, Trash2 } from 'lucide-react';
import * as React from 'react';
import { toast } from 'sonner';
import { AttendanceLocationLink } from '@/components/attendance/AttendanceLocationLink';
import { ConfirmDialog, ResourceForm } from '@/components/forms/ResourceForm';
import { ImageUpload } from '@/components/forms/ImageUpload';
import { LocationCapture, type CapturedLocation } from '@/components/forms/LocationCapture';
import { buildRetailerFields } from '@/components/retailers/retailerFields';
import {
  Badge, Button, Card, Column, DataTable, EmptyState, Input, PageHeader, Pagination, Select,
} from '@/components/ui';
import { useCrud } from '@/hooks/useCrud';
import { useDebounced, useListParams } from '@/hooks/useListParams';
import { useMyBeatToday } from '@/hooks/useMyBeatToday';
import { useOptions } from '@/hooks/useOptions';
import { apiList, apiPost, parseApiError, resolveImageUrl } from '@/lib/api';
import { useAuth } from '@/store/auth';

interface RetailerAddress {
  id: string;
  addressLine1: string;
  addressLine2?: string | null;
  city: string;
  stateCode: string;
  pincode: string;
  latitude: number | string | null;
  longitude: number | string | null;
  accuracy?: number | string | null;
  isDefault: boolean;
}

interface RetailerRow {
  id: string;
  code: string;
  shopName: string;
  ownerName: string | null;
  phone: string;
  gstin: string | null;
  imageUrl: string | null;
  creditLimit: number;
  creditDays: number;
  outstandingAmount: number;
  allowDirectOrdering: boolean;
  isActive: boolean;
  salesExecutive: { id: string; employeeCode: string; user: { name: string } } | null;
  route: { id: string; name: string; area: { name: string } | null } | null;
  addresses: RetailerAddress[];
}

export function RetailersPage() {
  // Newest-created retailer first by default — same convention OrdersPage
  // uses (`sort: 'orderDate', order: 'desc'`). The `sort` value itself never
  // reaches the backend's allow-list (RetailerController::SORTABLE is
  // snake_case; this is camelCase, exactly like Orders' 'orderDate'), so it
  // is documentation of intent, not a value the API acts on — the backend's
  // own default (created_at desc) is what actually applies. `order` is NOT
  // similarly ignored: 'asc'/'desc' are valid regardless of column, so
  // omitting it here previously left the hook's own hardcoded 'asc' fallback
  // in place and silently reversed the list to oldest-first.
  const params = useListParams({ sort: 'createdAt', order: 'desc' });
  const isExecutive = useAuth((state) => state.user?.role === 'SALES_EXECUTIVE');

  const [searchInput, setSearchInput] = React.useState(params.search);
  const debouncedSearch = useDebounced(searchInput);

  const [formOpen, setFormOpen] = React.useState(false);
  const [editing, setEditing] = React.useState<RetailerRow | null>(null);
  const [deleting, setDeleting] = React.useState<RetailerRow | null>(null);
  /** Held only for the lifetime of the create dialog, merged into the address
      object at submit time — location is optional and never blocks saving. */
  const [locationDraft, setLocationDraft] = React.useState<CapturedLocation | null>(null);
  /**
   * Shop image, held outside the field grid for the same reason Location is:
   * it needs to render AFTER renderExtra's Location block (client requirement
   * — Photo must be the very last control, Location immediately before it),
   * and ResourceForm always renders its named `fields` grid before
   * `renderExtra`, with no way to interleave the two. Merged into the submit
   * payload manually, same pattern as `locationDraft`.
   */
  const [imageUrlDraft, setImageUrlDraft] = React.useState('');

  const queryClient = useQueryClient();

  React.useEffect(() => {
    if (debouncedSearch !== params.search) params.setSearch(debouncedSearch);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [debouncedSearch]);

  const retailers = useQuery({
    queryKey: ['retailers', params.queryParams],
    queryFn: () => apiList<RetailerRow>('/retailers', params.queryParams),
    placeholderData: (previous) => previous,
  });

  // Executives cannot list staff, so the request is skipped for them rather
  // than firing a 403 on every page load.
  const executives = useOptions('/sales-executives', { enabled: !isExecutive });

  const beats = useOptions('/masters/routes', { enabled: formOpen && !isExecutive });

  // Same shared My Beat Today state AppShell's top bar already fetches for
  // every Sales Executive page — reused here for its allowedBeatPool, never
  // a second "which beats are mine" source. Unconditional (not gated on
  // formOpen) so it has already resolved from AppShell's own fetch by the
  // time the create dialog opens, not racing it.
  const myBeat = useMyBeatToday(isExecutive);
  const allowedBeatOptions = (myBeat.data?.allowedBeatPool ?? []).map((beat) => ({
    value: beat.id,
    label: beat.areaName ? `${beat.name} (${beat.areaName})` : beat.name,
  }));

  const crud = useCrud<RetailerRow>({
    endpoint: '/retailers',
    queryKey: ['retailers'],
    label: 'Retailer',
    onSuccess: () => {
      setFormOpen(false);
      setEditing(null);
      setDeleting(null);
    },
  });

  const isCreating = editing === null;

  /**
   * The default address, when one already exists — the only case in which
   * capturing a location during edit can safely UPDATE that address instead
   * of risking a duplicate. addAddress() distinguishes update-vs-insert
   * purely by whether an `id` is present and belongs to this retailer, and
   * its address fields are required, so every one of them has to be resent
   * unchanged alongside the new coordinates.
   */
  const editingDefaultAddress = editing?.addresses.find((address) => address.isDefault)
    ?? editing?.addresses[0]
    ?? null;

  const updateLocation = useMutation({
    mutationFn: (location: CapturedLocation) => {
      const address = editingDefaultAddress!;

      return apiPost(`/retailers/${editing!.id}/addresses`, {
        id: address.id,
        addressLine1: address.addressLine1,
        addressLine2: address.addressLine2 ?? undefined,
        city: address.city,
        stateCode: address.stateCode,
        pincode: address.pincode,
        isDefault: true,
        ...location,
      });
    },
    onSuccess: async () => {
      toast.success('Location updated.');
      await queryClient.invalidateQueries({ queryKey: ['retailers'] });
    },
    onError: (error) => toast.error(parseApiError(error).message),
  });

  const retailerFields = buildRetailerFields({
    isExecutive,
    isCreating,
    executiveOptions: executives.asSelect(true),
    beatOptions: beats.asSelect(true),
    allowedBeatOptions,
  });

  const columns: Column<RetailerRow>[] = [
    {
      key: 'shop',
      header: 'Shop',
      sortKey: 'shopName',
      render: (row) => (
        <div className="flex min-w-0 items-center gap-2.5">
          <span className="grid size-9 shrink-0 place-items-center overflow-hidden rounded-md border border-border bg-muted/40">
            {row.imageUrl ? (
              <>
                <img
                  src={resolveImageUrl(row.imageUrl)}
                  alt=""
                  loading="lazy"
                  decoding="async"
                  width={36}
                  height={36}
                  className="size-full object-contain"
                  onError={(event) => {
                    const target = event.currentTarget as HTMLImageElement;
                    target.style.display = 'none';
                    target.nextElementSibling?.classList.remove('hidden');
                  }}
                />
                <ImageOff className="hidden size-4 text-muted-foreground/40" aria-hidden />
              </>
            ) : (
              <ImageOff className="size-4 text-muted-foreground/40" aria-hidden />
            )}
          </span>
          <div className="min-w-0">
            <p className="truncate font-medium">{row.shopName}</p>
            <p className="truncate text-xs text-muted-foreground">{row.ownerName ?? '—'}</p>
          </div>
        </div>
      ),
    },
    {
      key: 'code',
      header: 'Code',
      sortKey: 'code',
      render: (row) => <span className="font-mono text-xs">{row.code}</span>,
    },
    {
      key: 'phone',
      header: 'Contact',
      render: (row) => <span className="font-mono text-xs">{row.phone}</span>,
    },
    {
      key: 'gstin',
      header: 'GSTIN',
      render: (row) =>
        row.gstin ? (
          <span className="font-mono text-xs">{row.gstin}</span>
        ) : (
          <Badge tone="warning">Unregistered</Badge>
        ),
    },
    {
      key: 'location',
      header: 'Location',
      render: (row) => {
        const address = row.addresses.find((a) => a.isDefault) ?? row.addresses[0];

        return address ? (
          <div className="min-w-0">
            <p className="truncate text-sm">{address.city}</p>
            <p className="truncate text-xs text-muted-foreground">
              {GST_STATE_CODES[address.stateCode] ?? address.stateCode}
            </p>
            {address.latitude != null && address.longitude != null && (
              <AttendanceLocationLink
                latitude={address.latitude}
                longitude={address.longitude}
                accuracy={address.accuracy}
              />
            )}
          </div>
        ) : (
          <span className="text-muted-foreground">—</span>
        );
      },
    },
    {
      key: 'executive',
      header: 'Salesperson',
      render: (row) =>
        row.salesExecutive ? (
          <div className="min-w-0">
            <p className="truncate text-sm">{row.salesExecutive.user.name}</p>
            <p className="truncate text-xs text-muted-foreground">{row.salesExecutive.employeeCode}</p>
          </div>
        ) : (
          <Badge tone="danger">Unassigned</Badge>
        ),
    },
    {
      key: 'beat',
      header: 'Beat',
      render: (row) => <span className="text-sm">{row.route?.name ?? '—'}</span>,
    },
    {
      key: 'credit',
      header: 'Credit limit',
      sortKey: 'creditLimit',
      align: 'right',
      render: (row) => (
        <div>
          <p className="text-sm">{formatCurrency(row.creditLimit)}</p>
          <p className="text-xs text-muted-foreground">{row.creditDays}d terms</p>
        </div>
      ),
    },
    {
      key: 'portal',
      header: 'Portal',
      render: (row) =>
        row.allowDirectOrdering ? <Badge tone="info">Enabled</Badge> : <span className="text-xs text-muted-foreground">—</span>,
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
            aria-label={`Edit ${row.shopName}`}
            onClick={() => {
              crud.clearFieldErrors();
              setLocationDraft(null);
              setImageUrlDraft(row.imageUrl ?? '');
              setEditing(row);
              setFormOpen(true);
            }}
          >
            <Pencil className="size-4" />
          </Button>
          {/* Deleting a retailer is admin-only; an executive can edit but not
              remove a shop with order history. */}
          {!isExecutive && (
            <Button
              variant="ghost"
              size="icon"
              aria-label={`Delete ${row.shopName}`}
              className="text-destructive hover:bg-destructive/10"
              onClick={() => setDeleting(row)}
            >
              <Trash2 className="size-4" />
            </Button>
          )}
        </div>
      ),
    },
  ];

  return (
    <>
      <PageHeader
        title="Retailer master"
        description={
          isExecutive
            ? `${formatNumber(retailers.data?.meta.total ?? 0)} shops assigned to you`
            : `${formatNumber(retailers.data?.meta.total ?? 0)} shops across all beats`
        }
        actions={
          <Button
            onClick={() => {
              crud.clearFieldErrors();
              setLocationDraft(null);
              setImageUrlDraft('');
              setEditing(null);
              setFormOpen(true);
            }}
          >
            <Plus /> New retailer
          </Button>
        }
      />

      <Card>
        <div className="flex flex-wrap items-end gap-2.5 border-b border-border p-4">
          <div className="relative min-w-[220px] flex-1">
            <Search className="pointer-events-none absolute left-2.5 top-2.5 size-4 text-muted-foreground" />
            <Input
              className="pl-8"
              placeholder="Search shop, owner, phone, code or GSTIN…"
              value={searchInput}
              onChange={(event) => setSearchInput(event.target.value)}
              aria-label="Search retailers"
            />
          </div>

          {!isExecutive && (
            <Select
              className="w-auto min-w-[170px]"
              value={params.filters.salesExecutiveId ?? ''}
              onChange={(event) => params.update({ salesExecutiveId: event.target.value })}
              aria-label="Filter by salesperson"
            >
              <option value="">All salespersons</option>
              {(executives.data ?? []).map((item) => (
                <option key={item.id} value={item.id}>
                  {item.label}
                </option>
              ))}
            </Select>
          )}

          <Select
            className="w-auto min-w-[150px]"
            value={params.filters.gstStatus ?? ''}
            onChange={(event) => params.update({ gstStatus: event.target.value })}
            aria-label="Filter by GST status"
          >
            <option value="">Any GST status</option>
            <option value="registered">GST registered</option>
            <option value="unregistered">Unregistered</option>
          </Select>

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
          rows={retailers.data?.data ?? []}
          rowKey={(row) => row.id}
          loading={retailers.isLoading}
          error={retailers.isError ? parseApiError(retailers.error).message : null}
          sort={params.sort}
          order={params.order}
          onSort={params.setSort}
          empty={
            <EmptyState
              icon={<Store className="size-8" />}
              title="No retailers found"
              description="Try clearing your filters, or register the first shop."
            />
          }
        />

        {retailers.data && (
          <div className="border-t border-border">
            <Pagination
              page={retailers.data.meta.page}
              perPage={retailers.data.meta.perPage}
              total={retailers.data.meta.total}
              totalPages={retailers.data.meta.totalPages}
              onPageChange={params.setPage}
            />
          </div>
        )}
      </Card>

      <ResourceForm
        open={formOpen}
        onOpenChange={(open) => {
          setFormOpen(open);
          if (!open) {
            setEditing(null);
            // Every path that opens this dialog already resets these two —
            // dropping them here too means a captured photo/location never
            // sits in memory for longer than the dialog is actually open.
            setLocationDraft(null);
            setImageUrlDraft('');
          }
        }}
        recordKey={editing?.id ?? null}
        title={editing ? `Edit ${editing.shopName}` : 'New retailer'}
        description={
          isCreating
            ? 'Register a shop in the distribution network.'
            : 'Delivery addresses are managed separately from this form.'
        }
        size="xl"
        fields={retailerFields}
        initialValues={
          editing
            ? {
                shopName: editing.shopName,
                ownerName: editing.ownerName ?? '',
                phone: editing.phone,
                gstin: editing.gstin ?? '',
                salesExecutiveId: editing.salesExecutive?.id ?? '',
                routeId: editing.route?.id ?? '',
                creditLimit: editing.creditLimit,
                creditDays: editing.creditDays,
                allowDirectOrdering: editing.allowDirectOrdering,
                isActive: editing.isActive,
              }
            : {
                isActive: true,
                allowDirectOrdering: false,
                creditLimit: 0,
                creditDays: 0,
                shopType: 'kirana',
                // Today's active beat if it's set, else today's default —
                // "if I'm working Beat B right now, a shop I register lands
                // on Beat B unless I deliberately pick another". No effect
                // for Admin, whose routeId field starts empty as before.
                routeId: myBeat.data?.activeBeat?.id ?? myBeat.data?.defaultBeat?.id ?? '',
              }
        }
        fieldErrors={crud.fieldErrors}
        isSaving={crud.isSaving}
        submitLabel={editing ? 'Save changes' : 'Create retailer'}
        onSubmit={(values) => {
          // Location and the shop image are both captured outside the field
          // grid (see the imageUrlDraft/locationDraft comments above), so
          // both get merged into the payload here rather than through a
          // named field's onChange.
          const withLocation = isCreating && locationDraft
            ? { ...values, address: { ...(values.address as Record<string, unknown> ?? {}), ...locationDraft } }
            : values;

          const payload = { ...withLocation, imageUrl: imageUrlDraft === '' ? null : imageUrlDraft };

          editing ? crud.update.mutate({ id: editing.id, data: payload }) : crud.create.mutate(payload);
        }}
        renderExtra={() => (
          <>
            <div className="mt-6">
              <h3 className="mb-3 border-b border-border pb-1.5 text-xs font-semibold uppercase tracking-wider text-muted-foreground">
                Location
              </h3>

              {isCreating ? (
                <LocationCapture value={locationDraft} onCapture={setLocationDraft} />
              ) : editingDefaultAddress ? (
                <LocationCapture
                  value={
                    editingDefaultAddress.latitude != null && editingDefaultAddress.longitude != null
                      ? {
                          latitude: Number(editingDefaultAddress.latitude),
                          longitude: Number(editingDefaultAddress.longitude),
                          accuracy: Number(editingDefaultAddress.accuracy ?? 0),
                          locationCapturedAt: '',
                        }
                      : null
                  }
                  onCapture={(location) => location && updateLocation.mutate(location)}
                  disabled={updateLocation.isPending}
                />
              ) : (
                <p className="text-xs text-muted-foreground">
                  Add a delivery address for this shop before capturing its location.
                </p>
              )}
            </div>

            {/* Photo is last, directly after Location — client requirement. */}
            <div className="mt-6">
              <h3 className="mb-3 border-b border-border pb-1.5 text-xs font-semibold uppercase tracking-wider text-muted-foreground">
                Shop image
              </h3>
              <ImageUpload
                id="retailer-image"
                value={imageUrlDraft}
                onChange={setImageUrlDraft}
                enableCamera
                cameraFacing="environment"
              />
              {crud.fieldErrors.imageUrl?.[0] && (
                <p className="mt-1.5 text-xs font-medium text-destructive">{crud.fieldErrors.imageUrl[0]}</p>
              )}
            </div>
          </>
        )}
      />

      <ConfirmDialog
        open={deleting !== null}
        onOpenChange={(open) => !open && setDeleting(null)}
        title="Delete retailer?"
        description={`"${deleting?.shopName}" will be removed. Orders in progress will block the delete; its code and GSTIN become free to reuse.`}
        isPending={crud.remove.isPending}
        onConfirm={() => deleting && crud.remove.mutate({ id: deleting.id })}
      />
    </>
  );
}
