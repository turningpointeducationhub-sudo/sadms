import { AlertCircle, Eye, EyeOff, Warehouse } from 'lucide-react';
import * as React from 'react';
import { Navigate } from 'react-router-dom';
import { LanguageSwitcher } from '@/components/layout/LanguageSwitcher';
import { TranslationWarning } from '@/components/layout/TranslationWarning';
import { Button, Card, Field, Input } from '@/components/ui';
import { useT } from '@/i18n';
import { parseApiError } from '@/lib/api';
import { useAuth } from '@/store/auth';

export function LoginPage() {
  const t = useT();
  const login = useAuth((state) => state.login);
  const status = useAuth((state) => state.status);
  const user = useAuth((state) => state.user);

  const [identifier, setIdentifier] = React.useState('');
  const [password, setPassword] = React.useState('');
  const [showPassword, setShowPassword] = React.useState(false);
  const [error, setError] = React.useState<string | null>(null);
  const [fieldErrors, setFieldErrors] = React.useState<Record<string, string[]>>({});
  const [submitting, setSubmitting] = React.useState(false);

  // An administrator-set password is single-use — send them to satisfy that
  // before the normal app (and AppShell's own protected queries) ever mounts.
  if (status === 'authenticated') {
    return <Navigate to={user?.mustChangePassword ? '/change-password' : '/'} replace />;
  }

  async function handleSubmit(event: React.FormEvent) {
    event.preventDefault();
    setError(null);
    setFieldErrors({});
    setSubmitting(true);

    try {
      await login(identifier, password);
    } catch (caught) {
      const parsed = parseApiError(caught);
      setError(parsed.message);
      setFieldErrors(parsed.details ?? {});
    } finally {
      setSubmitting(false);
    }
  }

  return (
    <div className="flex min-h-screen items-center justify-center bg-gradient-to-br from-sidebar via-sidebar to-primary/40 p-4">
      <div className="w-full max-w-sm">
        <TranslationWarning className="mb-4 rounded-md border" />
        <div className="mb-6 text-center">
          <div className="mx-auto mb-3 grid size-12 place-items-center rounded-xl bg-white/10 backdrop-blur">
            <Warehouse className="size-6 text-white" />
          </div>
          <h1 className="text-xl font-semibold text-white">Distribution SFA</h1>
          <p className="mt-1 text-sm text-white/70">{t('login.tagline')}</p>
        </div>

        <Card className="p-6">
          <LanguageSwitcher className="mb-4 justify-end" />
          <form onSubmit={handleSubmit} className="space-y-4" noValidate>
            {error && (
              <div
                role="alert"
                className="flex items-start gap-2 rounded-md border border-destructive/30 bg-destructive/10 p-3 text-sm text-destructive"
              >
                <AlertCircle className="mt-0.5 size-4 shrink-0" />
                <span>{error}</span>
              </div>
            )}

            <Field
              label={t('login.identifier')}
              htmlFor="identifier"
              required
              error={fieldErrors.identifier?.[0]}
              hint={t('login.identifierHint')}
            >
              <Input
                id="identifier"
                name="identifier"
                autoComplete="username"
                autoFocus
                required
                value={identifier}
                onChange={(event) => setIdentifier(event.target.value)}
                placeholder={t('login.identifierPlaceholder')}
                aria-invalid={Boolean(fieldErrors.identifier)}
              />
            </Field>

            <Field label={t('login.password')} htmlFor="password" required error={fieldErrors.password?.[0]}>
              <div className="relative">
                <Input
                  id="password"
                  name="password"
                  type={showPassword ? 'text' : 'password'}
                  autoComplete="current-password"
                  required
                  className="pr-10"
                  value={password}
                  onChange={(event) => setPassword(event.target.value)}
                  aria-invalid={Boolean(fieldErrors.password)}
                />
                <button
                  type="button"
                  onClick={() => setShowPassword((visible) => !visible)}
                  className="absolute right-0 top-0 grid h-9 w-9 place-items-center text-muted-foreground hover:text-foreground"
                  aria-label={showPassword ? t('login.hidePassword') : t('login.showPassword')}
                  tabIndex={-1}
                >
                  {showPassword ? <EyeOff className="size-4" /> : <Eye className="size-4" />}
                </button>
              </div>
            </Field>

            <Button type="submit" className="w-full" loading={submitting}>
              {t('login.signIn')}
            </Button>
          </form>
        </Card>

        {import.meta.env.DEV && (
          <Card className="mt-4 bg-card/90 p-3 text-xs">
            <p className="mb-1.5 font-semibold text-muted-foreground">Demo accounts (development only)</p>
            <div className="space-y-1 font-mono text-[11px] text-muted-foreground">
              <p>admin@sfa.test · Admin@12345 — Super Admin</p>
              <p>sunil@sfa.test · Admin@12345 — Sales Executive</p>
              <p>retailer@sfa.test · Admin@12345 — Retailer</p>
            </div>
          </Card>
        )}
      </div>
    </div>
  );
}
