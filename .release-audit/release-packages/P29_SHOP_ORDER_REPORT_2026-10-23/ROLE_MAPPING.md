# P29 — who can use the Shop-wise Order Report (role mapping)

The requirement said "Admin and Super Admin". SADMS has **no separate Admin role**; the report is therefore available to
**Super Admin only**, which is the role that "Admin" means in SADMS. No other role's permissions change.

## The roles SADMS actually has (verified 2026-10-23)

| Source | Value |
|---|---|
| Database `users.role` (production schema 2026-09-21 and the P28d test schema) | `enum('SUPER_ADMIN','SALES_EXECUTIVE','RETAILER','DRIVER')` — only migration touching it: `2026_09_07_users_role_driver.sql` (added DRIVER) |
| Backend `Auth::isAdmin()` | `role === 'SUPER_ADMIN'` |
| Frontend `AppShell.tsx` | `const ADMIN: UserRole[] = ['SUPER_ADMIN']` (the "admin" menu group is Super Admin) |
| Frontend `ROLE_LABELS` | SUPER_ADMIN → "Super Admin"; no other admin label |
| `orders.source = 'ADMIN'` | not a role: marks an order placed by the office (shown as "Office" in P29 exports) |

## How existing reports are permitted (unchanged)

| Report | Roles | Scope |
|---|---|---|
| Order Summary + detailed Excel, Vehicle Plan Summary, CA / Tally export, Trip Stock Reconciliation | SUPER_ADMIN | whole company |
| Sales Reports, Payment / Collection Summary | SUPER_ADMIN, SALES_EXECUTIVE | executive limited to own orders |
| **Shop-wise Order Report (P29)** | **SUPER_ADMIN** | whole company (tenant from the session) |

Why not Sales Executive: the report lists every order of a shop company-wide, across salespeople; an executive's existing
order access is limited to their own orders (`Auth::orderScope`). Opening this report to them would widen what they can see,
which the requirement does not ask for ("do not automatically grant new report access to other roles").

## Enforcement (every layer)

* `routes.php`: the 4 routes (`/reports/shop-orders/shops`, `/reports/shop-orders`, `…/summary.xlsx`, `…/details.xlsx`) declare
  `['SUPER_ADMIN']`.
* `ShopOrderReportController`: `Auth::requireRole('SUPER_ADMIN')` in every handler.
* `ShopOrderReportService`: `Auth::requireRole('SUPER_ADMIN')` again in `searchShops()` and `resolveFilter()`; every query
  is bound to `Auth::tenantId()`; a shop id of another company is "not found" (404 / empty lookup).
* Frontend route `/shop-order-report` and the nav entry: SUPER_ADMIN; Retailers-row shortcut rendered only for SUPER_ADMIN.
* Tests: HTTP 401 signed out and 403 for SALES_EXECUTIVE, RETAILER, DRIVER on all four routes (incl. the shop lookup by id);
  404 for another company's admin; frontend route/nav tests for all four roles.

If the business later creates a real "Admin" role, add it to these four places deliberately (and its test), rather than
widening an existing role.
