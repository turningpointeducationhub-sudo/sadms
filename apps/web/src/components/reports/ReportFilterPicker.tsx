import { useInfiniteQuery } from '@tanstack/react-query';
import { Check, ChevronDown, Search, X } from 'lucide-react';
import * as React from 'react';
import { Badge, Button, Field, Input } from '@/components/ui';
import { useDebounced } from '@/hooks/useListParams';
import { useT, type MessageKey } from '@/i18n';
import { apiGet } from '@/lib/api';
import { cn } from '@/lib/utils';

/**
 * P34 — one Sales Report filter (Retailer, Product, Category, …): "All" by default, any number of values.
 *
 * The list comes from the server a page at a time (50, "Load more" and loading on scroll) and search runs on the server
 * over the WHOLE list, so nothing is silently limited to the first page. Inactive and deleted records are listed (their
 * past sales are still reportable) and labelled. Choosing values only changes the draft — the report changes on Apply.
 */

export interface FilterOption {
  id: string;
  label: string;
  detail: string | null;
  status: 'active' | 'inactive' | 'deleted' | null;
}

interface OptionsPage {
  items: FilterOption[];
  total: number;
  page: number;
  perPage: number;
  totalPages: number;
}

const PER_PAGE = 50;
export const UNASSIGNED = '__unassigned__';

export function StatusBadge({ status }: { status: FilterOption['status'] }) {
  const t = useT();
  if (status === 'deleted') return <Badge tone="danger">{t('sr.deleted')}</Badge>;
  if (status === 'inactive') return <Badge tone="neutral">{t('sr.inactive')}</Badge>;

  return null;
}

/** The label a person reads for an option ("Unassigned" and unknown values in the interface language). */
export function optionLabel(o: FilterOption & { found?: boolean }, t: (k: MessageKey) => string): string {
  if (o.id === UNASSIGNED) return t('sr.unassigned');
  if (o.found === false) return t('sr.notAvailable');

  return o.label;
}

export function ReportFilterPicker({ type, label, placeholder, value, onChange }: {
  type: string;
  label: string;
  placeholder: string;
  value: FilterOption[];
  onChange: (next: FilterOption[]) => void;
}) {
  const t = useT();
  const [open, setOpen] = React.useState(false);
  const [text, setText] = React.useState('');
  const [active, setActive] = React.useState(0);
  const search = useDebounced(text.trim(), 300);
  const id = `sr-${type}`;
  const listId = React.useId();
  const rootRef = React.useRef<HTMLDivElement>(null);
  const listRef = React.useRef<HTMLUListElement>(null);

  const options = useInfiniteQuery({
    queryKey: ['sales-report-options', type, search],
    queryFn: ({ pageParam }) => apiGet<OptionsPage>('/reports/sales-report/options', { type, search, page: pageParam, perPage: PER_PAGE }),
    initialPageParam: 1,
    getNextPageParam: (last) => (last.page < last.totalPages ? last.page + 1 : undefined),
    enabled: open,
    staleTime: 60_000,
  });
  const items = React.useMemo(() => options.data?.pages.flatMap((p) => p.items) ?? [], [options.data]);
  const total = options.data?.pages[0]?.total ?? 0;
  const selectedIds = React.useMemo(() => new Set(value.map((v) => v.id)), [value]);
  const loadMore = React.useCallback(() => {
    if (options.hasNextPage && !options.isFetchingNextPage) void options.fetchNextPage();
  }, [options]);

  // Close only on a tap outside (not on blur), so scrolling the list on a phone never closes it.
  React.useEffect(() => {
    if (!open) return undefined;
    const onDown = (e: PointerEvent) => { if (!rootRef.current?.contains(e.target as Node)) setOpen(false); };
    document.addEventListener('pointerdown', onDown);

    return () => document.removeEventListener('pointerdown', onDown);
  }, [open]);
  React.useEffect(() => { setActive(0); }, [search]);
  React.useEffect(() => {
    listRef.current?.querySelector<HTMLElement>(`[data-index="${active}"]`)?.scrollIntoView({ block: 'nearest' });
  }, [active]);

  const toggle = (o: FilterOption) => {
    onChange(selectedIds.has(o.id) ? value.filter((v) => v.id !== o.id) : [...value, o]);
  };
  const summary = value.length === 0 ? t('sr.all')
    : value.length === 1 ? optionLabel(value[0]!, t)
      : t('sr.nSelected', { n: value.length });

  return (
    <Field label={label} htmlFor={id} className="min-w-0">
      <div className="relative" ref={rootRef}>
        <button
          type="button"
          id={id}
          aria-haspopup="listbox"
          aria-expanded={open}
          onClick={() => setOpen((o) => !o)}
          className={cn(
            'flex h-9 w-full min-w-0 items-center gap-2 rounded-md border border-input bg-background px-3 text-left text-sm shadow-sm',
            value.length > 0 && 'border-primary/60 bg-primary/5',
          )}
        >
          <span className={cn('min-w-0 flex-1 truncate', value.length === 0 && 'text-muted-foreground')}>{summary}</span>
          {value.length === 1 && <StatusBadge status={value[0]!.status} />}
          <ChevronDown className="size-4 shrink-0 text-muted-foreground" />
        </button>

        {open && (
          <div className="absolute left-0 right-0 z-30 mt-1 overflow-hidden rounded-md border border-border bg-popover text-sm shadow-lg">
            <div className="relative border-b border-border p-2">
              <Search className="pointer-events-none absolute left-4 top-4 size-4 text-muted-foreground" />
              <Input
                role="combobox"
                aria-label={placeholder}
                aria-expanded
                aria-controls={listId}
                aria-autocomplete="list"
                autoComplete="off"
                autoFocus
                className="pl-8"
                placeholder={placeholder}
                value={text}
                onChange={(e) => setText(e.target.value)}
                onKeyDown={(e) => {
                  if (e.key === 'ArrowDown') {
                    e.preventDefault();
                    if (active >= items.length - 1) loadMore(); else setActive((i) => i + 1);
                  }
                  if (e.key === 'ArrowUp') { e.preventDefault(); setActive((i) => Math.max(i - 1, 0)); }
                  if (e.key === 'Enter' && items[active]) { e.preventDefault(); toggle(items[active]!); }
                  if (e.key === 'Escape') setOpen(false);
                }}
              />
            </div>

            {value.length > 0 && (
              <div className="flex flex-wrap items-center gap-1 border-b border-border bg-muted/40 px-2 py-2 text-xs">
                <span className="mr-1 text-muted-foreground">{t('sr.selected')}:</span>
                {value.map((v) => (
                  <button
                    key={v.id}
                    type="button"
                    onClick={() => toggle(v)}
                    className="inline-flex max-w-full items-center gap-1 rounded-full border border-border bg-background px-2 py-0.5"
                    aria-label={t('sr.removeFilter', { label: optionLabel(v, t) })}
                  >
                    <span className="truncate">{optionLabel(v, t)}</span>
                    <X className="size-3 shrink-0" />
                  </button>
                ))}
              </div>
            )}

            <ul
              id={listId}
              ref={listRef}
              role="listbox"
              aria-multiselectable="true"
              aria-label={label}
              onScroll={(e) => {
                const el = e.currentTarget;
                if (el.scrollHeight - el.scrollTop - el.clientHeight < 120) loadMore();
              }}
              className="max-h-[min(50vh,20rem)] overflow-y-auto overscroll-contain p-1"
            >
              {options.isLoading && <li className="px-3 py-2 text-muted-foreground">{t('sr.loading')}</li>}
              {options.isError && <li className="px-3 py-2 text-destructive">{t('sr.loadError')}</li>}
              {!options.isLoading && !options.isError && items.length === 0 && (
                <li className="px-3 py-2 text-muted-foreground">{search ? t('sr.noMatch', { q: search }) : t('sr.noOptions')}</li>
              )}
              {items.map((o, i) => {
                const on = selectedIds.has(o.id);

                return (
                  <li
                    key={o.id}
                    data-index={i}
                    role="option"
                    aria-selected={on}
                    onMouseDown={(e) => e.preventDefault()}
                    onClick={() => toggle(o)}
                    onMouseEnter={() => setActive(i)}
                    className={cn('flex min-h-11 cursor-pointer items-center gap-2 rounded px-2 py-1.5', i === active && 'bg-accent')}
                  >
                    <span className={cn('flex size-4 shrink-0 items-center justify-center rounded border',
                      on ? 'border-primary bg-primary text-primary-foreground' : 'border-input')}>
                      {on && <Check className="size-3" />}
                    </span>
                    <span className="min-w-0 flex-1">
                      <span className={cn('block truncate', on && 'font-semibold', o.id === UNASSIGNED && 'italic')}>{optionLabel(o, t)}</span>
                      {o.detail && o.id !== UNASSIGNED && <span className="block truncate text-xs text-muted-foreground">{o.detail}</span>}
                    </span>
                    <StatusBadge status={o.status} />
                  </li>
                );
              })}
            </ul>

            <div className="flex flex-wrap items-center justify-between gap-2 border-t border-border px-2 py-2 text-xs text-muted-foreground">
              <span aria-live="polite">{total > 0 ? t('sr.showing', { shown: items.length, total }) : ''}</span>
              <span className="flex gap-1">
                {options.hasNextPage && (
                  <Button type="button" variant="outline" size="sm" className="h-7" onMouseDown={(e) => e.preventDefault()}
                    onClick={loadMore} disabled={options.isFetchingNextPage}>
                    {options.isFetchingNextPage ? t('sr.loading') : t('sr.loadMore')}
                  </Button>
                )}
                {value.length > 0 && (
                  <Button type="button" variant="ghost" size="sm" className="h-7" onClick={() => onChange([])}>{t('sr.clear')}</Button>
                )}
                <Button type="button" size="sm" className="h-7" onClick={() => setOpen(false)}>{t('sr.done')}</Button>
              </span>
            </div>
          </div>
        )}
      </div>
    </Field>
  );
}
