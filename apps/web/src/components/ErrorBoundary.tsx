import { AlertTriangle, RotateCw } from 'lucide-react';
import * as React from 'react';
import { LanguageSwitcher } from '@/components/layout/LanguageSwitcher';
import { Button } from '@/components/ui';
import { translate, useLanguage } from '@/i18n';

/**
 * Top-level render-error safety net.
 *
 * Before this existed, nothing in the tree caught a thrown render error —
 * React's own behaviour is to unmount the whole application on an uncaught
 * error, which reads to a field user as "the app is sometimes just blank."
 * A boundary must be a class component; React has no Hook equivalent for
 * getDerivedStateFromError/componentDidCatch.
 *
 * "Retry" first tries to recover in place (remount the subtree, cheap and
 * fast, works for a transient render error). If the same subtree throws
 * again, it falls back to a full reload, which also clears any bad
 * component-local state a retry alone would preserve.
 */

interface Props {
  children: React.ReactNode;
}

interface State {
  hasError: boolean;
  retriedInPlace: boolean;
}

/**
 * P29b — whether the browser is machine-translating the page. Chrome marks <html> with `translated-ltr`/`-rtl` and
 * rewrites its `lang`; the translation replaces text under React, which makes later updates fail (reproduced: a
 * translated page crashes here the moment a save button switches to its saving state — after the save request has
 * already been sent). SADMS has no Hindi/Marathi screens of its own yet, so translation is not blocked; this says so
 * when it is the likely cause.
 */
export function pageIsTranslated(): boolean {
  const root = document.documentElement;

  // P30: SADMS sets <html lang> itself (hi / mr when chosen), so only a lang it did not set counts as translation.
  return root.classList.contains('translated-ltr') || root.classList.contains('translated-rtl')
    || (root.lang !== '' && root.lang.toLowerCase().slice(0, 2) !== useLanguage.getState().lang);
}

export class ErrorBoundary extends React.Component<Props, State> {
  state: State = { hasError: false, retriedInPlace: false };

  static getDerivedStateFromError(): State {
    return { hasError: true, retriedInPlace: false };
  }

  componentDidCatch(error: unknown, info: React.ErrorInfo): void {
    // eslint-disable-next-line no-console
    console.error('Unhandled render error', error, info.componentStack);
  }

  private handleRetry = (): void => {
    if (this.state.retriedInPlace) {
      window.location.reload();
      return;
    }

    this.setState({ hasError: false, retriedInPlace: true });
  };

  render(): React.ReactNode {
    if (!this.state.hasError) return this.props.children;

    return (
      <div className="grid min-h-screen place-items-center p-6">
        <div className="flex max-w-sm flex-col items-center gap-3 text-center">
          <div className="rounded-full bg-destructive/10 p-3 text-destructive">
            <AlertTriangle className="size-6" />
          </div>
          <div>
            <p className="font-medium text-foreground">{translate('common.somethingWrong')}</p>
            <p className="mt-1 text-sm text-muted-foreground">{translate('err.mayBeSaved')}</p>
            {pageIsTranslated() && (
              <>
                <p className="mt-2 text-sm font-medium text-foreground" data-testid="error-translated">
                  {translate('err.translated')}
                </p>
                {/* P30 — works before sign-in too: this screen can replace the sign-in page itself. */}
                <LanguageSwitcher className="mt-3 justify-center" />
              </>
            )}
          </div>
          <Button onClick={this.handleRetry} className="mt-1">
            <RotateCw className="size-4" />
            {translate('common.retry')}
          </Button>
        </div>
      </div>
    );
  }
}
