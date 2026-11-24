import * as React from 'react';
import { ImageUpload } from '@/components/forms/ImageUpload';
import {
  Button, Field, Input, Select,
} from '@/components/ui';
import {
  DIALOG_SCREEN_CENTRED, Dialog, DialogBody, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle,
} from '@/components/ui/dialog';
import type { FieldErrors } from '@/hooks/useCrud';
import { useT } from '@/i18n';
import { cn } from '@/lib/utils';

/**
 * Config-driven form dialog.
 *
 * Every create/edit screen in the app is the same shape: a grid of labelled
 * inputs, grouped into sections, with server-side field errors mapped back
 * onto the right control. Written out longhand per module that becomes ten
 * copies of the same error-handling code, and nine of them will drift.
 *
 * So each module declares its fields as data and this renders them —
 * deliberately mirroring the CRUD factory on the API side.
 */

export type FieldType =
  | 'text' | 'number' | 'email' | 'tel' | 'date' | 'password'
  | 'select' | 'textarea' | 'checkbox' | 'multiselect' | 'image';

export interface FormFieldConfig {
  name: string;
  label: string;
  type?: FieldType;
  required?: boolean;
  hint?: string;
  placeholder?: string;
  options?: Array<{ value: string; label: string }>;
  /** Empty-option label for a select. Omit on a required select. */
  emptyLabel?: string;
  span?: 1 | 2 | 'full';
  min?: number;
  max?: number;
  step?: string;
  maxLength?: number;
  rows?: number;
  /** Heading this field appears under. Fields with no section come first. */
  section?: string;
  /** Hide the field unless this predicate passes. */
  visible?: (values: FormValues) => boolean;
  /** Uppercase as the user types — GSTIN, PAN, codes. */
  uppercase?: boolean;
  readOnly?: boolean;
  /** For `type: 'image'` only — offer a "Take Photo" capture input alongside gallery pick. */
  enableCamera?: boolean;
  /** For `type: 'image'` with enableCamera — which camera to hint at. Defaults to 'environment'. */
  cameraFacing?: 'environment' | 'user';
  /** Hints the mobile keyboard layout — 'numeric' for a phone/PIN field, for instance. */
  inputMode?: React.HTMLAttributes<HTMLInputElement>['inputMode'];
  /**
   * Client-side format check, run on submit before the request ever goes out.
   *
   * Returns an error message, or null when the value is fine. Only called for
   * a non-empty value — required-but-missing is already handled by the
   * server's own `required` rule and shown through `fieldErrors`, so this
   * never needs to duplicate that message.
   */
  validate?: (value: FormValues[string]) => string | null;
}

export type FormValues = Record<string, string | number | boolean | string[] | null | undefined>;

/**
 * Write a possibly-dotted field name into a nested payload.
 *
 * A field called "address.city" becomes { address: { city } }, which is the
 * shape the API expects for a retailer's embedded address. The flat dotted
 * name is kept for the form itself so the API's field errors — which come
 * back as "address.stateCode" — land on exactly the right input with no
 * translation layer in between.
 */
function setPath(target: Record<string, unknown>, path: string, value: unknown): void {
  if (!path.includes('.')) {
    target[path] = value;

    return;
  }

  const segments = path.split('.');
  let cursor = target;

  for (const segment of segments.slice(0, -1)) {
    if (typeof cursor[segment] !== 'object' || cursor[segment] === null) {
      cursor[segment] = {};
    }
    cursor = cursor[segment] as Record<string, unknown>;
  }

  cursor[segments[segments.length - 1]!] = value;
}

interface ResourceFormProps {
  open: boolean;
  onOpenChange: (open: boolean) => void;
  title: string;
  description?: string;
  fields: FormFieldConfig[];
  initialValues?: FormValues;
  /**
   * Identity of the record being edited.
   *
   * The form resets when this changes as well as when it opens, so swapping
   * records while the dialog stays open re-syncs the inputs. Without it the
   * previous record's values stay on screen and the user edits row A while
   * believing they are editing row B.
   */
  recordKey?: string | null;
  fieldErrors?: FieldErrors;
  isSaving?: boolean;
  submitLabel?: string;
  size?: 'sm' | 'md' | 'lg' | 'xl';
  onSubmit: (values: Record<string, unknown>) => void;
  /**
   * Escape hatch for content that isn't a single named field — a location
   * capture control, for instance, which sets several nested values at once
   * and shouldn't be shoehorned into the one-field/one-value FormControl
   * model. Rendered after the field grid, inside the scrolling dialog body.
   */
  renderExtra?: (values: FormValues) => React.ReactNode;
  /** P30 — keep the dialog on the phone's screen even when the page is wider than it (see DIALOG_SCREEN_CENTRED). */
  screenCentred?: boolean;
}

/**
 * P29b — the server's message for a field. Nested fields (`address.city`) are validated by the server as their own
 * object, so their errors arrive under the last part of the name (`city`); without this fallback a missing city was
 * reported only as "Please correct the highlighted fields." with nothing highlighted.
 */
function serverError(fieldErrors: FieldErrors, name: string): string | undefined {
  return fieldErrors[name]?.[0] ?? (name.includes('.') ? fieldErrors[name.slice(name.lastIndexOf('.') + 1)]?.[0] : undefined);
}

export function ResourceForm({
  open,
  onOpenChange,
  title,
  description,
  fields,
  initialValues,
  recordKey,
  fieldErrors = {},
  isSaving = false,
  submitLabel,
  size = 'lg',
  onSubmit,
  renderExtra,
  screenCentred = false,
}: ResourceFormProps) {
  const t = useT();
  const [values, setValues] = React.useState<FormValues>({});
  const [clientErrors, setClientErrors] = React.useState<Record<string, string>>({});

  // Reset whenever the dialog opens, so editing record B never shows leftover
  // values from record A.
  React.useEffect(() => {
    if (!open) return;

    const defaults: FormValues = {};
    for (const field of fields) {
      const provided = initialValues?.[field.name];

      defaults[field.name] =
        provided ?? (field.type === 'checkbox' ? false : field.type === 'multiselect' ? [] : '');
    }

    setValues(defaults);
    setClientErrors({});
    // Keyed on `open` AND the record identity, not on initialValues itself —
    // that is a fresh object every render and would reset the form on each
    // keystroke, discarding what the user is typing.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [open, recordKey]);

  const setValue = React.useCallback((name: string, value: FormValues[string]) => {
    setValues((previous) => ({ ...previous, [name]: value }));
    // Editing a field is how a user acts on its error — clearing it here
    // means the message disappears as soon as they start fixing it, rather
    // than sitting stale until the next submit attempt.
    setClientErrors((previous) => {
      if (!(name in previous)) return previous;

      const next = { ...previous };
      delete next[name];

      return next;
    });
  }, []);

  function handleSubmit(event: React.FormEvent) {
    event.preventDefault();

    // A field's own format check runs before anything is sent — the server
    // remains the authority on whether a value is ultimately acceptable, but
    // an obviously malformed phone number doesn't need a round trip to say so.
    const errors: Record<string, string> = {};
    for (const field of fields) {
      if (!field.validate) continue;
      if (field.visible && !field.visible(values)) continue;

      const raw = values[field.name];
      if (raw === '' || raw === undefined || raw === null) continue;

      const message = field.validate(raw);
      if (message) errors[field.name] = message;
    }

    if (Object.keys(errors).length > 0) {
      setClientErrors(errors);

      return;
    }

    const payload: Record<string, unknown> = {};

    for (const field of fields) {
      if (field.visible && !field.visible(values)) continue;
      if (field.readOnly) continue;

      const raw = values[field.name];
      let value: unknown;

      if (field.type === 'checkbox') {
        value = Boolean(raw);
      } else if (field.type === 'multiselect') {
        value = Array.isArray(raw) ? raw : [];
      } else if (raw === '' || raw === undefined) {
        // A required field keeps its empty string so the server returns its
        // own "is required" message rather than a confusing type error.
        value = field.required ? '' : null;
      } else {
        value = field.type === 'number' ? Number(raw) : raw;
      }

      setPath(payload, field.name, value);
    }

    onSubmit(payload);
  }

  const visibleFields = fields.filter((field) => !field.visible || field.visible(values));

  // Preserve declaration order of sections.
  const sections: Array<{ heading?: string; fields: FormFieldConfig[] }> = [];
  for (const field of visibleFields) {
    const last = sections[sections.length - 1];

    if (last && last.heading === field.section) {
      last.fields.push(field);
    } else {
      sections.push({ heading: field.section, fields: [field] });
    }
  }

  return (
    <Dialog open={open} onOpenChange={onOpenChange}>
      <DialogContent size={size} className={screenCentred ? DIALOG_SCREEN_CENTRED : undefined}>
        <form onSubmit={handleSubmit} className="flex min-h-0 flex-1 flex-col" noValidate>
          <DialogHeader>
            <DialogTitle>{title}</DialogTitle>
            {description && <DialogDescription>{description}</DialogDescription>}
          </DialogHeader>

          <DialogBody>
            {sections.map((section, index) => (
              <div key={section.heading ?? index} className={index > 0 ? 'mt-6' : ''}>
                {section.heading && (
                  <h3 className="mb-3 border-b border-border pb-1.5 text-xs font-semibold uppercase tracking-wider text-muted-foreground">
                    {section.heading}
                  </h3>
                )}

                <div className="grid grid-cols-1 gap-x-4 gap-y-3.5 sm:grid-cols-2 lg:grid-cols-3">
                  {section.fields.map((field) => (
                    <FormControl
                      key={field.name}
                      field={field}
                      value={values[field.name]}
                      error={clientErrors[field.name] ?? serverError(fieldErrors, field.name)}
                      onChange={(value) => setValue(field.name, value)}
                    />
                  ))}
                </div>
              </div>
            ))}

            {renderExtra?.(values)}
          </DialogBody>

          <DialogFooter>
            <Button type="button" variant="outline" onClick={() => onOpenChange(false)} disabled={isSaving}>
              {t('common.cancel')}
            </Button>
            <Button type="submit" loading={isSaving}>
              {submitLabel ?? t('common.save')}
            </Button>
          </DialogFooter>
        </form>
      </DialogContent>
    </Dialog>
  );
}

function FormControl({
  field,
  value,
  error,
  onChange,
}: {
  field: FormFieldConfig;
  value: FormValues[string];
  error?: string;
  onChange: (value: FormValues[string]) => void;
}) {
  const t = useT();
  const id = `field-${field.name}`;
  const span = field.span === 'full' ? 'sm:col-span-2 lg:col-span-3' : field.span === 2 ? 'lg:col-span-2' : '';

  if (field.type === 'image') {
    return (
      <Field
        label={field.label}
        htmlFor={id}
        error={error}
        hint={field.hint}
        required={field.required}
        className={span}
      >
        <ImageUpload
          id={id}
          value={typeof value === 'string' ? value : ''}
          onChange={onChange}
          enableCamera={field.enableCamera}
          cameraFacing={field.cameraFacing}
        />
      </Field>
    );
  }

  if (field.type === 'multiselect') {
    const selected = Array.isArray(value) ? value : [];

    return (
      <Field label={field.label} error={error} hint={field.hint} className={span}>
        {/* A checkbox list rather than a native multiple-select: nobody
            discovers that ctrl-click is required, and coverage assignment is
            done often enough that the extra height is worth it. */}
        <div className="scrollbar-thin max-h-36 overflow-y-auto rounded-md border border-input p-2">
          {field.options?.length ? (
            field.options.map((option) => (
              <label key={option.value} className="flex cursor-pointer items-center gap-2 py-0.5 text-sm">
                <input
                  type="checkbox"
                  className="size-4 accent-primary"
                  checked={selected.includes(option.value)}
                  onChange={(event) =>
                    onChange(
                      event.target.checked
                        ? [...selected, option.value]
                        : selected.filter((item) => item !== option.value),
                    )
                  }
                />
                <span className="truncate">{option.label}</span>
              </label>
            ))
          ) : (
            <p className="py-1 text-xs text-muted-foreground">Nothing available to assign.</p>
          )}
        </div>
      </Field>
    );
  }

  if (field.type === 'checkbox') {
    return (
      <div className={cn('flex flex-col justify-end', span)}>
        <label className="flex cursor-pointer items-center gap-2 py-2 text-sm">
          <input
            type="checkbox"
            id={id}
            checked={Boolean(value)}
            onChange={(event) => onChange(event.target.checked)}
            className="size-4 accent-primary"
          />
          <span>{field.label}</span>
        </label>
        {error ? (
          <p className="text-xs font-medium text-destructive">{error}</p>
        ) : field.hint ? (
          <p className="text-xs text-muted-foreground">{field.hint}</p>
        ) : null}
      </div>
    );
  }

  return (
    <Field
      label={field.label}
      htmlFor={id}
      required={field.required}
      error={error}
      hint={field.hint}
      className={span}
    >
      {field.type === 'select' ? (
        <Select
          id={id}
          value={String(value ?? '')}
          onChange={(event) => onChange(event.target.value)}
          aria-invalid={Boolean(error)}
          disabled={field.readOnly}
        >
          <option value="">{field.emptyLabel ?? (field.required ? t('common.select') : t('common.none'))}</option>
          {field.options?.map((option) => (
            <option key={option.value} value={option.value}>
              {option.label}
            </option>
          ))}
        </Select>
      ) : field.type === 'textarea' ? (
        <textarea
          id={id}
          rows={field.rows ?? 3}
          value={String(value ?? '')}
          maxLength={field.maxLength}
          placeholder={field.placeholder}
          onChange={(event) => onChange(event.target.value)}
          aria-invalid={Boolean(error)}
          className="flex w-full rounded-md border border-input bg-background px-3 py-2 text-sm shadow-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring aria-[invalid=true]:border-destructive"
        />
      ) : (
        <Input
          id={id}
          type={field.type ?? 'text'}
          inputMode={field.inputMode}
          value={String(value ?? '')}
          min={field.min}
          max={field.max}
          step={field.step}
          maxLength={field.maxLength}
          placeholder={field.placeholder}
          readOnly={field.readOnly}
          aria-invalid={Boolean(error)}
          onChange={(event) =>
            onChange(field.uppercase ? event.target.value.toUpperCase() : event.target.value)
          }
        />
      )}
    </Field>
  );
}

/**
 * Confirmation before a destructive action.
 *
 * Deletes are guarded server-side, so this only prevents mis-clicks — but a
 * mis-clicked delete on a retailer with a year of order history is expensive
 * enough to be worth one extra click.
 */
export function ConfirmDialog({
  open,
  onOpenChange,
  title,
  description,
  confirmLabel,
  isPending = false,
  onConfirm,
}: {
  open: boolean;
  onOpenChange: (open: boolean) => void;
  title: string;
  description: string;
  confirmLabel?: string;
  isPending?: boolean;
  onConfirm: () => void;
}) {
  const t = useT();

  return (
    <Dialog open={open} onOpenChange={onOpenChange}>
      <DialogContent size="sm">
        <DialogHeader>
          <DialogTitle>{title}</DialogTitle>
          <DialogDescription>{description}</DialogDescription>
        </DialogHeader>
        <DialogFooter>
          <Button variant="outline" onClick={() => onOpenChange(false)} disabled={isPending}>
            {t('common.cancel')}
          </Button>
          <Button variant="destructive" loading={isPending} onClick={onConfirm}>
            {confirmLabel ?? t('common.delete')}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}
