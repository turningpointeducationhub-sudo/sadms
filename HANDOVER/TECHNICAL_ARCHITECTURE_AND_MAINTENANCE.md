# SADMS — Technical Architecture and Maintenance Guide

**For:** the incoming developer or technical support provider · **Version:** 1.5 · **Inspection date:** 2026-09-29
> **Undeployed frontend change (2026-09-30):** `apps/web/src/pages/LoginPage.tsx` sign-in placeholder changed to "Enter your email or mobile number" (1 line; removes a phone number that matched a production record; no behaviour, validation or authentication change). Tests 23/23, `tsc` clean, production build OK (candidate index `6d6a9cd2…`). **Not deployed:** the live frontend (`b84fd560…`) still shows the old placeholder, so the frontend source is **not** identical to production.

**Inspected version:** no Git repository exists; the version is identified by file hashes in [EVIDENCE_REGISTER.md §1](EVIDENCE_REGISTER.md#1-how-to-read-the-evidence). All 83 backend PHP files were byte-identical between production and the local project on 2026-09-29 (E01-c), and the local frontend build equals the live one (`index.html` `b84fd560…`).

[← Handover index](README_HANDOVER.md) · [Client manual](CLIENT_OPERATING_MANUAL.md) · [Requirements and status](REQUIREMENTS_AND_DELIVERY_STATUS.md) · [Access, backup and continuity](ACCESS_BACKUP_AND_CONTINUITY.md) · [Evidence](EVIDENCE_REGISTER.md)

> **Security note.** This guide names configuration variables and file locations but never their secret values. Credentials must be transferred through the secure process in [ACCESS_BACKUP_AND_CONTINUITY.md §5](ACCESS_BACKUP_AND_CONTINUITY.md#5-secure-credential-transfer-process).

---

## Contents

1. [System at a glance](#1-system-at-a-glance)
2. [Source, build, configuration and data](#2-source-build-configuration-and-data)
3. [Stack and versions](#3-stack-and-versions)
4. [Architecture diagram](#4-architecture-diagram)
5. [Frontend](#5-frontend)
6. [Backend](#6-backend)
7. [Authentication, sessions and authorisation](#7-authentication-sessions-and-authorisation)
8. [Database](#8-database)
9. [Order-to-payment lifecycle](#9-order-to-payment-lifecycle)
10. [Vehicle planning and delivery](#10-vehicle-planning-and-delivery)
11. [Files, uploads and documents](#11-files-uploads-and-documents)
12. [Hosting layout and environments](#12-hosting-layout-and-environments)
13. [Build, deployment, rollback and verification](#13-build-deployment-rollback-and-verification)
14. [Scheduled jobs and external services](#14-scheduled-jobs-and-external-services)
15. [Logging and error handling](#15-logging-and-error-handling)
16. [Tenant (company) isolation](#16-tenant-company-isolation)
17. [API inventory](#17-api-inventory)
18. [Migration inventory](#18-migration-inventory)
19. [Environment variables](#19-environment-variables)
20. [Local installation and tests](#20-local-installation-and-tests)
21. [Repository map and important files](#21-repository-map-and-important-files)
22. [Troubleshooting entry points](#22-troubleshooting-entry-points)
23. [Technical debt and maintenance risks](#23-technical-debt-and-maintenance-risks)

---

## 1. System at a glance

SADMS is a sales-force-automation and order-management web application for a single wholesale distribution business. It runs at **https://sadms.shop** on Hostinger shared hosting.

* **One web application** (React single-page app) serves four roles: Super Admin, Sales Executive, Driver and Retailer (E25, E44).
* **One PHP API** under `/api/v1` with no framework (E02, E03).
* **One MariaDB database** (60 tables on 2026-09-29, E01-k).
* **Two scheduled jobs** on the host (daily backup, nightly attendance finalisation) (E01-h).
* **One external backup destination** (encrypted Google Drive via rclone), connected but **not yet scheduled** (E01-i, E32).

Technical terms used below:

| Term | Meaning |
|---|---|
| SPA (single-page application) | The browser downloads one `index.html` plus JavaScript files once; screens change without reloading the page. |
| API | The server endpoints the SPA calls to read and save data (`https://sadms.shop/api/v1/...`). |
| JWT (JSON Web Token) | A signed token that proves who the user is on each API call. |
| Migration | A SQL file that changes the database structure in a controlled, recorded way. |
| Idempotency key | A unique value sent with a save request so that a repeated submission is recognised and not saved twice. |
| Capability | A feature switch enabled on the same line of `routes.php` that registers the feature's route (see §6.4). |

---

## 2. Source, build, configuration and data

These four things are different, live in different places, and must all be handed over.

| Item | What it is | Where it lives | Backed up? | Client must receive |
|---|---|---|---|---|
| **Source code** | Human-readable code: `apps/web/src` (TypeScript/React), `apps/api-php/src` (PHP), migrations, tests, scripts, docs | Developer's computer: `~/Downloads/sfa-oms/` (**not a Git repository; no remote copy found**). The server holds the **backend** source only (PHP runs directly). The server holds **no frontend source**. | **No.** Not included in any backup found (E33). | **Yes — required handover item.** A complete archive of `sfa-oms/` (excluding `node_modules/`) plus a new Git repository owned by the client. |
| **Compiled frontend** | The built SPA: `index.html` + hashed files in `assets/`, produced by `npm run build` | Server: `public_html/index.html`, `public_html/assets/`. Local: `apps/web/dist/` | Old `index.html` copies kept on the server at each release (E34) | Not separately — it can be rebuilt from source. Keep the current `dist/` in the archive as a reference build. |
| **Runtime configuration** | Secrets and settings read at run time: `.env` (database credentials, JWT signing secret, CORS origin, login throttling) | Server: `~/domains/sadms.shop/.env` (outside the web root). Frontend build-time setting `VITE_API_URL` in `apps/web/.env` | **Not evidenced** as part of any backup | **Yes**, through the secure credential process only. Never by e-mail or chat. |
| **Business data** | Orders, invoices, retailers, payments, users, etc. (database) + uploaded photos + private proof-of-delivery files | Database on Hostinger MariaDB; `public_html/uploads/` (325 MB); `storage/pod_evidence/` (604 KB) | **Yes** — daily on-server DB + proof-of-delivery set; off-site encrypted copy of DB, proofs and uploads (manual runs so far) | Access to the hosting account, the database (via hPanel/phpMyAdmin) and the backup storage account |

**If the developer's computer were lost today, the frontend source would be unrecoverable** (only compiled files exist on the server). Securing the source is the first handover action (see [REQUIREMENTS_AND_DELIVERY_STATUS.md §4](REQUIREMENTS_AND_DELIVERY_STATUS.md#4-outstanding-work-register)).

---

## 3. Stack and versions

| Layer | Technology | Version (evidence) |
|---|---|---|
| Web app | React + TypeScript, built with Vite; styling Tailwind CSS; data fetching TanStack Query; state Zustand; routing React Router; HTTP axios; charts recharts; maps Leaflet; Excel export SheetJS `xlsx` (loaded on demand) | React ^18.3.1, TypeScript ^5.7.3, Vite ^6.0.7, TanStack Query ^5.64.1, Zustand ^5.0.3, React Router ^7.1.3 (E27). Local Node v26.3.1 / npm 11.16.0 used for builds; `engines` requires Node ≥ 20. |
| API | PHP, no framework, hand-written autoloader (`src/autoload.php`) | Production PHP **8.2.33** (E01-d) |
| PDF | mPDF 8.3.1 vendored in `vendor/mpdf_staging` (Devanagari support) | E22 |
| Excel (server) | PhpSpreadsheet ^5.9 via Composer, vendored in `vendor/` | E28 |
| Database | MariaDB (InnoDB, utf8mb4, `utf8mb4_unicode_ci`) | Production **11.8.9** (E01-d) |
| Hosting | Hostinger shared hosting (Apache with `.htaccess`), account shared with 7 other websites | E33 |
| TLS | Let's Encrypt certificate, current one valid until 2026-10-31 | E01-b |

**Not part of the running system:** `apps/api` (earlier Node/Prisma/PostgreSQL implementation), the root `package.json` scripts (`npm run dev`, `db:*` — they drive the Node app), and `docker-compose.yml` (PostgreSQL). They are historical (E37 `docs/ARCHITECTURE.md`).

---

## 4. Architecture diagram

```mermaid
flowchart LR
  subgraph Users["Users (browser / phone)"]
    A[Super Admin]
    S[Sales Executive]
    D[Driver]
    R[Retailer]
  end

  subgraph Host["Hostinger shared hosting — sadms.shop"]
    HT[".htaccess (Apache)"]
    SPA["public_html/index.html + assets/<br/>(compiled React SPA)"]
    FC["public_html/index.php<br/>(PHP front controller)"]
    SRC["src/ — routes.php, Core, Domain,<br/>Http/Controllers (outside web root)"]
    ENV[".env (secrets, outside web root)"]
    UP["public_html/uploads/<br/>(product & shop photos, selfies)"]
    POD["storage/pod_evidence/<br/>(private delivery proofs)"]
    DB[("MariaDB 11.8<br/>60 tables")]
    CRON["hPanel cron:<br/>21:30 UTC backup_pod.sh<br/>18:45 UTC finalize-attendance.php"]
    BK["~/backups/pod_automated/<br/>(daily DB + proofs)"]
    RC["~/sadms-backup/<br/>(rclone off-site tooling)"]
  end

  GD[("Google Drive<br/>(encrypted copies)")]

  Users -->|HTTPS| HT
  HT -->|"/ , /login, /orders ..."| SPA
  HT -->|"/api/v1/*"| FC
  HT -->|"/api/v1/uploads/*"| UP
  FC --> SRC
  SRC --> ENV
  SRC --> DB
  SRC --> UP
  SRC --> POD
  CRON --> BK
  CRON --> SRC
  RC -.->|"manual runs so far; not scheduled"| GD
  BK -.-> RC
  UP -.-> RC
```

---

## 5. Frontend

**Location:** `apps/web/` (source `src/`, tests `test/`, build output `dist/`). Shared types and labels come from `packages/shared/src/index.ts`, consumed as TypeScript source through a Vite alias (E27).

**Routing** (`src/App.tsx`, E25). Every screen is lazy-loaded. `RequireAuth` checks: signed in → password change not pending → role allowed; otherwise "Access denied". Screen paths and roles:

| Path | Screen (menu label) | Roles |
|---|---|---|
| `/login` | Sign in | public |
| `/change-password` | Change password (forced after an admin-set password) | signed in |
| `/` | Dashboard (role-specific; Driver is redirected to `/driver`) | all |
| `/driver`, `/my-deliveries/:id` | My Deliveries, trip detail | Driver |
| `/attendance` | Attendance | Super Admin, Sales Executive |
| `/my-beat` | My Beat Today | Sales Executive |
| `/orders`, `/orders/new`, `/orders/:id` | Orders / "Order History" (Sales Executive label), New order, Order details | Super Admin, Sales Executive, Retailer |
| `/products` | Products | Super Admin, Sales Executive, Retailer |
| `/retailers` | Retailers | Super Admin, Sales Executive |
| `/sales-executives` | Sales Executives | Super Admin |
| `/vehicles`, `/drivers`, `/godowns` | Vehicles, Drivers, Godowns | Super Admin |
| `/masters/:resource` | Categories, Brands, Units, GST Rates, Areas, Routes / Beats | Super Admin |
| `/settings/company` | Company Settings | Super Admin |
| `/vehicle-plans`, `/vehicle-plans/new`, `/vehicle-plans/:id` | Vehicle Plans | Super Admin |
| `/vehicle-plan-summary` | Vehicle Plan Summary | Super Admin |
| `/reports` | Sales Reports | Super Admin, Sales Executive |
| `/order-summary` | Order Summary | Super Admin |
| `/payment-summary` | Payment / Collection Summary | Super Admin, Sales Executive |
| `/targets`, `/incentives` | Targets, Incentives | Super Admin, Sales Executive |

Menu sections (AppShell): top items, **Masters**, **Catalogue setup**, **Field structure**, **Delivery**, **Performance** (E25). The frontend hides menus by role, but **the server is the real access control** (§7).

**State and API communication** (E26). `src/lib/api.ts` creates one axios client with `baseURL = VITE_API_URL` (fallback `http://localhost:4000/api/v1`, which is wrong for production — always build with the variable set). The access token is held **only in memory**; on page load and on any 401 the client calls `POST /auth/refresh`, which uses the HttpOnly refresh cookie. Zustand (`src/store/auth.ts`) holds the signed-in user. TanStack Query caches server data (30 s stale time, refetch on window focus). Live order-status updates arrive over Server-Sent Events from `GET /events` (`src/hooks/useRealtime.ts`).

**Version-skew safety.** `src/lib/legacyContract.ts` normalises fields that older backends did not send, and the Delivery Reconciliation card shows actions only if the backend reports the capability **and** the data exists (see §6.4). This was introduced after two production incidents (7G3, 7G4) caused by a frontend reading fields the live backend did not yet send (E39).

---

## 6. Backend

### 6.1 Request path (E03)

`public_html/index.php` → load `src/autoload.php` → read `.env` → CORS and security headers → answer `OPTIONS` preflight → `Router::match()` against `src/routes.php` → if the route is not public: verify JWT, load the user, check account status, single-device session (Sales Executive and Retailer), forced password change, route role → call the controller → controller validates input (`Core/Validator.php`) and calls a domain service → `Core/Database.php` (PDO) → JSON response (`Core/Response.php`).

### 6.2 Layers (`apps/api-php/src`)

| Folder | Responsibility |
|---|---|
| `Core/` | Router, Request, Response, Auth (current user + row scope), Jwt, Database (PDO, transactions, row locks), Validator, Audit (writes `audit_logs`), Crud (generic master CRUD), ListQuery, Presenter, HttpException |
| `Domain/` | Business rules: `OrderService`, `OrderStatus`, `PaymentService`, `OrderFinancialPosition`, `RefundService`, `CreditNoteService`, `RetailerExposure`, `Stock`, `DocumentNumber`, `DocumentBuilder` (+`DocumentBuilderMpdf`), `DocumentSellerSnapshot`, `VehiclePlanService`, `VehiclePlanSnapshotReadService`, `DriverPortalService`, `PodEvidenceService`, `DeliveryReconciliationService`, `DeliveryReturnService`, `DeliveryItemProgressService`, `RemainingQuantityService`, `DeliveryProgressClassifier`, `IncentiveEngine`, `BagCalculator`, `BagIncentiveAggregator`, `BeatSchedule`, `OrderFilter` |
| `Http/Controllers/` | Thin HTTP layer: role checks, validation rules, response shaping (29 controllers) |
| `Support/` | `Money` (decimal-string arithmetic — never floating point for money), `Gst`, `Clock` (UTC storage, IST business day), `Uuid`, `Capabilities`, `ImageType`, `PodImageProcessor`, `CompanyLogo` |

### 6.3 Validation and errors

Controllers declare rules such as `'shopName' => 'required|string|max:200'` (E24). Business-rule violations throw `HttpException` (`VALIDATION_ERROR` 422, `BUSINESS_RULE`, `CONFLICT` 409, `FORBIDDEN` 403, `NOT_FOUND` 404). Database duplicate-key errors are translated into field messages (e.g. "That SKU already belongs to another product.") in `index.php`. Unexpected errors return a generic message in production and are written to the PHP error log (§15).

### 6.4 Capabilities (feature switches)

`Support/Capabilities.php` holds four switches, each enabled on the line immediately after its route in `routes.php` (E02): `RELEASE_FOR_REPLAN` (line 146), `CLOSE_REMAINING` (214), `RECEIVE_RETURN` (221), `RECORD_REFUND` (248). The reconciliation API reports them and the UI shows the matching buttons only when enabled. **To switch a feature off**, remove its route line and its `Capabilities::enable` line together (recorded disable diffs exist for each, E34/E42). Data already written is not undone.

---

## 7. Authentication, sessions and authorisation

**Login** (`POST /auth/login`, E04): identifier is an e-mail address (contains `@`) or a phone number; password checked with bcrypt; failed attempts recorded in `login_attempts`; after `LOGIN_MAX_ATTEMPTS` (default 5) failures within `LOGIN_WINDOW_MINUTES` (default 15) for the same identifier **or IP address**, further attempts are refused until the window passes. The error text is identical for unknown account and wrong password.

Additional login refusals: account not `ACTIVE`; company inactive; Sales Executive or Driver profile inactive; **Retailer whose "allow direct ordering" flag is off**.

**Tokens.** Access token: HS256 JWT, **15 minutes**, signed with `JWT_SECRET` (must be ≥ 32 characters or every request fails). Refresh token: random, stored in `refresh_tokens`, **30 days**, sent as the `sfa_refresh` cookie (`HttpOnly`, `SameSite=Lax`, `Secure` when `APP_ENV=production`). Logout revokes the refresh token; "log out everywhere" revokes all.

**Single device.** For **Sales Executive and Retailer** only, a new login revokes the user's other sessions and every request checks that its session is still live — the older device is signed out immediately. Super Admin and Driver may be signed in on several devices.

**Forced password change.** When an admin sets or resets a password, `must_change_password = 1`; the API refuses everything except `POST /auth/change-password` until it is changed.

**Authorisation — three layers:**

1. **Route roles** in `routes.php` (`[]` public, `['*']` any signed-in user, or a role list). Public routes are only login, refresh and logout (E35 §3.1).
2. **Controller checks**, e.g. drivers cannot place orders (P16, 2026-09-28), executives can only order for shops assigned to them, retailers only for their own shop, status changes limited by `OrderStatus::PERMITTED_BY_ROLE` (Driver has none).
3. **Row scope** (`Auth::orderScope()`, `OrderFilter`): Sales Executive → orders where `sales_executive_id` is theirs; Retailer → own shop's orders; **all other roles → no row filter.**

> **OBS-1 — CONFIRMED 2026-09-29 (isolated test, not a production reproduction):** because layer 3 applies no filter for the Driver role, a driver's token reads company-wide orders, invoice/bill/challan PDFs, payments and sales reports through the `['*']` read routes (9 routes), although the driver's screens never call them. Minimal correction and the owner decision are in [CODE_FINDINGS_VERIFICATION.md](CODE_FINDINGS_VERIFICATION.md#obs-1--driver-access-to-unrelated-business-data). **Fixed by P18, deployed 2026-09-29 13:20Z** — the working tree again equals production for these 6 files (`.release-audit/release-packages/P18_handover_safeguards/`).

---

## 8. Database

### 8.1 Engine and conventions

MariaDB 11.8, InnoDB, `utf8mb4`. Primary keys are UUID strings. Almost every table carries `tenant_id`. Money and quantities are `DECIMAL`; PHP handles them as strings through `Support/Money`. Timestamps are stored in **UTC**; the business day is **IST** (`Support/Clock`). Most master records are **soft-deleted** (`deleted_at` set), never removed. About 172 foreign keys enforce relationships (E35 §3.4).

Important uniqueness rules (E35 §3.4, E29): one invoice per order; unique order, invoice, credit-note and plan numbers; one attendance record per executive per day; one active vehicle plan per order; weekday beat assignments; idempotency keys for payments, refunds, credit notes, closures, returns and delivery events; unique `(tenant, phone)` and `(tenant, email)` for users; unique SKU and codes for masters.

### 8.2 Core relationships

```mermaid
erDiagram
  TENANTS ||--o{ USERS : has
  USERS |o--o| SALES_EXECUTIVES : "profile of"
  USERS |o--o| RETAILERS : "portal login of"
  USERS |o--o| DRIVERS : "profile of"
  SALES_EXECUTIVES ||--o{ RETAILERS : "assigned"
  ROUTES ||--o{ RETAILERS : "beat"
  SALES_EXECUTIVES ||--o{ SALES_EXECUTIVE_ROUTES : "weekday beats"
  RETAILERS ||--o{ RETAILER_ADDRESSES : has
  RETAILERS ||--o{ ORDERS : places
  SALES_EXECUTIVES ||--o{ ORDERS : "credited to"
  ORDERS ||--|{ ORDER_ITEMS : contains
  PRODUCTS ||--o{ ORDER_ITEMS : "snapshotted in"
  ORDERS ||--o| INVOICES : "raised at dispatch"
  INVOICES ||--o| DOCUMENT_SELLER_SNAPSHOTS : "frozen seller"
  ORDERS ||--o{ PAYMENTS : "collected"
  ORDERS ||--o{ CREDIT_NOTES : "adjusted by"
  CREDIT_NOTES ||--|{ CREDIT_NOTE_ITEMS : lines
  ORDERS ||--o{ REFUNDS : "payout recorded"
  VEHICLE_PLANS ||--o{ VEHICLE_PLAN_ORDERS : carries
  ORDERS ||--o{ VEHICLE_PLAN_ORDERS : "planned on"
  VEHICLE_PLANS ||--o{ VEHICLE_PLAN_STOPS : stops
  VEHICLES ||--o{ VEHICLE_PLANS : uses
  DRIVERS ||--o{ VEHICLE_PLANS : drives
  GODOWNS ||--o{ VEHICLE_PLANS : "starts from"
  VEHICLE_PLANS ||--o{ DELIVERY_EVENTS : records
  ORDERS ||--o{ DELIVERY_EVENTS : "attempts"
  DELIVERY_EVENTS ||--o{ DELIVERY_EVENT_ITEMS : "item quantities"
  DELIVERY_EVENTS ||--o{ POD_EVIDENCE : "photo / signature"
  ORDER_ITEMS ||--o{ PARTIAL_DELIVERY_CLOSURES : "closed qty"
  DELIVERY_EVENT_ITEMS ||--o{ DELIVERY_REJECTION_RETURNS : "returned qty"
  PRODUCTS ||--o{ STOCK_MOVEMENTS : "ledger"
  SALES_EXECUTIVES ||--o{ ATTENDANCE_RECORDS : "daily punch"
```

### 8.3 Table glossary

Compiled from the 2026-09-21 structure capture (E30) plus later migrations (E29). Production has **60** tables (E01-k); this list has 61 names — reconcile with `SHOW TABLES` (OBS-8).

| Group | Tables | Notes |
|---|---|---|
| Identity & security | `tenants`, `users`, `refresh_tokens`, `password_reset_tokens`, `login_attempts`, `audit_logs`, `notifications`, `settings` | `tenants` also holds the seller details printed on documents (Company Settings) |
| People & field structure | `sales_executives`, `sales_executive_areas`, `sales_executive_routes` (weekday beats), `areas`, `routes` (beats), `beat_change_requests`, `retailers`, `retailer_addresses`, `drivers` | `retailers.outstanding_amount` is a lifetime total of delivered value — **not** current debt; `retailers.opening_balance` is read by no calculation (E36 Part 5B) |
| Catalogue | `products`, `categories`, `brands`, `units`, `tax_rates`, `price_lists`, `price_list_items` | `products.bag_size_kg/bag_size_pieces` drive bag incentives |
| Orders & documents | `orders`, `order_items`, `order_status_history`, `order_rate_change_requests`, `invoices`, `number_sequences`, `document_seller_snapshots` | `order_items` freezes name, price, tax and bag size at order time |
| Money | `payments`, `refunds`, `credit_notes`, `credit_note_items` | Payments are reversed, never edited; refunds are corrected, never edited |
| Stock | `stock_movements` | Types: PURCHASE, SALE, RETURN, ADJUSTMENT, DAMAGE, REJECTED_RETURN, RETURN_REDISPATCH |
| Logistics | `vehicles`, `godowns`, `vehicle_plans`, `vehicle_plan_orders`, `vehicle_plan_order_items`, `vehicle_plan_stops`, `delivery_events`, `delivery_event_items`, `pod_evidence`, `partial_delivery_closures`, `delivery_rejection_returns`, `delivery_return_reconsumptions` | |
| Performance | `attendance_records`, `daily_targets`, `targets`, `incentive_rules`, `incentive_rule_slabs`, `incentive_ledger` | `incentive_ledger` unused (0 rows, E35) |
| Unused / future | `carts`, `cart_items`, `offers`, `offer_products`, `banners` | Schema exists; no delivered feature uses them (E35 §1) |
| Operations | `schema_migrations` | Ledger of applied migrations (27 rows) |

---

## 9. Order-to-payment lifecycle

Verified from `OrderStatus.php`, `OrderService.php`, `PaymentService.php`, `OrderFinancialPosition.php` (E06, E07, E14, E15).

```mermaid
flowchart TD
  P["PENDING<br/>order placed · number SO/…<br/>stock reserved (not deducted)"]
  A["APPROVED<br/>(admin; blocked while a rate request is pending)"]
  K["PACKED (admin)"]
  DS["DISPATCHED<br/>stock deducted · tax invoice INV/… raised once<br/>seller details frozen"]
  O["OUT_FOR_DELIVERY"]
  DV["DELIVERED<br/>target achievement + delivered value credited"]
  X["CANCELLED<br/>(stock restored only if it had left)"]
  RJ["REJECTED<br/>(server only; no screen)"]

  P --> A --> K --> DS --> O --> DV
  P --> X
  A --> X
  K --> X
  DS --> X
  O --> X
  P --> RJ

  subgraph Money["Money (any time from APPROVED onward)"]
    PAY["Add payment<br/>≤ collectible amount"]
    CN["Credit note<br/>(only for closed quantity; needs invoice)"]
    RF["Record completed refund<br/>(only when refund due)"]
  end
  A -.-> PAY
  DS -.-> CN
  CN -.-> RF
```

Key points for maintainers:

* **Invoice timing:** the tax invoice is created inside the `PACKED → DISPATCHED` transition, whether dispatch happens through a vehicle plan or by the admin's **Dispatched** button on Order details. There is never a second invoice for the same order (`raiseInvoice()` returns early if one exists; unique key).
* **Two ways to reach Delivered:** (a) the admin presses the status buttons on Order details (the common practice on production: 714 orders Out for Delivery, 15 Delivered, E01-k); (b) a driver records delivery on a dispatched plan.
* **Cancellation after dispatch** is refused if any money is still received (reverse payments first) or if any item was delivered, returned or closed.
* **Payment status** (`UNPAID`, `PARTIAL`, `PAID`, `REFUND_DUE`, `CREDITED`) is computed by `OrderFinancialPosition::settlementStatus()` and stored on the order inside every money write (E14; P12).

---

## 10. Vehicle planning and delivery

Verified from `VehiclePlanService.php`, `DriverPortalService.php`, reconciliation and return services (E10–E12).

```mermaid
flowchart TD
  subgraph Plan["Vehicle plan (admin)"]
    DR["DRAFT<br/>Save Draft: vehicle, driver, godown,<br/>eligible orders (APPROVED / PACKED)"]
    PL["PLANNED<br/>Mark as Planned"]
    DP["DISPATCHED<br/>Dispatch Vehicle: every first-time order must be PACKED;<br/>each order → DISPATCHED (stock −, invoice)"]
    CP["COMPLETED<br/>Complete Plan"]
    CX["CANCELLED<br/>Cancel Plan (DRAFT/PLANNED only)"]
    DR --> PL
    PL -->|Reopen to Draft| DR
    DR --> CX
    PL --> CX
    PL --> DP --> CP
  end

  subgraph Driver["Driver — My Deliveries (plan must be DISPATCHED)"]
    AR["Arrived at This Stop"]
    DL["Delivered<br/>per item: delivered qty + rejected qty (+reason)<br/>photo / signature or exception reason"]
    FL["Failed (reason required) / Skip"]
  end
  DP --> AR --> DL
  AR --> FL

  DL -->|"all quantity delivered"| DONE["Order DELIVERED<br/>value credited incrementally"]
  DL -->|"some quantity remains"| OFD["Order stays OUT_FOR_DELIVERY<br/>rejected qty = pending return"]
  FL --> SAME["Order status unchanged"]

  subgraph Reconcile["Delivery Reconciliation (admin)"]
    RR["Receive Rejected Return<br/>RESTOCK (stock +) or WRITTEN_OFF<br/>(whenever rejected goods are back)"]
    CR["Close Remaining Quantity<br/>(plan COMPLETED; permanent;<br/>makes qty creditable)"]
    RL["Release Remaining for Re-planning<br/>(plan COMPLETED)<br/>→ eligible for a new plan"]
  end
  OFD --> CP
  OFD --> RR
  CP --> CR
  CP --> RL
  RL -->|"new plan; re-dispatch consumes stock<br/>only for goods that came back"| DR
  CR --> CN["Issue credit note (optional)"]
```

Notes:

* **Eligibility for a new plan:** order status APPROVED or PACKED and not already on an active plan; or OUT_FOR_DELIVERY with a release for re-planning (E10 lines 34, 2464–2472).
* **Complete Plan** never changes orders, stock, invoices or payments (routes.php comment at line 153).
* **Delivery attempts** are ordered by `created_at, order_event_seq, id` (P14). Any new writer of `delivery_events` must set `order_event_seq`, and any new reader must include it in `ORDER BY` (E39).
* **Production usage:** 13 plans in total; 6 still DISPATCHED since 2026-09-19; 0 item-level deliveries, closures, returns, releases (E01-k). The partial-delivery path is deployed and tested locally but **has not yet run on real data**.

---

## 11. Files, uploads and documents

| Kind | Stored at | Access | Limits |
|---|---|---|---|
| Product, retailer and profile images | `public_html/uploads/YYYY/MM/<uuid>.<ext>` via `POST /files/images` | Public static URL (random name; listing blocked) | ≤ 5 MB; type detected from file content: JPEG, PNG, WebP, GIF, AVIF, HEIC, BMP or TIFF (E23) |
| Attendance selfies | `public_html/uploads/attendance/YYYY/MM/<uuid>.<ext>` | Public static URL (OBS-5) | ≤ 5 MB; resized to ≤ 1080 px when possible (E19) |
| Proof-of-delivery photos and signatures | `storage/pod_evidence/…` (outside the web root; `.htaccess` denies all) | Only via `GET /evidence/{id}/view` for Super Admin and the driver concerned | Two-step stage + finalise; SHA-256 recorded (E23) |
| Company logo | Stored via Company Settings | Not printed on PDFs (E37 OPERATIONS "Known limits") | — |
| PDFs (Bill, Challan, Tax invoice, Credit note) | Generated on request by mPDF; not stored | See §17 | Tax invoice uses the seller snapshot frozen at dispatch; Bill reads the current order |

---

## 12. Hosting layout and environments

**Only one environment exists: production.** There is no staging site. Testing is done on the developer's computer with throwaway databases and Docker images that reproduce PHP 8.2 + MariaDB 11.8 (E37).

Server layout (paths relative to the hosting account's home directory; E01, E37):

```
~/domains/sadms.shop/
├── public_html/                 ← web document root
│   ├── index.html               ← SPA entry (swapped last on deploy)
│   ├── assets/                  ← hashed JS/CSS (old builds kept)
│   ├── index.php                ← PHP front controller for /api/v1
│   ├── .htaccess                ← routing, redirects, caching
│   ├── uploads/                 ← public images and selfies
│   ├── backup-app/              ← public pages required by Google for the backup app (P17)
│   └── index.html.bak_* …       ← previous index files (rollback points)
├── src/                         ← PHP application code
├── bin/                         ← CLI jobs (finalize-attendance.php, ensure-targets.php, backfill…)
├── vendor/                      ← mPDF, PhpSpreadsheet
├── storage/pod_evidence/        ← private delivery proofs
├── .env                         ← secrets
├── error_log                    ← old PHP log (last written 2026-09-07)
└── backup_* / backups_* …       ← many dated deployment backups (see OBS-7)
~/backups/pod_automated/YYYY-MM-DD/   ← daily DB + proof backups
~/sadms_release_backups/pre_*/        ← per-release backups with recovery kits
~/sadms-backup/                       ← off-site backup tooling (P15)
~/.logs/                              ← Hostinger per-job cron logs, PHP error log
```

**Domain and SSL:** `sadms.shop` with DNS on Hostinger's parking nameservers (`dns-parking.com`); `www` redirects to the apex domain in `.htaccess`; Let's Encrypt certificate (renewal handled by Hostinger — **renewal settings not verified**, check in hPanel). No MX or SPF records: the domain cannot receive e-mail and server-sent e-mail is best-effort (E01-b, E32).

---

## 13. Build, deployment, rollback and verification

> These procedures are **verified from the project**: they are documented in `docs/DEPLOYMENT.md` (E37) and were followed for every release P1–P17 recorded in `DEPLOYMENT_LOG.md` (E34). They were **not executed** during this handover. Commands containing server paths assume SSH access to the hosting account.

### 13.1 Permanent rules (learned from the 2026-08-23 white-screen outage, E39)

1. Deploy the **complete** build: `index.html` plus every file it references. Never upload only the entry bundle.
2. Never delete or move old `assets/` first. Never mix `index.html` from one build with assets from another.
3. Take a timestamped backup before every deployment.
4. Verify **every** asset referenced by the new `index.html` returns HTTP 200 with the right content type before declaring success.
5. Never replace `routes.php` wholesale from a working copy; only apply a reviewed patch built on the production baseline.
6. Never deploy several unreleased changes together; never run migrations "to see"; never create test transactions on production.

### 13.2 Frontend (verified procedure, summary)

```bash
# 1. Build (the API URL MUST be set explicitly)
cd apps/web
VITE_API_URL=https://sadms.shop/api/v1 npm run build     # runs tsc -b && vite build → dist/
# 2. Check the bundle contains https://sadms.shop/api/v1 and no "localhost"
# 3. On the server: back up public_html/index.html as index.html.bak_before_<name>_<UTC timestamp>
# 4. Upload the new dist/assets/* first (do not delete anything); verify SHA-256 of each on the server
# 5. Fetch every referenced asset through https://sadms.shop/assets/... → 200
# 6. Upload index.html as index.html.new_<name>, verify, then atomically: mv -f index.html.new_<name> index.html
# 7. Re-check: GET / returns the new index; GET /api/v1/auth/me → 401 JSON; owner signs in and checks each role
```

**Rollback:** copy the backed-up `index.html.bak_…` back over `index.html` (old assets are still present).

### 13.3 Backend (verified procedure, summary)

1. Hash the production files you will replace and confirm they match the baseline your change was built on.
2. Back up each file (and, if the schema changes, take a fresh `mysqldump --single-transaction` and verify it).
3. Upload to a staging name next to the target, run `php -l`, verify SHA-256, then `mv` into place (atomic).
4. Check: unauthenticated calls to new routes return 401 (not 404/500); the error log stays quiet.
5. **Rollback:** restore the backed-up files. A code rollback does **not** undo data already written; each release manifest in `.release-audit/release-packages/P*/MANIFEST.md` states its own safe rollback.

### 13.4 Database migrations

Apply by hand, one file at a time, in filename order, after a verified backup; insert a row into `schema_migrations`; update `database/MIGRATIONS.md`. Never edit an applied migration — add a new file. Guarded rollbacks in `database/rollbacks/` refuse to run once the feature holds data.

### 13.5 Post-deployment verification checklist

| Check | Expected |
|---|---|
| `curl -s -o /dev/null -w '%{http_code}' https://sadms.shop/` | 200 |
| `curl -s https://sadms.shop/api/v1/auth/me` | 401 with JSON body (HTML or 500 = broken backend) |
| Every `/assets/*` referenced by live `index.html` | 200 |
| `~/.logs/error_log_sadms_shop` | no new entries |
| Owner signs in as each role and opens the changed screen | works; no "Access denied" where not expected |

Note: `/api/health` returns the SPA page, not a real health check (E39). Use `/api/v1/auth/me` → 401 as the liveness probe.

---

## 14. Scheduled jobs and external services

| Job | Schedule (server = UTC) | IST | Command | Status |
|---|---|---|---|---|
| Daily DB + proof-of-delivery backup | 21:30 daily | 03:00 | `apps/api-php/scripts/backup_pod.sh` (server copy) | **Running** — last run 2026-09-28 21:30 success (E01-h) |
| Attendance finalisation | 18:45 daily | 00:15 | `php bin/finalize-attendance.php` | **Running** — last run 2026-09-28 "Finalized 2 of 2" (E01-h) |
| Off-site encrypted copy | proposed 22:15 daily | 03:45 | `~/sadms-backup/bin/run_job.sh offsite …` | **Not scheduled** (no job log; E01-i). Runs so far were manual. |
| Backup health check | proposed 23:30 daily | 05:00 | `run_job.sh health …` | **Not scheduled** |
| Weekly digest | proposed Sunday 23:45 | Mon 05:15 | `backup_health.sh --digest` | **Not scheduled** |
| Target rows | none | — | `bin/ensure-targets.php` | **Never scheduled**; encodes a retired KG scheme — do not schedule without an owner decision (E35 G3) |

Schedules are managed only in **hPanel → Advanced → Cron Jobs**; the `crontab` command does not exist on this host. Each job that runs creates a `~/.logs/cronjob_<id>` file.

**External services actually used:** Hostinger (hosting, DNS, database, SSL); Google Drive + a Google Cloud OAuth client owned by the client (off-site backups, `drive.file` scope); Google Search Console verification (TXT record, for the OAuth app branding); Let's Encrypt (certificate). **Planned but not configured:** Healthchecks.io monitoring (ping URLs empty, E01-i). **Not used:** SMS, e-mail sending by the application, payment gateways, maps API keys (driver navigation opens a Google Maps link; route maps use Leaflet), accounting software.

---

## 15. Logging and error handling

| Log | Location | Contents |
|---|---|---|
| PHP error log | `~/.logs/error_log_sadms_shop` (current; last written 2026-09-28 04:52 UTC); `~/domains/sadms.shop/error_log` (older) | Uncaught exceptions with file/line; database errors |
| Cron job logs | `~/.logs/cronjob_*` | Output of each scheduled run |
| Backup logs | `~/backups/pod_automated/<date>/manifest_*.txt`; `~/sadms-backup/state/*.log`, `offsite_ledger.tsv` | Status, checksums, VERIFIED rows |
| Audit trail | `audit_logs` table | Who did what (status changes, prints, uploads, plan actions). No screen shows it; query read-only. |
| Login attempts | `login_attempts` table | For lock-out investigation |
| Hostinger access logs | hPanel | Not inspected |

API errors reach the browser as JSON `{ success:false, error:{ code, message, details } }`; the frontend shows them as toasts. No external error-tracking service is configured.

---

## 16. Tenant (company) isolation

The code is multi-tenant: every query is scoped by the signed-in user's `tenant_id` (never taken from the request), and tests use a second tenant to prove separation (E35 A3). **Production has exactly one tenant** (E01-k). Multi-company SaaS operation is **not part of the delivered scope** (E35 §1).

---

## 17. API inventory

Base URL `https://sadms.shop/api/v1`. Roles: **SA** Super Admin, **SE** Sales Executive, **RT** Retailer, **DR** Driver, **\*** any signed-in user (scoped inside the handler), **public** no login. Source: `routes.php` (E02).

### Authentication
| Method | Path | Roles | Purpose / side effects |
|---|---|---|---|
| POST | `/auth/login` | public | Sign in; records attempt; sets refresh cookie; revokes other sessions for SE/RT |
| POST | `/auth/refresh` | public | New access token from the cookie |
| POST | `/auth/logout` | public | Revokes the current refresh token |
| GET | `/auth/me` | \* | Current user |
| POST | `/auth/logout-all` | \* | Revokes all sessions |
| POST | `/auth/change-password` | \* | Changes password; clears forced-change flag |

### Masters (same shape for `categories`, `brands`, `units`, `tax-rates`, `areas`, `routes`, `price-lists`, `banners`, `offers`)
| Method | Path | Roles | Purpose |
|---|---|---|---|
| GET | `/masters/{resource}/options`, `/masters/{resource}`, `/masters/{resource}/{id}` | SA, SE | Read |
| POST · PATCH · DELETE | `/masters/{resource}[/{id}]` | SA | Create · update · soft-delete |

`price-lists`, `banners` and `offers` have API routes but **no menu item** (not part of the delivered scope).

### Products and stock
| Method | Path | Roles | Purpose / side effects |
|---|---|---|---|
| GET | `/products`, `/products/{id}` | SA, SE, RT | Read catalogue |
| POST · PATCH · DELETE | `/products[/{id}]` | SA | Create (opening stock recorded as ADJUSTMENT) · update · soft-delete |
| POST | `/products/{id}/stock` | SA | Stock movement PURCHASE/ADJUSTMENT/DAMAGE/RETURN; changes `stock_qty`; refuses negative result |
| GET | `/products/{id}/stock-movements` | SA | Stock ledger |

### Vehicles, drivers, godowns (all SA)
`GET/POST/PATCH/DELETE /vehicles…`, `/drivers…` (+ `POST /drivers/{id}/reset-password`), `/godowns…`, each with `/options`. Creating a driver with a password also creates a DRIVER login (forced password change on first sign-in).

### Vehicle plans (all SA)
| Method | Path | Side effects |
|---|---|---|
| GET | `/vehicle-plans/eligible-orders`, `/vehicle-plans`, `/vehicle-plans/{id}`, `/vehicle-plans/{id}/delivery-events` | Read |
| POST | `/vehicle-plans` | Create DRAFT; number VP/… |
| PATCH | `/vehicle-plans/{id}` | Edit draft (vehicle, driver, godown, notes) |
| POST · DELETE | `/vehicle-plans/{id}/orders`, `/vehicle-plans/{id}/orders/{orderId}` | Add / remove order |
| PATCH | `/vehicle-plans/{id}/sequence`, `/vehicle-plans/{id}/stops/sequence` | Reorder orders / stops |
| POST | `/vehicle-plans/{id}/plan` · `/reopen` · `/cancel` | DRAFT→PLANNED · PLANNED→DRAFT · →CANCELLED |
| POST | `/vehicle-plans/{id}/dispatch` | PLANNED→DISPATCHED; each first-time order PACKED→DISPATCHED (stock −, invoice); re-plan members consume returned stock |
| POST | `/vehicle-plans/{id}/complete` | DISPATCHED→COMPLETED; no order/stock/money change |
| POST | `/vehicle-plans/{id}/orders/{orderId}/release-for-replan` | Capability RELEASE_FOR_REPLAN; makes remaining quantity plannable again |
| GET | `/vehicle-plans/{id}/orders/{orderId}/pod-evidence`, `/orders/{orderId}/pod-evidence` | Proof-of-delivery metadata |

### Driver portal (all DR)
| Method | Path | Side effects |
|---|---|---|
| GET | `/driver/vehicle-plans`, `/driver/vehicle-plans/{id}` | Own assigned plans |
| POST | `/driver/vehicle-plans/{id}/stops/{stopId}/arrived` | ARRIVED event |
| POST | `/driver/vehicle-plans/{id}/orders/{orderId}/delivered` | Whole-order or item-level delivery; order → OUT_FOR_DELIVERY/DELIVERED; delivered value credited |
| POST | `…/failed` (reason required) · `…/skipped` | Event only; order status unchanged |
| POST · GET | `…/orders/{orderId}/evidence`, `/driver/evidence/{evidenceId}/finalize`, `…/delivered-event` | Photo/signature upload and recovery |
| GET | `/evidence/{evidenceId}/view` | SA, DR — view proof image |

### Orders, reconciliation and money
| Method | Path | Roles | Side effects |
|---|---|---|---|
| GET | `/orders`, `/orders/{id}`, `/orders/{id}/invoice` | \* (row-scoped for SE/RT; see OBS-1) | Read |
| POST | `/orders` | SA, SE (assigned shops), RT (own shop); DR refused | Creates PENDING order, number SO/… |
| POST | `/orders/{id}/status` | SA (all forward steps, cancel, reject); SE/RT (cancel only) | Transition with effects in §9 |
| GET | `/orders/queue/pending` | SA | Pending queue (no screen uses it) |
| POST · GET | `/orders/{orderId}/rate-requests` | SE create; SA/SE read | Rate change request on a PENDING order line |
| GET · PATCH | `/rate-requests`, `/rate-requests/{id}/approve`, `/reject` | SA | Decide; approval re-prices the line and re-sums totals |
| GET | `/orders/{id}/delivery-reconciliation` | SA | Delivered / rejected / closed / remaining per item; attempt history |
| POST | `/orders/{id}/delivery-reconciliation/close-remaining` | SA | Capability CLOSE_REMAINING; writes closure only |
| POST | `/orders/{id}/delivery-reconciliation/returns` | SA | Capability RECEIVE_RETURN; RESTOCK raises stock |
| GET · POST | `/orders/{id}/credit-notes` | SA | Eligibility · issue (number CN/…) |
| GET | `/orders/{id}/credit-notes/{creditNoteId}/document.pdf` | SA | Credit-note PDF |
| POST | `/orders/{id}/refunds`, `/orders/{id}/refunds/{refundId}/correct` | SA | Capability RECORD_REFUND; records an external payout / correction |
| GET · POST | `/orders/{orderId}/payments` | read \*; add SA, SE | Add payment (≤ collectible) |
| GET | `/payments` | SA, SE (own) | Payment list |
| POST | `/payments/{paymentId}/reverse` | SA | Reverse a payment (reason) |

### Field force
| Method | Path | Roles | Purpose |
|---|---|---|---|
| GET | `/retailers/options`, `/retailers` · `/retailers/{id}` | SA, SE · SA, SE, RT | Read |
| POST · PATCH | `/retailers`, `/retailers/{id}`, `/retailers/{id}/addresses` | SA, SE | Create / edit / add address |
| DELETE | `/retailers/{id}` | SA | Soft-delete |
| GET | `/sales-executives/options` | SA, SE | Dropdown |
| GET | `/sales-executives/me/beat-today` | SE | Today's beat |
| POST | `/sales-executives/me/beat-change-requests` | SE | Request a same-day beat change |
| GET · PATCH | `/sales-executives/beat-change-requests`, `…/{id}/approve`, `…/{id}/reject` | SA | Decide requests |
| GET | `/sales-executives/beat-ownership` | SA | Which executive owns which beat |
| GET · POST · PATCH · DELETE | `/sales-executives[/{id}]`, `POST /sales-executives/{id}/reset-password` | SA | Manage executives (creates the user) |
| GET | `/sales-executives/{id}/product-sales` | SA, SE (own id) | Product sales for one executive |
| GET | `/attendance/today`, `/attendance/history` | SA, SE | Read |
| POST | `/attendance/punch-in`, `/attendance/punch-out` | SE | Multipart with selfie + GPS |
| POST | `/attendance/targets` | SA | Assign a daily target |

### Dashboards, reports, incentives, documents, other
| Method | Path | Roles | Purpose |
|---|---|---|---|
| GET | `/dashboard/summary`, `/dashboard/sales-trend`, `/dashboard/top-performers`, `/dashboard/target-progress` | SA, SE | Staff dashboard |
| GET | `/dashboard/my-orders` | RT | Retailer dashboard |
| GET | `/reports/dimensions`, `/reports/sales` | \* | Sales report (12 dimensions) |
| GET | `/reports/sales/export.csv` | SA, SE | CSV |
| GET | `/reports/payment-summary` | SA, SE | Payment / Collection Summary |
| GET | `/reports/vehicle-plan-summary`, `…/export.xlsx`, `…/order-details`, `…/client-report.xlsx` | SA | Vehicle Plan Summary + Excel + Client Report |
| GET | `/order-summary/export.xlsx` | SA | Detailed order Excel |
| GET · POST · PATCH · DELETE | `/incentives/rules…`, `/incentives/rules/{id}/slabs` | SA | Incentive rules |
| GET | `/incentives/calculate`, `/incentives/bag-summary` | SA, SE | Incentive figures |
| GET | `/documents/orders/{id}/invoice.pdf` · `purchase-order.pdf` · `challan.pdf` | \* (row-scoped) | Tax invoice (after dispatch) · Bill · Challan; each print is audited |
| GET · PATCH | `/company` | SA | Company Settings (seller details) |
| POST | `/files/images` | SA, SE | Image upload |
| GET · POST | `/notifications`, `/notifications/read` | \* | Bell |
| GET | `/events` | \* | Server-Sent Events stream |

A generated route table also exists in `docs/API-ROUTES.md` (E37); `routes.php` is authoritative.

---

## 18. Migration inventory

All 27 files in `apps/api-php/database/migrations/` are **applied on production**; the production `schema_migrations` ledger has 27 rows (E01-k, E29). The ledger table itself was created on 2026-09-24 (P7) and back-filled.

| Dates | Files (short) | Purpose |
|---|---|---|
| 09-04 → 09-05 | order_rate_change_requests; payment_tracking | Rate approval; payments |
| 09-06 → 09-08 | vehicle_planning, plan number sequence, drivers, DRIVER role, plan driver/godown links, godowns, stops, plan completion, delivery_events | Vehicle planning and driver portal |
| 09-09 → 09-10 | pod_evidence; delivery_events POD exceptions; partial_delivery_foundation | Proof of delivery; partial delivery + credit-note tables |
| 09-12 → 09-18 | partial_delivery_closures; vehicle_plan_order_items; replan release state; closure idempotency; credit_notes idempotency; delivery_rejection_returns | Closure, re-planning, returns |
| 09-22 → 09-23 | stock_movement_types; document_seller_snapshots | New stock types; frozen seller details |
| 09-25 → 09-27 | refunds; orders payment_status settlement (+ROLLBACK); delivery_events order sequence (+ROLLBACK) | Refund register; P12; P14 |

**Base schema gap:** the tables that existed before 2026-09-04 (users, orders, products, …) have **no migration or schema file in the local project**. A new environment must be created from a database backup (structure from E30 or a dump). A clean `schema.sql` generated from production structure is recommended technical work.

---

## 19. Environment variables

Server `.env` (names observed on production, E01-e; values never recorded here):

| Variable | Purpose | Notes |
|---|---|---|
| `APP_ENV` | `production` hides error details and marks the refresh cookie `Secure` | |
| `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASS` | Database connection | Hostinger MySQL/MariaDB user |
| `JWT_SECRET` | Signs access tokens | ≥ 32 characters. Changing it signs everyone out (acceptable in an emergency) |
| `CORS_ORIGIN` | Comma-separated allowed browser origins for cross-origin calls | Production is same-origin |
| `LOGIN_MAX_ATTEMPTS`, `LOGIN_WINDOW_MINUTES` | Login throttling (defaults 5 / 15) | |

Read by code but **not set** on production (defaults apply): `TARGET_DAILY_KG`, `TARGET_MONTHLY_KG`, `TARGET_DAILY_INCENTIVE`, `TARGET_MONTHLY_INCENTIVE` (used only by `bin/ensure-targets.php`).

Frontend build variable: `VITE_API_URL` (`apps/web/.env.example` = `https://sadms.shop/api/v1`).

Off-site backup settings live in `~/sadms-backup/etc/backup.conf` (`ALERT_TO`, `ALERT_FROM`, `HC_OFFSITE_URL`, `HC_HEALTH_URL`, `HC_PRUNE_URL`, retention numbers) and `~/sadms-backup/etc/rclone.conf` (Google token and encryption passwords — secret).

---

## 20. Local installation and tests

> Commands below are **verified from the project's own scripts and docs** unless marked *proposed*.

**Frontend**

```bash
cd sfa-oms && npm install                      # installs all workspaces (incl. the legacy Node app)
cd apps/web && npm run dev                      # Vite dev server on :5173 (set VITE_API_URL to your local API)
npx vitest run && npx tsc --noEmit              # tests + type check
VITE_API_URL=https://sadms.shop/api/v1 npm run build
```

Result on 2026-09-29: **71 test files, 874 tests passed** (E40).

**Backend** (*proposed outline — validate before relying on it*): install PHP 8.2 and MariaDB 11.8 (or use the `sadms-php82` Docker image built from `.release-audit/release-packages/rehearsal/Dockerfile` plus `mariadb:11.8`); restore a **sanitised** database copy (never keep real customer data on a laptop); create `apps/api-php/.env` with the variables in §19 and `APP_ENV=development`; run `php -S 127.0.0.1:8090 apps/api-php/public_html/index.php`.

**Backend tests** (verified): `cd apps/api-php && scripts/run_backend_tests.sh`. Each `test_*.php` creates its own throwaway database schema and local PHP server. **Run sequentially only** — overlapping runs corrupt the shared test database and produce false failures; the runner kills stray `php -S` servers. Last recorded: **74 files, 1,418 assertions, all passing** on 2026-09-28, also on PHP 8.2.33 + MariaDB 11.8.9 (E40, not re-run in this inspection). One earlier one-off failure in `test_vehicle_plan_stops.php` did not recur and remains **unexplained** (E35 §3.9).

**Coverage limits:** tests use synthetic data; no end-to-end browser test runs against production; authenticated screens on production have not been checked by the developer (no credentials were used); OBS-1 and OBS-2 have no tests.

---

## 21. Repository map and important files

```
sfa-oms/
├── apps/web/                         React SPA (the live frontend source)
│   ├── src/App.tsx                   routes and role guards
│   ├── src/components/layout/AppShell.tsx   menus
│   ├── src/lib/api.ts                API client and token refresh
│   ├── src/lib/legacyContract.ts     version-skew normalisation
│   ├── src/pages/*.tsx               one file per screen (ignore *.bak*, *.backup, *.before_* copies)
│   └── test/                         Vitest tests
├── apps/api-php/                     PHP API (the live backend source)
│   ├── public_html/index.php         front controller
│   ├── src/routes.php                every route + capabilities
│   ├── src/Core, src/Domain, src/Http/Controllers, src/Support
│   ├── bin/                          scheduled/CLI jobs
│   ├── database/migrations, rollbacks, MIGRATIONS.md
│   ├── scripts/                      backup_pod.sh, restore_drill.sh, run_backend_tests.sh, …
│   ├── docs/                         design audits (7A–7E), POD backup/recovery
│   └── test_*.php                    backend test suites
├── packages/shared/                  shared types/labels used by apps/web
├── apps/api/, docker-compose.yml     LEGACY Node/PostgreSQL — not deployed
├── docs/                             ARCHITECTURE, OPERATIONS, DEPLOYMENT, USER-GUIDE, API-ROUTES
├── .release-audit/                   release packages P1–P17, deployment log, assessments (INTERNAL)
└── HANDOVER/                         this handover package
```

| File | Why it matters |
|---|---|
| `apps/api-php/src/routes.php` | The whole API surface and feature switches. Patch, never replace. |
| `apps/api-php/src/Domain/OrderService.php` | Order creation, status changes, stock, invoice. Business rules have flipped before (rounding) — confirm with the owner before changing. |
| `apps/api-php/src/Domain/OrderFinancialPosition.php` | The one money calculation per order. |
| `apps/api-php/src/Domain/VehiclePlanService.php` | 3,261 lines; dispatch/re-plan logic; heavily tested. |
| `apps/api-php/src/Domain/DocumentBuilder.php` | PDFs; tax invoice must read the frozen invoice + seller snapshot, never the live order. |
| `apps/web/src/pages/OrderDetailPage.tsx` | Most-used admin screen; payment, credit note, reconciliation cards. |
| `.release-audit/release-packages/DEPLOYMENT_LOG.md` | What changed on production, when, with backup names. |

---

## 22. Troubleshooting entry points

| Symptom | First checks |
|---|---|
| Site shows a blank white page | Browser console for failed `/assets/*.js`; verify every asset in live `index.html` returns 200; roll back `index.html` (§13.2). History: 2026-08-23 outage. |
| Every API call returns 500 | `~/.logs/error_log_sadms_shop`; `php -l` on recently changed files; `.env` readable; `JWT_SECRET` length; DB reachable. History: 2026-08-24 login 500 fixed by restoring `routes.php`. |
| API returns HTML instead of JSON | `.htaccess` rewrite for `/api/v1/` or `index.php` missing |
| Login "credentials incorrect" for one user | Stored phone/e-mail format (10 digits for staff), account status, lock-out rows in `login_attempts` |
| Buttons missing on Delivery Reconciliation | Capability lines in `routes.php`; plan status must be COMPLETED; order eligibility |
| Backup job silent | `~/.logs/cronjob_*` timestamps; hPanel cron list; `~/backups/pod_automated/<today>` manifest `status=` |
| Off-site copy stale | `~/sadms-backup/state/offsite_ledger.tsv` last VERIFIED row; `last_offsite.log`; Google token validity (OAuth app must be "In production") |

---

## 23. Technical debt and maintenance risks

| # | Item | Risk | Suggested action |
|---|---|---|---|
| 1 | **No version control; source only on one laptop** | Loss of frontend source; no history | Create a private Git repository owned by the client; commit `sfa-oms/` (exclude `node_modules`, real data, `.env`) |
| 2 | OBS-1 Driver read scope — **fixed, P18 deployed 2026-09-29** | Driver accounts can read all orders, invoices, payments, sales reports | Restrict the 9 read routes + default-deny row scope ([findings](CODE_FINDINGS_VERIFICATION.md)) |
| 3 | OBS-2 manual Delivered after item-level delivery — **fixed, P18 deployed 2026-09-29** | Target, legacy outstanding and incentive over-count | Refuse manual Delivered when item-level rows exist; owner policy on partial orders |
| 3a | OBS-10 cancellation after dispatch by executives/retailers — **fixed, P18 deployed 2026-09-29** (office path unchanged; P19 decision) | Stock restored while goods are out; invoiced orders cancelled without credit note | Restrict by status after owner decision; role-filter `allowedTransitions` |
| 4 | No base schema file | Hard to build a new environment | Generate `schema.sql` from production structure; add to repo |
| 5 | No staging environment | Every release goes straight to production | Consider a Hostinger subdomain + separate DB for staging |
| 6 | Shared hosting account with 7 other sites; quotas visible only in hPanel | Disk/CPU exhaustion by another site | Monitor hPanel resource usage; consider a dedicated plan |
| 7 | Off-site backup not scheduled; no alerting | Silent backup failure | Complete P15 steps (see continuity guide) |
| 8 | Order placement has no idempotency key (OBS-4) | Duplicate order on double submit / flaky network | Add a client-generated key like payments |
| 9 | Selfies and shop photos public by URL (OBS-5) | Privacy exposure if links leak | Serve through an authenticated endpoint if the client requires |
| 10 | Stale docs (README, ROADMAP) and many `.bak` files (OBS-6, OBS-7) | Confusion for maintainers | Clean up after Git history exists |
| 11 | Company logo not printed; documents missing GSTIN/address until entered | Tax-document content gap | Client enters details (no code needed); logo printing is a small change if wanted |
| 12 | `retailers.outstanding_amount` misleading name; `opening_balance` unused | Misreading as current debt | Document; consider renaming in a future migration |
| 13 | Large files (`VehiclePlanService.php` 3,261 lines, `DriverPortalService.php` 1,922) | Hard to change safely | Change only with the existing tests; keep them green |
| 14 | Let's Encrypt certificate expires 2026-10-31 | Site warning if auto-renewal is off | Confirm auto-renewal in hPanel before mid-October |
