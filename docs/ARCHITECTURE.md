# Architecture

SADMS is a sales-force-automation and order-management system for a wholesale distributor: field sales, orders and invoicing, delivery planning with proof of delivery, partial delivery, credit notes, payments, incentives, attendance and reporting. This document describes the system **as it runs in production** (PHP + MariaDB on shared hosting). The earlier Node/Postgres design is preserved in `legacy-node/` for history only.

## Stack
| Layer | Technology |
|---|---|
| Web app | React 18 + TypeScript, Vite, Tailwind, TanStack Query, Zustand, React Router (`apps/web`) — a static SPA |
| API | PHP 8.2 (no framework, no Composer at runtime except the Excel export), hand-written PSR-4 autoloader (`apps/api-php/src/autoload.php`) |
| Database | MariaDB 11.8 (InnoDB, utf8mb4). Schema in `apps/api-php/database/migrations`; ledger in `database/MIGRATIONS.md` |
| Hosting | Hostinger shared hosting: `public_html/` serves the built SPA and the PHP front controller; `src/`, `.env`, `storage/` and `backups/` sit **outside** the web root |
| PDFs | server-side (invoice, purchase order, challan, credit note) via `DocumentBuilder` |

`apps/api` (Node/Prisma) is the earlier implementation and is **not** deployed.

## Request path
`public_html/index.php` (front controller) → CORS/headers → `Router::match()` → authentication (`Jwt::verify` + a per-request user/session check; roles from the route table) → controller → domain service → `Database` (PDO). Errors are thrown as `HttpException` and rendered as JSON. `src/routes.php` is the single route table and the only place a route or a **capability** is enabled.

## Layers (`apps/api-php/src`)
* `Core/` — Router, Request/Response, Auth (JWT access token 15 min + refresh cookie, single-device enforcement, login rate limiting), Database, Validator, Audit, Presenter.
* `Domain/` — business rules (`OrderService`, `OrderStatus`, `PaymentService`, `CreditNoteService`, `DocumentBuilder`, `VehiclePlanService`, `DriverPortalService`, `DeliveryReconciliationService`, `DeliveryReturnService`, `Stock`, `IncentiveEngine`, …).
* `Http/Controllers/` — thin HTTP boundary: role gate, validation, response shaping.
* `Support/` — Money (decimal-string arithmetic, never floats), Gst, Clock, Uuid, Capabilities.

## Roles
`SUPER_ADMIN` (owner/admin), `SALES_EXECUTIVE`, `RETAILER`, `DRIVER`. Every mutation added for delivery reconciliation, returns, re-planning, credit notes and company settings is SUPER_ADMIN-only, enforced both in the route table and again in the controller.

## Delivery lifecycle (7A–7G)
Order → approved/packed → **vehicle plan** (snapshotting what each trip carries) → dispatched (stock leaves once; invoice raised) → **driver delivery** with proof of delivery, quantity-aware (`delivered` / `rejected` per item; may be partial) → order stays OUT_FOR_DELIVERY while quantity remains.
Resolving a partial delivery, each an explicit SUPER_ADMIN action:
* **Return** (7F): rejected goods come back → RESTOCK (stock +) or WRITTEN_OFF.
* **Closure** (7E4): the undeliverable remainder is permanently closed (`partial_delivery_closures`) — the only source of credit-note eligibility. No stock/invoice/payment/status change.
* **Release for re-planning** (7E2/7E3): the remainder goes onto a new plan; stock is re-consumed only for units that actually returned; cumulative delivered can never exceed ordered.
* **Credit note** (7G): ISSUED-only, idempotent, Model-C cumulative allocation of discount/taxable/CGST/SGST/IGST/cess from frozen `order_items`; the invoice is immutable.

Invariants worth remembering: money is decimal strings end-to-end; the invoice never changes; payments are reversed, never edited; `retailers.outstanding_amount` only increases (by accepted delivered value).

## Staged-release safety: capabilities
The API can be newer than the routes it exposes. `Support\Capabilities` is enabled on the very line that registers a mutation route in `routes.php`; the reconciliation response reports it; the frontend shows a control only if the capability **and** the data are present (no map at all = an older backend = previous behaviour). Introduced 2026-09 after two frontend/backend version-skew incidents (7G3, 7G4). Rule: **a frontend must never infer backend support from a field merely being present or defaulted.**

## Tests
See `docs/OPERATIONS.md`. Backend: standalone PHP suites against isolated throwaway databases, run **sequentially**. Frontend: Vitest + Testing Library; real-browser checks with Playwright on the built app.
