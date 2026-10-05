import { afterEach, describe, expect, it, vi } from 'vitest';
import { buildUpiUri, copyText, qrModules } from '@/lib/upiQr';

/** P21 — the business UPI payment link/QR and the copy helper. */

describe('buildUpiUri', () => {
  it('payee UPI ID literal, payee name and note percent-encoded, amount with 2 decimals, INR', () => {
    expect(buildUpiUri({ upiId: 'dummy-test-only-a@dummybank', payeeName: 'DUMMY Synthetic Distributors (test only)', amount: '632.8', note: 'SO/2026-27/00011' }))
      .toBe('upi://pay?pa=dummy-test-only-a@dummybank&pn=DUMMY%20Synthetic%20Distributors%20(test%20only)&am=632.80&cu=INR&tn=SO%2F2026-27%2F00011');
  });
  it('no amount parameter when no valid amount is entered', () => {
    expect(buildUpiUri({ upiId: 'a@b', payeeName: 'X', amount: null })).toBe('upi://pay?pa=a@b&pn=X&cu=INR');
  });
  it('a Hindi payee name stays plain ASCII in the link (safe for QR byte mode)', () => {
    const uri = buildUpiUri({ upiId: 'a@bank', payeeName: 'आनंद किराना', amount: '10' });
    expect(/^[\x20-\x7e]+$/.test(uri)).toBe(true);
    expect(decodeURIComponent(new URL(uri.replace('upi://', 'https://x/')).searchParams.get('pn')!)).toBe('आनंद किराना');
  });
});

describe('qrModules', () => {
  it('is square, has the three finder patterns, and changes when the amount changes', () => {
    const a = qrModules(buildUpiUri({ upiId: 'a@bank', payeeName: 'X', amount: '100' }));
    const b = qrModules(buildUpiUri({ upiId: 'a@bank', payeeName: 'X', amount: '200' }));
    expect(a.length).toBeGreaterThanOrEqual(21);
    expect(a.every((row) => row.length === a.length)).toBe(true);
    for (const [r, c] of [[0, 0], [0, a.length - 7], [a.length - 7, 0]]) expect(a[r][c] && a[r + 6][c + 6] && a[r + 3][c + 3]).toBe(true);
    expect(JSON.stringify(a)).not.toBe(JSON.stringify(b));
  });
});

describe('copyText', () => {
  afterEach(() => { vi.unstubAllGlobals(); });
  it('uses the Clipboard API in a secure context', async () => {
    const writeText = vi.fn().mockResolvedValue(undefined);
    vi.stubGlobal('navigator', { clipboard: { writeText } });
    vi.stubGlobal('isSecureContext', true);
    expect(await copyText('a@bank', null)).toBe('copied');
    expect(writeText).toHaveBeenCalledWith('a@bank');
  });
  it('plain-HTTP page (no clipboard): selects the read-only field and uses the legacy copy command', async () => {
    vi.stubGlobal('isSecureContext', false);
    const input = document.createElement('input'); input.value = 'a@bank'; document.body.appendChild(input);
    const exec = vi.fn().mockReturnValue(true);
    (document as unknown as { execCommand: unknown }).execCommand = exec;
    expect(await copyText('a@bank', input)).toBe('copied');
    expect(exec).toHaveBeenCalledWith('copy');
    expect(input.selectionStart).toBe(0); expect(input.selectionEnd).toBe(6);
  });
  it('when nothing can copy, the UPI ID is left selected for a manual long-press copy', async () => {
    vi.stubGlobal('isSecureContext', false);
    const input = document.createElement('input'); input.value = 'a@bank'; document.body.appendChild(input);
    (document as unknown as { execCommand: unknown }).execCommand = () => { throw new Error('unsupported'); };
    expect(await copyText('a@bank', input)).toBe('manual');
    expect(input.selectionEnd).toBe(6);
  });
});
