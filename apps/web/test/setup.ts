import '@testing-library/jest-dom/vitest';
import { cleanup } from '@testing-library/react';
import { afterEach, vi } from 'vitest';

/**
 * jsdom lacks a few browser APIs that Radix and Recharts touch on mount.
 * Stubbing them here keeps every component test from having to.
 */
globalThis.ResizeObserver ??= class {
  observe(): void {}
  unobserve(): void {}
  disconnect(): void {}
} as unknown as typeof ResizeObserver;

if (!window.matchMedia) {
  window.matchMedia = ((query: string) => ({
    matches: false,
    media: query,
    onchange: null,
    addListener: vi.fn(),
    removeListener: vi.fn(),
    addEventListener: vi.fn(),
    removeEventListener: vi.fn(),
    dispatchEvent: vi.fn(),
  })) as unknown as typeof window.matchMedia;
}

// Radix Dialog measures and scrolls its content on open.
window.HTMLElement.prototype.scrollIntoView ??= vi.fn();
window.HTMLElement.prototype.hasPointerCapture ??= (() => false) as never;
window.HTMLElement.prototype.releasePointerCapture ??= vi.fn();
window.HTMLElement.prototype.setPointerCapture ??= vi.fn();

/**
 * jsdom implements no canvas backend at all (drawing a signature — Vehicle
 * Planning Phase 6E2 — needs both a 2D context and toBlob()). A minimal
 * fake covering only the calls SignatureCanvas.tsx actually makes is
 * enough for every test that only needs the component to mount/interact
 * without throwing; it draws nothing real, which no test here depends on.
 */
// jsdom DOES define these two (unlike the APIs above) — they exist but
// throw "not implemented" when actually called, so `??=` would not
// replace them. Unconditional assignment is correct here.
window.HTMLCanvasElement.prototype.getContext = (() => ({
  scale: vi.fn(), clearRect: vi.fn(), beginPath: vi.fn(), moveTo: vi.fn(), lineTo: vi.fn(), stroke: vi.fn(),
  strokeStyle: '', lineWidth: 0, lineCap: '', lineJoin: '',
})) as unknown as typeof window.HTMLCanvasElement.prototype.getContext;
window.HTMLCanvasElement.prototype.toBlob = function toBlob(this: HTMLCanvasElement, callback: BlobCallback) {
  callback(new Blob(['fake-signature'], { type: 'image/png' }));
};

// jsdom has no object-URL backend at all — delivery photo previews
// (Vehicle Planning Phase 6E2) only need a stable, revocable string here,
// never a real blob: URL a test could load as an image.
let objectUrlCounter = 0;
URL.createObjectURL ??= vi.fn(() => `blob:mock-${objectUrlCounter++}`);
URL.revokeObjectURL ??= vi.fn();

// jsdom does not define PointerEvent at all (not even a throwing stub) —
// SignatureCanvas.tsx (Vehicle Planning Phase 6E2) is Pointer-Events-only
// by design (one code path for touch/mouse/pen), so its tests need a real
// constructor to dispatch. A minimal MouseEvent-based polyfill carrying
// just pointerId/pointerType is enough; nothing here reads pressure/tilt.
if (typeof window.PointerEvent === 'undefined') {
  class PointerEventPolyfill extends MouseEvent {
    public readonly pointerId: number;
    public readonly pointerType: string;

    constructor(type: string, params: MouseEventInit & { pointerId?: number; pointerType?: string } = {}) {
      super(type, params);
      this.pointerId = params.pointerId ?? 0;
      this.pointerType = params.pointerType ?? 'mouse';
    }
  }
  window.PointerEvent = PointerEventPolyfill as unknown as typeof PointerEvent;
}

afterEach(() => {
  cleanup();
});

/**
 * P30 — tests never leave this machine. A real request to any other host (the production build's API is
 * https://sadms.shop) fails the test loudly instead of being sent.
 */
const isLocal = (url: string | URL): boolean => {
  try {
    const { hostname, protocol } = new URL(String(url), 'http://localhost');
    return protocol === 'data:' || protocol === 'blob:' || hostname === 'localhost' || hostname === '127.0.0.1';
  } catch {
    return true;
  }
};
const realFetch = globalThis.fetch;
if (realFetch) {
  globalThis.fetch = ((input: RequestInfo | URL, init?: RequestInit) => {
    const url = input instanceof Request ? input.url : input;
    if (!isLocal(url)) throw new Error(`test tried to reach a non-local address: ${String(url)}`);
    return realFetch(input, init);
  }) as typeof fetch;
}
const realOpen = XMLHttpRequest.prototype.open;
XMLHttpRequest.prototype.open = function open(this: XMLHttpRequest, method: string, url: string | URL, ...rest: unknown[]) {
  if (!isLocal(url)) throw new Error(`test tried to reach a non-local address: ${String(url)}`);
  return (realOpen as (...a: unknown[]) => void).call(this, method, url, ...rest);
} as typeof XMLHttpRequest.prototype.open;
