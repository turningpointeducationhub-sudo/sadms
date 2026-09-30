import * as React from 'react';
import { toast } from 'sonner';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { formatCurrency, formatNumber } from '@sfa/shared';
import { ChevronDown, ChevronRight, Download, FileMinus, Eye, Undo2 } from 'lucide-react';
import {
  Badge, Button, Card, CardContent, CardHeader, CardTitle, ErrorState, LoadingBlock,
} from '@/components/ui';
import { IssueCreditNoteDialog } from '@/components/orders/IssueCreditNoteDialog';
import { RecordRefundDialog } from '@/components/orders/RecordRefundDialog';
import { CorrectRefundDialog } from '@/components/orders/CorrectRefundDialog';
import { apiGet, getAccessToken, parseApiError } from '@/lib/api';
import type {
  CreditNoteEligibility, CreditNoteHistoryEntry, CreditNoteInconsistency, CreditNoteStatus,
} from '@/types/creditNote';
import type { RefundEntry } from '@/types/refund';

/**
 * Order Detail — Credit Note (Vehicle Planning Phase 7G3B).
 *
 * A standalone sibling of PaymentSection/DeliveryReconciliationSection, not
 * folded into either: delivery reconciliation is operational quantity
 * resolution, a credit note is a financial settlement document — the exact
 * separation this codebase already draws between PaymentSection and
 * DeliveryReconciliationSection themselves (see the 7G3B pre-implementation
 * check). Admin-only — the parent OrderDetailPage gates rendering this at
 * all via its existing `isAdmin` check, mirroring ProofOfDeliverySection/
 * DeliveryReconciliationSection's own convention exactly; no second role
 * system, no redundant role check here.
 *
 * Every monetary/tax value below is read verbatim from the GET response
 * (CreditNoteService::eligibilityForOrder()) and, after issuance, from the
 * POST response — this component performs zero money arithmetic anywhere.
 */

const STATUS_TONE: Record<CreditNoteStatus, 'success' | 'neutral'> = {
  ISSUED: 'success',
  DRAFT: 'neutral',
  CANCELLED: 'neutral',
};

function formatDate(value: string): string {
  return new Date(value).toLocaleDateString('en-IN', { day: '2-digit', month: 'short', year: 'numeric' });
}

function inconsistencyCopy(item: CreditNoteInconsistency): string {
  switch (item.type) {
    case 'OVER_CREDITED':
      return `An item has already been credited (${formatNumber(item.alreadyCreditedQty, 3)}) for more than its permanently closed quantity (${formatNumber(item.permanentlyClosedQty, 3)}). Resolve this before issuing another credit note.`;
    case 'OVER_CREDITED_AMOUNT':
      return `An item's stored ${item.component.replace(/_/g, ' ')} (${formatCurrency(item.actualIssuedAmount)}) exceeds what its closed quantity should ever allow (${formatCurrency(item.allowedAmount)}). Resolve this before issuing another credit note.`;
    case 'INVOICE_MISSING':
      return 'This order has permanently closed quantity but no invoice yet — a credit note cannot be issued until the invoice exists.';
    default:
      return 'An inconsistency was found that blocks issuing a credit note.';
  }
}

/**
 * Fetch with the Authorization header (the access token lives in memory
 * only) then open the resulting PDF blob in a new tab — the exact pattern
 * OrderDetailPage's own openDocument() already established for invoice/
 * purchase-order/challan, extended here only for the different credit-note
 * URL shape (order + credit note id, no /documents prefix).
 */
async function viewCreditNoteDocument(orderId: string, creditNoteId: string) {
  const url = `${import.meta.env.VITE_API_URL}/orders/${orderId}/credit-notes/${creditNoteId}/document.pdf`;

  try {
    const response = await fetch(url, {
      headers: { Authorization: `Bearer ${getAccessToken() ?? ''}` },
      credentials: 'include',
    });

    if (!response.ok) {
      const payload = (await response.json().catch(() => null)) as { error?: { message?: string } } | null;
      toast.error(payload?.error?.message ?? 'Could not open the credit note.');

      return;
    }

    const blobUrl = URL.createObjectURL(await response.blob());
    window.open(blobUrl, '_blank', 'noopener');
    setTimeout(() => URL.revokeObjectURL(blobUrl), 60_000);
  } catch {
    toast.error('Could not open the credit note.');
  }
}

/**
 * Same authenticated fetch, but resolved into a real browser download
 * (a temporary <a download> click) instead of a new tab — this codebase
 * has no prior "download to disk" action to reuse (every existing document
 * button only views inline), so this is a minimal, same-pattern extension:
 * only the final step (anchor+click vs window.open) differs.
 */
async function downloadCreditNoteDocument(orderId: string, creditNoteId: string, creditNoteNumber: string) {
  const url = `${import.meta.env.VITE_API_URL}/orders/${orderId}/credit-notes/${creditNoteId}/document.pdf?download=1`;

  try {
    const response = await fetch(url, {
      headers: { Authorization: `Bearer ${getAccessToken() ?? ''}` },
      credentials: 'include',
    });

    if (!response.ok) {
      const payload = (await response.json().catch(() => null)) as { error?: { message?: string } } | null;
      toast.error(payload?.error?.message ?? 'Could not download the credit note.');

      return;
    }

    const blobUrl = URL.createObjectURL(await response.blob());
    const anchor = document.createElement('a');
    anchor.href = blobUrl;
    // Same sanitizer the backend itself uses for the filename it serves.
    anchor.download = `${creditNoteNumber.replace(/\//g, '-')}.pdf`;
    document.body.appendChild(anchor);
    anchor.click();
    anchor.remove();
    setTimeout(() => URL.revokeObjectURL(blobUrl), 60_000);
  } catch {
    toast.error('Could not download the credit note.');
  }
}

export function CreditNoteSection({ orderId }: { orderId: string }) {
  const queryClient = useQueryClient();
  const [issueOpen, setIssueOpen] = React.useState(false);
  const [recordRefundOpen, setRecordRefundOpen] = React.useState(false);
  const [correctingRefund, setCorrectingRefund] = React.useState<RefundEntry | null>(null);
  const [expanded, setExpanded] = React.useState<Set<string>>(new Set());

  const query = useQuery({
    queryKey: ['orders', orderId, 'credit-notes'],
    queryFn: () => apiGet<CreditNoteEligibility>(`/orders/${orderId}/credit-notes`),
  });

  if (query.isLoading) {
    return (
      <Card>
        <CardHeader><CardTitle>Credit note</CardTitle></CardHeader>
        <CardContent><LoadingBlock label="Loading credit notes…" /></CardContent>
      </Card>
    );
  }

  if (query.isError || !query.data) {
    return (
      <Card>
        <CardHeader><CardTitle>Credit note</CardTitle></CardHeader>
        <CardContent>
          <ErrorState message={parseApiError(query.error).message} onRetry={() => void query.refetch()} />
        </CardContent>
      </Card>
    );
  }

  const data = query.data;
  const refunds = data.refunds ?? []; // defensive default -- see CreditNoteEligibility['refunds']'s own doc comment
  const issuedCreditNotes = data.creditNotes.filter((cn) => cn.status === 'ISSUED');
  const hasInconsistency = data.inconsistencies.length > 0;
  const nothingEverShortfell = data.items.length === 0 && data.creditNotes.length === 0;
  const fullyCredited = data.items.length > 0 && data.items.every((item) => item.creditableQty <= 0);
  const canIssue = data.invoice !== null && !hasInconsistency && data.items.some((item) => item.creditableQty > 0);
  const refundDue = data.financialPosition?.refundDueAmount ?? 0;
  // Capability AND data (the registry pattern): the actions exist only while
  // this deployment registers the refund routes. Removing those route lines
  // (the recovery kill switch) hides them; every figure stays refund-aware.
  const refundMutationsEnabled = data.capabilities?.recordRefund === true;
  const canRecordRefund = refundMutationsEnabled && refundDue > 0;

  async function refetchAfterRefundChange() {
    await queryClient.invalidateQueries({ queryKey: ['orders', orderId, 'credit-notes'] });
    await queryClient.invalidateQueries({ queryKey: ['orders', orderId] });
  }

  function toggleExpanded(id: string) {
    setExpanded((prev) => {
      const next = new Set(prev);
      if (next.has(id)) next.delete(id); else next.add(id);

      return next;
    });
  }

  return (
    <>
      <Card>
        <CardHeader className="flex-row flex-wrap items-center justify-between gap-2 space-y-0">
          <CardTitle>Credit note</CardTitle>
          <div className="flex flex-wrap gap-2">
            {canRecordRefund && (
              <Button size="sm" variant="outline" onClick={() => setRecordRefundOpen(true)} className="w-full sm:w-auto">
                <Undo2 className="size-3.5" /> Record completed refund
              </Button>
            )}
            {canIssue && (
              <Button size="sm" onClick={() => setIssueOpen(true)} className="w-full sm:w-auto">
                <FileMinus className="size-3.5" /> Issue credit note
              </Button>
            )}
          </div>
        </CardHeader>

        <CardContent className="space-y-4 text-sm">
          {data.financialPosition && (
            <div className="grid grid-cols-2 gap-x-4 gap-y-1.5 border-b border-border pb-3 sm:grid-cols-3">
              <FinancialLine label="Gross invoice" value={data.financialPosition.grossInvoiceAmount} />
              <FinancialLine label="Issued credit notes" value={data.financialPosition.activeCreditNoteAmount} />
              <FinancialLine label="Net receivable" value={data.financialPosition.netReceivableAmount} />
              <FinancialLine label="Payments received" value={data.financialPosition.paymentsReceived} />
              <FinancialLine label="Completed refunds" value={data.financialPosition.completedRefundAmount} />
              <FinancialLine label="Outstanding" value={data.financialPosition.outstandingAmount} emphasize />
              <FinancialLine label="Refund due" value={data.financialPosition.refundDueAmount} emphasize />
            </div>
          )}

          {hasInconsistency && (
            <div className="space-y-1.5 rounded-md border border-destructive/30 bg-destructive/5 p-3">
              {data.inconsistencies.map((item, index) => (
                <p key={index} className="text-xs text-destructive">{inconsistencyCopy(item)}</p>
              ))}
            </div>
          )}

          {nothingEverShortfell && !hasInconsistency && (
            <p className="text-sm text-muted-foreground">No permanent shortfall recorded for this order.</p>
          )}

          {!nothingEverShortfell && data.items.length > 0 && (
            <div>
              {fullyCredited && !hasInconsistency && (
                <p className="mb-2 text-sm font-medium text-muted-foreground">Fully credited.</p>
              )}
              <div className="scrollbar-thin overflow-x-auto">
                <table className="w-full text-xs">
                  <thead className="bg-muted/60">
                    <tr className="eyebrow border-b border-border text-muted-foreground">
                      <th className="px-2 py-1.5 text-left">Product</th>
                      <th className="px-2 py-1.5 text-left">SKU</th>
                      <th className="px-2 py-1.5 text-right">Ordered</th>
                      <th className="px-2 py-1.5 text-right">Closed</th>
                      <th className="px-2 py-1.5 text-right">Credited</th>
                      <th className="px-2 py-1.5 text-right">Available to credit</th>
                      <th className="px-2 py-1.5 text-right">Value if fully credited now</th>
                    </tr>
                  </thead>
                  <tbody>
                    {data.items.map((item) => (
                      <tr key={item.orderItemId} className={`border-b border-border/60 last:border-0 ${item.creditableQty <= 0 ? 'text-muted-foreground' : ''}`}>
                        <td className="px-2 py-1.5">{item.productName}</td>
                        <td className="px-2 py-1.5 font-mono">{item.sku}</td>
                        <td className="px-2 py-1.5 text-right tabular">{formatNumber(item.orderedQty, 3)}</td>
                        <td className="px-2 py-1.5 text-right tabular">{formatNumber(item.permanentlyClosedQty, 3)}</td>
                        <td className="px-2 py-1.5 text-right tabular">{formatNumber(item.alreadyCreditedQty, 3)}</td>
                        <td className="px-2 py-1.5 text-right font-medium tabular">{formatNumber(item.creditableQty, 3)}</td>
                        <td className="px-2 py-1.5 text-right tabular">{formatCurrency(item.creditablePreview.totalAmount)}</td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
              <p className="mt-1.5 text-xs text-muted-foreground">
                "Value if fully credited now" is based on the full remaining creditable quantity. For a smaller
                quantity, the final credit-note amount is calculated by the server when issued.
              </p>
            </div>
          )}

          <div className="border-t border-border pt-3">
            <p className="eyebrow mb-2 text-muted-foreground">History</p>
            {data.creditNotes.length === 0 ? (
              <p className="text-sm text-muted-foreground">No credit notes issued yet.</p>
            ) : (
              <ul className="space-y-2">
                {data.creditNotes.map((note) => (
                  <HistoryRow
                    key={note.id}
                    note={note}
                    orderId={orderId}
                    expanded={expanded.has(note.id)}
                    onToggle={() => toggleExpanded(note.id)}
                  />
                ))}
              </ul>
            )}
          </div>

          <div className="border-t border-border pt-3">
            <p className="eyebrow mb-2 text-muted-foreground">Refund history</p>
            {refunds.length === 0 ? (
              <p className="text-sm text-muted-foreground">No refunds recorded yet.</p>
            ) : (
              <ul className="space-y-2">
                {refunds.map((refund) => (
                  <RefundRow key={refund.id} refund={refund} onCorrect={refundMutationsEnabled ? () => setCorrectingRefund(refund) : undefined} />
                ))}
              </ul>
            )}
          </div>
        </CardContent>
      </Card>

      <IssueCreditNoteDialog
        open={issueOpen}
        onOpenChange={setIssueOpen}
        orderId={orderId}
        items={data.items}
        onIssued={async () => {
          await queryClient.invalidateQueries({ queryKey: ['orders', orderId, 'credit-notes'] });
          await queryClient.invalidateQueries({ queryKey: ['orders', orderId] });
        }}
      />

      <RecordRefundDialog
        open={recordRefundOpen}
        onOpenChange={setRecordRefundOpen}
        orderId={orderId}
        refundDue={refundDue}
        issuedCreditNotes={issuedCreditNotes}
        onRecorded={refetchAfterRefundChange}
      />

      <CorrectRefundDialog
        open={correctingRefund !== null}
        onOpenChange={(open) => { if (!open) setCorrectingRefund(null); }}
        orderId={orderId}
        refund={correctingRefund}
        refundDue={refundDue}
        onCorrected={async () => {
          setCorrectingRefund(null);
          await refetchAfterRefundChange();
        }}
      />
    </>
  );
}

function FinancialLine({ label, value, emphasize }: { label: string; value: number; emphasize?: boolean }) {
  return (
    <div>
      <p className="text-xs text-muted-foreground">{label}</p>
      <p className={`tabular ${emphasize ? 'font-semibold' : 'font-medium'}`}>{formatCurrency(value)}</p>
    </div>
  );
}

function HistoryRow({
  note, orderId, expanded, onToggle,
}: {
  note: CreditNoteHistoryEntry; orderId: string; expanded: boolean; onToggle: () => void;
}) {
  const isIssued = note.status === 'ISSUED';

  return (
    <li className="rounded-md border border-border p-2.5">
      <div className="flex flex-wrap items-start justify-between gap-2">
        <button
          type="button"
          onClick={onToggle}
          className="flex min-w-0 flex-1 items-start gap-1.5 text-left"
          aria-expanded={expanded}
        >
          {expanded ? <ChevronDown className="mt-0.5 size-3.5 shrink-0" /> : <ChevronRight className="mt-0.5 size-3.5 shrink-0" />}
          <div className="min-w-0">
            <div className="flex flex-wrap items-center gap-1.5">
              <span className="font-mono text-xs font-medium">{note.creditNoteNumber}</span>
              <Badge tone={STATUS_TONE[note.status]}>{note.status}</Badge>
            </div>
            <p className="mt-0.5 text-xs text-muted-foreground">
              {formatDate(note.finalizedAt ?? note.createdAt)} · {note.createdByUserName ?? 'Unknown'}
            </p>
            {note.reason && <p className="mt-0.5 text-xs text-muted-foreground">{note.reason}</p>}
          </div>
        </button>
        <span className="tabular text-sm font-medium">{formatCurrency(note.totalAmount)}</span>
      </div>

      {isIssued && (
        <div className="mt-2 flex flex-wrap gap-2">
          <Button variant="outline" size="sm" onClick={() => void viewCreditNoteDocument(orderId, note.id)}>
            <Eye className="size-3.5" /> View credit note PDF
          </Button>
          <Button variant="outline" size="sm" onClick={() => void downloadCreditNoteDocument(orderId, note.id, note.creditNoteNumber)}>
            <Download className="size-3.5" /> Download credit note PDF
          </Button>
        </div>
      )}

      {expanded && note.items.length > 0 && (
        <div className="mt-2 overflow-x-auto border-t border-border/60 pt-2">
          <table className="w-full text-xs">
            <thead>
              <tr className="text-muted-foreground">
                <th className="px-1.5 py-1 text-left">Item</th>
                <th className="px-1.5 py-1 text-right">Qty</th>
                <th className="px-1.5 py-1 text-right">Taxable</th>
                <th className="px-1.5 py-1 text-right">Line total</th>
              </tr>
            </thead>
            <tbody>
              {note.items.map((line) => (
                <tr key={line.id}>
                  <td className="px-1.5 py-1 font-mono">{line.orderItemId}</td>
                  <td className="px-1.5 py-1 text-right tabular">{formatNumber(line.quantity, 3)}</td>
                  <td className="px-1.5 py-1 text-right tabular">{formatCurrency(line.taxableAmount)}</td>
                  <td className="px-1.5 py-1 text-right tabular">{formatCurrency(line.lineTotal)}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
    </li>
  );
}

const REFUND_STATUS_TONE: Record<'active' | 'corrected', 'success' | 'neutral'> = {
  active: 'success',
  corrected: 'neutral',
};

function RefundRow({ refund, onCorrect }: { refund: RefundEntry; onCorrect?: () => void }) {
  const isActive = refund.status === 'active';

  return (
    <li className={`rounded-md border border-border p-2.5 ${isActive ? '' : 'opacity-70'}`}>
      <div className="flex flex-wrap items-start justify-between gap-2">
        <div className="min-w-0">
          <div className="flex flex-wrap items-center gap-1.5">
            <span className="text-xs font-medium">
              {refund.method === 'BANK_TRANSFER' ? 'Bank transfer' : 'Cash'}
            </span>
            <Badge tone={REFUND_STATUS_TONE[refund.status]}>{refund.status === 'active' ? 'Active' : 'Corrected'}</Badge>
            {refund.supersedesRefundId && <Badge tone="neutral">Replacement</Badge>}
          </div>
          <p className="mt-0.5 text-xs text-muted-foreground">
            Paid out {formatDate(refund.payoutDate)} · recorded {formatDate(refund.recordedAt)} by {refund.recordedBy?.name ?? 'Unknown'}
          </p>
          {refund.reference && <p className="mt-0.5 text-xs text-muted-foreground">Ref: {refund.reference}</p>}
          {refund.creditNoteNumber && <p className="mt-0.5 text-xs text-muted-foreground">Against {refund.creditNoteNumber}</p>}
          {refund.notes && <p className="mt-0.5 text-xs text-muted-foreground">{refund.notes}</p>}
          {refund.status === 'corrected' && (
            <p className="mt-1 text-xs text-destructive">
              Corrected {refund.correctedAt ? formatDate(refund.correctedAt) : ''} by {refund.correctedBy?.name ?? 'Unknown'}
              {refund.correctionReason ? `: ${refund.correctionReason}` : ''}
            </p>
          )}
        </div>
        <span className="tabular text-sm font-medium">{formatCurrency(refund.amount)}</span>
      </div>

      {isActive && onCorrect && (
        <div className="mt-2">
          <Button variant="outline" size="sm" onClick={onCorrect}>
            Correct
          </Button>
        </div>
      )}
    </li>
  );
}
