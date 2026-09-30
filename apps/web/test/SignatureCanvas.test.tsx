import { fireEvent, render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import * as React from 'react';
import { describe, expect, it, vi } from 'vitest';
import { SignatureCanvas } from '@/components/driver/SignatureCanvas';

/** Signature capture — Vehicle Planning Phase 6E2. */

function draw(canvas: HTMLElement, points: Array<[number, number]>) {
  const [first, ...rest] = points;
  fireDown(canvas, first);
  rest.forEach((p) => fireMove(canvas, p));
  fireUp(canvas);
}

function fireDown(canvas: HTMLElement, [x, y]: [number, number]) {
  fireEvent.pointerDown(canvas, { clientX: x, clientY: y, pointerId: 1 });
}
function fireMove(canvas: HTMLElement, [x, y]: [number, number]) {
  fireEvent.pointerMove(canvas, { clientX: x, clientY: y, pointerId: 1 });
}
function fireUp(canvas: HTMLElement) {
  fireEvent.pointerUp(canvas, { pointerId: 1 });
}

describe('SignatureCanvas', () => {
  it('1. an empty canvas reports null and the Clear button is disabled', () => {
    const onChange = vi.fn();
    render(<SignatureCanvas onChange={onChange} />);
    expect(onChange).toHaveBeenCalledWith(null);
    expect(screen.getByRole('button', { name: /clear/i })).toBeDisabled();
  });

  it('2. drawing a stroke (pointer down, move, up) reports a non-null PNG blob', async () => {
    const onChange = vi.fn();
    render(<SignatureCanvas onChange={onChange} />);
    const canvas = screen.getByRole('img');

    draw(canvas, [[10, 10], [50, 50], [90, 20]]);

    expect(onChange).toHaveBeenLastCalledWith(expect.any(Blob));
    const blob = onChange.mock.calls.at(-1)![0] as Blob;
    expect(blob.type).toBe('image/png');
  });

  it('3. a mouse-only interaction works identically (Pointer Events unify touch/mouse/pen)', () => {
    const onChange = vi.fn();
    render(<SignatureCanvas onChange={onChange} />);
    const canvas = screen.getByRole('img');

    fireEvent.pointerDown(canvas, { clientX: 5, clientY: 5, pointerId: 1, pointerType: 'mouse' });
    fireEvent.pointerMove(canvas, { clientX: 40, clientY: 40, pointerId: 1, pointerType: 'mouse' });
    fireEvent.pointerUp(canvas, { pointerId: 1, pointerType: 'mouse' });

    expect(onChange).toHaveBeenLastCalledWith(expect.any(Blob));
  });

  it('4. Clear resets to empty and reports null again', async () => {
    const user = userEvent.setup();
    const onChange = vi.fn();
    render(<SignatureCanvas onChange={onChange} />);
    const canvas = screen.getByRole('img');

    draw(canvas, [[10, 10], [50, 50]]);
    expect(onChange).toHaveBeenLastCalledWith(expect.any(Blob));

    await user.click(screen.getByRole('button', { name: /clear/i }));
    expect(onChange).toHaveBeenLastCalledWith(null);
    expect(screen.getByRole('button', { name: /clear/i })).toBeDisabled();
  });

  it('5. moving the pointer WITHOUT a preceding pointerdown draws nothing and stays empty', () => {
    const onChange = vi.fn();
    render(<SignatureCanvas onChange={onChange} />);
    const canvas = screen.getByRole('img');

    fireMove(canvas, [50, 50]);
    fireUp(canvas);

    expect(onChange).not.toHaveBeenCalledWith(expect.any(Blob));
  });

  it('6. `resetKey` changing (e.g. dialog reopened) clears any existing signature', () => {
    const onChange = vi.fn();
    const { rerender } = render(<SignatureCanvas onChange={onChange} resetKey={1} />);
    const canvas = screen.getByRole('img');
    draw(canvas, [[10, 10], [50, 50]]);
    expect(onChange).toHaveBeenLastCalledWith(expect.any(Blob));

    rerender(<SignatureCanvas onChange={onChange} resetKey={2} />);
    expect(onChange).toHaveBeenLastCalledWith(null);
  });

  it('7. disabled prevents drawing entirely', () => {
    const onChange = vi.fn();
    render(<SignatureCanvas onChange={onChange} disabled />);
    const canvas = screen.getByRole('img');
    onChange.mockClear();

    draw(canvas, [[10, 10], [50, 50]]);
    expect(onChange).not.toHaveBeenCalled();
    expect(screen.getByRole('button', { name: /clear/i })).toBeDisabled();
  });

  it('8. the canvas exposes an accessible label describing how to use it (keyboard/screen-reader users get the alternative path via the "unable to sign" checkbox elsewhere)', () => {
    render(<SignatureCanvas onChange={vi.fn()} />);
    expect(screen.getByRole('img', { name: /draw with your finger, mouse, or a stylus/i })).toBeInTheDocument();
  });

  it('9. the Clear button is a real, keyboard-focusable <button>, not a div', () => {
    render(<SignatureCanvas onChange={vi.fn()} />);
    const clearButton = screen.getByRole('button', { name: /clear/i });
    expect(clearButton.tagName).toBe('BUTTON');
  });
});
