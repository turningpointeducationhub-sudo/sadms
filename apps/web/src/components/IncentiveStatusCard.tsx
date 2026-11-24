import { formatCurrency, formatNumber } from '@sfa/shared';
import { useQuery } from '@tanstack/react-query';
import * as React from 'react';
import { CalendarCheck, Coins, Target, TrendingUp } from 'lucide-react';
import { Link } from 'react-router-dom';
import {
  Card, CardContent, CardHeader, CardTitle, EmptyState, LoadingBlock,
} from '@/components/ui';
import { translate, useT } from '@/i18n';
import { apiGet } from '@/lib/api';

/**
 * Incentive status, for the dashboard.
 *
 * Two audiences, one endpoint. A rep wants to know what they have earned and
 * what is still within reach this month; an admin wants the wage bill and who
 * is driving it. Both are views of the same month's calculation, so they share
 * a query rather than each getting a bespoke endpoint that could drift.
 *
 * `includeUnearned` is what makes this a *status* card rather than a payout
 * list: a scheme still 1,800 KG short pays nothing, and that is exactly the
 * number worth putting in front of the person who can still close the gap.
 */

interface Contribution {
  ruleId: string;
  ruleName: string;
  basis: string;
  scopeLabel: string;
  rate: number;
  threshold: number | null;
  qualifyingPeriods: number | null;
  periodsWithSales: number | null;
  longestStreak: number | null;
  qualifyingPeriodKeys: string[];
  bestPeriodValue: number | null;
  shortfall: number | null;
  earned: boolean;
  amount: number;
  capped: boolean;
}

interface ExecutiveIncentive {
  salesExecutiveId: string;
  name: string;
  employeeCode: string;
  totalWeightKg: number;
  totalIncentive: number;
  contributions: Contribution[];
}

interface IncentiveResult {
  executives: ExecutiveIncentive[];
  totals: { incentive: number; weightKg: number };
}

/** Period wording, so a daily scheme does not read "1 periods". */
function periodNoun(basis: string, ruleName: string, count: number): string {
  const daily = /daily|day/i.test(ruleName);

  if (basis !== 'THRESHOLD') return translate(count === 1 ? 'inc.time' : 'inc.times');

  return translate(daily ? (count === 1 ? 'inc.day' : 'inc.days') : count === 1 ? 'inc.month' : 'inc.months');
}

function ProgressBar({ value, max, tone }: { value: number; max: number; tone: 'primary' | 'success' }) {
  // Clamped so an over-achiever does not render a bar wider than its track.
  const percent = max > 0 ? Math.min(100, (value / max) * 100) : 0;

  return (
    <div
      className="h-2 w-full overflow-hidden rounded-full bg-muted"
      role="progressbar"
      aria-valuenow={Math.round(percent)}
      aria-valuemin={0}
      aria-valuemax={100}
    >
      <div
        className={`h-full rounded-full bg-gradient-to-r transition-all duration-700 ${
          tone === 'success' ? 'from-emerald-500 to-teal-400' : 'from-primary to-sky-400'
        }`}
        style={{ width: `${percent}%` }}
      />
    </div>
  );
}

function ContributionRow({ row }: { row: Contribution }) {
  const t = useT();
  const isThreshold = row.basis === 'THRESHOLD';
  const daily = isThreshold && (row.qualifyingPeriods ?? 0) >= 0 && /daily|day/i.test(row.ruleName);

  return (
    <li className="px-5 py-3">
      <div className="flex items-start gap-3">
        <span className={`mt-0.5 shrink-0 rounded-md p-1.5 ${row.earned ? 'bg-emerald-600/10 text-emerald-700 dark:text-emerald-400' : 'bg-muted text-muted-foreground'}`}>
          {daily ? <CalendarCheck className="size-4" /> : isThreshold ? <Target className="size-4" /> : <TrendingUp className="size-4" />}
        </span>

        <div className="min-w-0 flex-1">
          <div className="flex items-baseline justify-between gap-2">
            <p className="truncate text-sm font-medium">{row.ruleName}</p>
            <p className={`shrink-0 text-sm font-semibold tabular ${row.earned ? '' : 'text-muted-foreground'}`}>
              {formatCurrency(row.amount)}
            </p>
          </div>

          {isThreshold && row.threshold !== null ? (
            <>
              <p className="mt-0.5 text-xs text-muted-foreground">
                {row.earned ? (
                  <>
                    {t('inc.cleared', { kg: formatNumber(row.threshold, 0) })}{' '}
                    <span className="font-medium text-foreground">
                      {formatNumber(row.qualifyingPeriods ?? 0)}{' '}
                      {periodNoun(row.basis, row.ruleName, row.qualifyingPeriods ?? 0)}
                    </span>
                    {' · '}
                    {t('inc.each', { rate: formatCurrency(row.rate) })}
                    {daily && (row.longestStreak ?? 0) > 1 && ` · ${t('inc.bestRun', { n: row.longestStreak ?? 0 })}`}
                  </>
                ) : (
                  <>
                    <span className="font-medium text-foreground">
                      {t('inc.toGo', { kg: formatNumber(row.shortfall ?? 0, 0) })}
                    </span>
                    {' '}{t('inc.forRate', { rate: formatCurrency(row.rate) })}
                    {' · '}
                    {t('inc.ofKg', { done: formatNumber(row.bestPeriodValue ?? 0, 0), target: formatNumber(row.threshold, 0) })}
                  </>
                )}
              </p>

              {!daily && (
                <div className="mt-2">
                  <ProgressBar
                    value={row.bestPeriodValue ?? 0}
                    max={row.threshold}
                    tone={row.earned ? 'success' : 'primary'}
                  />
                </div>
              )}
            </>
          ) : (
            <p className="mt-0.5 text-xs text-muted-foreground">
              {row.scopeLabel}
              {row.capped && ` · ${t('inc.capped')}`}
            </p>
          )}
        </div>
      </div>
    </li>
  );
}

/**
 * Month boundaries as plain YYYY-MM-DD.
 *
 * Built from local date parts rather than toISOString(), which would convert
 * to UTC and hand back the previous day for anywhere east of Greenwich — the
 * same class of bug the server-side bucketing guards against.
 */
function monthRange(offset: 0 | -1): { from: string; to: string } {
  const now = new Date();
  const start = new Date(now.getFullYear(), now.getMonth() + offset, 1);
  const end = new Date(now.getFullYear(), now.getMonth() + offset + 1, 0);

  const iso = (date: Date) =>
    `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}-${String(date.getDate()).padStart(2, '0')}`;

  return { from: iso(start), to: iso(end) };
}

export function IncentiveStatusCard({ isExecutive }: { isExecutive: boolean }) {
  /*
   * Openable on last month deliberately. On the 2nd of a month "this month"
   * is honestly near-zero, and the number a rep actually wants then is what
   * they finished the previous month on — payout is usually still being
   * settled.
   */
  const [offset, setOffset] = React.useState<0 | -1>(0);
  const t = useT();

  /*
   * Both months are fetched unconditionally — not just the toggled one —
   * because the "My Incentive" summary now shows this-month and last-month
   * generated incentive side by side (client requirement), not only
   * whichever period the toggle happens to be on. React Query dedupes by
   * queryKey, so the toggle below reuses whichever of these two requests
   * already matches instead of firing a third network call.
   */
  const thisMonthQuery = useQuery({
    queryKey: ['dashboard', 'incentives', 0],
    queryFn: () => apiGet<IncentiveResult>('/incentives/calculate', { ...monthRange(0), includeUnearned: true }),
  });
  const lastMonthQuery = useQuery({
    queryKey: ['dashboard', 'incentives', -1],
    queryFn: () => apiGet<IncentiveResult>('/incentives/calculate', { ...monthRange(-1), includeUnearned: true }),
  });

  const incentives = offset === 0 ? thisMonthQuery : lastMonthQuery;

  const data = incentives.data;
  const mine = data?.executives[0];
  const thisMonthMine = thisMonthQuery.data?.executives[0];
  const lastMonthMine = lastMonthQuery.data?.executives[0];

  const periodToggle = (
    <div className="flex shrink-0 rounded-md border border-border p-0.5 text-xs">
      {([[0, t('inc.thisMonth')], [-1, t('inc.lastMonth')]] as const).map(([value, label]) => (
        <button
          key={label}
          type="button"
          onClick={() => setOffset(value)}
          className={`rounded px-2 py-0.5 font-medium transition-colors ${
            offset === value ? 'bg-primary text-primary-foreground' : 'text-muted-foreground hover:text-foreground'
          }`}
        >
          {label}
        </button>
      ))}
    </div>
  );

  // ---- Sales executive: their own month ------------------------------
  if (isExecutive) {
    return (
      <Card>
        {/*
          A plain two-line header, not a single crowded row: on a narrow
          phone the old layout packed the title, an amount badge, and the
          period toggle into one flex row, so the title carried a `truncate`
          class and lost the headline it was supposed to be. Wrapping to its
          own line at text-lg gives "My Incentive" the same visual weight as
          every other card headline on this dashboard ("Sales trend",
          "Order status"), with the toggle free to wrap under it instead of
          squeezing it.
        */}
        <CardHeader className="flex flex-wrap items-center justify-between gap-2">
          <CardTitle className="text-lg">{t('inc.mine')}</CardTitle>
          {periodToggle}
        </CardHeader>
        <CardContent className="p-0">
          {/*
            Generated Incentive This Month / Last Month — both drawn from the
            same authoritative /incentives/calculate response used by the
            toggle below, never computed on the frontend.
          */}
          <div className="grid grid-cols-2 gap-3 border-b border-border px-5 pb-4 pt-4">
            <div className="min-w-0">
              <p className="eyebrow text-muted-foreground">{t('inc.generatedThis')}</p>
              <p className="metric mt-1 truncate text-[22px] text-emerald-600 dark:text-emerald-400">
                {thisMonthQuery.isLoading ? '—' : formatCurrency(thisMonthMine?.totalIncentive ?? 0)}
              </p>
            </div>
            <div className="min-w-0">
              <p className="eyebrow text-muted-foreground">{t('inc.generatedLast')}</p>
              <p className="metric mt-1 truncate text-[22px]">
                {lastMonthQuery.isLoading ? '—' : formatCurrency(lastMonthMine?.totalIncentive ?? 0)}
              </p>
            </div>
          </div>

          {incentives.isLoading ? (
            <LoadingBlock />
          ) : !mine || mine.contributions.length === 0 ? (
            <EmptyState
              title={t('inc.noSchemes')}
              description={t('inc.noSchemesHint')}
            />
          ) : (
            <>
              <div className="border-b border-border px-5 pb-3 pt-3 text-xs text-muted-foreground">
                {offset === 0 ? t('inc.deliveredSoFar', { kg: formatNumber(mine.totalWeightKg, 1) }) : t('inc.deliveredLast', { kg: formatNumber(mine.totalWeightKg, 1) })}
              </div>
              <ul className="divide-y divide-border">
                {mine.contributions.map((row) => (
                  <ContributionRow key={row.ruleId} row={row} />
                ))}
              </ul>
            </>
          )}
        </CardContent>
      </Card>
    );
  }

  // ---- Admin: the wage bill and who is driving it ---------------------
  const earners = (data?.executives ?? []).filter((row) => row.totalIncentive > 0);

  return (
    <Card>
      {/*
        Same crowding this card's Sales Executive branch had: the title,
        period toggle, and "Manage" link were fighting for one row, forcing
        `truncate` onto the headline. Wrapping to its own line at the same
        weight used everywhere else on this dashboard fixes it identically
        here, for the same reason, with nothing Sales-Executive-specific
        about the change.
      */}
      <CardHeader className="flex flex-wrap items-center justify-between gap-2">
        <CardTitle className="text-lg">Incentive status</CardTitle>
        <div className="flex shrink-0 items-center gap-3">
          {periodToggle}
          <Link to="/incentives" className="text-xs font-medium text-primary hover:underline">
            Manage
          </Link>
        </div>
      </CardHeader>
      <CardContent className="p-0">
        {incentives.isLoading ? (
          <LoadingBlock />
        ) : (
          <>
            <div className="grid grid-cols-2 gap-3 border-b border-border px-5 pb-4 pt-1">
              <div>
                <p className="eyebrow text-muted-foreground">Payable so far</p>
                <p className="metric mt-1 text-[24px] text-emerald-600 dark:text-emerald-400">
                  {formatCurrency(data?.totals.incentive ?? 0)}
                </p>
              </div>
              <div>
                <p className="eyebrow text-muted-foreground">Executives earning</p>
                <p className="metric mt-1 text-[24px]">
                  {formatNumber(earners.length)}
                  <span className="ml-1 text-sm font-normal text-muted-foreground">
                    of {formatNumber(data?.executives.length ?? 0)}
                  </span>
                </p>
              </div>
            </div>

            {(data?.executives ?? []).length === 0 ? (
              <EmptyState title={offset === 0 ? 'No sales yet this month' : 'No sales last month'} />
            ) : (
              <ul className="divide-y divide-border">
                {(data?.executives ?? []).slice(0, 5).map((executive) => {
                  // The nearest miss is the most actionable line on the card:
                  // it is the payout still winnable before the month closes.
                  const nearest = executive.contributions
                    .filter((row) => !row.earned && row.shortfall !== null)
                    .sort((a, b) => (a.shortfall ?? 0) - (b.shortfall ?? 0))[0];

                  return (
                    <li
                      key={executive.salesExecutiveId}
                      className="flex items-center gap-3 px-5 py-2.5 transition-colors hover:bg-muted/60"
                    >
                      <Coins
                        className={`size-4 shrink-0 ${executive.totalIncentive > 0 ? 'text-emerald-600' : 'text-muted-foreground'}`}
                      />
                      <div className="min-w-0 flex-1">
                        <p className="truncate text-sm font-medium">{executive.name}</p>
                        <p className="truncate text-xs text-muted-foreground">
                          {formatNumber(executive.totalWeightKg, 1)} KG
                          {nearest && ` · ${formatNumber(nearest.shortfall ?? 0, 0)} KG to ${formatCurrency(nearest.rate)}`}
                        </p>
                      </div>
                      <p className="shrink-0 text-sm font-semibold tabular">
                        {formatCurrency(executive.totalIncentive)}
                      </p>
                    </li>
                  );
                })}
              </ul>
            )}
          </>
        )}
      </CardContent>
    </Card>
  );
}
