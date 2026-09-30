import * as React from 'react';
import { Button } from '@/components/ui';

/**
 * Recipient signature capture — Vehicle Planning Phase 6E2.
 *
 * Pointer Events only (never separate touch/mouse handlers) — one code
 * path correctly covers touch, mouse, and pen, which is what "mobile-
 * friendly" actually requires here, not a device-specific implementation.
 *
 * Device-pixel-ratio aware: the canvas's backing bitmap is sized at
 * `displayWidth * devicePixelRatio`, so a signature drawn on a high-DPI
 * phone screen doesn't come out visibly blurry — CSS sizing and drawing
 * coordinates stay in logical (CSS) pixels throughout via a single
 * `ctx.scale(dpr, dpr)`.
 *
 * Controlled, not imperative: `onChange` fires with the current PNG Blob
 * after every completed stroke (and with `null` the moment the canvas is
 * cleared or has never been drawn on) — the parent always holds the
 * latest signature state itself, rather than needing a ref-based "give me
 * the current blob" API. The server (PodImageProcessor) remains the
 * actual authority on what is accepted — this component's own "non-empty"
 * check is a UX convenience, exactly like every other client-side check
 * already used elsewhere in this app (see ImageUpload.tsx's own size
 * check for the identical stated reasoning).
 *
 * This is a best-effort operational record of consent, never described
 * here or anywhere in this component as a legally verified digital
 * signature — see the fixed acknowledgement text rendered by the caller.
 */

const DEFAULT_WIDTH = 600;
const DEFAULT_HEIGHT = 220;
const STROKE_COLOR = '#111827';
const STROKE_WIDTH = 2.25;

export interface SignatureCanvasProps {
  onChange: (blob: Blob | null) => void;
  disabled?: boolean;
  width?: number;
  height?: number;
  /** Bumped by the parent to force a visual clear (e.g. dialog reopened). */
  resetKey?: number;
}

export function SignatureCanvas({
  onChange, disabled = false, width = DEFAULT_WIDTH, height = DEFAULT_HEIGHT, resetKey,
}: SignatureCanvasProps) {
  const canvasRef = React.useRef<HTMLCanvasElement>(null);
  const drawingRef = React.useRef(false);
  const lastPointRef = React.useRef<{ x: number; y: number } | null>(null);
  const hasDrawnRef = React.useRef(false);
  const [isEmpty, setIsEmpty] = React.useState(true);

  const setupCanvas = React.useCallback(() => {
    const canvas = canvasRef.current;
    if (!canvas) return;

    const dpr = window.devicePixelRatio || 1;
    canvas.width = Math.round(width * dpr);
    canvas.height = Math.round(height * dpr);
    canvas.style.width = `${width}px`;
    canvas.style.height = `${height}px`;

    const ctx = canvas.getContext('2d');
    if (!ctx) return;
    ctx.scale(dpr, dpr);
    ctx.lineCap = 'round';
    ctx.lineJoin = 'round';
    ctx.strokeStyle = STROKE_COLOR;
    ctx.lineWidth = STROKE_WIDTH;
    ctx.clearRect(0, 0, width, height);
  }, [width, height]);

  React.useEffect(() => {
    setupCanvas();
    hasDrawnRef.current = false;
    setIsEmpty(true);
    onChange(null);
    // Only re-initialize on real size/reset changes — never on `onChange`
    // identity, which would wipe an in-progress signature every render.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [setupCanvas, resetKey]);

  function pointFromEvent(event: React.PointerEvent<HTMLCanvasElement>): { x: number; y: number } {
    const rect = event.currentTarget.getBoundingClientRect();

    return { x: event.clientX - rect.left, y: event.clientY - rect.top };
  }

  function exportBlob() {
    const canvas = canvasRef.current;
    if (!canvas) return;
    canvas.toBlob((blob) => onChange(blob), 'image/png');
  }

  function handlePointerDown(event: React.PointerEvent<HTMLCanvasElement>) {
    if (disabled) return;
    event.currentTarget.setPointerCapture(event.pointerId);
    drawingRef.current = true;
    lastPointRef.current = pointFromEvent(event);
  }

  function handlePointerMove(event: React.PointerEvent<HTMLCanvasElement>) {
    if (disabled || !drawingRef.current) return;
    const canvas = canvasRef.current;
    const ctx = canvas?.getContext('2d');
    const last = lastPointRef.current;
    if (!canvas || !ctx || !last) return;

    const point = pointFromEvent(event);
    ctx.beginPath();
    ctx.moveTo(last.x, last.y);
    ctx.lineTo(point.x, point.y);
    ctx.stroke();
    lastPointRef.current = point;

    // A ref, not just the `isEmpty` state: pointermove and the pointerup
    // that follows it can both fire within the same synchronous browser
    // event dispatch, before React has re-rendered this component with
    // the state update below applied — endStroke() below reads THIS ref,
    // never the (possibly still-stale) `isEmpty` state, so the export
    // decision is never wrong regardless of React's batching timing.
    hasDrawnRef.current = true;
    if (isEmpty) setIsEmpty(false);
  }

  function endStroke(event: React.PointerEvent<HTMLCanvasElement>) {
    if (!drawingRef.current) return;
    drawingRef.current = false;
    lastPointRef.current = null;
    try {
      event.currentTarget.releasePointerCapture(event.pointerId);
    } catch {
      // Pointer capture may already be released (e.g. pointercancel) — harmless.
    }
    if (hasDrawnRef.current) exportBlob();
  }

  function handleClear() {
    setupCanvas();
    hasDrawnRef.current = false;
    setIsEmpty(true);
    onChange(null);
  }

  return (
    <div className="space-y-2">
      <canvas
        ref={canvasRef}
        role="img"
        aria-label={isEmpty ? 'Signature area, empty. Draw with your finger, mouse, or a stylus.' : 'Signature captured.'}
        onPointerDown={handlePointerDown}
        onPointerMove={handlePointerMove}
        onPointerUp={endStroke}
        onPointerLeave={endStroke}
        onPointerCancel={endStroke}
        className={`touch-none rounded-md border border-input bg-white ${disabled ? 'opacity-60' : ''}`}
        style={{ width, height }}
      />
      <div className="flex items-center justify-between">
        <p className="text-xs text-muted-foreground">
          {isEmpty ? 'Sign above' : 'Signature captured'}
        </p>
        <Button type="button" variant="outline" size="sm" onClick={handleClear} disabled={disabled || isEmpty}>
          Clear
        </Button>
      </div>
    </div>
  );
}
