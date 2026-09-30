import * as React from 'react';
import { ImageUpload } from '@/components/forms/ImageUpload';
import { LocationCapture, type CapturedLocation } from '@/components/forms/LocationCapture';
import { ResourceForm } from '@/components/forms/ResourceForm';
import { buildRetailerFields } from '@/components/retailers/retailerFields';
import { useCrud } from '@/hooks/useCrud';
import { useMyBeatToday } from '@/hooks/useMyBeatToday';
import { useOptions } from '@/hooks/useOptions';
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
  const isExecutive = useAuth((state) => state.user?.role === 'SALES_EXECUTIVE');

  const [locationDraft, setLocationDraft] = React.useState<CapturedLocation | null>(null);
  const [imageUrlDraft, setImageUrlDraft] = React.useState('');

  // Reset the draft-only fields on every open AND close, not just open: this
  // component stays mounted for the life of the host page (only `open`
  // toggles), so without the close-side reset too, a captured photo/location
  // would sit in memory from the moment the dialog is dismissed until the
  // next time it happens to be reopened.
  React.useEffect(() => {
    setLocationDraft(null);
    setImageUrlDraft('');
  }, [open]);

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
    label: 'Retailer',
  });

  const fields = buildRetailerFields({
    isExecutive,
    isCreating: true,
    executiveOptions: executives.asSelect(true),
    beatOptions: beats.asSelect(true),
    allowedBeatOptions,
  });

  return (
    <ResourceForm
      open={open}
      onOpenChange={onOpenChange}
      title="New retailer"
      description="Register a shop in the distribution network."
      size="xl"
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
      }}
      fieldErrors={crud.fieldErrors}
      isSaving={crud.isSaving}
      submitLabel="Create retailer"
      onSubmit={(values) => {
        const withLocation = locationDraft
          ? { ...values, address: { ...(values.address as Record<string, unknown> ?? {}), ...locationDraft } }
          : values;

        const payload = { ...withLocation, imageUrl: imageUrlDraft === '' ? null : imageUrlDraft };

        crud.create.mutate(payload, {
          onSuccess: (created) => onCreated(created),
        });
      }}
      renderExtra={() => (
        <>
          <div className="mt-6">
            <h3 className="mb-3 border-b border-border pb-1.5 text-xs font-semibold uppercase tracking-wider text-muted-foreground">
              Location
            </h3>
            <LocationCapture value={locationDraft} onCapture={setLocationDraft} />
          </div>

          {/* Photo is last, directly after Location — same ordering as RetailersPage. */}
          <div className="mt-6">
            <h3 className="mb-3 border-b border-border pb-1.5 text-xs font-semibold uppercase tracking-wider text-muted-foreground">
              Shop image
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
