/**
 * Contracts shared by the API and the web client.
 *
 * Anything in here is the single source of truth for both sides of the wire.
 * Enum labels, order-status transitions and the API envelope shape live here
 * so the frontend cannot drift from what the backend actually enforces.
 */

// =====================================================================
// Roles & permissions
// =====================================================================

export const UserRole = {
  SUPER_ADMIN: 'SUPER_ADMIN',
  SALES_EXECUTIVE: 'SALES_EXECUTIVE',
  RETAILER: 'RETAILER',
  // Vehicle Planning Phase 5A — not yet added to any existing admin/staff
  // permission array (App.tsx route guards, AppShell nav) automatically:
  // adding the role here only makes it a legal value, never a granted one.
  DRIVER: 'DRIVER',
} as const;

export type UserRole = (typeof UserRole)[keyof typeof UserRole];

export const ROLE_LABELS: Record<UserRole, string> = {
  SUPER_ADMIN: 'Super Admin',
  SALES_EXECUTIVE: 'Sales Executive',
  RETAILER: 'Retailer',
  DRIVER: 'Driver',
};

export const UserStatus = {
  ACTIVE: 'ACTIVE',
  INACTIVE: 'INACTIVE',
  SUSPENDED: 'SUSPENDED',
} as const;

export type UserStatus = (typeof UserStatus)[keyof typeof UserStatus];

// =====================================================================
// Orders
// =====================================================================

export const OrderStatus = {
  PENDING: 'PENDING',
  APPROVED: 'APPROVED',
  PACKED: 'PACKED',
  DISPATCHED: 'DISPATCHED',
  OUT_FOR_DELIVERY: 'OUT_FOR_DELIVERY',
  DELIVERED: 'DELIVERED',
  CANCELLED: 'CANCELLED',
  REJECTED: 'REJECTED',
} as const;

export type OrderStatus = (typeof OrderStatus)[keyof typeof OrderStatus];

export const ORDER_STATUS_LABELS: Record<OrderStatus, string> = {
  PENDING: 'Pending',
  APPROVED: 'Approved',
  PACKED: 'Packed',
  DISPATCHED: 'Dispatched',
  OUT_FOR_DELIVERY: 'Out for Delivery',
  DELIVERED: 'Delivered',
  CANCELLED: 'Cancelled',
  REJECTED: 'Rejected',
};

/**
 * The legal state machine. Defined once here and enforced server-side, so a
 * crafted API call cannot move an order straight from PENDING to DELIVERED
 * and skip the stock deduction and invoice that happen on the way.
 */
export const ORDER_STATUS_TRANSITIONS: Record<OrderStatus, OrderStatus[]> = {
  PENDING: ['APPROVED', 'REJECTED', 'CANCELLED'],
  APPROVED: ['PACKED', 'CANCELLED'],
  PACKED: ['DISPATCHED', 'CANCELLED'],
  DISPATCHED: ['OUT_FOR_DELIVERY', 'DELIVERED', 'CANCELLED'],
  OUT_FOR_DELIVERY: ['DELIVERED', 'CANCELLED'],
  DELIVERED: [],
  CANCELLED: [],
  REJECTED: [],
};

export function canTransition(from: OrderStatus, to: OrderStatus): boolean {
  return ORDER_STATUS_TRANSITIONS[from]?.includes(to) ?? false;
}

/** Ordered pipeline used to render the tracking timeline. */
export const ORDER_PIPELINE: OrderStatus[] = [
  'PENDING',
  'APPROVED',
  'PACKED',
  'DISPATCHED',
  'OUT_FOR_DELIVERY',
  'DELIVERED',
];

export const ORDER_STATUS_TONE: Record<OrderStatus, 'neutral' | 'info' | 'warning' | 'success' | 'danger'> = {
  PENDING: 'warning',
  APPROVED: 'info',
  PACKED: 'info',
  DISPATCHED: 'info',
  OUT_FOR_DELIVERY: 'info',
  DELIVERED: 'success',
  CANCELLED: 'danger',
  REJECTED: 'danger',
};

export const OrderSource = {
  SALES_EXECUTIVE: 'SALES_EXECUTIVE',
  RETAILER_DIRECT: 'RETAILER_DIRECT',
  ADMIN: 'ADMIN',
} as const;

export type OrderSource = (typeof OrderSource)[keyof typeof OrderSource];

export const PaymentStatus = {
  UNPAID: 'UNPAID',
  PARTIAL: 'PARTIAL',
  PAID: 'PAID',
  OVERDUE: 'OVERDUE',
} as const;

export type PaymentStatus = (typeof PaymentStatus)[keyof typeof PaymentStatus];

export const PaymentMode = {
  CASH: 'CASH',
  CHEQUE: 'CHEQUE',
  UPI: 'UPI',
  NEFT: 'NEFT',
  RTGS: 'RTGS',
  CREDIT: 'CREDIT',
} as const;

export type PaymentMode = (typeof PaymentMode)[keyof typeof PaymentMode];

// =====================================================================
// Targets & incentives
// =====================================================================

export const TargetPeriod = {
  DAILY: 'DAILY',
  WEEKLY: 'WEEKLY',
  MONTHLY: 'MONTHLY',
  QUARTERLY: 'QUARTERLY',
  YEARLY: 'YEARLY',
} as const;

export type TargetPeriod = (typeof TargetPeriod)[keyof typeof TargetPeriod];

export const TargetMetric = {
  WEIGHT_KG: 'WEIGHT_KG',
  REVENUE: 'REVENUE',
  ORDER_COUNT: 'ORDER_COUNT',
  RETAILER_COUNT: 'RETAILER_COUNT',
} as const;

export type TargetMetric = (typeof TargetMetric)[keyof typeof TargetMetric];

export const TARGET_METRIC_LABELS: Record<TargetMetric, string> = {
  WEIGHT_KG: 'Weight (KG)',
  REVENUE: 'Revenue',
  ORDER_COUNT: 'Order Count',
  RETAILER_COUNT: 'Retailer Count',
};

export const TARGET_METRIC_UNITS: Record<TargetMetric, string> = {
  WEIGHT_KG: 'KG',
  REVENUE: '₹',
  ORDER_COUNT: 'orders',
  RETAILER_COUNT: 'retailers',
};

// =====================================================================
// Offers
// =====================================================================

export const OfferType = {
  FLAT_DISCOUNT: 'FLAT_DISCOUNT',
  PERCENT_DISCOUNT: 'PERCENT_DISCOUNT',
  BUY_X_GET_Y: 'BUY_X_GET_Y',
  FREE_SHIPPING: 'FREE_SHIPPING',
  BUNDLE: 'BUNDLE',
} as const;

export type OfferType = (typeof OfferType)[keyof typeof OfferType];

export const OFFER_TYPE_LABELS: Record<OfferType, string> = {
  FLAT_DISCOUNT: 'Flat Discount',
  PERCENT_DISCOUNT: 'Percentage Discount',
  BUY_X_GET_Y: 'Buy X Get Y',
  FREE_SHIPPING: 'Free Shipping',
  BUNDLE: 'Bundle Offer',
};

// =====================================================================
// API envelope
// =====================================================================

export interface ApiSuccess<T> {
  success: true;
  data: T;
  meta?: PaginationMeta;
}

export interface ApiFailure {
  success: false;
  error: {
    code: string;
    message: string;
    /** Field-level messages, keyed by form field name. */
    details?: Record<string, string[]>;
  };
}

export type ApiResponse<T> = ApiSuccess<T> | ApiFailure;

export interface PaginationMeta {
  page: number;
  perPage: number;
  total: number;
  totalPages: number;
  hasNext: boolean;
  hasPrevious: boolean;
}

export interface ListQuery {
  page?: number;
  perPage?: number;
  search?: string;
  sort?: string;
  order?: 'asc' | 'desc';
  [key: string]: unknown;
}

// =====================================================================
// Auth payloads
// =====================================================================

export interface AuthUser {
  id: string;
  tenantId: string;
  name: string;
  email: string;
  phone: string | null;
  role: UserRole;
  status: UserStatus;
  avatarUrl: string | null;
  mustChangePassword: boolean;
  /** Present when role is SALES_EXECUTIVE. */
  salesExecutiveId?: string | null;
  /** Present when role is RETAILER. */
  retailerId?: string | null;
  /** Present when role is DRIVER. */
  driverId?: string | null;
}

export interface LoginResponse {
  user: AuthUser;
  accessToken: string;
  /** Seconds until the access token expires. */
  expiresIn: number;
}

export interface JwtPayload {
  sub: string;
  tenantId: string;
  role: UserRole;
  salesExecutiveId?: string | null;
  retailerId?: string | null;
}

// =====================================================================
// GST
// =====================================================================

/** GST state codes — the first two digits of a GSTIN. */
export const GST_STATE_CODES: Record<string, string> = {
  '01': 'Jammu and Kashmir', '02': 'Himachal Pradesh', '03': 'Punjab',
  '04': 'Chandigarh', '05': 'Uttarakhand', '06': 'Haryana',
  '07': 'Delhi', '08': 'Rajasthan', '09': 'Uttar Pradesh',
  '10': 'Bihar', '11': 'Sikkim', '12': 'Arunachal Pradesh',
  '13': 'Nagaland', '14': 'Manipur', '15': 'Mizoram',
  '16': 'Tripura', '17': 'Meghalaya', '18': 'Assam',
  '19': 'West Bengal', '20': 'Jharkhand', '21': 'Odisha',
  '22': 'Chhattisgarh', '23': 'Madhya Pradesh', '24': 'Gujarat',
  '26': 'Dadra and Nagar Haveli and Daman and Diu', '27': 'Maharashtra',
  '29': 'Karnataka', '30': 'Goa', '31': 'Lakshadweep',
  '32': 'Kerala', '33': 'Tamil Nadu', '34': 'Puducherry',
  '35': 'Andaman and Nicobar Islands', '36': 'Telangana',
  '37': 'Andhra Pradesh', '38': 'Ladakh', '97': 'Other Territory',
};

export const GST_SLABS = [0, 0.25, 3, 5, 12, 18, 28] as const;

const GSTIN_ALPHABET = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ';

/**
 * GSTIN check digit: weighted base-36 sum with alternating factors 1 and 2.
 * Shared so the browser can warn about a typo before the request is even
 * sent, using exactly the algorithm the server will apply.
 */
export function gstinCheckDigit(first14: string): string {
  let sum = 0;

  for (let i = 0; i < 14; i++) {
    const value = GSTIN_ALPHABET.indexOf(first14[i]!);
    const factor = i % 2 === 0 ? 1 : 2;
    const product = value * factor;
    sum += Math.floor(product / 36) + (product % 36);
  }

  return GSTIN_ALPHABET[(36 - (sum % 36)) % 36]!;
}

/** Validates structure AND check digit — a regex alone accepts real typos. */
export function isValidGstin(gstin: string): boolean {
  const value = gstin.trim().toUpperCase();

  if (!/^[0-9]{2}[A-Z]{5}[0-9]{4}[A-Z][1-9A-Z]Z[0-9A-Z]$/.test(value)) return false;
  if (!GST_STATE_CODES[value.slice(0, 2)]) return false;

  return gstinCheckDigit(value.slice(0, 14)) === value[14];
}

export function isValidPan(pan: string): boolean {
  return /^[A-Z]{5}[0-9]{4}[A-Z]$/.test(pan.trim().toUpperCase());
}

export function stateCodeFromGstin(gstin: string): string | null {
  const code = gstin.trim().toUpperCase().slice(0, 2);
  return GST_STATE_CODES[code] ? code : null;
}

export function panFromGstin(gstin: string): string | null {
  return isValidGstin(gstin) ? gstin.trim().toUpperCase().slice(2, 12) : null;
}

// =====================================================================
// Formatting
// =====================================================================

/** Indian lakh/crore grouping: 1234567.5 -> "₹12,34,567.50" */
export function formatCurrency(value: number | string | null | undefined, withSymbol = true): string {
  const amount = Number(value ?? 0);
  const sign = amount < 0 ? '-' : '';
  const fixed = Math.abs(amount).toFixed(2);
  const [whole, decimals] = fixed.split('.');

  let grouped = whole!;
  if (grouped.length > 3) {
    const lastThree = grouped.slice(-3);
    const rest = grouped.slice(0, -3).replace(/\B(?=(\d{2})+(?!\d))/g, ',');
    grouped = `${rest},${lastThree}`;
  }

  return `${sign}${withSymbol ? '₹' : ''}${grouped}.${decimals}`;
}

export function formatNumber(value: number | string | null | undefined, decimals = 0): string {
  return Number(value ?? 0).toLocaleString('en-IN', {
    minimumFractionDigits: decimals,
    maximumFractionDigits: decimals,
  });
}

export function formatWeight(kg: number | string | null | undefined): string {
  return `${formatNumber(kg, 3)} KG`;
}

export function formatPercent(value: number | string | null | undefined, decimals = 1): string {
  return `${Number(value ?? 0).toFixed(decimals)}%`;
}

/** Indian financial year label for a date: 2026-08-01 -> "2026-27". */
export function financialYear(date: Date = new Date()): string {
  const year = date.getFullYear();
  const startYear = date.getMonth() + 1 < 4 ? year - 1 : year;

  return `${startYear}-${String((startYear + 1) % 100).padStart(2, '0')}`;
}
