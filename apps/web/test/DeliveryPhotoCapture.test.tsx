import { fireEvent, render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import * as React from 'react';
import { describe, expect, it, vi } from 'vitest';
import { DeliveryPhotoCapture, type CapturedPhoto } from '@/components/driver/DeliveryPhotoCapture';

/** Delivery photo capture — Vehicle Planning Phase 6E2. */

/**
 * userEvent.upload() simulates the browser's own file-picker filtering
 * against the input's `accept` attribute — exactly what a real device
 * does when a driver picks a photo through it, so every VALID-file test
 * below uses it. But `accept` is advisory, not a hard browser-level
 * security boundary: a file can still arrive with a mismatched or spoofed
 * type by other means, which is exactly what the rejection tests need to
 * simulate — fireEvent.change bypasses that same-attribute filtering, the
 * same way a real out-of-band file would.
 */
function selectFileBypassingAccept(input: HTMLInputElement, file: File): void {
  Object.defineProperty(input, 'files', { value: [file], configurable: true });
  fireEvent.change(input);
}

function jpegFile(name = 'photo.jpg', sizeBytes = 1024): File {
  const bytes = new Uint8Array(sizeBytes);
  return new File([bytes], name, { type: 'image/jpeg' });
}

function Wrapper({ initial = [], max = 3 }: { initial?: CapturedPhoto[]; max?: number }) {
  const [photos, setPhotos] = React.useState<CapturedPhoto[]>(initial);
  return <DeliveryPhotoCapture photos={photos} onChange={setPhotos} max={max} />;
}

describe('DeliveryPhotoCapture', () => {
  it('1. the file input requests JPEG/PNG/WebP with the environment camera hint', () => {
    render(<Wrapper />);
    const input = screen.getByLabelText(/delivery photo/i) as HTMLInputElement;
    expect(input.accept).toBe('image/jpeg,image/png,image/webp');
    expect(input.getAttribute('capture')).toBe('environment');
  });

  it('2. selecting a valid JPEG adds a preview', async () => {
    const user = userEvent.setup();
    render(<Wrapper />);
    const input = screen.getByLabelText(/delivery photo/i) as HTMLInputElement;

    await user.upload(input, jpegFile());
    expect(await screen.findAllByAltText(/delivery evidence preview/i)).toHaveLength(1);
    expect(screen.getByText(/1 \/ 3 photos/i)).toBeInTheDocument();
  });

  it('3. a 4th photo is refused once 3 are already selected — "Add Photo" disappears at the cap', async () => {
    const user = userEvent.setup();
    render(<Wrapper />);
    const input = screen.getByLabelText(/delivery photo/i) as HTMLInputElement;

    await user.upload(input, jpegFile('a.jpg'));
    await user.upload(input, jpegFile('b.jpg'));
    await user.upload(input, jpegFile('c.jpg'));

    expect(await screen.findAllByAltText(/delivery evidence preview/i)).toHaveLength(3);
    expect(screen.queryByRole('button', { name: /add photo/i })).toBeNull();
    expect(screen.getByText(/3 \/ 3 photos/i)).toBeInTheDocument();
  });

  it('4. an unsupported file type is rejected with a clear message, never added', () => {
    render(<Wrapper />);
    const input = screen.getByLabelText(/delivery photo/i) as HTMLInputElement;
    const gif = new File([new Uint8Array(10)], 'a.gif', { type: 'image/gif' });

    selectFileBypassingAccept(input, gif);
    expect(screen.getByText(/not a supported photo/i)).toBeInTheDocument();
    expect(screen.queryAllByAltText(/delivery evidence preview/i)).toHaveLength(0);
  });

  it('5. an oversized file (>5MB) is rejected with a clear, specific message', async () => {
    const user = userEvent.setup();
    render(<Wrapper />);
    const input = screen.getByLabelText(/delivery photo/i) as HTMLInputElement;

    await user.upload(input, jpegFile('big.jpg', 6 * 1024 * 1024));
    expect(await screen.findByText(/6\.0 MB.*limit is 5 MB/i)).toBeInTheDocument();
  });

  it('6. a HEIC file (by MIME type) is rejected with a message naming HEIC explicitly, matching the backend', () => {
    render(<Wrapper />);
    const input = screen.getByLabelText(/delivery photo/i) as HTMLInputElement;
    const heic = new File([new Uint8Array(10)], 'photo.heic', { type: 'image/heic' });

    selectFileBypassingAccept(input, heic);
    expect(screen.getByText(/HEIC\/HEIF photos are not supported yet/i)).toBeInTheDocument();
  });

  it('7. a HEIC file with an empty/generic MIME type is STILL caught, via the file extension', () => {
    render(<Wrapper />);
    const input = screen.getByLabelText(/delivery photo/i) as HTMLInputElement;
    // Some browsers report an empty or octet-stream type for HEIC uploads.
    const heic = new File([new Uint8Array(10)], 'IMG_0001.HEIC', { type: '' });

    selectFileBypassingAccept(input, heic);
    expect(screen.getByText(/HEIC\/HEIF photos are not supported yet/i)).toBeInTheDocument();
  });

  it('8. removing a photo frees a slot and lets a new one be added (remove/retake)', async () => {
    const user = userEvent.setup();
    render(<Wrapper />);
    const input = screen.getByLabelText(/delivery photo/i) as HTMLInputElement;

    await user.upload(input, jpegFile('a.jpg'));
    expect(await screen.findAllByAltText(/delivery evidence preview/i)).toHaveLength(1);

    await user.click(screen.getByRole('button', { name: /remove photo/i }));
    expect(screen.queryAllByAltText(/delivery evidence preview/i)).toHaveLength(0);
    expect(screen.getByText(/0 \/ 3 photos/i)).toBeInTheDocument();

    await user.upload(input, jpegFile('retake.jpg'));
    expect(await screen.findAllByAltText(/delivery evidence preview/i)).toHaveLength(1);
  });

  it('9. an upload-in-progress photo shows a progress indicator and disables its own remove control', async () => {
    const photo: CapturedPhoto = { id: 'p1', file: jpegFile(), previewUrl: 'blob:fake' };
    render(
      <DeliveryPhotoCapture
        photos={[photo]} onChange={vi.fn()} uploadStatus={{ p1: 'uploading' }}
      />,
    );
    expect(screen.getByLabelText(/uploading/i)).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /remove photo/i })).toBeNull();
  });

  it('10. a failed upload shows a Retry control that calls onRetryUpload with the exact photo id', async () => {
    const user = userEvent.setup();
    const onRetryUpload = vi.fn();
    const photo: CapturedPhoto = { id: 'p1', file: jpegFile(), previewUrl: 'blob:fake' };
    render(
      <DeliveryPhotoCapture
        photos={[photo]} onChange={vi.fn()} uploadStatus={{ p1: 'error' }} uploadError={{ p1: 'Network error' }}
        onRetryUpload={onRetryUpload}
      />,
    );

    await user.click(screen.getByRole('button', { name: /retry/i }));
    expect(onRetryUpload).toHaveBeenCalledWith('p1');
  });

  it('11. the whole component is disabled when `disabled` is set — no Add Photo button rendered/clickable', () => {
    render(<DeliveryPhotoCapture photos={[]} onChange={vi.fn()} disabled />);
    const addButton = screen.getByRole('button', { name: /add photo/i });
    expect(addButton).toBeDisabled();
  });
});
