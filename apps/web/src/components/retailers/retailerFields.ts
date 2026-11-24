import type { FormFieldConfig } from '@/components/forms/ResourceForm';
import { type MessageKey, translate } from '@/i18n';

/**
 * Single source of truth for the retailer form's field list — shared by
 * RetailersPage (create + edit) and RetailerCreateDialog (create-only, used
 * from New Order), so there is exactly one retailer creation form definition
 * in the app, never two that could quietly drift apart.
 */

const SHOP_TYPE_VALUES = ['kirana', 'supermarket', 'wholesaler', 'pharmacy', 'cosmetics', 'stationery', 'hotel', 'other'] as const;

/** P30 — labels in the interface language; the stored values (kirana, …) never change. */
export function shopTypes(t: (key: MessageKey) => string = translate) {
  return SHOP_TYPE_VALUES.map((value) => ({ value, label: t(`shopType.${value}` as MessageKey) }));
}

export const SHOP_TYPES = shopTypes();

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

/** P30 — city names shown in the interface language; the stored value stays 'Pune' / 'PCMC'. */
function cityOptions(t: (key: MessageKey) => string) {
  return [{ value: 'Pune', label: t('city.pune') }, { value: 'PCMC', label: 'PCMC' }];
}

export function buildRetailerFields({
  isExecutive,
  isCreating,
  executiveOptions,
  beatOptions,
  allowedBeatOptions,
  t = translate,
}: {
  /** P30 — labels in the interface language (useT() from the form's page). */
  t?: (key: MessageKey) => string;
  isExecutive: boolean;
  isCreating: boolean;
  executiveOptions: Array<{ value: string; label: string }>;
  beatOptions: Array<{ value: string; label: string }>;
  /** The signed-in Sales Executive's own allotted beats (allowedBeatPool from
      the shared My Beat Today state) — never every company beat. */
  allowedBeatOptions: Array<{ value: string; label: string }>;
}): FormFieldConfig[] {
  const assignment = t('rf.section.assignment');
  const shop = t('rf.section.shop');
  const statutory = t('rf.section.statutory');
  const address = t('rf.section.address');
  const terms = t('rf.section.terms');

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
    { name: 'salesExecutiveId', label: t('rf.salesperson'), type: 'select', section: assignment,
      emptyLabel: t('rf.unassigned'), options: executiveOptions, visible: () => !isExecutive },
    // span: 2 (1 + 2 = 3) fills the lg row exactly, same trick Shop
    // name/Owner name already use — no bare trailing grid cell.
    { name: 'routeId', label: t('rf.beatRoute'), type: 'select', span: 2, section: assignment,
      emptyLabel: t('rf.notOnBeat'), options: beatOptions, visible: () => !isExecutive },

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
    { name: 'routeId', label: t('rf.beat'), type: 'select', required: true, span: 'full', section: assignment,
      emptyLabel: t('rf.selectBeat'), options: allowedBeatOptions, visible: () => isExecutive && isCreating },

    { name: 'shopName', label: t('rf.shopName'), required: true, maxLength: 160, span: 2, section: shop },
    { name: 'ownerName', label: t('rf.ownerName'), maxLength: 120, section: shop },
    { name: 'phone', label: t('rf.mobile'), type: 'tel', required: true, maxLength: 10, section: shop,
      hint: t('rf.mobileHint') },
    { name: 'shopType', label: t('rf.shopType'), type: 'select', options: shopTypes(t), section: shop },

    { name: 'gstin', label: 'GSTIN', maxLength: 15, uppercase: true, section: statutory,
      hint: t('rf.gstinHint') },

    // Address is create-only in the full RetailersPage form (the API exposes
    // a separate /retailers/:id/addresses endpoint for edits — see that
    // page's own note on this), and unconditionally shown here since this
    // component is always in create mode.
    { name: 'address.addressLine1', label: t('rf.addressLine1'), required: true, maxLength: 191, span: 2,
      section: address, visible: () => isCreating },
    { name: 'address.city', label: t('rf.city'), type: 'select', required: true, span: 2,
      section: address, visible: () => isCreating, options: cityOptions(t) },

    { name: 'creditLimit', label: t('rf.creditLimit'), type: 'number', min: 0, step: '0.01',
      section: terms, visible: () => !isExecutive },
    { name: 'creditDays', label: t('rf.creditDays'), type: 'number', min: 0, max: 365, step: '1',
      section: terms, visible: () => !isExecutive },
    { name: 'allowDirectOrdering', label: t('rf.portal'), type: 'checkbox',
      section: terms, visible: () => !isExecutive,
      hint: t('rf.portalHint') },
    { name: 'portalPassword', label: t('rf.portalPassword'), type: 'password',
      section: terms,
      visible: (values) => !isExecutive && Boolean(values.allowDirectOrdering) && isCreating,
      hint: t('rf.portalPasswordHint') },
    { name: 'isActive', label: t('rf.active'), type: 'checkbox', section: terms },
  ];
}
