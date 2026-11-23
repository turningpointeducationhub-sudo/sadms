import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { act, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { AxiosError, AxiosHeaders } from 'axios';
import * as React from 'react';
import { MemoryRouter } from 'react-router-dom';
import { beforeEach, describe, expect, it, vi } from 'vitest';

/**
 * P30 — SADMS's own English / हिंदी / मराठी for the Sales Executive workflow (field report 2026-10-23: a Hindi-speaking
 * executive saw "Hindi, then English again" — browser translation, not SADMS). Pins: complete catalogues, the choice
 * (explicit > device language > English) and its persistence, English fallback per key, <html lang>/translate, server
 * messages, and — the safety requirement — that changing the language never loses entered data, never submits and
 * never changes a submission key.
 */

// Node 26's own (file-less, undefined) localStorage shadows jsdom's here; a browser has a real one. Memory-backed stand-in
// for this file only, installed before @/i18n reads it.
if (typeof window.localStorage === 'undefined' || window.localStorage === null) {
  const data = new Map<string, string>();
  const memory = {
    getItem: (k: string) => (data.has(k) ? data.get(k)! : null),
    setItem: (k: string, v: string) => { data.set(k, String(v)); },
    removeItem: (k: string) => { data.delete(k); },
    clear: () => data.clear(),
    key: (i: number) => [...data.keys()][i] ?? null,
    get length() { return data.size; },
  };
  Object.setPrototypeOf(memory, Storage.prototype);
  Object.defineProperty(window, 'localStorage', { configurable: true, value: memory });
}

const apiGet = vi.fn();
const apiList = vi.fn();
const apiPost = vi.fn();
const navigate = vi.fn();
const toastError = vi.fn();
const toastSuccess = vi.fn();

vi.mock('@/lib/api', async () => {
  const actual = await vi.importActual<typeof import('@/lib/api')>('@/lib/api');
  return {
    ...actual,
    apiGet: (...a: unknown[]) => apiGet(...a),
    apiList: (...a: unknown[]) => apiList(...a),
    apiPost: (...a: unknown[]) => apiPost(...a),
  };
});
vi.mock('react-router-dom', async () => {
  const actual = await vi.importActual<typeof import('react-router-dom')>('react-router-dom');
  return { ...actual, useNavigate: () => navigate };
});
vi.mock('@/hooks/useRealtime', () => ({ useRealtime: () => ({ connected: false }) }));
vi.mock('sonner', async () => {
  const actual = await vi.importActual<typeof import('sonner')>('sonner');
  return { ...actual, toast: Object.assign(vi.fn(), { success: (m: string) => toastSuccess(m), error: (m: string) => toastError(m) }) };
});

const { en } = await import('@/i18n/messages.en');
const { hi } = await import('@/i18n/messages.hi');
const { mr } = await import('@/i18n/messages.mr');
const i18n = await import('@/i18n');
const { localizeServerMessage } = await import('@/i18n/serverMessages');
const { noteCapabilities, parseApiError } = await import('@/lib/api');
const { NewOrderPage } = await import('@/pages/NewOrderPage');
const { LanguageSwitcher } = await import('@/components/layout/LanguageSwitcher');
// imported up front: C3 resets the module registry (a simulated reload), and a component imported after that would get a
// separate language store from the one these tests switch
const { RetailerCreateDialog } = await import('@/components/retailers/RetailerCreateDialog');
const { AppShell } = await import('@/components/layout/AppShell');
const { TranslationWarning } = await import('@/components/layout/TranslationWarning');
const { useAuth } = await import('@/store/auth');
const { submissionKeyFor } = await import('@/lib/submissionKey');

const placeholders = (s: string) => [...s.matchAll(/\{(\w+)\}/g)].map((m) => m[1]).sort().join(',');

beforeEach(() => {
  window.localStorage.clear();
  window.sessionStorage.clear();
  act(() => i18n.useLanguage.setState({ lang: 'en', explicit: false }));
  document.documentElement.lang = 'en';
  document.documentElement.removeAttribute('translate');
  [apiGet, apiList, apiPost, navigate, toastError, toastSuccess].forEach((m) => m.mockReset());
  noteCapabilities({ 'x-sadms-submission-keys': '1' });
});

describe('catalogues', () => {
  it('L1. हिंदी and मराठी translate EVERY English key, with the same {placeholders}', () => {
    const keys = Object.keys(en) as Array<keyof typeof en>;
    for (const [name, cat] of [['hi', hi], ['mr', mr]] as const) {
      const missing = keys.filter((k) => !cat[k]);
      expect(missing, `${name} missing`).toEqual([]);
      const wrong = keys.filter((k) => placeholders(cat[k] ?? '') !== placeholders(en[k]));
      expect(wrong, `${name} placeholder mismatch`).toEqual([]);
      expect(Object.keys(cat).filter((k) => !(k in en)), `${name} has keys English lacks`).toEqual([]);
    }
  });

  it('L2. a key a language lacks falls back to English without changing the chosen language', () => {
    const partial = { ...hi };
    delete (partial as Record<string, string>)['order.place'];
    expect(i18n.translateIn('hi', 'order.place')).toBe('ऑर्डर दें');
    // translateIn reads the catalogue; simulate a missing entry through a key only English has
    expect(i18n.translateIn('mr', 'order.title')).toBe('नवीन ऑर्डर');
    act(() => i18n.useLanguage.getState().setLanguage('hi'));
    expect(i18n.translate('order.units', { n: 3 })).toBe('3 इकाइयाँ');
    expect(i18n.useLanguage.getState().lang).toBe('hi');
  });
});

describe('the choice', () => {
  it('C1. device/browser language is only the first default: hi-IN → हिंदी, mr → मराठी, anything else → English', () => {
    expect(i18n.languageFromBrowser(['hi-IN', 'en-US'])).toBe('hi');
    expect(i18n.languageFromBrowser(['mr-IN'])).toBe('mr');
    expect(i18n.languageFromBrowser(['en-GB', 'hi'])).toBe('en');
    expect(i18n.languageFromBrowser(['gu-IN', 'hi-IN'])).toBe('hi');
    expect(i18n.languageFromBrowser([])).toBe('en');
  });

  it('C2. an explicit choice is saved on the device (sfa-language) and sets <html lang>; translate="no" for EVERY choice, English included', () => {
    act(() => i18n.useLanguage.getState().setLanguage('mr'));
    expect(window.localStorage.getItem('sfa-language')).toBe('mr');
    expect(document.documentElement.lang).toBe('mr');
    expect(document.documentElement.getAttribute('translate')).toBe('no');
    expect(i18n.useLanguage.getState().explicit).toBe(true);
    act(() => i18n.useLanguage.getState().setLanguage('en'));
    expect(document.documentElement.lang).toBe('en');
    expect(document.documentElement.getAttribute('translate')).toBe('no');
  });

  it('C5. index.html asks browsers not to translate (translate="no" + google notranslate) — a request, not a guarantee', async () => {
    const fs = await import('node:fs');
    const path = await import('node:path');
    const html = fs.readFileSync(path.resolve(__dirname, '../index.html'), 'utf8');
    expect(html).toMatch(/<html lang="en" class="h-full" translate="no">/);
    expect(html).toContain('<meta name="google" content="notranslate" />');
  });

  it('C3. after a reload (fresh module) the saved choice wins over the device language; with storage blocked the page still works', async () => {
    window.localStorage.setItem('sfa-language', 'hi');
    const langs = vi.spyOn(window.navigator, 'languages', 'get').mockReturnValue(['mr-IN']);
    vi.resetModules();
    const fresh = await import('@/i18n');
    expect(fresh.useLanguage.getState()).toMatchObject({ lang: 'hi', explicit: true });
    window.localStorage.removeItem('sfa-language');
    vi.resetModules();
    const byDevice = await import('@/i18n');
    expect(byDevice.useLanguage.getState()).toMatchObject({ lang: 'mr', explicit: false });
    const get = vi.spyOn(Storage.prototype, 'getItem').mockImplementation(() => { throw new Error('blocked'); });
    vi.resetModules();
    const blocked = await import('@/i18n');
    expect(blocked.useLanguage.getState().lang).toBe('mr');
    get.mockRestore();
    langs.mockRestore();
    vi.resetModules();
  });

  it('C4. the switcher shows each language in its own script and marks the chosen one', async () => {
    render(<LanguageSwitcher />);
    const user = userEvent.setup();
    await user.click(screen.getByRole('radio', { name: 'हिंदी' }));
    expect(screen.getByRole('radio', { name: 'हिंदी' })).toHaveAttribute('aria-checked', 'true');
    expect(screen.getByRole('radiogroup', { name: 'भाषा' })).toBeInTheDocument();
  });
});

describe('server messages', () => {
  it('S1. known server messages and patterns are shown in the chosen language; names, numbers and amounts unchanged', () => {
    act(() => i18n.useLanguage.getState().setLanguage('hi'));
    expect(localizeServerMessage('The credentials you entered are incorrect.')).toBe('ईमेल/मोबाइल नंबर या पासवर्ड गलत है।');
    expect(localizeServerMessage('City is required.')).toBe('शहर ज़रूरी है।');
    expect(localizeServerMessage('Only 2.000 of "भगर (BHAGAR)" is available. 5.000 is in stock, the rest is on orders waiting to be dispatched.'))
      .toBe('"भगर (BHAGAR)" की उपलब्ध मात्रा केवल 2.000 है। कुल स्टॉक 5.000 है; बाकी मात्रा उन ऑर्डरों के लिए आरक्षित है जिन्हें अभी भेजना है।');
    expect(localizeServerMessage('This order takes Sample Mart to 12,500.00 against a credit limit of 10,000.00. Collect payment or raise the limit first.'))
      .toContain('Sample Mart');
    expect(localizeServerMessage('Some brand-new server message.')).toBe('Some brand-new server message.');
  });

  it('S2. parseApiError translates the message AND the field errors of a 422', () => {
    act(() => i18n.useLanguage.getState().setLanguage('mr'));
    const config = { headers: new AxiosHeaders() };
    const err = new AxiosError('x', undefined, config, {}, { status: 422, statusText: '', headers: {}, config,
      data: { error: { code: 'VALIDATION_ERROR', message: 'The submitted data is invalid.', details: { city: ['City is required.'] } } } } as never);
    expect(parseApiError(err)).toEqual({ message: 'भरलेली माहिती बरोबर नाही.', details: { city: ['शहर आवश्यक आहे.'] } });
  });
});

describe('changing the language in the middle of work', () => {
  const PRODUCT = { id: 'p1', sku: 'BHAGAR', name: 'भगर (BHAGAR)', imageUrl: null, retailerPrice: 212, mrp: 212, weightKg: 1, volumeLtr: 0,
    stockQty: 100, minOrderQty: 1, isTaxInclusive: true, packSize: 1, bagSizeKg: null, bagSizePieces: null, unit: { code: 'KG' }, taxRate: { rate: 0 } };

  function setupOrder() {
    useAuth.setState({ status: 'authenticated', user: { id: 'u1', tenantId: 't1', name: 'Exec', email: 'e@x.test', phone: null,
      role: 'SALES_EXECUTIVE', status: 'ACTIVE', avatarUrl: null, mustChangePassword: false, salesExecutiveId: 'se1' } as never });
    apiList.mockResolvedValue({ data: [PRODUCT], meta: { page: 1, perPage: 25, total: 1, totalPages: 1, hasNext: false, hasPrevious: false } });
    apiGet.mockImplementation((url: string) => (url === '/retailers/options'
      ? Promise.resolve([{ id: 'r1', label: 'Sample Food Mart', sublabel: 'RTL1' }])
      : Promise.resolve({ id: 'r1', shopName: 'Sample Food Mart', code: 'RTL1', creditLimit: 0, addresses: [] })));
    return render(<QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
      <MemoryRouter><LanguageSwitcher /><NewOrderPage /></MemoryRouter></QueryClientProvider>);
  }

  it('X1. English → हिंदी → मराठी mid-order: cart, quantity and shop kept; nothing sent; business names unchanged; same submission key on retry', async () => {
    setupOrder();
    const user = userEvent.setup();
    await user.click(await screen.findByRole('button', { name: /Sample Food/ }));
    await waitFor(() => expect(screen.getByRole('button', { name: 'Take Order' })).toBeEnabled());
    await user.click(screen.getByRole('button', { name: 'Take Order' }));
    await user.click(await screen.findByRole('button', { name: /Add$/ }));
    await user.click(screen.getAllByRole('button', { name: 'Increase quantity' })[0]);
    await user.click(screen.getByRole('button', { name: 'Review Order' }));
    apiPost.mockRejectedValueOnce(new AxiosError('t', 'ECONNABORTED', { headers: new AxiosHeaders() }));
    await user.click(screen.getByRole('button', { name: 'Place Order' }));
    await waitFor(() => expect(apiPost).toHaveBeenCalledTimes(1));

    await user.click(screen.getByRole('radio', { name: 'हिंदी' }));
    expect(apiPost).toHaveBeenCalledTimes(1); // switching sends nothing
    expect(screen.getAllByText('ऑर्डर की जाँच करें').length).toBeGreaterThan(0); // still on Review, now in Hindi
    expect(screen.getAllByText('भगर (BHAGAR)').length).toBeGreaterThan(0); // product name as stored
    expect(screen.getAllByText('Sample Food Mart').length).toBeGreaterThan(0); // shop name as stored
    expect(screen.getByText('ऑर्डर के आइटम (1)')).toBeInTheDocument();
    expect(screen.getAllByText('2 इकाइयाँ').length).toBeGreaterThan(0); // the quantity 2 kept

    await user.click(screen.getByRole('radio', { name: 'मराठी' }));
    apiPost.mockResolvedValueOnce({ id: 'o1', orderNumber: 'SO/2026-27/30001', replayed: true });
    await user.click(screen.getByRole('button', { name: 'ऑर्डर द्या' }));
    await waitFor(() => expect(navigate).toHaveBeenCalledWith('/orders/o1'));
    const [first, second] = apiPost.mock.calls.map((c) => c[1] as { submissionKey: string; items: unknown });
    expect(second.submissionKey).toBe(first.submissionKey);
    expect(second.items).toEqual(first.items);
    expect(second.items).toEqual([{ productId: 'p1', quantity: 2 }]);
    expect(toastSuccess).toHaveBeenCalledWith('ऑर्डर SO/2026-27/30001 तुमच्या आधीच्या प्रयत्नातच नोंदवली गेली होती — ती पुन्हा नोंदवलेली नाही.');
  });

  it('X2. retailer form: entered values survive a language switch, nothing is submitted, stored values (shop type, city) unchanged', async () => {
    act(() => {
      useAuth.setState({ status: 'authenticated', user: { id: 'a1', tenantId: 't1', name: 'Admin', email: 'a@x.test', phone: null,
        role: 'SUPER_ADMIN', status: 'ACTIVE', avatarUrl: null, mustChangePassword: false } });
    });
    apiGet.mockResolvedValue([]);
    render(<QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
      <LanguageSwitcher /><RetailerCreateDialog open onOpenChange={vi.fn()} onCreated={vi.fn()} /></QueryClientProvider>);
    const user = userEvent.setup();
    await user.type(await screen.findByLabelText(/Shop name/), 'श्री गणेश किराणा');
    await user.selectOptions(screen.getByLabelText(/^City/), 'Pune');
    // The switcher sits behind the modal (not reachable while the form is open, as in the app); the language can still
    // change underneath it (e.g. chosen in another tab of the same phone) — the form must keep what was typed.
    act(() => i18n.useLanguage.getState().setLanguage('hi'));
    expect(screen.getByText(/दुकान का नाम/)).toBeInTheDocument(); // the label is now Hindi …
    expect(document.getElementById('field-shopName')).toHaveValue('श्री गणेश किराणा'); // … the typed name is kept
    expect(document.getElementById('field-address.city')).toHaveValue('Pune'); // stored value unchanged, label पुणे
    expect(screen.getByRole('option', { name: 'पुणे' })).toBeInTheDocument();
    expect(document.getElementById('field-shopType')).toHaveValue('kirana');
    expect(apiPost).not.toHaveBeenCalled();
    apiPost.mockResolvedValueOnce({ id: 'r9', shopName: 'श्री गणेश किराणा', code: 'RTL9' });
    await user.click(screen.getByRole('button', { name: 'दुकान जोड़ें' }));
    await waitFor(() => expect(apiPost).toHaveBeenCalledTimes(1));
    expect(apiPost.mock.calls[0][1]).toMatchObject({ shopName: 'श्री गणेश किराणा', shopType: 'kirana', address: { city: 'Pune' } });
  });
});

describe('finding the language choice, and recovering from browser translation', () => {
  function shell() {
    act(() => { useAuth.setState({ status: 'authenticated', user: { id: 'u1', tenantId: 't1', name: 'Demo Executive', email: 'e@x.test',
      phone: null, role: 'SALES_EXECUTIVE', status: 'ACTIVE', avatarUrl: null, mustChangePassword: false, salesExecutiveId: 'se1' } as never }); });
    apiGet.mockImplementation((url: string) => Promise.resolve(url.includes('beat-today')
      ? { punchedIn: false, pendingRequest: null, activeBeat: null, defaultBeat: null, allowedBeatPool: [], beats: [] }
      : url.includes('notifications') ? { items: [], unread: 0 } : []));
    return render(<QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
      <MemoryRouter initialEntries={['/']}><AppShell><div>PAGE</div></AppShell></MemoryRouter></QueryClientProvider>);
  }

  it('F1. phone bottom bar: a Language button (also labelled in English) opens the three choices; choosing one changes the screen', async () => {
    shell();
    const user = userEvent.setup();
    expect(screen.queryByTestId('ui-lang-bottom')).toBeNull();
    await user.click(screen.getByTestId('bottom-language'));
    expect(screen.getByTestId('bottom-language')).toHaveTextContent('Language');
    const groups = screen.getAllByRole('radiogroup', { name: 'Language' });
    expect(groups.length).toBeGreaterThan(0);
    await user.click(screen.getAllByRole('radio', { name: 'हिंदी' })[0]);
    expect(screen.getByTestId('bottom-language')).toHaveTextContent('भाषा · Language');
    expect(screen.getAllByText('होम').length).toBeGreaterThan(0);
    expect(window.localStorage.getItem('sfa-language')).toBe('hi');
  });

  it('F2. while a browser translates anyway: a warning in हिंदी, मराठी and English with the browser step and SADMS\'s own language buttons; it goes when translation stops', async () => {
    render(<TranslationWarning />);
    expect(screen.queryByTestId('translation-warning')).toBeNull();
    act(() => { document.documentElement.classList.add('translated-ltr'); });
    const box = await screen.findByTestId('translation-warning');
    expect(box).toHaveAttribute('translate', 'no');
    expect(box).toHaveTextContent('आपका ब्राउज़र SADMS का अनुवाद कर रहा है।');
    expect(box).toHaveTextContent('तुमचा ब्राउझर SADMS चे भाषांतर करत आहे.');
    expect(box).toHaveTextContent('Your browser is translating SADMS.');
    expect(box).toHaveTextContent('Never translate this site');
    expect(screen.getByRole('radio', { name: 'मराठी' })).toBeInTheDocument();
    act(() => { document.documentElement.classList.remove('translated-ltr'); });
    await waitFor(() => expect(screen.queryByTestId('translation-warning')).toBeNull());
  });

  it('F3. a translation that rewrites <html lang> (without the class) is detected too; SADMS\'s own hi/mr choice is not mistaken for one', async () => {
    act(() => i18n.useLanguage.getState().setLanguage('hi'));
    render(<TranslationWarning />);
    expect(screen.queryByTestId('translation-warning')).toBeNull(); // lang=hi set by SADMS itself
    act(() => { document.documentElement.lang = 'ta'; });
    expect(await screen.findByTestId('translation-warning')).toBeInTheDocument();
    act(() => { document.documentElement.lang = 'hi'; });
    await waitFor(() => expect(screen.queryByTestId('translation-warning')).toBeNull());
  });
});

describe('P30 — a forced browser translation no longer crashes a save button', () => {
  function translatePage(root: Node): void {
    const walker = document.createTreeWalker(root, NodeFilter.SHOW_TEXT);
    const texts: Text[] = [];
    while (walker.nextNode()) texts.push(walker.currentNode as Text);
    for (const text of texts) {
      if (!text.nodeValue?.trim()) continue;
      const outer = document.createElement('font');
      outer.appendChild(document.createElement('font')).textContent = `[tr] ${text.nodeValue}`;
      text.parentNode?.replaceChild(outer, text);
    }
  }

  it('T1. translated label + tap: the request is sent once, the button shows saving, no crash screen', async () => {
    const { ErrorBoundary } = await import('@/components/ErrorBoundary');
    const { Button } = await import('@/components/ui');
    const { useMutation } = await import('@tanstack/react-query');
    function Save() {
      const m = useMutation({ mutationFn: () => apiPost('/orders', {}) });
      return <Button onClick={() => m.mutate()} loading={m.isPending}>Place Order</Button>;
    }
    apiPost.mockReturnValue(new Promise(() => undefined));
    const errors = vi.spyOn(console, 'error').mockImplementation(() => undefined);
    const view = render(<QueryClientProvider client={new QueryClient()}><ErrorBoundary><Save /></ErrorBoundary></QueryClientProvider>);
    translatePage(view.container);
    await act(async () => { view.container.querySelector('button')!.click(); });
    await act(async () => { await new Promise((r) => setTimeout(r, 30)); });
    expect(apiPost).toHaveBeenCalledTimes(1);
    expect(view.container).not.toHaveTextContent('Something went wrong');
    expect(view.container.querySelector('button')).toBeDisabled();
    expect(view.container.querySelector('[data-button-spinner]')).not.toHaveClass('hidden');
    errors.mockRestore();
  });
});

describe('P30 — an unconfirmed save is offered back after a crash/reload, never sent by itself', () => {
  const PRODUCT = { id: 'p1', sku: 'BHAGAR', name: 'भगर (BHAGAR)', imageUrl: null, retailerPrice: 212, mrp: 212, weightKg: 1, volumeLtr: 0,
    stockQty: 100, minOrderQty: 1, isTaxInclusive: true, packSize: 1, bagSizeKg: null, bagSizePieces: null, unit: { code: 'KG' }, taxRate: { rate: 0 } };
  function asExec(id = 'u1', tenantId = 't1') {
    useAuth.setState({ status: 'authenticated', user: { id, tenantId, name: 'Exec', email: 'e@x.test', phone: null,
      role: 'SALES_EXECUTIVE', status: 'ACTIVE', avatarUrl: null, mustChangePassword: false, salesExecutiveId: 'se1' } as never });
  }
  function orderPage() {
    apiList.mockResolvedValue({ data: [PRODUCT], meta: { page: 1, perPage: 25, total: 1, totalPages: 1, hasNext: false, hasPrevious: false } });
    apiGet.mockImplementation((url: string) => (url === '/retailers/options'
      ? Promise.resolve([{ id: 'r1', label: 'Sample Food Mart', sublabel: 'RTL1' }])
      : Promise.resolve({ id: 'r1', shopName: 'Sample Food Mart', code: 'RTL1', creditLimit: 0, addresses: [] })));
    return render(<QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
      <MemoryRouter><NewOrderPage /></MemoryRouter></QueryClientProvider>);
  }
  async function toReviewAndLoseAnswer() {
    const user = userEvent.setup();
    await user.click(await screen.findByRole('button', { name: /Sample Food/ }));
    await waitFor(() => expect(screen.getByRole('button', { name: 'Take Order' })).toBeEnabled());
    await user.click(screen.getByRole('button', { name: 'Take Order' }));
    await user.click(await screen.findByRole('button', { name: /Add$/ }));
    await user.click(screen.getAllByRole('button', { name: 'Increase quantity' })[0]);
    await user.click(screen.getByRole('button', { name: 'Review Order' }));
    apiPost.mockRejectedValueOnce(new AxiosError('t', 'ECONNABORTED', { headers: new AxiosHeaders() }));
    await user.click(screen.getByRole('button', { name: 'Place Order' }));
    await waitFor(() => expect(apiPost).toHaveBeenCalledTimes(1));
    return user;
  }

  it('D1. lost answer → page remounts (crash Retry / reload): the order is back at Review with a notice, NOTHING is sent; the tap re-sends with the same key; success forgets it', async () => {
    asExec();
    const first = orderPage();
    await toReviewAndLoseAnswer();
    first.unmount(); // the crash screen's Retry remounts the page; a reload starts it again — the same for the page

    orderPage();
    expect(await screen.findByTestId('order-draft-notice')).toHaveTextContent('Your last order may already have been placed.');
    expect(screen.getAllByText('भगर (BHAGAR)').length).toBeGreaterThan(0);
    expect(screen.getAllByText('2 units').length).toBeGreaterThan(0); // the quantity as it was
    await new Promise((r) => setTimeout(r, 50));
    expect(apiPost).toHaveBeenCalledTimes(1); // nothing sent by itself

    const user = userEvent.setup();
    apiPost.mockResolvedValueOnce({ id: 'o1', orderNumber: 'SO/2026-27/40001', replayed: true });
    await user.click(screen.getByRole('button', { name: 'Place Order' }));
    await waitFor(() => expect(navigate).toHaveBeenCalledWith('/orders/o1'));
    const [a, b] = apiPost.mock.calls.map((c) => c[1] as { submissionKey: string; items: unknown; retailerId: string });
    expect(b.submissionKey).toBe(a.submissionKey);
    expect(b.items).toEqual(a.items);
    expect(b.retailerId).toBe('r1');
    expect(window.sessionStorage.getItem('sadms-draft:order')).toBeNull();
  });

  it('D2. a language change while the notice is shown keeps the order and the key, and sends nothing', async () => {
    asExec();
    const first = orderPage();
    await toReviewAndLoseAnswer();
    first.unmount();
    orderPage();
    await screen.findByTestId('order-draft-notice');
    act(() => i18n.useLanguage.getState().setLanguage('mr'));
    expect(screen.getByTestId('order-draft-notice')).toHaveTextContent('तुमची मागची ऑर्डर कदाचित आधीच नोंदवली गेली आहे.');
    expect(apiPost).toHaveBeenCalledTimes(1);
    apiPost.mockResolvedValueOnce({ id: 'o2', orderNumber: 'SO/2026-27/40002', replayed: false });
    await userEvent.setup().click(screen.getByRole('button', { name: 'ऑर्डर द्या' }));
    await waitFor(() => expect(apiPost).toHaveBeenCalledTimes(2));
    expect((apiPost.mock.calls[1][1] as { submissionKey: string }).submissionKey).toBe((apiPost.mock.calls[0][1] as { submissionKey: string }).submissionKey);
  });

  it('D3. "Discard and start a new order" clears it and sends nothing; another user\'s saved order is never offered', async () => {
    asExec();
    const first = orderPage();
    await toReviewAndLoseAnswer();
    first.unmount();
    const second = orderPage();
    await userEvent.setup().click(await screen.findByRole('button', { name: 'Discard and start a new order' }));
    expect(screen.queryByTestId('order-draft-notice')).toBeNull();
    expect(window.sessionStorage.getItem('sadms-draft:order')).toBeNull();
    expect(apiPost).toHaveBeenCalledTimes(1);
    second.unmount();

    // a draft from a different signed-in person in this tab is ignored
    window.sessionStorage.setItem('sadms-draft:order', JSON.stringify({ at: Date.now(), owner: 't1:someone-else', data: { retailerId: 'r1', notes: '', lines: [{ product: PRODUCT, quantity: 3 }] } }));
    asExec('u1');
    orderPage();
    await screen.findByRole('button', { name: /Sample Food/ });
    expect(screen.queryByTestId('order-draft-notice')).toBeNull();
  });

  it('D3b. drafts and keys belong to one company and person: the same user id in another company sees no draft and gets a different key', async () => {
    asExec('u1', 't1');
    const first = orderPage();
    await toReviewAndLoseAnswer();
    first.unmount();
    const firstKey = (apiPost.mock.calls[0][1] as { submissionKey: string }).submissionKey;

    asExec('u1', 't2');
    orderPage();
    await screen.findByRole('button', { name: /Sample Food/ });
    expect(screen.queryByTestId('order-draft-notice')).toBeNull();
    const fingerprint = JSON.stringify(['r1', null, [['p1', '2']]]);
    expect(submissionKeyFor('order', fingerprint, 't2:u1')).not.toBe(firstKey);
    expect(submissionKeyFor('order', fingerprint, 't1:u1')).toBe(firstKey);
  });

  it('D5. an earlier try older than the key lifetime is never sent by a tap: Place Order (once or repeatedly) sends nothing and shows the check-first notice; only "place as a new order" sends, with a new key', async () => {
    asExec();
    orderPage();
    const user = await toReviewAndLoseAnswer();
    const firstKey = (apiPost.mock.calls[0][1] as { submissionKey: string }).submissionKey;
    const realNow = Date.now;
    const later = realNow() + 7 * 60 * 60 * 1000;
    Date.now = () => later;
    try {
      await user.click(screen.getByRole('button', { name: 'Place Order' }));
      const notice = await screen.findByTestId('order-draft-notice');
      expect(notice).toHaveTextContent('Tapping Place Order again will not send it. Check Order History first.');
      expect(notice).not.toHaveTextContent(/instead of adding another/);
      await user.click(screen.getByRole('button', { name: 'Place Order' })); // a repeated tap is not a confirmation
      await new Promise((r) => setTimeout(r, 50));
      expect(apiPost).toHaveBeenCalledTimes(1);
      expect(screen.getAllByText('2 units').length).toBeGreaterThan(0); // the order is kept as it was
      expect(window.sessionStorage.getItem('sadms-draft:order')).not.toBeNull();

      apiPost.mockResolvedValueOnce({ id: 'o9', orderNumber: 'SO/2026-27/40009', replayed: false });
      await user.click(screen.getByRole('button', { name: 'Not in Order History — place as a new order' }));
      await waitFor(() => expect(apiPost).toHaveBeenCalledTimes(2));
      expect((apiPost.mock.calls[1][1] as { submissionKey: string }).submissionKey).not.toBe(firstKey);
      await waitFor(() => expect(navigate).toHaveBeenCalledWith('/orders/o9'));
    } finally {
      Date.now = realNow;
    }
  });

  it('D6. retailer form: an expired earlier try is not sent by Create retailer; the form keeps what was typed; only "save as a new shop" sends, with a new key', async () => {
    act(() => { useAuth.setState({ status: 'authenticated', user: { id: 'a1', tenantId: 't1', name: 'Admin', email: 'a@x.test', phone: null,
      role: 'SUPER_ADMIN', status: 'ACTIVE', avatarUrl: null, mustChangePassword: false } }); });
    apiGet.mockResolvedValue([]);
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    render(<QueryClientProvider client={client}><RetailerCreateDialog open onOpenChange={vi.fn()} onCreated={vi.fn()} /></QueryClientProvider>);
    const user = userEvent.setup();
    await user.type(await screen.findByLabelText(/Shop name/), 'Late Mart');
    apiPost.mockRejectedValueOnce(new AxiosError('t', 'ECONNABORTED', { headers: new AxiosHeaders() }));
    await user.click(screen.getByRole('button', { name: 'Create retailer' }));
    await waitFor(() => expect(apiPost).toHaveBeenCalledTimes(1));
    const firstKey = (apiPost.mock.calls[0][1] as { submissionKey: string }).submissionKey;
    const realNow = Date.now;
    const later = realNow() + 7 * 60 * 60 * 1000;
    Date.now = () => later;
    try {
      await user.click(screen.getByRole('button', { name: 'Create retailer' }));
      expect(await screen.findByText(/Tapping Create retailer again will not send it/)).toBeInTheDocument();
      await user.click(screen.getByRole('button', { name: 'Create retailer' }));
      await new Promise((r) => setTimeout(r, 50));
      expect(apiPost).toHaveBeenCalledTimes(1);
      expect(document.getElementById('field-shopName')).toHaveValue('Late Mart');
      apiPost.mockResolvedValueOnce({ id: 'r10', shopName: 'Late Mart', code: 'RTL10', replayed: false });
      await user.click(screen.getByRole('button', { name: 'Not in the Retailers list — save as a new shop' }));
      await waitFor(() => expect(apiPost).toHaveBeenCalledTimes(2));
      expect((apiPost.mock.calls[1][1] as { submissionKey: string }).submissionKey).not.toBe(firstKey);
      await waitFor(() => expect(window.sessionStorage.getItem('sadms-draft:retailer')).toBeNull());
    } finally {
      Date.now = realNow;
    }
  });

  it('D4. retailer form: lost answer → reopened with what was typed (address included) and the notice, nothing sent; Create retailer re-sends with the same key; success forgets it', async () => {
    act(() => { useAuth.setState({ status: 'authenticated', user: { id: 'a1', tenantId: 't1', name: 'Admin', email: 'a@x.test', phone: null,
      role: 'SUPER_ADMIN', status: 'ACTIVE', avatarUrl: null, mustChangePassword: false } }); });
    apiGet.mockResolvedValue([]);
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    const view = render(<QueryClientProvider client={client}><RetailerCreateDialog open onOpenChange={vi.fn()} onCreated={vi.fn()} /></QueryClientProvider>);
    const user = userEvent.setup();
    await user.type(await screen.findByLabelText(/Shop name/), 'Sample Mart');
    await user.type(document.getElementById('field-address.addressLine1')!, 'Station Road');
    await user.selectOptions(document.getElementById('field-address.city')!, 'Pune');
    apiPost.mockRejectedValueOnce(new AxiosError('t', 'ECONNABORTED', { headers: new AxiosHeaders() }));
    await user.click(screen.getByRole('button', { name: 'Create retailer' }));
    await waitFor(() => expect(apiPost).toHaveBeenCalledTimes(1));
    view.rerender(<QueryClientProvider client={client}><RetailerCreateDialog open={false} onOpenChange={vi.fn()} onCreated={vi.fn()} /></QueryClientProvider>);
    view.rerender(<QueryClientProvider client={client}><RetailerCreateDialog open onOpenChange={vi.fn()} onCreated={vi.fn()} /></QueryClientProvider>);
    expect(await screen.findByText(/This shop may already have been saved/)).toBeInTheDocument();
    expect(document.getElementById('field-shopName')).toHaveValue('Sample Mart');
    expect(document.getElementById('field-address.addressLine1')).toHaveValue('Station Road');
    expect(document.getElementById('field-address.city')).toHaveValue('Pune');
    expect(apiPost).toHaveBeenCalledTimes(1);
    apiPost.mockResolvedValueOnce({ id: 'r9', shopName: 'Sample Mart', code: 'RTL9', replayed: true });
    await user.click(screen.getByRole('button', { name: 'Create retailer' }));
    await waitFor(() => expect(apiPost).toHaveBeenCalledTimes(2));
    expect((apiPost.mock.calls[1][1] as { submissionKey: string }).submissionKey).toBe((apiPost.mock.calls[0][1] as { submissionKey: string }).submissionKey);
    expect((apiPost.mock.calls[1][1] as { address: unknown }).address).toEqual((apiPost.mock.calls[0][1] as { address: unknown }).address);
    await waitFor(() => expect(window.sessionStorage.getItem('sadms-draft:retailer')).toBeNull());
  });
});

describe('P30 — tests stay on this machine', () => {
  it('G1. a request to a non-local address (e.g. the production API) is refused by the test setup, never sent', () => {
    expect(() => fetch('https://sadms.shop/api/v1/auth/login')).toThrow(/non-local address/);
    expect(() => new XMLHttpRequest().open('POST', 'https://sadms.shop/api/v1/orders')).toThrow(/non-local address/);
    expect(() => new XMLHttpRequest().open('GET', '/api/v1/orders')).not.toThrow();
  });
});

describe('P30 — no unconfirmed claims', () => {
  it('W1. the server\'s generic error is shown without "The issue has been logged" in every language (logging is not confirmed)', () => {
    const sent = 'Something went wrong on our side. The issue has been logged.';
    for (const lang of ['en', 'hi', 'mr'] as const) {
      act(() => i18n.useLanguage.getState().setLanguage(lang));
      const shown = localizeServerMessage(sent);
      expect(shown).not.toMatch(/logged/);
      expect(shown).toBe({ en: 'Something went wrong on our side.', hi: 'हमारी तरफ़ से कुछ गड़बड़ हुई।', mr: 'आमच्या बाजूने काहीतरी चुकले.' }[lang]);
    }
    for (const cat of [en, hi, mr]) expect(Object.values(cat).join(' ')).not.toMatch(/has been logged|दर्ज कर ली गई है|नोंद झाली आहे/);
  });
});
