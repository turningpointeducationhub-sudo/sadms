import { AlertCircle, Eye, EyeOff, KeyRound } from 'lucide-react';
import * as React from 'react';
import { Navigate, useNavigate } from 'react-router-dom';
import { toast } from 'sonner';
import { Button, Card, Field, Input, LoadingBlock } from '@/components/ui';
import { apiPost, clearSession, parseApiError } from '@/lib/api';
import { useAuth } from '@/store/auth';

/**
 * A password field with its own show/hide toggle, matching LoginPage's inline
 * pattern rather than a new shared component — this is the only other place
 * it is needed, and three copies of the toggle markup would be worse than one
 * local helper.
 */
function PasswordField({
  id, label, autoComplete, hint, required, error, value, onChange,
}: {
  id: string;
  label: string;
  autoComplete: string;
  hint?: string;
  required?: boolean;
  error?: string;
  value: string;
  onChange: (value: string) => void;
}) {
  const [visible, setVisible] = React.useState(false);

  return (
    <Field label={label} htmlFor={id} required={required} error={error} hint={hint}>
      <div className="relative">
        <Input
          id={id}
          name={id}
          type={visible ? 'text' : 'password'}
          autoComplete={autoComplete}
          required={required}
          className="pr-10"
          value={value}
          onChange={(event) => onChange(event.target.value)}
          aria-invalid={Boolean(error)}
        />
        <button
          type="button"
          onClick={() => setVisible((current) => !current)}
          className="absolute right-0 top-0 grid h-9 w-9 place-items-center text-muted-foreground hover:text-foreground"
          aria-label={visible ? 'Hide password' : 'Show password'}
          tabIndex={-1}
        >
          {visible ? <EyeOff className="size-4" /> : <Eye className="size-4" />}
        </button>
      </div>
    </Field>
  );
}

export function ChangePasswordPage() {
  const status = useAuth((state) => state.status);
  const user = useAuth((state) => state.user);
  const navigate = useNavigate();

  const [currentPassword, setCurrentPassword] = React.useState('');
  const [newPassword, setNewPassword] = React.useState('');
  const [confirmPassword, setConfirmPassword] = React.useState('');
  const [error, setError] = React.useState<string | null>(null);
  const [fieldErrors, setFieldErrors] = React.useState<Record<string, string[]>>({});
  const [submitting, setSubmitting] = React.useState(false);

  if (status === 'loading') {
    return (
      <div className="grid min-h-screen place-items-center">
        <LoadingBlock label="Restoring your session…" />
      </div>
    );
  }

  if (status === 'unauthenticated') return <Navigate to="/login" replace />;

  // Nothing to do here for an account that isn't required to change its
  // password — this page exists to satisfy that one requirement, not as a
  // general-purpose "change my password" settings screen.
  if (user && !user.mustChangePassword) {
    return <Navigate to="/" replace />;
  }

  async function handleSubmit(event: React.FormEvent) {
    event.preventDefault();
    setError(null);
    setFieldErrors({});

    if (newPassword !== confirmPassword) {
      setFieldErrors({ passwordConfirmation: ['The two passwords do not match.'] });

      return;
    }

    setSubmitting(true);

    try {
      await apiPost('/auth/change-password', {
        currentPassword,
        newPassword,
        passwordConfirmation: confirmPassword,
      });

      /*
       * The backend revokes every refresh token for this user on a password
       * change — including the one behind the current session — and says so
       * in its own success message. Trying to keep this tab signed in would
       * just mean the very next protected request comes back
       * "session taken over" instead. Signing out here and asking for a
       * fresh login is what the backend actually left valid.
       */
      clearSession();
      useAuth.setState({ user: null, status: 'unauthenticated' });
      toast.success('Password updated. Please sign in with your new password.');
      navigate('/login', { replace: true });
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
            <KeyRound className="size-6 text-white" />
          </div>
          <h1 className="text-xl font-semibold text-white">Set a new password</h1>
          <p className="mt-1 text-sm text-white/70">
            Your administrator created this account with a temporary password. Please create a new
            password before continuing.
          </p>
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

            <PasswordField
              id="currentPassword"
              label="Current (temporary) password"
              autoComplete="current-password"
              required
              error={fieldErrors.currentPassword?.[0]}
              value={currentPassword}
              onChange={setCurrentPassword}
            />

            <PasswordField
              id="newPassword"
              label="New password"
              autoComplete="new-password"
              required
              hint="At least 10 characters."
              error={fieldErrors.newPassword?.[0]}
              value={newPassword}
              onChange={setNewPassword}
            />

            <PasswordField
              id="passwordConfirmation"
              label="Confirm new password"
              autoComplete="new-password"
              required
              error={fieldErrors.passwordConfirmation?.[0]}
              value={confirmPassword}
              onChange={setConfirmPassword}
            />

            <Button type="submit" className="w-full" loading={submitting}>
              Set password
            </Button>
          </form>
        </Card>
      </div>
    </div>
  );
}
