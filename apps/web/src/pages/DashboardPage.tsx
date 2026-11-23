import { formatCurrency, formatNumber, type OrderStatus } from '@sfa/shared';
import { useQuery } from '@tanstack/react-query';
import {
  CalendarCheck, ClipboardCheck, IndianRupee, Package, ReceiptIndianRupee, ShoppingCart, Store, TrendingUp, Users, Weight,
} from 'lucide-react';
import {
  Area, AreaChart, Bar, BarChart, CartesianGrid, Cell, Legend,
  Pie, PieChart, ResponsiveContainer, Tooltip, XAxis, YAxis,
} from 'recharts';
import type { ReactNode } from 'react';
import { Link, Navigate } from 'react-router-dom';
import { IncentiveStatusCard } from '@/components/IncentiveStatusCard';
import {
  Card, CardContent, CardHeader, CardTitle, EmptyState,
  LoadingBlock, Skeleton, StatCard,
} from '@/components/ui';
import { apiGet } from '@/lib/api';
import { screenLocale, statusLabel, translate, useLanguage, useT } from '@/i18n';
import { RetailerDashboard } from '@/pages/RetailerDashboard';
import { useAuth } from '@/store/auth';

/**
 * Admin / executive dashboard.
 *
 * Each panel is its own query so a slow one does not block the rest of the
 * page — the headline tiles paint while the charts are still loading, which
 * matters on a field connection.
 */

interface Summary {
  today: { ordersReceived: number; ordersBilled: number; sales: number; weightKg: number; units: number };
  /** P24 — executive only (null for admin): orders they placed today (IST) that the office has approved. */
  todayApproved?: { orders: number; value: number } | null;
  /**
   * P32 — SUPER_ADMIN: orders salespeople booked today (IST), any status, any salesperson.
   * P43 — SALES_EXECUTIVE: the same figures for the orders THEY booked only. Null for other roles (and from a server older than P43).
   */
  todayBookings?: { date: string; orders: number; value: number } | null;
  month: { ordersReceived: number; ordersBilled: number; sales: number; weightKg: number; units: number };
  lifetime: { orders: number; revenue: number; weightKg: number; units: number };
  orderStatus: { pending: number; approved: number; delivered: number; cancelled: number };
  approvedPurchaseOrders: { count: number; value: number; weightKg: number; awaitingPack: number };
  retailers: number;
  products: { active: number; total: number; lowStock: number };
  salesExecutives: { active: number; total: number };
  momChange: {
    sales: number | null; weightKg: number | null;
    orders: number | null; approvedPurchaseOrders: number | null;
  };
  previousMonth: { sales: number; weightKg: number; orders: number; approvedPurchaseOrders: number };
}

interface TrendPoint {
  date: string;
  orders: number;
  revenue: number;
  weightKg: number;
}

interface TopPerformers {
  topProducts: Array<{ productId: string; name: string; sku: string; quantity: number; weightKg: number; revenue: number }>;
  topRetailers: Array<{ retailerId: string; shopName: string; code: string; city: string; orders: number; revenue: number }>;
  topExecutives: Array<{ salesExecutiveId: string; name: string; employeeCode: string; orders: number; revenue: number; weightKg: number }>;
  statusBreakdown: Array<{ status: OrderStatus; count: number }>;
}

interface TargetProgress {
  id: string;
  period: string;
  salesExecutiveName: string;
  employeeCode: string;
  targetValue: number;
  achievedValue: number;
  remaining: number;
  achievementPercent: number;
  projectedPercent: number;
  onTrack: boolean;
  incentiveAmount: number;
  incentiveEarned: number;
}

/**
 * Categorical palette.
 *
 * Ordered so adjacent slices stay distinguishable, and chosen to remain
 * separable for the ~8% of men with red-green colour vision deficiency —
 * status charts are exactly where a misread colour costs something.
 */
const STATUS_COLORS: Record<string, string> = {
  PENDING: '#c2803a',
  APPROVED: '#2f6f9f',
  PACKED: '#4a90c2',
  DISPATCHED: '#6ba8d4',
  OUT_FOR_DELIVERY: '#8bc0e3',
  DELIVERED: '#1a7f4b',
  CANCELLED: '#b3261e',
  REJECTED: '#8f1e17',
};

function ChartTooltip({ active, payload, label, total }: {
  active?: boolean;
  payload?: Array<{ name: string; value: number; color: string }>;
  label?: string;
  /** Total of the pie's values; when provided the tooltip appends a dynamic percentage. */
  total?: number;
}) {
  if (!active || !payload?.length) return null;

  return (
    <div className="rounded-md border border-border bg-popover p-2.5 text-xs shadow-lg">
      {label && <p className="mb-1 font-medium">{label}</p>}
      {payload.map((entry) => {
        const count = Number(entry.value) || 0;
        const percentage =
          typeof total === 'number' && total > 0
            ? Math.round((count / total) * 100)
            : null;
        return (
          <p key={entry.name} className="flex items-center gap-1.5">
            <span className="size-2 rounded-full" style={{ background: entry.color }} />
            <span className="text-muted-foreground">{entry.name}:</span>
            <span className="font-medium tabular">
              {entry.name.toLowerCase().includes('revenue')
                ? formatCurrency(entry.value)
                : formatNumber(entry.value, entry.name.toLowerCase().includes('kg') ? 1 : 0)}
            </span>
            {percentage !== null && (
              <span className="text-muted-foreground">({percentage}%)</span>
            )}
          </p>
        );
      })}
    </div>
  );
}

/**
 * P32 — a StatCard that opens the Orders list on its booking date (salesperson bookings, all statuses). While the summary
 * is loading it shows the card's skeleton; when the summary failed it shows "—" and says so, and is not a link.
 */
function BookingCard({
  date, label, value, hint, icon, loading, failed, index, errorHint = "Couldn't load bookings. Refresh to try again.", wrap = false, link = true,
}: {
  date: string | undefined;
  label: string;
  value: string;
  hint: string;
  icon: ReactNode;
  loading: boolean;
  failed: boolean;
  index: number;
  /** P43 — the executive's cards pass translated text; the Admin cards keep the P32 English defaults. */
  errorHint?: string;
  wrap?: boolean;
  /** P43 — false for the executive's cards: the Orders list does not apply the booker filter to them, so no drill-down. */
  link?: boolean;
}) {
  if (failed && !loading) {
    return (
      <StatCard
        tone="danger"
        label={label}
        wrapLabel={wrap}
        value="—"
        hint={errorHint}
        wrapHint
        icon={icon}
        index={index}
      />
    );
  }

  const card = <StatCard label={label} wrapLabel={wrap} value={value} hint={hint} wrapHint icon={icon} loading={loading} index={index} />;
  if (!date || !link) return card;

  return (
    <Link
      to={`/orders?bookedOn=${date}&bookedBy=SALES_EXECUTIVE`}
      aria-label={`${label}: ${value}. Open orders booked today`}
      className="block rounded-lg focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2"
    >
      {card}
    </Link>
  );
}

/**
 * Picks the dashboard for the signed-in role.
 *
 * A separate component per role rather than one component branching inside
 * itself: every query in StaffDashboard is admin/executive-only at the API, so
 * a shop rendering that shell issued five requests it is not authorised for
 * and painted a grid of zeros. Splitting also keeps the hooks unconditional —
 * an early `return` above a `useQuery` crashes React the moment `user` arrives
 * on a later render than the first.
 */
export function DashboardPage() {
  const role = useAuth((state) => state.user?.role);

  if (role === 'RETAILER') return <RetailerDashboard />;

  /*
   * Vehicle Planning Phase 5D — the real Driver Dashboard now exists at
   * /driver (DriverDashboardPage), a dedicated route rather than a
   * component rendered inline here — falling through to StaffDashboard
   * below would fire SUPER_ADMIN/SALES_EXECUTIVE-only queries a driver has
   * no access to, so this still has to branch before any of those hooks
   * run, exactly as the RETAILER branch above does.
   */
  if (role === 'DRIVER') {
    return <Navigate to="/driver" replace />;
  }

  return <StaffDashboard />;
}

function StaffDashboard() {
  // P30 — Hindi/Marathi tile labels and hints are longer: wrap them instead of clipping (English keeps today's layout)
  const wrapText = useLanguage((s) => s.lang) !== 'en';
  const t = useT();
  const user = useAuth((state) => state.user);
  const isExecutive = user?.role === 'SALES_EXECUTIVE';

  const summary = useQuery({
    queryKey: ['dashboard', 'summary'],
    queryFn: () => apiGet<Summary>('/dashboard/summary'),
  });

  const trend = useQuery({
    queryKey: ['dashboard', 'trend'],
    queryFn: () => apiGet<TrendPoint[]>('/dashboard/sales-trend', { days: 30 }),
  });

  const performers = useQuery({
    queryKey: ['dashboard', 'top'],
    queryFn: () => apiGet<TopPerformers>('/dashboard/top-performers'),
  });

  const targets = useQuery({
    queryKey: ['dashboard', 'targets'],
    queryFn: () => apiGet<TargetProgress[]>('/dashboard/target-progress'),
  });

  const s = summary.data;

  const trendData = (trend.data ?? []).map((point) => ({
    ...point,
    label: new Date(point.date).toLocaleDateString(screenLocale(), { day: '2-digit', month: 'short' }),
  }));

  const statusData = (performers.data?.statusBreakdown ?? []).map((row) => ({
    name: statusLabel(row.status),
    value: row.count,
    color: STATUS_COLORS[row.status] ?? '#94a3b8',
  }));

  // Dynamic total of every visible slice — never hard-coded, safe at zero.
  const statusTotal = statusData.reduce(
    (sum, item) => sum + (Number(item.value) || 0),
    0,
  );

  return (
    <>
      {/*
        Hero band.

        Carries the one figure worth leading with — this month's sales and its
        movement — so the page answers its main question before the reader's
        eye reaches the tiles. Decoration is confined to the backdrop; nothing
        here is styled in a way that competes with the numbers.
      */}
      <div className="relative mb-5 overflow-hidden rounded-xl border border-border bg-card p-5 animate-rise-in">
        <div className="pointer-events-none absolute inset-0 bg-grid-fade" aria-hidden />
        <div className="relative flex flex-wrap items-end justify-between gap-4">
          <div className="min-w-0">
            <p className="eyebrow text-primary">
              {new Date().toLocaleDateString(screenLocale(), { weekday: 'long', day: 'numeric', month: 'long' })}
            </p>
            <h1 className="mt-1.5 truncate text-[26px] font-semibold leading-tight">
              {t('dash.welcome', { name: user?.name?.split(' ')[0] ?? '' })}
            </h1>
            <p className="mt-1.5 text-[13px] leading-relaxed text-muted-foreground">
              {isExecutive
                ? t('dash.subtitleMine')
                : t('dash.subtitleAll')}
            </p>
          </div>

          <div className="shrink-0 text-right">
            <p className="eyebrow text-muted-foreground">
              {t('dash.salesThisMonth')}
            </p>
            {summary.isLoading ? (
              <Skeleton className="ml-auto mt-1 h-9 w-40" />
            ) : (
              <p className="metric mt-1 text-[32px] text-foreground">
                {formatCurrency(s?.month.sales)}
              </p>
            )}
            <p className="mt-1 text-xs text-muted-foreground">
              {t('dash.kgDelivered', { n: formatNumber(s?.month.weightKg, 1) })}
            </p>
          </div>
        </div>
      </div>

      {/*
        Headline tiles.

        The lead row answers the four questions an admin opens this page to ask:
        how big is the field team, how big is the catalogue, what did we sell
        this month, and how much did we commit to. An executive gets a
        territory-shaped row instead — "active sales persons" has no meaningful
        answer scoped to one rep's own book, so it is not shown to them.
      */}
      <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
        {isExecutive ? (
          /*
            P24 — orders this executive placed today and the office approved,
            at their order value. Not "billed": the tax invoice is raised only
            at dispatch.
          */
          <StatCard
            tone="primary"
            label={t('dash.todayApproved')}
            wrapLabel={wrapText}
            value={formatCurrency(s?.todayApproved?.value)}
            hint={t(s?.todayApproved?.orders === 1 ? 'dash.todayApprovedHint1' : 'dash.todayApprovedHint', { n: formatNumber(s?.todayApproved?.orders) })}
            wrapHint
            icon={<IndianRupee className="size-5" />}
            loading={summary.isLoading}
          />
        ) : (
          <StatCard
            tone="primary"
            label="Active sales persons"
            value={formatNumber(s?.salesExecutives.active)}
            hint={
              s && s.salesExecutives.total > s.salesExecutives.active
                ? `${formatNumber(s.salesExecutives.total - s.salesExecutives.active)} inactive · ${formatNumber(s.salesExecutives.total)} on record`
                : 'All executives active'
            }
            icon={<Users className="size-5" />}
            loading={summary.isLoading}
            progress={s ? (s.salesExecutives.active / Math.max(1, s.salesExecutives.total)) * 100 : null}
            index={0}
          />
        )}
        <StatCard
          tone={s && s.products.lowStock > 0 ? 'danger' : 'default'}
          label={t('dash.totalProducts')}
          value={formatNumber(s?.products.active)}
          hint={
            s && s.products.lowStock > 0
              ? t('dash.productsLow', { low: formatNumber(s.products.lowStock), total: formatNumber(s.products.total) })
              : t('dash.productsOk', { total: formatNumber(s?.products.total) })
          }
          icon={<Package className="size-5" />}
          loading={summary.isLoading}
          wrapLabel={wrapText}
          wrapHint={wrapText}
          index={1}
        />
        <StatCard
          tone="success"
          label={t('dash.monthlySale')}
          value={formatCurrency(s?.month.sales)}
          hint={
            s && s.previousMonth.sales > 0
              ? t('dash.monthlyVsLast', { kg: formatNumber(s.month.weightKg, 1), last: formatCurrency(s.previousMonth.sales) })
              : t('dash.monthlyApproved', { kg: formatNumber(s?.month.weightKg, 1), n: formatNumber(s?.month.ordersBilled) })
          }
          icon={<TrendingUp className="size-5" />}
          loading={summary.isLoading}
          trend={s?.momChange.sales}
          wrapLabel={wrapText}
          wrapHint={wrapText}
          index={2}
        />
        <StatCard
          tone={s && s.approvedPurchaseOrders.awaitingPack > 0 ? 'warning' : 'default'}
          label={t('dash.approvedBills')}
          value={formatNumber(s?.approvedPurchaseOrders.count)}
          hint={
            s && s.approvedPurchaseOrders.awaitingPack > 0
              ? t('dash.awaitingPack', { value: formatCurrency(s.approvedPurchaseOrders.value), n: formatNumber(s.approvedPurchaseOrders.awaitingPack) })
              : t('dash.approvedThisMonth', { value: formatCurrency(s?.approvedPurchaseOrders.value) })
          }
          icon={<ClipboardCheck className="size-5" />}
          loading={summary.isLoading}
          trend={s?.momChange.approvedPurchaseOrders}
          wrapLabel={wrapText}
          wrapHint={wrapText}
          index={3}
        />
      </div>

      <div className="mt-3 grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
        {/*
          Executives already have "Today's sales" in the hero slot of the
          grid above (isExecutive branch, index 0) — repeating it here
          duplicated the card for them. Admins have no equivalent tile
          above (theirs is "Active sales persons"), so it stays here for
          admin only rather than being dropped or hidden with CSS.
        */}
        {!isExecutive && (
          <StatCard
            label="Today's sales"
            value={formatCurrency(s?.today.sales)}
            hint={`${formatNumber(s?.today.weightKg, 1)} KG · ${formatNumber(s?.today.ordersReceived)} received · ${formatNumber(s?.today.ordersBilled)} approved`}
            wrapHint
            icon={<IndianRupee className="size-5" />}
            loading={summary.isLoading}
            index={4}
          />
        )}
        <StatCard
          tone={s && s.orderStatus.pending > 0 ? 'warning' : 'default'}
          label={isExecutive ? t('dash.pendingBills') : t('dash.pendingApproval')}
          value={formatNumber(s?.orderStatus.pending)}
          hint={t('dash.deliveredCancelled', { d: formatNumber(s?.orderStatus.delivered), c: formatNumber(s?.orderStatus.cancelled) })}
          icon={<ShoppingCart className="size-5" />}
          loading={summary.isLoading}
          wrapLabel={wrapText}
          wrapHint={wrapText}
          index={5}
        />
        <StatCard
          label={t('dash.activeRetailers')}
          value={formatNumber(s?.retailers)}
          hint={isExecutive ? t('dash.assignedToYou') : t('dash.acrossBeats')}
          icon={<Store className="size-5" />}
          loading={summary.isLoading}
          wrapLabel={wrapText}
          wrapHint={wrapText}
          index={6}
        />
        <StatCard
          label={t('dash.lifetime')}
          value={formatCurrency(s?.lifetime.revenue)}
          hint={t('dash.lifetimeHint', { kg: formatNumber(s?.lifetime.weightKg, 1), n: formatNumber(s?.lifetime.orders) })}
          icon={<Weight className="size-5" />}
          loading={summary.isLoading}
          wrapLabel={wrapText}
          wrapHint={wrapText}
          index={7}
        />
      </div>

      {/*
        P32 — Today's Bookings. Admin only: every order a salesperson booked today (IST) — any salesperson, active or
        not; admin- and retailer-placed orders excluded — in every status, at its saved order total: bookings taken,
        not completed sales (that is "Today's sales" above). Both cards open the Orders list on the same booking date
        and scope, which the server counts with the identical rule. A failed summary shows an error, never a 0.
      */}
      {!isExecutive && (
        <div className="mt-3 grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
          <BookingCard
            date={s?.todayBookings?.date}
            label="Today's Bookings"
            value={formatNumber(s?.todayBookings?.orders)}
            hint="All sales personnel · All statuses"
            icon={<CalendarCheck className="size-5" />}
            loading={summary.isLoading}
            failed={summary.isError || (!!s && !s.todayBookings)}
            index={8}
          />
          <BookingCard
            date={s?.todayBookings?.date}
            label="Today's Booking Amount"
            value={formatCurrency(s?.todayBookings?.value)}
            hint="Total booking value · All statuses"
            icon={<ReceiptIndianRupee className="size-5" />}
            loading={summary.isLoading}
            failed={summary.isError || (!!s && !s.todayBookings)}
            index={9}
          />
        </div>
      )}

      {/*
        P43 — the executive's own Today's Bookings. Same rule as the Admin cards above (IST day on the order's creation
        time, every status, saved order total) limited by the server to orders THIS executive booked. Loading shows the
        card skeleton; a failed request (or a server that sends no figure) shows an error and "—", never 0 / ₹0.00.
        Order success invalidates ['dashboard'] (NewOrderPage), so the figures refetch when the dashboard is shown again.
      */}
      {isExecutive && (
        <div className="mt-3 grid gap-3 sm:grid-cols-2 xl:grid-cols-4" data-testid="se-booking-cards">
          <BookingCard
            date={s?.todayBookings?.date}
            label={t('dash.todayBookings')}
            value={formatNumber(s?.todayBookings?.orders)}
            hint={t('dash.todayBookingsHint')}
            icon={<CalendarCheck className="size-5" />}
            loading={summary.isLoading}
            failed={summary.isError || (!!s && !s.todayBookings)}
            errorHint={t('dash.bookingsError')}
            wrap
            link={false}
            index={8}
          />
          <BookingCard
            date={s?.todayBookings?.date}
            label={t('dash.todayBookingAmount')}
            value={formatCurrency(s?.todayBookings?.value)}
            hint={t('dash.todayBookingAmountHint')}
            icon={<ReceiptIndianRupee className="size-5" />}
            loading={summary.isLoading}
            failed={summary.isError || (!!s && !s.todayBookings)}
            errorHint={t('dash.bookingsError')}
            wrap
            link={false}
            index={9}
          />
        </div>
      )}

      {/* ---- Charts ---- */}
      <div className="mt-4 grid gap-4 xl:grid-cols-3">
        <Card className="xl:col-span-2">
          <CardHeader>
            <CardTitle>{t('dash.trend')}</CardTitle>
          </CardHeader>
          <CardContent className="pt-2">
            {trend.isLoading ? (
              <LoadingBlock />
            ) : (
              <ResponsiveContainer width="100%" height={280}>
                <AreaChart data={trendData} margin={{ top: 8, right: 8, left: 0, bottom: 0 }}>
                  <defs>
                    <linearGradient id="revenueFill" x1="0" y1="0" x2="0" y2="1">
                      <stop offset="5%" stopColor="hsl(var(--primary))" stopOpacity={0.45} />
                      <stop offset="95%" stopColor="hsl(var(--primary))" stopOpacity={0.02} />
                    </linearGradient>
                    <linearGradient id="revenueStroke" x1="0" y1="0" x2="1" y2="0">
                      <stop offset="0%" stopColor="hsl(var(--primary))" />
                      <stop offset="100%" stopColor="#10b981" />
                    </linearGradient>
                  </defs>
                  <CartesianGrid strokeDasharray="3 3" stroke="hsl(var(--border))" vertical={false} />
                  <XAxis
                    dataKey="label"
                    tick={{ fontSize: 11, fill: 'hsl(var(--muted-foreground))' }}
                    axisLine={false}
                    tickLine={false}
                    interval="preserveStartEnd"
                    minTickGap={24}
                  />
                  <YAxis
                    tick={{ fontSize: 11, fill: 'hsl(var(--muted-foreground))' }}
                    axisLine={false}
                    tickLine={false}
                    width={64}
                    tickFormatter={(value: number) =>
                      value >= 100000 ? `${(value / 100000).toFixed(1)}L` : `${Math.round(value / 1000)}k`
                    }
                  />
                  <Tooltip content={<ChartTooltip />} />
                  <Area
                    type="monotone"
                    dataKey="revenue"
                    name="Revenue"
                    stroke="url(#revenueStroke)"
                    strokeWidth={2.5}
                    fill="url(#revenueFill)"
                    dot={false}
                    activeDot={{ r: 5, strokeWidth: 2, stroke: 'hsl(var(--card))' }}
                  />
                </AreaChart>
              </ResponsiveContainer>
            )}
          </CardContent>
        </Card>

        <Card>
          <CardHeader>
            <CardTitle>{t('dash.statusThisMonth')}</CardTitle>
          </CardHeader>
          <CardContent className="pt-2">
            {performers.isLoading ? (
              <LoadingBlock />
            ) : statusData.length === 0 ? (
              <EmptyState title={t('dash.noOrdersMonth')} />
            ) : (
              <ResponsiveContainer width="100%" height={280}>
                <PieChart>
                  <Pie
                    data={statusData}
                    dataKey="value"
                    nameKey="name"
                    innerRadius={58}
                    outerRadius={92}
                    paddingAngle={2}
                    strokeWidth={0}
                    /*
                     * Outside labels + connector lines are what made this
                     * unreadable on a narrow phone card: 5-7 status slices all
                     * competing for radial space around a ~185px circle
                     * overlapped and clipped against the card edge. A label
                     * centred inside its own slice's ring band can never
                     * collide with its neighbour or the card boundary — the
                     * count+percentage detail this used to spell out is a tap
                     * away in the tooltip already wired up below.
                     */
                    labelLine={false}
                    label={(props: {
                      cx: number; cy: number; midAngle: number;
                      innerRadius: number; outerRadius: number; value?: number | string;
                    }) => {
                      const { cx, cy, midAngle, innerRadius, outerRadius } = props;
                      const count = Number(props.value) || 0;
                      const percentage = statusTotal > 0
                        ? Math.round((count / statusTotal) * 100)
                        : 0;

                      // A 0% sliver has no room for its own label and nothing
                      // useful to say that the tooltip doesn't already cover.
                      if (percentage <= 0) return null;

                      const radian = Math.PI / 180;
                      const radius = innerRadius + (outerRadius - innerRadius) / 2;
                      const x = cx + radius * Math.cos(-midAngle * radian);
                      const y = cy + radius * Math.sin(-midAngle * radian);

                      return (
                        <text
                          x={x}
                          y={y}
                          textAnchor="middle"
                          dominantBaseline="central"
                          fill="#ffffff"
                          fontSize={12}
                          fontWeight={700}
                        >
                          {percentage}%
                        </text>
                      );
                    }}
                  >
                    {statusData.map((entry) => (
                      <Cell key={entry.name} fill={entry.color} />
                    ))}
                  </Pie>
                  <Tooltip content={<ChartTooltip total={statusTotal} />} />
                  <Legend
                    verticalAlign="bottom"
                    iconType="circle"
                    iconSize={8}
                    formatter={(value: string) => <span className="text-xs text-muted-foreground">{value}</span>}
                  />
                </PieChart>
              </ResponsiveContainer>
            )}
          </CardContent>
        </Card>
      </div>

      {/* ---- Incentive status ---- */}
      <div className="mt-4 grid gap-4 xl:grid-cols-3">
        <div className="xl:col-span-1">
          <IncentiveStatusCard isExecutive={isExecutive} />
        </div>

        {/* ---- Target achievement ---- */}
        <Card className="xl:col-span-2">
        <CardHeader>
          <CardTitle>{t('dash.targetTitle')}</CardTitle>
        </CardHeader>
        <CardContent className="pt-2">
          {targets.isLoading ? (
            <LoadingBlock />
          ) : (targets.data ?? []).filter((t) => t.period === 'MONTHLY').length === 0 ? (
            <EmptyState title={t('dash.noTargets')} description={t('dash.noTargetsHint')} />
          ) : (
            <ResponsiveContainer width="100%" height={260}>
              <BarChart
                data={(targets.data ?? [])
                  .filter((t) => t.period === 'MONTHLY')
                  .map((t) => ({
                    name: t.salesExecutiveName.split(' ')[0],
                    Achieved: t.achievedValue,
                    Remaining: Math.max(0, t.targetValue - t.achievedValue),
                  }))}
                margin={{ top: 8, right: 8, left: 0, bottom: 0 }}
              >
                <CartesianGrid strokeDasharray="3 3" stroke="hsl(var(--border))" vertical={false} />
                <XAxis dataKey="name" tick={{ fontSize: 11, fill: 'hsl(var(--muted-foreground))' }} axisLine={false} tickLine={false} />
                <YAxis
                  tick={{ fontSize: 11, fill: 'hsl(var(--muted-foreground))' }}
                  axisLine={false}
                  tickLine={false}
                  width={56}
                  tickFormatter={(value: number) => `${Math.round(value / 1000)}k`}
                />
                <Tooltip content={<ChartTooltip />} />
                <Legend iconType="circle" iconSize={8} formatter={(v: string) => <span className="text-xs text-muted-foreground">{v}</span>} />
                {/* Stacked so the full bar height is always the 13,000 KG target,
                    making "how far from goal" readable at a glance. */}
                <defs>
                  <linearGradient id="achievedFill" x1="0" y1="1" x2="0" y2="0">
                    <stop offset="0%" stopColor="hsl(var(--primary))" />
                    <stop offset="100%" stopColor="#10b981" />
                  </linearGradient>
                </defs>
                <Bar dataKey="Achieved" name={t('dash.achieved')} stackId="a" fill="url(#achievedFill)" radius={[0, 0, 3, 3]} />
                <Bar dataKey="Remaining" name={t('dash.remaining')} stackId="a" fill="hsl(var(--muted))" radius={[3, 3, 0, 0]} />
              </BarChart>
            </ResponsiveContainer>
          )}
        </CardContent>
        </Card>
      </div>

      {/* ---- Leaderboards ----
          grid-cols-1 = minmax(0, 1fr): without it the phone layout's implicit `auto` column grew to the longest
          product / shop name (Devanagari catalogue names), widening the whole page past 360 px (P23). */}
      <div className="mt-4 grid grid-cols-1 gap-4 xl:grid-cols-3">
        <LeaderCard
          title={t('dash.topProducts')}
          loading={performers.isLoading}
          rows={(performers.data?.topProducts ?? []).map((p) => ({
            key: p.productId,
            primary: p.name,
            secondary: p.sku,
            value: formatCurrency(p.revenue),
            meta: `${formatNumber(p.quantity)} units`,
          }))}
        />
        <LeaderCard
          title={t('dash.topRetailers')}
          loading={performers.isLoading}
          rows={(performers.data?.topRetailers ?? []).map((r) => ({
            key: r.retailerId,
            primary: r.shopName,
            secondary: `${r.code}${r.city ? ` · ${r.city}` : ''}`,
            value: formatCurrency(r.revenue),
            meta: `${formatNumber(r.orders)} orders`,
          }))}
        />
        <LeaderCard
          title={t('dash.topExecutives')}
          loading={performers.isLoading}
          rows={(performers.data?.topExecutives ?? []).map((e) => ({
            key: e.salesExecutiveId,
            primary: e.name,
            secondary: e.employeeCode,
            value: `${formatNumber(e.weightKg, 1)} KG`,
            meta: formatCurrency(e.revenue),
          }))}
        />
      </div>
    </>
  );
}

function LeaderCard({
  title,
  rows,
  loading,
}: {
  title: string;
  loading: boolean;
  rows: Array<{ key: string; primary: string; secondary: string; value: string; meta: string }>;
}) {
  return (
    <Card className="min-w-0">
      <CardHeader>
        <CardTitle>{title}</CardTitle>
      </CardHeader>
      <CardContent className="p-0">
        {loading ? (
          <LoadingBlock />
        ) : rows.length === 0 ? (
          <EmptyState title={translate('dash.noData')} />
        ) : (
          <ul className="divide-y divide-border">
            {rows.map((row, index) => (
              <li
                key={row.key}
                className="flex items-center gap-3 px-5 py-2.5 transition-colors hover:bg-muted/60"
              >
                {/*
                  Medal colours for the top three, then a plain chip. Rank is
                  the point of a leaderboard, so it gets the one piece of
                  decoration on the row.
                */}
                <span
                  className={
                    'grid size-6 shrink-0 place-items-center rounded-md text-[11px] font-bold ' +
                    (index === 0
                      ? 'bg-gradient-to-br from-amber-400 to-amber-600 text-white shadow-sm shadow-amber-500/30'
                      : index === 1
                        ? 'bg-gradient-to-br from-slate-300 to-slate-500 text-white'
                        : index === 2
                          ? 'bg-gradient-to-br from-orange-400 to-orange-700 text-white'
                          : 'bg-muted text-muted-foreground')
                  }
                >
                  {index + 1}
                </span>
                <div className="min-w-0 flex-1">
                  {/* Wraps instead of cutting: long Devanagari product names stay readable on phones (P23). */}
                  <p className="break-words text-sm font-medium">{row.primary}</p>
                  <p className="truncate text-xs text-muted-foreground">{row.secondary}</p>
                </div>
                <div className="shrink-0 text-right">
                  <p className="text-sm font-semibold tabular">{row.value}</p>
                  <p className="text-xs text-muted-foreground tabular">{row.meta}</p>
                </div>
              </li>
            ))}
          </ul>
        )}
      </CardContent>
    </Card>
  );
}
