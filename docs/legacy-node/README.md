# Sales Force Automation & Order Management System

Enterprise SFA/OMS for wholesale distribution. React + TypeScript + Node + PostgreSQL,
built multi-tenant from the schema up.

**Status: phases 1-3 complete and running**, verified by 324 tests
(298 API, 26 browser). Foundation, auth, masters, the full order lifecycle,
reporting, printable documents, the incentive engine, role-shaped dashboards and
product images are done. What remains is in the [roadmap](./ROADMAP.md).

| | |
|---|---|
| [Architecture](./docs/ARCHITECTURE.md) | how it is built, and why |
| [API reference](./docs/API.md) | every endpoint, role and rule |
| [Operations](./docs/OPERATIONS.md) | environment, backup, troubleshooting |
| [Deployment](./docs/DEPLOYMENT.md) | second laptop, office network, or a real server |
| [User guide](./docs/USER-GUIDE.md) | what each role can do, and setup order |
| [Roadmap](./ROADMAP.md) | status, gaps and what comes next |

---

## Quick start

Requires Node 20+, Docker, and npm 10+.

```bash
node scripts/setup.mjs            # creates .env files, generates JWT secrets
npm install
docker compose up -d              # Postgres 17 on :5433
npm run db:push                   # create the schema
npm run db:seed                   # OPTIONAL: a demo book of orders to explore
npm run db:reset -- --confirm     # OR: an empty system, ready for real data
                                  # (RESET_CONFIRM=yes npm run db:reset also works)
npm run dev                       # API :4000, web :5173
```

Open **http://localhost:5173**

After `db:seed` (demo book):

| Login | Password | Role |
|---|---|---|
| `admin@sfa.test` | `Admin@12345` | Super Admin |
| `sunil@sfa.test` | `Admin@12345` | Sales Executive |
| `retailer@sfa.test` | `Admin@12345` | Retailer |

After `db:reset` (empty system): `admin@sfa.test` / `Admin@12345` only.

### Starting from empty

`npm run db:reset -- --confirm` erases every order, invoice, product, shop and
user, then leaves the four things the product cannot function without:

| Kept | Why |
|---|---|
| One organisation | every row is scoped by `tenantId` |
| One Super Admin | otherwise there is no way back in |
| GST rates 0/5/12/18/28 | `Product.taxRateId` is NOT NULL — no rate, no products |
| Units PCS/BOX/CTN/KG/LTR | `Product.unitId` is NOT NULL, same reason |

Everything optional goes — categories, brands, areas, routes and price lists are
all nullable on the records that reference them, so an empty system is still a
working one. Set your own company identity at reset time:

```bash
COMPANY_NAME="Acme Distributors" COMPANY_GSTIN=27AAPFU0939F1ZV \
  COMPANY_STATE_CODE=27 ADMIN_EMAIL=owner@acme.com \
  npm run db:reset -- --confirm
```

The script refuses to run without `--confirm`, and refuses outright if
`DATABASE_URL` looks like production.

**Not yet built:** there is no in-app screen for company name and GSTIN, so
today they can only be set by re-running the reset. The GSTIN prints on every
tax invoice, so set it before raising real ones.

Field staff can also sign in with their **mobile number** (`9000000103`) instead of
an email address.

---

## Architecture

```
sfa-oms/
├── apps/
│   ├── api/                  Express + TypeScript + Prisma
│   │   ├── prisma/
│   │   │   ├── schema.prisma   37 tables, every module modelled
│   │   │   └── seed.ts         realistic 8-week order book
│   │   └── src/
│   │       ├── config/         env, validated at boot
│   │       ├── db/prisma.ts    client + tenant-isolation extension
│   │       ├── lib/            crud factory, gst, money, jwt, events…
│   │       ├── middleware/     auth, error, validate, rate limit
│   │       ├── modules/        auth, products, retailers, masters, dashboard
│   │       └── routes.ts       the entire API surface on one screen
│   └── web/                  React 18 + Vite + Tailwind + Radix
│       └── src/
│           ├── components/ui/  shared primitives (button, table, card…)
│           ├── components/layout/  app shell
│           ├── hooks/          URL-backed list state
│           ├── lib/api.ts      axios + transparent token refresh
│           ├── pages/          dashboard, products, retailers, masters…
│           └── store/auth.ts   session state
└── packages/shared/          contracts used by BOTH sides
```

### Decisions worth knowing

**Multi-tenant from day one.** Every business table carries `tenantId`, and
uniqueness is scoped to it (`@@unique([tenantId, sku])`), so two distributors can
both have "SKU001". A Prisma client extension injects the tenant filter on every
query using `AsyncLocalStorage`, so a service three layers deep cannot be called
without tenant context. Retrofitting this later would mean rewriting every table
and every query.

**Money is `Decimal`, never `float`.** `0.1 + 0.2 !== 0.3` is not academic across
thousands of invoice lines — it produces invoices off by paise and a
reconciliation nobody can explain. `Decimal(14,2)` for currency, `Decimal(12,3)`
for weight, because grams matter when targets are measured in KG.

**Orders snapshot their prices.** `OrderItem` stores the price, GST rate and weight
as they were at order time. Referencing the product's current price instead means
editing a price silently rewrites the value of every historical invoice.

**Tax is computed in one place** (`lib/gst.ts`). The inclusive case is the subtle
one: when a price already contains GST, the taxable value must be *backed out*
(`amount × 100 / (100 + rate)`), not have tax added on top. Getting it wrong
overcharges every customer by the tax rate and stays invisible until someone
reconciles a GSTR-1.

**GSTIN is validated including the check digit.** `29AAGCB7383J1ZN` looks perfectly
valid and fails the checksum. A regex-only check accepts exactly the typos that
break GSTR-1 filing months later. The algorithm lives in `packages/shared` so the
browser can warn before the request is even sent.

**Real-time is SSE, not WebSockets.** All the traffic is server → client (order
status moved, new order arrived). SSE runs over plain HTTP, reconnects
automatically, and passes through proxies that block WebSocket upgrades. React
Query's `refetchOnWindowFocus` covers the rest. Socket.io would mean sticky
sessions or Redis pub/sub for no capability this system uses.

**A CRUD factory, used only where it honestly fits.** Eight master modules
(categories, brands, units, GST rates, areas, routes, price lists, banners) are the
same 200 lines with different column names — written out longhand, a pagination fix
has to be applied eight times and will eventually be applied to seven. Modules with
real domain logic are written by hand.

---

## Security

| Risk | Where it is handled |
|---|---|
| Cross-tenant data leakage | `db/prisma.ts` extension; `tenantId` spread **last** so context always wins over payload |
| SQL injection | Prisma parameterises everything; the one raw query uses bound parameters only |
| XSS | React escapes by default; API sets a restrictive CSP |
| Token theft | Access token in memory only (never localStorage); refresh token is an HttpOnly cookie, stored server-side as SHA-256 only |
| Session revocation | Opaque refresh tokens in a table — revocable instantly, which a JWT refresh token is not |
| Token replay | Refresh rotation: using a stolen token after the real user has refreshed fails |
| Brute force | `login_attempts` **table** (not memory — an attacker just reconnects), per-account and per-IP |
| User enumeration | Identical error text and a dummy bcrypt compare so timing does not differ |
| Privilege escalation | Zod strips unknown keys, so `role: "SUPER_ADMIN"` in a payload never reaches the service layer |
| Horizontal access | Executive retailer access scoped **in the query** and re-checked on the detail route — hiding a menu item is not access control |
| Mass assignment | Two layers: Zod returns only declared keys; explicit Prisma payloads |
| DoS via pagination | `perPage` capped at 100; `?perPage=1000000` is rejected |
| Sort-column leakage | Sort fields resolved against an allow-list, so `?sort=passwordHash` cannot order by a secret |
| Secrets in logs | Pino `redact` on authorization headers, cookies and password fields |

Two things to know before going live:

- **`trust proxy` is enabled only in production.** Behind a load balancer `req.ip`
  is otherwise always the proxy's address, which would make the login rate limiter
  useless.
- **Password reset is administrative.** There is no mail transport wired up yet, so
  `requestPasswordReset` returns the token in development only. Wire up email/SMS
  before relying on it.

---

## Tests

```bash
npm test              # 298 API tests, ~65s
npm run test:watch
npm run test:coverage # 82% lines
```

Requires the Postgres container to be running. The suite creates and manages
its own `sfa_oms_test` database and never touches development data.

### Why these are integration tests, not unit tests with mocks

The properties worth protecting here are *cross-cutting*: tenant isolation,
role boundaries, row-level scoping, transaction atomicity. Mocking Prisma to
test tenant isolation would only prove the mock works — the real question is
whether a crafted HTTP request against a real database can reach another
tenant's rows. So the suite drives the actual Express app with supertest,
against a real Postgres, truncated between tests.

The trade-off is a slower suite that must run serially. At ~20 seconds that is
a price worth paying; if it stops being fast enough, give each worker its own
database rather than reaching for mocks.

| Suite | Tests | Covers |
|---|---|---|
| `unit/gst` | 19 | GSTIN checksum, inclusive vs exclusive tax, CGST/SGST split and rounding, cess |
| `unit/money` | 13 | Decimal arithmetic, float-drift avoidance, invoice round-off |
| `integration/tenancy` | 11 | Cross-tenant read/write/delete, shared SKUs, foreign-key ownership |
| `integration/auth` | 27 | Login, enumeration parity, throttling, refresh rotation, revocation |
| `integration/rbac` | 16 | Role boundaries, row-level scoping, mass assignment, sort allow-list |
| `integration/masters` | 20 | CRUD factory, soft delete, code release, delete guards, audit trail |
| `integration/products` | 17 | Pricing rules, HSN validation, stock ledger integrity |
| `integration/salesExecutives` | 12 | Account pairing, coverage replacement, delete-and-reassign transaction |
| `integration/orders` | 24 | GST correctness, state machine, stock side effects, invoicing, targets, credit limits |
| `integration/reports` | 16 | Aggregate accuracy against a known book, scoping, export safety |
| `integration/documents` | 16 | Rule 46 invoice content, page breaks, challan price-leak guard, amount in words |
| `integration/uploads` | 17 | Byte-signature detection, disguised-script rejection, 5 MB limit, path traversal, delivery headers |
| `integration/listing` | 6 | Default sort direction — newest orders first, alphabetical masters still A-Z |
| `integration/concurrency` | 6 | Simultaneous dispatch, oversell, cancellation, order-number collisions |
| `integration/visibility` | 13 | Territory ownership, order status through each role's lens, retailer home page, report scoping |
| `unit/events` | 4 | SSE audience — union semantics, tenant boundary |
| `integration/dashboard` | 10 | Headline tile arithmetic — active/total splits, approval counted by event not status, tenant and executive scoping |
| `integration/incentiveThresholds` | 21 | The 13,000 KG and 500 KG schemes — stacking to Rs 17,000, day boundaries in IST, streak reporting, shortfall progress |
| `integration/incentives` | 28 | Every basis and scope, rule stacking, floors and caps, slab band edges, delivered-only earning, filter and role scoping |

### Bugs the suite found

**Product image upload was broken by a single default header.** The shared
axios instance set `Content-Type: application/json` for every request, and axios
does not stand aside for FormData — `transformRequest` *converts* the FormData
into a JSON object when the content type says JSON. The file therefore never
left the browser, and the server answered "Choose an image to upload" for a
request that carried one. The API had been correct the whole time; 17 passing
server tests could not see it, because the bug lived in how the client framed
the request. The interceptor now drops the header for any FormData body, and
`test/apiUpload.test.ts` asserts the body is still a FormData instance rather
than a serialised object.

**Product images are validated by their bytes, not their name.** The upload
endpoint is the shortest path from the public internet to a file served off our
own origin, so nothing the client says about a file is trusted: not the
extension, not the declared MIME type. An HTML document containing a `<script>`
tag, named `photo.png` and declared as `image/png`, passes every client-supplied
check and is rejected on its leading bytes — served back it would have run in
the session of whichever admin opened the product. Uploads are buffered in
memory and only written once they are proven to be an image, because multer's
disk storage would have already written the file under an attacker-chosen name
before any check could run. Files are stored under a generated UUID with the
extension taken from what was detected, delivery re-reads the type from disk
rather than trusting what was recorded at upload, and the response carries
`nosniff` plus a sandboxed CSP. SVG is refused outright — it is XML, it can
carry script, and a product photograph gains nothing from being a vector.

**A flaky suite, traced to two separate causes.** One test per run would fail
at exactly the 20-second timeout, and never the same test twice — the signature
of `beforeEach` blocking rather than the test itself. `TRUNCATE` needs
ACCESS EXCLUSIVE on every table at once, so it queued behind whatever
transaction the concurrency suite was still rolling back, and with no lock
timeout it waited out the whole budget; the victim was simply whichever test
ran next. Bounding that wait and retrying fixed it. What remained was an
occasional `socket hang up`, from `supertest(app)` starting a fresh ephemeral
listener for **every** request — thousands of sockets through TIME_WAIT across
a run. Binding one long-lived server fixed that. Six consecutive clean runs.

**The typeface was never actually loaded.** Inter was named in the Tailwind
stack and in `font-feature-settings` from the first commit, but nothing ever
imported it — no `@font-face`, no package. Every screen rendered in the OS
system font, and the `cv02`/`cv03`/`cv04` settings, which are Inter-specific
character variants, did nothing at all. Adding the webfont did not fix it on
its own either: `@fontsource-variable` registers the family as
**`Inter Variable`** while the stack asked for `Inter`, so the font downloaded
and was then ignored. Both failures are silent — the UI looks fine, just not as
designed — which is why `test/typography.test.tsx` now asserts the wiring.

**Every list opened on its oldest row.** `listQuerySchema` declared
`order: z.enum([...]).default('asc')`, so `query.order` was never `undefined`
and the `defaultOrder` each module declared was unreachable code. The orders
screen greeted you with the first order ever placed; two modules had a stated
sort preference that did nothing. The direction is now decided per list —
anything dated defaults to newest first, name lists stay A–Z.

**Lost stock updates under concurrency.** `deductStock` read `stockQty` into
JavaScript, subtracted, and wrote an absolute value back. Eight simultaneous
dispatches all read the same starting figure and the last write won: 80 units
of goods left the building and stock fell by 10, leaving the warehouse
believing it held 70 units it had already shipped. Every request returned
HTTP 200. Now a single conditional `UPDATE ... SET stockQty = stockQty - n
WHERE stockQty >= n`, which makes the deduction and the oversell check one
atomic statement.

**Concurrent transitions of the same order all succeeded.** Two requests
arriving together both read `PACKED`, both found `PACKED -> DISPATCHED` legal,
and both proceeded — two history rows, two ledger entries, one shipment. A
double-click was enough. Fixed with `SELECT ... FOR UPDATE` on the order row,
so the second request re-reads the status the winner just wrote and is
rejected by the state machine as it should be.

**The live channel bypassed every REST scope.** `order.status_changed` was
published with no audience, so it reached every open tab in the tenant: one
retailer watched another retailer's orders move in real time, shop name and
order number included. The REST endpoints were scoped correctly all along.
Publishes now name their audience, and `userIds`/`roles` became a union rather
than an intersection so an event can address the office *and* the two parties
to the order.

**An executive could order for a colleague's shop.** The retailer list was
scoped, so the UI never offered it, but the API accepted it and stamped
`salesExecutiveId` with the caller — taking the volume, the target credit and
the incentive with it. A filtered list is not access control.

**Retailers had no working home page.** They were excluded from every dashboard
route, so the portal's landing page fired five requests that all 403'd and
painted a grid of zeros. They now get a purpose-built page — where my orders
are, what I have spent, how much credit is left — rather than a degraded copy
of the admin one.

**A cross-tenant foreign-key hole.** Tenant A could create a product
referencing tenant B's unit and GST rate. The row belonged to A correctly, but
pointed at B's master data — so A's tax rate would change whenever B edited
theirs, and B would get an unexplainable "still in use" error when trying to
delete it. The Prisma extension scopes *queries* but cannot inspect foreign
keys inside a create payload. Fixed by `lib/tenantGuard.ts`, now applied to
every route that accepts a relation id.

**Soft delete never released UNIQUE codes.** Deleting a brand hid the row but
left its `code` occupied, so re-creating it failed with a 409 that could not be
cleared from the UI. Fixed in the CRUD factory; there is a named regression
test for it.

**Reports sorted by KG were ranked backwards.** The aggregates are cast to
`::text` to preserve Decimal precision, so `ORDER BY "weightKg" DESC` sorted
lexicographically — putting `'5.000'` above `'150.000'`. Every KG- and
volume-sorted report was silently in the wrong order. Fixed by ordering on the
numeric aggregate expression rather than the text alias.

**The seed never initialised the document counter.** It wrote order numbers
directly, so the first real order collided on `SO/2026-27/00001` and no order
could be placed at all. Gap-free numbering means the sequence has to know what
has already been used.

**Every PDF came out as three pages.** The page footer is drawn below the bottom
margin, and pdfkit responds to any text there by appending a page — which then
gets its own footer, and so on. Fixed by zeroing the bottom margin for the
duration of the footer write. A one-line invoice is now one page, and a 30-line
order paginates correctly with the table header repeated.

### Known gaps

Coverage is 82% overall but uneven. `dashboard.routes.ts` sits at ~47% — the
aggregate shapes are exercised, the individual chart endpoints are not.
`retailers.routes.ts` is ~70%: the GSTIN rules and scoping are covered, the
address sub-resource is not. The browser suite is 21 tests over the form
renderer, the incentive card and typography wiring — enough to pin the bugs
found there, not a substitute for end-to-end coverage.

---

---

## Roadmap

Phases 1-3 are complete. The next four items are a company-settings screen,
`prisma migrate` instead of `db:push`, incentive payout close-out, and an email
or SMS transport.

Full detail, including deliberate non-goals and every known limit in one table:
**[ROADMAP.md](./ROADMAP.md)**

