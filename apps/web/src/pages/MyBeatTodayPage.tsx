import { AlertCircle, ImageOff, MapPin, Phone, Repeat, Store } from 'lucide-react';
import * as React from 'react';
import { AttendanceLocationLink } from '@/components/attendance/AttendanceLocationLink';
import { BeatChangeSheet } from '@/components/beat/BeatChangeSheet';
import {
  Badge, Card, CardContent, CardHeader, CardTitle, EmptyState, ErrorState, LoadingBlock, PageHeader, Button,
} from '@/components/ui';
import { useMyBeatToday, useRequestBeatChange } from '@/hooks/useMyBeatToday';
import { parseApiError, resolveImageUrl } from '@/lib/api';

const WEEKDAY_NAMES = ['', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];

export function MyBeatTodayPage() {
  const [pickerOpen, setPickerOpen] = React.useState(false);

  const query = useMyBeatToday();
  const requestChange = useRequestBeatChange(() => setPickerOpen(false));

  const data = query.data;
  const dayLabel = data ? WEEKDAY_NAMES[data.weekday] ?? '' : '';
  const canRequestChange = !!data?.punchedIn && data.pendingRequest === null;

  return (
    <>
      <PageHeader
        title="My beat today"
        description={data ? `${dayLabel} · ${data.businessDate}` : 'Your assigned beat for today'}
      />

      {query.isLoading ? (
        <Card>
          <LoadingBlock label="Loading your beat…" />
        </Card>
      ) : query.isError ? (
        <Card>
          <ErrorState message={parseApiError(query.error).message} onRetry={() => query.refetch()} />
        </Card>
      ) : !data ? null : (
        <div className="space-y-4">
          {/* ---- Default + Active beat ---- */}
          <Card>
            <CardContent className="space-y-3 py-4">
              <div className="flex items-start justify-between gap-3">
                <div>
                  <p className="text-xs font-medium uppercase tracking-wide text-muted-foreground">
                    Today's default beat
                  </p>
                  {data.defaultBeat ? (
                    <p className="mt-0.5 font-medium">{data.defaultBeat.name}</p>
                  ) : (
                    <p className="mt-0.5 flex items-center gap-1.5 text-sm text-warning">
                      <AlertCircle className="size-3.5 shrink-0" />
                      No default beat configured — contact Admin.
                    </p>
                  )}
                </div>
              </div>

              <div className="flex items-start justify-between gap-3 border-t border-border pt-3">
                <div>
                  <p className="text-xs font-medium uppercase tracking-wide text-muted-foreground">
                    Current active beat
                  </p>
                  {data.activeBeat ? (
                    <p className="mt-0.5 font-medium">
                      {data.activeBeat.name}
                      {data.defaultBeat && data.activeBeat.id !== data.defaultBeat.id && (
                        <Badge tone="info" className="ml-2 align-middle">Changed from default</Badge>
                      )}
                    </p>
                  ) : (
                    <p className="mt-0.5 text-sm text-muted-foreground">
                      {data.punchedIn ? 'No active beat yet.' : 'Punch in to set your active beat.'}
                    </p>
                  )}
                </div>

                {canRequestChange && (
                  <Button type="button" size="sm" variant="outline" onClick={() => setPickerOpen(true)}>
                    <Repeat className="size-4" /> Change beat
                  </Button>
                )}
              </div>

              {data.pendingRequest && (
                <div className="rounded-md border border-warning/30 bg-warning/10 px-3 py-2 text-sm text-warning">
                  <p>
                    Pending approval: requesting <strong>{data.pendingRequest.requestedRouteName}</strong>
                    {data.pendingRequest.fromRouteName ? ` (from ${data.pendingRequest.fromRouteName})` : ''}.
                  </p>
                  {data.pendingRequest.reason && (
                    <p className="mt-1 text-xs opacity-90">Reason: {data.pendingRequest.reason}</p>
                  )}
                </div>
              )}
            </CardContent>
          </Card>

          {/* ---- Retailers on the active beat only ---- */}
          <Card>
            <CardHeader className="flex flex-row items-center justify-between">
              <CardTitle>Working list</CardTitle>
              {data.activeBeat && (
                <Badge tone="neutral">{data.retailers.length} shop{data.retailers.length === 1 ? '' : 's'}</Badge>
              )}
            </CardHeader>
            <CardContent>
              {!data.activeBeat ? (
                <EmptyState
                  icon={<MapPin className="size-8" />}
                  title="No active beat"
                  description={
                    data.defaultBeat
                      ? 'Punch in to start working today\'s default beat.'
                      : 'No default beat is configured for today — contact Admin.'
                  }
                />
              ) : data.retailers.length === 0 ? (
                <p className="py-4 text-sm text-muted-foreground">No retailers assigned to this beat.</p>
              ) : (
                <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                  {data.retailers.map((retailer) => (
                    <div key={retailer.id} className="rounded-md border border-border p-3">
                      <div className="mb-2 flex items-center gap-3">
                        <div className="flex size-11 shrink-0 items-center justify-center overflow-hidden rounded-md border border-border bg-muted">
                          {retailer.imageUrl ? (
                            <>
                              <img
                                src={resolveImageUrl(retailer.imageUrl)}
                                alt=""
                                loading="lazy"
                                decoding="async"
                                width={44}
                                height={44}
                                className="size-full object-contain"
                                onError={(event) => {
                                  const target = event.currentTarget as HTMLImageElement;
                                  target.style.display = 'none';
                                  target.nextElementSibling?.classList.remove('hidden');
                                }}
                              />
                              <ImageOff className="hidden size-4 text-muted-foreground/40" aria-hidden />
                            </>
                          ) : (
                            <Store className="size-4 text-muted-foreground/40" aria-hidden />
                          )}
                        </div>
                        <div className="min-w-0">
                          <div className="truncate font-medium">{retailer.shopName}</div>
                          {retailer.ownerName && (
                            <div className="truncate text-xs text-muted-foreground">{retailer.ownerName}</div>
                          )}
                        </div>
                      </div>

                      {retailer.phone && (
                        <div className="mb-1 flex items-center gap-1.5 text-sm text-muted-foreground">
                          <Phone className="size-3.5 shrink-0" />
                          <a href={`tel:${retailer.phone}`} className="hover:text-foreground">
                            {retailer.phone}
                          </a>
                        </div>
                      )}

                      {(retailer.addressLine1 || retailer.city) && (
                        <div className="mb-1 text-xs text-muted-foreground">
                          {[retailer.addressLine1, retailer.city, retailer.stateCode, retailer.pincode]
                            .filter(Boolean)
                            .join(', ')}
                        </div>
                      )}

                      <AttendanceLocationLink
                        latitude={retailer.latitude}
                        longitude={retailer.longitude}
                        accuracy={retailer.accuracy}
                      />
                    </div>
                  ))}
                </div>
              )}
            </CardContent>
          </Card>
        </div>
      )}

      {/* ---- Change beat picker — own pool only, active beat disabled ---- */}
      {pickerOpen && data && (
        <BeatChangeSheet
          pool={data.allowedBeatPool}
          activeBeatId={data.activeBeat?.id ?? null}
          pending={requestChange.isPending}
          onCancel={() => setPickerOpen(false)}
          onSubmit={(requestedRouteId, reason) => requestChange.mutate({ requestedRouteId, reason })}
        />
      )}
    </>
  );
}
