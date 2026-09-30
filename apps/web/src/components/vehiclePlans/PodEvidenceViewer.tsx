import { useQuery } from '@tanstack/react-query';
import * as React from 'react';
import { Badge, ErrorState, LoadingBlock } from '@/components/ui';
import { Dialog, DialogBody, DialogContent, DialogFooter, DialogHeader, DialogTitle, DialogClose } from '@/components/ui/dialog';
import { Button } from '@/components/ui';
import { fetchAdminPodEvidence, fetchAdminPodEvidenceByOrder, fetchEvidenceImageUrl } from '@/lib/podEvidenceApi';
import { parseApiError } from '@/lib/api';
import { reasonLabel } from '@/lib/deliveryReasons';
import type { PodEvidenceAdminItem, PodStatus } from '@/types/podEvidence';

/**
 * Admin POD evidence viewer — Vehicle Planning Phase 6E3.
 *
 * Read-only throughout: loads evidence metadata via the new
 * GET /vehicle-plans/{planId}/orders/{orderId}/pod-evidence endpoint, then
 * the actual image bytes for each item via the existing, authenticated
 * GET /evidence/{evidenceId}/view route (fetchEvidenceImageUrl — never a
 * plain <img src>, which cannot attach the Bearer token this app uses).
 * Never a business write of any kind, and works identically for a
 * COMPLETED plan (Section 6 of this phase's own brief) since the backend
 * endpoint itself places no plan-status restriction on Admin reads.
 */

const POD_STATUS_BADGE: Record<PodStatus, { label: string; tone: 'success' | 'warning' | 'danger' | 'neutral' }> = {
  COMPLETE: { label: 'POD Complete', tone: 'success' },
  PARTIAL: { label: 'POD Partial', tone: 'warning' },
  MISSING: { label: 'Missing POD', tone: 'danger' },
  NOT_APPLICABLE: { label: 'Not Applicable', tone: 'neutral' },
};

export function PodStatusBadge({ status }: { status: PodStatus }) {
  // Defensive fallback, not an expected path: every real server response
  // always includes one of the four known values (see
  // PodEvidenceService::derivePodStatus() on the backend) — this only
  // guards against an unrecognized/missing value reaching render at all,
  // rather than crashing the whole order row over a display label.
  const { label, tone } = POD_STATUS_BADGE[status] ?? POD_STATUS_BADGE.NOT_APPLICABLE;

  return <Badge tone={tone}>{label}</Badge>;
}

function formatDateTime(value: string | null): string {
  if (!value) return '—';

  return new Date(value).toLocaleString('en-IN', { day: '2-digit', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' });
}

const EVIDENCE_TYPE_LABEL: Record<PodEvidenceAdminItem['evidenceType'], string> = {
  DELIVERY_PHOTO: 'Delivery photo',
  SIGNATURE: 'Recipient signature',
  EXCEPTION_PHOTO: 'Exception photo',
};

/** One evidence item's image, fetched and revoked independently of the others. */
function EvidenceImage({ item }: { item: PodEvidenceAdminItem }) {
  const [url, setUrl] = React.useState<string | null>(null);
  const [error, setError] = React.useState<string | null>(null);

  React.useEffect(() => {
    let cancelled = false;
    let objectUrl: string | null = null;

    fetchEvidenceImageUrl(item.evidenceId)
      .then((result) => {
        if (cancelled) {
          URL.revokeObjectURL(result);

          return;
        }
        objectUrl = result;
        setUrl(result);
      })
      .catch(() => {
        if (!cancelled) setError('Could not load this image.');
      });

    return () => {
      cancelled = true;
      if (objectUrl) URL.revokeObjectURL(objectUrl);
    };
  }, [item.evidenceId]);

  return (
    <div className="space-y-1">
      <div className="flex aspect-square w-full items-center justify-center overflow-hidden rounded-md border border-border bg-muted/20">
        {error && <span className="p-2 text-center text-xs text-destructive">{error}</span>}
        {!error && !url && <LoadingBlock label="" />}
        {!error && url && (
          <img src={url} alt={EVIDENCE_TYPE_LABEL[item.evidenceType]} className="size-full object-cover" />
        )}
      </div>
      <p className="text-center text-xs font-medium text-muted-foreground">{EVIDENCE_TYPE_LABEL[item.evidenceType]}</p>
    </div>
  );
}

export interface PodEvidenceViewerProps {
  /**
   * Vehicle Planning Phase 6E3B — optional. When provided (Vehicle Plan
   * Detail's own usage, which already knows the plan), the existing
   * plan-scoped endpoint is used unchanged. When omitted (Orders list /
   * Order Detail, which may not have an active plan membership to know at
   * all — see adminEvidenceForOrderOnly()'s own doc comment on the
   * backend), the order-scoped endpoint resolves everything from orderId
   * alone. Same component either way — never a forked second viewer.
   */
  planId?: string | null;
  orderId: string | null;
  orderNumber: string;
  onOpenChange: (open: boolean) => void;
}

export function PodEvidenceViewer({ planId, orderId, orderNumber, onOpenChange }: PodEvidenceViewerProps) {
  const open = orderId !== null;

  const query = useQuery({
    queryKey: planId
      ? ['vehicle-plans', planId, 'orders', orderId, 'pod-evidence']
      : ['orders', orderId, 'pod-evidence'],
    queryFn: () => (planId
      ? fetchAdminPodEvidence(planId, (orderId as string))
      : fetchAdminPodEvidenceByOrder(orderId as string)),
    enabled: open,
  });

  const data = query.data;
  const photos = data?.evidence.filter((e) => e.evidenceType === 'DELIVERY_PHOTO') ?? [];
  const exceptionPhotos = data?.evidence.filter((e) => e.evidenceType === 'EXCEPTION_PHOTO') ?? [];
  const signature = data?.evidence.find((e) => e.evidenceType === 'SIGNATURE') ?? null;

  return (
    <Dialog open={open} onOpenChange={(next) => { if (!next) onOpenChange(false); }}>
      <DialogContent size="md">
        <DialogHeader>
          <DialogTitle>Proof of Delivery — {orderNumber}</DialogTitle>
        </DialogHeader>

        <DialogBody className="space-y-5">
          {query.isLoading && <LoadingBlock label="Loading POD evidence…" />}
          {query.isError && <ErrorState message={parseApiError(query.error).message} onRetry={() => void query.refetch()} />}

          {data && (
            <>
              <div className="flex flex-wrap items-center justify-between gap-2">
                <div className="text-sm">
                  <p className="font-medium text-foreground">{data.retailer.name}</p>
                  <p className="text-xs text-muted-foreground">{data.retailer.code}</p>
                </div>
                <PodStatusBadge status={data.podStatus} />
              </div>

              {data.events.length === 0 && (
                <p className="text-sm text-muted-foreground">No delivery activity has been recorded for this order yet.</p>
              )}

              {data.events.map((event) => (
                <div key={event.eventId} className="space-y-2 rounded-md border border-border p-3">
                  <div className="flex flex-wrap items-center justify-between gap-2 text-sm">
                    <span className="font-medium">
                      {event.eventType === 'DELIVERED' ? 'Delivered' : event.eventType === 'FAILED' ? 'Failed' : 'Skipped'}
                    </span>
                    <span className="text-xs text-muted-foreground">{formatDateTime(event.occurredAt)}</span>
                  </div>

                  <dl className="grid grid-cols-2 gap-x-3 gap-y-1 text-xs text-muted-foreground">
                    <div>
                      <dt className="uppercase tracking-wide">Driver</dt>
                      <dd className="text-foreground">{event.driverName ?? '—'}</dd>
                    </div>
                    {event.eventType === 'DELIVERED' && (
                      <div>
                        <dt className="uppercase tracking-wide">Recipient</dt>
                        <dd className="text-foreground">{event.recipientName ?? '—'}</dd>
                      </div>
                    )}
                    {event.failureReason && (
                      <div>
                        <dt className="uppercase tracking-wide">Reason</dt>
                        <dd className="text-foreground">{reasonLabel(event.failureReason)}</dd>
                      </div>
                    )}
                    {event.planNumber && (
                      <div>
                        <dt className="uppercase tracking-wide">Vehicle Plan</dt>
                        <dd className="text-foreground">{event.planNumber}</dd>
                      </div>
                    )}
                  </dl>

                  {event.eventType === 'DELIVERED' && (event.photoExceptionFlag || event.signatureExceptionFlag) && (
                    <div className="space-y-1.5 rounded border border-amber-300 bg-amber-50 p-2 text-xs dark:border-amber-800 dark:bg-amber-950">
                      {event.photoExceptionFlag && (
                        <div>
                          <p className="font-medium text-amber-900 dark:text-amber-200">Photo not captured (recorded by driver)</p>
                          {event.photoExceptionReason && <p className="mt-0.5 text-amber-800 dark:text-amber-300">Reason: {event.photoExceptionReason}</p>}
                        </div>
                      )}
                      {event.signatureExceptionFlag && (
                        <div>
                          <p className="font-medium text-amber-900 dark:text-amber-200">Recipient unable to sign (recorded by driver)</p>
                          {event.signatureExceptionReason && <p className="mt-0.5 text-amber-800 dark:text-amber-300">Reason: {event.signatureExceptionReason}</p>}
                        </div>
                      )}
                    </div>
                  )}

                  {event.eventType === 'DELIVERED' && event.photoExceptionFlag === null && event.signatureExceptionFlag === null && (
                    <p className="text-xs italic text-muted-foreground">
                      Legacy delivery record — structured POD exception data unavailable.
                    </p>
                  )}

                  {event.notes && (
                    <div className="rounded bg-muted/30 p-2 text-xs">
                      <p className="font-medium text-muted-foreground">Notes</p>
                      <p className="whitespace-pre-wrap text-foreground">{event.notes}</p>
                    </div>
                  )}
                </div>
              ))}

              {(photos.length > 0 || signature || exceptionPhotos.length > 0) && (
                <div className="space-y-3">
                  <p className="text-xs font-semibold uppercase tracking-wide text-muted-foreground">Evidence</p>
                  <div className="grid grid-cols-3 gap-3 sm:grid-cols-4">
                    {photos.map((item) => <EvidenceImage key={item.evidenceId} item={item} />)}
                    {exceptionPhotos.map((item) => <EvidenceImage key={item.evidenceId} item={item} />)}
                    {signature && <EvidenceImage key={signature.evidenceId} item={signature} />}
                  </div>
                  {data.evidence[0] && (
                    <p className="text-xs text-muted-foreground">
                      Uploaded {formatDateTime(data.evidence[0].attachedAt ?? data.evidence[0].createdAt)}
                    </p>
                  )}
                </div>
              )}

              {data.podStatus === 'MISSING' && (
                <p className="text-sm text-muted-foreground">
                  This order was delivered but no photo or signature evidence is on file. This is informational only —
                  it does not affect the order, invoice, or payment.
                </p>
              )}
            </>
          )}
        </DialogBody>

        <DialogFooter>
          <DialogClose asChild>
            <Button variant="outline">Close</Button>
          </DialogClose>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}
