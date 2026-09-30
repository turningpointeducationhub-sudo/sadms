import type { FormFieldConfig } from '@/components/forms/ResourceForm';

/**
 * Single source of truth for the retailer form's field list — shared by
 * RetailersPage (create + edit) and RetailerCreateDialog (create-only, used
 * from New Order), so there is exactly one retailer creation form definition
 * in the app, never two that could quietly drift apart.
 */

export const SHOP_TYPES = [
  'kirana', 'supermarket', 'wholesaler', 'pharmacy', 'cosmetics', 'stationery', 'hotel', 'other',
].map((value) => ({ value, label: value.charAt(0).toUpperCase() + value.slice(1) }));

/**
 * Matches production's existing convention exactly ("Pune", not
 * "Pune City" or a lowercase variant — confirmed against live retailer
 * address data before adding this). PCMC has no prior stored value to
 * match; it's a new option, spelled the way the client asked for it.
 */
export const CITY_OPTIONS = [
  { value: 'Pune', label: 'Pune' },
  { value: 'PCMC', label: 'PCMC' },
];

export function buildRetailerFields({
  isExecutive,
  isCreating,
  executiveOptions,
  beatOptions,
  allowedBeatOptions,
}: {
  isExecutive: boolean;
  isCreating: boolean;
  executiveOptions: Array<{ value: string; label: string }>;
  beatOptions: Array<{ value: string; label: string }>;
  /** The signed-in Sales Executive's own allotted beats (allowedBeatPool from
      the shared My Beat Today state) — never every company beat. */
  allowedBeatOptions: Array<{ value: string; label: string }>;
}): FormFieldConfig[] {
  return [
    // Assignment leads the form (client request: Salesperson + Beat/route
    // are the first thing entered, ahead of shop details) — same field
    // names/visibility/options/validation as before, only moved up and,
    // for the Sales Executive's solo Beat field, widened to a full row so
    // it doesn't leave a bare trailing grid cell when it's the only field
    // in the section.

    // An executive's shops are always their own; the server enforces it too
    // (RetailerController::store forces salesExecutiveId server-side for a
    // non-admin caller regardless of what — if anything — this sends).
    { name: 'salesExecutiveId', label: 'Salesperson', type: 'select', section: 'Assignment',
      emptyLabel: 'Unassigned', options: executiveOptions, visible: () => !isExecutive },
    // span: 2 (1 + 2 = 3) fills the lg row exactly, same trick Shop
    // name/Owner name already use — no bare trailing grid cell.
    { name: 'routeId', label: 'Beat / route', type: 'select', span: 2, section: 'Assignment',
      emptyLabel: 'Not on a beat', options: beatOptions, visible: () => !isExecutive },

    /*
     * Sales Executive, creating only: their own allotted beats, never the
     * full company list — allowedBeatOptions already comes scoped that way
     * from the server (BeatSchedule::pool via /sales-executives/me/beat-today).
     * Frontend scoping is convenience only; RetailerController::store/update
     * re-check ownership server-side via the same BeatSchedule::ownsRoute()
     * the Beat-change workflow uses, so a tampered request still 422s.
     * Deliberately excluded from edit — an existing retailer's beat is not
     * touched by this change, same as it wasn't before.
     */
    { name: 'routeId', label: 'Beat', type: 'select', required: true, span: 'full', section: 'Assignment',
      emptyLabel: 'Select a beat…', options: allowedBeatOptions, visible: () => isExecutive && isCreating },

    { name: 'shopName', label: 'Shop name', required: true, maxLength: 160, span: 2, section: 'Shop' },
    { name: 'ownerName', label: 'Owner name', maxLength: 120, section: 'Shop' },
    { name: 'phone', label: 'Mobile number', type: 'tel', required: true, maxLength: 10, section: 'Shop',
      hint: '10 digits, starting 6–9.' },
    { name: 'shopType', label: 'Shop type', type: 'select', options: SHOP_TYPES, section: 'Shop' },

    { name: 'gstin', label: 'GSTIN', maxLength: 15, uppercase: true, section: 'Statutory',
      hint: 'Validated including the check digit. Leave blank if unregistered.' },

    // Address is create-only in the full RetailersPage form (the API exposes
    // a separate /retailers/:id/addresses endpoint for edits — see that
    // page's own note on this), and unconditionally shown here since this
    // component is always in create mode.
    { name: 'address.addressLine1', label: 'Address line 1', required: true, maxLength: 191, span: 2,
      section: 'Address', visible: () => isCreating },
    { name: 'address.city', label: 'City', type: 'select', required: true, span: 2,
      section: 'Address', visible: () => isCreating, options: CITY_OPTIONS },

    { name: 'creditLimit', label: 'Credit limit (₹)', type: 'number', min: 0, step: '0.01',
      section: 'Terms', visible: () => !isExecutive },
    { name: 'creditDays', label: 'Credit days', type: 'number', min: 0, max: 365, step: '1',
      section: 'Terms', visible: () => !isExecutive },
    { name: 'allowDirectOrdering', label: 'Enable retailer portal login', type: 'checkbox',
      section: 'Terms', visible: () => !isExecutive,
      hint: 'Requires an email address and a portal password.' },
    { name: 'portalPassword', label: 'Portal password', type: 'password',
      section: 'Terms',
      visible: (values) => !isExecutive && Boolean(values.allowDirectOrdering) && isCreating,
      hint: 'At least 10 characters. Hand it over in person.' },
    { name: 'isActive', label: 'Active', type: 'checkbox', section: 'Terms' },
  ];
}
