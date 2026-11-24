/**
 * P29b — one key per intended submission ("Place order", "Create retailer").
 *
 * Sent with the request so the server recognises a retry of a submission it already saved
 * (OrderService::findSubmission, RetailerController::findSubmission) and answers with that record instead of creating
 * a second one. On a phone the answer to a save can be lost — a timeout, a dropped connection, the screen failing
 * mid-save — while the save itself went through; the person cannot know, and taps again.
 *
 * The key is kept in sessionStorage against a fingerprint of what is being submitted, so the same order entered
 * again after the page reloaded still carries the same key. It is forgotten once the server confirms the save, so a
 * deliberate second identical order later gets a new key. A changed form is a new fingerprint, so a new key.
 */

const STORAGE_KEY = 'sadms-submission-keys';
const TTL_MS = 6 * 60 * 60 * 1000;
// P30 — an expired key is remembered (not its content) for a while longer, so a late retry is recognised as one.
const FORGET_MS = 7 * 24 * 60 * 60 * 1000;

type Entry = { key: string; at: number };

// Used when sessionStorage is unavailable (private mode, blocked site data): still protects retries on this page.
let memory: Record<string, Entry> = {};

function read(): Record<string, Entry> {
  try {
    const raw = window.sessionStorage.getItem(STORAGE_KEY);
    return raw ? (JSON.parse(raw) as Record<string, Entry>) : memory;
  } catch {
    return memory;
  }
}

function write(entries: Record<string, Entry>): void {
  memory = entries;
  try {
    window.sessionStorage.setItem(STORAGE_KEY, JSON.stringify(entries));
  } catch {
    // memory copy above is the fallback
  }
}

function newKey(): string {
  if (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function') return crypto.randomUUID();
  // RFC 4122 v4 from getRandomValues, for browsers without randomUUID (Chrome < 92).
  const b = crypto.getRandomValues(new Uint8Array(16));
  b[6] = (b[6] & 0x0f) | 0x40;
  b[8] = (b[8] & 0x3f) | 0x80;
  const h = Array.from(b, (x) => x.toString(16).padStart(2, '0')).join('');
  return `${h.slice(0, 8)}-${h.slice(8, 12)}-${h.slice(12, 16)}-${h.slice(16, 20)}-${h.slice(20)}`;
}

/**
 * P30 — whose submission it is: company and person. Keys (and drafts) of one sign-in are never used for another in
 * the same tab.
 */
export function submissionOwner(user: { id: string; tenantId: string } | null | undefined): string {
  return user ? `${user.tenantId}:${user.id}` : '';
}

/**
 * P30 — thrown instead of sending when the same submission was tried before but its key has expired: SADMS can no longer
 * tell whether that earlier try was saved. It is thrown on EVERY attempt (a repeated tap is not a confirmation) until the
 * person explicitly chooses, after checking the list, to save it as new — `startNewSubmission`.
 */
export class StaleSubmissionError extends Error {
  constructor() {
    super('stale submission key');
    this.name = 'StaleSubmissionError';
  }
}

/**
 * The key for this exact submission. While its outcome is unconfirmed, every retry gets the SAME key back, and each use
 * moves its expiry forward (the key itself never changes), so it lasts as long as the draft saved with the same tap. A
 * new key is made only for a submission never tried before (or confirmed and cleared). Throws StaleSubmissionError when
 * an earlier unconfirmed try of this submission was last used longer ago than the key lifetime.
 */
export function submissionKeyFor(scope: string, fingerprint: string, owner: string): string {
  const now = Date.now();
  const entries = Object.fromEntries(Object.entries(read()).filter(([, e]) => now - e.at < FORGET_MS));
  const id = `${scope}|${owner}|${fingerprint}`;
  const held = entries[id];
  if (held && now - held.at >= TTL_MS) {
    write(entries);
    throw new StaleSubmissionError();
  }
  entries[id] = { key: held ? held.key : newKey(), at: now };
  write(entries);

  return entries[id].key;
}

/**
 * P30 — the person checked the list after a StaleSubmissionError and chose to save this as a new submission: the expired
 * key is replaced by a new one (returned). Only ever called from that explicit choice.
 */
export function startNewSubmission(scope: string, fingerprint: string, owner: string): string {
  const entries = read();
  const id = `${scope}|${owner}|${fingerprint}`;
  entries[id] = { key: newKey(), at: Date.now() };
  write(entries);

  return entries[id].key;
}

/**
 * The server confirmed this submission (created or already there), or refused its key as belonging to a different
 * submission (409 SUBMISSION_KEY_REUSED — e.g. the saved order was changed since): either way its key is done with, so the
 * next attempt starts a new submission instead of meeting the same refusal again.
 */
export function clearSubmissionKey(scope: string, fingerprint: string, owner: string): void {
  const entries = read();
  delete entries[`${scope}|${owner}|${fingerprint}`];
  write(entries);
}

/**
 * What makes two "Create retailer" submissions the same shop: name (case and spacing ignored), phone and beat — the
 * fields a person re-enters identically after a reload. The photo and GPS reading are left out on purpose: they come
 * out different on every capture, and would otherwise turn the same shop into a "new" one.
 */
export function retailerFingerprint(payload: Record<string, unknown>): string {
  const text = (value: unknown): string => (typeof value === 'string' ? value.trim().replace(/\s+/g, ' ').toLowerCase() : '');

  return JSON.stringify([text(payload.shopName), text(payload.phone), text(payload.routeId)]);
}
