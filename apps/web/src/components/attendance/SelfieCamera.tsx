import { useCallback, useEffect, useRef, useState } from 'react';
import { Camera, CameraOff, RefreshCw, Upload } from 'lucide-react';
import { Button, Spinner } from '@/components/ui';

/**
 * Front-camera capture dialog for punch selfies.
 *
 * getUserMedia with facingMode:'user' covers modern mobile browsers; where the
 * stream is refused or unavailable (denied permission, kiosk without camera),
 * a native file input with capture="user" takes over so the punch is never
 * blocked by hardware or policy — same requirement, quieter path.
 */
export function SelfieCamera({
  open,
  title,
  onClose,
  onCapture,
}: {
  open: boolean;
  title: string;
  onClose: () => void;
  onCapture: (blob: Blob) => void;
}) {
  const videoRef = useRef<HTMLVideoElement>(null);
  const streamRef = useRef<MediaStream | null>(null);

  const [blobUrl, setBlobUrl] = useState<string | null>(null);
  const [blob, setBlob] = useState<Blob | null>(null);
  const [cameraError, setCameraError] = useState<string | null>(null);
  const [starting, setStarting] = useState(false);

  const stopStream = useCallback(() => {
    streamRef.current?.getTracks().forEach((track) => track.stop());
    streamRef.current = null;
  }, []);

  const startStream = useCallback(async () => {
    setStarting(true);
    setCameraError(null);

    try {
      // Any previous stream must die before another opens: on some Android
      // browsers the second getUserMedia hangs while the first still holds
      // the sensor.
      stopStream();

      const stream = await navigator.mediaDevices.getUserMedia({
        video: { facingMode: 'user', width: { ideal: 720 }, height: { ideal: 1280 } },
        audio: false,
      });
      streamRef.current = stream;

      if (videoRef.current) {
        videoRef.current.srcObject = stream;
        await videoRef.current.play().catch(() => undefined);
      }
    } catch {
      setCameraError('Camera unavailable. You can attach a photo instead.');
    } finally {
      setStarting(false);
    }
  }, [stopStream]);

  useEffect(() => {
    if (!open) return;

    void startStream();

    return () => {
      stopStream();
    };
  }, [open, startStream, stopStream]);

  // Object URLs outlive the dialog by design of revokeObjectURL, so each one
  // is released the moment it stops being shown.
  useEffect(() => () => {
    if (blobUrl) URL.revokeObjectURL(blobUrl);
  }, [blobUrl]);

  if (!open) return null;

  const close = () => {
    setBlob(null);
    onClose();
  };

  const capture = () => {
    const video = videoRef.current;

    if (!video || video.videoWidth === 0) return;

    const canvas = document.createElement('canvas');
    canvas.width = video.videoWidth;
    canvas.height = video.videoHeight;

    const context = canvas.getContext('2d');
    if (!context) return;

    // Mirrored draw to match the mirrored preview the user just posed for.
    context.translate(canvas.width, 0);
    context.scale(-1, 1);
    context.drawImage(video, 0, 0);

    canvas.toBlob(
      (next) => {
        if (!next) return;

        setBlob(next);
        setBlobUrl(URL.createObjectURL(next));
        stopStream();
      },
      'image/jpeg',
      0.85,
    );
  };

  const retake = () => {
    setBlob(null);
    void startStream();
  };

  const attach = (files: FileList | null) => {
    const file = files?.[0];
    if (!file) return;

    setBlob(file);
    setBlobUrl(URL.createObjectURL(file));
    stopStream();
  };

  const confirm = () => {
    if (!blob) return;

    onCapture(blob);
    setBlob(null);
  };

  const showLiveFeed = !blob && !cameraError;

  return (
    <div className="fixed inset-0 z-50 flex items-end justify-center bg-black/70 sm:items-center sm:p-4">
      <div className="w-full max-w-md rounded-t-2xl border border-border bg-background shadow-xl sm:rounded-2xl">
        <div className="flex items-center justify-between border-b border-border px-4 py-3">
          <h2 className="text-sm font-semibold">{title}</h2>
          <button onClick={close} className="rounded p-1 text-muted-foreground hover:bg-muted" aria-label="Close">
            ✕
          </button>
        </div>

        <div className="space-y-3 p-4">
          <div className="relative aspect-[3/4] w-full overflow-hidden rounded-lg bg-muted">
            {blobUrl ? (
              <img src={blobUrl} alt="Captured selfie" className="h-full w-full object-cover" />
            ) : cameraError ? (
              <div className="flex h-full flex-col items-center justify-center gap-2 p-4 text-center">
                <CameraOff className="size-8 text-muted-foreground" aria-hidden />
                <p className="text-xs text-muted-foreground">{cameraError}</p>
              </div>
            ) : (
              <>
                {/* Mirrored preview: people frame themselves against a mirror. */}
                <video
                  ref={videoRef}
                  playsInline
                  muted
                  autoPlay
                  className="h-full w-full scale-x-[-1] object-cover"
                />
                {starting && (
                  <div className="absolute inset-0 flex items-center justify-center">
                    <Spinner />
                  </div>
                )}
              </>
            )}
          </div>

          {showLiveFeed && (
            <Button type="button" className="w-full" onClick={capture}>
              <Camera className="size-4" aria-hidden /> Capture
            </Button>
          )}

          {!blob && (
            <label className="flex cursor-pointer items-center justify-center gap-2 rounded-md border border-border px-3 py-2 text-sm hover:bg-muted">
              <Upload className="size-4" aria-hidden /> Attach photo instead
              <input
                type="file"
                accept="image/*"
                capture="user"
                className="hidden"
                onChange={(event) => attach(event.target.files)}
              />
            </label>
          )}

          {blob && (
            <div className="flex gap-2">
              <Button type="button" variant="outline" className="flex-1" onClick={retake}>
                <RefreshCw className="size-4" aria-hidden /> Retake
              </Button>
              <Button type="button" className="flex-1" onClick={confirm}>
                Use this photo
              </Button>
            </div>
          )}
        </div>
      </div>
    </div>
  );
}
