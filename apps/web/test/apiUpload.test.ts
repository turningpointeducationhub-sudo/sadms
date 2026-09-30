import type { InternalAxiosRequestConfig } from 'axios';
import { beforeEach, describe, expect, it } from 'vitest';
import { api, resolveImageUrl, setAccessToken } from '@/lib/api';

/**
 * Multipart uploads through the shared axios instance.
 *
 * The instance sets `Content-Type: application/json` as a default, and axios
 * applies that to FormData too rather than standing aside. The boundary is then
 * missing, the server's JSON body parser reads the image bytes, and the upload
 * fails with a parse error naming neither the file nor the field — which is
 * exactly how product image upload was broken while the API itself worked.
 *
 * The header is not visible in the UI, so nothing but a test like this catches
 * a regression here.
 */
describe('api instance — multipart handling', () => {
  /** Capture the outgoing config without a network call. */
  function capture() {
    const seen: InternalAxiosRequestConfig[] = [];

    api.defaults.adapter = async (config) => {
      seen.push(config as InternalAxiosRequestConfig);

      return {
        data: { success: true, data: {} },
        status: 200,
        statusText: 'OK',
        headers: {},
        config: config as InternalAxiosRequestConfig,
      };
    };

    return seen;
  }

  beforeEach(() => {
    api.defaults.adapter = undefined;
    // These tests are about the multipart Content-Type behaviour, not
    // session recovery — a present token keeps the request interceptor's
    // null-token restore path (added for the session-restore race fix) from
    // firing a real network call here.
    setAccessToken('test-token');
  });

  it('does not force a JSON content type onto a file upload', async () => {
    const seen = capture();

    const body = new FormData();
    body.append('file', new Blob([new Uint8Array([137, 80, 78, 71])], { type: 'image/png' }), 'a.png');

    await api.post('/files/images', body);

    const contentType = String(
      seen[0]!.headers['Content-Type'] ?? seen[0]!.headers['content-type'] ?? '',
    );

    // Whatever axios substitutes, it must not still be JSON.
    expect(contentType).not.toMatch(/application\/json/);

    /*
     * The decisive assertion. When the content type says JSON, axios does not
     * merely mislabel the request — `transformRequest` converts the FormData
     * into a JSON object, so the file never leaves the browser at all. The
     * server then answers "Choose an image to upload" for a request that
     * carried one. The body must still be the FormData instance.
     */
    expect(seen[0]!.data).toBeInstanceOf(FormData);
  });

  it('still sends JSON for an ordinary request', async () => {
    const seen = capture();

    await api.post('/products', { sku: 'X1' });

    expect(seen[0]!.headers['Content-Type']).toBe('application/json');
  });
});

describe('resolveImageUrl', () => {
  it('resolves an uploaded path against the API base', () => {
    const resolved = resolveImageUrl('/files/2026/08/abc.png');

    expect(resolved).toBe(`${api.defaults.baseURL}/files/2026/08/abc.png`);
  });

  it('passes an absolute address through untouched', () => {
    // Rows predating uploads hold URLs, and a move to S3 would write them
    // again — both forms have to keep working.
    expect(resolveImageUrl('https://cdn.example.com/a.jpg')).toBe('https://cdn.example.com/a.jpg');
  });

  it('returns an empty string for no image', () => {
    expect(resolveImageUrl(null)).toBe('');
    expect(resolveImageUrl(undefined)).toBe('');
    expect(resolveImageUrl('')).toBe('');
  });
});
