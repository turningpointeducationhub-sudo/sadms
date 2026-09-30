import { beforeEach, describe, expect, it } from 'vitest';
import { clearPodRecovery, loadPodRecovery, savePodRecovery } from '@/lib/podRecovery';

/** Session-scoped POD recovery metadata — Vehicle Planning Phase 6E2. */

beforeEach(() => {
  sessionStorage.clear();
});

describe('podRecovery', () => {
  it('1. saves and loads a record round-trip exactly', () => {
    savePodRecovery({ planId: 'p1', orderId: 'o1', eventType: 'DELIVERED', eventId: 'evt-1', savedAt: '2026-01-01T00:00:00.000Z' });
    expect(loadPodRecovery('o1')).toEqual({ planId: 'p1', orderId: 'o1', eventType: 'DELIVERED', eventId: 'evt-1', savedAt: '2026-01-01T00:00:00.000Z' });
  });

  it('2. clearPodRecovery removes exactly the one record for that order, leaving others untouched', () => {
    savePodRecovery({ planId: 'p1', orderId: 'o1', eventType: 'DELIVERED', eventId: 'evt-1', savedAt: 'x' });
    savePodRecovery({ planId: 'p1', orderId: 'o2', eventType: 'FAILED', eventId: 'evt-2', savedAt: 'x' });

    clearPodRecovery('o1');

    expect(loadPodRecovery('o1')).toBeNull();
    expect(loadPodRecovery('o2')).not.toBeNull();
  });

  it('3. a missing record returns null, never throws', () => {
    expect(loadPodRecovery('does-not-exist')).toBeNull();
  });

  it('4. malformed JSON already sitting in storage is treated as absent, never crashes the caller', () => {
    sessionStorage.setItem('sadms-pod-recovery:o1', 'not valid json{{{');
    expect(loadPodRecovery('o1')).toBeNull();
  });

  it('5. the raw stored value is never anything but a small, plain-text JSON object — no blob/binary/base64 image data', () => {
    savePodRecovery({ planId: 'p1', orderId: 'o1', eventType: 'DELIVERED', eventId: 'evt-1', savedAt: '2026-01-01T00:00:00.000Z' });

    const raw = sessionStorage.getItem('sadms-pod-recovery:o1')!;
    expect(raw.length).toBeLessThan(300);
    expect(() => JSON.parse(raw)).not.toThrow();
    // A base64-encoded image would be thousands of characters of a single
    // dense token; a real metadata record is short, human-readable JSON.
    expect(raw).not.toMatch(/^data:image/);
  });

  it('6. writes and reads use sessionStorage — the record is retrievable there under the expected key', () => {
    savePodRecovery({ planId: 'p1', orderId: 'o1', eventType: 'DELIVERED', eventId: 'evt-1', savedAt: 'x' });
    expect(sessionStorage.getItem('sadms-pod-recovery:o1')).not.toBeNull();
    // podRecovery.ts's own source never references `localStorage` at all —
    // grepped, not merely asserted here, since this test environment does
    // not reliably provide a `localStorage` global to check against directly.
  });
});
