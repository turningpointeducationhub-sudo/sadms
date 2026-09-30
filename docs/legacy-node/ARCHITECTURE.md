# Architecture

How the system is put together, and why. Written for whoever inherits this
codebase — the reasoning matters more than the file list, because the file list
is discoverable and the reasoning is not.

---

## Shape

```
sfa-oms/
├── apps/
│   ├── api/                 Express 5 + TypeScript + Prisma
│   │   ├── prisma/
│   │   │   ├── schema.prisma    37 models, 16 enums
│   │   │   ├── seed.ts          demo book — ~8 weeks of orders
│   │   │   └── reset.ts         wipe to an empty, usable system
│   │   └── src/
│   │       ├── config/env.ts    environment, validated at boot
│   │       ├── db/prisma.ts     client + tenant-isolation extension
│   │       ├── lib/             crud, gst, money, jwt, storage, events, pdf
│   │       ├── middleware/      auth, error, validate, rate limit
│   │       ├── modules/         one folder per bounded area
│   │       └── routes.ts        the entire API surface on one screen
│   └── web/                 React 18 + Vite + Tailwind + Radix
│       └── src/
│           ├── components/ui/   shared primitives
│           ├── components/forms/ config-driven form renderer
│           ├── hooks/           URL-backed list state
│           ├── lib/api.ts       axios + transparent token refresh
│           ├── pages/           one per screen
│           └── store/auth.ts    session state
└── packages/shared/         contracts used by BOTH sides
```

`packages/shared` holds anything both sides must agree on: order status
transitions, GSTIN validation, currency formatting, status labels. A rule that
lives in one app and is re-implemented in the other will drift, and the drift
shows up as a screen offering a button the server rejects.

---

## The five decisions that shaped everything else

### 1. Multi-tenant from the first migration

Every business table carries `tenantId`, and uniqueness is scoped to it
(`@@unique([tenantId, sku])`), so two distributors can both own "SKU001".

A Prisma client extension injects the tenant filter into every query using
`AsyncLocalStorage`, so a service three layers deep cannot be called without
tenant context. The `tenantId` is spread **last** on create, so a payload that
tries to name a different tenant loses to the request's own context.

Retrofitting this later would mean rewriting every table and every query. It
costs almost nothing on day one and is close to impossible on day four hundred.

**What the extension cannot do:** it scopes *queries*, not the contents of a
create payload. Tenant A could reference tenant B's `unitId` in a new product —
the row would belong to A but point at B's data. `lib/tenantGuard.ts` closes
that, and is applied on every route that accepts a relation id. This was found
by a test, not by review.

### 2. Money is `Decimal`, never `float`

`0.1 + 0.2 !== 0.3` is not academic across thousands of invoice lines — it
produces invoices off by paise and a reconciliation nobody can explain.

- `Decimal(14,2)` currency
- `Decimal(12,3)` weight — grams matter when targets are measured in KG
- `Decimal(14,4)` rates

All arithmetic goes through `lib/money.ts`. Nothing multiplies a price in
plain JavaScript.

### 3. Orders snapshot their prices

`OrderItem` stores price, GST rate, HSN code, unit and weight **as they were at
order time**. Referencing the live product instead would mean editing a price
silently rewrites the value of every historical invoice — and the first person
to notice would be an auditor.

### 4. Side effects belong to transitions, not to edits

Stock moves when an order is **dispatched**, not when it is approved — an
approved order can still be cancelled with nothing having physically moved.
Target achievement moves on **delivery**. An invoice is raised **once**, at
dispatch.

Each happens inside the same database transaction as the status change, so a
crash cannot leave stock deducted for an order that never shipped.

The state machine lives in `packages/shared` and is enforced server-side. The
UI asks the API which transitions are legal rather than duplicating the rules.

### 5. Tax is computed in exactly one place

`lib/gst.ts`. The subtle case is inclusive pricing: when a price already
contains GST, the taxable value must be **backed out**
(`amount × 100 / (100 + rate)`), not have tax added on top. Getting it wrong
overcharges every customer by the tax rate and stays invisible until someone
reconciles a GSTR-1.

Place of supply decides CGST+SGST versus IGST, taken from the delivery address
and falling back to the tenant's own state.

---

## Concurrency

Three places where two requests arriving together would otherwise corrupt data.

**Stock** moves with a single conditional statement, never read-modify-write:

```sql
UPDATE products SET "stockQty" = "stockQty" - $1 WHERE id = $2 AND "stockQty" >= $1
```

Reading the quantity into JavaScript, subtracting there and writing an absolute
value back looks equivalent and is not: two dispatches that read the same
starting figure both write their own answer, and the second erases the first.
Measured before the fix — eight concurrent dispatches of ten units each deducted
**ten** units in total. The `>=` guard makes the oversell check part of the same
atomic statement, because checking separately leaves a window.

**Status transitions** take a row lock (`SELECT … FOR UPDATE`) with a 3-second
`lock_timeout`. Without it two requests both read `PACKED`, both find
`PACKED → DISPATCHED` legal, and both proceed — two history rows, two ledger
entries, one shipment. A double-click was enough to trigger it.

**Document numbers** increment a counter row inside the caller's transaction, so
two simultaneous orders serialise on that row and can never take the same
number. Indian tax invoices must be sequential and unbroken, so this cannot be a
timestamp or a random id.

---

## Real-time

SSE, not WebSockets. All the traffic is server → client (order status moved, new
order arrived). SSE runs over plain HTTP, reconnects automatically, and passes
through proxies that block WebSocket upgrades. Socket.io would mean sticky
sessions or Redis pub/sub for no capability this system uses.

**Every event names its audience.** `userIds` and `roles` are a **union**, not an
intersection — an order event has to reach the office (a role) plus the retailer
and the executive (two users), and no AND-filter expresses that. An event
published without an audience goes to the whole tenant, which was how one
retailer briefly watched another retailer's orders move in real time. The REST
endpoints were scoped correctly the whole time; the live channel was the way
around them.

---

## Files and images

`lib/storage.ts` is the only module that knows files live on local disk. Moving
to S3 or a CDN means replacing that one file.

Uploads are **buffered in memory and only written once proven to be an image**.
Multer's disk storage would have already written the file under an
attacker-chosen name before any check could run.

Nothing the client says about a file is trusted — not the extension, not the
declared MIME type. Format is detected from the leading bytes
(`lib/imageType.ts`) and the stored extension comes from what was detected. An
HTML document containing `<script>`, named `photo.png` and declared
`image/png`, passes every client-supplied check and is rejected on its bytes.

Delivery re-reads the type from disk rather than trusting what was recorded at
upload, and sends `X-Content-Type-Options: nosniff` plus a sandboxed CSP.

**SVG is refused** — it is XML, it can carry script, and a product photograph
gains nothing from being a vector.

**Delivery is unauthenticated**, because `<img src>` cannot send a bearer token.
The unguessable UUID in the path is the capability. That is a deliberate trade
for product photography; nothing confidential should use this path.

---

## The CRUD factory, used only where it honestly fits

Nine master modules (categories, brands, units, GST rates, areas, routes, price
lists, banners, offers) are the same 200 lines with different column names.
Written out longhand, a pagination fix has to be applied nine times and will
eventually be applied to eight.

`lib/crud.ts` generates list/read/create/update/delete/options from a config,
and `components/forms/ResourceForm.tsx` mirrors it on the client so a field
added to the config appears in the form. Modules with real domain logic —
orders, products, retailers, incentives — are written by hand.

Soft delete tombstones unique codes (`del:<id8>:<code>`), because otherwise
deleting a brand hides the row but leaves its `code` occupied forever and
re-creating it fails with a 409 that cannot be cleared from the UI.

---

## Data model

37 models. The ones worth knowing:

| Area | Models |
|---|---|
| Tenancy | `Tenant`, `Setting`, `NumberSequence` |
| Identity | `User`, `RefreshToken`, `PasswordResetToken`, `LoginAttempt`, `AuditLog` |
| Geography | `Area`, `Route` |
| Catalogue | `Category`, `Brand`, `Unit`, `TaxRate`, `Product`, `PriceList`, `PriceListItem` |
| Field force | `SalesExecutive`, `SalesExecutiveArea`, `SalesExecutiveRoute` |
| Customers | `Retailer`, `RetailerAddress` |
| Selling | `Cart`, `CartItem`, `Order`, `OrderItem`, `OrderStatusHistory` |
| Billing | `Invoice`, `Payment` |
| Promotions | `Offer`, `OfferProduct`, `Banner` |
| Performance | `Target`, `IncentiveRule`, `IncentiveLedger` |
| Inventory | `StockMovement` |
| Messaging | `Notification` |

`Product.unitId` and `Product.taxRateId` are **NOT NULL** — this is why
`db:reset` keeps a set of units and the statutory GST slabs. Everything else a
product references (category, brand) is nullable, so an empty system is still a
working one.

---

## Where the bodies are buried

Things that look wrong until you know why.

- **`Prisma.TransactionClient` is not the type used for `tx`.** That type
  describes the *unextended* client; ours carries the tenant extension. `Tx` is
  derived by subtracting the connection-level methods, which keeps the
  extension's typing intact inside `$transaction`.
- **PDF footers zero the bottom margin while writing.** A footer drawn below the
  bottom margin makes pdfkit append a page, then draw a footer on that one, for
  ever. Every document was three pages until this was found.
- **Dashboard month-on-month compares like-for-like.** Month-to-date against the
  same number of days last month, not against the whole previous month — the
  latter renders a −99% crash arrow on the 2nd of every month.
- **Incentive day boundaries are the tenant's, not UTC.** Prisma maps `DateTime`
  to `timestamp WITHOUT time zone`, so bucketing needs *two* conversions: one to
  declare the stored value is UTC, one to render it locally. Applying only the
  second subtracts the offset instead of adding it and puts every Indian morning
  delivery on the day before.
- **`listQuerySchema.order` is optional on purpose.** A schema-level
  `.default('asc')` made `query.order` never `undefined`, so every module's
  `defaultOrder` was unreachable code and every list opened on its oldest row.

---

## Further reading

- [API reference](./API.md)
- [Operations](./OPERATIONS.md)
- [User guide](./USER-GUIDE.md)
- [Roadmap](../ROADMAP.md)
