/**
 * P30 — what was being saved when a save's answer was lost: kept for this tab (sessionStorage, like the submission keys)
 * from the moment "Place order" / "Create retailer" is tapped until the server confirms the save.
 *
 * After a crash screen, a reload or reopening the form, the page offers it back exactly as it was — with a notice that it
 * may already be saved — and sends NOTHING by itself: only the person's own tap sends it again, and that tap carries the
 * same submission key (built from the same content), so a save that did go through is answered with the saved record.
 * Removed when the server confirms the save, or when the person chooses to discard it. Kept per company and person
 * (`submissionOwner`): another sign-in in the same tab never sees it.
 */

const TTL_MS = 6 * 60 * 60 * 1000;
const keyOf = (scope: string) => `sadms-draft:${scope}`;

export function saveDraft<T>(scope: string, owner: string, data: T): void {
  try {
    window.sessionStorage.setItem(keyOf(scope), JSON.stringify({ at: Date.now(), owner, data }));
  } catch {
    // storage blocked: the submission key still protects a retry made on this page
  }
}

export function loadDraft<T>(scope: string, owner: string): T | null {
  if (!owner) return null;
  try {
    const raw = window.sessionStorage.getItem(keyOf(scope));
    if (!raw) return null;
    const parsed = JSON.parse(raw) as { at: number; owner?: string; data: T };
    if (parsed.owner !== owner) return null;
    if (Date.now() - parsed.at > TTL_MS) {
      window.sessionStorage.removeItem(keyOf(scope));
      return null;
    }

    return parsed.data;
  } catch {
    return null;
  }
}

export function clearDraft(scope: string): void {
  try {
    window.sessionStorage.removeItem(keyOf(scope));
  } catch {
    // nothing to clear
  }
}
