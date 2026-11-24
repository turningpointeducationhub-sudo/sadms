import { describe, expect, it } from 'vitest';
import { en } from '@/i18n/messages.en';
import { hi } from '@/i18n/messages.hi';
import { mr } from '@/i18n/messages.mr';

/**
 * P35 — the vehicle-planning (vp.*) and switch (vps.*) texts say the same thing in English, Hindi and Marathi:
 * no key silently falls back to English, placeholders match, the order-screen button is named by the status label that
 * screen actually shows in that language, and buttons that are English on every screen are named in English.
 */
const keys = (Object.keys(en) as (keyof typeof en)[]).filter((k) => k.startsWith('vp.') || k.startsWith('vps.'));
const placeholders = (s: string) => [...s.matchAll(/\{(\w+)\}/g)].map((m) => m[1]).sort();

describe('P35 wording — English, Hindi and Marathi', () => {
  it.each([['hi', hi], ['mr', mr]] as const)('W1 %s has every vp./vps. key, with the same placeholders', (_lang, messages) => {
    expect(keys.length).toBeGreaterThan(60);
    for (const k of keys) {
      expect(messages[k], k).toBeTruthy();
      expect(placeholders(messages[k]!), k).toEqual(placeholders(en[k]));
    }
  });

  it.each([['hi', hi], ['mr', mr]] as const)('W2 %s names the order-screen button by its own Dispatched label, never in English', (_lang, messages) => {
    const label = messages['status.DISPATCHED']!;
    for (const k of ['vps.help', 'vps.stateOff', 'vps.confirmOnText', 'vps.confirmOffTitle', 'vps.confirmOffText', 'vps.savedOff'] as const) {
      expect(messages[k], k).toContain(label);
      expect(messages[k], k).not.toContain('Dispatched');
    }
    expect(en['vps.help']).toContain(en['status.DISPATCHED']);
  });

  it.each([['en', en], ['hi', hi], ['mr', mr]] as const)('W3 %s: the dispatch-conflict help gives the same steps, naming the English-only buttons', (_lang, messages) => {
    const text = messages['vp.dispatchConflictHelp']!;
    for (const button of ['Reopen to Draft', 'Mark as Planned', 'Loading check', 'Dispatch Vehicle']) {
      expect(text, button).toContain(button);
    }
    expect(text).toContain(messages['status.APPROVED']!);
  });

  it.each([['en', en], ['hi', hi], ['mr', mr]] as const)('W4 %s: the switch help covers what stays unchanged for orders already dispatched', (_lang, messages) => {
    expect(messages['vps.help']).toContain(messages['status.OUT_FOR_DELIVERY']!);
  });
});
