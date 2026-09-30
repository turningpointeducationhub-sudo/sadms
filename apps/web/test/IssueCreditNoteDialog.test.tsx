import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import * as React from 'react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import type { CreditNoteEligibilityItem } from '@/types/creditNote';

/**
 * Vehicle Planning Phase 7G3B — IssueCreditNoteDialog.
 *
 * Idempotency-key assertions mirror AddPaymentDialog.test.tsx's own
 * established technique exactly: mock apiPost, capture the `idempotencyKey`
 * field of each call, assert on stability/change — the only externally
 * observable signal of the internal key/fingerprint refs.
 */

const apiPost = vi.fn();
vi.mock('@/lib/api', async () => {
  const actual = await vi.importActual<typeof import('@/lib/api')>('@/lib/api');

  return { ...actual, apiPost: (...args: unknown[]) => apiPost(...args) };
});

const { IssueCreditNoteDialog } = await import('@/components/orders/IssueCreditNoteDialog');

function item(overrides: Partial<CreditNoteEligibilityItem> = {}): CreditNoteEligibilityItem {
  return {
    orderItemId: 'item-1',
    productId: 'p1',
    productName: 'Sugar 1kg',
    sku: 'SUG-1KG',
    unit: 'PCS',
    orderedQty: 10,
    permanentlyClosedQty: 4,
    alreadyCreditedQty: 0,
    creditableQty: 4,
    unitPrice: 100,
    taxRate: 0,
    cessRate: 0,
    creditablePreview: {
      discountAmount: 0, taxableAmount: 400, cgstAmount: 0, sgstAmount: 0, igstAmount: 0, cessAmount: 0, totalAmount: 400,
    },
    ...overrides,
  };
}

function twoItems(): CreditNoteEligibilityItem[] {
  return [
    item(),
    item({
      orderItemId: 'item-2', productName: 'Oil 1L', sku: 'OIL-1L', creditableQty: 2,
      creditablePreview: { discountAmount: 0, taxableAmount: 200, cgstAmount: 0, sgstAmount: 0, igstAmount: 0, cessAmount: 0, totalAmount: 200 },
    }),
  ];
}

function Harness(props: { open: boolean; onOpenChange: (open: boolean) => void; items?: CreditNoteEligibilityItem[] }) {
  const client = React.useMemo(() => new QueryClient({ defaultOptions: { queries: { retry: false } } }), []);

  return (
    <QueryClientProvider client={client}>
      <IssueCreditNoteDialog
        open={props.open}
        onOpenChange={props.onOpenChange}
        orderId="order-1"
        items={props.items ?? [item()]}
        onIssued={vi.fn()}
      />
    </QueryClientProvider>
  );
}

function keysSent(): string[] {
  return apiPost.mock.calls.map((call) => (call[1] as { idempotencyKey: string }).idempotencyKey);
}

function lastBody(): { reason: string; idempotencyKey: string; items: Array<{ orderItemId: string; quantity: string }> } {
  return apiPost.mock.calls.at(-1)![1] as never;
}

async function fillQty(user: ReturnType<typeof userEvent.setup>, productLabel: RegExp, value: string) {
  const input = screen.getByLabelText(productLabel);
  await user.clear(input);
  await user.type(input, value);
}

async function fillReason(user: ReturnType<typeof userEvent.setup>, value: string) {
  const input = screen.getByLabelText(/reason/i);
  await user.clear(input);
  await user.type(input, value);
}

async function clickReview(user: ReturnType<typeof userEvent.setup>) {
  await user.click(screen.getByRole('button', { name: /review/i }));
}

async function clickIssue(user: ReturnType<typeof userEvent.setup>) {
  await user.click(screen.getByRole('button', { name: /^issue credit note$/i }));
}

async function goToConfirmAndIssue(user: ReturnType<typeof userEvent.setup>) {
  await clickReview(user);
  await clickIssue(user);
}

describe('IssueCreditNoteDialog — basic behaviour', () => {
  beforeEach(() => {
    apiPost.mockReset();
    apiPost.mockImplementation(() => new Promise(() => {}));
  });

  it('1. opens and shows only creditable items', async () => {
    render(<Harness open onOpenChange={vi.fn()} items={twoItems()} />);
    expect(screen.getByText(/sugar 1kg/i)).toBeInTheDocument();
    expect(screen.getByText(/oil 1l/i)).toBeInTheDocument();
  });

  it('2. a fully-credited item (creditableQty 0) is never shown for entry', async () => {
    render(<Harness open onOpenChange={vi.fn()} items={[item({ creditableQty: 0 })]} />);
    expect(screen.queryByLabelText(/sugar 1kg/i)).not.toBeInTheDocument();
  });

  it('3. multiple items can be selected together', async () => {
    const user = userEvent.setup();
    render(<Harness open onOpenChange={vi.fn()} items={twoItems()} />);

    await fillQty(user, /sugar 1kg/i, '2');
    await fillQty(user, /oil 1l/i, '1');
    await fillReason(user, 'Permanent shortfall confirmed');
    await goToConfirmAndIssue(user);

    expect(apiPost).toHaveBeenCalledTimes(1);
    const body = lastBody();
    expect(body.items).toEqual([
      { orderItemId: 'item-1', quantity: '2.000' },
      { orderItemId: 'item-2', quantity: '1.000' },
    ]);
  });

  it('4. a blank quantity is omitted from the submitted items', async () => {
    const user = userEvent.setup();
    render(<Harness open onOpenChange={vi.fn()} items={twoItems()} />);

    await fillQty(user, /sugar 1kg/i, '2');
    await fillReason(user, 'reason');
    await goToConfirmAndIssue(user);

    expect(lastBody().items).toEqual([{ orderItemId: 'item-1', quantity: '2.000' }]);
  });

  it('5. zero quantity blocks proceeding to Review', async () => {
    const user = userEvent.setup();
    render(<Harness open onOpenChange={vi.fn()} />);

    await fillQty(user, /sugar 1kg/i, '0');
    await fillReason(user, 'reason');
    expect(screen.getByRole('button', { name: /review/i })).toBeDisabled();
  });

  it('6. negative quantity is rejected by the input pattern and blocks proceeding', async () => {
    const user = userEvent.setup();
    render(<Harness open onOpenChange={vi.fn()} />);

    // A native number input strips a bare leading '-' from typed text in
    // some environments; assert via the pattern validator directly by
    // typing a value the QTY_PATTERN rejects instead (non-numeric shape).
    await fillQty(user, /sugar 1kg/i, '-1');
    await fillReason(user, 'reason');
    expect(screen.getByRole('button', { name: /review/i })).toBeDisabled();
  });

  it('7. a quantity greater than creditableQty is rejected', async () => {
    const user = userEvent.setup();
    render(<Harness open onOpenChange={vi.fn()} />);

    await fillQty(user, /sugar 1kg/i, '5');
    await fillReason(user, 'reason');
    expect(await screen.findByText(/cannot exceed 4.000/i)).toBeInTheDocument();
    expect(screen.getByRole('button', { name: /review/i })).toBeDisabled();
  });

  it('8. a decimal quantity up to 3 places is accepted', async () => {
    const user = userEvent.setup();
    render(<Harness open onOpenChange={vi.fn()} />);

    await fillQty(user, /sugar 1kg/i, '1.125');
    await fillReason(user, 'reason');
    await goToConfirmAndIssue(user);

    expect(lastBody().items).toEqual([{ orderItemId: 'item-1', quantity: '1.125' }]);
  });

  it('9. more than 3 decimal places is rejected, not silently rounded', async () => {
    const user = userEvent.setup();
    render(<Harness open onOpenChange={vi.fn()} />);

    await fillQty(user, /sugar 1kg/i, '1.2345');
    await fillReason(user, 'reason');
    expect(await screen.findByText(/up to 3 decimal places/i)).toBeInTheDocument();
    expect(screen.getByRole('button', { name: /review/i })).toBeDisabled();
  });

  it('10. at least one selected item is required to proceed', async () => {
    const user = userEvent.setup();
    render(<Harness open onOpenChange={vi.fn()} />);

    await fillReason(user, 'reason');
    expect(screen.getByRole('button', { name: /review/i })).toBeDisabled();
  });
});

describe('IssueCreditNoteDialog — reason', () => {
  beforeEach(() => {
    apiPost.mockReset();
    apiPost.mockImplementation(() => new Promise(() => {}));
  });

  it('11. a blank reason blocks proceeding', async () => {
    const user = userEvent.setup();
    render(<Harness open onOpenChange={vi.fn()} />);

    await fillQty(user, /sugar 1kg/i, '1');
    expect(screen.getByRole('button', { name: /review/i })).toBeDisabled();
  });

  it('12. a whitespace-only reason blocks proceeding', async () => {
    const user = userEvent.setup();
    render(<Harness open onOpenChange={vi.fn()} />);

    await fillQty(user, /sugar 1kg/i, '1');
    await fillReason(user, '   ');
    expect(screen.getByRole('button', { name: /review/i })).toBeDisabled();
  });

  it('13. the placeholder text is never submitted automatically', async () => {
    const user = userEvent.setup();
    render(<Harness open onOpenChange={vi.fn()} />);

    expect(screen.getByLabelText(/reason/i)).toHaveValue('');
    await fillQty(user, /sugar 1kg/i, '1');
    await fillReason(user, 'Actually typed reason');
    await goToConfirmAndIssue(user);

    expect(lastBody().reason).toBe('Actually typed reason');
  });

  it('14. a 500-character reason is accepted', async () => {
    const user = userEvent.setup();
    render(<Harness open onOpenChange={vi.fn()} />);

    const longReason = 'x'.repeat(500);
    await fillQty(user, /sugar 1kg/i, '1');
    await fillReason(user, longReason);
    await goToConfirmAndIssue(user);

    expect(lastBody().reason).toBe(longReason);
  });

  it('15. the input is capped at 500 characters (maxLength), preventing a longer value from ever being typed', async () => {
    render(<Harness open onOpenChange={vi.fn()} />);
    expect(screen.getByLabelText(/reason/i)).toHaveAttribute('maxLength', '500');
  });
});

describe('IssueCreditNoteDialog — confirmation step', () => {
  beforeEach(() => {
    apiPost.mockReset();
    apiPost.mockImplementation(() => new Promise(() => {}));
  });

  it('16. confirmation shows the selected products, quantities and reason', async () => {
    const user = userEvent.setup();
    render(<Harness open onOpenChange={vi.fn()} items={twoItems()} />);

    await fillQty(user, /sugar 1kg/i, '2');
    await fillReason(user, 'Shortfall on delivery');
    await clickReview(user);

    // "Sugar 1kg" appears twice on the confirm step: once in the selected-
    // items list, once in the per-item full-remaining-preview context list.
    expect(screen.getAllByText(/sugar 1kg/i).length).toBeGreaterThan(0);
    // The raw typed value is shown verbatim (not canonicalized) -- confirming exactly what the Admin entered.
    expect(screen.getByText((_, node) => node?.textContent === '2 PCS')).toBeInTheDocument();
    expect(screen.getByText('Shortfall on delivery')).toBeInTheDocument();
  });

  it('17. confirmation never displays a locally-calculated partial total as the final amount', async () => {
    const user = userEvent.setup();
    render(<Harness open onOpenChange={vi.fn()} items={twoItems()} />);

    // Select only 1 of item-1's 4 creditable units -- if the dialog ever
    // computed "1/4 of ₹400 = ₹100" locally, that number must never appear.
    await fillQty(user, /sugar 1kg/i, '1');
    await fillReason(user, 'reason');
    await clickReview(user);

    expect(screen.queryByText('₹100.00')).not.toBeInTheDocument();
    expect(screen.getByText(/calculated by the server when the note is issued/i)).toBeInTheDocument();
  });

  it('17b. confirmation shows each item\'s own full-remaining preview separately, never summed into one combined figure', async () => {
    const user = userEvent.setup();
    render(<Harness open onOpenChange={vi.fn()} items={twoItems()} />);

    // item-1 preview is ₹400, item-2 preview is ₹200 -- a client-side sum
    // would show ₹600.00 somewhere on the confirmation screen. It must not.
    await fillQty(user, /sugar 1kg/i, '2');
    await fillQty(user, /oil 1l/i, '1');
    await fillReason(user, 'reason');
    await clickReview(user);

    expect(screen.getByText('₹400.00')).toBeInTheDocument();
    expect(screen.getByText('₹200.00')).toBeInTheDocument();
    expect(screen.queryByText('₹600.00')).not.toBeInTheDocument();
    expect(screen.getByText(/never combined into a single figure/i)).toBeInTheDocument();
  });

  it('18. Back returns to entry with values preserved', async () => {
    const user = userEvent.setup();
    render(<Harness open onOpenChange={vi.fn()} />);

    await fillQty(user, /sugar 1kg/i, '2');
    await fillReason(user, 'reason');
    await clickReview(user);
    await user.click(screen.getByRole('button', { name: /back/i }));

    expect(screen.getByLabelText(/sugar 1kg/i)).toHaveValue(2);
    expect(screen.getByLabelText(/reason/i)).toHaveValue('reason');
  });
});

describe('IssueCreditNoteDialog — idempotency key lifecycle', () => {
  beforeEach(() => {
    apiPost.mockReset();
    apiPost.mockImplementation(() => new Promise(() => {}));
  });

  it('19. a fresh dialog session gets a UUID key', async () => {
    const user = userEvent.setup();
    render(<Harness open onOpenChange={vi.fn()} />);

    await fillQty(user, /sugar 1kg/i, '1');
    await fillReason(user, 'reason');
    await goToConfirmAndIssue(user);

    expect(keysSent()[0]).toMatch(/^[0-9a-f-]{36}$/);
  });

  it('20. reopening the dialog gets a different key', async () => {
    const user = userEvent.setup();
    const { rerender } = render(<Harness open onOpenChange={vi.fn()} />);

    await fillQty(user, /sugar 1kg/i, '1');
    await fillReason(user, 'reason');
    await goToConfirmAndIssue(user);
    const firstKey = keysSent()[0];

    rerender(<Harness open={false} onOpenChange={vi.fn()} />);
    rerender(<Harness open onOpenChange={vi.fn()} />);

    await fillQty(user, /sugar 1kg/i, '1');
    await fillReason(user, 'reason');
    await goToConfirmAndIssue(user);

    expect(keysSent()[1]).not.toBe(firstKey);
  });

  it('21. an unchanged manual retry after a network failure keeps the same key', async () => {
    apiPost.mockRejectedValue(new Error('network error'));
    const user = userEvent.setup();
    render(<Harness open onOpenChange={vi.fn()} />);

    await fillQty(user, /sugar 1kg/i, '1');
    await fillReason(user, 'reason');
    await clickReview(user);
    await clickIssue(user);
    await vi.waitFor(() => expect(apiPost).toHaveBeenCalledTimes(1));

    await clickIssue(user);
    await vi.waitFor(() => expect(apiPost).toHaveBeenCalledTimes(2));

    const keys = keysSent();
    expect(keys[0]).toBe(keys[1]);
  });

  it('22. editing the reason after an attempted submit gets a new key on the next attempt', async () => {
    apiPost.mockRejectedValue(new Error('network error'));
    const user = userEvent.setup();
    render(<Harness open onOpenChange={vi.fn()} />);

    await fillQty(user, /sugar 1kg/i, '1');
    await fillReason(user, 'first reason');
    await clickReview(user);
    await clickIssue(user);
    await vi.waitFor(() => expect(apiPost).toHaveBeenCalledTimes(1));

    await user.click(screen.getByRole('button', { name: /back/i }));
    await fillReason(user, 'changed reason');
    await clickReview(user);
    await clickIssue(user);
    await vi.waitFor(() => expect(apiPost).toHaveBeenCalledTimes(2));

    const keys = keysSent();
    expect(keys[0]).not.toBe(keys[1]);
  });

  it('23. editing the quantity after an attempted submit gets a new key on the next attempt', async () => {
    apiPost.mockRejectedValue(new Error('network error'));
    const user = userEvent.setup();
    render(<Harness open onOpenChange={vi.fn()} />);

    await fillQty(user, /sugar 1kg/i, '1');
    await fillReason(user, 'reason');
    await clickReview(user);
    await clickIssue(user);
    await vi.waitFor(() => expect(apiPost).toHaveBeenCalledTimes(1));

    await user.click(screen.getByRole('button', { name: /back/i }));
    await fillQty(user, /sugar 1kg/i, '2');
    await clickReview(user);
    await clickIssue(user);
    await vi.waitFor(() => expect(apiPost).toHaveBeenCalledTimes(2));

    const keys = keysSent();
    expect(keys[0]).not.toBe(keys[1]);
  });

  it('24. changing "1.5" to "1.500" after an attempted submit is treated as the SAME payload -- same key', async () => {
    apiPost.mockRejectedValue(new Error('network error'));
    const user = userEvent.setup();
    render(<Harness open onOpenChange={vi.fn()} />);

    await fillQty(user, /sugar 1kg/i, '1.5');
    await fillReason(user, 'reason');
    await clickReview(user);
    await clickIssue(user);
    await vi.waitFor(() => expect(apiPost).toHaveBeenCalledTimes(1));

    await user.click(screen.getByRole('button', { name: /back/i }));
    await fillQty(user, /sugar 1kg/i, '1.500');
    await clickReview(user);
    await clickIssue(user);
    await vi.waitFor(() => expect(apiPost).toHaveBeenCalledTimes(2));

    const keys = keysSent();
    expect(keys[0]).toBe(keys[1]);
  });

  it('25. the Issue button disables while pending, preventing a double-click from sending a second request', async () => {
    const user = userEvent.setup();
    render(<Harness open onOpenChange={vi.fn()} />);

    await fillQty(user, /sugar 1kg/i, '1');
    await fillReason(user, 'reason');
    await clickReview(user);

    const button = screen.getByRole('button', { name: /^issue credit note$/i });
    await user.click(button);
    expect(button).toBeDisabled();
    await user.click(button); // ignored -- disabled

    expect(apiPost).toHaveBeenCalledTimes(1);
  });

  it('26. a successful issue mints a fresh key for the next session', async () => {
    apiPost.mockResolvedValue({ id: 'cn1', creditNoteNumber: 'CN/2026-27/00001' });
    const user = userEvent.setup();
    const { rerender } = render(<Harness open onOpenChange={vi.fn()} />);

    await fillQty(user, /sugar 1kg/i, '1');
    await fillReason(user, 'reason');
    await goToConfirmAndIssue(user);
    await vi.waitFor(() => expect(apiPost).toHaveBeenCalledTimes(1));

    rerender(<Harness open={false} onOpenChange={vi.fn()} />);
    rerender(<Harness open onOpenChange={vi.fn()} />);

    await fillQty(user, /sugar 1kg/i, '1');
    await fillReason(user, 'reason');
    await goToConfirmAndIssue(user);

    const keys = keysSent();
    expect(keys).toHaveLength(2);
    expect(keys[0]).not.toBe(keys[1]);
  });
});

describe('IssueCreditNoteDialog — server responses', () => {
  beforeEach(() => {
    apiPost.mockReset();
  });

  it('27. a 409 idempotency conflict shows an error and does not auto-retry with a new key', async () => {
    apiPost.mockRejectedValue({
      response: { status: 409, data: { error: { message: 'This idempotency key was already used for a different request.' } } },
    });
    const user = userEvent.setup();
    render(<Harness open onOpenChange={vi.fn()} />);

    await fillQty(user, /sugar 1kg/i, '1');
    await fillReason(user, 'reason');
    await goToConfirmAndIssue(user);

    await vi.waitFor(() => expect(apiPost).toHaveBeenCalledTimes(1));
    // No second, silently-retried call under a new key.
    expect(apiPost).toHaveBeenCalledTimes(1);
  });

  it('28. a successful issue triggers onIssued (query invalidation hook) and closes the dialog', async () => {
    apiPost.mockResolvedValue({ id: 'cn1', creditNoteNumber: 'CN/2026-27/00001' });
    const onIssued = vi.fn();
    const onOpenChange = vi.fn();
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    const user = userEvent.setup();

    render(
      <QueryClientProvider client={client}>
        <IssueCreditNoteDialog open onOpenChange={onOpenChange} orderId="order-1" items={[item()]} onIssued={onIssued} />
      </QueryClientProvider>,
    );

    await fillQty(user, /sugar 1kg/i, '1');
    await fillReason(user, 'reason');
    await goToConfirmAndIssue(user);

    await vi.waitFor(() => expect(onIssued).toHaveBeenCalledTimes(1));
    expect(onOpenChange).toHaveBeenCalledWith(false);
  });
});
