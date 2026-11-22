import { formatNumber } from '@sfa/shared';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { AlertTriangle, CheckCircle2, Copy, Download, KeyRound, MonitorSmartphone, RefreshCw, Server, Settings2, X } from 'lucide-react';
import * as React from 'react';
import { toast } from 'sonner';
import {
  Badge, Button, Card, CardContent, CardDescription, CardHeader, CardTitle, Column, DataTable, EmptyState, Field, Input,
  PageHeader, Pagination, Select, StatCard,
} from '@/components/ui';
import { apiGet, apiList, apiPatch, apiPost, getAccessToken, parseApiError } from '@/lib/api';

/**
 * Tally Sync — the office screen for the SADMS Tally agent (tools/tally-agent on the Tally PC).
 *
 * The agent collects invoices, credit notes, receipts and refunds from SADMS and posts them into TallyPrime; SADMS
 * builds every XML document and reads every TallyPrime answer (TallySyncQueue.php). This screen shows whether the agent
 * and TallyPrime are alive, what is waiting / synced / refused, and holds the settings and the agent's token.
 */

export type JobStatus = 'PENDING' | 'IN_FLIGHT' | 'SYNCED' | 'FAILED' | 'SKIPPED';
type Group = 'MASTERS' | 'INVOICES' | 'CREDIT_NOTES' | 'RECEIPTS' | 'REFUNDS' | 'CANCELLATIONS';

export interface Settings {
  enabled: boolean;
  companyName: string;
  syncFromDate: string | null;
  invoiceMode: 'ITEM' | 'ACCOUNTING';
  skipCaExported: boolean;
  syncReceipts: boolean;
  syncCreditNotes: boolean;
  syncRefunds: boolean;
  createMasters: boolean;
  itemGstDetails: boolean;
  salesVoucherType: string;
  creditNoteVoucherType: string;
  receiptVoucherType: string;
  paymentVoucherType: string;
  partyGroup: string;
  stockGroup: string;
  salesLedger: string;
  salesReturnLedger: string;
  cgstLedger: string;
  sgstLedger: string;
  igstLedger: string;
  cessLedger: string;
  roundOffLedger: string;
  cashLedger: string;
  bankLedger: string;
  upiLedger: string;
  chequeLedger: string;
  bankTransferLedger: string;
}

export interface Agent {
  id: string;
  name: string;
  tokenHint: string;
  createdAt: string;
  revokedAt: string | null;
  lastSeenAt: string | null;
  online: boolean;
  agentVersion: string | null;
  agentHost: string | null;
  tally: { reachable: boolean; banner: string | null; companies: string[] | null; error: string | null } | null;
}

export interface SyncStatus {
  settings: Settings;
  counts: Record<JobStatus, number>;
  byType: Record<Group, Record<JobStatus, number>>;
  lastSynced: { label: string; at: string } | null;
  agents: Agent[];
}

export interface Job {
  id: string;
  type: string;
  label: string;
  tallyName: string | null;
  voucherNumber: string | null;
  documentDate: string | null;
  amount: string | null;
  status: JobStatus;
  statusReason: string | null;
  errorCode: string | null;
  attempts: number;
  nextAttemptAt: string | null;
  syncedAt: string | null;
  tallyResult: string | null;
  waitingFor?: { label: string; status: JobStatus }[];
}

interface JobDetail extends Job {
  request: string | null;
  response: string | null;
  preview: string | null;
  previewError: string | null;
  dependsOn: { id: string; type: string; label: string; status: JobStatus }[];
}

const STATUS_LABEL: Record<JobStatus, string> = {
  PENDING: 'Waiting', IN_FLIGHT: 'Sending', SYNCED: 'In Tally', FAILED: 'Needs attention', SKIPPED: 'Not sent',
};
const STATUS_TONE: Record<JobStatus, 'neutral' | 'info' | 'success' | 'warning' | 'danger'> = {
  PENDING: 'neutral', IN_FLIGHT: 'info', SYNCED: 'success', FAILED: 'danger', SKIPPED: 'warning',
};
const TYPE_LABEL: Record<string, string> = {
  UNIT: 'Unit', LEDGER: 'Ledger', STOCK_ITEM: 'Stock item', PARTY: 'Party', SALES_INVOICE: 'Sales invoice', CREDIT_NOTE: 'Credit note',
  RECEIPT: 'Receipt', REFUND: 'Refund', SALES_INVOICE_CANCEL: 'Cancel invoice', CREDIT_NOTE_CANCEL: 'Cancel credit note',
  RECEIPT_CANCEL: 'Cancel receipt', REFUND_CANCEL: 'Cancel refund',
};
const GROUPS: { value: Group | ''; label: string }[] = [
  { value: '', label: 'Everything' }, { value: 'INVOICES', label: 'Sales invoices' }, { value: 'RECEIPTS', label: 'Receipts' },
  { value: 'CREDIT_NOTES', label: 'Credit notes' }, { value: 'REFUNDS', label: 'Refunds' }, { value: 'CANCELLATIONS', label: 'Cancellations' },
  { value: 'MASTERS', label: 'Parties, items & ledgers' },
];

/** Stored UTC without a zone suffix, shown in India time. */
function formatDateTime(value: string | null): string {
  if (!value) return '—';

  return new Date(`${value.replace(' ', 'T')}Z`).toLocaleString('en-IN', {
    day: '2-digit', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit', timeZone: 'Asia/Kolkata',
  });
}

function ago(value: string | null): string {
  if (!value) return 'never';
  const seconds = Math.max(0, Math.round((Date.now() - new Date(`${value.replace(' ', 'T')}Z`).getTime()) / 1000));
  if (seconds < 90) return `${seconds} s ago`;
  if (seconds < 5400) return `${Math.round(seconds / 60)} min ago`;
  if (seconds < 172800) return `${Math.round(seconds / 3600)} h ago`;

  return `${Math.round(seconds / 86400)} days ago`;
}

function money(value: string | null): string {
  return value === null ? '—' : `₹${formatNumber(Number(value), 2)}`;
}

/** Same authenticated-fetch-to-blob approach as the CA export download: the access token lives in memory. */
async function downloadTestFile(kind: 'masters' | 'vouchers'): Promise<void> {
  const response = await fetch(`${import.meta.env.VITE_API_URL}/tally-sync/test-file.xml?kind=${kind}`, {
    headers: { Authorization: `Bearer ${getAccessToken() ?? ''}` },
    credentials: 'include',
  });
  if (!response.ok) {
    const body = await response.json().catch(() => null);
    throw new Error(body?.error?.message ?? 'Could not download the test file.');
  }
  const blob = await response.blob();
  const url = URL.createObjectURL(blob);
  const link = document.createElement('a');
  link.href = url;
  link.download = `SADMS_Tally_test_${kind}.xml`;
  link.click();
  URL.revokeObjectURL(url);
}

export function TallySyncPage() {
  const queryClient = useQueryClient();
  const status = useQuery({ queryKey: ['tally-sync-status'], queryFn: () => apiGet<SyncStatus>('/tally-sync/status'), refetchInterval: 30_000 });
  const refresh = React.useCallback(async () => {
    await queryClient.invalidateQueries({ queryKey: ['tally-sync-status'] });
    await queryClient.invalidateQueries({ queryKey: ['tally-sync-jobs'] });
    await queryClient.invalidateQueries({ queryKey: ['tally-sync-job'] });
  }, [queryClient]);

  const plan = useMutation({
    mutationFn: () => apiPost<{ created: number; skipped: number; more: boolean }>('/tally-sync/plan'),
    onSuccess: async (r) => {
      toast.success(r.created + r.skipped === 0 ? 'Nothing new to send.' : `${r.created} item(s) queued for Tally${r.skipped ? `, ${r.skipped} not to be sent` : ''}.`);
      await refresh();
    },
    onError: (e) => toast.error(parseApiError(e).message),
  });
  const retryFailed = useMutation({
    mutationFn: () => apiPost<{ queued: number }>('/tally-sync/jobs/retry-failed'),
    onSuccess: async (r) => {
      toast.success(`${r.queued} item(s) queued again.`);
      await refresh();
    },
    onError: (e) => toast.error(parseApiError(e).message),
  });

  const data = status.data;
  const counts = data?.counts;
  const failed = counts?.FAILED ?? 0;

  return (
    <>
      <PageHeader
        title="Tally Sync"
        description="Sends invoices, credit notes, receipts and refunds from SADMS into TallyPrime automatically, through the agent on your office Tally PC."
        actions={(
          <>
            {failed > 0 && (
              <Button variant="outline" onClick={() => retryFailed.mutate()} disabled={retryFailed.isPending}>
                <RefreshCw /> Retry all that need attention ({formatNumber(failed)})
              </Button>
            )}
            <Button onClick={() => plan.mutate()} disabled={plan.isPending || !data?.settings.syncFromDate}>
              <RefreshCw /> {plan.isPending ? 'Checking…' : 'Check for new documents'}
            </Button>
          </>
        )}
      />

      {status.isError && (
        <Card className="mb-4"><CardContent className="text-sm text-destructive">{parseApiError(status.error).message}</CardContent></Card>
      )}

      {data && <StatusStrip status={data} />}

      <div className="mb-4 grid grid-cols-2 gap-3 lg:grid-cols-4">
        <StatCard label="Waiting to send" value={formatNumber((counts?.PENDING ?? 0) + (counts?.IN_FLIGHT ?? 0))} loading={status.isLoading} />
        <StatCard tone="success" label="In Tally" value={formatNumber(counts?.SYNCED ?? 0)} icon={<CheckCircle2 className="size-5" />} loading={status.isLoading}
          hint={data?.lastSynced ? `Last: ${data.lastSynced.label}, ${ago(data.lastSynced.at)}` : undefined} />
        <StatCard tone={failed > 0 ? 'danger' : 'default'} label="Need attention" value={formatNumber(failed)} icon={<AlertTriangle className="size-5" />} loading={status.isLoading} />
        <StatCard tone="warning" label="Not sent (by rule)" value={formatNumber(counts?.SKIPPED ?? 0)} loading={status.isLoading} />
      </div>

      <JobsCard onChanged={refresh} />

      {data && <SettingsCard settings={data.settings} onSaved={refresh} />}
      {data && <AgentCard agents={data.agents} onChanged={refresh} />}
    </>
  );
}

function StatusStrip({ status }: { status: SyncStatus }) {
  const live = status.agents.filter((a) => a.revokedAt === null);
  const seen = [...live].sort((a, b) => (b.lastSeenAt ?? '').localeCompare(a.lastSeenAt ?? ''))[0];
  const tally = seen?.tally;
  const company = status.settings.companyName;
  const companyOpen = tally?.companies ? tally.companies.some((c) => c.toLowerCase() === company.toLowerCase()) : null;

  const items: { title: string; ok: boolean | null; text: string; icon: React.ReactNode }[] = [
    {
      title: 'Agent on the Tally PC',
      ok: seen ? seen.online : false,
      text: !seen ? 'Not set up yet — create a token below and install the agent.'
        : seen.online ? `Connected · ${seen.agentHost ?? seen.name} · seen ${ago(seen.lastSeenAt)}` : `Not connected · last seen ${ago(seen.lastSeenAt)}`,
      icon: <MonitorSmartphone className="size-4" />,
    },
    {
      title: 'TallyPrime',
      ok: !seen?.online || !tally ? null : tally.reachable && companyOpen !== false,
      text: !seen?.online || !tally ? 'Unknown until the agent connects.'
        : !tally.reachable ? `Not reachable: ${tally.error ?? 'is TallyPrime open?'}`
          : companyOpen === false ? `Running, but "${company}" is not open (open: ${(tally.companies ?? []).join(', ')}).`
            : `${tally.banner ?? 'Running'}${companyOpen ? ` · "${company}" open` : ''}`,
      icon: <Server className="size-4" />,
    },
    {
      title: 'Sync',
      ok: status.settings.enabled,
      text: status.settings.enabled
        ? `On · company "${company}" · documents from ${status.settings.syncFromDate}`
        : 'Off — fill in the settings below and turn it on.',
      icon: <Settings2 className="size-4" />,
    },
  ];

  return (
    <div className="mb-4 grid gap-3 md:grid-cols-3" role="status">
      {items.map((item) => (
        <Card key={item.title}>
          <CardContent className="flex items-start gap-3 py-3">
            <span className={`mt-0.5 ${item.ok === true ? 'text-success' : item.ok === false ? 'text-destructive' : 'text-muted-foreground'}`}>{item.icon}</span>
            <div className="min-w-0">
              <p className="text-sm font-medium">{item.title}</p>
              <p className="text-xs text-muted-foreground">{item.text}</p>
            </div>
          </CardContent>
        </Card>
      ))}
    </div>
  );
}

function JobsCard({ onChanged }: { onChanged: () => Promise<void> }) {
  const [statusFilter, setStatusFilter] = React.useState<JobStatus | ''>('');
  const [group, setGroup] = React.useState<Group | ''>('');
  const [q, setQ] = React.useState('');
  const [page, setPage] = React.useState(1);
  const [selected, setSelected] = React.useState<string | null>(null);

  React.useEffect(() => setPage(1), [statusFilter, group, q]);
  const params: Record<string, unknown> = { page };
  if (statusFilter) params.status = statusFilter;
  if (group) params.type = group;
  if (q.trim()) params.q = q.trim();

  const jobs = useQuery({ queryKey: ['tally-sync-jobs', params], queryFn: () => apiList<Job>('/tally-sync/jobs', params), refetchInterval: 30_000 });

  const act = useMutation({
    mutationFn: ({ job, action, body }: { job: Job; action: 'retry' | 'skip'; body?: unknown }) => apiPost<Job>(`/tally-sync/jobs/${job.id}/${action}`, body),
    onSuccess: async (job) => {
      toast.success(`${job.label}: ${STATUS_LABEL[job.status].toLowerCase()}.`);
      await onChanged();
    },
    onError: (e) => toast.error(parseApiError(e).message),
  });

  const columns: Column<Job>[] = [
    {
      key: 'document', header: 'Document',
      render: (j) => (
        <div className="min-w-0">
          <p className="truncate text-sm font-medium">{j.label}</p>
          <p className="text-xs text-muted-foreground">{TYPE_LABEL[j.type] ?? j.type}{j.voucherNumber && j.type !== 'SALES_INVOICE' && j.type !== 'CREDIT_NOTE' ? ` · ${j.voucherNumber}` : ''}</p>
        </div>
      ),
    },
    { key: 'date', header: 'Date', render: (j) => <span className="whitespace-nowrap text-xs">{j.documentDate ?? '—'}</span> },
    { key: 'amount', header: 'Amount', align: 'right', render: (j) => <span className="tabular-nums">{money(j.amount)}</span> },
    { key: 'status', header: 'Status', render: (j) => <Badge tone={STATUS_TONE[j.status]}>{STATUS_LABEL[j.status]}</Badge> },
    {
      key: 'details', header: 'Details',
      render: (j) => (
        <div className="max-w-md text-xs">
          {j.waitingFor && j.waitingFor.length > 0 && (
            <p className="text-muted-foreground">Waiting for: {j.waitingFor.map((w) => `${w.label}${w.status === 'FAILED' ? ' (needs attention)' : ''}`).join(', ')}</p>
          )}
          {j.statusReason && <p className={j.status === 'FAILED' ? 'text-destructive' : 'text-muted-foreground'}>{j.statusReason}</p>}
          {j.status === 'SYNCED' && j.syncedAt && <p className="text-muted-foreground">{formatDateTime(j.syncedAt)}</p>}
        </div>
      ),
    },
    {
      key: 'actions', header: '',
      render: (j) => (
        <div className="flex flex-wrap justify-end gap-1">
          <Button size="sm" variant="ghost" onClick={() => setSelected(j.id)}>View</Button>
          {(j.status === 'FAILED' || j.status === 'SKIPPED') && (
            <Button size="sm" variant="outline" disabled={act.isPending}
              onClick={() => {
                if (j.status === 'SKIPPED' && !window.confirm(`Send "${j.label}" to Tally anyway?\n\n${j.statusReason ?? ''}`)) return;
                act.mutate({ job: j, action: 'retry' });
              }}
            >
              {j.status === 'SKIPPED' ? 'Send anyway' : 'Retry'}
            </Button>
          )}
          {(j.status === 'FAILED' || j.status === 'PENDING') && (
            <Button size="sm" variant="ghost" disabled={act.isPending}
              onClick={() => {
                const reason = window.prompt(`Mark "${j.label}" as handled outside the agent (it will never be sent). Why?`, 'Entered in Tally by the CA');
                if (reason !== null) act.mutate({ job: j, action: 'skip', body: { reason } });
              }}
            >
              Skip
            </Button>
          )}
        </div>
      ),
    },
  ];

  return (
    <Card className="mb-4">
      <CardHeader>
        <CardTitle>What goes to Tally</CardTitle>
        <CardDescription>
          Every document from the start date, in the order Tally needs (parties, items and ledgers first). Items that need attention show TallyPrime&apos;s own
          message — fix the cause in Tally (or in the settings below), then Retry.
        </CardDescription>
      </CardHeader>
      <CardContent className="flex flex-wrap items-end gap-3">
        <Field label="Status" htmlFor="tally-status" className="w-auto">
          <Select id="tally-status" value={statusFilter} onChange={(e) => setStatusFilter(e.target.value as JobStatus | '')}>
            <option value="">All</option>
            <option value="FAILED">Needs attention</option>
            <option value="PENDING">Waiting</option>
            <option value="SYNCED">In Tally</option>
            <option value="SKIPPED">Not sent</option>
          </Select>
        </Field>
        <Field label="Type" htmlFor="tally-type" className="w-auto">
          <Select id="tally-type" value={group} onChange={(e) => setGroup(e.target.value as Group | '')}>
            {GROUPS.map((g) => <option key={g.value} value={g.value}>{g.label}</option>)}
          </Select>
        </Field>
        <Field label="Search" htmlFor="tally-q" className="min-w-[200px]">
          <Input id="tally-q" placeholder="Invoice number, party, item…" value={q} onChange={(e) => setQ(e.target.value)} />
        </Field>
      </CardContent>
      <DataTable
        columns={columns}
        rows={jobs.data?.data ?? []}
        rowKey={(j) => j.id}
        loading={jobs.isLoading}
        error={jobs.isError ? parseApiError(jobs.error).message : null}
        empty={<EmptyState title="Nothing here yet." description="Set the start date and turn sync on; new documents appear here as the agent collects them." />}
      />
      {jobs.data && (
        <Pagination page={jobs.data.meta.page} perPage={jobs.data.meta.perPage} total={jobs.data.meta.total} totalPages={jobs.data.meta.totalPages} onPageChange={setPage} />
      )}
      {selected && <JobDetailPanel id={selected} onClose={() => setSelected(null)} onChanged={onChanged} />}
    </Card>
  );
}

function JobDetailPanel({ id, onClose, onChanged }: { id: string; onClose: () => void; onChanged: () => Promise<void> }) {
  const detail = useQuery({ queryKey: ['tally-sync-job', id], queryFn: () => apiGet<JobDetail>(`/tally-sync/jobs/${id}`) });
  const [name, setName] = React.useState('');
  React.useEffect(() => setName(detail.data?.tallyName ?? ''), [detail.data?.tallyName]);

  const rename = useMutation({
    mutationFn: () => apiPatch<JobDetail>(`/tally-sync/jobs/${id}/tally-name`, { name }),
    onSuccess: async (job) => {
      toast.success(`Now uses "${job.tallyName}" in Tally.`);
      await onChanged();
    },
    onError: (e) => toast.error(parseApiError(e).message),
  });

  const j = detail.data;
  const xml = j?.request ?? j?.preview;

  return (
    <CardContent className="border-t pt-4" aria-label="Item details">
      <div className="mb-3 flex items-start justify-between gap-3">
        <div>
          <p className="font-medium">{j?.label ?? 'Loading…'}</p>
          {j && <p className="text-xs text-muted-foreground">{TYPE_LABEL[j.type] ?? j.type} · {STATUS_LABEL[j.status]} · {j.attempts} attempt(s){j.tallyResult ? ` · Tally: ${j.tallyResult}` : ''}</p>}
        </div>
        <Button size="sm" variant="ghost" onClick={onClose} aria-label="Close details"><X /></Button>
      </div>
      {detail.isError && <p className="text-sm text-destructive">{parseApiError(detail.error).message}</p>}
      {j && (
        <div className="flex flex-col gap-3 text-sm">
          {j.statusReason && <p className={j.status === 'FAILED' ? 'text-destructive' : 'text-muted-foreground'}>{j.statusReason}</p>}
          {(j.type === 'PARTY' || j.type === 'STOCK_ITEM') && (
            <div className="flex flex-wrap items-end gap-2">
              <Field label="Name in Tally" htmlFor="tally-name" hint="Change it to use a ledger or item the CA already keeps under another name." className="min-w-[260px]">
                <Input id="tally-name" value={name} onChange={(e) => setName(e.target.value)} />
              </Field>
              <Button size="sm" variant="outline" disabled={rename.isPending || name.trim() === '' || name === j.tallyName} onClick={() => rename.mutate()}>Save name</Button>
            </div>
          )}
          {j.dependsOn.length > 0 && (
            <div>
              <p className="mb-1 text-xs font-medium">Needs in Tally first</p>
              <ul className="text-xs text-muted-foreground">
                {j.dependsOn.map((d) => <li key={d.id}>{TYPE_LABEL[d.type] ?? d.type}: {d.label} — {STATUS_LABEL[d.status]}</li>)}
              </ul>
            </div>
          )}
          {j.previewError && <p className="text-destructive">{j.previewError}</p>}
          {xml && (
            <details>
              <summary className="cursor-pointer text-xs font-medium">{j.request ? 'XML sent to TallyPrime' : 'XML that will be sent'}</summary>
              <pre className="mt-2 max-h-80 overflow-auto rounded-md bg-muted p-3 text-[11px] leading-snug">{xml}</pre>
            </details>
          )}
          {j.response && (
            <details>
              <summary className="cursor-pointer text-xs font-medium">TallyPrime&apos;s answer</summary>
              <pre className="mt-2 max-h-60 overflow-auto rounded-md bg-muted p-3 text-[11px] leading-snug">{j.response}</pre>
            </details>
          )}
        </div>
      )}
    </CardContent>
  );
}

const TEXT_FIELDS: { key: keyof Settings; label: string; hint?: string; optional?: boolean }[] = [
  { key: 'salesVoucherType', label: 'Sales voucher type' },
  { key: 'creditNoteVoucherType', label: 'Credit note voucher type' },
  { key: 'receiptVoucherType', label: 'Receipt voucher type' },
  { key: 'paymentVoucherType', label: 'Payment voucher type (refunds)' },
  { key: 'partyGroup', label: 'Group for new parties' },
  { key: 'stockGroup', label: 'Group for new stock items', optional: true, hint: 'Empty = Primary.' },
  { key: 'salesLedger', label: 'Sales ledger', hint: 'Use {rate} for one ledger per GST rate, e.g. "Sales @ {rate}%".' },
  { key: 'salesReturnLedger', label: 'Sales return ledger (credit notes)', optional: true, hint: 'Empty = the sales ledger.' },
  { key: 'cgstLedger', label: 'CGST ledger' },
  { key: 'sgstLedger', label: 'SGST ledger' },
  { key: 'igstLedger', label: 'IGST ledger' },
  { key: 'cessLedger', label: 'Cess ledger' },
  { key: 'roundOffLedger', label: 'Round-off ledger' },
  { key: 'cashLedger', label: 'Cash ledger' },
  { key: 'bankLedger', label: 'Bank ledger' },
  { key: 'upiLedger', label: 'UPI ledger', optional: true, hint: 'Empty = the bank ledger.' },
  { key: 'chequeLedger', label: 'Cheque ledger', optional: true, hint: 'Empty = the bank ledger.' },
  { key: 'bankTransferLedger', label: 'Bank transfer ledger', optional: true, hint: 'Empty = the bank ledger.' },
];

const SWITCHES: { key: keyof Settings; label: string }[] = [
  { key: 'syncReceipts', label: 'Send receipts (cash, UPI, cheque, bank transfer)' },
  { key: 'syncCreditNotes', label: 'Send credit notes' },
  { key: 'syncRefunds', label: 'Send refunds (as Payment vouchers)' },
  { key: 'createMasters', label: 'Create missing parties, stock items, units and ledgers in Tally (existing ones are never changed)' },
  { key: 'itemGstDetails', label: 'Put HSN and GST rate on stock items SADMS creates' },
  { key: 'skipCaExported', label: 'Do not send invoices already given to the CA in an Excel export' },
];

function SettingsCard({ settings, onSaved }: { settings: Settings; onSaved: () => Promise<void> }) {
  const [form, setForm] = React.useState<Settings>(settings);
  const [errors, setErrors] = React.useState<Record<string, string[]>>({});
  React.useEffect(() => setForm(settings), [settings]);
  const set = <K extends keyof Settings>(key: K, value: Settings[K]) => setForm((f) => ({ ...f, [key]: value }));

  const save = useMutation({
    mutationFn: () => apiPatch<Settings>('/tally-sync/settings', form),
    onSuccess: async () => {
      setErrors({});
      toast.success('Tally sync settings saved.');
      await onSaved();
    },
    onError: (e) => {
      const parsed = parseApiError(e);
      setErrors(parsed.details ?? {});
      toast.error(parsed.message);
    },
  });

  return (
    <Card className="mb-4">
      <CardHeader>
        <CardTitle>Settings</CardTitle>
        <CardDescription>
          Names must match the CA&apos;s Tally company exactly. Choose a start date after the last invoice the CA already has in Tally, so nothing is posted twice.
        </CardDescription>
      </CardHeader>
      <CardContent className="flex flex-col gap-4">
        <label className="flex items-center gap-2 text-sm font-medium">
          <input type="checkbox" checked={form.enabled} onChange={(e) => set('enabled', e.target.checked)} />
          Tally sync is on
        </label>
        {errors.enabled && <p className="text-xs text-destructive">{errors.enabled[0]}</p>}
        <div className="grid gap-3 md:grid-cols-3">
          <Field label="Tally company name" htmlFor="companyName" error={errors.companyName?.[0]} hint="Exactly as shown in TallyPrime." required>
            <Input id="companyName" value={form.companyName} onChange={(e) => set('companyName', e.target.value)} />
          </Field>
          <Field label="Send documents dated from" htmlFor="syncFromDate" error={errors.syncFromDate?.[0]} required>
            <Input id="syncFromDate" type="date" value={form.syncFromDate ?? ''} onChange={(e) => set('syncFromDate', e.target.value || null)} />
          </Field>
          <Field label="Invoices in Tally as" htmlFor="invoiceMode" error={errors.invoiceMode?.[0]}>
            <Select id="invoiceMode" value={form.invoiceMode} onChange={(e) => set('invoiceMode', e.target.value as Settings['invoiceMode'])}>
              <option value="ITEM">Item invoices (with stock items)</option>
              <option value="ACCOUNTING">Accounting invoices (ledgers only)</option>
            </Select>
          </Field>
        </div>
        <div className="grid gap-2 md:grid-cols-2">
          {SWITCHES.map((s) => (
            <label key={s.key} className="flex items-start gap-2 text-sm">
              <input type="checkbox" className="mt-1" checked={form[s.key] as boolean} onChange={(e) => set(s.key, e.target.checked as never)} />
              <span>{s.label}</span>
            </label>
          ))}
        </div>
        <div className="grid gap-3 md:grid-cols-3">
          {TEXT_FIELDS.map((f) => (
            <Field key={f.key} label={f.label} htmlFor={f.key} error={errors[f.key]?.[0]} hint={f.hint} required={!f.optional}>
              <Input id={f.key} value={form[f.key] as string} onChange={(e) => set(f.key, e.target.value as never)} />
            </Field>
          ))}
        </div>
        <div>
          <Button onClick={() => save.mutate()} disabled={save.isPending}>{save.isPending ? 'Saving…' : 'Save settings'}</Button>
        </div>
      </CardContent>
    </Card>
  );
}

function AgentCard({ agents, onChanged }: { agents: Agent[]; onChanged: () => Promise<void> }) {
  const [name, setName] = React.useState('Office Tally PC');
  const [created, setCreated] = React.useState<{ token: string; agent: Agent } | null>(null);
  const apiUrl = String(import.meta.env.VITE_API_URL ?? '');

  const create = useMutation({
    mutationFn: () => apiPost<{ token: string; agent: Agent }>('/tally-sync/agent-tokens', { name }),
    onSuccess: async (r) => {
      setCreated(r);
      await onChanged();
    },
    onError: (e) => toast.error(parseApiError(e).message),
  });
  const revoke = useMutation({
    mutationFn: (id: string) => apiPost<Agent>(`/tally-sync/agent-tokens/${id}/revoke`),
    onSuccess: async (a) => {
      toast.success(`Token "${a.name}" revoked — that agent is refused from its next request.`);
      await onChanged();
    },
    onError: (e) => toast.error(parseApiError(e).message),
  });

  const configText = created ? JSON.stringify({ sadmsUrl: apiUrl, agentToken: created.token, tallyUrl: 'http://localhost:9000' }, null, 2) : '';
  const copy = async (text: string) => {
    try {
      await navigator.clipboard.writeText(text);
      toast.success('Copied.');
    } catch {
      toast.error('Copy failed — select the text and copy it by hand.');
    }
  };

  return (
    <Card>
      <CardHeader>
        <CardTitle className="flex items-center gap-2"><KeyRound className="size-4" /> Agent on the Tally PC</CardTitle>
        <CardDescription>The agent runs on the PC where TallyPrime is open and reaches SADMS over the internet with its own token.</CardDescription>
      </CardHeader>
      <CardContent className="flex flex-col gap-4 text-sm">
        <ol className="list-decimal space-y-1 pl-5 text-muted-foreground">
          <li>On the Tally PC, install Node.js (LTS) from nodejs.org.</li>
          <li>Copy the <span className="font-mono">tools/tally-agent</span> folder there, e.g. to <span className="font-mono">C:\SADMS-Tally-Agent</span>.</li>
          <li>Create a token below and save the config it shows as <span className="font-mono">config.json</span> in that folder.</li>
          <li>In TallyPrime, press F1 (Help) &gt; Settings &gt; Connectivity &gt; Client/Server configuration: set TallyPrime acts as <em>Both</em> (or Server), port 9000. Keep the company open.</li>
          <li>Double-click <span className="font-mono">check-setup.cmd</span>, then <span className="font-mono">install-autostart.cmd</span>.</li>
        </ol>

        <div className="flex flex-wrap items-end gap-2">
          <Field label="Name of the PC" htmlFor="agentName" className="min-w-[220px]">
            <Input id="agentName" value={name} onChange={(e) => setName(e.target.value)} />
          </Field>
          <Button onClick={() => create.mutate()} disabled={create.isPending || name.trim() === ''}><KeyRound /> Create agent token</Button>
        </div>

        {created && (
          <div className="rounded-lg border border-warning/40 bg-warning/10 p-3" role="alert">
            <p className="mb-2 font-medium">Copy this now — the token is shown only once.</p>
            <p className="mb-1 text-xs">Save as <span className="font-mono">config.json</span> in the agent folder:</p>
            <pre className="mb-2 overflow-auto rounded-md bg-card p-3 text-xs">{configText}</pre>
            <div className="flex flex-wrap gap-2">
              <Button size="sm" variant="outline" onClick={() => void copy(configText)}><Copy /> Copy config.json</Button>
              <Button size="sm" variant="ghost" onClick={() => setCreated(null)}>I have saved it</Button>
            </div>
          </div>
        )}

        {agents.length > 0 && (
          <table className="w-full text-xs">
            <thead>
              <tr className="border-b text-left text-muted-foreground">
                <th className="py-1 pr-2">PC</th><th className="py-1 pr-2">Token</th><th className="py-1 pr-2">Last seen</th><th className="py-1 pr-2">Agent</th><th className="py-1" />
              </tr>
            </thead>
            <tbody>
              {agents.map((a) => (
                <tr key={a.id} className="border-b align-top last:border-0">
                  <td className="py-1.5 pr-2">
                    <p className="font-medium">{a.name}</p>
                    {a.agentHost && <p className="text-muted-foreground">{a.agentHost}</p>}
                  </td>
                  <td className="py-1.5 pr-2 font-mono">{a.tokenHint}</td>
                  <td className="py-1.5 pr-2">
                    {a.revokedAt ? <Badge tone="neutral">Revoked</Badge> : <Badge tone={a.online ? 'success' : 'warning'}>{a.online ? 'Connected' : 'Not connected'}</Badge>}
                    <p className="mt-1 text-muted-foreground">{ago(a.lastSeenAt)}</p>
                  </td>
                  <td className="py-1.5 pr-2 text-muted-foreground">{a.agentVersion ? `v${a.agentVersion}` : '—'}</td>
                  <td className="py-1.5 text-right">
                    {!a.revokedAt && (
                      <Button size="sm" variant="ghost" disabled={revoke.isPending}
                        onClick={() => { if (window.confirm(`Revoke the token for "${a.name}"? That agent stops working at once.`)) revoke.mutate(a.id); }}>
                        Revoke
                      </Button>
                    )}
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        )}

        <div className="rounded-lg border p-3">
          <p className="mb-1 font-medium">Before going live: test in a scratch Tally company</p>
          <p className="mb-2 text-xs text-muted-foreground">
            Download what is waiting as Tally import files and import them in a copy of the company (Import &gt; Masters, then Import &gt; Transactions).
            Downloading changes nothing here.
          </p>
          <div className="flex flex-wrap gap-2">
            {(['masters', 'vouchers'] as const).map((kind) => (
              <Button key={kind} size="sm" variant="outline"
                onClick={() => void downloadTestFile(kind).catch((e: unknown) => toast.error(e instanceof Error ? e.message : 'Download failed.'))}>
                <Download /> {kind === 'masters' ? 'Parties, items & ledgers (XML)' : 'Vouchers (XML)'}
              </Button>
            ))}
          </div>
        </div>
      </CardContent>
    </Card>
  );
}
