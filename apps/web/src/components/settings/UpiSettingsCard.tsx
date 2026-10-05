import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import * as React from 'react';
import { toast } from 'sonner';
import { Button, Card, Field, Input } from '@/components/ui';
import { apiGet, apiPatch, parseApiError } from '@/lib/api';

/**
 * P21 — Admin: the business's UPI receiving details, shown to drivers as a payment QR on the Delivered screen.
 * Saved separately from the company details (PATCH /payment-settings), so it never touches invoice/seller fields.
 * The tenant comes from the session on the server. Clearing both hides the QR (drivers see "not configured").
 */
interface UpiSettings { upiId: string | null; payeeName: string | null; configured: boolean }

export function UpiSettingsCard() {
  const queryClient = useQueryClient();
  const query = useQuery({ queryKey: ['payment-settings'], queryFn: () => apiGet<UpiSettings>('/payment-settings') });
  const [upiId, setUpiId] = React.useState('');
  const [payeeName, setPayeeName] = React.useState('');

  React.useEffect(() => {
    if (query.data) {
      setUpiId(query.data.upiId ?? '');
      setPayeeName(query.data.payeeName ?? '');
    }
  }, [query.data]);

  const save = useMutation({
    mutationFn: (body: { upiId: string | null; payeeName: string | null }) => apiPatch<UpiSettings>('/payment-settings', body),
    onSuccess: async (result) => {
      toast.success(result.configured ? 'UPI payment details saved.' : 'UPI payment details cleared.');
      await queryClient.invalidateQueries({ queryKey: ['payment-settings'] });
    },
  });
  const error = save.error ? parseApiError(save.error).message : null;
  const changed = query.data !== undefined && (upiId.trim() !== (query.data.upiId ?? '') || payeeName.trim() !== (query.data.payeeName ?? ''));

  return (
    <Card className="space-y-4 p-5" data-testid="upi-settings">
      <div>
        <h2 className="text-[15px] font-semibold">UPI payment details</h2>
        <p className="text-[13px] text-muted-foreground">
          Drivers show these as a UPI QR code when a customer pays by UPI at delivery. Use the business's own receiving
          UPI ID — never a personal one. Showing the QR does not mark any payment as received.
        </p>
      </div>
      {query.isError && <p className="text-sm text-destructive">{parseApiError(query.error).message}</p>}
      <div className="grid gap-4 sm:grid-cols-2">
        <Field label="Business UPI ID" htmlFor="upi-id-setting">
          <Input id="upi-id-setting" value={upiId} placeholder="businessname@bankhandle" autoComplete="off" onChange={(e) => setUpiId(e.target.value)} disabled={save.isPending} />
        </Field>
        <Field label="Payee name (as registered for UPI)" htmlFor="upi-payee-setting">
          <Input id="upi-payee-setting" value={payeeName} maxLength={100} onChange={(e) => setPayeeName(e.target.value)} disabled={save.isPending} />
        </Field>
      </div>
      {error && <p className="text-sm text-destructive" role="alert">{error}</p>}
      <div className="flex flex-wrap items-center justify-end gap-3 border-t pt-4">
        <span className="text-[12px] text-muted-foreground">{query.data?.configured ? 'Configured' : 'Not configured — drivers will see "contact Admin"'}</span>
        {query.data?.configured && (
          <Button type="button" variant="outline" disabled={save.isPending} onClick={() => save.mutate({ upiId: null, payeeName: null })}>Clear</Button>
        )}
        <Button type="button" disabled={!changed || save.isPending} onClick={() => save.mutate({ upiId: upiId.trim() || null, payeeName: payeeName.trim() || null })}>
          {save.isPending ? 'Saving…' : 'Save UPI details'}
        </Button>
      </div>
    </Card>
  );
}
