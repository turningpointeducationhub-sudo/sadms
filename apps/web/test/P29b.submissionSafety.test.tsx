import { QueryClient, QueryClientProvider, useMutation } from '@tanstack/react-query';
import { act, fireEvent, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { AxiosError, AxiosHeaders } from 'axios';
import * as React from 'react';
import { MemoryRouter } from 'react-router-dom';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

/**
 * P29b — mobile save safety (2026-10-23, Sales Executive field report: "try again" on Add retailer / Create order,
 * language changing on the phone).
 *
 * Reproduced locally: on a page translated by the browser (Chrome rewrites every text node into <font> wrappers), the
 * moment a save button switches to its saving state React fails, and the top-level ErrorBoundary replaces the screen
 * with "…try again" — AFTER the save request has already been sent. So "try again" could follow a save that worked,
 * and a second tap placed a second order. These tests pin the fix: a submission key reused for a repeat of the same
 * submission (server answers with the saved record), honest messages for an uncertain outcome, a boundary that no
 * longer claims "Your data is safe" and names translation when it is on. index.html does not block translation (owner,
 * 2026-10-23: Hindi/Marathi users rely on it until SADMS has its own Hindi/Marathi screens).
 */

const apiGet = vi.fn();
const apiList = vi.fn();
const apiPost = vi.fn();
const navigate = vi.fn();
const toastSuccess = vi.fn();
const toastError = vi.fn();

vi.mock('@/lib/api', async () => {
  const actual = await vi.importActual<typeof import('@/lib/api')>('@/lib/api');
  return {
    ...actual,
    apiGet: (...args: unknown[]) => apiGet(...args),
    apiList: (...args: unknown[]) => apiList(...args),
    apiPost: (...args: unknown[]) => apiPost(...args),
  };
});
vi.mock('react-router-dom', async () => {
  const actual = await vi.importActual<typeof import('react-router-dom')>('react-router-dom');
  return { ...actual, useNavigate: () => navigate };
});
vi.mock('sonner', async () => {
  const actual = await vi.importActual<typeof import('sonner')>('sonner');
  return { ...actual, toast: Object.assign(vi.fn(), { success: (m: string) => toastSuccess(m), error: (m: string) => toastError(m) }) };
});

const { StaleSubmissionError, clearSubmissionKey, retailerFingerprint, startNewSubmission, submissionKeyFor } = await import('@/lib/submissionKey');
const { noteCapabilities, resetSubmissionKeySupport, submitErrorMessage } = await import('@/lib/api');
const { ErrorBoundary, pageIsTranslated } = await import('@/components/ErrorBoundary');
const { Button } = await import('@/components/ui');
const { NewOrderPage } = await import('@/pages/NewOrderPage');
const { useAuth } = await import('@/store/auth');

const UUID = /^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/;

function axiosError(opts: { status?: number; code?: string; payload?: unknown }): AxiosError {
  const config = { headers: new AxiosHeaders() };
  const response = opts.status === undefined ? undefined
    : { status: opts.status, statusText: '', headers: {}, config, data: opts.payload ?? {} };
  return new AxiosError('failed', opts.code, config, {}, response as never);
}

/** What Chrome page translation does to the DOM: every text node replaced by <font><font>translation</font></font>. */
function translatePage(root: Node): void {
  const walker = document.createTreeWalker(root, NodeFilter.SHOW_TEXT);
  const texts: Text[] = [];
  while (walker.nextNode()) texts.push(walker.currentNode as Text);
  for (const text of texts) {
    if (!text.nodeValue?.trim()) continue;
    const outer = document.createElement('font');
    outer.appendChild(document.createElement('font')).textContent = `[mr] ${text.nodeValue}`;
    text.parentNode?.replaceChild(outer, text);
  }
  document.documentElement.classList.add('translated-ltr');
  document.documentElement.lang = 'mr';
}

beforeEach(() => {
  window.sessionStorage.clear();
  resetSubmissionKeySupport();
  noteCapabilities({ 'x-sadms-submission-keys': '1' }); // a P29b server (each test that needs otherwise resets it)
  [apiGet, apiList, apiPost, navigate, toastSuccess, toastError].forEach((m) => m.mockReset());
});
afterEach(() => {
  document.documentElement.classList.remove('translated-ltr');
  document.documentElement.lang = 'en';
});

describe('submission keys (lib/submissionKey)', () => {
  it('K1. the same submission keeps its key until confirmed; a confirmed one gets a new key; a different one a different key', () => {
    const a = submissionKeyFor('order', 'fp-1', 'o1');
    expect(a).toMatch(UUID);
    expect(submissionKeyFor('order', 'fp-1', 'o1')).toBe(a);
    expect(submissionKeyFor('order', 'fp-2', 'o1')).not.toBe(a);
    expect(submissionKeyFor('retailer', 'fp-1', 'o1')).not.toBe(a);
    clearSubmissionKey('order', 'fp-1', 'o1');
    expect(submissionKeyFor('order', 'fp-1', 'o1')).not.toBe(a);
  });

  it('K1b. (P30) keys belong to one company and person; an ordinary retry keeps the SAME key (expiry moved forward); an expired one throws on every try until startNewSubmission', () => {
    const a = submissionKeyFor('retailer', 'fp-own', 't1:u1');
    expect(submissionKeyFor('retailer', 'fp-own', 't2:u1')).not.toBe(a);
    expect(submissionKeyFor('retailer', 'fp-own', 't1:u2')).not.toBe(a);
    const realNow = Date.now;
    const start = realNow();
    try {
      Date.now = () => start + 5 * 60 * 60 * 1000;
      expect(submissionKeyFor('retailer', 'fp-own', 't1:u1')).toBe(a); // same key; its expiry now counts from here
      Date.now = () => start + 10 * 60 * 60 * 1000; // 5 h after that last use: still held
      expect(submissionKeyFor('retailer', 'fp-own', 't1:u1')).toBe(a);
      Date.now = () => start + 17 * 60 * 60 * 1000; // 7 h after the last use
      expect(() => submissionKeyFor('retailer', 'fp-own', 't1:u1')).toThrow(StaleSubmissionError);
      expect(() => submissionKeyFor('retailer', 'fp-own', 't1:u1')).toThrow(StaleSubmissionError); // a repeat is not a confirmation
      const b = startNewSubmission('retailer', 'fp-own', 't1:u1');
      expect(b).toMatch(UUID);
      expect(b).not.toBe(a);
      expect(submissionKeyFor('retailer', 'fp-own', 't1:u1')).toBe(b);
    } finally {
      Date.now = realNow;
    }
  });

  it('K2. the key survives a page reload (kept in sessionStorage), and works when storage is blocked', () => {
    const a = submissionKeyFor('order', 'fp-r', 'o1');
    expect(window.sessionStorage.getItem('sadms-submission-keys')).toContain(a);
    const spy = vi.spyOn(Storage.prototype, 'getItem').mockImplementation(() => { throw new Error('blocked'); });
    const set = vi.spyOn(Storage.prototype, 'setItem').mockImplementation(() => { throw new Error('blocked'); });
    const b = submissionKeyFor('order', 'fp-blocked', 'o1');
    expect(submissionKeyFor('order', 'fp-blocked', 'o1')).toBe(b);
    spy.mockRestore();
    set.mockRestore();
  });

  it('K3. retailer fingerprint: same shop re-typed with other case/spacing = same; photo and GPS ignored; phone or beat change = different', () => {
    const base = retailerFingerprint({ shopName: 'Sample Mart', phone: '98765', routeId: 'b1', imageUrl: '/a.jpg', address: { latitude: 1 } });
    expect(retailerFingerprint({ shopName: '  sample   MART ', phone: '98765', routeId: 'b1', imageUrl: '/b.jpg', address: { latitude: 2 } })).toBe(base);
    expect(retailerFingerprint({ shopName: 'Sample Mart', phone: '11111', routeId: 'b1' })).not.toBe(base);
    expect(retailerFingerprint({ shopName: 'Sample Mart', phone: '98765', routeId: 'b2' })).not.toBe(base);
  });
});

describe('submitErrorMessage — tells the kinds of failure apart', () => {
  // P30 wording: no absolute promise — check the list first; a repeat that reached SADMS is answered with the saved record
  const uncertain = /we do not know if this was saved\. Check the list first\..*tap "Place order" again.*instead of adding another/;

  it('M1. no connection / timeout / server error: outcome uncertain, retry is safe — each names its cause', () => {
    expect(submitErrorMessage(axiosError({}), 'Place order', 'Orders')).toMatch(/^Cannot connect to SADMS/);
    expect(submitErrorMessage(axiosError({ code: 'ECONNABORTED' }), 'Place order', 'Orders')).toMatch(/^The server took too long to answer/);
    expect(submitErrorMessage(axiosError({ status: 502 }), 'Place order', 'Orders')).toMatch(/^The server had a problem/);
    for (const e of [axiosError({}), axiosError({ code: 'ECONNABORTED' }), axiosError({ status: 500 })]) {
      expect(submitErrorMessage(e, 'Place order', 'Orders')).toMatch(uncertain);
    }
  });

  it('M2. session expired, not permitted, validation, stock: the server\'s own words, no "maybe saved"', () => {
    const cases: Array<[number, string]> = [
      [401, 'Your session has expired. Please sign in again.'],
      [403, 'That shop is not assigned to you. Ask the office to reassign it before ordering.'],
      [422, 'Add at least one product to the order.'],
      [409, 'This order form was already used for a different order. Check Order History first — the earlier order may already be saved. If it is not there, reload the page and enter the order again.'],
    ];
    for (const [status, message] of cases) {
      expect(submitErrorMessage(axiosError({ status, payload: { error: { code: 'X', message } } }), 'Place order', 'Orders')).toBe(message);
    }
  });

  it('M3. a server that has NOT confirmed submission keys (older server, e.g. after a rollback): never claims "safe to tap again"', () => {
    resetSubmissionKeySupport();
    for (const e of [axiosError({}), axiosError({ code: 'ECONNABORTED' }), axiosError({ status: 500 })]) {
      const m = submitErrorMessage(e, 'Place order', 'Orders');
      expect(m).toMatch(/we do not know if this was saved\. Check the Orders list before entering it again\.$/);
      expect(m).not.toMatch(/again when|instead of adding/);
    }
    noteCapabilities({ get: (k: string) => (k === 'x-sadms-submission-keys' ? '1' : undefined) }); // AxiosHeaders shape
    expect(submitErrorMessage(axiosError({}), 'Place order', 'Orders')).toMatch(/instead of adding another/);
  });
});

describe('ErrorBoundary on a translated page (the reproduced field failure)', () => {
  function OrderLike() {
    const place = useMutation({ mutationFn: () => apiPost('/orders', {}) });
    return <Button onClick={() => place.mutate()} loading={place.isPending}>Place order</Button>;
  }

  // P30: the save button no longer inserts a node when it starts saving, so the reproduced crash does not happen.
  it('B1. P30: translated page + tap: the request IS sent once and the screen does NOT fail', async () => {
    apiPost.mockReturnValue(new Promise(() => undefined)); // slow mobile network: no answer yet
    const errors = vi.spyOn(console, 'error').mockImplementation(() => undefined);
    const view = render(<QueryClientProvider client={new QueryClient()}><ErrorBoundary><OrderLike /></ErrorBoundary></QueryClientProvider>);
    translatePage(view.container);
    await act(async () => { fireEvent.click(view.container.querySelector('button')!); });
    await act(async () => { await new Promise((r) => setTimeout(r, 30)); });

    expect(apiPost).toHaveBeenCalledTimes(1);
    expect(view.container).not.toHaveTextContent('Something went wrong');
    errors.mockRestore();
  });

  it('B1b. if a screen still fails while translated: says it may already be saved, that the browser is translating, and offers SADMS\'s own language (works before sign-in)', () => {
    function Broken(): JSX.Element { throw new Error('render failure'); }
    document.documentElement.classList.add('translated-ltr');
    const errors = vi.spyOn(console, 'error').mockImplementation(() => undefined);
    const view = render(<ErrorBoundary><Broken /></ErrorBoundary>);
    expect(view.container).toHaveTextContent('Something went wrong');
    expect(view.container).toHaveTextContent('it may already be saved — check the list before entering it again');
    expect(view.container).not.toHaveTextContent('Your data is safe');
    expect(screen.getByTestId('error-translated')).toHaveTextContent('Your browser is translating this page');
    expect(screen.getByRole('radio', { name: 'हिंदी' })).toBeInTheDocument();
    errors.mockRestore();
  });

  it('B2. pageIsTranslated(): false on the normal English page, true when Chrome marks it', () => {
    expect(pageIsTranslated()).toBe(false);
    document.documentElement.classList.add('translated-ltr');
    expect(pageIsTranslated()).toBe(true);
  });

  // P30: SADMS now has its own हिंदी / मराठी, so the page asks browsers not to translate it (owner, 2026-10-23).
  it('B3. P30: index.html asks browsers not to translate SADMS (P29b left translation alone)', async () => {
    const fs = await import('node:fs');
    const path = await import('node:path');
    const html = fs.readFileSync(path.resolve(__dirname, '../index.html'), 'utf8');
    expect(html).toMatch(/<html lang="en" class="h-full" translate="no">/);
    expect(html).toContain('<meta name="google" content="notranslate" />');
  });
});

describe('NewOrderPage — Place Order sends a submission key; a repeat of the same order reuses it', () => {
  const PRODUCT = {
    id: 'p1', sku: 'KA', name: 'Khobara Anjeer', imageUrl: null, retailerPrice: 390, mrp: 400, weightKg: 1, volumeLtr: 0,
    stockQty: 100, minOrderQty: 1, isTaxInclusive: true, packSize: 1, bagSizeKg: null, bagSizePieces: null,
    unit: { code: 'PCS' }, taxRate: { rate: 0 },
  };

  function setup() {
    useAuth.setState({
      status: 'authenticated',
      user: { id: 'u1', tenantId: 't1', name: 'Exec', email: 'e@x.test', phone: null, role: 'SALES_EXECUTIVE',
        status: 'ACTIVE', avatarUrl: null, mustChangePassword: false, salesExecutiveId: 'se1' } as never,
    });
    apiList.mockResolvedValue({ data: [PRODUCT], meta: { page: 1, perPage: 25, total: 1, totalPages: 1, hasNext: false, hasPrevious: false } });
    apiGet.mockImplementation((url: string) => {
      if (url === '/retailers/options') return Promise.resolve([{ id: 'r1', label: 'Shop One', sublabel: 'SHOP1' }]);
      if (url.startsWith('/retailers/')) return Promise.resolve({ id: 'r1', shopName: 'Shop One', code: 'SHOP1', creditLimit: 0, addresses: [] });
      return Promise.resolve({});
    });
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    return render(<QueryClientProvider client={client}><MemoryRouter><NewOrderPage /></MemoryRouter></QueryClientProvider>);
  }

  async function toReview() {
    const user = userEvent.setup();
    await user.click(await screen.findByRole('button', { name: /Shop One/ }));
    await waitFor(() => expect(screen.getByRole('button', { name: 'Take Order' })).toBeEnabled());
    await user.click(screen.getByRole('button', { name: 'Take Order' }));
    await user.click(await screen.findByRole('button', { name: /Add$/ }));
    await user.click(screen.getByRole('button', { name: 'Review Order' }));
    return user;
  }

  it('N1. lost answer → message says "not certain… tap again"; the retry carries the SAME key; a replayed answer says it was not placed twice', async () => {
    setup();
    const user = await toReview();
    apiPost.mockRejectedValueOnce(axiosError({ code: 'ECONNABORTED' }));
    await user.click(screen.getByRole('button', { name: 'Place Order' }));
    await waitFor(() => expect(toastError).toHaveBeenCalled());
    // P30: the message quotes the button's own label ("Place Order", or its हिंदी / मराठी form)
    expect(toastError.mock.calls[0][0]).toMatch(/took too long.*we do not know if this was saved.*Place Order/);

    apiPost.mockResolvedValueOnce({ id: 'o1', orderNumber: 'SO/2026-27/09999', replayed: true });
    await user.click(screen.getByRole('button', { name: 'Place Order' }));
    await waitFor(() => expect(navigate).toHaveBeenCalledWith('/orders/o1'));

    const [first, second] = apiPost.mock.calls.map((c) => c[1] as { submissionKey: string; retailerId: string });
    expect(first.submissionKey).toMatch(UUID);
    expect(second.submissionKey).toBe(first.submissionKey);
    expect(first.retailerId).toBe('r1');
    expect(toastSuccess).toHaveBeenCalledWith('Order SO/2026-27/09999 was already placed by your earlier tap — it has not been placed twice.');
    // confirmed → forgotten: the next identical order is a new submission
    expect(submissionKeyFor('order', JSON.stringify(['r1', null, [['p1', '1']]]), 't1:u1')).not.toBe(first.submissionKey);
  });

  it('N2. the same order entered again after a reload (new page, same session) carries the key of the unconfirmed attempt', async () => {
    const first = setup();
    let user = await toReview();
    apiPost.mockRejectedValueOnce(axiosError({}));
    await user.click(screen.getByRole('button', { name: 'Place Order' }));
    await waitFor(() => expect(toastError).toHaveBeenCalled());
    first.unmount();

    setup(); // the page loads again; P30: the unconfirmed order is offered back at Review (nothing sent by itself)
    expect(await screen.findByTestId('order-draft-notice')).toBeInTheDocument();
    expect(apiPost).toHaveBeenCalledTimes(1);
    user = userEvent.setup();
    apiPost.mockResolvedValueOnce({ id: 'o2', orderNumber: 'SO/2026-27/10000', replayed: false });
    await user.click(screen.getByRole('button', { name: 'Place Order' }));
    await waitFor(() => expect(navigate).toHaveBeenCalledWith('/orders/o2'));
    expect((apiPost.mock.calls[1][1] as { submissionKey: string }).submissionKey)
      .toBe((apiPost.mock.calls[0][1] as { submissionKey: string }).submissionKey);
    expect(toastSuccess).toHaveBeenCalledWith('Order SO/2026-27/10000 placed.');
  });

  it('N4. a genuinely NEW order with identical items after a confirmed one carries a NEW key (allowed, not answered with the first)', async () => {
    const first = setup();
    let user = await toReview();
    apiPost.mockResolvedValueOnce({ id: 'o5', orderNumber: 'SO/2026-27/20001', replayed: false });
    await user.click(screen.getByRole('button', { name: 'Place Order' }));
    await waitFor(() => expect(navigate).toHaveBeenCalledWith('/orders/o5'));
    first.unmount();
    setup();
    user = await toReview();
    apiPost.mockResolvedValueOnce({ id: 'o6', orderNumber: 'SO/2026-27/20002', replayed: false });
    await user.click(screen.getByRole('button', { name: 'Place Order' }));
    await waitFor(() => expect(navigate).toHaveBeenCalledWith('/orders/o6'));
    const [k1, k2] = apiPost.mock.calls.map((c) => (c[1] as { submissionKey: string }).submissionKey);
    expect(k1).toMatch(UUID);
    expect(k2).toMatch(UUID);
    expect(k2).not.toBe(k1);
    expect(apiPost.mock.calls[0][1]).toMatchObject({ retailerId: 'r1', items: [{ productId: 'p1' }] });
    expect(apiPost.mock.calls[1][1]).toMatchObject({ retailerId: 'r1', items: [{ productId: 'p1' }] });
  });

  it('N3. while the save is in flight the button is disabled — a double tap sends one request', async () => {
    setup();
    const user = await toReview();
    apiPost.mockReturnValue(new Promise(() => undefined));
    const button = screen.getByRole('button', { name: 'Place Order' });
    await user.click(button);
    await user.click(button);
    expect(apiPost).toHaveBeenCalledTimes(1);
    expect(button).toBeDisabled();
  });
});

describe('RetailerCreateDialog — Create retailer sends a submission key; the retry of a lost answer reuses it', () => {
  it('R1. lost answer → uncertain-outcome message naming "Create retailer"; retry has the same key; replayed answer says not saved twice', async () => {
    const { RetailerCreateDialog } = await import('@/components/retailers/RetailerCreateDialog');
    act(() => {
      useAuth.setState({ status: 'authenticated', user: { id: 'admin1', tenantId: 't1', name: 'Admin', email: 'a@x.test',
        phone: null, role: 'SUPER_ADMIN', status: 'ACTIVE', avatarUrl: null, mustChangePassword: false } });
    });
    apiGet.mockResolvedValue([]);
    const onCreated = vi.fn();
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    render(<QueryClientProvider client={client}><RetailerCreateDialog open onOpenChange={vi.fn()} onCreated={onCreated} /></QueryClientProvider>);
    const user = userEvent.setup();
    await user.type(await screen.findByLabelText(/Shop name/), 'Sample Mart');

    apiPost.mockRejectedValueOnce(axiosError({}));
    await user.click(screen.getByRole('button', { name: 'Create retailer' }));
    await waitFor(() => expect(toastError).toHaveBeenCalled());
    expect(toastError.mock.calls[0][0]).toMatch(/Cannot connect to SADMS.*we do not know if this was saved.*tap "Create retailer" again/);

    apiPost.mockResolvedValueOnce({ id: 'r9', shopName: 'Sample Mart', code: 'RTL9', replayed: true });
    await user.click(screen.getByRole('button', { name: 'Create retailer' }));
    await waitFor(() => expect(onCreated).toHaveBeenCalled());

    const [first, second] = apiPost.mock.calls.map((c) => c[1] as { submissionKey: string });
    expect(apiPost.mock.calls[0][0]).toBe('/retailers');
    expect(first.submissionKey).toMatch(UUID);
    expect(second.submissionKey).toBe(first.submissionKey);
    expect(toastSuccess).toHaveBeenCalledWith('This shop was already saved by your earlier tap — it has not been added twice.');
  });
});

describe('a key refused as belonging to a different submission is forgotten (no endless 409)', () => {
  it('K4. 409 SUBMISSION_KEY_REUSED on Place Order → the next attempt carries a NEW key', async () => {
    useAuth.setState({ status: 'authenticated', user: { id: 'u1', tenantId: 't1', name: 'Exec', email: 'e@x.test', phone: null,
      role: 'SALES_EXECUTIVE', status: 'ACTIVE', avatarUrl: null, mustChangePassword: false, salesExecutiveId: 'se1' } as never });
    apiList.mockResolvedValue({ data: [{ id: 'p1', sku: 'KA', name: 'Khobara Anjeer', imageUrl: null, retailerPrice: 390, mrp: 400,
      weightKg: 1, volumeLtr: 0, stockQty: 100, minOrderQty: 1, isTaxInclusive: true, packSize: 1, bagSizeKg: null,
      bagSizePieces: null, unit: { code: 'PCS' }, taxRate: { rate: 0 } }], meta: { page: 1, perPage: 25, total: 1, totalPages: 1, hasNext: false, hasPrevious: false } });
    apiGet.mockImplementation((url: string) => (url === '/retailers/options'
      ? Promise.resolve([{ id: 'r1', label: 'Shop One', sublabel: 'SHOP1' }])
      : Promise.resolve({ id: 'r1', shopName: 'Shop One', code: 'SHOP1', creditLimit: 0, addresses: [] })));
    render(<QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}><MemoryRouter><NewOrderPage /></MemoryRouter></QueryClientProvider>);
    const user = userEvent.setup();
    await user.click(await screen.findByRole('button', { name: /Shop One/ }));
    await waitFor(() => expect(screen.getByRole('button', { name: 'Take Order' })).toBeEnabled());
    await user.click(screen.getByRole('button', { name: 'Take Order' }));
    await user.click(await screen.findByRole('button', { name: /Add$/ }));
    await user.click(screen.getByRole('button', { name: 'Review Order' }));

    const reused = 'This order form was already used for a different order. Check Order History first — the earlier order may already be saved. If it is not there, reload the page and enter the order again.';
    apiPost.mockRejectedValueOnce(axiosError({ status: 409, payload: { error: { code: 'SUBMISSION_KEY_REUSED', message: reused } } }));
    await user.click(screen.getByRole('button', { name: 'Place Order' }));
    await waitFor(() => expect(toastError).toHaveBeenCalledWith(reused));
    apiPost.mockResolvedValueOnce({ id: 'o3', orderNumber: 'SO/2026-27/10001', replayed: false });
    await user.click(screen.getByRole('button', { name: 'Place Order' }));
    await waitFor(() => expect(navigate).toHaveBeenCalledWith('/orders/o3'));
    const [first, second] = apiPost.mock.calls.map((c) => (c[1] as { submissionKey: string }).submissionKey);
    expect(second).toMatch(UUID);
    expect(second).not.toBe(first);
  });
});

describe('validation error on a nested field is shown at the field (was: "correct the highlighted fields" with nothing highlighted)', () => {
  it('V1. server 422 {city: ["City is required."]} → the message appears under City in the retailer form', async () => {
    const { RetailerCreateDialog } = await import('@/components/retailers/RetailerCreateDialog');
    act(() => {
      useAuth.setState({ status: 'authenticated', user: { id: 'admin1', tenantId: 't1', name: 'Admin', email: 'a@x.test',
        phone: null, role: 'SUPER_ADMIN', status: 'ACTIVE', avatarUrl: null, mustChangePassword: false } });
    });
    apiGet.mockResolvedValue([]);
    render(<QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
      <RetailerCreateDialog open onOpenChange={vi.fn()} onCreated={vi.fn()} /></QueryClientProvider>);
    const user = userEvent.setup();
    await user.type(await screen.findByLabelText(/Shop name/), 'Sample Mart');
    apiPost.mockRejectedValueOnce(axiosError({ status: 422, payload: { error: { code: 'VALIDATION_ERROR', message: 'The submitted data is invalid.',
      details: { city: ['City is required.'] } } } }));
    await user.click(screen.getByRole('button', { name: 'Create retailer' }));
    expect(await screen.findByText('City is required.')).toBeInTheDocument();
    expect(toastError).toHaveBeenCalledWith('Please correct the highlighted fields.');
    expect(screen.getByLabelText(/Shop name/)).toHaveValue('Sample Mart'); // entered data kept
  });
});
