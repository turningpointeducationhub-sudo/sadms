import axios, { AxiosError } from 'axios';
import type { InternalAxiosRequestConfig } from 'axios';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import {
  api, clearSession, getAccessToken, restoreSession, setAccessToken,
} from '@/lib/api';

/**
 * SADMS Mobile Session Restore / Upload Race fix.
 *
 * Root cause (proven separately against the pre-fix code): the request
 * interceptor attached the in-memory access token if present and otherwise
 * sent the request unauthenticated — with zero awareness of a restore
 * already exchanging the refresh cookie for a new one. A request built in
 * that window (a mobile camera/gallery upload firing the instant the app
 * resumes) went out with no Authorization header at all, which the backend
 * correctly — but confusingly, from the user's side — rejects.
 *
 * The fix unifies what used to be two independent, uncoordinated paths to
 * POST /auth/refresh (auth.ts's own call, and api.ts's 401-retry) into one
 * single-flight `restoreSession()`, and has the request interceptor join (or
 * start) that same promise whenever it finds the token missing.
 */

function mockApiAdapter() {
  const seen: InternalAxiosRequestConfig[] = [];

  api.defaults.adapter = async (config) => {
    seen.push(config as InternalAxiosRequestConfig);

    return {
      data: { success: true, data: { url: '/files/x.jpg', bytes: 1, format: 'JPEG' } },
      status: 200,
      statusText: 'OK',
      headers: {},
      config: config as InternalAxiosRequestConfig,
    };
  };

  return seen;
}

function uploadBody(): FormData {
  const body = new FormData();
  body.append('file', new Blob([new Uint8Array([1, 2, 3])], { type: 'image/jpeg' }), 'shop.jpg');

  return body;
}

/** Lets any already-scheduled setTimeout(0) (pendingRestore's own cleanup) run. */
async function flushMacrotask() {
  await new Promise((resolve) => setTimeout(resolve, 0));
}

describe('session-restore race — api.ts coordination', () => {
  beforeEach(async () => {
    // pendingRestore (module-private in api.ts) clears itself via a
    // setTimeout(0) once a restore settles. Letting that macrotask run
    // before each test starts keeps one test's in-flight restore from
    // leaking into the next.
    await flushMacrotask();
    api.defaults.adapter = undefined;
    setAccessToken(null);
  });

  afterEach(() => {
    vi.restoreAllMocks();
  });

  it('1. sends normally when a token is already present — no behavioural change', async () => {
    setAccessToken('good-token');
    const refreshSpy = vi.spyOn(axios, 'post');
    const seen = mockApiAdapter();

    await api.get('/products');

    expect(seen[0]!.headers.Authorization).toBe('Bearer good-token');
    expect(refreshSpy).not.toHaveBeenCalled();
  });

  it('2 & 3. a request made while restore is in flight waits, then sends with the recovered token', async () => {
    let resolveRefresh!: (value: unknown) => void;
    const refreshCall = new Promise((resolve) => {
      resolveRefresh = resolve;
    });
    const refreshSpy = vi.spyOn(axios, 'post').mockReturnValueOnce(refreshCall as never);
    const seen = mockApiAdapter();

    // Started, not awaited — mirrors auth.ts's boot restore() already
    // running when the request below is built.
    const restoring = restoreSession();

    const uploaded = api.post('/files/images', uploadBody());

    // The upload must not have gone out yet: restore has not resolved.
    await Promise.resolve();
    await Promise.resolve();
    expect(seen).toHaveLength(0);

    resolveRefresh({
      data: { success: true, data: { accessToken: 'recovered-token', user: { id: 'u1' } } },
    });

    await uploaded;
    await restoring;

    expect(refreshSpy).toHaveBeenCalledTimes(1);
    expect(seen).toHaveLength(1);
    expect(seen[0]!.url).toBe('/files/images');
    expect(seen[0]!.headers.Authorization).toBe('Bearer recovered-token');
    expect(getAccessToken()).toBe('recovered-token');
  });

  it('4. restore failing sends the queued request through unauthenticated, without hanging', async () => {
    vi.spyOn(axios, 'post').mockRejectedValueOnce(new Error('refresh cookie invalid'));
    const seen = mockApiAdapter();

    await api.get('/products');

    expect(seen).toHaveLength(1);
    expect(seen[0]!.headers.Authorization).toBeUndefined();
    expect(getAccessToken()).toBeNull();
  });

  it('5. five simultaneous protected requests with a null token share exactly ONE refresh call', async () => {
    let resolveRefresh!: (value: unknown) => void;
    const refreshCall = new Promise((resolve) => {
      resolveRefresh = resolve;
    });
    const refreshSpy = vi.spyOn(axios, 'post').mockReturnValueOnce(refreshCall as never);
    const seen = mockApiAdapter();

    const requests = [
      api.get('/a'), api.get('/b'), api.get('/c'), api.get('/d'), api.get('/e'),
    ];

    await Promise.resolve();
    await Promise.resolve();
    expect(seen).toHaveLength(0); // none fired yet — all waiting on the one restore

    resolveRefresh({
      data: { success: true, data: { accessToken: 'shared-token', user: { id: 'u1' } } },
    });

    await Promise.all(requests);

    expect(refreshSpy).toHaveBeenCalledTimes(1);
    expect(seen).toHaveLength(5);
    for (const config of seen) {
      expect(config.headers.Authorization).toBe('Bearer shared-token');
    }
  });

  it('11. an expired token still refreshes and retries exactly once on a 401', async () => {
    setAccessToken('stale-token');
    const refreshSpy = vi.spyOn(axios, 'post').mockResolvedValueOnce({
      data: { success: true, data: { accessToken: 'renewed-token', user: { id: 'u1' } } },
    } as never);

    let calls = 0;
    api.defaults.adapter = async (config) => {
      calls += 1;
      const auth = (config as InternalAxiosRequestConfig).headers.Authorization;

      if (auth === 'Bearer stale-token') {
        throw new AxiosError(
          'Unauthorized', 'ERR_BAD_REQUEST', config as InternalAxiosRequestConfig, undefined,
          {
            status: 401, statusText: 'Unauthorized', data: {}, headers: {},
            config: config as InternalAxiosRequestConfig,
          },
        );
      }

      return {
        data: { success: true, data: [] }, status: 200, statusText: 'OK', headers: {},
        config: config as InternalAxiosRequestConfig,
      };
    };

    const response = await api.get('/products');

    expect(calls).toBe(2); // one 401, one retry — never more
    expect(refreshSpy).toHaveBeenCalledTimes(1);
    expect(response.status).toBe(200);
    expect(getAccessToken()).toBe('renewed-token');
  });

  it('12. /auth/refresh itself returning 401 does not recursively refresh', async () => {
    setAccessToken('stale-token');

    api.defaults.adapter = async (config) => {
      throw new AxiosError(
        'Unauthorized', 'ERR_BAD_REQUEST', config as InternalAxiosRequestConfig, undefined,
        {
          status: 401, statusText: 'Unauthorized', data: {}, headers: {},
          config: config as InternalAxiosRequestConfig,
        },
      );
    };

    let refreshAttempts = 0;
    vi.spyOn(axios, 'post').mockImplementation(async () => {
      refreshAttempts += 1;

      throw new AxiosError('Unauthorized', 'ERR_BAD_REQUEST', undefined, undefined, {
        status: 401, statusText: 'Unauthorized', data: {}, headers: {},
      } as never);
    });

    await expect(api.get('/products')).rejects.toThrow();

    // Exactly one refresh attempt for the one 401 — no cascading retries.
    expect(refreshAttempts).toBe(1);
  });

  it('14. logout voids a still-in-flight restore so it cannot silently re-authenticate afterwards', async () => {
    let resolveRefresh!: (value: unknown) => void;
    const refreshCall = new Promise((resolve) => {
      resolveRefresh = resolve;
    });
    vi.spyOn(axios, 'post').mockReturnValueOnce(refreshCall as never);

    const restoring = restoreSession(); // e.g. boot restore(), still pending

    clearSession(); // user logs out (or is logged out) before it resolves

    resolveRefresh({
      data: { success: true, data: { accessToken: 'late-token', user: { id: 'u1' } } },
    });

    const result = await restoring;

    expect(result).toBeNull(); // discarded, not applied
    expect(getAccessToken()).toBeNull(); // logout's null was not overwritten
  });

  it('regression: upload fired the instant restore starts is sent ONCE, with the restored token', async () => {
    // The exact sequence from the ticket: authenticated, then only the
    // in-memory token is cleared (cookie/session stays valid), a delayed
    // /auth/refresh starts, and the upload fires immediately after.
    setAccessToken('was-authenticated');
    setAccessToken(null);

    let resolveRefresh!: (value: unknown) => void;
    const refreshCall = new Promise((resolve) => {
      resolveRefresh = resolve;
    });
    const refreshSpy = vi.spyOn(axios, 'post').mockReturnValueOnce(refreshCall as never);
    const seen = mockApiAdapter();

    void restoreSession(); // "start a delayed /auth/refresh"

    const upload = api.post('/files/images', uploadBody()); // "immediately trigger POST /files/images"

    await flushMacrotask();
    expect(seen).toHaveLength(0); // must not have gone out unauthenticated

    resolveRefresh({ // "resolve refresh"
      data: { success: true, data: { accessToken: 'restored-token', user: { id: 'u1' } } },
    });

    await upload;

    expect(refreshSpy).toHaveBeenCalledTimes(1);
    expect(seen).toHaveLength(1); // sent exactly once
    expect(seen[0]!.url).toBe('/files/images');
    expect(seen[0]!.headers.Authorization).toBe('Bearer restored-token');
  });
});

describe('session-restore race — token storage model', () => {
  // jsdom's storage APIs are unavailable under this project's default (opaque)
  // test origin, so this is asserted at the source level instead of by
  // spying on browser storage — which is the more direct proof anyway: it
  // fails the moment anyone adds a `localStorage`/`sessionStorage` write for
  // the token, in either file this fix touched, rather than only catching it
  // if a test happens to exercise that exact code path.
  it('17 & 18. api.ts and auth.ts never reference localStorage or sessionStorage', async () => {
    const fs = await import('node:fs/promises');
    const path = await import('node:path');
    const root = path.resolve(__dirname, '..', 'src');

    for (const file of ['lib/api.ts', 'store/auth.ts']) {
      const source = await fs.readFile(path.join(root, file), 'utf8');

      // Matches actual property/method access (`localStorage.setItem(...)`),
      // not the doc comment's prose mention of "never in localStorage."
      expect(source, `${file} must not touch localStorage`).not.toMatch(/localStorage\.\w/);
      expect(source, `${file} must not touch sessionStorage`).not.toMatch(/sessionStorage\.\w/);
    }
  });
});
