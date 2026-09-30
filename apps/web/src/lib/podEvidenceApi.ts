import { api, apiGet, apiPost } from '@/lib/api';
import type { DeliveredEventResolution, PodEvidence, PodEvidenceType, PodOrderEvidence } from '@/types/podEvidence';

/**
 * Proof of Delivery evidence API — Vehicle Planning Phase 6E1 endpoints,
 * exact paths confirmed against src/routes.php, never guessed.
 */

/**
 * POST /driver/vehicle-plans/{planId}/orders/{orderId}/evidence — a real
 * multipart/form-data upload. Content-Type (with its own boundary) is left
 * to the browser/axios entirely, exactly as ImageUpload.tsx's own upload
 * already relies on — lib/api.ts's request interceptor strips the JSON
 * instance default for any FormData body, so it must never be set by hand
 * here.
 */
export function stagePodEvidence(
  planId: string,
  orderId: string,
  deliveryEventId: string,
  evidenceType: PodEvidenceType,
  uploadToken: string,
  file: File | Blob,
  filename: string,
): Promise<PodEvidence> {
  const body = new FormData();
  body.append('evidenceType', evidenceType);
  body.append('uploadToken', uploadToken);
  body.append('deliveryEventId', deliveryEventId);
  body.append('file', file, filename);

  return apiPost<PodEvidence>(`/driver/vehicle-plans/${planId}/orders/${orderId}/evidence`, body);
}

/** POST /driver/evidence/{evidenceId}/finalize — no body; idempotent on the server. */
export function finalizePodEvidence(evidenceId: string): Promise<PodEvidence> {
  return apiPost<PodEvidence>(`/driver/evidence/${evidenceId}/finalize`);
}

/**
 * GET /driver/vehicle-plans/{id}/orders/{orderId}/delivered-event — the
 * ONLY safe way to recover the exact DELIVERED delivery_events id for an
 * order when it was not captured directly from the Delivered response
 * itself (e.g. after a page refresh, or a new-key no-op that returned
 * eventId: null). The server asserts uniqueness and fails rather than
 * guessing — see PodEvidenceService::resolveDeliveredEventId()'s own doc
 * comment — so this must never be called for FAILED/SKIPPED evidence,
 * which has no safe equivalent.
 */
export async function resolveDeliveredEventId(planId: string, orderId: string): Promise<string> {
  const result = await apiGet<DeliveredEventResolution>(`/driver/vehicle-plans/${planId}/orders/${orderId}/delivered-event`);

  return result.deliveryEventId;
}

/**
 * GET /evidence/{evidenceId}/view — private, authenticated. Deliberately
 * returns only the path, never a full URL a plain <img src> could use
 * directly: the endpoint requires a Bearer token no <img> tag can attach,
 * so any real fetch of this must go through the shared `api` axios
 * instance (which does attach it) with `responseType: 'blob'`, exactly
 * like every other authenticated request in this app.
 */
export function evidenceViewPath(evidenceId: string): string {
  return `/evidence/${evidenceId}/view`;
}

/**
 * Fetches the actual image bytes for one evidence item through the shared,
 * authenticated `api` axios instance (never `apiGet`, which expects the
 * app's `{success,data}` JSON envelope — this route streams raw image
 * bytes) and returns a local, revocable object URL. The caller owns
 * revoking it (`URL.revokeObjectURL`) once done, exactly like
 * DeliveryPhotoCapture.tsx's own local-preview lifecycle — just sourced
 * from a fetched Blob instead of a local File.
 */
export async function fetchEvidenceImageUrl(evidenceId: string): Promise<string> {
  const response = await api.get<Blob>(evidenceViewPath(evidenceId), { responseType: 'blob' });

  return URL.createObjectURL(response.data);
}

/**
 * GET /vehicle-plans/{planId}/orders/{orderId}/pod-evidence — Vehicle
 * Planning Phase 6E3, Admin-only. Safe metadata only; the actual image
 * bytes for each item are fetched separately via fetchEvidenceImageUrl().
 */
export function fetchAdminPodEvidence(planId: string, orderId: string): Promise<PodOrderEvidence> {
  return apiGet<PodOrderEvidence>(`/vehicle-plans/${planId}/orders/${orderId}/pod-evidence`);
}

/**
 * GET /orders/{orderId}/pod-evidence — Vehicle Planning Phase 6E3B,
 * Admin-only. The order-scoped counterpart to fetchAdminPodEvidence() above,
 * for Orders list / Order Detail: works without knowing which plan (if any
 * is still actively linked) the order belongs to — see
 * PodEvidenceService::adminEvidenceForOrderOnly()'s own doc comment on the
 * backend for why no planId is needed or assumed.
 */
export function fetchAdminPodEvidenceByOrder(orderId: string): Promise<PodOrderEvidence> {
  return apiGet<PodOrderEvidence>(`/orders/${orderId}/pod-evidence`);
}
