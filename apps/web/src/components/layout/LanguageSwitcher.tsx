import { Languages } from 'lucide-react';
import { LANGUAGES, useLanguage, useT } from '@/i18n';
import { cn } from '@/lib/utils';

/**
 * P30 — English / हिंदी / मराठी. Changing it only re-labels the screen: whatever is being entered (a retailer form, an
 * order's cart) stays as it is, nothing is submitted, and a pending save keeps its submission key (the key is built from
 * ids and quantities, never from labels). Each choice is written in its own script so it can be found in any language.
 */
export function LanguageSwitcher({ className, tone = 'default' }: { className?: string; tone?: 'default' | 'sidebar' }) {
  const t = useT();
  const lang = useLanguage((s) => s.lang);
  const setLanguage = useLanguage((s) => s.setLanguage);

  return (
    <div className={cn('flex items-center gap-2', className)}>
      <Languages className={cn('size-4 shrink-0', tone === 'sidebar' ? 'text-sidebar-muted' : 'text-muted-foreground')} aria-hidden />
      <div role="radiogroup" aria-label={t('lang.label')} className="inline-flex rounded-md border border-border p-0.5" data-testid="ui-lang">
        {LANGUAGES.map((l) => (
          <button
            key={l.code}
            type="button"
            role="radio"
            aria-checked={lang === l.code}
            lang={l.code}
            onClick={() => setLanguage(l.code)}
            className={cn(
              'min-h-9 rounded px-2.5 text-sm transition-colors',
              lang === l.code
                ? 'bg-primary text-primary-foreground'
                : tone === 'sidebar' ? 'text-sidebar-foreground hover:bg-white/10' : 'text-foreground hover:bg-accent',
            )}
          >
            {l.label}
          </button>
        ))}
      </div>
    </div>
  );
}
