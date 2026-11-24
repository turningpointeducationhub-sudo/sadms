import type { CapturedLocation } from '@/components/forms/LocationCapture';
import { clearDraft, loadDraft, saveDraft } from '@/lib/submissionDraft';

/**
 * P30 — a "Create retailer" whose answer was lost (timeout, crash screen, reload), kept for this tab until the server
 * confirms it: the form reopens with what was typed, the captured location and the photo, says it may already be saved,
 * and sends nothing until "Create retailer" is tapped again — which then carries the same submission key (same shop
 * name, phone and beat), so a shop that was saved is answered with the saved one. Shared by RetailerCreateDialog (New
 * Order) and RetailersPage.
 */
export interface RetailerDraft {
  values: Record<string, unknown>;
  location: CapturedLocation | null;
  imageUrl: string;
}

const SCOPE = 'retailer';

/**
 * The form hands its values over in the API's shape ({ address: { city } }) but fills its inputs by field name
 * ("address.city"), so a restored draft is turned back into field names — otherwise the address would come back empty.
 */
function toFieldNames(values: Record<string, unknown>, prefix = ''): Record<string, unknown> {
  const out: Record<string, unknown> = {};
  for (const [key, value] of Object.entries(values)) {
    if (value !== null && typeof value === 'object' && !Array.isArray(value)) Object.assign(out, toFieldNames(value as Record<string, unknown>, `${prefix}${key}.`));
    else out[`${prefix}${key}`] = value;
  }

  return out;
}

/** `owner` = submissionOwner(user): a draft is offered back only to the same person in the same company. */
export function loadRetailerDraft(owner: string): RetailerDraft | null {
  const draft = loadDraft<RetailerDraft>(SCOPE, owner);

  return draft ? { ...draft, values: toFieldNames(draft.values ?? {}) } : null;
}

export function saveRetailerDraft(owner: string, draft: RetailerDraft): void {
  saveDraft(SCOPE, owner, draft);
}

export function clearRetailerDraft(): void {
  clearDraft(SCOPE);
}
