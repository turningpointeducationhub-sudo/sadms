import { type MessageKey, translate } from '@/i18n';

/**
 * P30 — the server's own messages (English, written by the API) shown in the interface language.
 *
 * The API stays English (its messages are also logs, tests and admin text); the page translates the ones a Sales
 * Executive meets in sign-in, retailer and order work: exact messages, and the patterns the API builds (validation
 * templates, stock, credit limit). A message not listed here is shown exactly as the server sent it — never dropped,
 * never guessed. Names, quantities and amounts inside a message are passed through unchanged.
 */

const EXACT: Record<string, MessageKey> = {
  'The credentials you entered are incorrect.': 'srv.badCredentials',
  'Your session has expired. Please sign in again.': 'srv.sessionExpired',
  'Signed out because this account was signed in on another device.': 'srv.otherDevice',
  'Please sign in to continue.': 'srv.signIn',
  'This account is no longer active.': 'srv.inactive',
  'Your account is no longer active.': 'srv.inactive',
  'This account has been disabled. Please contact your administrator.': 'srv.disabled',
  'You must change your password before continuing.': 'srv.mustChangePassword',
  'Your role does not permit that.': 'srv.roleDenied',
  'Your role cannot place orders.': 'srv.roleDenied',
  'The submitted data is invalid.': 'srv.invalid',
  'Add at least one product to the order.': 'srv.addProduct',
  'An order must contain at least one product.': 'srv.addProduct',
  'The same product appears more than once. Combine the quantities.': 'srv.sameProduct',
  'Quantity must be greater than zero.': 'srv.qtyPositive',
  'One of the selected products is unavailable.': 'srv.productUnavailable',
  'This retailer is inactive and cannot be ordered for.': 'srv.retailerInactive',
  'That shop is not assigned to you. Ask the office to reassign it before ordering.': 'srv.shopNotYours',
  'You may only assign a beat that is already allotted to you.': 'srv.beatNotYours',
  'That GSTIN is not valid. Check the digits and try again.': 'srv.gstin',
  'That mobile number already has an account.': 'srv.phoneTaken',
  'That email address already has an account.': 'srv.emailTaken',
  'That retailer code is already in use.': 'srv.codeTaken',
  'This order form was already used for a different order. Reload the page and enter the order again.': 'srv.orderKeyReused',
  'This retailer form was already used for a different shop. Close it and open New retailer again.': 'srv.retailerKeyReused',
  'Something went wrong on our side. The issue has been logged.': 'srv.serverError',
  'A database error occurred.': 'srv.serverError',
  // order timeline remarks the server writes
  'Order placed': 'od.remarkPlaced',
};

/** Field names as the API's Validator spells them ("Shop name", "Phone", …) → the form's own label. */
const FIELDS: Record<string, MessageKey> = {
  'Shop name': 'rf.shopName', 'Owner name': 'rf.ownerName', Phone: 'rf.mobile', City: 'rf.city',
  'Address line1': 'rf.addressLine1', 'Route id': 'rf.beat', 'Retailer id': 'order.retailer',
  Identifier: 'login.identifier', Password: 'login.password', Email: 'srv.field.email', Notes: 'order.notes',
  'Shop type': 'rf.shopType', 'Credit limit': 'rf.creditLimit', 'Credit days': 'rf.creditDays',
  'Sales executive id': 'rf.salesperson',
};

const field = (raw: string): string => (FIELDS[raw] ? translate(FIELDS[raw]) : raw);

const PATTERNS: Array<[RegExp, (m: RegExpMatchArray) => string]> = [
  [/^(.+) is required\.$/, (m) => translate('srv.required', { field: field(m[1]) })],
  [/^(.+) must be exactly (\d+) digits\.$/, (m) => translate('srv.exactDigits', { field: field(m[1]), n: m[2] })],
  [/^(.+) must be at most (\d+) characters\.$/, (m) => translate('srv.maxChars', { field: field(m[1]), n: m[2] })],
  [/^(.+) must be at least (\d+) characters\.$/, (m) => translate('srv.minChars', { field: field(m[1]), n: m[2] })],
  [/^(.+) must be a number\.$/, (m) => translate('srv.number', { field: field(m[1]) })],
  [/^(.+) is not a valid date\.$/, (m) => translate('srv.date', { field: field(m[1]) })],
  [/^Too many failed attempts\. Try again in (\d+) minutes\.$/, (m) => translate('srv.tooMany', { n: m[1] })],
  [/^Only (.+) of "(.+)" is available\. (.+) is in stock, the rest is on orders waiting to be dispatched\.$/,
    (m) => translate('srv.onlyAvailable', { qty: m[1], name: m[2], stock: m[3] })],
  [/^This order takes (.+) to (.+) against a credit limit of (.+)\. Collect payment or raise the limit first\.$/,
    (m) => translate('srv.creditLimit', { shop: m[1], amount: m[2], limit: m[3] })],
  [/^(Retailer|Order|Product) not found\.$/, (m) => translate('srv.notFound', { what: m[1] === 'Retailer' ? translate('entity.retailer') : m[1] })],
];

export function localizeServerMessage(message: string): string {
  const key = EXACT[message];
  if (key) return translate(key);
  for (const [re, render] of PATTERNS) {
    const m = message.match(re);
    if (m) return render(m);
  }

  return message;
}

export function localizeServerDetails(details?: Record<string, string[]>): Record<string, string[]> | undefined {
  if (!details) return details;

  return Object.fromEntries(Object.entries(details).map(([k, list]) => [k, list.map(localizeServerMessage)]));
}
