import * as React from 'react';
import { toast } from 'sonner';
import { ImageUpload } from '@/components/forms/ImageUpload';
import { LocationCapture, type CapturedLocation } from '@/components/forms/LocationCapture';
import { ResourceForm } from '@/components/forms/ResourceForm';
import { clearRetailerDraft, loadRetailerDraft, saveRetailerDraft } from '@/components/retailers/retailerDraft';
import { buildRetailerFields } from '@/components/retailers/retailerFields';
import { Button } from '@/components/ui';
import { useCrud } from '@/hooks/useCrud';
import { useMyBeatToday } from '@/hooks/useMyBeatToday';
import { useOptions } from '@/hooks/useOptions';
import { apiErrorCode } from '@/lib/api';
import {
  StaleSubmissionError, clearSubmissionKey, retailerFingerprint, startNewSubmission, submissionKeyFor, submissionOwner,
} from '@/lib/submissionKey';
import { translate, useT } from '@/i18n';
import { useAuth } from '@/store/auth';

export interface CreatedRetailer {
  id: string;
  shopName: string;
  code: string;
}

/**
 * Retailer creation, reused as-is wherever a shop needs to be registered
 * without leaving the current screen — currently New Order's "Create New
 * Retailer" action. Same ResourceForm, same field list (via
 * buildRetailerFields), same /retailers create endpoint RetailersPage
 * itself uses — never a second, hand-rolled retailer form.
 *
 * Create-only: RetailersPage's own dialog remains the only place a retailer
 * gets edited, so its "address is create-only, don't touch on edit" and
 * "location update goes through a separate endpoint" rules never need
 * reproducing here.
 *
 * Beat assignment mirrors RetailersPage exactly: a Sales Executive picks
 * from their own allowedBeatPool only (server re-verified via
 * RetailerController::assertRouteAllowedForCaller -> BeatSchedule::ownsRoute,
 * the same ownership check the Beat-change workflow uses), defaulting to
 * today's active beat, then today's default beat. Admin's own routeId field
 * (the full company list) is untouched.
 */
export function RetailerCreateDialog({
  open,
  onOpenChange,
  onCreated,
}: {
  open: boolean;
  onOpenChange: (open: boolean) => void;
  onCreated: (retailer: CreatedRetailer) => void;
}) {
  const t = useT();
  const isExecutive = useAuth((state) => state.user?.role === 'SALES_EXECUTIVE');
  const owner = useAuth((state) => submissionOwner(state.user));

  const [locationDraft, setLocationDraft] = React.useState<CapturedLocation | null>(null);
  const [imageUrlDraft, setImageUrlDraft] = React.useState('');
  // P30 — this shop's earlier try expired unconfirmed: held here, sent only by the explicit "save as new" choice
  const [stale, setStale] = React.useState<{ payload: Record<string, unknown>; fingerprint: string } | null>(null);

  // P30 — a shop whose save was not confirmed, offered back when the form opens (see retailerDraft.ts).
  const pending = React.useMemo(() => (open ? loadRetailerDraft(owner) : null), [open, owner]);

  // Reset the draft-only fields on every open AND close, not just open: this
  // component stays mounted for the life of the host page (only `open`
  // toggles), so without the close-side reset too, a captured photo/location
  // would sit in memory from the moment the dialog is dismissed until the
  // next time it happens to be reopened.
  React.useEffect(() => {
    setLocationDraft(open ? (pending?.location ?? null) : null);
    setImageUrlDraft(open ? (pending?.imageUrl ?? '') : '');
    setStale(null);
  }, [open, pending]);

  const executives = useOptions('/sales-executives', { enabled: open && !isExecutive });
  const beats = useOptions('/masters/routes', { enabled: open && !isExecutive });

  // This dialog is mounted persistently by its caller (open/closed via the
  // `open` prop, not mount/unmount), so an unconditional fetch here starts
  // as soon as the host page loads — well before the user taps "Create New
  // Retailer" — rather than racing the dialog's own open transition.
  const myBeat = useMyBeatToday(isExecutive);
  const allowedBeatOptions = (myBeat.data?.allowedBeatPool ?? []).map((beat) => ({
    value: beat.id,
    label: beat.areaName ? `${beat.name} (${beat.areaName})` : beat.name,
  }));

  const crud = useCrud<CreatedRetailer>({
    endpoint: '/retailers',
    queryKey: ['retailers'],
    label: t('entity.retailer'),
    safeRetryLabel: t('rf.create'),
    listLabel: t('nav.retailers'),
    createdMessage: t('rf.created'),
    alreadySavedMessage: t('rf.alreadySaved'),
  });

  const fields = buildRetailerFields({
    t,
    isExecutive,
    isCreating: true,
    executiveOptions: executives.asSelect(true),
    beatOptions: beats.asSelect(true),
    allowedBeatOptions,
  });

  function send(payload: Record<string, unknown>, fingerprint: string, submissionKey: string) {
    crud.create.mutate({ ...payload, submissionKey }, {
      onSuccess: (created) => {
        clearSubmissionKey('retailer', fingerprint, owner);
        clearRetailerDraft();
        setStale(null);
        onCreated(created);
      },
      onError: (error) => {
        if (apiErrorCode(error) === 'SUBMISSION_KEY_REUSED') clearSubmissionKey('retailer', fingerprint, owner);
      },
    });
  }

  return (
    <ResourceForm
      open={open}
      onOpenChange={onOpenChange}
      title={t('rf.new')}
      description={stale ? t('rf.staleBody', { confirm: t('rf.staleConfirm') }) : pending ? t('rf.draftNotice') : t('rf.newDescription')}
      size="xl"
      screenCentred
      fields={fields}
      initialValues={{
        isActive: true,
        allowDirectOrdering: false,
        creditLimit: 0,
        creditDays: 0,
        shopType: 'kirana',
        // Today's active beat if set, else today's default — matches
        // RetailersPage's own create-form default exactly.
        routeId: myBeat.data?.activeBeat?.id ?? myBeat.data?.defaultBeat?.id ?? '',
        ...(pending?.values ?? {}),
      }}
      fieldErrors={crud.fieldErrors}
      isSaving={crud.isSaving}
      submitLabel={t('rf.create')}
      onSubmit={(values) => {
        const withLocation = locationDraft
          ? { ...values, address: { ...(values.address as Record<string, unknown> ?? {}), ...locationDraft } }
          : values;

        const payload = { ...withLocation, imageUrl: imageUrlDraft === '' ? null : imageUrlDraft };

        // P29b — the same shop submitted again (after a lost answer or a reload) reuses its key: no second shop.
        const fingerprint = retailerFingerprint(payload);
        let submissionKey: string;
        try {
          submissionKey = submissionKeyFor('retailer', fingerprint, owner);
        } catch (error) {
          // an expired earlier try of this shop: not sent again silently as a new one (see StaleSubmissionError)
          if (!(error instanceof StaleSubmissionError)) throw error;
          saveRetailerDraft(owner, { values, location: locationDraft, imageUrl: imageUrlDraft });
          setStale({ payload, fingerprint });
          toast.error(translate('rf.staleBody', { confirm: translate('rf.staleConfirm') }));
          return;
        }
        saveRetailerDraft(owner, { values, location: locationDraft, imageUrl: imageUrlDraft });
        send(payload, fingerprint, submissionKey);
      }}
      renderExtra={() => (
        <>
          {stale && (
            <div className="mt-6">
              <Button
                type="button"
                variant="outline"
                size="sm"
                loading={crud.isSaving}
                onClick={() => send(stale.payload, stale.fingerprint, startNewSubmission('retailer', stale.fingerprint, owner))}
              >
                {t('rf.staleConfirm')}
              </Button>
            </div>
          )}
          {pending && (
            <div className="mt-6">
              <Button type="button" variant="outline" size="sm" onClick={() => { clearRetailerDraft(); onOpenChange(false); }}>
                {t('rf.draftDiscard')}
              </Button>
            </div>
          )}
          <div className="mt-6">
            <h3 className="mb-3 border-b border-border pb-1.5 text-xs font-semibold uppercase tracking-wider text-muted-foreground">
              {t('rl.location')}
            </h3>
            <LocationCapture value={locationDraft} onCapture={setLocationDraft} />
          </div>

          {/* Photo is last, directly after Location — same ordering as RetailersPage. */}
          <div className="mt-6">
            <h3 className="mb-3 border-b border-border pb-1.5 text-xs font-semibold uppercase tracking-wider text-muted-foreground">
              {t('rf.shopImage')}
            </h3>
            <ImageUpload
              id="new-order-retailer-image"
              value={imageUrlDraft}
              onChange={setImageUrlDraft}
              enableCamera
              cameraFacing="environment"
            />
            {crud.fieldErrors.imageUrl?.[0] && (
              <p className="mt-1.5 text-xs font-medium text-destructive">{crud.fieldErrors.imageUrl[0]}</p>
            )}
          </div>
        </>
      )}
    />
  );
}
