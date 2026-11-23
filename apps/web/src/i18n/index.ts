import { useCallback } from 'react';
import { create } from 'zustand';
import { en, type MessageKey } from '@/i18n/messages.en';
import { hi } from '@/i18n/messages.hi';
import { mr } from '@/i18n/messages.mr';

/**
 * P30 — SADMS's own interface language: English / हिंदी / मराठी.
 *
 * One mechanism for the whole app instead of scattered text replacements:
 *   - `messages.en.ts` is the source of every key (typed: a missing or misspelt key is a compile error);
 *   - `messages.hi.ts` / `messages.mr.ts` translate what they cover; anything they lack falls back to English, key by
 *     key, without changing the chosen language;
 *   - `useT()` in components, `translate()` outside React (toasts, API messages).
 *
 * The choice: an explicit selection (the language switcher — menu, bottom bar, sign-in page) is kept on this device in localStorage (`sfa-language`,
 * beside `sfa-theme`) and survives navigation, reload, sign-out and sign-in. Only when nothing was ever chosen does the
 * browser/device language decide the first screen (hi* → हिंदी, mr* → मराठी, otherwise English).
 *
 * Only labels change. Business data — shop and product names, addresses, codes, numbers — is shown exactly as stored,
 * and API field names and stored values never depend on the language.
 *
 * Ask SADMS keeps its own, separate language preference (saved on the server, P22); this does not change it.
 */

export type Lang = 'en' | 'hi' | 'mr';
export const LANGUAGES: Array<{ code: Lang; label: string }> = [
  { code: 'en', label: 'English' },
  { code: 'hi', label: 'हिंदी' },
  { code: 'mr', label: 'मराठी' },
];

const STORAGE_KEY = 'sfa-language';
const CATALOGUES: Record<Lang, Partial<Record<MessageKey, string>>> = { en, hi, mr };

function isLang(v: unknown): v is Lang {
  return v === 'en' || v === 'hi' || v === 'mr';
}

function storedChoice(): Lang | null {
  try {
    const v = window.localStorage.getItem(STORAGE_KEY);
    return isLang(v) ? v : null;
  } catch {
    return null;
  }
}

/** The device/browser language as a first default — only used when nothing was chosen explicitly. */
export function languageFromBrowser(languages: readonly string[] | undefined): Lang {
  for (const l of languages ?? []) {
    const base = l.toLowerCase().slice(0, 2);
    if (base === 'hi' || base === 'mr') return base;
    if (base === 'en') return 'en';
  }

  return 'en';
}

/**
 * <html lang> follows the interface, and the page always carries translate="no" (also set in index.html) — for every
 * choice, English included (owner decision 2026-10-23). It asks the browser not to machine-translate SADMS, because that
 * rewrites the page under the app and breaks its screens; it cannot force a browser. When a translation happens anyway,
 * TranslationWarning shows how to stop it and where SADMS's own language choice is.
 */
function applyToDocument(lang: Lang): void {
  if (typeof document === 'undefined') return;
  const root = document.documentElement;
  root.lang = lang;
  root.setAttribute('translate', 'no');
}

interface LanguageState {
  lang: Lang;
  /** true once the person chose a language with the switcher (on this device). */
  explicit: boolean;
  setLanguage: (lang: Lang) => void;
}

function initial(): { lang: Lang; explicit: boolean } {
  const chosen = storedChoice();
  if (chosen) return { lang: chosen, explicit: true };

  return { lang: languageFromBrowser(typeof navigator === 'undefined' ? [] : navigator.languages), explicit: false };
}

export const useLanguage = create<LanguageState>((set) => {
  const start = initial();
  applyToDocument(start.lang);

  return {
    ...start,
    setLanguage: (lang) => {
      try {
        window.localStorage.setItem(STORAGE_KEY, lang);
      } catch {
        // storage blocked: the choice still applies for this page
      }
      applyToDocument(lang);
      set({ lang, explicit: true });
    },
  };
});

export type Vars = Record<string, string | number>;

function format(text: string, vars?: Vars): string {
  return vars ? text.replace(/\{(\w+)\}/g, (m, k: string) => (k in vars ? String(vars[k]) : m)) : text;
}

/** The text for `key` in `lang`, English when that language lacks it. */
export function translateIn(lang: Lang, key: MessageKey, vars?: Vars): string {
  return format(CATALOGUES[lang][key] ?? en[key], vars);
}

/** Outside React (toasts, API messages): the current language. */
export function translate(key: MessageKey, vars?: Vars): string {
  return translateIn(useLanguage.getState().lang, key, vars);
}

/** In components: re-renders when the language changes; the function is stable while the language stays the same. */
export function useT(): (key: MessageKey, vars?: Vars) => string {
  const lang = useLanguage((s) => s.lang);

  return useCallback((key: MessageKey, vars?: Vars) => translateIn(lang, key, vars), [lang]);
}

export type { MessageKey };

/**
 * Order status as shown on screen, in the interface language. Exports and documents keep the English labels from
 * @sfa/shared (ORDER_STATUS_LABELS) — only the screen changes.
 */
export function statusLabel(status: string): string {
  return translateOr(`status.${status}`, status);
}

/** Locale for dates and numbers shown on screen (digits stay Latin — the same digits as on invoices). */
export function screenLocale(): string {
  return { en: 'en-IN', hi: 'hi-IN', mr: 'mr-IN' }[useLanguage.getState().lang];
}

/** A key built from data (e.g. a status the server sends): its text if the catalogue has it, otherwise `fallback`. */
export function translateOr(key: string, fallback: string): string {
  return key in en ? translate(key as MessageKey) : fallback;
}
