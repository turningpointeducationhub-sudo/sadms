/** Company settings (`GET/PATCH /company`) — the seller identity printed on documents. */
export interface CompanySettings {
  id: string;
  name: string;
  legalName: string | null;
  gstin: string | null;
  pan: string | null;
  stateCode: string;
  email: string | null;
  phone: string | null;
  addressLine1: string | null;
  addressLine2: string | null;
  city: string | null;
  pincode: string | null;
  logoUrl: string | null;
  /** Which of legalName/gstin/addressLine1/city/pincode/stateCode are still empty. */
  documentReadiness: { ready: boolean; missing: string[] };
  /**
   * Document history (2026-09-22). An already-issued invoice or credit note reprints with the seller
   * details it was actually issued with, frozen — never today's settings; saving here only ever affects
   * documents issued from this point on. `false` means at least one existing document still lacks its
   * preserved snapshot, which also means a save attempt will be refused (409) until the one-time
   * legacy-baseline backfill runs — see `pendingLegacySnapshots` for how many.
   */
  historicalDocumentsProtected: boolean;
  pendingLegacySnapshots: { invoices: number; creditNotes: number };
  updatedAt: string | null;
}

export type CompanyField =
  | 'name' | 'legalName' | 'gstin' | 'pan' | 'stateCode' | 'email' | 'phone'
  | 'addressLine1' | 'addressLine2' | 'city' | 'pincode' | 'logoUrl';
