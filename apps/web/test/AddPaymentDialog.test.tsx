import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import * as React from 'react';
import { beforeEach, describe, expect, it, vi } from 'vitest';

/**
 * Idempotency-key hardening, found during Payment V1 QA.
 *
 * An idempotency key must stand for one exact intended submission. Before
 * this change, the key was tied only to the dialog's open/close lifecycle:
 * editing a field and clicking Save again — without closing the dialog —
 * resubmitted under the SAME key, and the server correctly (but
 * unhelpfully) returned the ORIGINAL payment as an idempotent replay,
 * reproduced directly against PaymentService::create() during the QA pass.
 * These tests assert on the `idempotencyKey` field of each captured
 * apiPost() call — the only externally observable signal of the internal
 * key/fingerprint refs — rather than reaching into component internals.
 */

const apiPost = vi.fn();
vi.mock('@/lib/api', async () => {
  const actual = await vi.importActual<typeof import('@/lib/api')>('@/lib/api');

  return { ...actual, apiPost: (...args: unknown[]) => apiPost(...args) };
});

const { AddPaymentDialog } = await import('@/components/orders/AddPaymentDialog');

function Harness(props: { open: boolean; onOpenChange: (open: boolean) => void }) {
  const client = React.useMemo(() => new QueryClient({ defaultOptions: { queries: { retry: false } } }), []);

  return (
    <QueryClientProvider client={client}>
      <AddPaymentDialog
        open={props.open}
        onOpenChange={props.onOpenChange}
        orderId="order-1"
        orderTotal={205}
        received={10}
        balance={195}
      />
    </QueryClientProvider>
  );
}

/** Every apiPost call's idempotencyKey, in call order. */
function keysSent(): string[] {
  return apiPost.mock.calls.map((call) => (call[1] as { idempotencyKey: string }).idempotencyKey);
}

async function fillAmount(user: ReturnType<typeof userEvent.setup>, value: string) {
  const input = screen.getByLabelText(/amount/i);
  await user.clear(input);
  await user.type(input, value);
}

async function clickSave(user: ReturnType<typeof userEvent.setup>) {
  await user.click(screen.getByRole('button', { name: /save payment/i }));
}

describe('AddPaymentDialog — idempotency key hardening', () => {
  beforeEach(() => {
    apiPost.mockReset();
    // Never resolves by default — most scenarios only need to observe the
    // request that was SENT, not its outcome. Tests that need a resolved
    // payment override this per-call.
    apiPost.mockImplementation(() => new Promise(() => {}));
  });

  it('1. the first submission gets a key', async () => {
    const user = userEvent.setup();
    render(<Harness open onOpenChange={vi.fn()} />);

    await fillAmount(user, '100');
    await clickSave(user);

    expect(apiPost).toHaveBeenCalledTimes(1);
    expect(keysSent()[0]).toMatch(/^[0-9a-f-]{36}$/);
  });

  it('2. re-clicking Save with unchanged values keeps the same key (manual retry after a failure)', async () => {
    // The Save button disables while a request is in flight (its own,
    // separate double-click guard) — a genuine second SEND only happens
    // once the first has settled, e.g. the user retrying by hand after a
    // failed attempt. That's the scenario this asserts on.
    apiPost.mockRejectedValue(new Error('network error'));
    const user = userEvent.setup();
    render(<Harness open onOpenChange={vi.fn()} />);

    await fillAmount(user, '100');
    await clickSave(user);
    await vi.waitFor(() => expect(apiPost).toHaveBeenCalledTimes(1));

    await clickSave(user);
    await vi.waitFor(() => expect(apiPost).toHaveBeenCalledTimes(2));

    const keys = keysSent();
    expect(keys[0]).toBe(keys[1]);
  });

  it('3. changing the amount before the next manual click gets a new key', async () => {
    apiPost.mockRejectedValue(new Error('network error'));
    const user = userEvent.setup();
    render(<Harness open onOpenChange={vi.fn()} />);

    await fillAmount(user, '10');
    await clickSave(user);
    await vi.waitFor(() => expect(apiPost).toHaveBeenCalledTimes(1));

    await fillAmount(user, '195');
    await clickSave(user);
    await vi.waitFor(() => expect(apiPost).toHaveBeenCalledTimes(2));

    const keys = keysSent();
    expect(keys[0]).not.toBe(keys[1]);
  });

  it('4. changing the method before the next click gets a new key', async () => {
    const user = userEvent.setup();
    render(<Harness open onOpenChange={vi.fn()} />);

    await fillAmount(user, '50');
    await clickSave(user);

    await user.selectOptions(screen.getByLabelText(/method/i), 'UPI');
    await clickSave(user);

    const keys = keysSent();
    expect(keys[0]).not.toBe(keys[1]);
  });

  it('5. changing the payment date before the next click gets a new key', async () => {
    const user = userEvent.setup();
    render(<Harness open onOpenChange={vi.fn()} />);

    await fillAmount(user, '50');
    await clickSave(user);

    const dateInput = screen.getByLabelText(/payment date/i);
    await user.clear(dateInput);
    await user.type(dateInput, '2026-01-01');
    await clickSave(user);

    const keys = keysSent();
    expect(keys[0]).not.toBe(keys[1]);
  });

  it('6. changing the reference before the next click gets a new key', async () => {
    const user = userEvent.setup();
    render(<Harness open onOpenChange={vi.fn()} />);

    await fillAmount(user, '50');
    await user.type(screen.getByLabelText(/reference/i), 'UTR111');
    await clickSave(user);

    await user.type(screen.getByLabelText(/reference/i), '222');
    await clickSave(user);

    const keys = keysSent();
    expect(keys[0]).not.toBe(keys[1]);
  });

  it('7. changing the remark/notes before the next click gets a new key', async () => {
    const user = userEvent.setup();
    render(<Harness open onOpenChange={vi.fn()} />);

    await fillAmount(user, '50');
    await user.type(screen.getByLabelText(/remark/i), 'first note');
    await clickSave(user);

    await user.type(screen.getByLabelText(/remark/i), ' more');
    await clickSave(user);

    const keys = keysSent();
    expect(keys[0]).not.toBe(keys[1]);
  });

  it('9. a successful payment draws a fresh key for the next one, once the dialog reopens', async () => {
    apiPost.mockResolvedValue({ id: 'p1' });
    const user = userEvent.setup();
    const { rerender } = render(<Harness open onOpenChange={vi.fn()} />);

    await fillAmount(user, '10');
    await clickSave(user);
    await vi.waitFor(() => expect(apiPost).toHaveBeenCalledTimes(1));

    // The dialog closes itself on success (onOpenChange(false) inside
    // onSuccess) — reflect that, then reopen for the next payment, exactly
    // as PaymentSection's real "Add payment" button flow does.
    rerender(<Harness open={false} onOpenChange={vi.fn()} />);
    rerender(<Harness open onOpenChange={vi.fn()} />);

    await fillAmount(user, '195');
    await clickSave(user);

    const keys = keysSent();
    expect(keys).toHaveLength(2);
    expect(keys[0]).not.toBe(keys[1]);
  });
});

/*
 * Not covered here, by design:
 *
 * 8. "automatic HTTP retry preserves the submitted key" — the axios 401
 *    interceptor (lib/api.ts) replays the exact already-built request
 *    object, idempotencyKey already serialized into its body, without ever
 *    calling back into this component. This change touches nothing in
 *    lib/api.ts, so that path is structurally untouched — there is no
 *    fingerprint check on the retry path for a test to exercise here.
 *
 * 10/11. "no change to backend idempotency behavior" / "no duplicate
 *    payment on exact retry" — backend concerns, already covered by
 *    apps/api-php/test_payment_service.php (tests 21-22), which this
 *    frontend-only change does not touch.
 */
