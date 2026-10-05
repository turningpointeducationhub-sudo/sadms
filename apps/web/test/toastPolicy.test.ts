import { beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';

/**
 * P20 — notification policy (lib/toastPolicy.ts). Rapid status changes on Order Detail used to stack three
 * success toasts over the page's action buttons, and errors vanished before they could be read.
 */

const success = vi.fn();
const error = vi.fn();
vi.mock('sonner', () => ({ toast: { success: (...a: unknown[]) => success(...a), error: (...a: unknown[]) => error(...a) } }));

const { toast } = await import('sonner');
const { installToastPolicy, SUCCESS_TOAST_ID, TOAST_DURATION } = await import('@/lib/toastPolicy');

describe('toastPolicy', () => {
  beforeAll(() => installToastPolicy());
  beforeEach(() => {
    success.mockReset();
    error.mockReset();
  });

  it('1. every success shares one slot, so a newer success replaces the older one', () => {
    toast.success('Order moved to packed.');
    toast.success('Order moved to dispatched.');
    expect(success).toHaveBeenNthCalledWith(1, 'Order moved to packed.', { id: SUCCESS_TOAST_ID, duration: TOAST_DURATION.success });
    expect(success).toHaveBeenNthCalledWith(2, 'Order moved to dispatched.', { id: SUCCESS_TOAST_ID, duration: TOAST_DURATION.success });
  });

  it('2. errors keep their own slots and stay readable longer than successes', () => {
    toast.error('Stock would go below zero.');
    expect(error).toHaveBeenCalledWith('Stock would go below zero.', { duration: TOAST_DURATION.error });
    expect(error.mock.calls[0][1]).not.toHaveProperty('id');
    expect(TOAST_DURATION.error).toBeGreaterThanOrEqual(8000);
    expect(TOAST_DURATION.success).toBeLessThanOrEqual(4000);
  });

  it('3. a caller that passes its own id, duration or description keeps them', () => {
    toast.success('Saved', { id: 'mine', duration: 999, description: 'x' });
    toast.error('Failed', { duration: Infinity });
    expect(success).toHaveBeenCalledWith('Saved', { id: 'mine', duration: 999, description: 'x' });
    expect(error).toHaveBeenCalledWith('Failed', { duration: Infinity });
  });

  it('4. installing twice does not wrap twice', () => {
    installToastPolicy();
    toast.success('Once');
    expect(success).toHaveBeenCalledTimes(1);
  });
});
