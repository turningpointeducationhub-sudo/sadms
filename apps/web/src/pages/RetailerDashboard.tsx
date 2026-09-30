import { formatCurrency, formatNumber, ORDER_STATUS_LABELS, type OrderStatus } from '@sfa/shared';
import { useQuery } from '@tanstack/react-query';
import {
  CheckCircle2, Clock, IndianRupee, MapPin, Package, PackageCheck, Phone, ShoppingCart, Truck,
} from 'lucide-react';
import { Link } from 'react-router-dom';
import {
  Badge, Card, CardContent, CardHeader, CardTitle, EmptyState,
  LoadingBlock, Skeleton, StatCard,
} from '@/components/ui';
import { apiGet } from '@/lib/api';
import { useAuth } from '@/store/auth';

/**
 * The shop's own home page.
 *
 * Retailers previously landed on the admin dashboard, which issues five
 * requests they are not authorised for — the page rendered a grid of zeros.
 * This asks the one question a shop opens the portal to ask: where have my
 * orders got to?
 */

interface RetailerSummary {
  shop: {
    name: string;
    code: string;
    salesExecutive: { name: string; employeeCode: string; phone: string | null } | null;
  };
  orderStatus: {
    pending: number; approved: number; packed: number; dispatched: number;
    outForDelivery: number; delivered: number; cancelled: number; inFlight: number;
  };
  month: { orders: number; spend: number; weightKg: number };
  lifetime: { orders: number; spend: number; weightKg: number };
  credit: {
    limit: number;
    /** Lifetime, never-decreasing total of delivered value — NOT live debt; never used for display below
     * (that was the bug). Kept only because the API still sends it. */
    outstanding: number;
    /** What this shop actually still owes right now, computed server-side (RetailerExposure — see its own
     * docblock), 2026-09-22. This key's mere PRESENCE is the sole signal the whole card below keys off:
     * absent (a backend from before this fix — exactly today's live response shape) means `available` and
     * `usedPercent` are the OLD, wrongly-computed figures (from `outstanding`, never decreasing), so the
     * card shows an explicit unavailable state instead of displaying them. There is no client-side fallback
     * to `outstanding` anywhere below — showing a number computed the old way would be indistinguishable
     * from showing the correct one, which is exactly what must never happen silently. */
    exposure?: number;
    available: number;
    usedPercent: number;
  };
  recentOrders: Array<{
    id: string; orderNumber: string; status: OrderStatus; orderDate: string;
    expectedDate: string | null; totalAmount: number; totalWeightKg: number;
    invoiceNumber: string | null;
  }>;
}

const STATUS_TONE: Record<string, 'success' | 'warning' | 'danger' | 'info' | 'neutral'> = {
  PENDING: 'warning',
  APPROVED: 'info',
  PACKED: 'info',
  DISPATCHED: 'info',
  OUT_FOR_DELIVERY: 'info',
  DELIVERED: 'success',
  CANCELLED: 'danger',
  REJECTED: 'danger',
};

/**
 * The fulfilment journey, in order.
 *
 * Shown as a pipeline rather than a pie because a shop is not asking for a
 * breakdown — it is asking how far along its goods are.
 */
const PIPELINE = [
  {
    key: 'pending', label: 'Awaiting approval', icon: Clock,
    bar: 'from-amber-400 to-amber-600', text: 'text-amber-600 dark:text-amber-400',
    ring: 'border-amber-500/40 bg-amber-500/5',
  },
  {
    key: 'approved', label: 'Approved', icon: CheckCircle2,
    bar: 'from-sky-400 to-sky-600', text: 'text-sky-600 dark:text-sky-400',
    ring: 'border-sky-500/40 bg-sky-500/5',
  },
  {
    key: 'packed', label: 'Packed', icon: PackageCheck,
    bar: 'from-indigo-400 to-indigo-600', text: 'text-indigo-600 dark:text-indigo-400',
    ring: 'border-indigo-500/40 bg-indigo-500/5',
  },
  {
    key: 'dispatched', label: 'Dispatched', icon: Truck,
    bar: 'from-violet-400 to-violet-600', text: 'text-violet-600 dark:text-violet-400',
    ring: 'border-violet-500/40 bg-violet-500/5',
  },
  {
    key: 'outForDelivery', label: 'Out for delivery', icon: MapPin,
    bar: 'from-emerald-400 to-emerald-600', text: 'text-emerald-600 dark:text-emerald-400',
    ring: 'border-emerald-500/40 bg-emerald-500/5',
  },
] as const;

export function RetailerDashboard() {
  const user = useAuth((state) => state.user);

  const summary = useQuery({
    queryKey: ['dashboard', 'my-orders'],
    queryFn: () => apiGet<RetailerSummary>('/dashboard/my-orders'),
  });

  const s = summary.data;
  // The sole gate for the ENTIRE credit card below (value, progress bar, tone, hint) — see credit.exposure's
  // own doc comment on RetailerSummary. A backend from before the 2026-09-22 fix simply omits this key; its
  // `available`/`usedPercent` are present but wrongly computed from the never-decreasing `outstanding`
  // column, so this screen must not display them as if they were current — an unavailable state instead.
  const hasExposure = s !== undefined && typeof s.credit.exposure === 'number';

  return (
    <>
      {/* Same hero treatment as the staff dashboard, leading with the figure a
          shop cares about most: how many orders are still on their way. */}
      <div className="relative mb-5 overflow-hidden rounded-xl border border-border bg-card p-5 animate-rise-in">
        <div className="pointer-events-none absolute inset-0 bg-grid-fade" aria-hidden />
        <div className="relative flex flex-wrap items-end justify-between gap-4">
          <div className="min-w-0">
            <p className="eyebrow text-primary">
              {s?.shop.code ? `${s.shop.code} · ` : ''}
              {new Date().toLocaleDateString('en-IN', { weekday: 'long', day: 'numeric', month: 'long' })}
            </p>
            <h1 className="mt-1.5 truncate text-[26px] font-semibold leading-tight">
              Welcome back, {user?.name?.split(' ')[0] ?? ''}
            </h1>
            <p className="mt-1.5 text-[13px] leading-relaxed text-muted-foreground">
              {s?.shop.name ?? 'Your orders, deliveries and account at a glance.'}
            </p>
          </div>

          <div className="shrink-0 text-right">
            <p className="eyebrow text-muted-foreground">
              Orders on their way
            </p>
            {summary.isLoading ? (
              <Skeleton className="ml-auto mt-1 h-9 w-24" />
            ) : (
              <p className="metric mt-1 text-[32px] text-foreground">
                {formatNumber(s?.orderStatus.inFlight)}
              </p>
            )}
            <p className="mt-1 text-xs text-muted-foreground">
              {formatNumber(s?.orderStatus.delivered)} delivered so far
            </p>
          </div>
        </div>
      </div>

      <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
        <StatCard
          tone={s && s.orderStatus.inFlight > 0 ? 'primary' : 'default'}
          label="Orders in progress"
          value={formatNumber(s?.orderStatus.inFlight)}
          hint={
            s && s.orderStatus.outForDelivery > 0
              ? `${formatNumber(s.orderStatus.outForDelivery)} out for delivery today`
              : `${formatNumber(s?.orderStatus.delivered)} delivered all time`
          }
          icon={<Truck className="size-5" />}
          loading={summary.isLoading}
          index={0}
        />
        <StatCard
          label="Spend this month"
          value={formatCurrency(s?.month.spend)}
          hint={`${formatNumber(s?.month.orders)} orders · ${formatNumber(s?.month.weightKg, 1)} KG`}
          icon={<IndianRupee className="size-5" />}
          loading={summary.isLoading}
          index={1}
        />
        <StatCard
          tone={!hasExposure ? 'default' : s!.credit.usedPercent >= 80 ? 'danger' : 'success'}
          progress={hasExposure ? 100 - s!.credit.usedPercent : null}
          label="Credit available"
          // Never `s?.credit.available` here — on a pre-fix backend that key is present but wrongly
          // computed from the never-decreasing `outstanding` column; showing it would be indistinguishable
          // from the correct figure, which is exactly what must not happen silently. Unavailable instead.
          value={hasExposure ? formatCurrency(s!.credit.available) : '—'}
          hint={
            !hasExposure
              ? 'Not available yet'
              : s!.credit.limit > 0
                ? `${formatCurrency(s!.credit.exposure)} outstanding of ${formatCurrency(s!.credit.limit)}`
                : 'No credit limit set'
          }
          icon={<ShoppingCart className="size-5" />}
          loading={summary.isLoading}
          index={2}
        />
        <StatCard
          label="Lifetime purchases"
          value={formatCurrency(s?.lifetime.spend)}
          hint={`${formatNumber(s?.lifetime.orders)} orders · ${formatNumber(s?.lifetime.weightKg, 1)} KG`}
          icon={<Package className="size-5" />}
          loading={summary.isLoading}
          index={3}
        />
      </div>

      <div className="mt-4 grid gap-4 xl:grid-cols-3">
        {/* ---- Where my orders are ---- */}
        <Card className="xl:col-span-2">
          <CardHeader className="flex-row items-center justify-between gap-2 space-y-0">
            <CardTitle>Where my orders are</CardTitle>
            <Link to="/orders" className="text-xs font-medium text-primary hover:underline">
              View all
            </Link>
          </CardHeader>
          <CardContent className="pt-2">
            {summary.isLoading ? (
              <LoadingBlock />
            ) : (
              <>
                <div className="grid grid-cols-2 gap-2 sm:grid-cols-5">
                  {PIPELINE.map((stage, index) => {
                    const count = s?.orderStatus[stage.key] ?? 0;
                    const active = count > 0;

                    return (
                      <div
                        key={stage.key}
                        className={`group relative overflow-hidden rounded-lg border p-3 text-center transition-all duration-200 ${
                          active
                            ? `${stage.ring} hover:-translate-y-0.5 hover:shadow-md`
                            : 'border-border bg-muted/30'
                        }`}
                        style={{ animation: 'rise-in 0.45s cubic-bezier(0.16,1,0.3,1) both', animationDelay: `${index * 70}ms` }}
                      >
                        {active && (
                          <span className={`absolute inset-x-0 top-0 h-1 bg-gradient-to-r ${stage.bar}`} />
                        )}
                        <stage.icon
                          className={`mx-auto size-4 ${active ? stage.text : 'text-muted-foreground/50'}`}
                        />
                        <p className={`metric mt-1.5 text-[22px] ${active ? stage.text : 'text-muted-foreground/60'}`}>
                          {formatNumber(count)}
                        </p>
                        <p className="mt-1 text-[11px] font-medium leading-tight text-muted-foreground">
                          {stage.label}
                        </p>
                      </div>
                    );
                  })}
                </div>

                {s && s.orderStatus.inFlight === 0 && (
                  <p className="mt-3 text-center text-xs text-muted-foreground">
                    Nothing in progress — every order has been delivered or closed.
                  </p>
                )}
              </>
            )}
          </CardContent>
        </Card>

        {/* ---- Who to call ---- */}
        <Card>
          <CardHeader>
            <CardTitle>Your sales executive</CardTitle>
          </CardHeader>
          <CardContent className="pt-2">
            {summary.isLoading ? (
              <LoadingBlock />
            ) : s?.shop.salesExecutive ? (
              <div className="flex items-center gap-3">
                <span className="grid size-10 shrink-0 place-items-center rounded-full bg-primary/10 text-sm font-semibold text-primary">
                  {s.shop.salesExecutive.name.slice(0, 1)}
                </span>
                <div className="min-w-0">
                  <p className="truncate text-sm font-medium">{s.shop.salesExecutive.name}</p>
                  <p className="truncate text-xs text-muted-foreground">
                    {s.shop.salesExecutive.employeeCode}
                  </p>
                  {s.shop.salesExecutive.phone && (
                    <a
                      href={`tel:${s.shop.salesExecutive.phone}`}
                      className="mt-1 inline-flex items-center gap-1 text-xs font-medium text-primary hover:underline"
                    >
                      <Phone className="size-3" />
                      {s.shop.salesExecutive.phone}
                    </a>
                  )}
                </div>
              </div>
            ) : (
              <EmptyState title="No executive assigned" description="Contact the office to be assigned one." />
            )}
          </CardContent>
        </Card>
      </div>

      {/* ---- Recent orders ---- */}
      <Card className="mt-4">
        <CardHeader>
          <CardTitle>Recent orders</CardTitle>
        </CardHeader>
        <CardContent className="p-0">
          {summary.isLoading ? (
            <LoadingBlock />
          ) : (s?.recentOrders ?? []).length === 0 ? (
            <EmptyState
              title="No orders yet"
              description="Your orders will appear here once you place one."
            />
          ) : (
            <ul className="divide-y divide-border">
              {(s?.recentOrders ?? []).map((order) => (
                <li key={order.id}>
                  <Link
                    to={`/orders/${order.id}`}
                    className="flex items-center gap-3 px-5 py-3 transition-colors hover:bg-muted/60"
                  >
                    <div className="min-w-0 flex-1">
                      <p className="code truncate text-sm font-medium">{order.orderNumber}</p>
                      <p className="truncate text-xs text-muted-foreground">
                        {new Date(order.orderDate).toLocaleDateString('en-IN', {
                          day: '2-digit', month: 'short', year: 'numeric',
                        })}
                        {order.invoiceNumber && ` · ${order.invoiceNumber}`}
                      </p>
                    </div>
                    <Badge tone={STATUS_TONE[order.status] ?? 'neutral'}>
                      {ORDER_STATUS_LABELS[order.status] ?? order.status}
                    </Badge>
                    <div className="w-28 shrink-0 text-right">
                      <p className="text-sm font-semibold tabular">{formatCurrency(order.totalAmount)}</p>
                      <p className="text-xs text-muted-foreground tabular">
                        {formatNumber(order.totalWeightKg, 1)} KG
                      </p>
                    </div>
                  </Link>
                </li>
              ))}
            </ul>
          )}
        </CardContent>
      </Card>
    </>
  );
}
