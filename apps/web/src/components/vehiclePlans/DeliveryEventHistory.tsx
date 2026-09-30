import { ChevronDown, ChevronRight, History } from 'lucide-react';
import * as React from 'react';
import { Badge, Button, Card, CardContent, CardHeader, CardTitle, EmptyState } from '@/components/ui';
import { apiGet, parseApiError } from '@/lib/api';
import { reasonLabel } from '@/lib/deliveryReasons';
import type { DeliveryEvent, DeliveryEventHistory as DeliveryEventHistoryData } from '@/types/vehiclePlans';

/**
 * Vehicle Planning Phase 6C — Admin delivery-attempt history panel.
 *
 * Read-only: every field here is delivery_events data as recorded by the
 * Driver, presented for Admin review — nothing here can change an order's
 * status, cancel it, or record a delivery. Collapsed by default so a
 * plan's page doesn't grow long before an Admin actually wants the detail.
 *
 * `history` is the FIRST page, embedded verbatim in the plan detail
 * response (up to 500 events). When `history.hasMore` is true, "Load
 * More" fetches the next page from the dedicated, read-only
 * GET /vehicle-plans/{id}/delivery-events?cursor=... endpoint (the Phase
 * 6C history-pagination gate) and appends it — the cursor is always the
 * previous page's own `nextCursor`, never constructed here.
 */

const EVENT_TONE: Record<DeliveryEvent['eventType'], 'neutral' | 'success' | 'danger' | 'warning'> = {
  ARRIVED: 'neutral',
  DELIVERED: 'success',
  FAILED: 'danger',
  SKIPPED: 'warning',
};

export function DeliveryEventHistory({ planId, history }: { planId: string; history: DeliveryEventHistoryData }) {
  const [expanded, setExpanded] = React.useState(false);
  const [extraEvents, setExtraEvents] = React.useState<DeliveryEvent[]>([]);
  const [cursor, setCursor] = React.useState<string | null>(history.nextCursor);
  const [hasMore, setHasMore] = React.useState(history.hasMore);
  const [loading, setLoading] = React.useState(false);
  const [error, setError] = React.useState<string | null>(null);

  // A fresh plan detail load (new plan, or a refetch after a Driver action)
  // replaces `history` — reset the accumulated extra pages so they don't
  // linger stale or duplicate the newly-embedded first page.
  React.useEffect(() => {
    setExtraEvents([]);
    setCursor(history.nextCursor);
    setHasMore(history.hasMore);
    setError(null);
  }, [history]);

  const allEvents = [...history.events, ...extraEvents];

  async function loadMore() {
    if (cursor === null) return;
    setLoading(true);
    setError(null);
    try {
      const page = await apiGet<DeliveryEventHistoryData>(`/vehicle-plans/${planId}/delivery-events`, { cursor });
      setExtraEvents((prev) => [...prev, ...page.events]);
      setCursor(page.nextCursor);
      setHasMore(page.hasMore);
    } catch (err) {
      setError(parseApiError(err).message);
    } finally {
      setLoading(false);
    }
  }

  return (
    <Card className="mb-4">
      <button
        type="button"
        onClick={() => setExpanded((v) => !v)}
        className="flex w-full items-center justify-between px-1 py-1 text-left"
        aria-expanded={expanded}
      >
        <CardHeader className="flex-1">
          <CardTitle className="flex items-center gap-2">
            <History className="size-4" /> Delivery Event History ({allEvents.length})
          </CardTitle>
        </CardHeader>
        <span className="pr-4 text-muted-foreground">
          {expanded ? <ChevronDown className="size-4" /> : <ChevronRight className="size-4" />}
        </span>
      </button>

      {expanded && (
        <CardContent className="space-y-3">
          {allEvents.length === 0 ? (
            <EmptyState title="No delivery activity yet" description="Arrived/Delivered/Failed/Skipped events recorded by the Driver will appear here." />
          ) : (
            <ul className="divide-y divide-border text-sm">
              {allEvents.map((event) => (
                <li key={event.id} className="flex flex-col gap-1 py-2.5 sm:flex-row sm:items-start sm:justify-between">
                  <div className="flex items-start gap-2.5">
                    <Badge tone={EVENT_TONE[event.eventType]} className="mt-0.5 shrink-0">{event.eventType}</Badge>
                    <div>
                      <div>
                        {event.driverName ?? 'Unknown driver'}
                        {event.driverCode && <span className="font-mono text-xs text-muted-foreground"> ({event.driverCode})</span>}
                      </div>
                      {event.failureReason && <div className="text-muted-foreground">Reason: {reasonLabel(event.failureReason)}</div>}
                      {event.notes && <div className="text-muted-foreground">Notes: {event.notes}</div>}
                      {event.recipientName && <div className="text-muted-foreground">Recipient: {event.recipientName}</div>}
                    </div>
                  </div>
                  <span className="shrink-0 text-xs text-muted-foreground">
                    {new Date(event.occurredAt).toLocaleString('en-IN', { day: '2-digit', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' })}
                  </span>
                </li>
              ))}
            </ul>
          )}

          {hasMore && (
            <div className="flex flex-col items-start gap-2 pt-1">
              <Button variant="outline" size="sm" loading={loading} onClick={() => void loadMore()}>
                Load More
              </Button>
              {error && <p className="text-xs text-destructive">{error}</p>}
            </div>
          )}
        </CardContent>
      )}
    </Card>
  );
}
