import { AlertCircle, Eye, EyeOff, Warehouse } from 'lucide-react';
import * as React from 'react';
import { Navigate } from 'react-router-dom';
import { Button, Card, Field, Input } from '@/components/ui';
import { parseApiError } from '@/lib/api';
import { useAuth } from '@/store/auth';

export function LoginPage() {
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
        <div className="mb-6 text-center">
          <div className="mx-auto mb-3 grid size-12 place-items-center rounded-xl bg-white/10 backdrop-blur">
            <Warehouse className="size-6 text-white" />
          </div>
          <h1 className="text-xl font-semibold text-white">Distribution SFA</h1>
          <p className="mt-1 text-sm text-white/70">Sales Force Automation &amp; Order Management</p>
        </div>

        <Card className="p-6">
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
              label="Email or mobile number"
              htmlFor="identifier"
              required
              error={fieldErrors.identifier?.[0]}
              hint="Field staff can sign in with their 10-digit mobile number."
            >
              <Input
                id="identifier"
                name="identifier"
                autoComplete="username"
                autoFocus
                required
                value={identifier}
                onChange={(event) => setIdentifier(event.target.value)}
                placeholder="Enter your email or mobile number"
                aria-invalid={Boolean(fieldErrors.identifier)}
              />
            </Field>

            <Field label="Password" htmlFor="password" required error={fieldErrors.password?.[0]}>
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
                  aria-label={showPassword ? 'Hide password' : 'Show password'}
                  tabIndex={-1}
                >
                  {showPassword ? <EyeOff className="size-4" /> : <Eye className="size-4" />}
                </button>
              </div>
            </Field>

            <Button type="submit" className="w-full" loading={submitting}>
              Sign in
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
