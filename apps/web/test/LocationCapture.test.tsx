import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import * as React from 'react';
import { beforeEach, describe, expect, it, vi } from 'vitest';

/**
 * GPS capture crash — production root cause.
 *
 * On a real phone, the success state used to render AttendanceLocationLink's
 * root <div> (the map link + accuracy badge) inside a <p>. A <div> can never
 * legally nest inside a <p> — Chrome's HTML parser auto-closes the <p> the
 * instant it sees the <div>, so the live DOM no longer matches what React
 * believes it rendered. The very next reconciliation touching that subtree
 * (even something as small as the accuracy badge's own conditional render)
 * throws a DOMException — insertBefore/removeChild on a node that isn't
 * where React expects it — which is exactly what the global ErrorBoundary
 * was catching as "Something went wrong." jsdom's parser is lenient about
 * the same markup (a console warning, not a throw), which is why this only
 * ever showed up on real mobile Chrome and never in a dev build locally.
 *
 * Fixed by rendering that state in a <div>, matching every one of
 * AttendanceLocationLink's other call sites (AttendancePage, RetailersPage's
 * table column) — none of which ever put it inside a <p>, which is also why
 * Attendance never hit this.
 */

type PositionCallback = (position: GeolocationPosition) => void;
type ErrorCallback = (error: GeolocationPositionError) => void;

function coords(overrides: Partial<GeolocationCoordinates> = {}): GeolocationCoordinates {
  return {
    latitude: 18.52043,
    longitude: 73.856743,
    accuracy: 15.5,
    altitude: null,
    altitudeAccuracy: null,
    heading: null,
    speed: null,
    toJSON() { return this; },
    ...overrides,
  };
}

function mockGeolocationSuccess(overrides: Partial<GeolocationCoordinates> = {}) {
  Object.defineProperty(globalThis.navigator, 'geolocation', {
    configurable: true,
    value: {
      getCurrentPosition: (success: PositionCallback) => {
        success({ coords: coords(overrides), timestamp: Date.now(), toJSON() { return this; } } as GeolocationPosition);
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

function mockGeolocationUnsupported() {
  Object.defineProperty(globalThis.navigator, 'geolocation', {
    configurable: true,
    value: undefined,
  });
}

const { LocationCapture } = await import('@/components/forms/LocationCapture');
type CapturedLocation = import('@/components/forms/LocationCapture').CapturedLocation;

function Harness({ initial }: { initial?: CapturedLocation | null }) {
  const [value, setValue] = React.useState<CapturedLocation | null>(initial ?? null);

  return <LocationCapture value={value} onCapture={setValue} />;
}

describe('LocationCapture', () => {
  const originalGeolocation = globalThis.navigator.geolocation;

  beforeEach(() => {
    Object.defineProperty(globalThis.navigator, 'geolocation', {
      configurable: true,
      value: originalGeolocation,
    });
  });

  it('A. permission allowed: a successful capture renders the map link with no invalid DOM nesting', async () => {
    mockGeolocationSuccess();
    const consoleError = vi.spyOn(console, 'error').mockImplementation(() => {});

    const { container } = render(<Harness />);
    await userEvent.click(screen.getByRole('button', { name: /capture location/i }));

    await screen.findByText(/location captured/i);
    expect(screen.getByRole('link', { name: /view map/i })).toBeInTheDocument();

    // The exact regression: a <div> can never be a descendant of a <p>.
    expect(container.querySelectorAll('p div')).toHaveLength(0);
    expect(
      consoleError.mock.calls.some((call) => String(call[0]).includes('cannot appear as a descendant of')),
    ).toBe(false);

    consoleError.mockRestore();
  });

  it('B. permission denied: shows the specific, actionable message, not a crash', async () => {
    mockGeolocationError(1 /* PERMISSION_DENIED */);
    render(<Harness />);

    await userEvent.click(screen.getByRole('button', { name: /capture location/i }));

    expect(await screen.findByText(/location permission is blocked/i)).toBeInTheDocument();
  });

  it('C. permission prompt dismissed (same PERMISSION_DENIED path): recoverable, not a crash', async () => {
    mockGeolocationError(1);
    render(<Harness />);

    await userEvent.click(screen.getByRole('button', { name: /capture location/i }));

    expect(await screen.findByText(/allow precise location for sadms/i)).toBeInTheDocument();
  });

  it('D. GPS unavailable (POSITION_UNAVAILABLE): shows the specific message, not a crash', async () => {
    mockGeolocationError(2);
    render(<Harness />);

    await userEvent.click(screen.getByRole('button', { name: /capture location/i }));

    expect(await screen.findByText(/could not determine your location/i)).toBeInTheDocument();
  });

  it('E. timeout: shows the specific message, not a crash', async () => {
    mockGeolocationError(3);
    render(<Harness />);

    await userEvent.click(screen.getByRole('button', { name: /capture location/i }));

    expect(await screen.findByText(/location detection took too long/i)).toBeInTheDocument();
  });

  it('F. low accuracy value still renders (no unguarded numeric method on a missing value)', async () => {
    mockGeolocationSuccess({ accuracy: 0.4 });
    render(<Harness />);

    await userEvent.click(screen.getByRole('button', { name: /capture location/i }));

    expect(await screen.findByText(/±0 m/)).toBeInTheDocument();
  });

  it('geolocation unsupported by the browser: resolves to a specific visible error, not a crash', async () => {
    mockGeolocationUnsupported();
    render(<Harness />);

    await userEvent.click(screen.getByRole('button', { name: /capture location/i }));

    expect(await screen.findByText(/not supported by this browser/i)).toBeInTheDocument();
  });

  it('retry after failure succeeds and clears the error', async () => {
    mockGeolocationError(3);
    render(<Harness />);

    await userEvent.click(screen.getByRole('button', { name: /capture location/i }));
    await screen.findByText(/location detection took too long/i);

    mockGeolocationSuccess();
    await userEvent.click(screen.getByRole('button', { name: /capture location/i }));

    await screen.findByText(/location captured/i);
    expect(screen.queryByText(/location detection took too long/i)).not.toBeInTheDocument();
  });

  it('an already-captured value (e.g. loaded from a saved record) also renders with valid nesting', () => {
    const { container } = render(
      <Harness
        initial={{ latitude: 18.52043, longitude: 73.856743, accuracy: 12, locationCapturedAt: '2026-08-31T10:00:00Z' }}
      />,
    );

    expect(screen.getByText(/location captured/i)).toBeInTheDocument();
    expect(container.querySelectorAll('p div')).toHaveLength(0);
  });
});
