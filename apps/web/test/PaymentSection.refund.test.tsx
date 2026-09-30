import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { act, render, screen } from '@testing-library/react';
import * as React from 'react';
import { beforeEach, describe, expect, it, vi } from 'vitest';

/**
 * Order Detail — Payment summary card, refund register (2026-09-25).
 *
 * The card must never contradict the credit-note card on the same screen:
 * with a refund-aware backend it shows the authoritative outstanding (net of
 * issued credit notes and completed refunds) and any refund due, and only
 * offers "Add payment" while something is genuinely still owed. An older
 * backend (no `outstanding` field) keeps the original behaviour exactly.
 */

const apiGet = vi.fn();
vi.mock('@/lib/api', async () => {
  const actual = await vi.importActual<typeof import('@/lib/api')>('@/lib/api');

  return { ...actual, apiGet: (...args: unknown[]) => apiGet(...args), getAccessToken: () => 'test-token' };
});

const { PaymentSection } = await import('@/components/orders/PaymentSection');
const { useAuth } = await import('@/store/auth');

function adminUser() {
  return {
    id: 'u1', tenantId: 't1', name: 'Admin', email: 'admin@sfa.test', phone: null,
    role: 'SUPER_ADMIN' as const, status: 'ACTIVE' as const, avatarUrl: null,
    mustChangePassword: false, salesExecutiveId: null, retailerId: null,
  };
}

function renderCard(payload: Record<string, unknown>) {
  apiGet.mockImplementation((url: string) => {
    if (url === '/orders/o1/payments') {
      return Promise.resolve({ orderTotal: 1000, paymentStatus: 'PARTIAL', payments: [], ...payload });
    }

    return Promise.reject(new Error(`unexpected ${url}`));
  });
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });

  return render(
    <QueryClientProvider client={client}>
      <PaymentSection orderId="o1" orderStatus="DELIVERED" />
    </QueryClientProvider>,
  );
}

function balanceText(): string {
  return screen.getByText('Balance').parentElement?.textContent ?? '';
}

describe('PaymentSection — refund-register balances', () => {
  beforeEach(() => {
    apiGet.mockReset();
    act(() => { useAuth.setState({ user: adminUser(), status: 'authenticated' }); });
  });

  it('1. ₹1,000 invoice, ₹400 credit note, ₹800 paid: balance ₹0, refund due ₹200, no Add payment', async () => {
    renderCard({ received: 800, balance: 0, outstanding: 0, refundDue: 200 });
    expect(await screen.findByText('Refund due to retailer')).toBeInTheDocument();
    expect(screen.getByText('Refund due to retailer').parentElement?.textContent).toContain('200');
    expect(balanceText()).toContain('0.00');
    expect(screen.queryByRole('button', { name: /Add payment/ })).not.toBeInTheDocument();
  });

  it('2. after the ₹200 refund is recorded: balance ₹0, no refund due line', async () => {
    renderCard({ received: 800, balance: 0, outstanding: 0, refundDue: 0 });
    await screen.findByText('Balance');
    expect(screen.queryByText('Refund due to retailer')).not.toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /Add payment/ })).not.toBeInTheDocument();
  });

  it('3. ₹500 paid against the ₹600 net invoice: balance ₹100 and Add payment offered', async () => {
    renderCard({ received: 500, balance: 100, outstanding: 100, refundDue: 0 });
    expect(await screen.findByRole('button', { name: /Add payment/ })).toBeInTheDocument();
    expect(balanceText()).toContain('100.00');
    expect(balanceText()).not.toContain('500.00');
  });

  it('5. round-off order (invoice 999.80, order 1000.00): billed invoice shown, balance and Add-payment limit follow the server (999.80)', async () => {
    renderCard({ orderTotal: 1000, billingTotal: 999.8, invoiced: true, received: 0, balance: 999.8, outstanding: 999.8, refundDue: 0 });
    expect(await screen.findByText('Invoice amount (billed)')).toBeInTheDocument();
    expect(balanceText()).toContain('999.80');
    expect(screen.getByRole('button', { name: /Add payment/ })).toBeInTheDocument();
  });

  it('6. settlement status badges: REFUND DUE and CREDITED are shown as such, never as PAID', async () => {
    renderCard({ received: 800, balance: 0, outstanding: 0, refundDue: 200, paymentStatus: 'REFUND_DUE' });
    expect(await screen.findByText('REFUND DUE')).toBeInTheDocument();
    expect(screen.queryByText('PAID')).not.toBeInTheDocument();
  });

  it('7. a fully credited invoice with no payment shows CREDITED', async () => {
    renderCard({ received: 0, balance: 0, outstanding: 0, refundDue: 0, paymentStatus: 'CREDITED' });
    expect(await screen.findByText('CREDITED')).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /Add payment/ })).not.toBeInTheDocument();
  });

  it('8. an unknown status from an unexpected backend never crashes the card', async () => {
    renderCard({ received: 0, balance: 100, outstanding: 100, refundDue: 0, paymentStatus: 'SOMETHING_NEW' });
    expect(await screen.findByText('SOMETHING_NEW')).toBeInTheDocument();
  });

  it('4. older backend (no outstanding field): original gross balance and behaviour, unchanged', async () => {
    renderCard({ received: 800, balance: 200 });
    expect(await screen.findByRole('button', { name: /Add payment/ })).toBeInTheDocument();
    expect(balanceText()).toContain('200.00');
    expect(screen.queryByText('Refund due to retailer')).not.toBeInTheDocument();
  });
});
