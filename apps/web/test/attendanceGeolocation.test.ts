import { beforeEach, describe, expect, it, vi } from 'vitest';

/**
 * GPS error UX fix: getAttendanceGpsPosition() used to collapse every
 * failure into a bare `null`, which is why AttendancePage could only ever
 * show one generic toast ("Could not determine location") regardless of
 * whether the cause was a denied permission, an unavailable fix, a timeout,
 * or an unsupported browser. It now returns a discriminated result so the
 * caller can tell those apart and say something a Sales Executive can act on.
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
        success({ coords: coords(overrides), timestamp: 1_700_000_000_000, toJSON() { return this; } } as GeolocationPosition);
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

const {
  getAttendanceGpsPosition,
  ATTENDANCE_GPS_ERROR_MESSAGES,
} = await import('@/lib/attendanceGeolocation');

describe('getAttendanceGpsPosition', () => {
  const originalGeolocation = globalThis.navigator.geolocation;

  beforeEach(() => {
    Object.defineProperty(globalThis.navigator, 'geolocation', {
      configurable: true,
      value: originalGeolocation,
    });
  });

  it('1. successful geolocation resolves ok:true with the reading, unchanged shape', async () => {
    mockGeolocationSuccess();

    const result = await getAttendanceGpsPosition();

    expect(result).toEqual({
      ok: true,
      position: {
        latitude: 18.52043,
        longitude: 73.856743,
        accuracy: 15.5,
        locationTimestamp: new Date(1_700_000_000_000).toISOString(),
      },
    });
  });

  it('2. permission denied resolves ok:false with reason "permission_denied"', async () => {
    mockGeolocationError(1);

    const result = await getAttendanceGpsPosition();

    expect(result).toEqual({ ok: false, reason: 'permission_denied' });
  });

  it('3. position unavailable resolves ok:false with reason "position_unavailable"', async () => {
    mockGeolocationError(2);

    const result = await getAttendanceGpsPosition();

    expect(result).toEqual({ ok: false, reason: 'position_unavailable' });
  });

  it('4. timeout resolves ok:false with reason "timeout"', async () => {
    mockGeolocationError(3);

    const result = await getAttendanceGpsPosition();

    expect(result).toEqual({ ok: false, reason: 'timeout' });
  });

  it('5. geolocation unsupported by the browser resolves ok:false with reason "unsupported"', async () => {
    mockGeolocationUnsupported();

    const result = await getAttendanceGpsPosition();

    expect(result).toEqual({ ok: false, reason: 'unsupported' });
  });

  it('every failure reason maps to a distinct, non-empty message', () => {
    const reasons = ['permission_denied', 'position_unavailable', 'timeout', 'unsupported'] as const;
    const messages = reasons.map((reason) => ATTENDANCE_GPS_ERROR_MESSAGES[reason]);

    for (const message of messages) {
      expect(message.length).toBeGreaterThan(0);
    }
    // No two reasons collapse back onto the same generic string.
    expect(new Set(messages).size).toBe(reasons.length);
  });
});
