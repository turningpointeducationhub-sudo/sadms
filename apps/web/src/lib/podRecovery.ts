/**
 * Session-scoped POD recovery metadata — Vehicle Planning Phase 6E2.
 *
 * Deliberately metadata only (ids and small strings), never a raw photo/
 * signature Blob or File — those cannot survive a real page reload
 * (nothing serializes a Blob into storage), and are never attempted to be
 * stored here. What this DOES let the UI recover, after a refresh or a
 * navigate-away-and-back within the same browser tab, is the one fact a
 * blob can't carry anyway: "Delivered/Failed/Skipped already succeeded
 * for this order, against this exact event id — POD is still pending."
 *
 * sessionStorage, not localStorage: this is recovery for the current
 * working session on this one tab, not a durable cross-session record —
 * the server (delivery_events / pod_evidence) is that durable record.
 * Every read is cross-checked against the server's own authoritative
 * order/event state before being trusted (see usePodDeliveryWorkflow's
 * own use of this) — this file only stores and retrieves the claim, it
 * never verifies it.
 */

export interface PodRecoveryRecord {
  planId: string;
  orderId: string;
  eventType: 'DELIVERED' | 'FAILED' | 'SKIPPED';
  /** Null only ever transiently in memory — never written to storage null. */
  eventId: string;
  savedAt: string;
}

const PREFIX = 'sadms-pod-recovery:';

function storage(): Storage | null {
  try {
    return window.sessionStorage;
  } catch {
    // Unavailable (private browsing, storage disabled) — recovery becomes
    // best-effort only; callers must never block the real delivery/POD
    // flow on this being present.
    return null;
  }
}

export function savePodRecovery(record: PodRecoveryRecord): void {
  const s = storage();
  if (!s) return;
  try {
    s.setItem(PREFIX + record.orderId, JSON.stringify(record));
  } catch {
    // Quota exceeded or otherwise unwritable — ignore, best-effort only.
  }
}

export function loadPodRecovery(orderId: string): PodRecoveryRecord | null {
  const s = storage();
  if (!s) return null;
  try {
    const raw = s.getItem(PREFIX + orderId);
    if (!raw) return null;
    const parsed: unknown = JSON.parse(raw);
    if (
      typeof parsed === 'object' && parsed !== null
      && 'orderId' in parsed && 'eventId' in parsed && 'eventType' in parsed
    ) {
      return parsed as PodRecoveryRecord;
    }

    return null;
  } catch {
    return null;
  }
}

export function clearPodRecovery(orderId: string): void {
  const s = storage();
  if (!s) return;
  try {
    s.removeItem(PREFIX + orderId);
  } catch {
    // ignore
  }
}
