import { formatNumber } from '@sfa/shared';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { AlertTriangle, CheckCircle2, Download, FileSpreadsheet, History, ListChecks } from 'lucide-react';
import * as React from 'react';
import { toast } from 'sonner';
import {
  Badge, Button, Card, CardContent, CardDescription, CardHeader, CardTitle, Column, DataTable, EmptyState, Field, Input,
  PageHeader, Select, StatCard,
} from '@/components/ui';
import { useOptions } from '@/hooks/useOptions';
import { apiGet, apiPost, getAccessToken, parseApiError } from '@/lib/api';

/**
 * CA / Tally Export — invoice-line Excel for the CA's Tally sales import (CaSalesExportController.php).
 *
 * The column layout (profile ca-sales-v5: the CA's 44-column SALES IMPORT template) lives server-side in
 * CaSalesExportProfile.php — the same definition the workbook writer uses; this screen only shows it. Validation messages and batch metadata stay here, never inside the workbook.
 * "File generated" and "CA confirmed imported" are separate states — downloading never implies an import.
 */

interface ProfileColumn {
  original: number;
  header: string;
  key: string;
  type: 'text' | 'number' | 'date' | 'code' | 'blank';
  letter: string;
  source: string;
}

interface Profile {
  version: string;
  sheetName: string;
  invoiceLevelValues: string;
  columns: ProfileColumn[];
  openDecisions: { key: string; title: string; detail: string }[];
}

interface Issue {
  invoiceId: string;
  invoiceNumber: string;
  severity: 'error' | 'warning';
  code: string;
  message: string;
}

interface Excluded {
  invoiceId: string;
  invoiceNumber: string;
  code: string;
  reason: string;
}

interface Overlap {
  invoiceId: string;
  invoiceNumber: string;
  batchId: string;
  batchNumber: number;
  importStatus: ImportStatus;
  generatedAt: string;
}

type ImportStatus = 'GENERATED' | 'CA_CONFIRMED_IMPORTED';

/** An invoice the Tally agent already posted into Tally (IN_TALLY) or has queued to post (QUEUED). */
interface TallyAgentInvoice {
  invoiceId: string;
  invoiceNumber: string;
  state: 'IN_TALLY' | 'QUEUED';
  at: string | null;
}

interface PreviewResponse {
  profile: Profile;
  summary: {
    invoiceCount: number;
    lineCount: number;
    excludedCount: number;
    errorCount: number;
    warningCount: number;
    blockedInvoiceCount: number;
    totals: { totalInvoiceValue: string; taxable: string; cgst: string; sgst: string; igst: string; roundOff: string };
  };
  rows: Record<string, string | null>[];
  rowsTruncated: boolean;
  issues: Issue[];
  excluded: Excluded[];
  overlaps: Overlap[];
  /** Absent from a backend older than the Tally agent — then there is nothing to warn about. */
  tallyAgent?: TallyAgentInvoice[];
  notices: { key: string; message: string }[];
}

export interface ExportBatch {
  id: string;
  batchNumber: number;
  batchLabel: string;
  from: string;
  to: string;
  retailerName: string | null;
  invoiceCount: number;
  lineCount: number;
  totalInvoiceValue: string;
  fileName: string;
  fileSha256: string;
  excluded: Excluded[];
  overlapCount: number;
  tallyAgentCount?: number;
  generatedAt: string;
  generatedBy: string | null;
  importStatus: ImportStatus;
  caConfirmedAt: string | null;
  caConfirmedBy: string | null;
  caConfirmationNote: string | null;
}

/** IST calendar date — same reasoning as VehiclePlanSummaryPage.tsx: invoice dates are India business dates. */
function istDateString(): string {
  return new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Kolkata' }).format(new Date());
}

function formatDateTime(value: string | null): string {
  if (!value) return '—';

  // Stored UTC without a zone suffix.
  return new Date(`${value.replace(' ', 'T')}Z`).toLocaleString('en-IN', {
    day: '2-digit', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit', timeZone: 'Asia/Kolkata',
  });
}

function money(value: string | number): string {
  return `₹${formatNumber(Number(value), 2)}`;
}

/** Same authenticated-fetch-to-blob approach as VehiclePlanSummaryPage.tsx — the access token lives in memory. */
async function downloadBatch(batch: Pick<ExportBatch, 'id' | 'fileName'>): Promise<void> {
  const response = await fetch(`${import.meta.env.VITE_API_URL}/ca-export/sales/batches/${batch.id}/download.xlsx`, {
    headers: { Authorization: `Bearer ${getAccessToken() ?? ''}` },
    credentials: 'include',
  });
  if (!response.ok) {
    const body = await response.json().catch(() => null);
    throw new Error(body?.error?.message ?? 'Could not download the Excel file.');
  }
  const blob = await response.blob();
  const objectUrl = URL.createObjectURL(blob);
  const link = document.createElement('a');
  link.href = objectUrl;
  link.download = batch.fileName;
  link.click();
  URL.revokeObjectURL(objectUrl);
}

const STATUS_LABEL: Record<ImportStatus, string> = {
  GENERATED: 'File generated',
  CA_CONFIRMED_IMPORTED: 'CA confirmed imported',
};

export function CaTallyExportPage() {
  const today = istDateString();
  const [from, setFrom] = React.useState(`${today.slice(0, 8)}01`);
  const [to, setTo] = React.useState(today);
  const [retailerId, setRetailerId] = React.useState('');
  const [excludeBlocked, setExcludeBlocked] = React.useState(false);
  const [acknowledgeOverlap, setAcknowledgeOverlap] = React.useState(false);
  const [acknowledgeTallyAgent, setAcknowledgeTallyAgent] = React.useState(false);
  const [showMapping, setShowMapping] = React.useState(false);

  const retailers = useOptions('/retailers');
  const queryClient = useQueryClient();

  const filters: Record<string, string> = { from, to };
  if (retailerId) filters.retailerId = retailerId;

  const preview = useQuery({
    queryKey: ['ca-export-preview', filters],
    queryFn: () => apiGet<PreviewResponse>('/ca-export/sales/preview', filters),
    enabled: from !== '' && to !== '',
  });

  const history = useQuery({
    queryKey: ['ca-export-batches'],
    queryFn: () => apiGet<ExportBatch[]>('/ca-export/sales/batches'),
  });

  // A changed selection must be re-acknowledged.
  React.useEffect(() => {
    setExcludeBlocked(false);
    setAcknowledgeOverlap(false);
    setAcknowledgeTallyAgent(false);
  }, [from, to, retailerId]);

  const generate = useMutation({
    mutationFn: () => apiPost<ExportBatch>('/ca-export/sales/batches', { ...filters, excludeBlocked, acknowledgeOverlap, acknowledgeTallyAgent }),
    onSuccess: async (batch) => {
      toast.success(`Batch ${batch.batchLabel} generated — ${batch.invoiceCount} invoices.`);
      await queryClient.invalidateQueries({ queryKey: ['ca-export-batches'] });
      await queryClient.invalidateQueries({ queryKey: ['ca-export-preview'] });
      try {
        await downloadBatch(batch);
      } catch (error) {
        toast.error(error instanceof Error ? error.message : 'Could not download the Excel file.');
      }
    },
    onError: async (error) => {
      toast.error(parseApiError(error).message);
      // The Tally agent keeps posting while this page is open: refresh, so a newly posted invoice gets its warning.
      await queryClient.invalidateQueries({ queryKey: ['ca-export-preview'] });
    },
  });

  const confirmImport = useMutation({
    mutationFn: ({ id, note }: { id: string; note: string }) => apiPost<ExportBatch>(`/ca-export/sales/batches/${id}/confirm-import`, { note }),
    onSuccess: async (batch) => {
      toast.success(`Batch ${batch.batchLabel} marked as imported by the CA.`);
      await queryClient.invalidateQueries({ queryKey: ['ca-export-batches'] });
      await queryClient.invalidateQueries({ queryKey: ['ca-export-preview'] });
    },
    onError: (error) => toast.error(parseApiError(error).message),
  });

  const data = preview.data;
  const summary = data?.summary;
  const blocked = summary?.blockedInvoiceCount ?? 0;
  const overlapInvoices = new Set((data?.overlaps ?? []).map((o) => o.invoiceId)).size;
  const inTally = data?.tallyAgent ?? [];
  const exportable = (summary?.invoiceCount ?? 0) - (excludeBlocked ? blocked : 0);
  const canGenerate = !!data && exportable > 0 && (blocked === 0 || excludeBlocked) && (overlapInvoices === 0 || acknowledgeOverlap)
    && (inTally.length === 0 || acknowledgeTallyAgent);

  const issueColumns: Column<Issue>[] = [
    { key: 'invoice', header: 'Invoice No', render: (i) => <span className="font-mono text-xs">{i.invoiceNumber}</span> },
    {
      key: 'severity', header: 'Type',
      render: (i) => <Badge tone={i.severity === 'error' ? 'danger' : 'warning'}>{i.severity === 'error' ? 'Error' : 'Warning'}</Badge>,
    },
    { key: 'reason', header: 'Reason', render: (i) => <span className="text-sm">{i.message}</span> },
  ];

  const historyColumns: Column<ExportBatch>[] = [
    { key: 'batch', header: 'Batch', render: (b) => <span className="font-mono text-xs font-medium">{b.batchLabel}</span> },
    {
      key: 'range', header: 'Invoice dates',
      render: (b) => (
        <div className="min-w-0 text-xs">
          <p>{b.from} → {b.to}</p>
          {b.retailerName && <p className="truncate text-muted-foreground">{b.retailerName}</p>}
        </div>
      ),
    },
    { key: 'invoices', header: 'Invoices', align: 'right', render: (b) => formatNumber(b.invoiceCount) },
    { key: 'lines', header: 'Lines', align: 'right', render: (b) => formatNumber(b.lineCount) },
    { key: 'value', header: 'Total value', align: 'right', render: (b) => money(b.totalInvoiceValue) },
    {
      key: 'generated', header: 'Generated',
      render: (b) => (
        <div className="text-xs">
          <p>{formatDateTime(b.generatedAt)}</p>
          <p className="text-muted-foreground">{b.generatedBy ?? '—'}</p>
          {b.overlapCount > 0 && <p className="text-warning">{b.overlapCount} invoice(s) also in an earlier batch</p>}
          {(b.tallyAgentCount ?? 0) > 0 && <p className="text-warning">{b.tallyAgentCount} invoice(s) already in Tally via the Tally agent</p>}
          {b.excluded.length > 0 && <p className="text-muted-foreground">{b.excluded.length} left out</p>}
        </div>
      ),
    },
    {
      key: 'status', header: 'Status',
      render: (b) => (
        <div className="text-xs">
          <Badge tone={b.importStatus === 'CA_CONFIRMED_IMPORTED' ? 'success' : 'neutral'}>{STATUS_LABEL[b.importStatus]}</Badge>
          {b.caConfirmedAt && <p className="mt-1 text-muted-foreground">{formatDateTime(b.caConfirmedAt)} · {b.caConfirmedBy ?? '—'}</p>}
          {b.caConfirmationNote && <p className="text-muted-foreground">{b.caConfirmationNote}</p>}
        </div>
      ),
    },
    {
      key: 'actions', header: '',
      render: (b) => (
        <div className="flex flex-wrap gap-2">
          <Button
            size="sm" variant="outline"
            onClick={() => void downloadBatch(b).catch((e: unknown) => toast.error(e instanceof Error ? e.message : 'Download failed.'))}
          >
            <Download /> Original file
          </Button>
          {b.importStatus === 'GENERATED' && (
            <Button
              size="sm" variant="outline" disabled={confirmImport.isPending}
              onClick={() => {
                const note = window.prompt(`Only mark ${b.batchLabel} once the CA has confirmed it was imported into Tally. Optional note:`, '');
                if (note !== null) confirmImport.mutate({ id: b.id, note });
              }}
            >
              <CheckCircle2 /> Mark CA imported
            </Button>
          )}
        </div>
      ),
    },
  ];

  return (
    <>
      <PageHeader
        title="CA / Tally Export"
        description="Issued invoices as an Excel sheet in the CA's selected Tally import columns — one row per invoice item."
      />

      <div className="mb-4 flex items-start gap-3 rounded-lg border border-warning/40 bg-warning/10 p-3 text-sm" role="note">
        <AlertTriangle className="mt-0.5 size-4 shrink-0 text-warning" />
        <p>
          Laid out like the CA&apos;s SALES IMPORT template (44 columns A–AR, headers in row 1; a column with no recorded SADMS value stays blank), not yet tested in the CA&apos;s
          Tally importer. Treat each file as unconfirmed until the CA
          reports a successful test import.
        </p>
      </div>

      <Card className="mb-4">
        <CardContent className="flex flex-wrap items-end gap-3">
          <Field label="Invoice date from" htmlFor="from" className="w-auto">
            <Input id="from" type="date" value={from} onChange={(e) => setFrom(e.target.value)} />
          </Field>
          <Field label="Invoice date to" htmlFor="to" className="w-auto">
            <Input id="to" type="date" value={to} onChange={(e) => setTo(e.target.value)} />
          </Field>
          <Field label="Retailer (optional)" htmlFor="retailerId" className="min-w-[200px]">
            <Select id="retailerId" value={retailerId} onChange={(e) => setRetailerId(e.target.value)}>
              <option value="">All retailers</option>
              {retailers.asSelect().map((o) => (
                <option key={o.value} value={o.value}>{o.label}</option>
              ))}
            </Select>
          </Field>
        </CardContent>
      </Card>

      {preview.isError && (
        <Card className="mb-4"><CardContent className="text-sm text-destructive">{parseApiError(preview.error).message}</CardContent></Card>
      )}

      <div className="mb-4 grid grid-cols-2 gap-3 lg:grid-cols-4">
        <StatCard tone="primary" label="Invoices" value={formatNumber(summary?.invoiceCount ?? 0)} icon={<FileSpreadsheet className="size-5" />} loading={preview.isLoading} />
        <StatCard tone="default" label="Item rows" value={formatNumber(summary?.lineCount ?? 0)} icon={<ListChecks className="size-5" />} loading={preview.isLoading} />
        <StatCard tone="default" label="Total invoice value" value={money(summary?.totals.totalInvoiceValue ?? 0)} loading={preview.isLoading} />
        <StatCard
          tone={(summary?.errorCount ?? 0) > 0 ? 'danger' : 'default'}
          label="Errors / warnings"
          value={`${formatNumber(summary?.errorCount ?? 0)} / ${formatNumber(summary?.warningCount ?? 0)}`}
          icon={<AlertTriangle className="size-5" />}
          loading={preview.isLoading}
        />
      </div>

      {data && (
        <Card className="mb-4">
          <CardHeader>
            <CardTitle>Generate Excel</CardTitle>
            <CardDescription>
              Every invoice is exported at its full issued value, whether unpaid, partly paid or paid. Credit notes, receipts and pending
              cheques are not part of this file. Cancelled invoices are left out.
            </CardDescription>
          </CardHeader>
          <CardContent className="flex flex-col gap-3">
            <ul className="list-disc space-y-1 pl-5 text-xs text-muted-foreground">
              {data.notices.map((n) => <li key={n.key}>{n.message}</li>)}
            </ul>

            {blocked > 0 && (
              <label className="flex items-start gap-2 text-sm">
                <input type="checkbox" className="mt-1" checked={excludeBlocked} onChange={(e) => setExcludeBlocked(e.target.checked)} />
                <span>
                  <strong>{blocked} invoice(s) have errors</strong> (listed below). Leave them out of this file — they will be recorded as
                  left out in the batch history.
                </span>
              </label>
            )}

            {overlapInvoices > 0 && (
              <div className="rounded-lg border border-warning/40 bg-warning/10 p-3 text-sm">
                <p className="font-medium">{overlapInvoices} invoice(s) were already included in an earlier export:</p>
                <ul className="my-2 max-h-32 overflow-auto text-xs">
                  {data.overlaps.map((o) => (
                    <li key={`${o.invoiceId}-${o.batchId}`}>
                      <span className="font-mono">{o.invoiceNumber}</span> — batch B{String(o.batchNumber).padStart(4, '0')} ({STATUS_LABEL[o.importStatus]})
                    </li>
                  ))}
                </ul>
                <label className="flex items-start gap-2">
                  <input type="checkbox" className="mt-1" checked={acknowledgeOverlap} onChange={(e) => setAcknowledgeOverlap(e.target.checked)} />
                  <span>I understand these invoices will be in this file again. Downloading does not stop them being imported into Tally twice.</span>
                </label>
              </div>
            )}

            {inTally.length > 0 && (
              <div className="rounded-lg border border-destructive/40 bg-destructive/5 p-3 text-sm" role="alert">
                <p className="font-medium">{inTally.length} invoice(s) are already in Tally through the Tally agent, or queued for it:</p>
                <ul className="my-2 max-h-32 overflow-auto text-xs">
                  {inTally.map((t) => (
                    <li key={t.invoiceId}>
                      <span className="font-mono">{t.invoiceNumber}</span> —{' '}
                      {t.state === 'IN_TALLY'
                        ? `posted to Tally by the agent on ${formatDateTime(t.at)}`
                        : 'queued for the Tally agent, which will post it unless it is skipped on the Tally Sync screen'}
                    </li>
                  ))}
                </ul>
                <label className="flex items-start gap-2">
                  <input type="checkbox" className="mt-1" checked={acknowledgeTallyAgent} onChange={(e) => setAcknowledgeTallyAgent(e.target.checked)} />
                  <span>
                    I understand these invoices will also be in this file. The CA must not import them from it, or Tally will have them twice.
                  </span>
                </label>
              </div>
            )}

            <div>
              <Button onClick={() => generate.mutate()} disabled={!canGenerate || generate.isPending}>
                <Download /> {generate.isPending ? 'Preparing…' : `Generate & download Excel (${formatNumber(Math.max(exportable, 0))} invoices)`}
              </Button>
            </div>
          </CardContent>
        </Card>
      )}

      {data && (data.issues.length > 0 || data.excluded.length > 0) && (
        <Card className="mb-4">
          <CardHeader>
            <CardTitle>Validation</CardTitle>
            <CardDescription>Errors stop an invoice from being exported. Warnings are exported as stored but need checking.</CardDescription>
          </CardHeader>
          {data.excluded.length > 0 && (
            <CardContent className="text-sm">
              <p className="mb-1 font-medium">Left out automatically</p>
              <ul className="text-xs text-muted-foreground">
                {data.excluded.map((e) => (
                  <li key={e.invoiceId}><span className="font-mono">{e.invoiceNumber}</span> — {e.reason}</li>
                ))}
              </ul>
            </CardContent>
          )}
          <DataTable
            columns={issueColumns}
            rows={[...data.issues].sort((a, b) => (a.severity === b.severity ? 0 : a.severity === 'error' ? -1 : 1))}
            rowKey={(i) => `${i.invoiceId}-${i.code}`}
          />
        </Card>
      )}

      <Card className="mb-4">
        <CardHeader>
          <CardTitle>Preview — {data ? `${data.profile.columns.length} columns` : 'export columns'}</CardTitle>
          <CardDescription>
            Exactly the columns and rows in the file{data?.rowsTruncated ? ` (first ${data.rows.length} rows shown; the file has all ${summary?.lineCount})` : ''}.
          </CardDescription>
        </CardHeader>
        {data && data.rows.length > 0 ? (
          <div className="overflow-x-auto">
            <table className="w-full text-xs">
              <thead>
                <tr className="border-b bg-muted/50">
                  {data.profile.columns.map((c) => (
                    <th key={c.key} className="whitespace-nowrap px-2 py-1.5 text-left font-medium">
                      <span className="text-muted-foreground">{c.letter}{c.header !== '' && ' · '}</span>{c.header}
                    </th>
                  ))}
                </tr>
              </thead>
              <tbody>
                {data.rows.map((row, idx) => (
                  <tr key={idx} className="border-b last:border-0">
                    {data.profile.columns.map((c) => (
                      <td key={c.key} className={`whitespace-nowrap px-2 py-1 ${c.type === 'number' || c.type === 'date' ? 'text-right tabular-nums' : ''}`}>
                        {row[c.key] ?? ''}
                      </td>
                    ))}
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        ) : (
          <CardContent>
            <EmptyState title={preview.isLoading ? 'Loading…' : 'No issued invoices in this range.'} description="Try a wider date range or clear the retailer." />
          </CardContent>
        )}
      </Card>

      {data && (
        <Card className="mb-4">
          <CardHeader>
            <CardTitle>Column mapping and pending confirmation</CardTitle>
            <CardDescription>Profile {data.profile.version} · sheet “{data.profile.sheetName}”</CardDescription>
          </CardHeader>
          <CardContent className="flex flex-col gap-3 text-sm">
            <ul className="space-y-1">
              {data.profile.openDecisions.map((d) => (
                <li key={d.key}><strong>{d.title}.</strong> <span className="text-muted-foreground">{d.detail}</span></li>
              ))}
            </ul>
            <div>
              <Button size="sm" variant="outline" onClick={() => setShowMapping((v) => !v)}>
                {showMapping ? 'Hide column sources' : 'Show column sources'}
              </Button>
            </div>
            {showMapping && (
              <table className="w-full text-xs">
                <thead>
                  <tr className="border-b text-left">
                    <th className="py-1 pr-2">Col</th><th className="py-1 pr-2">Template #</th><th className="py-1 pr-2">Header</th><th className="py-1">Filled from</th>
                  </tr>
                </thead>
                <tbody>
                  {data.profile.columns.map((c) => (
                    <tr key={c.key} className="border-b last:border-0 align-top">
                      <td className="py-1 pr-2 font-mono">{c.letter}</td>
                      <td className="py-1 pr-2">{c.original}</td>
                      <td className="py-1 pr-2 font-medium">{c.header || <span className="text-muted-foreground">(unnamed)</span>}</td>
                      <td className="py-1 text-muted-foreground">{c.source}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            )}
          </CardContent>
        </Card>
      )}

      <Card>
        <CardHeader>
          <CardTitle className="flex items-center gap-2"><History className="size-4" /> Export history</CardTitle>
          <CardDescription>Each batch keeps its original file. Mark a batch as imported only after the CA confirms it.</CardDescription>
        </CardHeader>
        <DataTable
          columns={historyColumns}
          rows={history.data ?? []}
          rowKey={(b) => b.id}
          loading={history.isLoading}
          error={history.isError ? parseApiError(history.error).message : null}
          empty={<EmptyState title="No exports yet." description="Generated files will be listed here." />}
        />
      </Card>
    </>
  );
}
