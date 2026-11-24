import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import * as React from 'react';
import { toast } from 'sonner';
import { ConfirmDialog } from '@/components/forms/ResourceForm';
import { Button, Card } from '@/components/ui';
import { useT } from '@/i18n';
import { apiGet, apiPatch, parseApiError } from '@/lib/api';
import { formatUtcAsIst } from '@/components/vehiclePlans/TripStockReconciliationSection';

/**
 * P35 — Admin: this company's "dispatch only through a vehicle plan" switch (PATCH /vehicle-planning-settings; the
 * company comes from the session on the server). Off by default. On: the generic Dispatched button is no longer offered
 * and the server refuses it, so an order leaves the godown only through its plan's Dispatch Vehicle. Changes no order,
 * plan, stock or invoice; every change is recorded in the audit log. Always asks for confirmation.
 */
interface VehiclePlanningSetting { required: boolean; changedAt: string | null }

export function VehiclePlanningSettingsCard() {
  const t = useT();
  const queryClient = useQueryClient();
  const query = useQuery({ queryKey: ['vehicle-planning-settings'], queryFn: () => apiGet<VehiclePlanningSetting>('/vehicle-planning-settings') });
  const [confirmOpen, setConfirmOpen] = React.useState(false);
  const required = query.data?.required ?? false;

  const save = useMutation({
    mutationFn: (next: boolean) => apiPatch<VehiclePlanningSetting>('/vehicle-planning-settings', { required: next }),
    onSuccess: async (result) => {
      toast.success(result.required ? t('vps.savedOn') : t('vps.savedOff'));
      setConfirmOpen(false);
      await queryClient.invalidateQueries({ queryKey: ['vehicle-planning-settings'] });
      await queryClient.invalidateQueries({ queryKey: ['orders'] });
    },
    onError: (error) => { toast.error(parseApiError(error).message); setConfirmOpen(false); },
  });

  return (
    <Card className="space-y-4 p-5" data-testid="vehicle-planning-settings">
      <div>
        <h2 className="text-[15px] font-semibold">{t('vps.title')}</h2>
        <p className="text-[13px] text-muted-foreground">{t('vps.help')}</p>
      </div>
      {query.isError && <p className="text-sm text-destructive">{parseApiError(query.error).message}</p>}
      <div className="flex flex-wrap items-center justify-end gap-3 border-t pt-4">
        {query.data !== undefined && (
          <span className="text-[12px] text-muted-foreground" data-testid="vps-state">
            {required ? t('vps.stateOn') : t('vps.stateOff')}
            {query.data.changedAt ? ` · ${t('vps.changedAt', { at: formatUtcAsIst(query.data.changedAt) })}` : ''}
          </span>
        )}
        <Button type="button" variant={required ? 'outline' : 'default'} disabled={query.data === undefined || save.isPending} onClick={() => setConfirmOpen(true)}>
          {required ? t('vps.turnOff') : t('vps.turnOn')}
        </Button>
      </div>
      <ConfirmDialog
        open={confirmOpen}
        onOpenChange={setConfirmOpen}
        title={required ? t('vps.confirmOffTitle') : t('vps.confirmOnTitle')}
        description={required ? t('vps.confirmOffText') : t('vps.confirmOnText')}
        confirmLabel={required ? t('vps.turnOff') : t('vps.turnOn')}
        isPending={save.isPending}
        onConfirm={() => save.mutate(!required)}
      />
    </Card>
  );
}
