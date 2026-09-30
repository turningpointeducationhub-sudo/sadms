import { render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { InternalAxiosRequestConfig } from 'axios';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { ImageUpload } from '@/components/forms/ImageUpload';
import { api, setAccessToken } from '@/lib/api';

/**
 * Mobile low-memory investigation.
 *
 * Traced every candidate the report named (object URLs, base64 previews,
 * retained File objects, duplicated dialog state) and found none of them in
 * this codebase — ImageUpload never creates an object URL or a data: URL,
 * and the raw File never touches React state (it lives only inside send()'s
 * own local scope). The one real, provable gap: no image was ever resized
 * before upload, so a full-resolution phone photo (and every later decode of
 * it — a list thumbnail, a reopened edit dialog) paid the full memory cost
 * of a multi-thousand-pixel bitmap. These tests cover the fix for that.
 */

const realCreateElement = document.createElement.bind(document);

function fileInput(container: HTMLElement): HTMLInputElement {
  return container.querySelector('input[type="file"]')!;
}

function mockUploadCapture() {
  const seen: InternalAxiosRequestConfig[] = [];
  setAccessToken('test-token');

  api.defaults.adapter = async (config) => {
    seen.push(config as InternalAxiosRequestConfig);

    return {
      data: { success: true, data: { url: '/files/2026/09/shop.jpg', bytes: 1024, format: 'JPEG' } },
      status: 200, statusText: 'OK', headers: {}, config: config as InternalAxiosRequestConfig,
    };
  };

  return seen;
}

/** The File actually appended to the upload FormData, whatever its final name/type. */
function uploadedFile(config: InternalAxiosRequestConfig): File {
  return (config.data as FormData).get('file') as File;
}

/**
 * A fake decoded bitmap plus a canvas whose toBlob reports a given re-encoded
 * result — jsdom implements neither createImageBitmap nor real canvas
 * rendering, so both are stubbed at exactly the surface compressImage()
 * actually calls (width/height/close; width/height/getContext/toBlob).
 */
function stubImageDecoding(
  dimensions: { width: number; height: number },
  encodedBlob: Blob | null,
) {
  const close = vi.fn();
  vi.stubGlobal('createImageBitmap', vi.fn().mockResolvedValue({ ...dimensions, close }));

  const toBlob = vi.fn((cb: (blob: Blob | null) => void) => cb(encodedBlob));
  const fakeCanvas = { width: 0, height: 0, getContext: vi.fn().mockReturnValue({ drawImage: vi.fn() }), toBlob };

  vi.spyOn(document, 'createElement').mockImplementation(
    ((tag: string) => (tag === 'canvas' ? fakeCanvas : realCreateElement(tag))) as typeof document.createElement,
  );

  return { close, toBlob };
}

describe('ImageUpload — client-side compression before upload', () => {
  beforeEach(() => {
    api.defaults.adapter = undefined;
  });

  afterEach(() => {
    vi.unstubAllGlobals();
    vi.restoreAllMocks();
  });

  it('resizes and re-encodes a large photo to JPEG before it is uploaded', async () => {
    stubImageDecoding({ width: 4000, height: 3000 }, new Blob([new Uint8Array(2048)], { type: 'image/jpeg' }));
    const seen = mockUploadCapture();
    const user = userEvent.setup();
    const { container } = render(<ImageUpload value="" onChange={vi.fn()} />);

    const original = new File([new Uint8Array(6 * 1024 * 1024)], 'IMG_20260901.heic', { type: 'image/jpeg' });
    await user.upload(fileInput(container), original);

    await waitFor(() => expect(seen).toHaveLength(1));
    const uploaded = uploadedFile(seen[0]!);

    expect(uploaded.type).toBe('image/jpeg');
    expect(uploaded.name).toBe('IMG_20260901.jpg');
    expect(uploaded).not.toBe(original);
  });

  it('releases the decoded bitmap (bitmap.close()) once compression is done', async () => {
    const { close } = stubImageDecoding(
      { width: 4000, height: 3000 },
      new Blob([new Uint8Array(2048)], { type: 'image/jpeg' }),
    );
    mockUploadCapture();
    const user = userEvent.setup();
    const { container } = render(<ImageUpload value="" onChange={vi.fn()} />);

    await user.upload(fileInput(container), new File([new Uint8Array(1024)], 'shop.jpg', { type: 'image/jpeg' }));

    await waitFor(() => expect(close).toHaveBeenCalledTimes(1));
  });

  it('skips re-encoding an image that is already small in both bytes and dimensions', async () => {
    const { toBlob } = stubImageDecoding({ width: 800, height: 600 }, null);
    const seen = mockUploadCapture();
    const user = userEvent.setup();
    const onChange = vi.fn();
    const { container } = render(<ImageUpload value="" onChange={onChange} />);

    const original = new File([new Uint8Array(1024)], 'small.jpg', { type: 'image/jpeg' });
    await user.upload(fileInput(container), original);

    await waitFor(() => expect(onChange).toHaveBeenCalled());
    expect(toBlob).not.toHaveBeenCalled();
    expect(uploadedFile(seen[0]!)).toBe(original);
  });

  it('never blocks the upload when the browser cannot decode the source (e.g. HEIC)', async () => {
    vi.stubGlobal('createImageBitmap', vi.fn().mockRejectedValue(new Error('unsupported image type')));
    const seen = mockUploadCapture();
    const user = userEvent.setup();
    const onChange = vi.fn();
    const { container } = render(<ImageUpload value="" onChange={onChange} />);

    const original = new File([new Uint8Array(1024)], 'photo.heic', { type: 'image/heic' });
    await user.upload(fileInput(container), original);

    await waitFor(() => expect(onChange).toHaveBeenCalledWith('/files/2026/09/shop.jpg'));
    expect(uploadedFile(seen[0]!)).toBe(original);
    expect(screen.queryByText(/could not be uploaded/i)).not.toBeInTheDocument();
  });

  it('leaves an animated GIF untouched — never attempts to decode/re-encode it', async () => {
    const createImageBitmap = vi.fn();
    vi.stubGlobal('createImageBitmap', createImageBitmap);
    const seen = mockUploadCapture();
    const user = userEvent.setup();
    const { container } = render(<ImageUpload value="" onChange={vi.fn()} />);

    const original = new File([new Uint8Array(1024)], 'promo.gif', { type: 'image/gif' });
    await user.upload(fileInput(container), original);

    await waitFor(() => expect(seen).toHaveLength(1));
    expect(createImageBitmap).not.toHaveBeenCalled();
    expect(uploadedFile(seen[0]!)).toBe(original);
  });

  it('still rejects a file that remains oversized even after compression', async () => {
    stubImageDecoding({ width: 4000, height: 3000 }, new Blob([new Uint8Array(6 * 1024 * 1024)], { type: 'image/jpeg' }));
    const seen = mockUploadCapture();
    const user = userEvent.setup();
    const { container } = render(<ImageUpload value="" onChange={vi.fn()} />);

    await user.upload(
      fileInput(container),
      new File([new Uint8Array(8 * 1024 * 1024)], 'huge.jpg', { type: 'image/jpeg' }),
    );

    expect(await screen.findByText(/limit is 5 MB/i)).toBeInTheDocument();
    expect(seen).toHaveLength(0);
  });
});
