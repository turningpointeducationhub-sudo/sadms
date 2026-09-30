import {
  Camera, ImageOff, Loader2, Upload, X,
} from 'lucide-react';
import * as React from 'react';
import { Button } from '@/components/ui';
import { api, resolveImageUrl } from '@/lib/api';

/**
 * Image picker with preview.
 *
 * Uploads immediately on selection rather than deferring to form submit: the
 * file is large relative to the rest of the form, and a failure — wrong type,
 * too big — should surface while the user is still looking at the picker, not
 * after they have filled in twenty other fields and pressed Save.
 *
 * The value handed back is the stored path (`/files/…`). The field also accepts
 * an absolute https URL typed in directly, which is what it held before uploads
 * existed.
 */

export const MAX_IMAGE_BYTES = 5 * 1024 * 1024;

/** Mirrors the server's accepted list; the server remains the authority. */
const ACCEPT = [
  'image/jpeg', 'image/png', 'image/webp', 'image/gif',
  'image/avif', 'image/heic', 'image/heif', 'image/bmp', 'image/tiff',
].join(',');

function formatBytes(bytes: number): string {
  if (bytes >= 1024 * 1024) return `${(bytes / 1024 / 1024).toFixed(1)} MB`;

  return `${Math.max(1, Math.round(bytes / 1024))} KB`;
}

/**
 * Longest edge a phone photo is resized to before upload, and the JPEG
 * quality used for the re-encode.
 *
 * A modern phone camera produces a 3000-4000px-wide JPEG that decodes to a
 * multi-hundred-megabyte bitmap — every place that image is later shown
 * (this preview, the record's row in a list, an edit dialog reopened later)
 * pays that decode cost again. 1920px keeps a shop-front or product photo
 * clearly legible for verification while cutting that cost by an order of
 * magnitude; 0.82 is high enough that the difference isn't visible at the
 * sizes this app ever displays a photo.
 */
const MAX_IMAGE_DIMENSION = 1920;
const JPEG_QUALITY = 0.82;

function fitWithin(width: number, height: number, maxEdge: number): { width: number; height: number } {
  const longest = Math.max(width, height);
  if (longest <= maxEdge) return { width, height };

  const scale = maxEdge / longest;

  return { width: Math.round(width * scale), height: Math.round(height * scale) };
}

/**
 * Resize+re-encode a camera/gallery photo before it ever reaches state or
 * the network, using createImageBitmap rather than an <img> + object URL:
 * the browser decodes straight into the bitmap with no extra DOM element or
 * URL to leak, and bitmap.close() releases that decoded memory the instant
 * this function is done with it, rather than waiting on GC.
 *
 * Never blocks the upload on failure — an unsupported source (Chrome cannot
 * decode HEIC on most platforms, for instance), a canvas failure, or any
 * other error simply falls back to the original file untouched.
 */
async function compressImage(file: File): Promise<File> {
  if (file.type === 'image/gif' || typeof createImageBitmap !== 'function') return file;

  let bitmap: ImageBitmap;
  try {
    bitmap = await createImageBitmap(file);
  } catch {
    return file;
  }

  try {
    const { width, height } = fitWithin(bitmap.width, bitmap.height, MAX_IMAGE_DIMENSION);

    // Already small on disk and in dimensions — resizing would only cost
    // battery for no benefit.
    if (width === bitmap.width && height === bitmap.height && file.size <= MAX_IMAGE_BYTES) {
      return file;
    }

    const canvas = document.createElement('canvas');
    canvas.width = width;
    canvas.height = height;

    const ctx = canvas.getContext('2d');
    if (!ctx) return file;

    ctx.drawImage(bitmap, 0, 0, width, height);

    const blob = await new Promise<Blob | null>((resolve) => canvas.toBlob(resolve, 'image/jpeg', JPEG_QUALITY));
    if (!blob) return file;

    const name = file.name.replace(/\.[^.]+$/, '') + '.jpg';

    return new File([blob], name, { type: 'image/jpeg' });
  } catch {
    return file;
  } finally {
    bitmap.close();
  }
}

export function ImageUpload({
  value,
  onChange,
  disabled,
  id,
  enableCamera,
  cameraFacing = 'environment',
}: {
  value: string;
  onChange: (next: string) => void;
  disabled?: boolean;
  id?: string;
  /**
   * Adds a second "Take Photo" input alongside the gallery picker, for
   * modules where the photo is typically taken on the spot (a shop front,
   * say) rather than picked from an existing library. Off by default so
   * existing image fields — product photos, avatars — are unaffected.
   */
  enableCamera?: boolean;
  /** Which camera `capture` should hint at. Ignored unless enableCamera. */
  cameraFacing?: 'environment' | 'user';
}) {
  const inputRef = React.useRef<HTMLInputElement>(null);
  const cameraInputRef = React.useRef<HTMLInputElement>(null);
  const [busy, setBusy] = React.useState(false);
  const [error, setError] = React.useState<string | null>(null);
  const [dragging, setDragging] = React.useState(false);
  const [caption, setCaption] = React.useState<string | null>(null);

  const send = React.useCallback(
    async (file: File) => {
      setError(null);
      setBusy(true);

      try {
        // Resized/re-encoded before the size check: a full-resolution phone
        // photo that would have failed the 5 MB cap outright now often
        // passes it, and every later view of this image (a list thumbnail,
        // a reopened edit dialog) inherits the smaller size for free.
        const upload = await compressImage(file);

        /*
         * Checked here as well as on the server. Not as a security measure —
         * anyone can bypass this — but so an oversized file fails instantly
         * instead of after a slow upload that the server was always going
         * to reject.
         */
        if (upload.size > MAX_IMAGE_BYTES) {
          setError(`That image is ${formatBytes(upload.size)}. The limit is 5 MB.`);

          return;
        }

        const body = new FormData();
        body.append('file', upload);

        // Left to the browser to set Content-Type: it has to include the
        // multipart boundary, and naming the type by hand omits it.
        const response = await api.post('/files/images', body);
        const data = response.data.data as { url: string; bytes: number; format: string };

        onChange(data.url);
        setCaption(`${data.format} · ${formatBytes(data.bytes)}`);
      } catch (uploadError) {
        const detail = (uploadError as {
          response?: { data?: { error?: { message?: string; details?: Record<string, string[]> } } };
        }).response?.data?.error;

        setError(detail?.details?.file?.[0] ?? detail?.message ?? 'That image could not be uploaded.');
      } finally {
        setBusy(false);
      }
    },
    [onChange],
  );

  const pick = (files: FileList | null) => {
    const file = files?.[0];
    if (file) void send(file);
  };

  const clear = () => {
    onChange('');
    setCaption(null);
    setError(null);
    if (inputRef.current) inputRef.current.value = '';
    if (cameraInputRef.current) cameraInputRef.current.value = '';
  };

  return (
    <div className="flex flex-col gap-2">
      <div
        onDragOver={(event) => {
          event.preventDefault();
          if (!disabled && !busy) setDragging(true);
        }}
        onDragLeave={() => setDragging(false)}
        onDrop={(event) => {
          event.preventDefault();
          setDragging(false);
          if (!disabled && !busy) pick(event.dataTransfer.files);
        }}
        className={`flex items-center gap-4 rounded-lg border border-dashed p-3 transition-colors ${
          dragging ? 'border-primary bg-primary/5' : 'border-border bg-muted/20'
        }`}
      >
        {/* Preview */}
        <div className="grid size-20 shrink-0 place-items-center overflow-hidden rounded-md border border-border bg-card">
          {value ? (
            <img
              src={resolveImageUrl(value)}
              alt=""
              className="size-full object-contain"
              // A stored reference can go stale — show the placeholder rather
              // than a broken-image icon.
              onError={(event) => {
                (event.currentTarget as HTMLImageElement).style.display = 'none';
              }}
            />
          ) : (
            <ImageOff className="size-6 text-muted-foreground/50" aria-hidden />
          )}
        </div>

        <div className="min-w-0 flex-1">
          <input
            ref={inputRef}
            id={id}
            type="file"
            accept={ACCEPT}
            className="sr-only"
            disabled={disabled || busy}
            onChange={(event) => pick(event.target.files)}
          />

          {enableCamera && (
            // Separate input, deliberately without `capture` on the gallery
            // one above: a single input can't offer both "take a new photo"
            // and "pick an existing one" as distinct choices. Browsers that
            // don't understand `capture` (desktop, mostly) just fall back to
            // their normal file picker, so this never forces the camera.
            <input
              ref={cameraInputRef}
              type="file"
              accept="image/*"
              capture={cameraFacing}
              className="sr-only"
              disabled={disabled || busy}
              onChange={(event) => pick(event.target.files)}
            />
          )}

          <div className="flex flex-wrap items-center gap-2">
            {enableCamera && (
              <Button
                type="button"
                variant="outline"
                size="sm"
                disabled={disabled || busy}
                onClick={() => cameraInputRef.current?.click()}
              >
                {busy ? <Loader2 className="animate-spin" /> : <Camera />}
                Take Photo
              </Button>
            )}

            <Button
              type="button"
              variant="outline"
              size="sm"
              disabled={disabled || busy}
              onClick={() => inputRef.current?.click()}
            >
              {!enableCamera && (busy ? <Loader2 className="animate-spin" /> : <Upload />)}
              {enableCamera
                ? 'Choose from Gallery'
                : busy
                  ? 'Uploading…'
                  : value
                    ? 'Replace image'
                    : 'Choose image'}
            </Button>

            {value && !busy && (
              <Button type="button" variant="ghost" size="sm" onClick={clear} disabled={disabled}>
                <X />
                Remove
              </Button>
            )}
          </div>

          <p className="mt-1.5 text-xs text-muted-foreground">
            {caption
              ?? (busy
                ? 'Uploading…'
                : 'JPEG, PNG, WebP, GIF, AVIF, HEIC, BMP or TIFF · up to 5 MB · or drop a file here')}
          </p>
        </div>
      </div>

      {error && <p className="text-xs font-medium text-destructive">{error}</p>}
    </div>
  );
}
