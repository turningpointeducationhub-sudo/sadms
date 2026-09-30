import { useMutation } from '@tanstack/react-query';
import { AlertTriangle } from 'lucide-react';
import * as React from 'react';
import { toast } from 'sonner';
import { Badge, Button } from '@/components/ui';
import { Dialog, DialogBody, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { apiPost, parseApiError } from '@/lib/api';
import { reasonLabel } from '@/lib/deliveryReasons';
import type { VehiclePlanDetail, VehiclePlanOrder } from '@/types/vehiclePlans';

/**
 * Vehicle Planning Phase 6D2 — the Admin trip-closure dialog for the
 * existing, unmodified POST /vehicle-plans/{id}/complete (Phase 6D1).
 *
 * Every figure shown here — delivery progress, the unresolved order list,
 * latest Failed/Skipped reason/time — comes straight from the `plan` prop
 * (the same live query the rest of VehiclePlanDetailPage already reads),
 * never recomputed or cached at open-time: if the parent refetches while
 * this dialog is open, the unresolved list shown updates with it. The
 * request sent to the server carries only `acknowledged`/`completionNotes`
 * — never a client-computed progress or unresolved-order list, and never
 * an identity or timestamp (both are server-derived from Auth::id()/
 * Clock::utc() inside VehiclePlanService::complete()).
 */

/** Mirrors DeliveryProgressClassifier's own cascade: DELIVERED/CANCELLED/REJECTED are resolved, everything else (pending or an exception) is not — display-only, never sent to the server. */
function isResolved(status: string): boolean {
  return status === 'DELIVERED' || status === 'CANCELLED' || status === 'REJECTED';
}

function unresolvedIds(plan: VehiclePlanDetail): string[] {
  return plan.orders.filter((o) => !isResolved(o.status)).map((o) => o.orderId).sort();
}

export function CompletePlanDialog({
  open, onOpenChange, plan, onRefetch,
}: {
  open: boolean;
  onOpenChange: (open: boolean) => void;
  plan: VehiclePlanDetail;
  /** Re-invalidates/refetches the plan detail query — called both on success (to load the now-COMPLETED plan) and after a server rejection (to pick up whatever changed the server's mind). */
  onRefetch: () => Promise<void>;
}) {
  const [acknowledged, setAcknowledged] = React.useState(false);
  const [completionNotes, setCompletionNotes] = React.useState('');
  // The exact set of unresolved order ids the Admin was looking at when
  // they ticked the checkbox — if a background refetch changes this set
  // while the dialog is still open (a Driver delivered something, or an
  // order was reconciled elsewhere), the checkbox is cleared and the
  // Admin must explicitly review and re-acknowledge the NEW set, never
  // silently carry forward an acknowledgement of a state that no longer
  // exists.
  const acknowledgedForRef = React.useRef<string | null>(null);

  const unresolved = plan.orders.filter((o) => !isResolved(o.status));
  const clean = unresolved.length === 0;
  const currentIdsKey = unresolvedIds(plan).join(',');

  React.useEffect(() => {
    if (acknowledged && acknowledgedForRef.current !== null && acknowledgedForRef.current !== currentIdsKey) {
      setAcknowledged(false);
      toast.error('The unresolved orders changed while this dialog was open — please review and confirm again.');
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [currentIdsKey]);

  React.useEffect(() => {
    if (!open) {
      setAcknowledged(false);
      setCompletionNotes('');
      acknowledgedForRef.current = null;
    }
  }, [open]);

  const complete = useMutation({
    mutationFn: () => apiPost(`/vehicle-plans/${plan.id}/complete`, {
      acknowledged,
      completionNotes: completionNotes.trim(),
    }),
    onSuccess: async () => {
      toast.success('Plan completed.');
      await onRefetch();
      onOpenChange(false);
    },
    onError: async (error) => {
      // Never silently retried — the Admin sees exactly what the server
      // said, the data refreshes so they're looking at the current truth,
      // and completing remains a fully separate, deliberate next click.
      toast.error(parseApiError(error).message);
      await onRefetch();
    },
  });

  const canConfirm = clean || (acknowledged && completionNotes.trim() !== '');

  return (
    <Dialog open={open} onOpenChange={(next) => { if (!complete.isPending) onOpenChange(next); }}>
      <DialogContent size="md">
        <DialogHeader>
          <DialogTitle>Complete {plan.planNumber}?</DialogTitle>
          <DialogDescription>
            This closes the trip. Once completed, the Driver can no longer record Arrived, Delivered, Failed, or
            Skipped for any order on this plan.
          </DialogDescription>
        </DialogHeader>

        <DialogBody className="space-y-4 text-sm">
          <div className="grid grid-cols-2 gap-2 sm:grid-cols-4">
            <Stat label="Delivered" value={plan.deliveryProgress.delivered} />
            <Stat label="Exceptions" value={plan.deliveryProgress.exceptions} />
            <Stat label="Pending" value={plan.deliveryProgress.pending} />
            <Stat label="Cancelled" value={plan.deliveryProgress.cancelled} />
          </div>

          {clean ? (
            <p className="text-muted-foreground">Every order is delivered or cancelled — this plan can be completed cleanly.</p>
          ) : (
            <div className="space-y-2 rounded-md border border-amber-300 bg-amber-50 p-3 dark:border-amber-800 dark:bg-amber-950">
              <p className="flex items-center gap-1.5 font-medium text-amber-900 dark:text-amber-200">
                <AlertTriangle className="size-4" /> {unresolved.length} order{unresolved.length === 1 ? '' : 's'} unresolved
              </p>
              <p className="text-xs text-amber-900/80 dark:text-amber-200/80">
                Unresolved orders are NOT automatically cancelled and nothing is financially reconciled. They stay
                exactly as they are — resolve them later from Order Detail if needed.
              </p>
              <ul className="max-h-40 space-y-1.5 overflow-y-auto text-xs">
                {unresolved.map((order) => (
                  <UnresolvedRow key={order.orderId} order={order} />
                ))}
              </ul>
            </div>
          )}

          {!clean && (
            <label className="flex items-start gap-2">
              <input
                type="checkbox"
                className="mt-0.5 size-4 accent-primary"
                checked={acknowledged}
                onChange={(e) => {
                  setAcknowledged(e.target.checked);
                  acknowledgedForRef.current = e.target.checked ? currentIdsKey : null;
                }}
              />
              <span className="text-sm">I acknowledge {unresolved.length} order{unresolved.length === 1 ? '' : 's'} will remain unresolved when this plan is completed.</span>
            </label>
          )}

          <label className="flex flex-col gap-1.5">
            <span className="font-medium">Completion notes {!clean && '*'}</span>
            <textarea
              rows={3} value={completionNotes} onChange={(e) => setCompletionNotes(e.target.value)}
              placeholder={clean ? 'Optional' : 'Required — explain what is still outstanding and why the trip is being closed'}
              className="flex w-full rounded-md border border-input bg-background px-3 py-2 text-sm shadow-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
            />
          </label>
        </DialogBody>

        <DialogFooter>
          <Button variant="outline" onClick={() => onOpenChange(false)} disabled={complete.isPending}>Cancel</Button>
          <Button loading={complete.isPending} disabled={!canConfirm || complete.isPending} onClick={() => complete.mutate()}>
            Confirm Complete Plan
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}

function Stat({ label, value }: { label: string; value: number }) {
  return (
    <div className="rounded-md border border-border bg-card px-3 py-2 text-center">
      <p className="text-lg font-semibold">{value}</p>
      <p className="text-xs text-muted-foreground">{label}</p>
    </div>
  );
}

function UnresolvedRow({ order }: { order: VehiclePlanOrder }) {
  return (
    <li className="flex items-center justify-between gap-2 rounded border border-border bg-card px-2 py-1.5">
      <div>
        <span className="font-mono">{order.orderNumber}</span>
        <span className="ml-2 text-muted-foreground">{order.status.replace(/_/g, ' ')}</span>
      </div>
      {order.latestEvent && (order.latestEvent.type === 'FAILED' || order.latestEvent.type === 'SKIPPED') ? (
        <div className="text-right text-muted-foreground">
          <Badge tone="danger" className="text-[10px]">{order.latestEvent.type}</Badge>
          {order.latestEvent.reason && <div>{reasonLabel(order.latestEvent.reason)}</div>}
          <div>{new Date(order.latestEvent.occurredAt).toLocaleString('en-IN', { day: '2-digit', month: 'short', hour: '2-digit', minute: '2-digit' })}</div>
        </div>
      ) : (
        <span className="text-muted-foreground">Not yet attempted</span>
      )}
    </li>
  );
}
