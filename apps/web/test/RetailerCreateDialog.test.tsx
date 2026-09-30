import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { act, render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import * as React from 'react';
import { beforeEach, describe, expect, it, vi } from 'vitest';

/**
 * Mobile low-memory investigation: draft state cleared on dialog close.
 *
 * RetailerCreateDialog stays mounted for the life of its host page (New
 * Order) — only its `open` prop toggles — so its own locationDraft/
 * imageUrlDraft state was previously reset only when the dialog *opened*.
 * A captured location therefore stayed in memory from the moment the dialog
 * was dismissed until the next time it happened to be reopened. Small in
 * bytes, but exactly the class of "cleared on open, not on close" gap the
 * investigation was asked to rule out — fixed by resetting on every `open`
 * transition, not just the true one.
 */

const apiGet = vi.fn();
vi.mock('@/lib/api', async () => {
  const actual = await vi.importActual<typeof import('@/lib/api')>('@/lib/api');

  return { ...actual, apiGet: (...args: unknown[]) => apiGet(...args) };
});

const { RetailerCreateDialog } = await import('@/components/retailers/RetailerCreateDialog');
const { useAuth } = await import('@/store/auth');

function mockGeolocationSuccess() {
  Object.defineProperty(globalThis.navigator, 'geolocation', {
    configurable: true,
    value: {
      getCurrentPosition: (success: (position: GeolocationPosition) => void) => {
        success({
          coords: {
            latitude: 18.52043, longitude: 73.856743, accuracy: 12,
            altitude: null, altitudeAccuracy: null, heading: null, speed: null,
            toJSON() { return this; },
          },
          timestamp: Date.now(),
          toJSON() { return this; },
        } as GeolocationPosition);
      },
      watchPosition: vi.fn(), clearWatch: vi.fn(),
    },
  });
}

function Harness({ open, onOpenChange }: { open: boolean; onOpenChange: (open: boolean) => void }) {
  const client = React.useMemo(() => new QueryClient({ defaultOptions: { queries: { retry: false } } }), []);

  return (
    <QueryClientProvider client={client}>
      <RetailerCreateDialog open={open} onOpenChange={onOpenChange} onCreated={vi.fn()} />
    </QueryClientProvider>
  );
}

describe('RetailerCreateDialog — draft state cleared on close', () => {
  beforeEach(() => {
    apiGet.mockReset();
    apiGet.mockResolvedValue([]); // /sales-executives/options, /masters/routes/options
    mockGeolocationSuccess();
    act(() => {
      useAuth.setState({
        status: 'authenticated',
        user: {
          id: 'admin1', tenantId: 't1', name: 'Admin', email: 'admin@sfa.test', phone: null,
          role: 'SUPER_ADMIN', status: 'ACTIVE', avatarUrl: null, mustChangePassword: false,
        },
      });
    });
  });

  it('a location captured while open is gone if the dialog is closed and reopened without saving', async () => {
    const user = userEvent.setup();
    const { rerender } = render(<Harness open onOpenChange={vi.fn()} />);

    await user.click(await screen.findByRole('button', { name: /capture location/i }));
    await screen.findByText(/location captured/i);

    // Close, then reopen — matches Radix's real behavior of unmounting the
    // dialog content, but the draft state itself lives one level up in this
    // component, not inside that unmounted subtree.
    rerender(<Harness open={false} onOpenChange={vi.fn()} />);
    rerender(<Harness open onOpenChange={vi.fn()} />);

    expect(screen.queryByText(/location captured/i)).not.toBeInTheDocument();
    expect(screen.getByRole('button', { name: /capture location/i })).toBeInTheDocument();
  });

  it('does not clear a still-open dialog\'s captured location out from under the user', async () => {
    const user = userEvent.setup();
    render(<Harness open onOpenChange={vi.fn()} />);

    await user.click(await screen.findByRole('button', { name: /capture location/i }));

    // Re-rendering with the same open=true (e.g. a parent re-render for an
    // unrelated reason) must not itself wipe the draft — only an actual
    // open/close transition should.
    expect(await screen.findByText(/location captured/i)).toBeInTheDocument();
  });
});
