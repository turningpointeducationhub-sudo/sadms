# API reference

Base URL: `/api/v1` — e.g. `http://localhost:4000/api/v1`

---

## Conventions

**Every response uses the same envelope.**

```jsonc
// success
{ "success": true, "data": { … } }

// list
{ "success": true, "data": [ … ], "meta": { "page": 1, "perPage": 25, "total": 340, "totalPages": 14 } }

// failure
{ "success": false, "error": { "code": "VALIDATION_ERROR", "message": "…", "details": { "field": ["…"] } } }
```

`details` is keyed by field name so a form can highlight the offending input
rather than showing a banner.

**Status codes**

| Code | Meaning |
|---|---|
| 200 / 201 / 204 | OK / created / deleted |
| 401 | no or expired access token |
| 403 | authenticated, but the role or ownership does not permit it |
| 404 | not found — *or* found but not yours (see below) |
| 409 | conflict: duplicate code, insufficient stock, already-moved order |
| 422 | validation or business-rule failure |
| 429 | rate limited |

**404 rather than 403 on someone else's record.** Confirming that an order
exists but is not yours still leaks that it exists.

**Authentication.** `Authorization: Bearer <accessToken>`. The access token is
short-lived and held in memory; the refresh token is an HttpOnly cookie and is
rotated on every use.

**List parameters**, accepted by every list endpoint:

`page`, `perPage` (max 100), `search`, `sort`, `order` (`asc`/`desc`),
plus per-resource filters. Sort fields are resolved against an allow-list, so
`?sort=passwordHash` cannot order by a secret.

Dated lists default to **newest first**; name lists default to A–Z.

---

## Auth — `/auth`

Public.

| Method | Path | Notes |
|---|---|---|
| POST | `/auth/login` | `identifier` accepts email **or** mobile number |
| POST | `/auth/refresh` | rotates the refresh cookie |
| POST | `/auth/logout` | revokes this session |
| POST | `/auth/logout-all` | revokes every session for the user |
| GET | `/auth/me` | current user, tenant, role, linked retailer/executive |
| POST | `/auth/change-password` | `currentPassword`, `newPassword`, `passwordConfirmation` |
| POST | `/auth/forgot-password` | returns the token in development only |
| POST | `/auth/reset-password` | |

A password set by an administrator is **single-use**: the user must change it at
first sign-in, and every other endpoint returns 403 until they do.

A retailer login is refused unless `Retailer.allowDirectOrdering` is on, so
switching the portal off actually revokes access rather than hiding a menu.

---

## Dashboard — `/dashboard`

| Method | Path | Roles |
|---|---|---|
| GET | `/dashboard/summary` | Admin, Executive |
| GET | `/dashboard/sales-trend?days=30` | Admin, Executive |
| GET | `/dashboard/top-performers?limit=5` | Admin, Executive |
| GET | `/dashboard/target-progress` | Admin, Executive |
| GET | `/dashboard/my-orders` | **Retailer only** |

An executive's figures are scoped to their own book at query level, not filtered
client-side. `momChange` fields are `null` when the previous period had no
trade — growth from zero has no percentage.

---

## Orders — `/orders`

| Method | Path | Roles |
|---|---|---|
| GET | `/orders` | all — scoped by role |
| GET | `/orders/:id` | all — scoped |
| POST | `/orders` | all |
| POST | `/orders/:id/status` | see below |
| GET | `/orders/:id/invoice` | all — scoped |
| GET | `/orders/queue/pending` | Admin |

**Row scoping.** An executive sees orders they raised; a retailer sees only
their own; an admin sees everything. Applied in the query *and* re-checked on
the detail route.

**Who may place an order for whom.** A retailer may only order for their own
shop. An executive may only order for shops assigned to them — the retailer list
is already filtered, but a filtered list is not access control.

**Who may move an order.**

| Role | Permitted transitions |
|---|---|
| Admin | every transition |
| Executive | `CANCELLED` only |
| Retailer | `CANCELLED` only |

Fulfilment is a warehouse action. A shop marking its own delivery complete would
skip proof of delivery entirely.

**Lifecycle.** `PENDING → APPROVED → PACKED → DISPATCHED → OUT_FOR_DELIVERY →
DELIVERED`, with `CANCELLED` / `REJECTED` available at the appropriate points.
Stock leaves on `DISPATCHED`; the invoice is raised there too. Target
achievement and incentive eligibility credit on `DELIVERED`.

Order creation enforces minimum order quantity, active product, stock on hand,
and the retailer's credit limit.

---

## Products — `/products`

| Method | Path | Roles |
|---|---|---|
| GET | `/products` | Admin, Executive, Retailer |
| GET | `/products/:id` | Admin, Executive, Retailer |
| POST | `/products` | Admin |
| PATCH | `/products/:id` | Admin |
| POST | `/products/:id/stock` | Admin — manual adjustment |
| GET | `/products/:id/stock-movements` | Admin |
| DELETE | `/products/:id` | Admin — soft delete |

Filters: `search`, `categoryId`, `brandId`, `isActive`, `lowStock`.

Required on create: `sku`, `name`, `unitId`, `taxRateId`, `mrp`,
`retailerPrice`, `distributorPrice`, `purchasePrice`. Prices must satisfy
`purchase ≤ distributor ≤ retailer ≤ mrp`.

`imageUrl` accepts either an uploaded path (`/files/…`) or an absolute
`https://` address.

---

## Retailers — `/retailers`

| Method | Path | Roles |
|---|---|---|
| GET | `/retailers` | Admin, Executive |
| GET | `/retailers/options` | Admin, Executive |
| GET | `/retailers/:id` | Admin, Executive, Retailer |
| POST | `/retailers` | Admin, Executive |
| PATCH | `/retailers/:id` | Admin, Executive |
| POST | `/retailers/:id/addresses` | Admin, Executive |
| DELETE | `/retailers/:id` | Admin |

`/options` returns a lightweight `{ id, label, sublabel, creditLimit,
outstandingAmount }` list for dropdowns. It exists because paging the full list
into a picker hits the `perPage` cap of 100 and returns 422 — which is exactly
how the retailer dropdown once came back empty.

---

## Sales executives — `/sales-executives`

| Method | Path | Roles |
|---|---|---|
| GET | `/sales-executives` | Admin |
| GET | `/sales-executives/options` | Admin, Executive |
| GET | `/sales-executives/:id` | Admin |
| POST | `/sales-executives` | Admin — creates login and profile together |
| PATCH | `/sales-executives/:id` | Admin |
| POST | `/sales-executives/:id/reset-password` | Admin — signs them out everywhere |
| DELETE | `/sales-executives/:id` | Admin |

---

## Masters — `/masters`

Uniform CRUD across nine resources:

`/categories` `/brands` `/units` `/tax-rates` `/areas` `/routes`
`/price-lists` `/banners` `/offers`

| Method | Path |
|---|---|
| GET | `/masters/<resource>` |
| GET | `/masters/<resource>/options` |
| GET | `/masters/<resource>/:id` |
| POST | `/masters/<resource>` |
| PATCH | `/masters/<resource>/:id` |
| DELETE | `/masters/<resource>/:id` |

Read is open to Admin and Executive; writes are Admin only.

---

## Reports — `/reports`

| Method | Path | Roles |
|---|---|---|
| GET | `/reports/dimensions` | all |
| GET | `/reports/sales` | all — scoped |
| GET | `/reports/sales/export.xlsx` | Admin, Executive |
| GET | `/reports/sales/export.csv` | Admin, Executive |

One engine, twelve dimensions: `retailer`, `product`, `category`, `brand`,
`area`, `route`, `salesExecutive`, `date`, `week`, `month`, `shopType`, `state`.
Each row reports KG, volume, quantity, revenue, taxable value and tax.

Required: `from`, `to`. Optional: `dimension`, `sortBy`, plus the same entity
filters. Cancelled and rejected orders are excluded by default.

A retailer calling this sees only their own shop — the scope is in the query.

---

## Incentives — `/incentives`

| Method | Path | Roles |
|---|---|---|
| GET | `/incentives/rules` (+ `/options`, `/:id`) | Admin |
| POST/PATCH/DELETE | `/incentives/rules` | Admin |
| GET | `/incentives/calculate` | Admin, Executive |
| GET | `/incentives/calculate/export.xlsx` | Admin |

**A rule crosses a basis with a scope.**

| Basis | Pays on |
|---|---|
| `THRESHOLD` | a flat amount for each `period` in which the metric clears `minQuantity` |
| `PER_KG` / `PER_UNIT` | delivered weight or quantity × `ratePerUnit` |
| `PER_REVENUE` | percentage of delivered taxable value |
| `TARGET_SLAB` | flat amount for an achievement band against an assigned `Target` |

| Scope | Narrows to |
|---|---|
| `ALL` | everything sold |
| `PRODUCT` / `CATEGORY` / `BRAND` | only matching lines |

Rules **stack**; they do not compete. Only `DELIVERED` lines earn.

`includeUnearned=true` also returns threshold schemes that have *not* paid,
with `shortfall` — the number a dashboard needs and a payout screen must not
show. Unearned rows carry `amount: 0` and never reach a total.

Query: `from`, `to`, `salesExecutiveId`, `areaId`, `productId`, `categoryId`,
`brandId`, `basis`, `includeUnearned`.

---

## Documents — `/documents`

| Method | Path |
|---|---|
| GET | `/documents/orders/:id/invoice.pdf` |
| GET | `/documents/orders/:id/purchase-order.pdf` |
| GET | `/documents/orders/:id/challan.pdf` |

Scoped exactly like `/orders`. Generated on demand and streamed, never stored,
so a corrected address is reflected the next time the document is printed.

The invoice carries every field Rule 46 of the CGST Rules requires: both
GSTINs, place of supply, HSN per line, per-component tax rates and amounts, an
HSN/SAC summary, and the total in words using Indian lakh/crore grouping.

The challan deliberately omits pricing — it travels with the goods.

`?download=1` forces a save instead of opening inline.

---

## Files — `/files`

| Method | Path | Auth |
|---|---|---|
| POST | `/files/images` | Admin, Executive |
| GET | `/files/:year/:month/:name` | **public** |

Upload is `multipart/form-data` with a single `file` part.

```
201 → { "url": "/files/2026/08/<uuid>.png", "key": "…", "bytes": 12043,
        "format": "PNG", "mime": "image/png" }
```

Accepted: JPEG, PNG, WebP, GIF, AVIF, HEIC, BMP, TIFF. **Max 5 MB.**
SVG is refused — it is XML and can carry script.

The format is decided by the file's leading bytes, not its name or declared
type. Store the returned `url` in any `imageUrl` field.

Delivery is unauthenticated because `<img src>` cannot send a bearer token; the
UUID is the capability. Responses carry `nosniff`, a sandboxed CSP and a
one-year immutable cache.

---

## Real-time and notifications

| Method | Path |
|---|---|
| GET | `/events` | Server-Sent Events stream |
| GET | `/notifications` | latest 30 plus unread count |
| POST | `/notifications/read` | mark all read |

Event types: `order.created`, `order.status_changed`, `order.cancelled`,
`notification.created`, `target.achieved`, `stock.low`, `heartbeat`.

The stream needs an `Authorization` header, so it is consumed with
`fetch` + `ReadableStream` rather than `EventSource`, which cannot set one.

---

## Rate limits

| Scope | Limit |
|---|---|
| Login | per-account and per-IP, backed by a `login_attempts` **table** — an in-memory counter is defeated by reconnecting |
| Exports and PDFs | a dedicated slower limiter |
| Everything else | a general limiter |

The general and export limiters are in-memory today; behind more than one
instance each process keeps its own counter. See [Operations](./OPERATIONS.md).
