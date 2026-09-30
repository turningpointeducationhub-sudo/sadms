import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import * as React from 'react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import type { CreditNoteHistoryEntry } from '@/types/creditNote';

/**
 * 2026-09-25 refund register — RecordRefundDialog.
 *
 * Idempotency-key assertions mirror IssueCreditNoteDialog.test.tsx's own
 * established technique exactly: mock apiPost, capture the
 * `idempotencyKey` field of each call, assert on stability/change.
 */

const apiPost = vi.fn();
vi.mock('@/lib/api', async () => {
  const actual = await vi.importActual<typeof import('@/lib/api')>('@/lib/api');

  return { ...actual, apiPost: (...args: unknown[]) => apiPost(...args) };
});

const { RecordRefundDialog } = await import('@/components/orders/RecordRefundDialog');

function creditNote(overrides: Partial<CreditNoteHistoryEntry> = {}): CreditNoteHistoryEntry {
  return {
    id: 'cn1', creditNoteNumber: 'CN/2026-27/00001', status: 'ISSUED', reason: 'Permanent shortfall',
    isInterState: false, placeOfSupply: 'MH', subtotal: 400, discountAmount: 0, taxableAmount: 400,
    cgstAmount: 0, sgstAmount: 0, igstAmount: 0, cessAmount: 0, roundOff: 0, totalAmount: 400,
    createdByUserName: 'Admin', createdAt: '2026-09-05T10:00:00Z', finalizedAt: '2026-09-05T10:00:00Z', items: [],
    ...overrides,
  };
}

function Harness(props: { open: boolean; onOpenChange: (open: boolean) => void; refundDue?: number; issuedCreditNotes?: CreditNoteHistoryEntry[] }) {
  const client = React.useMemo(() => new QueryClient({ defaultOptions: { queries: { retry: false } } }), []);

  return (
    <QueryClientProvider client={client}>
      <RecordRefundDialog
        open={props.open}
        onOpenChange={props.onOpenChange}
        orderId="order-1"
        refundDue={props.refundDue ?? 200}
        issuedCreditNotes={props.issuedCreditNotes ?? [creditNote()]}
        onRecorded={vi.fn()}
      />
    </QueryClientProvider>
  );
}

function lastBody(): { amount: number; payoutDate: string; method: string; reference?: string; notes?: string; creditNoteId?: string; idempotencyKey: string } {
  return apiPost.mock.calls.at(-1)![1] as never;
}

function keysSent(): string[] {
  return apiPost.mock.calls.map((call) => (call[1] as { idempotencyKey: string }).idempotencyKey);
}

async function fillAmount(user: ReturnType<typeof userEvent.setup>, value: string) {
  const input = screen.getByLabelText(/amount/i);
  await user.clear(input);
  await user.type(input, value);
  // Every payout carries its own reference (2026-09-26); tests about other fields supply a voucher once.
  const reference = screen.getByLabelText(/voucher number|transaction reference/i) as HTMLInputElement;
  if (reference.value === '') {
    await user.type(reference, 'CV-0001');
  }
}

async function clickSave(user: ReturnType<typeof userEvent.setup>) {
  await user.click(screen.getByRole('button', { name: /save refund record/i }));
}

describe('RecordRefundDialog (2026-09-25 refund register)', () => {
  beforeEach(() => {
    apiPost.mockReset();
    apiPost.mockImplementation(() => new Promise(() => {}));
  });

  it('1. opens and shows the refund-due amount and CASH as the default method', async () => {
    render(<Harness open onOpenChange={vi.fn()} refundDue={200} />);
    expect(screen.getByText(/refund due/i)).toBeInTheDocument();
    expect(screen.getByLabelText(/method/i)).toHaveValue('CASH');
  });

  it('2. Save is disabled with no amount entered', async () => {
    render(<Harness open onOpenChange={vi.fn()} />);
    expect(screen.getByRole('button', { name: /save refund record/i })).toBeDisabled();
  });

  it('3. an amount exceeding refundDue disables Save and shows an error', async () => {
    const user = userEvent.setup();
    render(<Harness open onOpenChange={vi.fn()} refundDue={200} />);

    await fillAmount(user, '250');

    expect(screen.getByText(/cannot exceed the refund due/i)).toBeInTheDocument();
    expect(screen.getByRole('button', { name: /save refund record/i })).toBeDisabled();
  });

  it('4. a zero amount disables Save', async () => {
    const user = userEvent.setup();
    render(<Harness open onOpenChange={vi.fn()} refundDue={200} />);

    await fillAmount(user, '0');

    expect(screen.getByRole('button', { name: /save refund record/i })).toBeDisabled();
  });

  it('5. CASH requires the cash-voucher number: Save stays disabled without one; with one it submits it', async () => {
    const user = userEvent.setup();
    render(<Harness open onOpenChange={vi.fn()} refundDue={200} />);

    const amount = screen.getByLabelText(/amount/i);
    await user.type(amount, '100');
    expect(screen.getByRole('button', { name: /save refund record/i })).toBeDisabled();
    await user.type(screen.getByLabelText(/cash-voucher number/i), '   ');
    expect(screen.getByRole('button', { name: /save refund record/i })).toBeDisabled();

    await user.clear(screen.getByLabelText(/cash-voucher number/i));
    await user.type(screen.getByLabelText(/cash-voucher number/i), 'cv-0042');
    await clickSave(user);

    expect(apiPost).toHaveBeenCalledTimes(1);
    const body = lastBody();
    expect(body.amount).toBe(100);
    expect(body.method).toBe('CASH');
    expect(body.reference).toBe('cv-0042');
  });

  it('6. BANK_TRANSFER without a reference disables Save; with one, it submits', async () => {
    const user = userEvent.setup();
    render(<Harness open onOpenChange={vi.fn()} refundDue={200} />);

    await user.type(screen.getByLabelText(/amount/i), '100');
    await user.selectOptions(screen.getByLabelText(/method/i), 'BANK_TRANSFER');

    expect(screen.getByRole('button', { name: /save refund record/i })).toBeDisabled();

    await user.type(screen.getByLabelText(/bank transaction reference/i), 'UTR123456');
    await clickSave(user);

    expect(apiPost).toHaveBeenCalledTimes(1);
    expect(lastBody().reference).toBe('UTR123456');
  });

  it('7. a single issued credit note needs no picker; the field is absent', async () => {
    render(<Harness open onOpenChange={vi.fn()} issuedCreditNotes={[creditNote()]} />);
    expect(screen.queryByLabelText(/which credit note/i)).not.toBeInTheDocument();
  });

  it('8. more than one issued credit note requires an explicit choice before Save is enabled', async () => {
    const user = userEvent.setup();
    const notes = [creditNote({ id: 'cn1', creditNoteNumber: 'CN/2026-27/00001' }), creditNote({ id: 'cn2', creditNoteNumber: 'CN/2026-27/00002' })];
    render(<Harness open onOpenChange={vi.fn()} issuedCreditNotes={notes} />);

    await fillAmount(user, '100');
    expect(screen.getByRole('button', { name: /save refund record/i })).toBeDisabled();

    await user.selectOptions(screen.getByLabelText(/which credit note/i), 'cn2');
    await clickSave(user);

    expect(lastBody().creditNoteId).toBe('cn2');
  });

  it('9. idempotency key stays the same across an unchanged retry (manual retry after a failure)', async () => {
    // The Save button disables while a request is in flight -- a genuine
    // second SEND only happens once the first has settled, e.g. a manual
    // retry after a failed attempt. Mirrors AddPaymentDialog.test.tsx's
    // own established technique exactly.
    apiPost.mockRejectedValue(new Error('network error'));
    const user = userEvent.setup();
    render(<Harness open onOpenChange={vi.fn()} refundDue={200} />);

    await fillAmount(user, '100');
    await clickSave(user);
    await vi.waitFor(() => expect(apiPost).toHaveBeenCalledTimes(1));

    await clickSave(user);
    await vi.waitFor(() => expect(apiPost).toHaveBeenCalledTimes(2));

    const keys = keysSent();
    expect(keys[0]).toBe(keys[1]);
  });

  it('10. idempotency key changes once the amount changes before the next click', async () => {
    apiPost.mockRejectedValue(new Error('network error'));
    const user = userEvent.setup();
    render(<Harness open onOpenChange={vi.fn()} refundDue={200} />);

    await fillAmount(user, '100');
    await clickSave(user);
    await vi.waitFor(() => expect(apiPost).toHaveBeenCalledTimes(1));

    await fillAmount(user, '150');
    await clickSave(user);
    await vi.waitFor(() => expect(apiPost).toHaveBeenCalledTimes(2));

    const keys = keysSent();
    expect(keys[0]).not.toBe(keys[1]);
  });

  it('11. reopening the dialog resets the form and issues a fresh idempotency key', async () => {
    const user = userEvent.setup();
    const onOpenChange = vi.fn();
    const { rerender } = render(<Harness open onOpenChange={onOpenChange} refundDue={200} />);

    await fillAmount(user, '100');
    await clickSave(user);
    const firstKey = keysSent()[0];

    rerender(
      <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
        <RecordRefundDialog open={false} onOpenChange={onOpenChange} orderId="order-1" refundDue={200} issuedCreditNotes={[creditNote()]} onRecorded={vi.fn()} />
      </QueryClientProvider>,
    );
    rerender(<Harness open onOpenChange={onOpenChange} refundDue={200} />);

    expect(screen.getByLabelText(/amount/i)).toHaveValue(null);

    await fillAmount(user, '100');
    await clickSave(user);
    const secondKey = keysSent().at(-1);

    expect(secondKey).not.toBe(firstKey);
  });

  it('12. the future-dated payout-date input cannot exceed today (max attribute)', async () => {
    render(<Harness open onOpenChange={vi.fn()} />);
    const today = new Date().toLocaleDateString('en-CA');
    expect(screen.getByLabelText(/payout date/i)).toHaveAttribute('max', today);
  });

  it('13. notes are optional and omitted (as undefined, not an empty string) when blank', async () => {
    const user = userEvent.setup();
    render(<Harness open onOpenChange={vi.fn()} refundDue={200} />);

    await fillAmount(user, '100');
    await clickSave(user);

    expect(lastBody().notes).toBeUndefined();
  });
});
