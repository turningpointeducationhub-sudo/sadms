import { AlertCircle, Camera, Loader2, RotateCcw, X } from 'lucide-react';
import * as React from 'react';

/**
 * Delivery photo capture — Vehicle Planning Phase 6E2.
 *
 * A native file input, not a custom camera-stream API — `capture`
 * requests the device camera through the browser's own permission/UI
 * flow, which is the one this phase's own brief requires. Browsers that
 * don't understand `capture` (desktop, mostly) just fall back to a normal
 * file/gallery picker, so this never forces a camera that isn't there.
 *
 * Purely presentational/controlled: this component owns file selection,
 * client-side validation, and local preview only. It never uploads
 * anything itself — `onChange` reports the current photo list, and the
 * orchestrating hook (usePodDeliveryWorkflow) drives staging and reports
 * progress back in via `uploadStatus`/`uploadError`, keyed by each photo's
 * own stable local id. This split is what keeps the component testable in
 * isolation and reusable for the exception-photo case (Section 7) without
 * any network-specific logic baked in.
 */

export const MAX_PHOTO_BYTES = 5 * 1024 * 1024;
const ACCEPTED_TYPES = ['image/jpeg', 'image/png', 'image/webp'];
const HEIC_EXTENSIONS = ['.heic', '.heif'];
const HEIC_TYPES = ['image/heic', 'image/heif'];

export interface CapturedPhoto {
  /** A stable, client-generated id — never derived from the file's own name, which is not unique and not trusted. */
  id: string;
  file: File;
  previewUrl: string;
}

export type PhotoUploadStatus = 'idle' | 'uploading' | 'staged' | 'error';

export interface DeliveryPhotoCaptureProps {
  photos: CapturedPhoto[];
  onChange: (photos: CapturedPhoto[]) => void;
  max?: number;
  disabled?: boolean;
  label?: string;
  uploadStatus?: Record<string, PhotoUploadStatus>;
  uploadError?: Record<string, string>;
  onRetryUpload?: (id: string) => void;
}

function isHeic(file: File): boolean {
  const name = file.name.toLowerCase();

  return HEIC_TYPES.includes(file.type) || HEIC_EXTENSIONS.some((ext) => name.endsWith(ext));
}

function newLocalId(): string {
  return typeof crypto.randomUUID === 'function' ? crypto.randomUUID() : `photo-${Date.now()}-${Math.random()}`;
}

export function DeliveryPhotoCapture({
  photos, onChange, max = 3, disabled = false, label = 'Delivery photo',
  uploadStatus = {}, uploadError = {}, onRetryUpload,
}: DeliveryPhotoCaptureProps) {
  const inputRef = React.useRef<HTMLInputElement>(null);
  const [localError, setLocalError] = React.useState<string | null>(null);

  // Preview object URLs are revoked exactly when the photo they belong to
  // leaves the list (removed, or the whole dialog unmounts) — never left
  // to leak for the life of the tab.
  React.useEffect(() => {
    return () => {
      photos.forEach((p) => URL.revokeObjectURL(p.previewUrl));
    };
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  function validate(file: File): string | null {
    if (isHeic(file)) {
      return 'HEIC/HEIF photos are not supported yet. Please set your camera to JPEG (Settings → Camera → Formats → Most Compatible on iPhone), or choose an existing JPEG/PNG photo.';
    }
    if (!ACCEPTED_TYPES.includes(file.type)) {
      return 'That file is not a supported photo. Please use JPEG, PNG, or WebP.';
    }
    if (file.size === 0) {
      return 'That file is empty.';
    }
    if (file.size > MAX_PHOTO_BYTES) {
      return `That photo is ${(file.size / 1024 / 1024).toFixed(1)} MB. The limit is 5 MB.`;
    }

    return null;
  }

  function handleFiles(fileList: FileList | null) {
    const file = fileList?.[0];
    if (!file) return;

    setLocalError(null);
    const error = validate(file);
    if (error) {
      setLocalError(error);

      return;
    }

    if (photos.length >= max) return;

    const next: CapturedPhoto = { id: newLocalId(), file, previewUrl: URL.createObjectURL(file) };
    onChange([...photos, next]);
  }

  function handleRemove(id: string) {
    const target = photos.find((p) => p.id === id);
    if (target) URL.revokeObjectURL(target.previewUrl);
    onChange(photos.filter((p) => p.id !== id));
  }

  function openPicker() {
    if (disabled || photos.length >= max) return;
    if (inputRef.current) inputRef.current.value = '';
    inputRef.current?.click();
  }

  return (
    <div className="space-y-2">
      <input
        ref={inputRef}
        type="file"
        accept="image/jpeg,image/png,image/webp"
        capture="environment"
        className="sr-only"
        aria-label={label}
        disabled={disabled}
        onChange={(event) => handleFiles(event.target.files)}
      />

      <div className="flex flex-wrap gap-2">
        {photos.map((photo) => {
          const status = uploadStatus[photo.id] ?? 'idle';
          const error = uploadError[photo.id];

          return (
            <div key={photo.id} className="relative size-24 shrink-0 overflow-hidden rounded-md border border-border bg-card">
              <img src={photo.previewUrl} alt="Delivery evidence preview" className="size-full object-cover" />

              {status === 'uploading' && (
                <div className="absolute inset-0 grid place-items-center bg-black/40">
                  <Loader2 className="size-5 animate-spin text-white" aria-label="Uploading" />
                </div>
              )}

              {status === 'error' && (
                <div className="absolute inset-0 flex flex-col items-center justify-center gap-1 bg-destructive/80 p-1 text-center">
                  <AlertCircle className="size-4 text-white" aria-hidden />
                  <button
                    type="button"
                    onClick={() => onRetryUpload?.(photo.id)}
                    className="rounded bg-white/90 px-1.5 py-0.5 text-[10px] font-medium text-destructive"
                  >
                    <RotateCcw className="mr-0.5 inline size-2.5" /> Retry
                  </button>
                </div>
              )}

              {!disabled && status !== 'uploading' && (
                <button
                  type="button"
                  onClick={() => handleRemove(photo.id)}
                  aria-label="Remove photo"
                  className="absolute right-1 top-1 grid size-5 place-items-center rounded-full bg-black/60 text-white"
                >
                  <X className="size-3" />
                </button>
              )}

              {error && status === 'error' && <span className="sr-only">{error}</span>}
            </div>
          );
        })}

        {photos.length < max && (
          <button
            type="button"
            onClick={openPicker}
            disabled={disabled}
            className="grid size-24 shrink-0 place-items-center rounded-md border border-dashed border-border bg-muted/20 text-muted-foreground disabled:opacity-50"
          >
            <span className="flex flex-col items-center gap-1 text-xs">
              <Camera className="size-5" />
              Add Photo
            </span>
          </button>
        )}
      </div>

      <p className="text-xs text-muted-foreground">{photos.length} / {max} photos · JPEG, PNG, or WebP · up to 5 MB</p>

      {localError && <p className="text-xs font-medium text-destructive">{localError}</p>}
    </div>
  );
}
