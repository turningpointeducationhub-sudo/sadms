import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { act, render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import * as React from 'react';
import { MemoryRouter } from 'react-router-dom';
import { toast } from 'sonner';
import { beforeEach, describe, expect, it, vi } from 'vitest';

/**
 * GPS error UX fix: "Punch in with selfie" used to gate on a bare null from
 * getAttendanceGpsPosition() and show one generic toast for every failure
 * cause. This verifies AttendancePage now surfaces the specific, actionable
 * message per failure reason, and that a successful fix still opens the
 * selfie camera exactly as before — the success path is unchanged.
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
      watchPosition: vi.fn(),
      clearWatch: vi.fn(),
    },
  });
}

function mockGeolocationError(code: number) {
  Object.defineProperty(globalThis.navigator, 'geolocation', {
    configurable: true,
    value: {
      getCurrentPosition: (_success: PositionCallback, error: ErrorCallback) => {
        error({
          code,
          message: 'mock geolocation error',
          PERMISSION_DENIED: 1,
          POSITION_UNAVAILABLE: 2,
          TIMEOUT: 3,
        } as GeolocationPositionError);
      },
      watchPosition: vi.fn(),
      clearWatch: vi.fn(),
    },
  });
}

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

vi.mock('sonner', () => ({
  toast: { success: vi.fn(), error: vi.fn() },
}));

const { AttendancePage } = await import('@/pages/AttendancePage');
const { useAuth } = await import('@/store/auth');

const executiveUser = {
  id: 'u1', tenantId: 't1', name: 'Test Executive', email: 'exec1@example.test',
  phone: '9123456789', role: 'SALES_EXECUTIVE' as const, status: 'ACTIVE' as const,
  avatarUrl: null, mustChangePassword: false, salesExecutiveId: 'se1', retailerId: null,
};

const todayResponse = {
  businessDate: '2026-09-04',
  attendance: null,
  target: null,
  todaysBeats: [],
  defaultBeat: null,
  activeBeat: null,
};

function setup() {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });

  return render(
    <QueryClientProvider client={client}>
      <MemoryRouter initialEntries={['/attendance']}>
        <AttendancePage />
      </MemoryRouter>
    </QueryClientProvider>,
  );
}

describe('AttendancePage — GPS-gated punch, specific error messaging', () => {
  beforeEach(() => {
    apiGet.mockReset();
    apiList.mockReset();
    vi.mocked(toast.error).mockClear();
    vi.mocked(toast.success).mockClear();

    apiGet.mockImplementation((url: string) =>
      url === '/attendance/today' ? Promise.resolve(todayResponse) : Promise.resolve([]));
    apiList.mockResolvedValue({ data: [], meta: { page: 1, perPage: 25, total: 0, totalPages: 0 } });

    act(() => {
      useAuth.setState({ user: executiveUser, status: 'authenticated' });
    });
  });

  it('6a. permission denied shows the specific permission message, not the old generic one', async () => {
    mockGeolocationError(1);
    setup();

    await userEvent.click(await screen.findByRole('button', { name: /punch in with selfie/i }));

    expect(toast.error).toHaveBeenCalledWith(
      'Location permission is blocked. Please allow precise location for SADMS in your browser settings and try again.',
    );
    expect(toast.error).not.toHaveBeenCalledWith('Could not determine location');
    expect(screen.queryByText(/punch-in selfie/i)).not.toBeInTheDocument();
  });

  it('6b. position unavailable shows the GPS/Location Accuracy message', async () => {
    mockGeolocationError(2);
    setup();

    await userEvent.click(await screen.findByRole('button', { name: /punch in with selfie/i }));

    expect(toast.error).toHaveBeenCalledWith(
      'Your phone could not determine your location. Turn on Location/GPS and Google Location Accuracy, then try again.',
    );
  });

  it('6c. timeout shows the open area / window message', async () => {
    mockGeolocationError(3);
    setup();

    await userEvent.click(await screen.findByRole('button', { name: /punch in with selfie/i }));

    expect(toast.error).toHaveBeenCalledWith(
      'Location detection took too long. Move to an open area or near a window and try again.',
    );
  });

  it('6d. unsupported browser shows the browser-upgrade message', async () => {
    Object.defineProperty(globalThis.navigator, 'geolocation', { configurable: true, value: undefined });
    setup();

    await userEvent.click(await screen.findByRole('button', { name: /punch in with selfie/i }));

    expect(toast.error).toHaveBeenCalledWith(
      'Location services are not supported by this browser. Please use an updated Chrome browser.',
    );
  });

  it('7. success path is unchanged: a GPS fix still opens the punch-in selfie camera', async () => {
    mockGeolocationSuccess();
    setup();

    await userEvent.click(await screen.findByRole('button', { name: /punch in with selfie/i }));

    expect(await screen.findByText(/punch-in selfie/i)).toBeInTheDocument();
    expect(toast.error).not.toHaveBeenCalled();
  });
});
