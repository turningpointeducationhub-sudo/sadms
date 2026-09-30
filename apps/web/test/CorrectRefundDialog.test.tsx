import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import * as React from 'react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import type { RefundEntry } from '@/types/refund';

/** 2026-09-25 refund register — CorrectRefundDialog: the narrow, audited correction mechanism. */

const apiPost = vi.fn();
vi.mock('@/lib/api', async () => {
  const actual = await vi.importActual<typeof import('@/lib/api')>('@/lib/api');

  return { ...actual, apiPost: (...args: unknown[]) => apiPost(...args) };
});

const { CorrectRefundDialog } = await import('@/components/orders/CorrectRefundDialog');

function refund(overrides: Partial<RefundEntry> = {}): RefundEntry {
  return {
    id: 'rf1', tenantId: 't1', orderId: 'order-1', retailerId: 'r1', creditNoteId: 'cn1', creditNoteNumber: 'CN/2026-27/00001',
    amount: 150, payoutDate: '2026-09-20', method: 'CASH', reference: 'CV-0001', notes: null,
    recordedBy: { id: 'u1', name: 'Admin' }, recordedAt: '2026-09-20T10:00:00Z', idempotencyKey: 'key1',
    correctedAt: null, correctedBy: null, correctionReason: null, supersedesRefundId: null,
    createdAt: '2026-09-20T10:00:00Z', status: 'active',
    ...overrides,
  };
}

function Harness(props: { open: boolean; onOpenChange: (open: boolean) => void; refund: RefundEntry | null; refundDue?: number }) {
  const client = React.useMemo(() => new QueryClient({ defaultOptions: { queries: { retry: false } } }), []);

  return (
    <QueryClientProvider client={client}>
      <CorrectRefundDialog
        open={props.open}
        onOpenChange={props.onOpenChange}
        orderId="order-1"
        refund={props.refund}
        refundDue={props.refundDue ?? 0}
        onCorrected={vi.fn()}
      />
    </QueryClientProvider>
  );
}

function lastBody(): { correctionReason: string; replacement: { amount: number; method: string; reference?: string; creditNoteId?: string } | null } {
  return apiPost.mock.calls.at(-1)![1] as never;
}

async function fillReason(user: ReturnType<typeof userEvent.setup>, value: string) {
  await user.type(screen.getByLabelText(/reason for correction/i), value);
}

describe('CorrectRefundDialog (2026-09-25 refund register)', () => {
  beforeEach(() => {
    apiPost.mockReset();
    apiPost.mockImplementation(() => new Promise(() => {}));
  });

  it('1. Save is disabled with no reason entered', async () => {
    render(<Harness open onOpenChange={vi.fn()} refund={refund()} />);
    expect(screen.getByRole('button', { name: /void entry/i })).toBeDisabled();
  });

  it('2. void-only: a reason alone enables Save and submits with replacement=null', async () => {
    const user = userEvent.setup();
    render(<Harness open onOpenChange={vi.fn()} refund={refund()} />);

    await fillReason(user, 'Recorded by mistake');
    await user.click(screen.getByRole('button', { name: /void entry/i }));

    expect(apiPost).toHaveBeenCalledTimes(1);
    const body = lastBody();
    expect(body.correctionReason).toBe('Recorded by mistake');
    expect(body.replacement).toBeUndefined();
  });

  it('3. checking "record the correct payout" reveals the replacement fields and the button label changes', async () => {
    const user = userEvent.setup();
    render(<Harness open onOpenChange={vi.fn()} refund={refund({ amount: 150 })} refundDue={50} />);

    await user.click(screen.getByRole('checkbox'));

    expect(screen.getByLabelText(/correct amount/i)).toBeInTheDocument();
    expect(screen.getByRole('button', { name: /save correction/i })).toBeInTheDocument();
  });

  it('4. the replacement amount cap is refundDue + the original row\'s own amount (150 due-back once corrected + 50 currently due = 200)', async () => {
    const user = userEvent.setup();
    render(<Harness open onOpenChange={vi.fn()} refund={refund({ amount: 150 })} refundDue={50} />);

    await user.click(screen.getByRole('checkbox'));
    expect(screen.getByLabelText(/correct amount/i)).toHaveAttribute('max', '200');
  });

  it('5. with-replacement submission carries the correct amount, method and reference', async () => {
    const user = userEvent.setup();
    render(<Harness open onOpenChange={vi.fn()} refund={refund({ amount: 150 })} refundDue={50} />);

    await fillReason(user, 'Typed the wrong amount');
    await user.click(screen.getByRole('checkbox'));
    const amountInput = screen.getByLabelText(/correct amount/i);
    await user.clear(amountInput);
    await user.type(amountInput, '180');

    await user.click(screen.getByRole('button', { name: /save correction/i }));

    expect(apiPost).toHaveBeenCalledTimes(1);
    const body = lastBody();
    expect(body.replacement).not.toBeNull();
    expect(body.replacement!.amount).toBe(180);
    expect(body.replacement!.creditNoteId).toBe('cn1');
    expect(body.replacement!.reference).toBe('CV-0001'); // the SAME payout's reference, pre-filled — never invented
  });

  it('6. a replacement without any payout reference is refused', async () => {
    const user = userEvent.setup();
    render(<Harness open onOpenChange={vi.fn()} refund={refund({ amount: 150 })} refundDue={50} />);

    await fillReason(user, 'Wrong method recorded');
    await user.click(screen.getByRole('checkbox'));
    await user.selectOptions(screen.getByLabelText(/method/i), 'BANK_TRANSFER');
    const amountInput = screen.getByLabelText(/correct amount/i);
    await user.clear(amountInput);
    await user.type(amountInput, '150');
    await user.clear(screen.getByLabelText(/transaction reference/i));

    expect(screen.getByRole('button', { name: /save correction/i })).toBeDisabled();
  });

  it('7. renders nothing when refund is null (dialog closed with no selection)', () => {
    const { container } = render(<Harness open={false} onOpenChange={vi.fn()} refund={null} />);
    expect(container.textContent).toBe('');
  });

  it('8. posts to the correct refund-specific URL', async () => {
    const user = userEvent.setup();
    render(<Harness open onOpenChange={vi.fn()} refund={refund({ id: 'rf-xyz' })} />);

    await fillReason(user, 'Mistake');
    await user.click(screen.getByRole('button', { name: /void entry/i }));

    expect(apiPost).toHaveBeenCalledWith('/orders/order-1/refunds/rf-xyz/correct', expect.anything());
  });
});
