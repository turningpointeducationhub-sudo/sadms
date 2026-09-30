import { act, renderHook, waitFor } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { loadPodRecovery } from '@/lib/podRecovery';

/** POD upload orchestration — Vehicle Planning Phase 6E2. */

const apiPost = vi.fn();
vi.mock('@/lib/api', async () => {
  const actual = await vi.importActual<typeof import('@/lib/api')>('@/lib/api');
  return { ...actual, apiPost: (...args: unknown[]) => apiPost(...args) };
});

const stagePodEvidence = vi.fn();
const finalizePodEvidence = vi.fn();
const resolveDeliveredEventId = vi.fn();
vi.mock('@/lib/podEvidenceApi', () => ({
  stagePodEvidence: (...args: unknown[]) => stagePodEvidence(...args),
  finalizePodEvidence: (...args: unknown[]) => finalizePodEvidence(...args),
  resolveDeliveredEventId: (...args: unknown[]) => resolveDeliveredEventId(...args),
}));

const { usePodDeliveryWorkflow } = await import('@/hooks/usePodDeliveryWorkflow');

function deliveredResponse(eventId: string | null) {
  return { orderId: 'o1', status: 'DISPATCHED', allowedActions: [], deliveredAt: null, eventId, latestEvent: null, needsReconciliation: false };
}

// Vehicle Planning Phase 6E3A — every confirmDelivery() call needs an
// exceptions object; this file's own tests are all about the delivery/
// evidence-pipeline machinery, not exception declaration itself, so a
// shared "no exception declared" default keeps every call site terse.
const NO_EXCEPTIONS = { photoExceptionFlag: false, photoExceptionReason: null, signatureExceptionFlag: false, signatureExceptionReason: null };

function evidence(overrides: Partial<{ localId: string; evidenceType: 'DELIVERY_PHOTO' | 'SIGNATURE' | 'EXCEPTION_PHOTO' }> = {}) {
  return {
    localId: overrides.localId ?? 'photo-1',
    evidenceType: overrides.evidenceType ?? 'DELIVERY_PHOTO' as const,
    file: new File([new Uint8Array(4)], 'a.jpg', { type: 'image/jpeg' }),
    filename: 'a.jpg',
  };
}

function stagedResult(evidenceId: string, status: 'STAGED' | 'ATTACHED' = 'STAGED') {
  return { evidenceId, evidenceType: 'DELIVERY_PHOTO', status, byteSize: 4, mimeType: 'image/jpeg', orderId: 'o1', deliveryEventId: 'evt-1', createdAt: '2026-01-01', attachedAt: status === 'ATTACHED' ? '2026-01-01' : null };
}

beforeEach(() => {
  apiPost.mockReset();
  stagePodEvidence.mockReset();
  finalizePodEvidence.mockReset();
  resolveDeliveredEventId.mockReset();
  sessionStorage.clear();
});

describe('usePodDeliveryWorkflow', () => {
  it('1. a successful stage→deliver→finalize sequence ends at "completed" and calls onDeliverySuccess exactly once', async () => {
    apiPost.mockResolvedValue(deliveredResponse('evt-1'));
    stagePodEvidence.mockResolvedValue(stagedResult('ev-1'));
    finalizePodEvidence.mockResolvedValue(stagedResult('ev-1', 'ATTACHED'));
    const onSuccess = vi.fn();

    const { result } = renderHook(() => usePodDeliveryWorkflow('p1', 'o1', onSuccess));

    await act(async () => {
      await result.current.confirmDelivery({ recipientName: null, notes: null, exceptions: NO_EXCEPTIONS, evidence: [evidence()] });
    });

    expect(result.current.phase).toBe('completed');
    expect(stagePodEvidence).toHaveBeenCalledWith('p1', 'o1', 'evt-1', 'DELIVERY_PHOTO', expect.any(String), expect.any(File), 'a.jpg');
    expect(finalizePodEvidence).toHaveBeenCalledWith('ev-1');
    expect(onSuccess).toHaveBeenCalledTimes(1);
  });

  it('2. evidence is staged against the EXACT eventId the Delivered response returned — never a different/guessed id', async () => {
    apiPost.mockResolvedValue(deliveredResponse('evt-exact-123'));
    stagePodEvidence.mockResolvedValue(stagedResult('ev-1'));
    finalizePodEvidence.mockResolvedValue(stagedResult('ev-1', 'ATTACHED'));

    const { result } = renderHook(() => usePodDeliveryWorkflow('p1', 'o1', vi.fn()));
    await act(async () => {
      await result.current.confirmDelivery({ recipientName: null, notes: null, exceptions: NO_EXCEPTIONS, evidence: [evidence()] });
    });

    expect(stagePodEvidence.mock.calls[0][2]).toBe('evt-exact-123');
    expect(resolveDeliveredEventId).not.toHaveBeenCalled();
  });

  it('3. a same-key retry after an ambiguous network error reuses the identical idempotency key, never a new one', async () => {
    const networkError = Object.assign(new Error('timeout'), { isAxiosError: true, code: 'ECONNABORTED' });
    apiPost.mockRejectedValueOnce(networkError).mockResolvedValueOnce(deliveredResponse(null));
    resolveDeliveredEventId.mockResolvedValue('evt-recovered');

    const { result } = renderHook(() => usePodDeliveryWorkflow('p1', 'o1', vi.fn()));
    await act(async () => {
      await result.current.confirmDelivery({ recipientName: null, notes: null, exceptions: NO_EXCEPTIONS, evidence: [] });
    });
    expect(result.current.phase).toBe('delivery_ambiguous');

    await act(async () => {
      await result.current.retryDeliver();
    });

    const keys = apiPost.mock.calls.map((call) => (call[1] as { idempotencyKey: string }).idempotencyKey);
    expect(keys[0]).toBe(keys[1]);
  });

  it('4. an ambiguous (no-response) network error never calls the resolver and never fabricates an event id', async () => {
    const networkError = Object.assign(new Error('timeout'), { isAxiosError: true, code: 'ECONNABORTED' });
    apiPost.mockRejectedValue(networkError);

    const { result } = renderHook(() => usePodDeliveryWorkflow('p1', 'o1', vi.fn()));
    await act(async () => {
      await result.current.confirmDelivery({ recipientName: null, notes: null, exceptions: NO_EXCEPTIONS, evidence: [] });
    });

    expect(result.current.phase).toBe('delivery_ambiguous');
    expect(stagePodEvidence).not.toHaveBeenCalled();
    expect(resolveDeliveredEventId).not.toHaveBeenCalled();
  });

  it('5. eventId=null on success calls the DELIVERED-only resolver, then stages/finalizes against the resolved id', async () => {
    apiPost.mockResolvedValue(deliveredResponse(null));
    resolveDeliveredEventId.mockResolvedValue('evt-resolved');
    stagePodEvidence.mockResolvedValue(stagedResult('ev-1'));
    finalizePodEvidence.mockResolvedValue(stagedResult('ev-1', 'ATTACHED'));

    const { result } = renderHook(() => usePodDeliveryWorkflow('p1', 'o1', vi.fn()));
    await act(async () => {
      await result.current.confirmDelivery({ recipientName: null, notes: null, exceptions: NO_EXCEPTIONS, evidence: [evidence()] });
    });

    expect(resolveDeliveredEventId).toHaveBeenCalledWith('p1', 'o1');
    expect(stagePodEvidence.mock.calls[0][2]).toBe('evt-resolved');
    expect(result.current.phase).toBe('completed');
  });

  it('6. if the resolver itself fails (ambiguity/error), the workflow fails safely into pod_pending — it never guesses an id and never stages anything', async () => {
    apiPost.mockResolvedValue(deliveredResponse(null));
    resolveDeliveredEventId.mockRejectedValue(new Error('Could not uniquely resolve'));

    const { result } = renderHook(() => usePodDeliveryWorkflow('p1', 'o1', vi.fn()));
    await act(async () => {
      await result.current.confirmDelivery({ recipientName: null, notes: null, exceptions: NO_EXCEPTIONS, evidence: [evidence()] });
    });

    expect(result.current.phase).toBe('pod_pending');
    expect(stagePodEvidence).not.toHaveBeenCalled();
    expect(result.current.errorMessage).toMatch(/could not confirm exactly which delivery/i);
  });

  it('7. a finalize failure AFTER a successful Delivered lands in pod_pending — Delivered is never re-run, and retryPod() recovers without redelivering', async () => {
    apiPost.mockResolvedValue(deliveredResponse('evt-1'));
    stagePodEvidence.mockResolvedValue(stagedResult('ev-1'));
    finalizePodEvidence.mockRejectedValueOnce(new Error('network blip')).mockResolvedValueOnce(stagedResult('ev-1', 'ATTACHED'));

    const { result } = renderHook(() => usePodDeliveryWorkflow('p1', 'o1', vi.fn()));
    await act(async () => {
      await result.current.confirmDelivery({ recipientName: null, notes: null, exceptions: NO_EXCEPTIONS, evidence: [evidence()] });
    });
    expect(result.current.phase).toBe('pod_pending');
    expect(apiPost).toHaveBeenCalledTimes(1); // Delivered called exactly once so far

    await act(async () => {
      await result.current.retryPod();
    });

    expect(apiPost).toHaveBeenCalledTimes(1); // still exactly once — retryPod never re-delivers
    expect(result.current.phase).toBe('completed');
  });

  it('8. retryPod() called on a hook that never confirmed a delivery is a safe no-op — it never calls Delivered', async () => {
    const { result } = renderHook(() => usePodDeliveryWorkflow('p1', 'o1', vi.fn()));
    await act(async () => {
      await result.current.retryPod();
    });
    expect(apiPost).not.toHaveBeenCalled();
    expect(stagePodEvidence).not.toHaveBeenCalled();
  });

  it('9. calling confirmDelivery again after delivery already confirmed (e.g. a second click) resumes evidence upload — it never calls Delivered twice', async () => {
    apiPost.mockResolvedValue(deliveredResponse('evt-1'));
    stagePodEvidence.mockResolvedValue(stagedResult('ev-1'));
    finalizePodEvidence.mockResolvedValue(stagedResult('ev-1', 'ATTACHED'));

    const { result } = renderHook(() => usePodDeliveryWorkflow('p1', 'o1', vi.fn()));
    await act(async () => {
      await result.current.confirmDelivery({ recipientName: null, notes: null, exceptions: NO_EXCEPTIONS, evidence: [evidence()] });
    });
    await act(async () => {
      await result.current.confirmDelivery({ recipientName: null, notes: null, exceptions: NO_EXCEPTIONS, evidence: [evidence()] });
    });

    expect(apiPost).toHaveBeenCalledTimes(1);
  });

  it('10. a valid recovery record is written to sessionStorage once the exact eventId is known, and cleared once evidence is fully attached', async () => {
    apiPost.mockResolvedValue(deliveredResponse('evt-1'));
    stagePodEvidence.mockResolvedValue(stagedResult('ev-1'));
    finalizePodEvidence.mockResolvedValue(stagedResult('ev-1', 'ATTACHED'));

    const { result } = renderHook(() => usePodDeliveryWorkflow('p1', 'o1', vi.fn()));
    await act(async () => {
      await result.current.confirmDelivery({ recipientName: null, notes: null, exceptions: NO_EXCEPTIONS, evidence: [evidence()] });
    });

    expect(loadPodRecovery('o1')).toBeNull(); // cleared on full completion
  });

  it('11. the sessionStorage recovery record contains ONLY id-shaped metadata — no file/blob data of any kind', async () => {
    apiPost.mockResolvedValue(deliveredResponse('evt-1'));
    stagePodEvidence.mockImplementation(() => new Promise(() => {})); // never resolves — inspect storage mid-flight

    const { result } = renderHook(() => usePodDeliveryWorkflow('p1', 'o1', vi.fn()));
    act(() => {
      void result.current.confirmDelivery({ recipientName: null, notes: null, exceptions: NO_EXCEPTIONS, evidence: [evidence()] });
    });

    await waitFor(() => expect(loadPodRecovery('o1')).not.toBeNull());
    const raw = sessionStorage.getItem('sadms-pod-recovery:o1')!;
    const parsed = JSON.parse(raw);

    expect(Object.keys(parsed).sort()).toEqual(['eventId', 'eventType', 'orderId', 'planId', 'savedAt'].sort());
    expect(raw.length).toBeLessThan(500);
  });

  it('12. resumeFromRecovery() primes the hook to skip Delivered entirely — confirmDelivery() with freshly re-captured evidence goes straight to staging', async () => {
    stagePodEvidence.mockResolvedValue(stagedResult('ev-1'));
    finalizePodEvidence.mockResolvedValue(stagedResult('ev-1', 'ATTACHED'));

    const { result } = renderHook(() => usePodDeliveryWorkflow('p1', 'o1', vi.fn()));
    act(() => {
      result.current.resumeFromRecovery('evt-recovered');
    });
    expect(result.current.phase).toBe('pod_pending');

    await act(async () => {
      await result.current.confirmDelivery({ recipientName: null, notes: null, exceptions: NO_EXCEPTIONS, evidence: [evidence()] });
    });

    expect(apiPost).not.toHaveBeenCalled();
    expect(stagePodEvidence.mock.calls[0][2]).toBe('evt-recovered');
    expect(result.current.phase).toBe('completed');
  });

  it('13. reset() clears phase/items/error back to a fresh idle state', async () => {
    apiPost.mockResolvedValue(deliveredResponse('evt-1'));
    stagePodEvidence.mockResolvedValue(stagedResult('ev-1'));
    finalizePodEvidence.mockResolvedValue(stagedResult('ev-1', 'ATTACHED'));

    const { result } = renderHook(() => usePodDeliveryWorkflow('p1', 'o1', vi.fn()));
    await act(async () => {
      await result.current.confirmDelivery({ recipientName: null, notes: null, exceptions: NO_EXCEPTIONS, evidence: [evidence()] });
    });
    expect(result.current.phase).toBe('completed');

    act(() => {
      result.current.reset();
    });
    expect(result.current.phase).toBe('idle');
    expect(result.current.items).toEqual({});
  });

  it('14. a clear server rejection (e.g. 409) surfaces as delivery_failed with the real message, never silently retried', async () => {
    const rejection = Object.assign(new Error('Order already delivered'), {
      isAxiosError: true,
      response: { status: 409, data: { error: { message: 'This order is already delivered.' } } },
    });
    apiPost.mockRejectedValue(rejection);

    const { result } = renderHook(() => usePodDeliveryWorkflow('p1', 'o1', vi.fn()));
    await act(async () => {
      await result.current.confirmDelivery({ recipientName: null, notes: null, exceptions: NO_EXCEPTIONS, evidence: [] });
    });

    expect(result.current.phase).toBe('delivery_failed');
    expect(result.current.errorMessage).toBe('This order is already delivered.');
  });

  it('15. delivering with zero evidence items (a fully-acknowledged exception path) still completes cleanly', async () => {
    apiPost.mockResolvedValue(deliveredResponse('evt-1'));

    const { result } = renderHook(() => usePodDeliveryWorkflow('p1', 'o1', vi.fn()));
    await act(async () => {
      await result.current.confirmDelivery({ recipientName: null, notes: 'exception acknowledged', exceptions: NO_EXCEPTIONS, evidence: [] });
    });

    expect(result.current.phase).toBe('completed');
    expect(stagePodEvidence).not.toHaveBeenCalled();
  });
});
