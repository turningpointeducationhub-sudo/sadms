import { useQuery } from '@tanstack/react-query';
import { MapPin, Package, Route, Truck } from 'lucide-react';
import { useNavigate } from 'react-router-dom';
import { Badge, Button, Card, CardContent, EmptyState, ErrorState, LoadingBlock } from '@/components/ui';
import { apiGet, parseApiError } from '@/lib/api';
import { useAuth } from '@/store/auth';
import type { DriverTripListItem } from '@/types/driverPortal';

/**
 * Driver Dashboard — Vehicle Planning Phase 5D.
 *
 * Replaces the earlier "Driver dashboard coming soon" placeholder
 * (DashboardPage.tsx's DRIVER branch) with the real thing. Read-only: this
 * page shows what a driver is assigned to deliver, nothing else — no sales
 * figures, no admin widgets, and no fabricated progress ("2 of 5 stops
 * done") since no delivery-status model exists yet in this phase.
 *
 * GET /driver/vehicle-plans already returns every PLANNED/DISPATCHED trip
 * assigned to this driver with no date filter (see
 * DriverPortalService::listAssignedPlans()'s own doc comment) — so an
 * unfinished trip from yesterday is simply still in this list today,
 * with no special "history" toggle needed to find it.
 */

const STATUS_TONE: Record<string, 'neutral' | 'warning' | 'success' | 'danger'> = {
  PLANNED: 'warning',
  DISPATCHED: 'success',
  COMPLETED: 'success',
  CANCELLED: 'danger',
};

const STATUS_LABEL: Record<string, string> = {
  PLANNED: 'Upcoming · Not Dispatched',
  DISPATCHED: 'Ready for Delivery',
  COMPLETED: 'Completed',
  CANCELLED: 'Cancelled',
};

export function DriverDashboardPage() {
  const navigate = useNavigate();
  const user = useAuth((state) => state.user);

  const trips = useQuery({
    queryKey: ['driver', 'vehicle-plans'],
    queryFn: () => apiGet<DriverTripListItem[]>('/driver/vehicle-plans'),
  });

  const today = new Date().toLocaleDateString('en-IN', { weekday: 'long', day: '2-digit', month: 'short', year: 'numeric' });

  return (
    <div className="mx-auto max-w-2xl space-y-4 px-1 pb-8">
      <div>
        <h1 className="text-xl font-semibold">Hi, {user?.name ?? 'Driver'}</h1>
        <p className="text-sm text-muted-foreground">{today}</p>
      </div>

      {trips.isLoading && <LoadingBlock label="Loading your deliveries…" />}

      {trips.isError && (
        <ErrorState
          message={parseApiError(trips.error).message}
          onRetry={() => void trips.refetch()}
        />
      )}

      {trips.isSuccess && (
        <>
          <div className="rounded-lg border border-border bg-card px-4 py-3">
            <span className="text-sm text-muted-foreground">Assigned trips</span>
            <p className="text-2xl font-semibold">{trips.data.length}</p>
          </div>

          {trips.data.length === 0 ? (
            <EmptyState
              icon={<Truck className="size-8" />}
              title="No deliveries assigned"
              description="You have no upcoming or dispatched vehicle plans right now."
            />
          ) : (
            <div className="space-y-3">
              {trips.data.map((trip) => (
                <TripCard key={trip.id} trip={trip} onView={() => navigate(`/my-deliveries/${trip.id}`)} />
              ))}
            </div>
          )}
        </>
      )}
    </div>
  );
}

function TripCard({ trip, onView }: { trip: DriverTripListItem; onView: () => void }) {
  return (
    <Card>
      <CardContent className="space-y-3 p-4">
        <div className="flex items-start justify-between gap-2">
          <div>
            <p className="font-mono text-sm font-medium">{trip.planNumber}</p>
            <p className="text-xs text-muted-foreground">
              {new Date(trip.planDate).toLocaleDateString('en-IN', { day: '2-digit', month: 'short', year: 'numeric' })}
            </p>
          </div>
          <Badge tone={STATUS_TONE[trip.status] ?? 'neutral'}>{STATUS_LABEL[trip.status] ?? trip.status}</Badge>
        </div>

        <div className="flex items-center gap-2 text-sm">
          <Truck className="size-4 text-muted-foreground" />
          <span className="font-mono">{trip.vehicleRegistrationNumber}</span>
          {trip.vehicleType && <span className="text-muted-foreground">({trip.vehicleType})</span>}
        </div>

        {(trip.routeName || trip.areaName) && (
          <div className="flex items-center gap-2 text-sm text-muted-foreground">
            <MapPin className="size-4" />
            <span>{[trip.routeName, trip.areaName].filter(Boolean).join(' · ')}</span>
          </div>
        )}

        <div className="flex items-center gap-4 text-sm text-muted-foreground">
          <span className="flex items-center gap-1.5"><Route className="size-4" /> {trip.stopCount} stop{trip.stopCount === 1 ? '' : 's'}</span>
          <span className="flex items-center gap-1.5"><Package className="size-4" /> {trip.orderCount} order{trip.orderCount === 1 ? '' : 's'}</span>
        </div>

        <Button className="w-full" size="lg" onClick={onView}>View Route</Button>
      </CardContent>
    </Card>
  );
}
