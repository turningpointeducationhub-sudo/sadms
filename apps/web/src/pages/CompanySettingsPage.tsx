import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { AlertTriangle, Building2, Info } from 'lucide-react';
import * as React from 'react';
import { toast } from 'sonner';
import { ImageUpload } from '@/components/forms/ImageUpload';
import { Button, Card, ErrorState, Field, Input, LoadingBlock, PageHeader } from '@/components/ui';
import { UpiSettingsCard } from '@/components/settings/UpiSettingsCard';
import { VehiclePlanningSettingsCard } from '@/components/settings/VehiclePlanningSettingsCard';
import { apiGet, apiPatch, parseApiError } from '@/lib/api';
import type { CompanyField, CompanySettings } from '@/types/company';

/**
 * Company settings — the seller/distributor identity that prints on tax
 * invoices, credit notes, purchase orders and challans. SUPER_ADMIN only.
 *
 * Nothing here is pre-filled with sample legal data: an empty value stays
 * empty, and the banner below says exactly which document fields are missing.
 *
 * Two facts the backend verified are surfaced instead of hidden:
 *   - Document history (2026-09-22): an already-issued invoice or credit note reprints with the seller
 *     details it was actually issued with, frozen at issuance — saving here never changes how an
 *     EXISTING document reprints, only what a document issued from now on will show. The backend
 *     enforces this with a cutover gate: while any existing document still lacks its preserved snapshot
 *     (`historicalDocumentsProtected: false`), a save is refused (409) until the one-time backfill runs.
 *   - the state decides CGST+SGST vs IGST on NEW orders, so changing it needs
 *     an explicit confirmation.
 */

const FIELD_LABEL: Record<string, string> = {
  legalName: 'Legal name',
  gstin: 'GSTIN',
  addressLine1: 'Address',
  city: 'City',
  pincode: 'Pincode',
  stateCode: 'State code',
};

const EDITABLE: CompanyField[] = [
  'name', 'legalName', 'gstin', 'pan', 'stateCode', 'email', 'phone',
  'addressLine1', 'addressLine2', 'city', 'pincode', 'logoUrl',
];

type FormState = Record<CompanyField, string>;

function toForm(company: CompanySettings): FormState {
  const out = {} as FormState;
  for (const field of EDITABLE) out[field] = (company[field] as string | null) ?? '';

  return out;
}

export function CompanySettingsPage() {
  const queryClient = useQueryClient();
  const company = useQuery({ queryKey: ['company'], queryFn: () => apiGet<CompanySettings>('/company') });

  const [form, setForm] = React.useState<FormState | null>(null);
  const [confirmState, setConfirmState] = React.useState(false);
  const [errors, setErrors] = React.useState<Record<string, string>>({});

  React.useEffect(() => {
    if (company.data) setForm(toForm(company.data));
  }, [company.data]);

  const save = useMutation({
    mutationFn: (payload: Record<string, unknown>) => apiPatch<CompanySettings>('/company', payload),
    onSuccess: async (saved) => {
      queryClient.setQueryData(['company'], saved);
      setForm(toForm(saved));
      setConfirmState(false);
      setErrors({});
      toast.success('Company settings saved');
    },
    onError: (error) => {
      const parsed = parseApiError(error);
      const next: Record<string, string> = {};
      for (const [field, messages] of Object.entries(parsed.details ?? {})) next[field] = messages[0] ?? '';
      setErrors(next);
      toast.error(parsed.message);
    },
  });

  if (company.isLoading || form === null) {
    return company.isError
      ? <ErrorState message={parseApiError(company.error).message} onRetry={() => void company.refetch()} />
      : <LoadingBlock label="Loading company settings…" />;
  }

  const server = company.data!;
  const changed = EDITABLE.filter((field) => form[field] !== ((server[field] as string | null) ?? ''));
  const stateChanged = changed.includes('stateCode');
  const canSave = changed.length > 0 && !save.isPending && (!stateChanged || confirmState);
  const missing = server.documentReadiness.missing;

  function set(field: CompanyField, value: string) {
    setForm((current) => (current ? { ...current, [field]: value } : current));
    setErrors((current) => {
      if (!current[field]) return current;
      const { [field]: _removed, ...rest } = current;

      return rest;
    });
  }

  function submit(event: React.FormEvent) {
    event.preventDefault();
    if (!form || !canSave) return;

    const payload: Record<string, unknown> = {};
    for (const field of changed) payload[field] = form[field].trim() === '' ? null : form[field].trim();
    if (stateChanged) payload.confirmStateCodeChange = true;
    save.mutate(payload);
  }

  const text = (field: CompanyField, label: string, opts: { required?: boolean; hint?: string; maxLength?: number; upper?: boolean; inputMode?: 'numeric' | 'tel' | 'email' } = {}) => (
    <Field label={label} htmlFor={`co-${field}`} required={opts.required} error={errors[field]} hint={opts.hint}>
      <Input
        id={`co-${field}`}
        value={form[field]}
        maxLength={opts.maxLength}
        inputMode={opts.inputMode}
        aria-invalid={Boolean(errors[field])}
        className={opts.upper ? 'uppercase' : undefined}
        onChange={(event) => set(field, opts.upper ? event.target.value.toUpperCase() : event.target.value)}
      />
    </Field>
  );

  return (
    <div className="mx-auto max-w-3xl">
      <PageHeader
        title="Company Settings"
        description="The seller details printed on tax invoices, credit notes, purchase orders and challans."
      />

      {!server.documentReadiness.ready && (
        <div role="status" className="mb-4 flex gap-3 rounded-lg border border-warning/40 bg-warning/10 p-3 text-[13px]">
          <AlertTriangle className="mt-0.5 size-4 shrink-0" />
          <div>
            <p className="font-medium">Documents are missing seller details</p>
            <p className="text-muted-foreground">
              Still empty: {missing.map((field) => FIELD_LABEL[field] ?? field).join(', ')}. A tax invoice without the
              seller&apos;s GSTIN and address is not a complete tax document.
            </p>
          </div>
        </div>
      )}

      {!server.historicalDocumentsProtected && (
        <div role="status" className="mb-4 flex gap-3 rounded-lg border border-warning/40 bg-warning/10 p-3 text-[13px]">
          <AlertTriangle className="mt-0.5 size-4 shrink-0" />
          <div>
            <p className="font-medium">Saving is not available yet</p>
            <p className="text-muted-foreground">
              {server.pendingLegacySnapshots.invoices} invoice(s) and {server.pendingLegacySnapshots.creditNotes} credit
              note(s) issued before this protection existed do not yet have their seller details preserved. Saving is
              refused until every existing document is protected, so a settings change can never alter what an
              already-issued document shows on reprint. Ask an owner to run the one-time backfill first.
            </p>
          </div>
        </div>
      )}

      <div className="mb-4 flex gap-3 rounded-lg border bg-muted/40 p-3 text-[13px] text-muted-foreground">
        <Info className="mt-0.5 size-4 shrink-0" />
        <p>
          An already-issued invoice or credit note reprints exactly as it was issued — its seller details are frozen
          and never change. Saving here only affects documents issued from now on.
        </p>
      </div>

      <form onSubmit={submit} noValidate>
        <Card className="space-y-6 p-5">
          <section className="space-y-4">
            <h2 className="flex items-center gap-2 text-[15px] font-semibold"><Building2 className="size-4" /> Identity</h2>
            <div className="grid gap-4 sm:grid-cols-2">
              {text('name', 'Company name (printed on documents)', { required: true, maxLength: 160 })}
              {text('legalName', 'Legal name', { maxLength: 200 })}
              {text('gstin', 'GSTIN', { maxLength: 15, upper: true, hint: '15 characters; the first two digits must match the state code.' })}
              {text('pan', 'PAN', { maxLength: 10, upper: true, hint: 'Must match characters 3–12 of the GSTIN.' })}
            </div>
            <div>
              <Field label="State code" htmlFor="co-stateCode" required error={errors.stateCode} hint="Two-digit GST state code, e.g. 27.">
                <Input
                  id="co-stateCode"
                  value={form.stateCode}
                  maxLength={2}
                  inputMode="numeric"
                  className="w-24"
                  aria-invalid={Boolean(errors.stateCode)}
                  onChange={(event) => set('stateCode', event.target.value)}
                />
              </Field>
              {stateChanged && (
                <label className="mt-2 flex items-start gap-2 text-[13px]">
                  <input
                    type="checkbox"
                    className="mt-1"
                    checked={confirmState}
                    onChange={(event) => setConfirmState(event.target.checked)}
                  />
                  <span>
                    I understand that changing the state changes how GST is split (CGST+SGST vs IGST) on <b>new</b> orders.
                    Existing orders and issued invoices keep the tax they already have.
                  </span>
                </label>
              )}
            </div>
          </section>

          <section className="space-y-4">
            <h2 className="text-[15px] font-semibold">Address and contact</h2>
            <div className="grid gap-4 sm:grid-cols-2">
              <div className="sm:col-span-2">{text('addressLine1', 'Address line 1', { maxLength: 191 })}</div>
              <div className="sm:col-span-2">{text('addressLine2', 'Address line 2', { maxLength: 191 })}</div>
              {text('city', 'City', { maxLength: 80 })}
              {text('pincode', 'Pincode', { maxLength: 6, inputMode: 'numeric' })}
              {text('phone', 'Phone', { maxLength: 15, inputMode: 'tel' })}
              {text('email', 'Email', { maxLength: 191, inputMode: 'email' })}
            </div>
          </section>

          <section className="space-y-2">
            <h2 className="text-[15px] font-semibold">Logo</h2>
            <p className="text-[13px] text-muted-foreground">Printed in the header of invoices, credit notes, purchase orders and challans (JPEG, PNG, WebP, GIF or BMP; other formats are stored but not printed). Purchase orders and challans always show the current logo; already-issued invoices and credit notes keep the logo they were issued with.</p>
            <ImageUpload id="co-logoUrl" value={form.logoUrl} onChange={(next) => set('logoUrl', next)} disabled={save.isPending} />
            {errors.logoUrl && <p className="text-[12px] text-destructive">{errors.logoUrl}</p>}
          </section>

          <div className="flex items-center justify-end gap-3 border-t pt-4">
            <span className="text-[12px] text-muted-foreground">{changed.length === 0 ? 'No changes' : `${changed.length} unsaved change${changed.length === 1 ? '' : 's'}`}</span>
            <Button type="button" variant="outline" disabled={changed.length === 0 || save.isPending} onClick={() => { setForm(toForm(server)); setConfirmState(false); setErrors({}); }}>
              Discard
            </Button>
            <Button type="submit" disabled={!canSave}>{save.isPending ? 'Saving…' : 'Save changes'}</Button>
          </div>
        </Card>
      </form>

      {/* P21 — saved on its own (PATCH /payment-settings); not part of the company/document details above. */}
      <UpiSettingsCard />

      {/* P35 — this company's "dispatch only through a vehicle plan" switch (PATCH /vehicle-planning-settings). */}
      <VehiclePlanningSettingsCard />
    </div>
  );
}
