import { act, renderHook } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';

/** Optional Failed/Skipped exception-photo upload — Vehicle Planning Phase 6E2. */

const stagePodEvidence = vi.fn();
const finalizePodEvidence = vi.fn();
vi.mock('@/lib/podEvidenceApi', () => ({
  stagePodEvidence: (...args: unknown[]) => stagePodEvidence(...args),
  finalizePodEvidence: (...args: unknown[]) => finalizePodEvidence(...args),
}));

const { useExceptionEvidenceUpload } = await import('@/hooks/useExceptionEvidenceUpload');

function staged(id: string, status: 'STAGED' | 'ATTACHED' = 'STAGED') {
  return { evidenceId: id, evidenceType: 'EXCEPTION_PHOTO', status, byteSize: 4, mimeType: 'image/jpeg', orderId: 'o1', deliveryEventId: 'evt-f1', createdAt: '2026-01-01', attachedAt: null };
}

const file = new File([new Uint8Array(4)], 'exc.jpg', { type: 'image/jpeg' });

beforeEach(() => {
  stagePodEvidence.mockReset();
  finalizePodEvidence.mockReset();
});

describe('useExceptionEvidenceUpload', () => {
  it('1. stages then finalizes against the EXACT eventId passed in — never resolved, never guessed', async () => {
    stagePodEvidence.mockResolvedValue(staged('ev-1'));
    finalizePodEvidence.mockResolvedValue(staged('ev-1', 'ATTACHED'));

    const { result } = renderHook(() => useExceptionEvidenceUpload('p1', 'o1'));
    await act(async () => {
      await result.current.upload('evt-failed-exact', file, 'exc.jpg');
    });

    expect(stagePodEvidence).toHaveBeenCalledWith('p1', 'o1', 'evt-failed-exact', 'EXCEPTION_PHOTO', expect.any(String), file, 'exc.jpg');
    expect(finalizePodEvidence).toHaveBeenCalledWith('ev-1');
    expect(result.current.status).toBe('attached');
  });

  it('2. a stage failure surfaces status=error with the real message', async () => {
    stagePodEvidence.mockRejectedValue(new Error('Could not write the evidence file'));

    const { result } = renderHook(() => useExceptionEvidenceUpload('p1', 'o1'));
    await act(async () => {
      await result.current.upload('evt-f1', file, 'exc.jpg');
    });

    expect(result.current.status).toBe('error');
    expect(result.current.error).toMatch(/could not write/i);
  });

  it('3. a retried upload() call after a finalize failure reuses the SAME upload token and does not re-stage an already-staged item', async () => {
    stagePodEvidence.mockResolvedValue(staged('ev-1'));
    finalizePodEvidence.mockRejectedValueOnce(new Error('blip')).mockResolvedValueOnce(staged('ev-1', 'ATTACHED'));

    const { result } = renderHook(() => useExceptionEvidenceUpload('p1', 'o1'));
    await act(async () => {
      await result.current.upload('evt-f1', file, 'exc.jpg');
    });
    expect(result.current.status).toBe('error');

    await act(async () => {
      await result.current.upload('evt-f1', file, 'exc.jpg');
    });

    expect(stagePodEvidence).toHaveBeenCalledTimes(1); // never re-staged
    expect(finalizePodEvidence).toHaveBeenCalledTimes(2);
    expect(result.current.status).toBe('attached');
  });

  it('4. reset() clears status/error back to idle', async () => {
    stagePodEvidence.mockResolvedValue(staged('ev-1'));
    finalizePodEvidence.mockResolvedValue(staged('ev-1', 'ATTACHED'));

    const { result } = renderHook(() => useExceptionEvidenceUpload('p1', 'o1'));
    await act(async () => {
      await result.current.upload('evt-f1', file, 'exc.jpg');
    });
    act(() => result.current.reset());

    expect(result.current.status).toBe('idle');
    expect(result.current.error).toBeNull();
  });
});
