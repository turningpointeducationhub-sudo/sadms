import { useMemo, useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { toast } from 'sonner';
import {
  CalendarDays,
  Camera,
  CheckCircle2,
  Clock3,
  LogIn,
  LogOut,
  XCircle,
} from 'lucide-react';
import { formatCurrency } from '@sfa/shared';
import { apiGet, apiList, apiPost, parseApiError, resolveImageUrl } from '@/lib/api';
import { useAuth } from '@/store/auth';
import { useListParams } from '@/hooks/useListParams';
import { useOptions } from '@/hooks/useOptions';
import { SelfieCamera } from '@/components/attendance/SelfieCamera';
import {
  Badge,
  Button,
  Card,
  CardContent,
  CardHeader,
  CardTitle,
  DataTable,
  type Column,
  EmptyState,
  ErrorState,
  Field,
  Input,
  LoadingBlock,
  PageHeader,
  Pagination,
  Select,
  StatCard,
} from '@/components/ui';

// ---------------------------------------------------------------------
// Types — shaped exactly to the PHP presenter's camelCase output.
// ---------------------------------------------------------------------

interface AttendanceRow {
  id: string;
  attendanceDate: string;
  punchInTime: string | null;
  punchInSelfie: string | null;
  punchOutTime: string | null;
  punchOutSelfie: string | null;
  targetCompleted: boolean;
  remarks: string | null;
  workingDuration: string | null;
  status: string | null;
  employeeCode?: string;
  employeeName?: string;
}

interface DailyTargetRow {
  id: string;
  targetDate: string;
  targetText: string;
  targetValue: number | null;
  assignedByName?: string | null;
}

interface TodayResponse {
  businessDate: string;
  attendance: AttendanceRow | null;
  target: DailyTargetRow | null;
}

type PunchKind = 'in' | 'out';

/** A captured selfie held for review before its request is sent. */
interface PunchDraft {
  kind: PunchKind;
  blob: Blob;
  /** Object URL for the preview; revoked when the draft leaves the screen. */
  previewUrl: string;
}

/** "02:58:16" -> "02:58"; the seconds never helped anyone. */
function shortTime(value: string | null): string {
  return value ? value.slice(0, 5) : '—';
}

/** TIME column -> the label a person reads. */
function durationLabel(value: string | null): string {
  if (!value) return '—';

  const [hours = '', minutes = ''] = value.split(':');
  const h = Number(hours);
  const m = Number(minutes);

  if (!Number.isFinite(h) || !Number.isFinite(m)) return value;

  return h > 0 ? `${h}h ${m}m` : `${m}m`;
}

// ---------------------------------------------------------------------

export function AttendancePage() {
  const queryClient = useQueryClient();
  const hasRole = useAuth((state) => state.hasRole);

  const isAdmin = hasRole('SUPER_ADMIN');

  // An administrator inspects one executive at a time; their own session has
  // no executive profile, so an unscoped /today would be refused by the API.
  const [employeeId, setEmployeeId] = useState('');
  const executives = useOptions('/sales-executives', { enabled: isAdmin });
  const executiveScope = isAdmin ? employeeId : '';

  // ---- Today ----------------------------------------------------------

  const today = useQuery({
    queryKey: ['attendance', 'today', executiveScope],
    queryFn: () =>
      apiGet<TodayResponse>(
        '/attendance/today',
        executiveScope ? { employeeId: executiveScope } : undefined,
      ),
    enabled: !isAdmin || executiveScope !== '',
  });

  // ---- Punch flow -----------------------------------------------------

  const [cameraOpen, setCameraOpen] = useState<PunchKind | null>(null);
  const [draft, setDraft] = useState<PunchDraft | null>(null);
  const [targetDialogOpen, setTargetDialogOpen] = useState(false);

  const invalidateAttendance = () => {
    void queryClient.invalidateQueries({ queryKey: ['attendance'] });
    void queryClient.invalidateQueries({ queryKey: ['dashboard'] });
  };

  const punchIn = useMutation({
    mutationFn: async (blob: Blob) => {
      // The selfie rides as multipart; the axios interceptor drops the JSON
      // Content-Type for FormData bodies so the boundary is set correctly.
      const form = new FormData();
      form.append('selfie', blob, 'selfie.jpg');

      return apiPost<{ message: string }>('/attendance/punch-in', form);
    },
    onSuccess: (result) => {
      toast.success(result.message ?? 'Punched in.');
      invalidateAttendance();
    },
    onError: (error) => toast.error(parseApiError(error).message),
  });

  const punchOut = useMutation({
    mutationFn: async ({ blob, targetCompleted, remarks }: { blob: Blob; targetCompleted: boolean; remarks: string }) => {
      const form = new FormData();
      form.append('selfie', blob, 'selfie.jpg');
      form.append('targetCompleted', targetCompleted ? 'true' : 'false');
      if (remarks !== '') form.append('remarks', remarks);

      return apiPost<{ message: string }>('/attendance/punch-out', form);
    },
    onSuccess: (result) => {
      toast.success(result.message ?? 'Punched out.');
      invalidateAttendance();
    },
    onError: (error) => toast.error(parseApiError(error).message),
  });

  const saveTarget = useMutation({
    mutationFn: (input: { employeeId: string; targetDate: string; targetText: string; targetValue?: number }) =>
      apiPost<{ message: string }>('/attendance/targets', input),
    onSuccess: (result) => {
      toast.success(result.message ?? 'Target saved.');
      void queryClient.invalidateQueries({ queryKey: ['attendance'] });
      setTargetDialogOpen(false);
    },
    onError: (error) => toast.error(parseApiError(error).message),
  });

  const pendingPunch = punchIn.isPending || punchOut.isPending;

  // ---- History --------------------------------------------------------

  const list = useListParams({ sort: 'attendance_date', order: 'desc', perPage: 25 });

  const history = useQuery({
    queryKey: ['attendance', 'history', list.queryParams],
    queryFn: () => apiList<AttendanceRow>('/attendance/history', list.queryParams),
    placeholderData: (previous) => previous,
  });

  const attendance = today.data?.attendance ?? null;

  const canPunchIn = !isAdmin && today.data != null && attendance == null;
  const canPunchOut = !isAdmin && attendance != null && attendance.punchOutTime == null;

  // ---- History table --------------------------------------------------

  const columns = useMemo<Column<AttendanceRow>[]>(() => {
    const base: Column<AttendanceRow>[] = [
      {
        key: 'date',
        header: 'Date',
        sortKey: 'attendance_date',
        render: (row) => <span className="font-medium">{row.attendanceDate}</span>,
      },
    ];

    if (isAdmin) {
      base.push({
        key: 'employee',
        header: 'Employee',
        render: (row) => (
          <div className="min-w-0">
            <p className="truncate font-medium">{row.employeeName ?? '—'}</p>
            <p className="text-xs text-muted-foreground">{row.employeeCode ?? ''}</p>
          </div>
        ),
      });
    }

    base.push(
      { key: 'in', header: 'Punch in', render: (row) => shortTime(row.punchInTime) },
      { key: 'out', header: 'Punch out', render: (row) => shortTime(row.punchOutTime) },
      { key: 'duration', header: 'Duration', render: (row) => durationLabel(row.workingDuration) },
      {
        key: 'status',
        header: 'Status',
        render: (row) => (
          <Badge
            tone={
              row.status === 'PUNCHED_OUT'
                ? 'success'
                : row.status === 'PUNCHED_IN'
                  ? 'info'
                  : 'neutral'
            }
          >
            {row.status === 'PUNCHED_IN'
              ? 'Working'
              : row.status === 'PUNCHED_OUT'
                ? 'Completed'
                : row.status ?? '—'}
          </Badge>
        ),
      },
      {
        key: 'target',
        header: 'Target',
        align: 'center',
        render: (row) =>
          row.punchOutTime == null ? (
            <span className="text-muted-foreground">—</span>
          ) : row.targetCompleted ? (
            <CheckCircle2 className="size-4 text-success" aria-label="Target completed" />
          ) : (
            <XCircle className="size-4 text-warning" aria-label="Target missed" />
          ),
      },
      {
        key: 'selfies',
        header: 'Selfies',
        render: (row) => {
          const shots = [
            { url: row.punchInSelfie, label: 'In' },
            { url: row.punchOutSelfie, label: 'Out' },
          ].filter((shot): shot is { url: string; label: string } => Boolean(shot.url));

          if (shots.length === 0) return <span className="text-muted-foreground">—</span>;

          return (
            <div className="flex gap-1">
              {shots.map((shot) => (
                <a
                  key={shot.label}
                  href={resolveImageUrl(shot.url)}
                  target="_blank"
                  rel="noreferrer"
                  title={`${shot.label} selfie`}
                  className="block size-8 overflow-hidden rounded border border-border"
                >
                  {/* Broken images hide themselves rather than showing a torn-page icon. */}
                  <img
                    src={resolveImageUrl(shot.url)}
                    alt={`${shot.label} selfie`}
                    loading="lazy"
                    className="size-full object-cover"
                    onError={(event) => {
                      event.currentTarget.style.display = 'none';
                    }}
                  />
                </a>
              ))}
            </div>
          );
        },
      },
    );

    return base;
  }, [isAdmin]);

  // ---------------------------------------------------------------------

  return (
    <div>
      <PageHeader
        title="Attendance"
        description={today.data?.businessDate ?? 'Daily field attendance'}
      />

      {isAdmin && (
        <Card className="mb-4">
          <CardContent className="flex flex-wrap items-end gap-3 py-4">
            <Field label="Sales executive" className="min-w-56 flex-1">
              <Select value={employeeId} onChange={(event) => setEmployeeId(event.target.value)}>
                <option value="">Choose an executive…</option>
                {executives.asSelect().map((option) => (
                  <option key={option.value} value={option.value}>
                    {option.label}
                  </option>
                ))}
              </Select>
            </Field>
          </CardContent>
        </Card>
      )}

      {isAdmin && executiveScope === '' ? (
        <EmptyState
          icon={<CalendarDays className="size-10 text-muted-foreground" aria-hidden />}
          title="Pick an executive"
          description="Choose a sales executive above to see their day and history."
        />
      ) : today.isLoading ? (
        <LoadingBlock label="Loading attendance…" />
      ) : today.isError ? (
        <ErrorState
          message={parseApiError(today.error).message}
          onRetry={() => void today.refetch()}
        />
      ) : (
        <>
          {/* ---- Status strip ---- */}
          <div className="mb-4 grid grid-cols-2 gap-3 lg:grid-cols-4">
            <StatCard
              label="Status"
              value={
                attendance?.status === 'PUNCHED_OUT'
                  ? 'Day complete'
                  : attendance?.status === 'PUNCHED_IN'
                    ? 'On the field'
                    : 'Not punched in'
              }
              tone={
                attendance?.status === 'PUNCHED_OUT'
                  ? 'success'
                  : attendance?.status === 'PUNCHED_IN'
                    ? 'primary'
                    : 'default'
              }
            />
            <StatCard label="Punch in" value={shortTime(attendance?.punchInTime ?? null)} />
            <StatCard label="Punch out" value={shortTime(attendance?.punchOutTime ?? null)} />
            <StatCard
              label="Working duration"
              value={durationLabel(attendance?.workingDuration ?? null)}
            />
          </div>

          {/* ---- Target + actions ---- */}
          <div className={`mb-6 grid gap-3 ${isAdmin ? '' : 'lg:grid-cols-2'}`}>
            <Card>
              <CardHeader>
                <CardTitle className="flex items-center gap-2 text-sm">
                  <CalendarDays className="size-4 text-muted-foreground" aria-hidden />
                  Today's target
                </CardTitle>
              </CardHeader>
              <CardContent>
                {isAdmin && executiveScope !== '' && (
                  <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    className="mb-2"
                    onClick={() => setTargetDialogOpen(true)}
                    disabled={saveTarget.isPending}
                  >
                    {today.data?.target ? 'Edit target' : 'Assign target'}
                  </Button>
                )}
                {today.data?.target ? (
                  <div className="space-y-1">
                    <p>{today.data.target.targetText}</p>
                    {today.data.target.targetValue != null && (
                      <p className="text-sm text-muted-foreground">
                        Value: {formatCurrency(today.data.target.targetValue)}
                      </p>
                    )}
                    {today.data.target.assignedByName && (
                      <p className="text-xs text-muted-foreground">
                        Assigned by {today.data.target.assignedByName}
                      </p>
                    )}
                  </div>
                ) : (
                  <p className="text-sm text-muted-foreground">No target assigned for today.</p>
                )}
              </CardContent>
            </Card>

            {!isAdmin && (
              <Card>
                <CardHeader>
                  <CardTitle className="flex items-center gap-2 text-sm">
                    <Clock3 className="size-4 text-muted-foreground" aria-hidden />
                    Punch clock
                  </CardTitle>
                </CardHeader>
                <CardContent className="space-y-2">
                  {canPunchIn && (
                    <Button
                      type="button"
                      className="w-full"
                      onClick={() => setCameraOpen('in')}
                      disabled={pendingPunch}
                    >
                      <LogIn className="size-4" aria-hidden /> Punch in with selfie
                    </Button>
                  )}
                  {canPunchOut && (
                    <Button
                      type="button"
                      className="w-full"
                      onClick={() => setCameraOpen('out')}
                      disabled={pendingPunch}
                    >
                      <LogOut className="size-4" aria-hidden /> Punch out
                    </Button>
                  )}
                  {attendance?.status === 'PUNCHED_OUT' && (
                    <p className="text-sm text-muted-foreground">
                      Day recorded at {shortTime(attendance.punchOutTime)}. See you tomorrow.
                    </p>
                  )}
                </CardContent>
              </Card>
            )}
          </div>
        </>
      )}

      {/* ---- History ---- */}
      <Card>
        <CardHeader>
          <CardTitle className="text-sm">History</CardTitle>
        </CardHeader>
        <CardContent className="space-y-3">
          {isAdmin && (
            <div className="flex flex-wrap items-end gap-3">
              <Field label="From" className="w-40">
                <Input
                  type="date"
                  value={list.filters.from ?? ''}
                  onChange={(event) => list.update({ from: event.target.value || undefined })}
                />
              </Field>
              <Field label="To" className="w-40">
                <Input
                  type="date"
                  value={list.filters.to ?? ''}
                  onChange={(event) => list.update({ to: event.target.value || undefined })}
                />
              </Field>
              <Field label="Executive" className="w-52">
                <Select
                  value={list.filters.employeeId ?? ''}
                  onChange={(event) => list.update({ employeeId: event.target.value || undefined })}
                >
                  <option value="">All executives</option>
                  {executives.asSelect().map((option) => (
                    <option key={option.value} value={option.value}>
                      {option.label}
                    </option>
                  ))}
                </Select>
              </Field>
            </div>
          )}

          <DataTable
            columns={columns}
            rows={history.data?.data ?? []}
            rowKey={(row) => row.id}
            loading={history.isLoading}
            error={history.isError ? parseApiError(history.error).message : null}
            empty={
              <EmptyState
                icon={<Camera className="size-10 text-muted-foreground" aria-hidden />}
                title="No attendance yet"
                description="Records appear here after the first punch."
              />
            }
            sort={list.sort}
            order={list.order}
            onSort={list.setSort}
          />

          {history.data && history.data.meta.totalPages > 1 && (
            <Pagination
              page={history.data.meta.page}
              perPage={history.data.meta.perPage}
              total={history.data.meta.total}
              totalPages={history.data.meta.totalPages}
              onPageChange={list.setPage}
            />
          )}
        </CardContent>
      </Card>

      {/* ---- Selfie capture ---- */}
      <SelfieCamera
        open={cameraOpen !== null}
        title={cameraOpen === 'out' ? 'Punch-out selfie' : 'Punch-in selfie'}
        onClose={() => setCameraOpen(null)}
        onCapture={(blob) => {
          const kind: PunchKind = cameraOpen ?? 'in';

          setCameraOpen(null);

          if (kind === 'in') {
            punchIn.mutate(blob);
          } else {
            setDraft({ kind, blob, previewUrl: URL.createObjectURL(blob) });
          }
        }}
      />

      {/* ---- Administrator assigns/edits the day's target ---- */}
      {targetDialogOpen && (
        <TargetForm
          defaultDate={today.data?.businessDate ?? ''}
          existing={today.data?.target ?? null}
          pending={saveTarget.isPending}
          onCancel={() => setTargetDialogOpen(false)}
          onSubmit={(values) => saveTarget.mutate({ employeeId: executiveScope, ...values })}
        />
      )}

      {/* ---- Punch-out details over the captured selfie ---- */}
      {draft && (
        <SelfieConfirm
          key={draft.previewUrl}
          draft={draft}
          pending={pendingPunch}
          onCancel={() => {
            URL.revokeObjectURL(draft.previewUrl);
            setDraft(null);
          }}
          onConfirm={({ targetCompleted, remarks }) => {
            URL.revokeObjectURL(draft.previewUrl);
            setDraft(null);
            punchOut.mutate({ blob: draft.blob, targetCompleted, remarks });
          }}
        />
      )}
    </div>
  );
}

/**
 * Second step of punch-out: verdict + remarks beside the photo just taken.
 *
 * Kept local to this page because nothing else needs it yet; extracting it
 * into components/ is cheap once admin review reuses the pattern.
 */
function SelfieConfirm({
  draft,
  pending,
  onCancel,
  onConfirm,
}: {
  draft: PunchDraft;
  pending: boolean;
  onCancel: () => void;
  onConfirm: (result: { targetCompleted: boolean; remarks: string }) => void;
}) {
  const [completed, setCompleted] = useState(false);
  const [remarks, setRemarks] = useState('');

  return (
    <div className="fixed inset-0 z-50 flex items-end justify-center bg-black/70 sm:items-center sm:p-4">
      <div className="w-full max-w-md rounded-t-2xl border border-border bg-background shadow-xl sm:rounded-2xl">
        <div className="border-b border-border px-4 py-3">
          <h2 className="text-sm font-semibold">Complete punch out</h2>
        </div>

        <div className="space-y-3 p-4">
          <img
            src={draft.previewUrl}
            alt="Punch-out selfie"
            className="aspect-[3/4] w-full rounded-lg object-cover"
          />

          <label className="flex items-center gap-2 rounded-md border border-border px-3 py-2">
            <input
              type="checkbox"
              checked={completed}
              onChange={(event) => setCompleted(event.target.checked)}
              className="size-4"
            />
            <span className="text-sm">Today's target was completed</span>
          </label>

          <textarea
            value={remarks}
            placeholder="Remarks (optional)"
            rows={3}
            maxLength={500}
            onChange={(event) => setRemarks(event.target.value)}
            className="w-full rounded-md border border-input bg-card px-3 py-2 text-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
          />

          <div className="flex gap-2">
            <Button type="button" variant="outline" className="flex-1" onClick={onCancel} disabled={pending}>
              Cancel
            </Button>
            <Button
              type="button"
              className="flex-1"
              loading={pending}
              onClick={() => onConfirm({ targetCompleted: completed, remarks: remarks.trim() })}
            >
              Confirm punch out
            </Button>
          </div>
        </div>
      </div>
    </div>
  );
}

/**
 * Administrator dialog for the daily target.
 *
 * The same form assigns and rewrites: the API treats a second submission for
 * an executive+date as an update, so the label is the only thing that changes.
 */
function TargetForm({
  defaultDate,
  existing,
  pending,
  onCancel,
  onSubmit,
}: {
  defaultDate: string;
  existing: DailyTargetRow | null;
  pending: boolean;
  onCancel: () => void;
  onSubmit: (values: { targetDate: string; targetText: string; targetValue?: number }) => void;
}) {
  const [targetDate, setTargetDate] = useState(existing?.targetDate ?? defaultDate);
  const [targetText, setTargetText] = useState(existing?.targetText ?? '');
  const [targetValue, setTargetValue] = useState(
    existing?.targetValue != null ? String(existing.targetValue) : '',
  );

  const textReady = targetText.trim() !== '';
  const dateReady = /^\d{4}-\d{2}-\d{2}$/.test(targetDate);

  return (
    <div className="fixed inset-0 z-50 flex items-end justify-center bg-black/70 sm:items-center sm:p-4">
      <div className="w-full max-w-md rounded-t-2xl border border-border bg-background shadow-xl sm:rounded-2xl">
        <div className="border-b border-border px-4 py-3">
          <h2 className="text-sm font-semibold">{existing ? 'Edit daily target' : 'Assign daily target'}</h2>
        </div>

        <div className="space-y-3 p-4">
          <Field label="Date">
            <Input type="date" value={targetDate} onChange={(event) => setTargetDate(event.target.value)} />
          </Field>

          <Field label="What should be done today?" required>
            <textarea
              value={targetText}
              rows={3}
              maxLength={2000}
              placeholder="e.g. Visit 8 retailers, collect 2 orders"
              onChange={(event) => setTargetText(event.target.value)}
              className="w-full rounded-md border border-input bg-card px-3 py-2 text-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
            />
          </Field>

          <Field label="Value (optional)" hint="Revenue expected from today's visits">
            <Input
              type="number"
              min="0"
              step="0.001"
              value={targetValue}
              onChange={(event) => setTargetValue(event.target.value)}
            />
          </Field>

          <div className="flex gap-2">
            <Button type="button" variant="outline" className="flex-1" onClick={onCancel} disabled={pending}>
              Cancel
            </Button>
            <Button
              type="button"
              className="flex-1"
              loading={pending}
              disabled={!textReady || !dateReady}
              onClick={() =>
                onSubmit({
                  targetDate,
                  targetText: targetText.trim(),
                  ...(targetValue !== '' && Number.isFinite(Number(targetValue))
                    ? { targetValue: Number(targetValue) }
                    : {}),
                })
              }
            >
              Save target
            </Button>
          </div>
        </div>
      </div>
    </div>
  );
}
