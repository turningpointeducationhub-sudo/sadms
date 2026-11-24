import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { act, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import * as React from 'react';
import { MemoryRouter } from 'react-router-dom';
import { beforeEach, describe, expect, it, vi } from 'vitest';

/**
 * P31 carried onto P30 (reference patch): NewOrderPage retailer picker — "+ Create New Retailer" is a persistent footer
 * of the selection box, in every interface language. Tests 1–7 = P31's own tests (English); 8 = हिंदी / मराठी.
 *
 * Only the retailer list scrolls; the create action sits outside that scroll area (a sibling, not a
 * descendant), so it stays in view while scrolling, while a search narrows the list, when nothing
 * matches and while the list is still loading. The action itself is unchanged: it opens the same
 * RetailerCreateDialog.
 *
 * A change of search term also returns the list (and only the list) to its top, so new results are not
 * shown from part-way down; picking a shop without a search term does not move it.
 */

const apiGet = vi.fn();
const apiList = vi.fn();

vi.mock('@/lib/api', async () => {
  const actual = await vi.importActual<typeof import('@/lib/api')>('@/lib/api');
  return {
    ...actual,
    apiGet: (...args: unknown[]) => apiGet(...args),
    apiList: (...args: unknown[]) => apiList(...args),
  };
});

const { NewOrderPage } = await import('@/pages/NewOrderPage');
const { useAuth } = await import('@/store/auth');
const i18n = await import('@/i18n');

const MANY_RETAILERS = Array.from({ length: 40 }, (_, i) => ({
  id: `r${i + 1}`, label: `Shop ${i + 1}`, sublabel: `SHOP${i + 1}`, creditLimit: 0, outstandingAmount: 0,
}));

const EMPTY_PRODUCTS = { data: [], meta: { page: 1, perPage: 25, total: 0, totalPages: 1, hasNext: false, hasPrevious: false } };

function setup() {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  return render(
    <QueryClientProvider client={client}>
      <MemoryRouter><NewOrderPage /></MemoryRouter>
    </QueryClientProvider>,
  );
}

function createButton() {
  return screen.getByRole('button', { name: /Create New Retailer/ });
}

/** The element that scrolls the retailer rows. */
function scrollArea(): HTMLElement {
  const area = document.getElementById('retailer-search')!.closest('[class*="mb-4"]')!.querySelector('.overflow-y-auto');
  expect(area).not.toBeNull();

  return area as HTMLElement;
}

describe('NewOrderPage — Create New Retailer footer', () => {
  beforeEach(() => {
    apiGet.mockReset();
    apiList.mockReset();
    useAuth.setState({
      status: 'authenticated',
      user: {
        id: 'u1', tenantId: 't1', name: 'Exec', email: 'e@x.test', phone: null,
        role: 'SALES_EXECUTIVE', status: 'ACTIVE', avatarUrl: null, mustChangePassword: false,
      },
    });
    act(() => i18n.useLanguage.setState({ lang: 'en', explicit: false }));
    apiList.mockResolvedValue(EMPTY_PRODUCTS);
    apiGet.mockImplementation((url: string) => {
      if (url === '/retailers/options') return Promise.resolve(MANY_RETAILERS);

      return Promise.resolve({});
    });
  });

  it('1. the button is outside the scrolling list, in the same bordered box, after the list', async () => {
    setup();
    await screen.findByRole('button', { name: /Shop 40\b/ });

    const area = scrollArea();
    const button = createButton();
    expect(area).toHaveClass('max-h-56');
    expect(area.contains(button)).toBe(false);
    expect(button.parentElement).toBe(area.parentElement);
    expect(area.parentElement).toHaveClass('border');
    expect(area.nextElementSibling).toBe(button);
    expect(button).toHaveClass('shrink-0');
    // The search field stays above the box, outside it.
    expect(area.parentElement!.contains(screen.getByLabelText('Search retailers'))).toBe(false);
  });

  it('2. stays outside the list while searching, and visible when no shop matches', async () => {
    const user = userEvent.setup();
    setup();
    await screen.findByRole('button', { name: /Shop 40\b/ });

    await user.type(screen.getByLabelText('Search retailers'), 'Shop 1');
    await waitFor(() => expect(screen.queryByRole('button', { name: /Shop 2\b/ })).toBeNull());
    expect(scrollArea().contains(createButton())).toBe(false);

    await user.clear(screen.getByLabelText('Search retailers'));
    await user.type(screen.getByLabelText('Search retailers'), 'zzz-no-such-shop');
    expect(await screen.findByText('No shop matches "zzz-no-such-shop".')).toBeInTheDocument();
    expect(createButton()).toBeVisible();
    expect(screen.getByText('No shop matches "zzz-no-such-shop".').closest('.overflow-y-auto')!.contains(createButton())).toBe(false);
  });

  it('3. is available while the list is still loading', async () => {
    apiGet.mockImplementation((url: string) => (url === '/retailers/options' ? new Promise(() => {}) : Promise.resolve({})));
    setup();
    expect(await screen.findByText('Loading retailers…')).toBeInTheDocument();
    expect(createButton()).toBeInTheDocument();
  });

  it('4. keeps the existing action: opens the New retailer dialog', async () => {
    const user = userEvent.setup();
    setup();
    await screen.findByRole('button', { name: /Shop 40\b/ });

    await user.click(createButton());
    expect(await screen.findByRole('dialog', { name: 'New retailer' })).toBeInTheDocument();
  });

  it('5. a new search term scrolls the list back to the top; clearing the search does too', async () => {
    const user = userEvent.setup();
    setup();
    await screen.findByRole('button', { name: /Shop 40\b/ });

    const area = scrollArea();
    area.scrollTop = 600;
    await user.type(screen.getByLabelText('Search retailers'), 'Shop');
    await waitFor(() => expect(area.scrollTop).toBe(0));

    area.scrollTop = 400;
    await user.clear(screen.getByLabelText('Search retailers'));
    await waitFor(() => expect(area.scrollTop).toBe(0));
    expect(screen.getByRole('button', { name: /Shop 40\b/ })).toBeInTheDocument();
    expect(area.contains(createButton())).toBe(false);
  });

  it('6. selection is unchanged: picking a shop without a search term keeps the list where it is', async () => {
    const user = userEvent.setup();
    setup();
    await screen.findByRole('button', { name: /Shop 40\b/ });

    const area = scrollArea();
    area.scrollTop = 500;
    await user.click(screen.getByRole('button', { name: /Shop 30\b/ }));
    expect(screen.getByRole('button', { name: /Shop 30\b/ })).toHaveClass('bg-primary/5');
    await new Promise((resolve) => setTimeout(resolve, 400));
    expect(area.scrollTop).toBe(500);
    expect(screen.getByRole('button', { name: 'Take Order' })).toBeEnabled();
  });

  it('7. picking a shop from a search clears the search and shows the full list from the top', async () => {
    const user = userEvent.setup();
    setup();
    await screen.findByRole('button', { name: /Shop 40\b/ });

    await user.type(screen.getByLabelText('Search retailers'), 'Shop 3');
    await waitFor(() => expect(screen.queryByRole('button', { name: /Shop 2\b/ })).toBeNull());
    const area = scrollArea();
    area.scrollTop = 200;
    await user.click(screen.getByRole('button', { name: /Shop 35\b/ }));
    expect(screen.getByLabelText('Search retailers')).toHaveValue('');
    await waitFor(() => expect(screen.getByRole('button', { name: /Shop 2\b/ })).toBeInTheDocument());
    expect(scrollArea().scrollTop).toBe(0);
    expect(screen.getByRole('button', { name: /Shop 35\b/ })).toHaveClass('bg-primary/5');
  });

  it.each([
    ['hi', 'नई दुकान जोड़ें', '"zzz" से कोई दुकान नहीं मिली।'],
    ['mr', 'नवीन दुकान जोडा', '"zzz" शी जुळणारे दुकान नाही.'],
  ] as const)('8. %s: the translated footer is outside the list, visible with no match, and opens the dialog', async (lang, label, noMatch) => {
    const user = userEvent.setup();
    act(() => i18n.useLanguage.setState({ lang, explicit: true }));
    setup();
    await screen.findByRole('button', { name: /Shop 40\b/ });

    const footer = screen.getByRole('button', { name: new RegExp(label) });
    expect(scrollArea().contains(footer)).toBe(false);
    expect(scrollArea().nextElementSibling).toBe(footer);

    scrollArea().scrollTop = 500;
    await user.type(document.getElementById('retailer-search')!, 'zzz');
    expect(await screen.findByText(noMatch)).toBeInTheDocument();
    expect(scrollArea().scrollTop).toBe(0);
    expect(screen.getByRole('button', { name: new RegExp(label) })).toBeVisible();

    await user.click(screen.getByRole('button', { name: new RegExp(label) }));
    expect(await screen.findByRole('dialog')).toBeInTheDocument();
  });
});
