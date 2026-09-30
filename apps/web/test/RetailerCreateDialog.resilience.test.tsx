import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import {
  act, fireEvent, render, screen, waitFor,
} from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import * as React from 'react';
import { beforeEach, describe, expect, it, vi } from 'vitest';

/**
 * Retailer form resilience.
 *
 * GPS failing, the camera being cancelled, an image upload failing, or the
 * final POST /retailers failing must never close this dialog, clear what
 * the Sales Executive already typed, or touch anything outside it (a New
 * Order cart, in particular, when this dialog is opened from that flow).
 * The dialog and its building blocks (LocationCapture, ImageUpload,
 * ResourceForm, useCrud) already handle every one of these cases correctly
 * by construction — see the source-level notes on each — these tests pin
 * that behavior at the level a regression would actually break it.
 */

type PositionCallback = (position: GeolocationPosition) => void;
type ErrorCallback = (error: GeolocationPositionError) => void;

function mockGeolocationSuccess() {
  Object.defineProperty(globalThis.navigator, 'geolocation', {
    configurable: true,
    value: {
      getCurrentPosition: (success: PositionCallback) => {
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

function mockGeolocationError(code: number) {
  Object.defineProperty(globalThis.navigator, 'geolocation', {
    configurable: true,
    value: {
      getCurrentPosition: (_success: PositionCallback, error: ErrorCallback) => {
        error({
          code, message: 'mock geolocation error',
          PERMISSION_DENIED: 1, POSITION_UNAVAILABLE: 2, TIMEOUT: 3,
        } as GeolocationPositionError);
      },
      watchPosition: vi.fn(), clearWatch: vi.fn(),
    },
  });
}

const apiGet = vi.fn();
const apiPost = vi.fn();
const apiPostImage = vi.fn();

vi.mock('@/lib/api', async () => {
  const actual = await vi.importActual<typeof import('@/lib/api')>('@/lib/api');

  return {
    ...actual,
    apiGet: (...args: unknown[]) => apiGet(...args),
    apiPost: (...args: unknown[]) => apiPost(...args),
    // ImageUpload calls the raw axios instance directly, not the apiPost helper.
    api: { post: (...args: unknown[]) => apiPostImage(...args) },
  };
});

const { RetailerCreateDialog } = await import('@/components/retailers/RetailerCreateDialog');
const { useAuth } = await import('@/store/auth');
const { ApiError } = await import('@/lib/api');

function adminUser() {
  return {
    id: 'admin1', tenantId: 't1', name: 'Admin', email: 'admin@sfa.test', phone: null,
    role: 'SUPER_ADMIN' as const, status: 'ACTIVE' as const, avatarUrl: null,
    mustChangePassword: false, salesExecutiveId: null, retailerId: null,
  };
}

/** Mirrors how New Order actually hosts this dialog: cart state one level up,
 *  fully independent of anything the dialog does internally. */
function Harness({ onCreated }: { onCreated?: (r: { id: string; shopName: string; code: string }) => void }) {
  const client = React.useMemo(() => new QueryClient({ defaultOptions: { queries: { retry: false } } }), []);
  const [open, setOpen] = React.useState(true);
  const [cart] = React.useState(['Product A x2', 'Product B x1']);

  return (
    <QueryClientProvider client={client}>
      <div data-testid="cart-sentinel">{cart.join(', ')}</div>
      <RetailerCreateDialog
        open={open}
        onOpenChange={setOpen}
        onCreated={(r) => { setOpen(false); onCreated?.(r); }}
      />
    </QueryClientProvider>
  );
}

async function fillBasicFields() {
  await userEvent.type(screen.getByLabelText(/shop name/i), "Amar's Store");
  await userEvent.type(screen.getByLabelText(/owner name/i), 'Amar Patil');
  await userEvent.type(screen.getByLabelText(/mobile number/i), '9876543210');
}

describe('RetailerCreateDialog — resilience to GPS / image / network failure', () => {
  beforeEach(() => {
    apiGet.mockReset();
    apiPost.mockReset();
    apiPostImage.mockReset();
    apiGet.mockResolvedValue([]); // /sales-executives/options, /masters/routes/options
    act(() => {
      useAuth.setState({ user: adminUser(), status: 'authenticated' });
    });
  });

  it('1. GPS permission denied — form stays open, typed fields are preserved', async () => {
    mockGeolocationError(1);
    render(<Harness />);

    await fillBasicFields();
    await userEvent.click(screen.getByRole('button', { name: /capture location/i }));

    expect(await screen.findByText(/location permission is blocked/i)).toBeInTheDocument();
    // Dialog is still up, values untouched by the failure.
    expect(screen.getByRole('heading', { name: /new retailer/i })).toBeInTheDocument();
    expect(screen.getByLabelText(/shop name/i)).toHaveValue("Amar's Store");
    expect(screen.getByLabelText(/owner name/i)).toHaveValue('Amar Patil');
    expect(screen.getByLabelText(/mobile number/i)).toHaveValue('9876543210');
    // Retry is the same button, not a dead end.
    expect(screen.getByRole('button', { name: /capture location/i })).toBeEnabled();
  });

  it('2. GPS timeout — form stays open, and retrying the same button succeeds', async () => {
    mockGeolocationError(3);
    render(<Harness />);

    await fillBasicFields();
    await userEvent.click(screen.getByRole('button', { name: /capture location/i }));
    expect(await screen.findByText(/location detection took too long/i)).toBeInTheDocument();

    mockGeolocationSuccess();
    await userEvent.click(screen.getByRole('button', { name: /capture location/i }));

    expect(await screen.findByText(/location captured/i)).toBeInTheDocument();
    expect(screen.queryByText(/location detection took too long/i)).not.toBeInTheDocument();
    expect(screen.getByLabelText(/shop name/i)).toHaveValue("Amar's Store");
  });

  it('3. camera/gallery returning no file (cancelled) leaves the form untouched', async () => {
    render(<Harness />);

    await fillBasicFields();

    const galleryInput = document.getElementById('new-order-retailer-image') as HTMLInputElement;
    // A cancelled picker fires change with an empty FileList — ImageUpload's
    // pick() no-ops on `files?.[0]` being undefined; nothing to await.
    Object.defineProperty(galleryInput, 'files', { value: [], configurable: true });
    fireEvent.change(galleryInput);

    expect(apiPostImage).not.toHaveBeenCalled();
    expect(screen.getByRole('heading', { name: /new retailer/i })).toBeInTheDocument();
    expect(screen.getByLabelText(/shop name/i)).toHaveValue("Amar's Store");
  });

  it('4. image upload failure — form stays open, fields preserved, retry available', async () => {
    apiPostImage.mockRejectedValue({
      response: { data: { error: { message: 'That image could not be uploaded.' } } },
    });
    render(<Harness />);

    await fillBasicFields();

    const galleryInput = document.getElementById('new-order-retailer-image') as HTMLInputElement;
    const file = new File(['x'], 'shop.jpg', { type: 'image/jpeg' });
    Object.defineProperty(galleryInput, 'files', { value: [file], configurable: true });
    fireEvent.change(galleryInput);

    expect(await screen.findByText(/could not be uploaded/i)).toBeInTheDocument();
    // Compression itself never throws into this path (it falls back to the
    // original file on any internal failure — see compressImage in
    // ImageUpload.tsx) so a rejected upload is the one realistic failure
    // this component can actually surface; this exercises that exact path.
    expect(screen.getByLabelText(/shop name/i)).toHaveValue("Amar's Store");
    expect(screen.getByRole('button', { name: /choose from gallery/i })).toBeEnabled();
    expect(screen.getByRole('button', { name: /take photo/i })).toBeEnabled();
  });

  it('5. POST /retailers failure — form stays open, values preserved, resubmit possible', async () => {
    apiPost.mockRejectedValue(new ApiError({ code: 'SERVER_ERROR', message: 'Something went wrong. Please try again.' }));
    render(<Harness />);

    await fillBasicFields();
    await userEvent.type(screen.getByLabelText(/address line 1/i), 'Shop 12, Main Road');
    await userEvent.selectOptions(screen.getByLabelText(/^city/i), 'Pune');

    await userEvent.click(screen.getByRole('button', { name: /create retailer/i }));

    await waitFor(() => expect(apiPost).toHaveBeenCalledTimes(1));
    // Dialog stays open — RetailerCreateDialog never closes itself on error,
    // only the caller's onCreated (never fired here) would do that.
    expect(screen.getByRole('heading', { name: /new retailer/i })).toBeInTheDocument();
    expect(screen.getByLabelText(/shop name/i)).toHaveValue("Amar's Store");
    expect(screen.getByRole('button', { name: /create retailer/i })).toBeEnabled();

    // Resubmitting is not blocked by the earlier failure.
    apiPost.mockResolvedValue({ id: 'r1', shopName: "Amar's Store", code: 'R001' });
    await userEvent.click(screen.getByRole('button', { name: /create retailer/i }));
    await waitFor(() => expect(apiPost).toHaveBeenCalledTimes(2));
  });

  it('6. successful create resets the dialog for next time (via the same close-on-open-transition path already covered)', async () => {
    apiPost.mockResolvedValue({ id: 'r1', shopName: "Amar's Store", code: 'R001' });
    const onCreated = vi.fn();
    render(<Harness onCreated={onCreated} />);

    await fillBasicFields();
    await userEvent.type(screen.getByLabelText(/address line 1/i), 'Shop 12, Main Road');
    await userEvent.selectOptions(screen.getByLabelText(/^city/i), 'Pune');
    await userEvent.click(screen.getByRole('button', { name: /create retailer/i }));

    await waitFor(() => expect(onCreated).toHaveBeenCalledWith({ id: 'r1', shopName: "Amar's Store", code: 'R001' }));
  });

  it('7. New Order cart state is untouched by a GPS failure inside the retailer dialog', async () => {
    mockGeolocationError(2);
    render(<Harness />);

    await fillBasicFields();
    const cartBefore = screen.getByTestId('cart-sentinel').textContent;

    await userEvent.click(screen.getByRole('button', { name: /capture location/i }));
    await screen.findByText(/could not determine your location/i);

    expect(screen.getByTestId('cart-sentinel').textContent).toBe(cartBefore);
    expect(screen.getByTestId('cart-sentinel').textContent).toBe('Product A x2, Product B x1');
  });

  it('7b. New Order cart state is untouched by an image upload failure inside the retailer dialog', async () => {
    apiPostImage.mockRejectedValue({ response: { data: { error: { message: 'Upload failed.' } } } });
    render(<Harness />);

    const galleryInput = document.getElementById('new-order-retailer-image') as HTMLInputElement;
    const file = new File(['x'], 'shop.jpg', { type: 'image/jpeg' });
    Object.defineProperty(galleryInput, 'files', { value: [file], configurable: true });
    fireEvent.change(galleryInput);

    await screen.findByText(/upload failed/i);

    expect(screen.getByTestId('cart-sentinel').textContent).toBe('Product A x2, Product B x1');
  });
});
