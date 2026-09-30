import { CheckCircle2, ExternalLink } from 'lucide-react';
import { useNavigate } from 'react-router-dom';
import { Badge, Button, Card, CardContent, CardHeader, CardTitle } from '@/components/ui';
import { reasonLabel } from '@/lib/deliveryReasons';
import type { VehiclePlanDetail } from '@/types/vehiclePlans';

/**
 * Vehicle Planning Phase 6D2 — read-only completion record for a
 * COMPLETED plan. Every field here is immutable, written once at
 * completion time by VehiclePlanService::complete() and never updated
 * afterward — deliberately NOT the same thing as "current status": an
 * order this panel lists as unresolved may since have been delivered or
 * cancelled through Order Detail, which is exactly why the page's own
 * live DeliveryProgressSummary is labelled separately, right above this,
 * as "Current delivery progress" rather than folded into this card.
 *
 * No reopen, no redispatch, no reconciliation action anywhere here — this
 * is a record, not a control panel. Resolving an unresolved order still
 * happens the one existing way: Order Detail, linked below.
 */
export function CompletedPlanSummary({ plan }: { plan: VehiclePlanDetail }) {
  const navigate = useNavigate();

  return (
    <Card className="mb-4 border-emerald-300 dark:border-emerald-800">
      <CardHeader>
        <CardTitle className="flex items-center gap-2">
          <CheckCircle2 className="size-4 text-emerald-600" /> Trip Completed
        </CardTitle>
      </CardHeader>
      <CardContent className="space-y-3 text-sm">
        <div className="grid grid-cols-1 gap-x-6 gap-y-1.5 sm:grid-cols-2">
          <div>
            <span className="text-muted-foreground">Completed: </span>
            {plan.completedAt
              ? new Date(plan.completedAt).toLocaleString('en-IN', { day: '2-digit', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' })
              : '—'}
          </div>
          <div>
            <span className="text-muted-foreground">Completed by: </span>
            {plan.completedByName ?? '—'}
          </div>
        </div>

        {plan.completionNotes && (
          <div>
            <span className="text-muted-foreground">Completion notes: </span>
            {plan.completionNotes}
          </div>
        )}

        {plan.completionSnapshot === null || plan.completionSnapshot.length === 0 ? (
          <p className="text-muted-foreground">All orders were delivered or cancelled at the time this plan was completed.</p>
        ) : (
          <div className="space-y-2">
            <p className="font-medium">Unresolved at completion ({plan.completionSnapshot.length})</p>
            <p className="text-xs text-muted-foreground">
              A frozen record of what was still outstanding when this trip was closed — this list never changes,
              even if these orders are later resolved. See "Current delivery progress" above for their live status.
            </p>
            <ul className="space-y-1.5">
              {plan.completionSnapshot.map((entry) => (
                <li key={entry.orderId} className="flex items-center justify-between gap-2 rounded border border-border bg-card px-2 py-1.5 text-xs">
                  <div className="flex items-center gap-2">
                    <span className="font-mono">{entry.orderNumber}</span>
                    <span className="text-muted-foreground">{entry.status.replace(/_/g, ' ')}</span>
                    {entry.latestEventType && <Badge tone="danger" className="text-[10px]">{entry.latestEventType}</Badge>}
                    {entry.latestEventReason && <span className="text-muted-foreground">{reasonLabel(entry.latestEventReason)}</span>}
                  </div>
                  <Button variant="ghost" size="icon" aria-label={`Open order ${entry.orderNumber}`} onClick={() => navigate(`/orders/${entry.orderId}`)}>
                    <ExternalLink className="size-4" />
                  </Button>
                </li>
              ))}
            </ul>
          </div>
        )}
      </CardContent>
    </Card>
  );
}
