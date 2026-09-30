import { formatNumber } from '@sfa/shared';
import { StatCard } from '@/components/ui';
import type { DeliveryProgress } from '@/types/vehiclePlans';

/**
 * Vehicle Planning Phase 6C — Admin delivery-progress summary.
 *
 * Every number here is `plan.deliveryProgress` rendered verbatim — never
 * recomputed from the orders/stops rows displayed elsewhere on the page.
 * The four order buckets (delivered/exceptions/pending/cancelled) are
 * mutually exclusive by the backend's own contract
 * (DeliveryProgressClassifier: totalOrders === their sum), so they are
 * laid out as one group; Stops Arrived / Total Stops is a separate,
 * physical-location axis and is deliberately never summed with the order
 * buckets — it gets its own StatCard rather than being folded in.
 */
export function DeliveryProgressSummary({ progress }: { progress: DeliveryProgress }) {
  return (
    <div className="my-4 grid grid-cols-2 gap-3 lg:grid-cols-3 xl:grid-cols-6">
      <StatCard label="Total Orders" value={formatNumber(progress.totalOrders)} />
      <StatCard label="Delivered" value={formatNumber(progress.delivered)} tone="success" />
      <StatCard label="Exceptions" value={formatNumber(progress.exceptions)} tone={progress.exceptions > 0 ? 'danger' : 'default'} />
      <StatCard label="Pending" value={formatNumber(progress.pending)} tone="warning" />
      <StatCard label="Cancelled" value={formatNumber(progress.cancelled)} />
      <StatCard label="Stops Arrived" value={`${formatNumber(progress.stopsArrived)} / ${formatNumber(progress.totalStops)}`} />
    </div>
  );
}
