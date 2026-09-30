import * as React from 'react';
import { toast } from 'sonner';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { formatCurrency } from '@sfa/shared';
import { Button, Field, Input } from '@/components/ui';
import {
  Dialog, DialogBody, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle,
} from '@/components/ui/dialog';
import { apiPost, parseApiError } from '@/lib/api';

/**
 * A Sales Executive's request for a different rate on one line of one
 * order — never the product master, never a future order (see
 * RateChangeRequestController.php). The original rate is shown, never
 * asked for: the server derives it fresh from the order_item itself, the
 * same "never trust a client-supplied original rate" rule the backend
 * enforces.
 */
export function RateChangeRequestDialog({
  open,
  onOpenChange,
  orderId,
  item,
}: {
  open: boolean;
  onOpenChange: (open: boolean) => void;
  orderId: string;
  item: { id: string; productName: string; unitPrice: number } | null;
}) {
  const queryClient = useQueryClient();
  const [requestedRate, setRequestedRate] = React.useState('');
  const [reason, setReason] = React.useState('');

  React.useEffect(() => {
    if (open) {
      setRequestedRate('');
      setReason('');
    }
  }, [open]);

  const submit = useMutation({
    mutationFn: () =>
      apiPost(`/orders/${orderId}/rate-requests`, {
        orderItemId: item!.id,
        requestedRate: Number(requestedRate),
        reason: reason.trim() === '' ? undefined : reason.trim(),
      }),
    onSuccess: async () => {
      toast.success('Rate change requested.');
      onOpenChange(false);
      await queryClient.invalidateQueries({ queryKey: ['orders', orderId, 'rate-requests'] });
    },
    onError: (error) => toast.error(parseApiError(error).message),
  });

  const parsedRate = Number(requestedRate);
  const canSubmit = item !== null && requestedRate !== '' && parsedRate > 0 && parsedRate !== item.unitPrice;

  return (
    <Dialog open={open} onOpenChange={onOpenChange}>
      <DialogContent size="sm">
        <DialogHeader>
          <DialogTitle>Request rate change</DialogTitle>
          <DialogDescription>
            {item ? `${item.productName} — applies to this order only, never the product master.` : ''}
          </DialogDescription>
        </DialogHeader>
        <DialogBody className="space-y-3">
          <Field label="Current rate">
            <Input value={item ? formatCurrency(item.unitPrice) : ''} readOnly disabled />
          </Field>
          <Field label="Requested rate" htmlFor="requested-rate" required>
            <Input
              id="requested-rate"
              type="number"
              min={0.01}
              step="0.01"
              inputMode="decimal"
              value={requestedRate}
              onChange={(event) => setRequestedRate(event.target.value)}
              placeholder="e.g. 95.00"
            />
          </Field>
          <Field label="Reason" htmlFor="rate-reason" hint="Optional — shown to the admin reviewing this.">
            <textarea
              id="rate-reason"
              rows={3}
              maxLength={500}
              value={reason}
              onChange={(event) => setReason(event.target.value)}
              placeholder="Retailer negotiated a bulk rate…"
              className="flex w-full rounded-md border border-input bg-background px-3 py-2 text-sm shadow-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
            />
          </Field>
        </DialogBody>
        <DialogFooter>
          <Button variant="outline" onClick={() => onOpenChange(false)} disabled={submit.isPending}>
            Cancel
          </Button>
          <Button
            loading={submit.isPending}
            disabled={!canSubmit}
            onClick={() => submit.mutate()}
          >
            Submit request
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}
