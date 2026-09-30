import { formatCurrency, formatNumber } from '@sfa/shared';
import { useQuery } from '@tanstack/react-query';
import {
  Calculator, ChevronDown, ChevronRight, Copy, FileSpreadsheet, Package, Pencil, Plus, Trash2,
} from 'lucide-react';
import * as React from 'react';
import { ConfirmDialog, ResourceForm, type FormFieldConfig } from '@/components/forms/ResourceForm';
import {
  Badge, Button, Card, CardContent, CardHeader, CardTitle, EmptyState, ErrorState,
  Field, Input, LoadingBlock, PageHeader, Select, StatCard,
} from '@/components/ui';
import { useCrud } from '@/hooks/useCrud';
import { useOptions } from '@/hooks/useOptions';
import { apiGet, getAccessToken, parseApiError } from '@/lib/api';
import { cn } from '@/lib/utils';
import { useAuth } from '@/store/auth';

/**
 * Sales incentives.
 *
 * Two halves of one job: the schemes you run, and what they currently owe.
 * They share a screen because the question "why is this number what it is"
 * is answered by the rules sitting directly above it — the calculation shows
 * a line per contributing rule rather than a single figure to be taken on
 * trust.
 *
 * Bag slabs are a third basis alongside the original four, not a second
 * incentive system: same rules table, same calculate() endpoint, same
 * report. All that is new is one more way a rule can decide what it owes —
 * plus a read-only "Today / Monthly" card pair, because a full-Bag slab
 * scheme is the one basis where "how close am I" (fractional progress) and
 * "what have I actually earned" (whole Bags only) are genuinely two
 * different numbers, worth their own screen rather than a table cell.
 */

type Basis = 'TARGET_SLAB' | 'PER_KG' | 'PER_UNIT' | 'PER_REVENUE' | 'BAG_SLAB';
type Scope = 'ALL' | 'PRODUCT' | 'CATEGORY' | 'BRAND';

const BASIS_LABELS: Record<Basis, string> = {
  TARGET_SLAB: 'Target slab',
  PER_KG: 'Per KG',
  PER_UNIT: 'Per unit',
  PER_REVENUE: '% of revenue',
  BAG_SLAB: 'Bag slabs',
};

const SCOPE_LABELS: Record<Scope, string> = {
  ALL: 'All products',
  PRODUCT: 'One product',
  CATEGORY: 'A category',
  BRAND: 'A brand',
};

interface IncentiveRule {
  id: string;
  name: string;
  period: string;
  metric: string;
  basis: Basis;
  scope: Scope;
  productId: string | null;
  categoryId: string | null;
  brandId: string | null;
  fromPercent: number;
  toPercent: number | null;
  incentiveAmount: number;
  ratePerUnit: number;
  minQuantity: number;
  maxPayout: number | null;
  priority: number;
  isActive: boolean;
  validFrom: string | null;
  validUntil: string | null;
  product: { id: string; name: string } | null;
  category: { id: string; name: string } | null;
  brand: { id: string; name: string } | null;
}

interface SlabRow {
  minQuantity: string;
  rewardAmount: string;
}

interface Contribution {
  ruleId: string;
  ruleName: string;
  basis: Basis;
  scope: Scope;
  scopeLabel: string;
  qualifyingWeightKg: number;
  qualifyingQuantity: number;
  qualifyingRevenue: number;
  rate: number;
  achievementPercent: number | null;
  amount: number;
  capped: boolean;
  // BAG_SLAB only — absent (undefined) for every other basis.
  progressBags?: number;
  fullEligibleBags?: number;
  applicableSlabBags?: number | null;
  nextSlabBags?: number | null;
}

interface ExecutiveIncentive {
  salesExecutiveId: string;
  name: string;
  employeeCode: string;
  totalWeightKg: number;
  totalQuantity: number;
  totalRevenue: number;
  orders: number;
  contributions: Contribution[];
  totalIncentive: number;
}

interface CalculationResult {
  executives: ExecutiveIncentive[];
  totals: { weightKg: number; quantity: number; revenue: number; orders: number; incentive: number };
  rulesApplied: Array<{ id: string; name: string; basis: string; scope: string; scopeLabel: string }>;
}

interface BagCard {
  ruleId: string;
  ruleName: string;
  progressBags: number;
  fullEligibleBags: number;
  applicableSlabBags: number | null;
  nextSlabBags: number | null;
  nextSlabReward: number | null;
  earned: boolean;
  amount: number;
}

interface BagSummaryResponse {
  businessDate: string;
  daily: BagCard | null;
  monthly: BagCard | null;
}

function firstOfMonth(): string {
  const now = new Date();

  return new Date(now.getFullYear(), now.getMonth(), 1).toISOString().slice(0, 10);
}

/** `2026-08-15` shifted forward a whole calendar month, for "continue to next month". */
function shiftOneMonth(dateStr: string | null): string {
  if (!dateStr) return '';

  const d = new Date(dateStr);
  d.setMonth(d.getMonth() + 1);

  return d.toISOString().slice(0, 10);
}

export function IncentivesPage() {
  const isAdmin = useAuth((state) => state.user?.role === 'SUPER_ADMIN');

  const [tab, setTab] = React.useState<'calculation' | 'rules'>('calculation');
  const [from, setFrom] = React.useState(firstOfMonth());
  const [to, setTo] = React.useState(new Date().toISOString().slice(0, 10));
  const [filters, setFilters] = React.useState<Record<string, string>>({});
  const [expanded, setExpanded] = React.useState<Set<string>>(new Set());

  const [formOpen, setFormOpen] = React.useState(false);
  const [editing, setEditing] = React.useState<IncentiveRule | null>(null);
  const [continueFrom, setContinueFrom] = React.useState<IncentiveRule | null>(null);
  const [deleting, setDeleting] = React.useState<IncentiveRule | null>(null);
  const [slabs, setSlabs] = React.useState<SlabRow[]>([]);

  const executives = useOptions('/sales-executives', { enabled: isAdmin });
  const areas = useOptions('/masters/areas', { enabled: isAdmin });
  const categories = useOptions('/masters/categories');
  const brands = useOptions('/masters/brands');
  const products = useOptions('/products', { enabled: formOpen });

  const calculation = useQuery({
    queryKey: ['incentives', 'calculate', from, to, filters],
    queryFn: () => apiGet<CalculationResult>('/incentives/calculate', {
      from, to, ...Object.fromEntries(Object.entries(filters).filter(([, v]) => v)),
    }),
    placeholderData: (previous) => previous,
  });

  // The Bag cards are inherently single-executive: a Sales Executive always
  // sees their own; an admin sees them only once they have picked exactly
  // who, via the same executive filter the table above already uses.
  const bagSummaryEnabled = !isAdmin || !!filters.salesExecutiveId;
  const bagSummary = useQuery({
    queryKey: ['incentives', 'bag-summary', isAdmin ? filters.salesExecutiveId : 'self'],
    queryFn: () => apiGet<BagSummaryResponse>(
      '/incentives/bag-summary',
      isAdmin ? { salesExecutiveId: filters.salesExecutiveId } : undefined,
    ),
    enabled: tab === 'calculation' && bagSummaryEnabled,
  });

  const rules = useQuery({
    queryKey: ['incentives', 'rules'],
    queryFn: () => apiGet<{ data: IncentiveRule[] }>('/incentives/rules', { perPage: 100 })
      .then((response) => (response as unknown as IncentiveRule[]) ?? []),
    enabled: isAdmin && tab === 'rules',
  });

  const crud = useCrud<IncentiveRule>({
    endpoint: '/incentives/rules',
    queryKey: ['incentives'],
    label: 'Incentive rule',
    onSuccess: () => {
      setFormOpen(false);
      setEditing(null);
      setContinueFrom(null);
      setDeleting(null);
    },
  });

  async function openEdit(rule: IncentiveRule) {
    crud.clearFieldErrors();
    setContinueFrom(null);
    setEditing(rule);
    setSlabs(rule.basis === 'BAG_SLAB' ? await fetchSlabs(rule.id) : []);
    setFormOpen(true);
  }

  async function openContinue(rule: IncentiveRule) {
    crud.clearFieldErrors();
    setEditing(null);
    setSlabs(rule.basis === 'BAG_SLAB' ? await fetchSlabs(rule.id) : []);
    setContinueFrom(rule);
    setFormOpen(true);
  }

  async function fetchSlabs(ruleId: string): Promise<SlabRow[]> {
    const rows = await apiGet<Array<{ minQuantity: number; rewardAmount: number }>>(
      `/incentives/rules/${ruleId}/slabs`,
    );

    return rows.map((row) => ({ minQuantity: String(row.minQuantity), rewardAmount: String(row.rewardAmount) }));
  }

  async function exportExcel() {
    const query = new URLSearchParams({
      from, to, ...Object.fromEntries(Object.entries(filters).filter(([, v]) => v)),
    });

    const response = await fetch(
      `${import.meta.env.VITE_API_URL}/incentives/calculate/export.xlsx?${query}`,
      { headers: { Authorization: `Bearer ${getAccessToken() ?? ''}` }, credentials: 'include' },
    );

    if (!response.ok) return;

    const url = URL.createObjectURL(await response.blob());
    const link = document.createElement('a');
    link.href = url;
    link.download = `incentives-${to}.xlsx`;
    link.click();
    URL.revokeObjectURL(url);
  }

  /**
   * The form reshapes itself around the chosen basis and scope: a target slab
   * needs achievement bands, a per-KG scheme needs a rate, a Bag slab scheme
   * needs neither — it needs the slab ladder rendered separately below via
   * renderExtra, since "several rows at once" does not fit the one-field/
   * one-value FormControl model. Showing every field at once would make most
   * of them irrelevant most of the time.
   */
  const ruleFields: FormFieldConfig[] = [
    { name: 'name', label: 'Scheme name', required: true, maxLength: 160, span: 2, section: 'Scheme',
      hint: 'e.g. "Amul push — ₹2/KG" or "Monthly 500 Bag target".' },
    { name: 'basis', label: 'Calculated on', type: 'select', required: true, section: 'Scheme',
      options: (Object.keys(BASIS_LABELS) as Basis[]).map((v) => ({ value: v, label: BASIS_LABELS[v] })),
      hint: 'Target slab pays for hitting a KG target; Bag slabs pay for full Bags sold; the rest pay per unit sold.' },
    { name: 'scope', label: 'Applies to', type: 'select', required: true, section: 'Scheme',
      options: (Object.keys(SCOPE_LABELS) as Scope[]).map((v) => ({ value: v, label: SCOPE_LABELS[v] })),
      // Both slab bases measure one whole-book total, so scoping either to a
      // single product/category/brand would compare unlike things.
      visible: (values) => values.basis !== 'TARGET_SLAB' && values.basis !== 'BAG_SLAB' },
    { name: 'productId', label: 'Product', type: 'select', required: true, section: 'Scheme',
      options: products.asSelect(true), visible: (values) => values.scope === 'PRODUCT' },
    { name: 'categoryId', label: 'Category', type: 'select', required: true, section: 'Scheme',
      options: categories.asSelect(), visible: (values) => values.scope === 'CATEGORY' },
    { name: 'brandId', label: 'Brand', type: 'select', required: true, section: 'Scheme',
      options: brands.asSelect(), visible: (values) => values.scope === 'BRAND' },

    { name: 'period', label: 'Period', type: 'select', required: true, section: 'Payout',
      options: ['DAILY', 'WEEKLY', 'MONTHLY', 'QUARTERLY', 'YEARLY'].map((v) => ({
        value: v, label: v.charAt(0) + v.slice(1).toLowerCase(),
      })) },
    { name: 'fromPercent', label: 'From achievement %', type: 'number', min: 0, step: '0.01',
      section: 'Payout', visible: (values) => values.basis === 'TARGET_SLAB',
      hint: 'The band starts here, e.g. 100.' },
    { name: 'toPercent', label: 'To achievement %', type: 'number', min: 0, step: '0.01',
      section: 'Payout', visible: (values) => values.basis === 'TARGET_SLAB',
      hint: 'Leave blank for "and above".' },
    { name: 'incentiveAmount', label: 'Flat payout (₹)', type: 'number', min: 0, step: '0.01',
      section: 'Payout', hint: 'Paid once when the scheme applies.',
      visible: (values) => values.basis !== 'BAG_SLAB' },
    { name: 'ratePerUnit', label: 'Rate', type: 'number', min: 0, step: '0.0001', section: 'Payout',
      hint: '₹ per KG or unit — or a percentage for a revenue share.',
      visible: (values) => values.basis !== 'BAG_SLAB' },
    { name: 'minQuantity', label: 'Minimum to qualify', type: 'number', min: 0, step: '0.001',
      section: 'Payout', visible: (values) => values.basis !== 'TARGET_SLAB' && values.basis !== 'BAG_SLAB',
      hint: 'Below this the scheme pays nothing.' },
    { name: 'maxPayout', label: 'Maximum payout (₹)', type: 'number', min: 0, step: '0.01',
      section: 'Payout', hint: 'Optional ceiling per period.' },

    { name: 'validFrom', label: 'Runs from', type: 'date', section: 'Validity' },
    { name: 'validUntil', label: 'Runs until', type: 'date', section: 'Validity' },
    { name: 'priority', label: 'Display order', type: 'number', min: 0, section: 'Validity',
      hint: 'Higher shows first. Schemes stack; this does not suppress others.' },
    { name: 'isActive', label: 'Active', type: 'checkbox', section: 'Validity' },
  ];

  const data = calculation.data;

  function toggle(id: string) {
    setExpanded((current) => {
      const next = new Set(current);
      if (next.has(id)) next.delete(id); else next.add(id);

      return next;
    });
  }

  const sourceRule = editing ?? continueFrom;

  return (
    <>
      <PageHeader
        title="Sales incentives"
        description="Schemes by KG, Bag, product, category, brand or target achievement — and what they currently owe."
        actions={
          isAdmin && (
            <>
              <Button variant="outline" onClick={() => void exportExcel()} disabled={!data?.executives.length}>
                <FileSpreadsheet /> Export
              </Button>
              {tab === 'rules' && (
                <Button onClick={() => {
                  crud.clearFieldErrors();
                  setEditing(null);
                  setContinueFrom(null);
                  setSlabs([]);
                  setFormOpen(true);
                }}>
                  <Plus /> New scheme
                </Button>
              )}
            </>
          )
        }
      />

      {isAdmin && (
        <div className="mb-4 flex gap-1 border-b border-border">
          {(['calculation', 'rules'] as const).map((value) => (
            <button
              key={value}
              type="button"
              onClick={() => setTab(value)}
              className={cn(
                'border-b-2 px-4 py-2 text-sm font-medium transition-colors',
                tab === value
                  ? 'border-primary text-primary'
                  : 'border-transparent text-muted-foreground hover:text-foreground',
              )}
            >
              {value === 'calculation' ? 'Payable now' : 'Schemes'}
            </button>
          ))}
        </div>
      )}

      {tab === 'calculation' ? (
        <>
          <Card className="mb-4">
            <CardContent className="flex flex-wrap items-end gap-3">
              <Field label="From" htmlFor="from" className="w-auto">
                <Input id="from" type="date" value={from} onChange={(e) => setFrom(e.target.value)} />
              </Field>
              <Field label="To" htmlFor="to" className="w-auto">
                <Input id="to" type="date" value={to} onChange={(e) => setTo(e.target.value)} />
              </Field>

              {isAdmin && (
                <Field label="Sales executive" htmlFor="exec" className="min-w-[160px]">
                  <Select
                    id="exec"
                    value={filters.salesExecutiveId ?? ''}
                    onChange={(e) => setFilters((f) => ({ ...f, salesExecutiveId: e.target.value }))}
                  >
                    <option value="">Everyone</option>
                    {executives.asSelect(true).map((o) => (
                      <option key={o.value} value={o.value}>{o.label}</option>
                    ))}
                  </Select>
                </Field>
              )}

              <Field label="Area" htmlFor="area" className="min-w-[140px]">
                <Select
                  id="area"
                  value={filters.areaId ?? ''}
                  onChange={(e) => setFilters((f) => ({ ...f, areaId: e.target.value }))}
                >
                  <option value="">All areas</option>
                  {areas.asSelect().map((o) => <option key={o.value} value={o.value}>{o.label}</option>)}
                </Select>
              </Field>

              <Field label="Category" htmlFor="cat" className="min-w-[150px]">
                <Select
                  id="cat"
                  value={filters.categoryId ?? ''}
                  onChange={(e) => setFilters((f) => ({ ...f, categoryId: e.target.value }))}
                >
                  <option value="">All categories</option>
                  {categories.asSelect().map((o) => <option key={o.value} value={o.value}>{o.label}</option>)}
                </Select>
              </Field>

              <Field label="Brand" htmlFor="brand" className="min-w-[140px]">
                <Select
                  id="brand"
                  value={filters.brandId ?? ''}
                  onChange={(e) => setFilters((f) => ({ ...f, brandId: e.target.value }))}
                >
                  <option value="">All brands</option>
                  {brands.asSelect().map((o) => <option key={o.value} value={o.value}>{o.label}</option>)}
                </Select>
              </Field>

              <Field label="Scheme type" htmlFor="basis" className="min-w-[150px]">
                <Select
                  id="basis"
                  value={filters.basis ?? ''}
                  onChange={(e) => setFilters((f) => ({ ...f, basis: e.target.value }))}
                >
                  <option value="">All types</option>
                  {(Object.keys(BASIS_LABELS) as Basis[]).map((v) => (
                    <option key={v} value={v}>{BASIS_LABELS[v]}</option>
                  ))}
                </Select>
              </Field>

              <Button variant="outline" onClick={() => setFilters({})}>Reset</Button>
            </CardContent>
          </Card>

          {/* ---- Bag incentive cards: read-only, server-computed, never editable here ---- */}
          {bagSummaryEnabled && (bagSummary.data?.daily || bagSummary.data?.monthly) && (
            <div className="mb-4 grid gap-3 sm:grid-cols-2">
              <BagIncentiveCard title="Today's incentive" card={bagSummary.data?.daily ?? null} />
              <BagIncentiveCard title="Monthly incentive" card={bagSummary.data?.monthly ?? null} />
            </div>
          )}

          <div className="mb-4 grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
            <StatCard tone="primary" label="Total payable" value={formatCurrency(data?.totals.incentive)}
              hint={`${formatNumber(data?.executives.length ?? 0)} executive(s)`} loading={calculation.isLoading} />
            <StatCard tone="success" label="Delivered weight" value={`${formatNumber(data?.totals.weightKg ?? 0, 1)} KG`}
              hint={`${formatNumber(data?.totals.quantity ?? 0)} units`} loading={calculation.isLoading} />
            <StatCard label="Delivered revenue" value={formatCurrency(data?.totals.revenue)}
              hint={`${formatNumber(data?.totals.orders ?? 0)} orders`} loading={calculation.isLoading} />
            <StatCard label="Schemes in force" value={formatNumber(data?.rulesApplied.length ?? 0)}
              hint="Active in this window" loading={calculation.isLoading} />
          </div>

          {calculation.isError ? (
            <ErrorState message={parseApiError(calculation.error).message}
              onRetry={() => void calculation.refetch()} />
          ) : (
            <Card>
              <CardHeader><CardTitle>Payable by executive</CardTitle></CardHeader>
              <CardContent className="p-0">
                {calculation.isLoading ? (
                  <LoadingBlock />
                ) : (data?.executives.length ?? 0) === 0 ? (
                  <EmptyState
                    icon={<Calculator className="size-8" />}
                    title="Nothing payable"
                    description="No delivered sales matched these filters, or no scheme is in force."
                  />
                ) : (
                  <ul className="divide-y divide-border">
                    {data?.executives.map((executive) => {
                      const isOpen = expanded.has(executive.salesExecutiveId);

                      return (
                        <li key={executive.salesExecutiveId}>
                          <button
                            type="button"
                            onClick={() => toggle(executive.salesExecutiveId)}
                            className="flex w-full items-center gap-3 px-5 py-3 text-left transition-colors hover:bg-muted/40"
                            aria-expanded={isOpen}
                          >
                            {isOpen ? <ChevronDown className="size-4 shrink-0 text-muted-foreground" />
                              : <ChevronRight className="size-4 shrink-0 text-muted-foreground" />}
                            <div className="min-w-0 flex-1">
                              <p className="truncate font-medium">{executive.name}</p>
                              <p className="truncate text-xs text-muted-foreground">
                                {executive.employeeCode} · {formatNumber(executive.totalWeightKg, 1)} KG ·{' '}
                                {formatNumber(executive.orders)} orders
                              </p>
                            </div>
                            <div className="shrink-0 text-right">
                              <p className="font-semibold tabular">{formatCurrency(executive.totalIncentive)}</p>
                              <p className="text-xs text-muted-foreground">
                                {executive.contributions.length} scheme(s)
                              </p>
                            </div>
                          </button>

                          {/* The breakdown is the point: a payout figure nobody
                              can explain gets disputed. */}
                          {isOpen && (
                            <div className="scrollbar-thin overflow-x-auto border-t border-border bg-muted/20 px-5 py-3">
                              {executive.contributions.length === 0 ? (
                                <p className="text-sm text-muted-foreground">
                                  No scheme applied — check the minimum quantity or target achievement.
                                </p>
                              ) : (
                                <table className="w-full text-sm">
                                  <thead>
                                    <tr className="eyebrow text-muted-foreground">
                                      <th className="py-1.5 text-left">Scheme</th>
                                      <th className="py-1.5 text-left">Type</th>
                                      <th className="py-1.5 text-left">Applies to</th>
                                      <th className="py-1.5 text-right">Qualifying</th>
                                      <th className="py-1.5 text-right">Rate / Slab</th>
                                      <th className="py-1.5 text-right">Amount</th>
                                    </tr>
                                  </thead>
                                  <tbody>
                                    {executive.contributions.map((c) => (
                                      <tr key={c.ruleId} className="border-t border-border/50">
                                        <td className="py-1.5 pr-3">{c.ruleName}</td>
                                        <td className="py-1.5 pr-3">
                                          <Badge tone="info">{BASIS_LABELS[c.basis]}</Badge>
                                        </td>
                                        <td className="py-1.5 pr-3 text-muted-foreground">{c.scopeLabel}</td>
                                        <td className="py-1.5 pr-3 text-right tabular">
                                          {c.basis === 'TARGET_SLAB'
                                            ? `${c.achievementPercent?.toFixed(1)}% of target`
                                            : c.basis === 'BAG_SLAB'
                                              ? `${formatNumber(c.fullEligibleBags ?? 0)} full (${formatNumber(c.progressBags ?? 0, 3)} progress)`
                                              : c.basis === 'PER_KG' ? `${formatNumber(c.qualifyingWeightKg, 3)} KG`
                                                : c.basis === 'PER_UNIT' ? `${formatNumber(c.qualifyingQuantity)} units`
                                                  : formatCurrency(c.qualifyingRevenue)}
                                        </td>
                                        <td className="py-1.5 pr-3 text-right tabular">
                                          {c.basis === 'TARGET_SLAB' ? formatCurrency(c.rate)
                                            : c.basis === 'BAG_SLAB'
                                              ? (c.applicableSlabBags != null ? `${formatNumber(c.applicableSlabBags)}+ Bags` : '—')
                                              : c.basis === 'PER_REVENUE' ? `${c.rate}%`
                                                : `₹${c.rate}`}
                                        </td>
                                        <td className="py-1.5 text-right font-medium tabular">
                                          {formatCurrency(c.amount)}
                                          {c.capped && <Badge tone="warning" className="ml-1.5">capped</Badge>}
                                        </td>
                                      </tr>
                                    ))}
                                  </tbody>
                                </table>
                              )}
                            </div>
                          )}
                        </li>
                      );
                    })}
                  </ul>
                )}
              </CardContent>
            </Card>
          )}
        </>
      ) : (
        <Card>
          <CardHeader><CardTitle>Incentive schemes</CardTitle></CardHeader>
          <CardContent className="p-0">
            {rules.isLoading ? (
              <LoadingBlock />
            ) : (rules.data?.length ?? 0) === 0 ? (
              <EmptyState
                icon={<Calculator className="size-8" />}
                title="No schemes yet"
                description="Create a per-KG rate, a product push, a target slab, or a Bag slab scheme."
              />
            ) : (
              <ul className="divide-y divide-border">
                {(rules.data ?? []).map((rule) => (
                  <li key={rule.id} className="flex items-center gap-3 px-5 py-3">
                    <div className="min-w-0 flex-1">
                      <div className="flex flex-wrap items-center gap-2">
                        <p className="truncate font-medium">{rule.name}</p>
                        <Badge tone="info">{BASIS_LABELS[rule.basis]}</Badge>
                        <Badge tone="neutral">
                          {rule.product?.name ?? rule.category?.name ?? rule.brand?.name ?? 'All products'}
                        </Badge>
                        {!rule.isActive && <Badge tone="neutral">Inactive</Badge>}
                      </div>
                      <p className="mt-0.5 text-xs text-muted-foreground">
                        {rule.basis === 'TARGET_SLAB'
                          ? `${rule.fromPercent}%${rule.toPercent ? `–${rule.toPercent}%` : ' and above'} → ${formatCurrency(rule.incentiveAmount)}`
                          : rule.basis === 'BAG_SLAB'
                            ? `${rule.period.charAt(0) + rule.period.slice(1).toLowerCase()} Bag slabs — open Edit to view tiers`
                            : rule.basis === 'PER_REVENUE'
                              ? `${rule.ratePerUnit}% of revenue`
                              : `₹${rule.ratePerUnit} per ${rule.basis === 'PER_KG' ? 'KG' : 'unit'}`}
                        {rule.minQuantity > 0 && rule.basis !== 'BAG_SLAB' && ` · min ${formatNumber(rule.minQuantity)}`}
                        {rule.maxPayout && ` · capped at ${formatCurrency(rule.maxPayout)}`}
                      </p>
                    </div>
                    <div className="flex shrink-0 gap-1">
                      <Button variant="ghost" size="icon" aria-label={`Continue ${rule.name} to next month`}
                        title="Continue to next month"
                        onClick={() => void openContinue(rule)}>
                        <Copy className="size-4" />
                      </Button>
                      <Button variant="ghost" size="icon" aria-label={`Edit ${rule.name}`}
                        onClick={() => void openEdit(rule)}>
                        <Pencil className="size-4" />
                      </Button>
                      <Button variant="ghost" size="icon" aria-label={`Delete ${rule.name}`}
                        className="text-destructive hover:bg-destructive/10"
                        onClick={() => setDeleting(rule)}>
                        <Trash2 className="size-4" />
                      </Button>
                    </div>
                  </li>
                ))}
              </ul>
            )}
          </CardContent>
        </Card>
      )}

      <ResourceForm
        open={formOpen}
        onOpenChange={(open) => {
          setFormOpen(open);
          if (!open) { setEditing(null); setContinueFrom(null); setSlabs([]); }
        }}
        recordKey={editing?.id ?? (continueFrom ? `continue-${continueFrom.id}` : null)}
        title={editing ? `Edit ${editing.name}` : continueFrom ? `Continue "${continueFrom.name}" to next month` : 'New incentive scheme'}
        description={
          continueFrom
            ? 'Creates a new scheme with these settings — the original stays exactly as it is.'
            : 'Schemes stack — an executive can earn a base rate and a brand push on the same sale.'
        }
        size="lg"
        fields={ruleFields}
        initialValues={
          sourceRule
            ? {
                name: continueFrom ? `${sourceRule.name} (continued)` : sourceRule.name,
                basis: sourceRule.basis, scope: sourceRule.scope,
                productId: sourceRule.productId ?? '', categoryId: sourceRule.categoryId ?? '',
                brandId: sourceRule.brandId ?? '', period: sourceRule.period,
                fromPercent: sourceRule.fromPercent, toPercent: sourceRule.toPercent ?? '',
                incentiveAmount: sourceRule.incentiveAmount, ratePerUnit: sourceRule.ratePerUnit,
                minQuantity: sourceRule.minQuantity, maxPayout: sourceRule.maxPayout ?? '',
                priority: sourceRule.priority, isActive: sourceRule.isActive,
                validFrom: continueFrom
                  ? shiftOneMonth(sourceRule.validFrom ?? sourceRule.validUntil ?? null)
                  : sourceRule.validFrom ? sourceRule.validFrom.slice(0, 10) : '',
                validUntil: continueFrom
                  ? shiftOneMonth(sourceRule.validUntil)
                  : sourceRule.validUntil ? sourceRule.validUntil.slice(0, 10) : '',
              }
            : {
                basis: 'PER_KG', scope: 'ALL', period: 'MONTHLY', isActive: true,
                fromPercent: 0, incentiveAmount: 0, ratePerUnit: 0, minQuantity: 0, priority: 0,
              }
        }
        fieldErrors={crud.fieldErrors}
        isSaving={crud.isSaving}
        submitLabel={editing ? 'Save scheme' : continueFrom ? 'Create continued scheme' : 'Create scheme'}
        onSubmit={(values) => {
          const payload: Record<string, unknown> = { ...values };

          if (values.basis === 'BAG_SLAB') {
            // metric isn't a field on this form (every other basis defaults
            // it server-side) — Bag slabs are the one basis that must always
            // be metric=BAG, so it rides along here instead.
            payload.metric = 'BAG';
            payload.slabs = slabs
              .filter((s) => s.minQuantity !== '' && s.rewardAmount !== '')
              .map((s) => ({ minQuantity: Number(s.minQuantity), rewardAmount: Number(s.rewardAmount) }));
          }

          if (editing) {
            crud.update.mutate({ id: editing.id, data: payload });
          } else {
            crud.create.mutate(payload);
          }
        }}
        renderExtra={(values) =>
          values.basis === 'BAG_SLAB' ? (
            <div className="mt-6">
              <h3 className="mb-3 border-b border-border pb-1.5 text-xs font-semibold uppercase tracking-wider text-muted-foreground">
                Slabs
              </h3>
              <p className="mb-2 text-xs text-muted-foreground">
                Only the highest slab an executive's full-Bag count reaches pays — slabs are not stacked.
              </p>

              <div className="space-y-2">
                {slabs.map((slab, index) => (
                  <div key={index} className="flex items-end gap-2">
                    <Field label="Minimum Full Bags" className="flex-1">
                      <Input
                        type="number" min={1} step="1" value={slab.minQuantity}
                        onChange={(e) => setSlabs((current) =>
                          current.map((row, i) => (i === index ? { ...row, minQuantity: e.target.value } : row)))}
                      />
                    </Field>
                    <Field label="Reward ₹" className="flex-1">
                      <Input
                        type="number" min={0} step="0.01" value={slab.rewardAmount}
                        onChange={(e) => setSlabs((current) =>
                          current.map((row, i) => (i === index ? { ...row, rewardAmount: e.target.value } : row)))}
                      />
                    </Field>
                    <Button
                      type="button" variant="ghost" size="icon" className="text-destructive"
                      aria-label="Remove slab"
                      onClick={() => setSlabs((current) => current.filter((_, i) => i !== index))}
                    >
                      <Trash2 className="size-4" />
                    </Button>
                  </div>
                ))}
              </div>

              <Button
                type="button" variant="outline" size="sm" className="mt-2"
                onClick={() => setSlabs((current) => [...current, { minQuantity: '', rewardAmount: '' }])}
              >
                <Plus className="size-4" /> Add slab
              </Button>

              {slabs.length === 0 && (
                <p className="mt-2 text-xs text-warning">At least one slab is required for a Bag slab scheme.</p>
              )}
            </div>
          ) : null
        }
      />

      <ConfirmDialog
        open={deleting !== null}
        onOpenChange={(open) => !open && setDeleting(null)}
        title="Delete scheme?"
        description={`"${deleting?.name}" will stop applying. Incentives already exported are unaffected.`}
        isPending={crud.remove.isPending}
        onConfirm={() => deleting && crud.remove.mutate({ id: deleting.id })}
      />
    </>
  );
}

/**
 * Read-only. Progress Bags (fractional, how close) and Full Eligible Bags
 * (whole, what actually counts) are shown as two distinct numbers on
 * purpose — conflating them is exactly the bug this feature exists to
 * avoid.
 */
function BagIncentiveCard({ title, card }: { title: string; card: BagCard | null }) {
  return (
    <Card>
      <CardHeader className="flex flex-row items-center justify-between">
        <CardTitle className="flex items-center gap-2 text-sm">
          <Package className="size-4 text-muted-foreground" aria-hidden />
          {title}
        </CardTitle>
        {card && <span className="text-xs text-muted-foreground">{card.ruleName}</span>}
      </CardHeader>
      <CardContent>
        {!card ? (
          <p className="text-sm text-muted-foreground">No active scheme configured.</p>
        ) : (
          <div className="grid grid-cols-2 gap-x-4 gap-y-2 text-sm">
            <div>
              <p className="text-xs text-muted-foreground">Progress Bags</p>
              <p className="font-medium tabular">{formatNumber(card.progressBags, 3)}</p>
            </div>
            <div>
              <p className="text-xs text-muted-foreground">Full Eligible Bags</p>
              <p className="font-medium tabular">{formatNumber(card.fullEligibleBags)}</p>
            </div>
            <div>
              <p className="text-xs text-muted-foreground">Next slab</p>
              <p className="font-medium tabular">
                {card.nextSlabBags != null ? `${formatNumber(card.nextSlabBags)} Bags` : '—'}
              </p>
            </div>
            <div>
              <p className="text-xs text-muted-foreground">Remaining to next slab</p>
              <p className="font-medium tabular">
                {card.nextSlabBags != null
                  ? `${formatNumber(Math.max(0, card.nextSlabBags - card.fullEligibleBags))} Bags`
                  : '—'}
              </p>
            </div>
            <div>
              <p className="text-xs text-muted-foreground">Potential reward</p>
              <p className="font-medium tabular">{card.nextSlabReward != null ? formatCurrency(card.nextSlabReward) : '—'}</p>
            </div>
            <div>
              <p className="text-xs text-muted-foreground">Earned</p>
              <p className={cn('font-medium tabular', card.earned ? 'text-success' : '')}>
                {formatCurrency(card.amount)}
              </p>
            </div>
          </div>
        )}
      </CardContent>
    </Card>
  );
}
