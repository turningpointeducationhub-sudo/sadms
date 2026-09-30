import * as React from 'react';
import { parseApiError } from '@/lib/api';
import { finalizePodEvidence, stagePodEvidence } from '@/lib/podEvidenceApi';

/**
 * Optional exception-photo upload for Failed/Skipped — Vehicle Planning
 * Phase 6E2 (Section 7).
 *
 * Deliberately simpler than usePodDeliveryWorkflow: failOrder()/skipOrder()
 * always return a real, non-null `eventId` for the exact row this specific
 * call just inserted (see DriverPortalService::attemptRecordExceptionEvent()
 * — every branch either matches an idempotency key exactly or inserts a
 * fresh row; there is no null-eventId no-op case the way Delivered has),
 * so there is no resolver step and no "ambiguous timeout before
 * confirmation" case to handle here — the caller already has the exact
 * event id in hand from the Failed/Skipped response before this hook is
 * ever used. This hook exists purely to stage+finalize ONE optional photo
 * against that already-known exact id, retry-safely.
 *
 * No signature for Failed/Skipped, and this never attaches to any event
 * other than the exact one the caller passes in — there is deliberately
 * no way to call this without an eventId already in hand.
 */

export type ExceptionEvidenceStatus = 'idle' | 'uploading' | 'attached' | 'error';

export function useExceptionEvidenceUpload(planId: string, orderId: string) {
  const [status, setStatus] = React.useState<ExceptionEvidenceStatus>('idle');
  const [error, setError] = React.useState<string | null>(null);

  const uploadTokenRef = React.useRef<string | null>(null);
  const evidenceIdRef = React.useRef<string | null>(null);

  async function upload(eventId: string, file: File, filename: string) {
    setStatus('uploading');
    setError(null);
    uploadTokenRef.current ??= crypto.randomUUID();

    try {
      let evidenceId = evidenceIdRef.current;

      if (evidenceId === null) {
        const staged = await stagePodEvidence(planId, orderId, eventId, 'EXCEPTION_PHOTO', uploadTokenRef.current, file, filename);
        evidenceId = staged.evidenceId;
        evidenceIdRef.current = evidenceId;

        if (staged.status === 'ATTACHED') {
          setStatus('attached');

          return;
        }
      }

      await finalizePodEvidence(evidenceId);
      setStatus('attached');
    } catch (uploadError) {
      setStatus('error');
      setError(parseApiError(uploadError).message);
    }
  }

  function reset() {
    setStatus('idle');
    setError(null);
    uploadTokenRef.current = null;
    evidenceIdRef.current = null;
  }

  return { status, error, upload, reset };
}
