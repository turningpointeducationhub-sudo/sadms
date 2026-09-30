# Roadmap

Where the product stands, what is missing, and what I would build next in what
order.

**Status:** phases 1–3 complete and verified by 324 tests. The system can run a
real distribution book today. Phase 4 is what stands between "runs" and "runs
unattended at scale".

---

## Done

### Phase 1 — Foundation

Monorepo, Prisma schema for **every** module (37 models, not just the ones built
first), JWT auth with refresh rotation, multi-tenancy enforced by a client
extension, product / retailer / sales-executive masters, nine supporting master
lists, admin dashboard with charts, target engine, audit trail, SSE transport.

### Phase 2 — Orders, reports, documents

**Order lifecycle.** Capture → approve → pack → dispatch → out for delivery →
deliver, with the state machine enforced server-side. Prices, GST rates and
weights snapshotted onto each line. Stock moves on dispatch, returns on a
post-dispatch cancellation, never moves for an order cancelled before it
shipped. One invoice per order, gap-free numbering. Credit limits enforced at
capture.

**Sales reports.** One engine, twelve dimensions, each reporting KG, volume,
quantity, revenue, taxable value and tax. Excel and CSV export.

**Printable documents.** Tax invoice (full Rule 46 content), purchase order and
delivery challan, generated on demand and streamed.

**Notifications and live updates.** Bell with unread count, SSE stream pushing
order-status changes.

### Phase 3 — Incentives, dashboards, portal, images

**Sales incentives.** A scheme book crossing four bases with four scopes. Rules
stack. Threshold schemes express both headline rules — 13,000 KG/month → ₹15,000
and 500 KG/day → ₹500 — from one code path, needing no target row. Day
boundaries honour the tenant's timezone. Excel export.

**Role-shaped dashboards.** Admin, executive and retailer each get a page built
for the question they actually open it to ask, with month-on-month movement
compared like-for-like.

**Retailer portal — read side.** A shop signs in and sees its own order pipeline,
spend, credit and history. Ordering through the portal works at the API but has
no dedicated screen yet.

**Product images.** Upload validated by byte signature, 5 MB, stored under a
generated UUID, delivered with `nosniff` and a sandboxed CSP.

**Operations.** `db:reset` for a clean start, self-hosted Inter typeface,
deterministic test suite.

---

## Phase 4 — What I would build next

Ordered by what actually blocks going live, not by what is most interesting.

### 1. Company settings screen — *small, blocking*

There is no in-app way to set the organisation's name, GSTIN, address or logo.
Today they can only be set by re-running `db:reset`, which erases everything.

**Why it is first:** the GSTIN prints on every tax invoice. An invoice with a
missing or wrong seller GSTIN is not a valid tax document. This is a one-record
form and it blocks real invoicing.

### 2. Migrations instead of `db:push` — *small, blocking*

Development applies the schema directly. Before the first production deploy this
must become `prisma migrate`, or there is no ordered, reviewable history of
schema changes and no way to roll one back.

**Why it is second:** it gets harder every day the schema changes without it.

### 3. Incentive payout close-out — *medium*

Calculation is live but nothing is *posted*. There is no period freeze, no
approval, no paid-marking — so editing a rule silently changes last month's
figure too.

`IncentiveLedger` is already modelled. What is missing is: freeze a period,
snapshot the calculation, route it for approval, mark it paid, and lock it.

**Why it matters:** the moment someone is paid against this screen, the numbers
behind it must stop moving.

### 4. Email and SMS — *medium*

No transport is wired. `forgot-password` returns its token in development only,
so password reset is administrative in practice, and no one is notified of
anything outside the app.

Needed for: password reset, order confirmations to shops, dispatch alerts, daily
summaries to the office.

### 5. Retailer self-service ordering — *medium*

The API accepts a retailer-placed order and the portal shows order status. What
is missing is the catalogue-and-cart screen. `Cart` and `CartItem` are already
modelled.

### 6. Offers evaluated at cart time — *medium*

`Offer`, `OfferProduct` and the Buy-X-Get-Y shape are modelled but nothing
evaluates them during order capture. Discounts today are a per-line percentage
entered by hand.

### 7. Image pipeline — *small*

Uploads are stored exactly as sent. A 5 MB photograph is served at 5 MB to every
device. Generate a thumbnail and a display-size variant on upload, and serve
WebP where the browser accepts it.

**Why it matters:** field staff browse the catalogue on mobile data.

### 8. Object storage — *small, blocking for containers*

`UPLOAD_DIR` is local disk. It does not survive a container rebuild and cannot
be shared across instances. `lib/storage.ts` is the only module that knows this,
so the change is contained — but it must happen before the API runs on more than
one machine.

### 9. Redis for rate limiting and SSE — *small, blocking for scale*

The general and export rate limiters keep their counters in process, so behind
two instances the effective limit doubles. SSE subscribers are held in process,
so an event raised on one instance never reaches a browser connected to the
other.

Both are contained: one limiter store, one `publish()` function. The login
limiter is already table-backed and unaffected.

### 10. Mobile-first order capture — *large*

Field staff take orders standing in a shop, one-handed, on a phone, often on
poor signal. The current capture screen is a desktop layout that happens to be
responsive. A beat-oriented flow — today's route, shop by shop, last order
pre-filled — is a different design, not a CSS change.

---

## Beyond phase 4

Real but not yet justified by the size of the book.

- **Payments and collections.** `Payment` is modelled; outstanding balances
  update, but there is no receipt capture, ageing report or reconciliation.
- **Purchase side.** Stock arrives by manual adjustment. No purchase orders to
  principals, no goods-received note, no supplier ledger.
- **Returns and credit notes.** `CREDIT_NOTE` exists in the numbering enum and
  nothing issues one. Damaged-goods returns are a real FMCG workflow.
- **Multi-warehouse.** Stock is a single figure per product. Depot-wise stock
  needs a location dimension on `StockMovement` and on the dispatch check.
- **GSTR-1 export.** The invoice already carries every required field; the
  filing-format export is mechanical work on top.
- **Route optimisation and geo check-in.** Beats have visit days but no
  sequencing or attendance.
- **True multi-tenancy in operation.** The schema is tenant-ready and tested for
  isolation, but there is no tenant sign-up, billing or admin-of-admins.

---

## Deliberate non-goals

Worth stating so nobody "fixes" them later.

- **SVG product images.** XML that can carry script, for no benefit on a
  photograph.
- **Consecutive-day incentive streaks.** The scheme rewards the qualifying day.
  Requiring adjacency would pay nothing to a rep working a normal beat cycle
  while paying a colleague with an identical total.
- **WebSockets.** All traffic is server → client. SSE reconnects on its own and
  passes through proxies that block upgrades.
- **A component library.** The shadcn approach generates components into your own
  source anyway; owning them is what lets the density this data-heavy admin needs
  be ours to control.
- **Mocked unit tests for cross-cutting behaviour.** Mocking Prisma to test
  tenant isolation proves the mock works. The real question is whether a crafted
  HTTP request against a real database can reach another tenant's rows.

---

## Known limits, in one place

| Limit | Impact | Fixed by |
|---|---|---|
| Rate limiting in memory | limits multiply per instance | item 9 |
| SSE in process | events do not cross instances | item 9 |
| Uploads on local disk | lost on container rebuild | item 8 |
| No image resizing | 5 MB served to phones | item 7 |
| No mail transport | reset is administrative | item 4 |
| `db:push`, no migrations | no schema history | item 2 |
| No company settings UI | GSTIN only settable via reset | item 1 |
| Incentives not posted | past periods can change | item 3 |

---

## How to read the test count

324 tests (298 API, 26 browser). The number is not the point — coverage of the
*expensive-to-get-wrong* paths is. Roughly a third of the suite exists because a
real bug was found there first: cross-tenant foreign keys, stock lost under
concurrent dispatch, order status leaking over SSE, an executive booking against
a colleague's shop, reports sorted backwards, every PDF three pages long.

When adding a feature, the question worth asking is not "did I add tests" but
"which of these could be silently wrong in production, and does something catch
that".
