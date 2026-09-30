import { formatNumber } from '@sfa/shared';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { CalendarDays, KeyRound, List, Pencil, Plus, Repeat, Search, Trash2, Users } from 'lucide-react';
import * as React from 'react';
import { ResourceForm, type FormFieldConfig } from '@/components/forms/ResourceForm';
import {
  WEEKDAYS, WeeklyBeatSchedule, scheduleFromRoutes, scheduleToPayload,
  type BeatOwner, type WeeklySchedule,
} from '@/components/forms/WeeklyBeatSchedule';
import {
  Badge, Button, Card, Column, DataTable, EmptyState, Field, Input, PageHeader, Pagination, Select,
} from '@/components/ui';
import {
  Dialog, DialogBody, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle,
} from '@/components/ui/dialog';
import { useCrud } from '@/hooks/useCrud';
import { useDebounced, useListParams } from '@/hooks/useListParams';
import { useOptions } from '@/hooks/useOptions';
import { apiGet, apiList, apiPatch, apiPost, parseApiError, resolveImageUrl } from '@/lib/api';
import { cn, initials } from '@/lib/utils';
import { useMutation } from '@tanstack/react-query';
import { toast } from 'sonner';

interface BeatChangeRequestRow {
  id: string;
  executiveName: string;
  employeeCode: string;
  fromRouteName: string | null;
  requestedRouteName: string;
  status: 'PENDING' | 'APPROVED' | 'REJECTED';
  requestedAt: string;
  decidedByName: string | null;
  decidedAt: string | null;
  /** The executive's own stated reason for the request. */
  reason: string | null;
  /** The admin's decision note — a separate concept, never merged with `reason`. */
  remarks: string | null;
}

interface ExecutiveRow {
  id: string;
  employeeCode: string;
  designation: string | null;
  joiningDate: string | null;
  isActive: boolean;
  user: {
    id: string; name: string; email: string; phone: string | null; status: string;
    lastLoginAt: string | null; avatarUrl: string | null;
  };
  reportsTo: { id: string; employeeCode: string; user: { name: string } } | null;
  areas: Array<{ area: { id: string; name: string; code: string } }>;
  // weekday is the authoritative per-assignment schedule day; routes.visit_day
  // (a separate, legacy, per-beat field) is never read here.
  routes: Array<{ route: { id: string; name: string; code: string; weekday: number | null; isDefault: boolean } }>;
  _count: { retailers: number; orders: number };
}

export function SalesExecutivesPage() {
  const params = useListParams({ sort: 'employeeCode' });

  const [searchInput, setSearchInput] = React.useState(params.search);
  const debouncedSearch = useDebounced(searchInput);

  const [formOpen, setFormOpen] = React.useState(false);
  const [editing, setEditing] = React.useState<ExecutiveRow | null>(null);
  const [deleting, setDeleting] = React.useState<ExecutiveRow | null>(null);
  const [resetting, setResetting] = React.useState<ExecutiveRow | null>(null);
  const [reassignTo, setReassignTo] = React.useState('');
  const [newPassword, setNewPassword] = React.useState('');
  /** The weekly schedule being edited in the dialog — reset whenever it opens. */
  const [schedule, setSchedule] = React.useState<WeeklySchedule>({});
  const [view, setView] = React.useState<'list' | 'weekly' | 'requests'>('list');
  const [requestsFilter, setRequestsFilter] = React.useState<'pending' | 'all'>('pending');
  const [remarksByRequest, setRemarksByRequest] = React.useState<Record<string, string>>({});
  const queryClient = useQueryClient();

  React.useEffect(() => {
    if (debouncedSearch !== params.search) params.setSearch(debouncedSearch);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [debouncedSearch]);

  const executives = useQuery({
    queryKey: ['sales-executives', params.queryParams],
    queryFn: () => apiList<ExecutiveRow>('/sales-executives', params.queryParams),
    placeholderData: (previous) => previous,
  });

  const areas = useOptions('/masters/areas', { enabled: formOpen });
  const beats = useOptions('/masters/routes', { enabled: formOpen });

  // Which executive currently holds each beat — drives the disabled/"Assigned
  // to…" state below. Reported honestly: a beat can carry more than one
  // owner here if it predates the exclusive-beat rule.
  const beatOwnership = useQuery({
    queryKey: ['sales-executives', 'beat-ownership'],
    queryFn: () => apiGet<Array<{ routeId: string; owners: BeatOwner[] }>>('/sales-executives/beat-ownership'),
    enabled: formOpen,
  });

  const ownershipByRoute = React.useMemo(() => {
    const map: Record<string, BeatOwner[]> = {};
    for (const entry of beatOwnership.data ?? []) {
      map[entry.routeId] = entry.owners;
    }
    return map;
  }, [beatOwnership.data]);

  // Kept visible on the toggle itself, not just inside the tab — a pending
  // beat change is time-sensitive for whoever is out on the road waiting.
  const pendingCount = useQuery({
    queryKey: ['sales-executives', 'beat-change-requests', 'pending-count'],
    queryFn: () => apiList<BeatChangeRequestRow>('/sales-executives/beat-change-requests', { status: 'PENDING', perPage: 1 }),
    refetchInterval: 60_000,
  });

  const beatChangeRequests = useQuery({
    queryKey: ['sales-executives', 'beat-change-requests', requestsFilter],
    queryFn: () =>
      apiList<BeatChangeRequestRow>(
        '/sales-executives/beat-change-requests',
        requestsFilter === 'pending' ? { status: 'PENDING', perPage: 100 } : { perPage: 100 },
      ),
    enabled: view === 'requests',
  });

  const decideRequest = useMutation({
    mutationFn: ({ id, action, remarks }: { id: string; action: 'approve' | 'reject'; remarks: string }) =>
      apiPatch(`/sales-executives/beat-change-requests/${id}/${action}`, remarks ? { remarks } : {}),
    onSuccess: (_result, variables) => {
      toast.success(variables.action === 'approve' ? 'Beat change approved.' : 'Beat change rejected.');
      setRemarksByRequest((prev) => {
        const next = { ...prev };
        delete next[variables.id];
        return next;
      });
      // Prefix match: also refreshes beat-ownership and the executive list,
      // since an approval moves which beat is active for that executive's day.
      void queryClient.invalidateQueries({ queryKey: ['sales-executives'] });
    },
    onError: (error) => toast.error(parseApiError(error).message),
  });

  const crud = useCrud<ExecutiveRow>({
    endpoint: '/sales-executives',
    queryKey: ['sales-executives'],
    label: 'Sales executive',
    onSuccess: () => {
      setFormOpen(false);
      setEditing(null);
      setDeleting(null);
      setReassignTo('');
    },
  });

  const resetPassword = useMutation({
    mutationFn: ({ id, password }: { id: string; password: string }) =>
      apiPost(`/sales-executives/${id}/reset-password`, { password }),
    onSuccess: () => {
      toast.success('Password reset. Ask them to change it after signing in.');
      setResetting(null);
      setNewPassword('');
    },
    onError: (error) => toast.error(parseApiError(error).message),
  });

  const isCreating = editing === null;

  const executiveFields: FormFieldConfig[] = [
    { name: 'avatarUrl', label: 'Profile photo', type: 'image', span: 'full', section: 'Personal' },
    { name: 'name', label: 'Full name', required: true, maxLength: 120, section: 'Personal' },
    { name: 'email', label: 'Email (used to sign in)', type: 'email', required: true, maxLength: 191, section: 'Personal' },
    { name: 'phone', label: 'Mobile number', type: 'tel', inputMode: 'numeric', required: true, maxLength: 10,
      section: 'Personal',
      hint: 'They can sign in with this instead of the email.',
      // maxLength alone only caps length — it doesn't stop a 9-digit number,
      // a pasted +91 prefix, or a space/dash from being submitted, which is
      // exactly how two real accounts ended up with unusable phone numbers.
      // The backend enforces the same ^[0-9]{10}$ shape (Validator's new
      // 'digits' rule) — this is a fast, local echo of that same rule, not
      // the source of truth for it.
      validate: (value) =>
        typeof value === 'string' && !/^[0-9]{10}$/.test(value)
          ? 'Phone number must be exactly 10 digits.'
          : null },
    { name: 'employeeCode', label: 'Employee code', required: true, maxLength: 30, uppercase: true, section: 'Personal' },
    { name: 'designation', label: 'Designation', maxLength: 80, section: 'Personal' },
    { name: 'joiningDate', label: 'Joining date', type: 'date', section: 'Personal' },

    { name: 'reportsToId', label: 'Reports to', type: 'select', section: 'Reporting',
      emptyLabel: 'No manager',
      options: (executives.data?.data ?? [])
        // Nobody reports to themselves — the server rejects it too.
        .filter((row) => row.id !== editing?.id)
        .map((row) => ({ value: row.id, label: `${row.user.name} (${row.employeeCode})` })) },
    { name: 'isActive', label: 'Account active', type: 'checkbox', section: 'Reporting',
      hint: 'A disabled account cannot sign in.' },

    { name: 'areaIds', label: 'Areas covered', type: 'multiselect', section: 'Coverage',
      options: areas.asSelect(),
      hint: 'An executive can cover several areas.' },

    { name: 'password', label: 'Initial password', type: 'password', required: true, section: 'Access',
      visible: () => isCreating,
      hint: 'At least 10 characters. They must change it on first sign-in.' },
  ];

  const columns: Column<ExecutiveRow>[] = [
    {
      key: 'name',
      header: 'Name',
      sortKey: 'user.name',
      render: (row) => (
        <div className="flex min-w-0 items-center gap-2.5">
          <span className="grid size-8 shrink-0 place-items-center overflow-hidden rounded-full bg-primary/12 text-xs font-semibold text-primary">
            {row.user.avatarUrl ? (
              <img
                src={resolveImageUrl(row.user.avatarUrl)}
                alt=""
                loading="lazy"
                className="size-full object-cover"
                // A stored reference can go stale — fall back to initials
                // rather than a broken-image icon.
                onError={(event) => {
                  const target = event.currentTarget as HTMLImageElement;
                  target.style.display = 'none';
                  target.nextElementSibling?.classList.remove('hidden');
                }}
              />
            ) : null}
            <span className={row.user.avatarUrl ? 'hidden' : undefined}>{initials(row.user.name)}</span>
          </span>
          <div className="min-w-0">
            <p className="truncate font-medium">{row.user.name}</p>
            <p className="truncate text-xs text-muted-foreground">{row.designation ?? 'Sales Executive'}</p>
          </div>
        </div>
      ),
    },
    {
      key: 'code',
      header: 'Employee code',
      sortKey: 'employeeCode',
      render: (row) => <span className="font-mono text-xs">{row.employeeCode}</span>,
    },
    {
      key: 'contact',
      header: 'Contact',
      render: (row) => (
        <div className="min-w-0">
          <p className="truncate text-sm">{row.user.email}</p>
          <p className="truncate font-mono text-xs text-muted-foreground">{row.user.phone ?? '—'}</p>
        </div>
      ),
    },
    {
      key: 'coverage',
      header: 'Coverage',
      render: (row) => (
        <div className="flex flex-wrap gap-1">
          {row.areas.slice(0, 2).map((entry) => (
            <Badge key={entry.area.id} tone="info">
              {entry.area.name}
            </Badge>
          ))}
          {row.areas.length > 2 && <Badge tone="neutral">+{row.areas.length - 2}</Badge>}
          {row.areas.length === 0 && <span className="text-xs text-muted-foreground">No area assigned</span>}
        </div>
      ),
    },
    {
      key: 'beats',
      header: 'Beats',
      align: 'right',
      render: (row) => <span className="text-sm">{row.routes.length}</span>,
    },
    {
      key: 'retailers',
      header: 'Retailers',
      align: 'right',
      render: (row) => <span className="font-medium">{formatNumber(row._count.retailers)}</span>,
    },
    {
      key: 'orders',
      header: 'Orders',
      align: 'right',
      render: (row) => formatNumber(row._count.orders),
    },
    {
      key: 'manager',
      header: 'Reports to',
      render: (row) => (
        <span className="text-sm">{row.reportsTo?.user.name ?? <span className="text-muted-foreground">—</span>}</span>
      ),
    },
    {
      key: 'lastLogin',
      header: 'Last sign-in',
      sortKey: 'createdAt',
      render: (row) => (
        <span className="text-xs text-muted-foreground">
          {row.user.lastLoginAt
            ? new Date(row.user.lastLoginAt).toLocaleString('en-IN', {
                day: '2-digit', month: 'short', hour: '2-digit', minute: '2-digit',
              })
            : 'Never'}
        </span>
      ),
    },
    {
      key: 'status',
      header: 'Status',
      render: (row) => (
        <Badge tone={row.isActive && row.user.status === 'ACTIVE' ? 'success' : 'neutral'}>
          {row.isActive && row.user.status === 'ACTIVE' ? 'Active' : 'Disabled'}
        </Badge>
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
            aria-label={`Edit ${row.user.name}`}
            onClick={() => {
              crud.clearFieldErrors();
              setSchedule(scheduleFromRoutes(row.routes));
              setEditing(row);
              setFormOpen(true);
            }}
          >
            <Pencil className="size-4" />
          </Button>
          <Button
            variant="ghost"
            size="icon"
            aria-label={`Reset password for ${row.user.name}`}
            onClick={() => {
              setNewPassword('');
              setResetting(row);
            }}
          >
            <KeyRound className="size-4" />
          </Button>
          <Button
            variant="ghost"
            size="icon"
            aria-label={`Delete ${row.user.name}`}
            className="text-destructive hover:bg-destructive/10"
            onClick={() => {
              setReassignTo('');
              setDeleting(row);
            }}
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
        title="Sales executives"
        description={`${formatNumber(executives.data?.meta.total ?? 0)} field staff`}
        actions={
          <div className="flex items-center gap-2">
            <div className="flex items-center rounded-md border border-border p-0.5">
              <button
                type="button"
                onClick={() => setView('list')}
                className={cn(
                  'flex items-center gap-1.5 rounded px-2.5 py-1.5 text-sm font-medium transition-colors',
                  view === 'list' ? 'bg-primary text-primary-foreground' : 'text-muted-foreground hover:text-foreground',
                )}
              >
                <List className="size-4" /> List
              </button>
              <button
                type="button"
                onClick={() => setView('weekly')}
                className={cn(
                  'flex items-center gap-1.5 rounded px-2.5 py-1.5 text-sm font-medium transition-colors',
                  view === 'weekly' ? 'bg-primary text-primary-foreground' : 'text-muted-foreground hover:text-foreground',
                )}
              >
                <CalendarDays className="size-4" /> Weekly
              </button>
              <button
                type="button"
                onClick={() => setView('requests')}
                className={cn(
                  'flex items-center gap-1.5 rounded px-2.5 py-1.5 text-sm font-medium transition-colors',
                  view === 'requests' ? 'bg-primary text-primary-foreground' : 'text-muted-foreground hover:text-foreground',
                )}
              >
                <Repeat className="size-4" /> Beat requests
                {!!pendingCount.data?.meta.total && (
                  <Badge tone="warning" className="ml-0.5">{pendingCount.data.meta.total}</Badge>
                )}
              </button>
            </div>

            <Button
              onClick={() => {
                crud.clearFieldErrors();
                setSchedule({});
                setEditing(null);
                setFormOpen(true);
              }}
            >
              <Plus /> New sales executive
            </Button>
          </div>
        }
      />

      {view === 'weekly' ? (
        <Card>
          {executives.isLoading ? (
            <div className="p-6 text-sm text-muted-foreground">Loading…</div>
          ) : executives.isError ? (
            <div className="p-6 text-sm text-destructive">{parseApiError(executives.error).message}</div>
          ) : !executives.data || executives.data.data.length === 0 ? (
            <EmptyState
              icon={<Users className="size-8" />}
              title="No sales executives"
              description="Add field staff to start assigning retailers and targets."
            />
          ) : (
            <>
              {/* Desktop: Executive | Mon | Tue | ... | Sun grid */}
              <div className="hidden overflow-x-auto md:block">
                <table className="w-full border-collapse text-sm">
                  <thead>
                    <tr className="border-b border-border bg-muted/40">
                      <th className="whitespace-nowrap px-3 py-2 text-left font-medium text-muted-foreground">
                        Executive
                      </th>
                      {WEEKDAYS.map((day) => (
                        <th key={day.value} className="min-w-[130px] px-3 py-2 text-left font-medium text-muted-foreground">
                          {day.label.slice(0, 3)}
                        </th>
                      ))}
                    </tr>
                  </thead>
                  <tbody>
                    {executives.data.data.map((row) => {
                      const rowSchedule = scheduleFromRoutes(row.routes);
                      return (
                        <tr
                          key={row.id}
                          className="cursor-pointer border-b border-border last:border-0 hover:bg-muted/30"
                          onClick={() => {
                            crud.clearFieldErrors();
                            setSchedule(rowSchedule);
                            setEditing(row);
                            setFormOpen(true);
                          }}
                        >
                          <td className="whitespace-nowrap px-3 py-2.5 font-medium">{row.user.name}</td>
                          {WEEKDAYS.map((day) => {
                            const daySchedule = rowSchedule[day.value];
                            const beats = (daySchedule?.routeIds ?? [])
                              .map((id) => row.routes.find((entry) => entry.route.id === id)?.route)
                              .filter((route): route is NonNullable<typeof route> => Boolean(route));
                            return (
                              <td key={day.value} className="px-3 py-2.5 text-muted-foreground">
                                {beats.length === 0 ? (
                                  <span className="text-muted-foreground/50">—</span>
                                ) : (
                                  beats.map((beat, i) => (
                                    <React.Fragment key={beat.id}>
                                      {i > 0 && ', '}
                                      <span
                                        className={
                                          beat.id === daySchedule?.defaultRouteId ? 'font-medium text-foreground' : undefined
                                        }
                                      >
                                        {beat.name}
                                      </span>
                                    </React.Fragment>
                                  ))
                                )}
                              </td>
                            );
                          })}
                        </tr>
                      );
                    })}
                  </tbody>
                </table>
              </div>

              {/* Mobile: one card per executive, day rows stacked */}
              <div className="divide-y divide-border md:hidden">
                {executives.data.data.map((row) => {
                  const rowSchedule = scheduleFromRoutes(row.routes);
                  return (
                    <button
                      key={row.id}
                      type="button"
                      className="w-full p-4 text-left"
                      onClick={() => {
                        crud.clearFieldErrors();
                        setSchedule(rowSchedule);
                        setEditing(row);
                        setFormOpen(true);
                      }}
                    >
                      <div className="mb-2 font-medium">{row.user.name}</div>
                      <div className="space-y-1">
                        {WEEKDAYS.map((day) => {
                          const daySchedule = rowSchedule[day.value];
                          const beats = (daySchedule?.routeIds ?? [])
                            .map((id) => row.routes.find((entry) => entry.route.id === id)?.route)
                            .filter((route): route is NonNullable<typeof route> => Boolean(route));
                          return (
                            <div key={day.value} className="flex gap-2 text-sm">
                              <span className="w-20 shrink-0 text-muted-foreground">{day.label}</span>
                              <span className={beats.length === 0 ? 'text-muted-foreground/50' : ''}>
                                {beats.length === 0
                                  ? 'No beat'
                                  : beats.map((beat, i) => (
                                      <React.Fragment key={beat.id}>
                                        {i > 0 && ', '}
                                        <span
                                          className={
                                            beat.id === daySchedule?.defaultRouteId ? 'font-medium text-foreground' : undefined
                                          }
                                        >
                                          {beat.name}
                                        </span>
                                      </React.Fragment>
                                    ))}
                              </span>
                            </div>
                          );
                        })}
                      </div>
                    </button>
                  );
                })}
              </div>
            </>
          )}
        </Card>
      ) : view === 'requests' ? (
        <Card>
          <div className="flex flex-wrap items-center justify-between gap-2.5 border-b border-border p-4">
            <div className="flex items-center rounded-md border border-border p-0.5">
              <button
                type="button"
                onClick={() => setRequestsFilter('pending')}
                className={cn(
                  'rounded px-2.5 py-1 text-sm font-medium transition-colors',
                  requestsFilter === 'pending' ? 'bg-primary text-primary-foreground' : 'text-muted-foreground hover:text-foreground',
                )}
              >
                Pending
              </button>
              <button
                type="button"
                onClick={() => setRequestsFilter('all')}
                className={cn(
                  'rounded px-2.5 py-1 text-sm font-medium transition-colors',
                  requestsFilter === 'all' ? 'bg-primary text-primary-foreground' : 'text-muted-foreground hover:text-foreground',
                )}
              >
                History
              </button>
            </div>
          </div>

          {beatChangeRequests.isLoading ? (
            <div className="p-6 text-sm text-muted-foreground">Loading…</div>
          ) : beatChangeRequests.isError ? (
            <div className="p-6 text-sm text-destructive">{parseApiError(beatChangeRequests.error).message}</div>
          ) : !beatChangeRequests.data || beatChangeRequests.data.data.length === 0 ? (
            <EmptyState
              icon={<Repeat className="size-8" />}
              title={requestsFilter === 'pending' ? 'No pending requests' : 'No beat change requests'}
              description={
                requestsFilter === 'pending'
                  ? 'Requests a sales executive raises to change today\'s beat will appear here.'
                  : 'Decided requests will appear here.'
              }
            />
          ) : (
            <div className="divide-y divide-border">
              {beatChangeRequests.data.data.map((req) => (
                <div key={req.id} className="flex flex-col gap-2 p-4 sm:flex-row sm:items-center sm:justify-between">
                  <div className="min-w-0">
                    <div className="flex items-center gap-2">
                      <span className="font-medium">{req.executiveName}</span>
                      <span className="text-xs text-muted-foreground">{req.employeeCode}</span>
                      <Badge
                        tone={req.status === 'PENDING' ? 'warning' : req.status === 'APPROVED' ? 'success' : 'danger'}
                      >
                        {req.status}
                      </Badge>
                    </div>
                    <p className="mt-0.5 text-sm text-muted-foreground">
                      {req.fromRouteName ?? 'No active beat'} <span aria-hidden>→</span> {req.requestedRouteName}
                    </p>
                    <p className="text-xs text-muted-foreground">
                      Requested {new Date(req.requestedAt.replace(' ', 'T') + 'Z').toLocaleString()}
                      {req.decidedByName && ` · Decided by ${req.decidedByName}`}
                    </p>
                    {/* The executive's own stated reason — shown in both the Pending
                        and History tabs, and distinct from the admin's remarks below.
                        Older rows predate this field, so a null reads as neutral
                        rather than looking like a missing/broken value. */}
                    <p className="mt-1 text-sm">
                      <span className="font-medium">Reason: </span>
                      <span className={req.reason ? undefined : 'text-muted-foreground'}>
                        {req.reason ?? 'Not provided'}
                      </span>
                    </p>
                    {req.remarks && (
                      <p className="mt-0.5 text-xs text-muted-foreground">
                        <span className="font-medium">Admin remarks: </span>"{req.remarks}"
                      </p>
                    )}
                  </div>

                  {req.status === 'PENDING' && (
                    <div className="flex shrink-0 items-center gap-2">
                      <Input
                        aria-label="Admin remarks"
                        placeholder="Admin remarks (optional)"
                        className="w-40"
                        value={remarksByRequest[req.id] ?? ''}
                        onChange={(event) =>
                          setRemarksByRequest((prev) => ({ ...prev, [req.id]: event.target.value }))
                        }
                      />
                      <Button
                        type="button"
                        size="sm"
                        variant="outline"
                        disabled={decideRequest.isPending}
                        onClick={() =>
                          decideRequest.mutate({ id: req.id, action: 'reject', remarks: remarksByRequest[req.id] ?? '' })
                        }
                      >
                        Reject
                      </Button>
                      <Button
                        type="button"
                        size="sm"
                        disabled={decideRequest.isPending}
                        onClick={() =>
                          decideRequest.mutate({ id: req.id, action: 'approve', remarks: remarksByRequest[req.id] ?? '' })
                        }
                      >
                        Approve
                      </Button>
                    </div>
                  )}
                </div>
              ))}
            </div>
          )}
        </Card>
      ) : (
        <Card>
          <div className="flex flex-wrap items-end gap-2.5 border-b border-border p-4">
            <div className="relative min-w-[220px] flex-1">
              <Search className="pointer-events-none absolute left-2.5 top-2.5 size-4 text-muted-foreground" />
              <Input
                className="pl-8"
                placeholder="Search name, email, phone or employee code…"
                value={searchInput}
                onChange={(event) => setSearchInput(event.target.value)}
                aria-label="Search sales executives"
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
              <option value="false">Disabled</option>
            </Select>
          </div>

          <DataTable
            columns={columns}
            rows={executives.data?.data ?? []}
            rowKey={(row) => row.id}
            loading={executives.isLoading}
            error={executives.isError ? parseApiError(executives.error).message : null}
            sort={params.sort}
            order={params.order}
            onSort={params.setSort}
            empty={
              <EmptyState
                icon={<Users className="size-8" />}
                title="No sales executives"
                description="Add field staff to start assigning retailers and targets."
              />
            }
          />

          {executives.data && (
            <div className="border-t border-border">
              <Pagination
                page={executives.data.meta.page}
                perPage={executives.data.meta.perPage}
                total={executives.data.meta.total}
                totalPages={executives.data.meta.totalPages}
                onPageChange={params.setPage}
              />
            </div>
          )}
        </Card>
      )}

      <ResourceForm
        open={formOpen}
        onOpenChange={(open) => {
          setFormOpen(open);
          if (!open) setEditing(null);
        }}
        recordKey={editing?.id ?? null}
        title={editing ? `Edit ${editing.user.name}` : 'New sales executive'}
        description="Creates a login and a field profile together."
        size="lg"
        fields={executiveFields}
        initialValues={
          editing
            ? {
                avatarUrl: editing.user.avatarUrl ?? '',
                name: editing.user.name,
                email: editing.user.email,
                phone: editing.user.phone ?? '',
                employeeCode: editing.employeeCode,
                designation: editing.designation ?? '',
                joiningDate: editing.joiningDate ? editing.joiningDate.slice(0, 10) : '',
                reportsToId: editing.reportsTo?.id ?? '',
                isActive: editing.isActive,
                areaIds: editing.areas.map((entry) => entry.area.id),
              }
            : { isActive: true, areaIds: [] }
        }
        fieldErrors={crud.fieldErrors}
        isSaving={crud.isSaving}
        submitLabel={editing ? 'Save changes' : 'Create account'}
        onSubmit={(values) => {
          // The weekly schedule isn't a named field (it sets many
          // executive+beat+day rows at once), so it's merged in here rather
          // than through FormControl's one-field/one-value onChange.
          const payload = { ...values, beatSchedule: scheduleToPayload(schedule) };

          editing ? crud.update.mutate({ id: editing.id, data: payload }) : crud.create.mutate(payload);
        }}
        renderExtra={() => (
          <div className="mt-6">
            <h3 className="mb-3 border-b border-border pb-1.5 text-xs font-semibold uppercase tracking-wider text-muted-foreground">
              Weekly beat schedule
            </h3>
            {crud.fieldErrors.beatSchedule?.map((message) => (
              <p key={message} className="mb-3 text-sm text-destructive">
                {message}
              </p>
            ))}
            <WeeklyBeatSchedule
              value={schedule}
              onChange={setSchedule}
              beatOptions={beats.asSelect(true)}
              ownership={ownershipByRoute}
              currentExecutiveId={editing?.id ?? null}
            />
          </div>
        )}
      />

      {/* Password reset — a dedicated dialog rather than a field on the edit
          form, because it revokes every session and is not something to do by
          accident while renaming someone. */}
      <Dialog open={resetting !== null} onOpenChange={(open) => !open && setResetting(null)}>
        <DialogContent size="sm">
          <DialogHeader>
            <DialogTitle>Reset password</DialogTitle>
            <DialogDescription>
              {resetting?.user.name} will be signed out of every device and must change this
              password on their next sign-in.
            </DialogDescription>
          </DialogHeader>
          <DialogBody>
            <Field label="New password" htmlFor="reset-password" required hint="At least 10 characters, with a letter and a number.">
              <Input
                id="reset-password"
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

      {/* Delete asks where the retailers should go. Leaving them unassigned is
          allowed but is a real operational decision, so it is made explicitly. */}
      <Dialog open={deleting !== null} onOpenChange={(open) => !open && setDeleting(null)}>
        <DialogContent size="sm">
          <DialogHeader>
            <DialogTitle>Delete sales executive?</DialogTitle>
            <DialogDescription>
              {deleting?.user.name} holds {formatNumber(deleting?._count.retailers ?? 0)} retailer(s).
              Choose who takes them over — their login is revoked either way.
            </DialogDescription>
          </DialogHeader>
          <DialogBody>
            <Field label="Reassign retailers to" htmlFor="reassign">
              <Select id="reassign" value={reassignTo} onChange={(event) => setReassignTo(event.target.value)}>
                <option value="">Leave unassigned</option>
                {(executives.data?.data ?? [])
                  .filter((row) => row.id !== deleting?.id && row.isActive)
                  .map((row) => (
                    <option key={row.id} value={row.id}>
                      {row.user.name} ({row.employeeCode})
                    </option>
                  ))}
              </Select>
            </Field>
          </DialogBody>
          <DialogFooter>
            <Button variant="outline" onClick={() => setDeleting(null)}>Cancel</Button>
            <Button
              variant="destructive"
              loading={crud.remove.isPending}
              onClick={() =>
                deleting &&
                crud.remove.mutate({
                  id: deleting.id,
                  body: { reassignToId: reassignTo || null },
                })
              }
            >
              Delete account
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </>
  );
}
