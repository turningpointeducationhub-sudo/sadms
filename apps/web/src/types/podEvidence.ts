/**
 * Proof of Delivery evidence — Vehicle Planning Phase 6E1 API surface,
 * consumed by the Phase 6E2 Driver capture UI.
 *
 * Mirrored exactly against PodEvidenceService::present()'s actual return
 * array (apps/api-php/src/Domain/PodEvidenceService.php) — never guessed,
 * never reused from an unrelated shape. That method deliberately never
 * includes storage_key/sha256/uploadToken/requestFingerprint/
 * uploadedByUserId in its DTO, and this type mirrors that omission
 * exactly — those fields must never be added here either.
 */

export type PodEvidenceType = 'DELIVERY_PHOTO' | 'SIGNATURE' | 'EXCEPTION_PHOTO';
export type PodEvidenceStatus = 'PENDING_UPLOAD' | 'STAGED' | 'ATTACHED';

export interface PodEvidence {
  evidenceId: string;
  evidenceType: PodEvidenceType;
  status: PodEvidenceStatus;
  byteSize: number;
  mimeType: string;
  orderId: string;
  deliveryEventId: string | null;
  createdAt: string;
  attachedAt: string | null;
}

/** GET /driver/vehicle-plans/{id}/orders/{orderId}/delivered-event */
export interface DeliveredEventResolution {
  deliveryEventId: string;
}

/**
 * Vehicle Planning Phase 6E3 — Admin POD review API surface.
 *
 * Mirrored exactly against PodEvidenceService::adminEvidenceForOrder()'s
 * actual return array — never storageKey/sha256/uploadToken/
 * requestFingerprint/uploadedByUserId, matching that method's own field-
 * omission discipline.
 */
export type PodStatus = 'COMPLETE' | 'PARTIAL' | 'MISSING' | 'NOT_APPLICABLE';

export interface PodEvidenceAdminItem {
  evidenceId: string;
  evidenceType: PodEvidenceType;
  eventId: string | null;
  status: PodEvidenceStatus;
  createdAt: string;
  attachedAt: string | null;
  /** Authenticated, relative path — never a plain <img src>; see fetchEvidenceImageUrl()'s own doc comment in podEvidenceApi.ts. */
  viewUrl: string;
}

export interface PodDeliveryEventSummary {
  eventId: string;
  eventType: 'DELIVERED' | 'FAILED' | 'SKIPPED';
  occurredAt: string;
  driverName: string | null;
  driverCode: string | null;
  recipientName: string | null;
  notes: string | null;
  failureReason: string | null;
  /**
   * Vehicle Planning Phase 6E3A — structured POD evidence exceptions,
   * server-authoritative, never inferred from `notes`. `null` (not
   * `false`) means this row predates the Phase 6E3A migration — a legacy
   * record with no structured exception data available, distinct from a
   * driver having explicitly declared "no exception". Only ever populated
   * (true/false, never null) on a DELIVERED row written through the
   * current Delivered write path.
   */
  photoExceptionFlag: boolean | null;
  photoExceptionReason: string | null;
  signatureExceptionFlag: boolean | null;
  signatureExceptionReason: string | null;
  /**
   * Vehicle Planning Phase 6E3B — only present from the order-scoped
   * GET /orders/{orderId}/pod-evidence endpoint (which has no planId of its
   * own to already know), resolved server-side from this event's own
   * historical delivery_events.vehicle_plan_id. Undefined (not just null)
   * from the plan-scoped GET /vehicle-plans/{id}/orders/{orderId}/pod-evidence
   * endpoint, whose caller already knows the plan.
   */
  planNumber?: string | null;
}

/** GET /vehicle-plans/{planId}/orders/{orderId}/pod-evidence */
export interface PodOrderEvidence {
  orderId: string;
  orderNumber: string;
  orderStatus: string;
  retailer: { id: string; name: string; code: string };
  podStatus: PodStatus;
  events: PodDeliveryEventSummary[];
  evidence: PodEvidenceAdminItem[];
}
