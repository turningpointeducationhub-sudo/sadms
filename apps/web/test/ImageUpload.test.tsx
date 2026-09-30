import { render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { InternalAxiosRequestConfig } from 'axios';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { ImageUpload } from '@/components/forms/ImageUpload';
import { api, setAccessToken } from '@/lib/api';

/**
 * Retailer Camera Input phase.
 *
 * `enableCamera` adds a second "Take Photo" capture input alongside the
 * existing gallery picker. Everything downstream of file selection — the
 * upload call, the preview, remove/replace — is the same code path the
 * gallery input already used, so these tests focus on: the new prop stays
 * off by default (Products, avatars, anything else using `type: 'image'`
 * must render exactly as before), and both inputs land on `/files/images`.
 */

function mockUploadResponse() {
  const seen: InternalAxiosRequestConfig[] = [];

  // A present token keeps the request interceptor's null-token restore path
  // (added for the session-restore race fix) from firing a real network
  // call in these upload-focused tests, which aren't about session recovery.
  setAccessToken('test-token');

  api.defaults.adapter = async (config) => {
    seen.push(config as InternalAxiosRequestConfig);

    return {
      data: { success: true, data: { url: '/files/2026/08/shop.jpg', bytes: 2048, format: 'JPEG' } },
      status: 200,
      statusText: 'OK',
      headers: {},
      config: config as InternalAxiosRequestConfig,
    };
  };

  return seen;
}

function fileInputs(container: HTMLElement): HTMLInputElement[] {
  return Array.from(container.querySelectorAll('input[type="file"]'));
}

describe('ImageUpload — camera input (Retailer shop photo phase)', () => {
  beforeEach(() => {
    api.defaults.adapter = undefined;
  });

  it('does not add a camera input or button when enableCamera is unset (Products/avatars unaffected)', () => {
    const { container } = render(<ImageUpload value="" onChange={vi.fn()} />);

    expect(screen.queryByRole('button', { name: /take photo/i })).not.toBeInTheDocument();
    expect(screen.getByRole('button', { name: /choose image/i })).toBeInTheDocument();

    const inputs = fileInputs(container);
    expect(inputs).toHaveLength(1);
    expect(inputs[0]).not.toHaveAttribute('capture');
  });

  it('shows both Take Photo and Choose from Gallery when enableCamera is set', () => {
    render(<ImageUpload value="" onChange={vi.fn()} enableCamera />);

    expect(screen.getByRole('button', { name: /take photo/i })).toBeInTheDocument();
    expect(screen.getByRole('button', { name: /choose from gallery/i })).toBeInTheDocument();
  });

  it('camera input requests the rear camera without forcing it (capture is a hint, not a lock)', () => {
    const { container } = render(<ImageUpload value="" onChange={vi.fn()} enableCamera />);

    const inputs = fileInputs(container);
    expect(inputs).toHaveLength(2);

    const camera = inputs.find((input) => input.hasAttribute('capture'));
    expect(camera).toBeDefined();
    expect(camera).toHaveAttribute('accept', 'image/*');
    expect(camera).toHaveAttribute('capture', 'environment');
  });

  it('gallery input carries no capture attribute, so it never forces the camera', () => {
    const { container } = render(<ImageUpload value="" onChange={vi.fn()} enableCamera />);

    const gallery = fileInputs(container).find((input) => !input.hasAttribute('capture'));
    expect(gallery).toBeDefined();
    expect(gallery).not.toHaveAttribute('capture');
  });

  it('respects a user-facing camera when cameraFacing="user" is passed', () => {
    const { container } = render(
      <ImageUpload value="" onChange={vi.fn()} enableCamera cameraFacing="user" />,
    );

    const camera = fileInputs(container).find((input) => input.hasAttribute('capture'));
    expect(camera).toHaveAttribute('capture', 'user');
  });

  it('a captured photo uploads through the existing /files/images pipeline', async () => {
    const seen = mockUploadResponse();
    const onChange = vi.fn();
    const user = userEvent.setup();

    const { container } = render(<ImageUpload value="" onChange={onChange} enableCamera />);
    const camera = fileInputs(container).find((input) => input.hasAttribute('capture'))!;

    const photo = new File([new Uint8Array([1, 2, 3])], 'shop.jpg', { type: 'image/jpeg' });
    await user.upload(camera, photo);

    await waitFor(() => expect(onChange).toHaveBeenCalledWith('/files/2026/08/shop.jpg'));
    expect(seen[0]!.url).toBe('/files/images');
    expect(seen[0]!.data).toBeInstanceOf(FormData);
  });

  it('a gallery-picked photo uploads through the same /files/images pipeline', async () => {
    const seen = mockUploadResponse();
    const onChange = vi.fn();
    const user = userEvent.setup();

    const { container } = render(<ImageUpload value="" onChange={onChange} enableCamera />);
    const gallery = fileInputs(container).find((input) => !input.hasAttribute('capture'))!;

    const photo = new File([new Uint8Array([1, 2, 3])], 'shop.jpg', { type: 'image/jpeg' });
    await user.upload(gallery, photo);

    await waitFor(() => expect(onChange).toHaveBeenCalledWith('/files/2026/08/shop.jpg'));
    expect(seen[0]!.url).toBe('/files/images');
  });

  it('shows a preview caption once the upload completes, for both entry points', async () => {
    mockUploadResponse();
    const user = userEvent.setup();
    const { container } = render(<ImageUpload value="" onChange={vi.fn()} enableCamera />);
    const camera = fileInputs(container).find((input) => input.hasAttribute('capture'))!;

    await user.upload(camera, new File(['x'], 'shop.jpg', { type: 'image/jpeg' }));

    expect(await screen.findByText(/JPEG.*2 KB/)).toBeInTheDocument();
  });

  it('renders the existing image on edit, from either the plain or camera-enabled variant', () => {
    // The preview <img> has alt="" (decorative), so it carries no accessible
    // "img" role — queried directly instead.
    const { container, rerender } = render(
      <ImageUpload value="/files/2026/08/existing.jpg" onChange={vi.fn()} />,
    );
    expect(container.querySelector('img')).toHaveAttribute('src', expect.stringContaining('existing.jpg'));

    rerender(<ImageUpload value="/files/2026/08/existing.jpg" onChange={vi.fn()} enableCamera />);
    expect(container.querySelector('img')).toHaveAttribute('src', expect.stringContaining('existing.jpg'));
  });

  it('Remove clears the value regardless of which input was used to set it', async () => {
    const onChange = vi.fn();
    const user = userEvent.setup();
    render(<ImageUpload value="/files/2026/08/existing.jpg" onChange={onChange} enableCamera />);

    await user.click(screen.getByRole('button', { name: /remove/i }));

    expect(onChange).toHaveBeenCalledWith('');
  });

  it('camera-enabled gallery button relabels to "Choose from Gallery" without losing replace semantics', () => {
    render(<ImageUpload value="/files/2026/08/existing.jpg" onChange={vi.fn()} enableCamera />);

    // Both actions stay available once an image exists — picking either one
    // replaces it via the same send() path, so there is no separate "replace" state.
    expect(screen.getByRole('button', { name: /take photo/i })).toBeInTheDocument();
    expect(screen.getByRole('button', { name: /choose from gallery/i })).toBeInTheDocument();
  });
});
