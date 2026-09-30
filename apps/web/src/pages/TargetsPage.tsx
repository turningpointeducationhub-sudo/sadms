import { formatCurrency, formatNumber } from '@sfa/shared';
import { useQuery } from '@tanstack/react-query';
import { Target } from 'lucide-react';
import {
  Badge, Card, CardContent, CardHeader, CardTitle, EmptyState, LoadingBlock, PageHeader, StatCard,
} from '@/components/ui';
import { apiGet, parseApiError } from '@/lib/api';
import { ErrorState } from '@/components/ui';

interface TargetProgress {
  id: string;
  period: 'DAILY' | 'MONTHLY' | string;
  metric: string;
  salesExecutiveName: string;
  employeeCode: string;
  targetValue: number;
  achievedValue: number;
  remaining: number;
  achievementPercent: number;
  projectedValue: number;
  projectedPercent: number;
  onTrack: boolean;
  incentiveAmount: number;
  incentiveEarned: number;
}

export function TargetsPage() {
  const query = useQuery({
    queryKey: ['targets', 'progress'],
    queryFn: () => apiGet<TargetProgress[]>('/dashboard/target-progress'),
  });

  const rows = query.data ?? [];
  const monthly = rows.filter((row) => row.period === 'MONTHLY');
  const daily = rows.filter((row) => row.period === 'DAILY');

  const totalEarned = rows.reduce((sum, row) => sum + row.incentiveEarned, 0);
  const achievers = monthly.filter((row) => row.achievementPercent >= 100).length;
  const onTrack = monthly.filter((row) => row.onTrack).length;

  return (
    <>
      <PageHeader
        title="Targets & incentives"
        description="Monthly 13,000 KG → ₹15,000 · Daily 500 KG → ₹500"
      />

      <div className="mb-4 grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
        <StatCard
          tone="primary"
          label="Executives tracked"
          value={formatNumber(monthly.length)}
          hint="With an active monthly target"
          loading={query.isLoading}
        />
        <StatCard
          tone="success"
          label="Target achieved"
          value={formatNumber(achievers)}
          hint="At or above 100% this month"
          loading={query.isLoading}
        />
        <StatCard
          tone={onTrack === monthly.length ? 'success' : 'warning'}
          label="On track"
          value={formatNumber(onTrack)}
          hint="Projected to hit target at the current rate"
          loading={query.isLoading}
        />
        <StatCard
          label="Incentive earned"
          value={formatCurrency(totalEarned)}
          hint="Payable on current achievement"
          loading={query.isLoading}
        />
      </div>

      {query.isError ? (
        <ErrorState message={parseApiError(query.error).message} onRetry={() => void query.refetch()} />
      ) : (
        <div className="grid gap-4 xl:grid-cols-2">
          <TargetTable title="Monthly targets" rows={monthly} loading={query.isLoading} />
          <TargetTable title="Today's targets" rows={daily} loading={query.isLoading} />
        </div>
      )}
    </>
  );
}

function TargetTable({ title, rows, loading }: { title: string; rows: TargetProgress[]; loading: boolean }) {
  return (
    <Card>
      <CardHeader>
        <CardTitle>{title}</CardTitle>
      </CardHeader>
      <CardContent className="p-0">
        {loading ? (
          <LoadingBlock />
        ) : rows.length === 0 ? (
          <EmptyState icon={<Target className="size-8" />} title="No targets set" />
        ) : (
          <ul className="divide-y divide-border">
            {rows.map((row) => {
              const percent = Math.min(100, row.achievementPercent);
              const tone =
                row.achievementPercent >= 100 ? 'success' : row.onTrack ? 'info' : 'warning';

              return (
                <li key={row.id} className="px-5 py-3">
                  <div className="mb-2 flex flex-wrap items-center justify-between gap-2">
                    <div className="min-w-0">
                      <p className="truncate text-sm font-medium">{row.salesExecutiveName}</p>
                      <p className="truncate text-xs text-muted-foreground">{row.employeeCode}</p>
                    </div>
                    <div className="flex items-center gap-2">
                      <Badge tone={tone}>{row.achievementPercent.toFixed(1)}%</Badge>
                      {row.incentiveEarned > 0 && (
                        <Badge tone="success">{formatCurrency(row.incentiveEarned)}</Badge>
                      )}
                    </div>
                  </div>

                  {/* Two markers: the solid bar is actual achievement, the
                      dashed line is where the current run-rate projects to.
                      A shortfall is then visible on day 10, not day 30. */}
                  <div className="relative h-2 overflow-hidden rounded-full bg-muted">
                    <div
                      className={
                        row.achievementPercent >= 100
                          ? 'h-full rounded-full bg-success'
                          : row.onTrack
                            ? 'h-full rounded-full bg-primary'
                            : 'h-full rounded-full bg-warning'
                      }
                      style={{ width: `${percent}%` }}
                    />
                  </div>

                  <div className="mt-1.5 flex flex-wrap justify-between gap-x-4 text-xs text-muted-foreground">
                    <span className="tabular">
                      {formatNumber(row.achievedValue, 1)} / {formatNumber(row.targetValue, 0)} KG
                    </span>
                    <span className="tabular">
                      {row.remaining > 0 ? `${formatNumber(row.remaining, 1)} KG to go` : 'Target met'}
                      {' · '}
                      projected {row.projectedPercent.toFixed(0)}%
                    </span>
                  </div>
                </li>
              );
            })}
          </ul>
        )}
      </CardContent>
    </Card>
  );
}
