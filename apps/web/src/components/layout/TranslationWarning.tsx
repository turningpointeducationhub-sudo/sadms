import { AlertTriangle } from 'lucide-react';
import * as React from 'react';
import { LanguageSwitcher } from '@/components/layout/LanguageSwitcher';
import { translateIn, useLanguage, type Lang } from '@/i18n';

/**
 * P30 — shown while a browser machine-translates SADMS despite translate="no" (a request browsers may ignore; a person
 * can also force it). Chrome marks <html> with `translated-ltr` / `translated-rtl` and rewrites its `lang`; either is
 * taken as "translated". The message is given in all three languages at once — the person may not read the one the
 * translation produced — with the browser step to stop it and SADMS's own language buttons right inside.
 */
export function useBrowserTranslation(): boolean {
  const lang = useLanguage((s) => s.lang);
  const read = React.useCallback(() => {
    const root = document.documentElement;
    return root.classList.contains('translated-ltr') || root.classList.contains('translated-rtl')
      || (root.lang !== '' && root.lang.toLowerCase().slice(0, 2) !== lang);
  }, [lang]);
  const [translated, setTranslated] = React.useState(read);

  React.useEffect(() => {
    setTranslated(read());
    const observer = new MutationObserver(() => setTranslated(read()));
    observer.observe(document.documentElement, { attributes: true, attributeFilter: ['class', 'lang'] });

    return () => observer.disconnect();
  }, [read]);

  return translated;
}

const ORDER: Lang[] = ['hi', 'mr', 'en'];

export function TranslationWarning({ className }: { className?: string }) {
  const translated = useBrowserTranslation();
  if (!translated) return null;

  return (
    <div
      role="alert"
      translate="no"
      data-testid="translation-warning"
      className={`border-b border-warning/40 bg-warning/10 px-4 py-3 text-sm text-foreground ${className ?? ''}`}
    >
      <div className="flex items-start gap-2">
        <AlertTriangle className="mt-0.5 size-4 shrink-0 text-warning" aria-hidden />
        <div className="min-w-0 space-y-1.5">
          {ORDER.map((l) => (
            <p key={l} lang={l}>
              <span className="font-medium">{translateIn(l, 'tw.title')}</span> {translateIn(l, 'tw.steps')}
            </p>
          ))}
          <LanguageSwitcher className="pt-1" />
        </div>
      </div>
    </div>
  );
}
