import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { act, fireEvent, render, screen, waitFor } from '@testing-library/react';
import * as React from 'react';
import { MemoryRouter, Route, Routes, useLocation } from 'react-router-dom';
import { beforeEach, describe, expect, it, vi } from 'vitest';

/**
 * P22 — SADMS Help Assistant panel (guided help, no AI): visibility by role, button-first quick actions, minimal context,
 * live vs static labels, Back / Main menu / Start again, language switching, follow-up typing, retry, unsaved entries.
 */

const apiGet = vi.fn();
const apiPost = vi.fn();
const apiPatch = vi.fn();
vi.mock('@/lib/api', async () => {
  const actual = await vi.importActual<typeof import('@/lib/api')>('@/lib/api');
  return {
    ...actual,
    apiGet: (...a: unknown[]) => apiGet(...a),
    apiPost: (...a: unknown[]) => apiPost(...a),
    apiPatch: (...a: unknown[]) => apiPatch(...a),
  };
});
vi.mock('@/hooks/useRealtime', () => ({ useRealtime: () => ({ connected: false }) }));

const { AppShell } = await import('@/components/layout/AppShell');
const { useAuth } = await import('@/store/auth');
const { T } = await import('@/lib/assistantI18n');

const MENU = {
  en: [{ label: 'My pending orders', action: { intent: 'pending_orders', params: {} } }, { label: 'My retailer balances', action: { intent: 'retailer_balance', params: {} } }],
  hi: [{ label: 'मेरे लंबित ऑर्डर', action: { intent: 'pending_orders', params: {} } }],
  mr: [{ label: 'माझ्या प्रलंबित ऑर्डर', action: { intent: 'pending_orders', params: {} } }],
};

function user(role: string) {
  return { id: 'u1', tenantId: 't1', name: 'Test User', email: 't@sfa.test', phone: null, role: role as never, status: 'ACTIVE' as const,
    avatarUrl: null, mustChangePassword: false, salesExecutiveId: null, retailerId: null };
}

function Where() {
  return <div data-testid="where">{useLocation().pathname}</div>;
}

function setup(role: string, path = '/orders/11111111-2222-4333-8444-555555555555') {
  act(() => { useAuth.setState({ user: user(role), status: 'authenticated' }); });
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  return render(
    <QueryClientProvider client={client}>
      <MemoryRouter initialEntries={[path]}>
        <AppShell>
          <Routes>
            <Route path="*" element={<><input aria-label="page-field" defaultValue="" /><Where /></>} />
          </Routes>
        </AppShell>
      </MemoryRouter>
    </QueryClientProvider>,
  );
}

const reply = (over: Record<string, unknown> = {}) => ({
  conversationId: 'c1', language: 'en',
  message: { id: 'm1', role: 'assistant', text: '7 open orders for your shops.', live: true, failed: false, expect: null,
    sources: [{ kind: 'orders', label: 'Orders list (OPEN)', checkedAt: '2026-10-07 04:00:00' }], topics: [],
    options: [{ label: 'SO/2026-27/00007', action: { intent: 'order_detail', params: { orderRef: 'SO/2026-27/00007' } } }],
    actions: [{ route: '/orders', label: 'Orders' }], context: 'Order SO/2026-27/00001', ...over },
});

const open = () => fireEvent.click(screen.getByTestId('ask-sadms-open'));

describe('SADMS Help Assistant', () => {
  beforeEach(() => {
    apiGet.mockReset(); apiPost.mockReset(); apiPatch.mockReset();
    apiGet.mockImplementation((url: string, params?: { lang?: string }) => {
      if (url === '/assistant/bootstrap') {
        const l = (params?.lang ?? 'en') as 'en' | 'hi' | 'mr';
        return Promise.resolve({ enabled: true, language: null, menu: MENU[l], menuLanguage: l, maxInputChars: 300 });
      }
      return Promise.resolve(url === '/notifications' ? { items: [], unreadCount: 0 } : []);
    });
    apiPatch.mockResolvedValue({ language: 'hi' });
  });

  it.each(['SUPER_ADMIN', 'SALES_EXECUTIVE', 'DRIVER'])('offers the entry to %s', (role) => {
    setup(role);
    expect(screen.getByTestId('ask-sadms-open')).toBeInTheDocument();
  });

  it('Admin/SE phones use the bottom-bar entry (header one is desktop-only); drivers keep the header entry', () => {
    const se = setup('SALES_EXECUTIVE');
    expect(screen.getByTestId('ask-sadms-open')).toHaveClass('hidden');
    expect(screen.getByTestId('ask-sadms-open-bar')).toBeInTheDocument();
    se.unmount();
    setup('DRIVER');
    expect(screen.getByTestId('ask-sadms-open')).not.toHaveClass('hidden');
    expect(screen.queryByTestId('ask-sadms-open-bar')).not.toBeInTheDocument();
  });

  it('is not offered to retailers', () => {
    setup('RETAILER');
    expect(screen.queryByTestId('ask-sadms-open')).not.toBeInTheDocument();
  });

  it('describes itself honestly: guided help, no AI wording', async () => {
    setup('SALES_EXECUTIVE');
    open();
    const panel = await screen.findByTestId('ask-sadms-panel');
    expect(panel).toHaveTextContent('SADMS Help Assistant');
    expect(panel).toHaveTextContent(/guided help with live SADMS information/i);
    expect(panel.textContent).not.toMatch(/\bAI\b|demo/i);
  });

  it('keeps an unsaved page entry while opening and closing', async () => {
    setup('SALES_EXECUTIVE');
    fireEvent.change(screen.getByLabelText('page-field'), { target: { value: 'half typed order note' } });
    open();
    await screen.findByTestId('ask-sadms-panel');
    fireEvent.click(screen.getByTestId('ask-close'));
    expect(screen.queryByTestId('ask-sadms-panel')).not.toBeInTheDocument();
    expect(screen.getByLabelText('page-field')).toHaveValue('half typed order note');
  });

  it('quick action sends only the action, its label, language and route — never page form contents', async () => {
    apiPost.mockResolvedValue(reply());
    setup('SALES_EXECUTIVE');
    fireEvent.change(screen.getByLabelText('page-field'), { target: { value: 'SECRET-FORM-VALUE' } });
    open();
    fireEvent.click(await screen.findByTestId('ask-quick-pending_orders'));
    await screen.findByText('7 open orders for your shops.');
    const [url, body] = apiPost.mock.calls[0];
    expect(url).toBe('/assistant/ask');
    expect(body).toEqual({ conversationId: null, language: 'en', context: { route: '/orders/11111111-2222-4333-8444-555555555555' },
      action: { intent: 'pending_orders', params: {} }, label: 'My pending orders' });
    expect(JSON.stringify(body)).not.toContain('SECRET-FORM-VALUE');
  });

  it('live answers carry the live label and check time; static help says "Guided help" only', async () => {
    apiPost.mockResolvedValueOnce(reply());
    apiPost.mockResolvedValueOnce(reply({ text: 'Delivered → Partial Delivery…', live: false, sources: [], options: [], actions: [],
      topics: [{ id: 'partial_delivery', title: 'Partial delivery' }] }));
    setup('DRIVER', '/');
    open();
    fireEvent.click(await screen.findByTestId('ask-quick-pending_orders'));
    expect(await screen.findByTestId('ask-badge-live')).toHaveTextContent(T.en.liveBadge);
    expect(screen.getByTestId('ask-sources')).toHaveTextContent('Orders list (OPEN)');
    fireEvent.change(screen.getByTestId('ask-input'), { target: { value: 'partial delivery' } });
    fireEvent.click(screen.getByTestId('ask-send'));
    await screen.findByText('Delivered → Partial Delivery…');
    const statics = screen.getAllByTestId('ask-badge-static');
    expect(statics[statics.length - 1]).toHaveTextContent(T.en.staticBadge);
    expect(screen.getAllByTestId('ask-sources')).toHaveLength(1); // the static answer shows no "Checked" time
    expect(screen.getByTestId('ask-topics')).toHaveTextContent('Partial delivery');
  });

  it('record buttons, Back (re-checks the previous step), Main menu and Start again', async () => {
    apiPost.mockResolvedValue(reply());
    setup('SALES_EXECUTIVE', '/');
    open();
    fireEvent.click(await screen.findByTestId('ask-quick-pending_orders'));
    await screen.findByText('7 open orders for your shops.');
    fireEvent.click(screen.getAllByTestId('ask-option')[0]);
    await waitFor(() => expect(apiPost).toHaveBeenCalledTimes(2));
    expect(apiPost.mock.calls[1][1]).toMatchObject({ action: { intent: 'order_detail', params: { orderRef: 'SO/2026-27/00007' } }, conversationId: 'c1' });
    fireEvent.click(screen.getByTestId('ask-back'));
    await waitFor(() => expect(apiPost).toHaveBeenCalledTimes(3));
    expect(apiPost.mock.calls[2][1]).toMatchObject({ action: { intent: 'pending_orders' } });
    fireEvent.click(screen.getByTestId('ask-main-menu'));
    await waitFor(() => expect(apiPost).toHaveBeenCalledTimes(4));
    expect(apiPost.mock.calls[3][1]).toMatchObject({ action: { intent: 'menu' } });
    fireEvent.click(screen.getByTestId('ask-start-again'));
    expect(await screen.findByTestId('ask-quick-pending_orders')).toBeInTheDocument();
    expect(screen.queryByTestId('ask-answer')).not.toBeInTheDocument();
  });

  it('a typed reply to "type the shop name" carries the expected follow-up', async () => {
    apiPost.mockResolvedValueOnce(reply({ text: 'Choose a shop, or type its name or code:', live: false, sources: [], options: [], actions: [],
      expect: { intent: 'retailer_balance', param: 'retailer' } }));
    apiPost.mockResolvedValueOnce(reply());
    setup('SALES_EXECUTIVE', '/');
    open();
    fireEvent.click(await screen.findByTestId('ask-quick-retailer_balance'));
    await screen.findByText('Choose a shop, or type its name or code:');
    fireEvent.change(screen.getByTestId('ask-input'), { target: { value: 'Patil' } });
    fireEvent.click(screen.getByTestId('ask-send'));
    await waitFor(() => expect(apiPost).toHaveBeenCalledTimes(2));
    expect(apiPost.mock.calls[1][1]).toMatchObject({ message: 'Patil', expect: { intent: 'retailer_balance', param: 'retailer' } });
  });

  it('switching language keeps the conversation, saves the choice and relabels the quick actions', async () => {
    apiPost.mockResolvedValue(reply());
    setup('DRIVER', '/');
    open();
    fireEvent.click(await screen.findByTestId('ask-quick-pending_orders'));
    await screen.findByText('7 open orders for your shops.');
    fireEvent.click(screen.getByTestId('ask-lang-mr'));
    expect(apiPatch).toHaveBeenCalledWith('/assistant/preferences', { language: 'mr' });
    expect(screen.getByText('7 open orders for your shops.')).toBeInTheDocument();
    expect(screen.getByTestId('ask-input')).toHaveAttribute('placeholder', T.mr.placeholder);
    expect(screen.getByTestId('ask-main-menu')).toHaveTextContent(T.mr.mainMenu);
    fireEvent.click(screen.getByTestId('ask-start-again'));
    expect(await screen.findByText('माझ्या प्रलंबित ऑर्डर')).toBeInTheDocument();
    fireEvent.click(screen.getByTestId('ask-quick-pending_orders'));
    await waitFor(() => expect(apiPost.mock.calls[1][1]).toMatchObject({ language: 'mr' }));
  });

  it('a failed request says nothing was checked and offers retry of the same step', async () => {
    apiPost.mockRejectedValueOnce(new Error('Network down'));
    setup('SALES_EXECUTIVE', '/');
    open();
    fireEvent.change(await screen.findByTestId('ask-input'), { target: { value: 'pending orders' } });
    fireEvent.click(screen.getByTestId('ask-send'));
    expect(await screen.findByText(/Nothing was checked/)).toBeInTheDocument();
    apiPost.mockResolvedValueOnce(reply());
    fireEvent.click(screen.getByTestId('ask-retry'));
    await waitFor(() => expect(apiPost.mock.calls[1][1]).toMatchObject({ message: 'pending orders' }));
  });

  it('rejects an over-long question before sending', async () => {
    setup('SALES_EXECUTIVE', '/');
    open();
    fireEvent.change(await screen.findByTestId('ask-input'), { target: { value: 'x'.repeat(301) } });
    fireEvent.click(screen.getByTestId('ask-send'));
    expect(await screen.findByRole('alert')).toHaveTextContent('300');
    expect(apiPost).not.toHaveBeenCalled();
  });

  it('long amounts and instructions are shown in full (no truncation classes on answers)', async () => {
    const long = 'Reason: outstanding is ₹12,34,567.50, and ₹5,00,000.00 of it is covered by a pending driver cheque. ' + 'Step. '.repeat(40);
    apiPost.mockResolvedValue(reply({ text: long }));
    setup('SUPER_ADMIN', '/');
    open();
    fireEvent.click(await screen.findByTestId('ask-quick-pending_orders'));
    const answer = await screen.findByTestId('ask-answer');
    expect(answer).toHaveTextContent('₹12,34,567.50');
    expect(answer.querySelector('.truncate, .line-clamp-1, .line-clamp-2, .line-clamp-3')).toBeNull();
  });

  it('every interface string exists in English, Hindi and Marathi', () => {
    for (const l of ['hi', 'mr'] as const) {
      for (const [key, v] of Object.entries(T[l])) {
        if (typeof v === 'string' && key !== 'title') expect(v, `${l}.${key}`).not.toBe((T.en as Record<string, unknown>)[key]);
      }
    }
  });
});
