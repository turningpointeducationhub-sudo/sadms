import { X } from 'lucide-react';
import * as React from 'react';
import { Button } from '@/components/ui';
import { useT } from '@/i18n';
import { cn } from '@/lib/utils';

/**
 * P37 — searchable multi-select of salespersons for the vehicle-plan order picker.
 *
 * Selection is by salesperson ID (two people with the same name stay separate; the optional code disambiguates).
 * Nothing selected means "all salespersons". Selected names show as removable chips with a Clear all button.
 * Inactive/deleted salespersons that still own candidate orders are listed and marked, so their historical orders can be
 * picked too. Works with touch (large rows) and keyboard (Enter toggles the highlighted row, Escape closes).
 */
export interface SalespersonOption {
  id: string;
  label: string;
  sublabel?: string | null;
  inactive?: boolean;
}

interface Props {
  options: SalespersonOption[];
  value: string[];
  onChange: (ids: string[]) => void;
  id?: string;
}

export function SalespersonMultiSelect({ options, value, onChange, id = 'ep-se' }: Props) {
  const t = useT();
  const [open, setOpen] = React.useState(false);
  const [text, setText] = React.useState('');
  const [active, setActive] = React.useState(0);
  const rootRef = React.useRef<HTMLDivElement>(null);

  const selected = React.useMemo(() => new Set(value), [value]);
  const byId = React.useMemo(() => new Map(options.map((o) => [o.id, o])), [options]);
  const needle = text.trim().toLowerCase();
  const shown = options.filter((o) => needle === '' || `${o.label} ${o.sublabel ?? ''}`.toLowerCase().includes(needle));

  React.useEffect(() => {
    if (!open) return undefined;
    const close = (e: MouseEvent | TouchEvent) => {
      if (rootRef.current && !rootRef.current.contains(e.target as Node)) setOpen(false);
    };
    document.addEventListener('mousedown', close);
    document.addEventListener('touchstart', close);
    return () => { document.removeEventListener('mousedown', close); document.removeEventListener('touchstart', close); };
  }, [open]);

  const toggle = (optionId: string) => {
    onChange(selected.has(optionId) ? value.filter((v) => v !== optionId) : [...value, optionId]);
  };
  const nameOf = (optionId: string) => {
    const o = byId.get(optionId);
    return o ? `${o.label}${o.sublabel ? ` (${o.sublabel})` : ''}` : optionId;
  };

  return (
    <div ref={rootRef} className="relative min-w-[220px] flex-1 sm:max-w-md">
      <input
        id={id}
        type="text"
        role="combobox"
        aria-expanded={open}
        aria-controls={`${id}-list`}
        autoComplete="off"
        value={text}
        placeholder={value.length === 0 ? t('vp.allSalespeople') : t('vp.spSelected', { n: value.length })}
        onFocus={() => setOpen(true)}
        onChange={(e) => { setText(e.target.value); setOpen(true); setActive(0); }}
        onKeyDown={(e) => {
          if (e.key === 'Escape') setOpen(false);
          else if (e.key === 'ArrowDown') { e.preventDefault(); setOpen(true); setActive((a) => Math.min(a + 1, shown.length - 1)); }
          else if (e.key === 'ArrowUp') { e.preventDefault(); setActive((a) => Math.max(a - 1, 0)); }
          else if (e.key === 'Enter' && open && shown[active]) { e.preventDefault(); toggle(shown[active]!.id); }
        }}
        className="flex h-10 w-full rounded-md border border-input bg-background px-3 py-2 text-sm shadow-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
      />
      {open && (
        <ul
          id={`${id}-list`}
          role="listbox"
          aria-multiselectable="true"
          className="absolute z-30 mt-1 max-h-64 w-full overflow-auto rounded-md border border-border bg-popover text-popover-foreground shadow-lg"
        >
          {shown.length === 0 && <li className="px-3 py-3 text-sm text-muted-foreground">{t('vp.spNoMatch')}</li>}
          {shown.map((o, i) => (
            <li
              key={o.id}
              role="option"
              aria-selected={selected.has(o.id)}
              onMouseEnter={() => setActive(i)}
              onClick={() => toggle(o.id)}
              className={cn('flex min-h-[44px] cursor-pointer items-center gap-2 px-3 py-2 text-sm', i === active && 'bg-muted')}
            >
              <input type="checkbox" readOnly tabIndex={-1} checked={selected.has(o.id)} className="size-4 accent-primary" aria-hidden="true" />
              <span className="min-w-0 flex-1 truncate">{o.label}{o.sublabel ? <span className="text-muted-foreground"> ({o.sublabel})</span> : null}</span>
              {o.inactive && <span className="shrink-0 rounded border border-border px-1.5 text-[10px] uppercase text-muted-foreground">{t('vp.spInactive')}</span>}
            </li>
          ))}
        </ul>
      )}
      {value.length > 0 && (
        <div className="mt-1.5 flex flex-wrap items-center gap-1.5" data-testid="ep-se-chips">
          {value.map((v) => (
            <span key={v} className="inline-flex items-center gap-1 rounded-full border border-border bg-muted px-2 py-0.5 text-xs">
              {nameOf(v)}
              <button type="button" aria-label={t('vp.spRemove', { name: nameOf(v) })} onClick={() => toggle(v)} className="rounded-full p-0.5 hover:bg-background">
                <X className="size-3" />
              </button>
            </span>
          ))}
          <Button type="button" size="sm" variant="ghost" onClick={() => onChange([])}>{t('vp.spClearAll')}</Button>
        </div>
      )}
    </div>
  );
}
