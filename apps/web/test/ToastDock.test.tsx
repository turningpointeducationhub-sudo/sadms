import { act, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';
import { Toaster, toast } from 'sonner';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { ToastDock } from '@/components/layout/ToastDock';
import { Dialog, DialogContent, DialogTitle } from '@/components/ui/dialog';

/**
 * P20 — notifications reserve their own space instead of covering buttons (components/layout/ToastDock.tsx).
 * jsdom has no layout, so a toast is given the box the 390 px phone check measured: top 64, height 73.
 */

const TOAST_BOTTOM = 137;
let rectSpy: ReturnType<typeof vi.spyOn>;

beforeEach(() => {
  const original = Element.prototype.getBoundingClientRect;
  rectSpy = vi.spyOn(Element.prototype, 'getBoundingClientRect').mockImplementation(function (this: Element) {
    if (this.matches('[data-sonner-toast]')) return { top: 64, bottom: TOAST_BOTTOM, left: 12, right: 378, width: 366, height: 73, x: 12, y: 64, toJSON() {} } as DOMRect;
    return original.call(this);
  });
});
afterEach(() => {
  act(() => toast.dismiss());
  rectSpy.mockRestore();
  document.documentElement.style.removeProperty('--toast-reserve');
});

function setup() {
  return render(
    <MemoryRouter>
      <Toaster position="top-right" offset={{ top: 64 }} closeButton />
      <ToastDock />
      <button type="button">Packed</button>
    </MemoryRouter>,
  );
}
const reserve = () => document.documentElement.style.getPropertyValue('--toast-reserve');
const dock = () => document.querySelector<HTMLElement>('[data-toast-dock]')!;

describe('ToastDock', () => {
  it('1. reserves nothing while no notification shows', () => {
    setup();
    expect(reserve()).toBe('');
    expect(dock().style.height).toBe('0px');
    expect(dock()).toHaveAttribute('aria-hidden');
  });

  it('2. a notification pushes the page down by its own height (below the 56 px header)', async () => {
    setup();
    act(() => { toast.success('Order moved to packed.'); });
    await waitFor(() => expect(reserve()).toBe(`${TOAST_BOTTOM + 8}px`));
    expect(dock().style.height).toBe(`${TOAST_BOTTOM + 8 - 56}px`);
  });

  it('3. the space is kept after the notification closes, and given back on the next scroll', async () => {
    setup();
    act(() => { toast.success('Order moved to packed.'); });
    await waitFor(() => expect(reserve()).toBe(`${TOAST_BOTTOM + 8}px`));
    act(() => toast.dismiss());
    await waitFor(() => expect(document.querySelector('[data-sonner-toast]')).toBeNull(), { timeout: 2000 });
    expect(reserve()).toBe(`${TOAST_BOTTOM + 8}px`); // no jump under a finger that is about to tap
    act(() => { fireEvent.scroll(window); });
    await waitFor(() => expect(reserve()).toBe(''));
    expect(dock().style.height).toBe('0px');
  });

  it('4. a notification does not take keyboard focus', async () => {
    setup();
    screen.getByRole('button', { name: 'Packed' }).focus();
    act(() => { toast.error('That adjustment would take stock below zero.'); });
    await screen.findByText('That adjustment would take stock below zero.');
    expect(screen.getByRole('button', { name: 'Packed' })).toHaveFocus();
    expect(screen.getByRole('button', { name: 'Close toast' })).toBeInTheDocument();
  });

  it('5. an open dialog is centred in the space left under the notifications', () => {
    render(
      <Dialog open>
        <DialogContent>
          <DialogTitle>Add stock</DialogTitle>
        </DialogContent>
      </Dialog>,
    );
    const cls = screen.getByRole('dialog').className;
    expect(cls).toContain('top-[calc(50%_+_var(--toast-reserve,0px)_/_2)]');
    expect(cls).toContain('max-h-[calc(92vh_-_var(--toast-reserve,0px))]');
  });
});
