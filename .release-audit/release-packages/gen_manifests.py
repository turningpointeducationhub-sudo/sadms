import os,re
def sums(pkg):
    p=f'{pkg}/SHA256SUMS'; return [l.split('  ',1) for l in open(p).read().strip().split('\n')] if os.path.exists(p) else []
def table(pkg,note=lambda f:''):
    rows=sums(pkg); return "\n".join(f"| `{f}` | `{h[:12]}…` | {note(f)} |" for h,f in rows) or "| (none) | | |"
FE_UP=len(open('P1_company_settings/frontend/UPLOAD_LIST_new_assets.txt').read().split())
_dm=[l.split('  ',1) for l in open('P1_company_settings/frontend/DIST_MANIFEST.sha256').read().strip().split('\n')]
FE_N=len(_dm); FE_INDEX=[h for h,f in _dm if f=='index.html'][0]
import re as _re
_idx=open('/Users/hiteshkulkarni/Downloads/sfa-oms/apps/web/dist/index.html').read()
FE_JS=_re.search(r'assets/(index-[A-Za-z0-9_-]+\.js)',_idx).group(1); FE_CSS=_re.search(r'assets/(index-[A-Za-z0-9_-]+\.css)',_idx).group(1)
BASELINE="""**Baseline to verify before ANY package** (production 2026-09-21): `src/` = 67 files unchanged since the assessed 7G3 baseline; `src/routes.php` sha256 `f3b5dbf85a6b1749a3883f4d731ec537c7a22453185a12feba0447579e5e8414`; live `public_html/index.html` = 7G4 `115955ce77b6b5828b6aa8525db4a63cf5f2216c7b951d8d960ccc6b0935afda`. If any differs, STOP and re-baseline (a package is only valid against the baseline it was built from)."""
STD_BACKEND="""Backend deployment rules (SADMS standard): fresh production pull + hash/diff of every file to be replaced; **full backup of the files first** (`cp -a` to a timestamped directory outside `public_html`) and a fresh DB dump if the package touches the DB; upload to a staging name, `php -l` on the server (PHP 8.2.33), verify sha256 against `SHA256SUMS`, then move into place; no rsync `--delete`; never replace `routes.php` wholesale from the working tree — use ONLY the package's `src/routes.php` (built from the production baseline; proven equal to the tested local routes when all packages are applied)."""
def w(name,txt): open(f'{name}/MANIFEST.md','w').write(txt)

w('P1_company_settings',f"""# P1 — Company settings (backend + frontend F1)

**Purpose.** Lets the SUPER_ADMIN set the seller identity printed on invoices, credit notes, purchase orders and challans (legal name, GSTIN, PAN, state, address, contact, logo) **and makes the PDFs print it**: the logo (re-encoded, downscaled, embedded from the existing upload store), a "Legal name:" line when it differs from the name, and address line 2. Tax calculations and every body figure are unchanged (a builder run with empty settings renders the same body as production's). Production's tenant record currently has **no GSTIN and no address** (verified read-only), and there was no screen to fix that.
**Also ships (frontend only, no behaviour change on the current backend):** the capability-aware reconciliation gates — required *before* P3, so it must be live first.

{BASELINE}

## Dependencies
None. Must be live BEFORE P3 (frontend gates). Independent of P2.

## Inventory
**Backend** (server paths relative to `/home/u339720665/domains/sadms.shop/`)

| File | sha256 | Action |
|---|---|---|
{table('P1_company_settings',lambda f:'NEW controller' if 'CompanyController' in f else ('NEW helper: validates the upload path, realpath-contained under uploads/, <=5 MB, re-encodes to PNG, <=480x160, returns a data URI or null' if 'CompanyLogo' in f else ('REPLACES production file: header only (logo cell, legal-name line, address line 2); see patches/' if 'DocumentBuilder' in f else 'TARGETED PATCH of routes.php (see patches/routes.php.diff): +use CompanyController (import order), +2 SUPER_ADMIN routes GET/PATCH /company')))}

**Frontend F1** — full-build asset upload per the SADMS frontend procedure: `frontend/DIST_MANIFEST.sha256` ({FE_N} files), `frontend/UPLOAD_LIST_new_assets.txt` (**{FE_UP} new assets**; the rest already on origin, byte-identical). New `index.html` sha256 `{FE_INDEX}`, main JS `{FE_JS}`, CSS `{FE_CSS}` (rebuilt again 2026-09-22 — this build additionally carries P8's two page changes, `NewOrderPage.tsx`/`RetailerDashboard.tsx`; see P8's own manifest for why that is safe to deploy ahead of P8's backend). Built with `VITE_API_URL=https://sadms.shop/api/v1 npm run build`. Contains: Company Settings page + sidebar link, capability-aware Delivery Reconciliation gates, the retailer-exposure credit UI (dormant until P3+P8's backend is live), and everything already live (7G4). Verified locally 2026-09-22: 825/825 vitest (67 files, +10 new across `NewOrderPage.creditCheck.test.tsx` (4) and `RetailerDashboard.creditHint.test.tsx` (6, revised same day to remove a client-side fallback and cover the whole credit card, not only its hint)), tsc clean, production-target build OK; `browser_checks_phase8.js` 12/12 and the 7G4 driver/plan-create matrix 192/192, both **re-run against this exact, final index (`{FE_INDEX}`)** via `vite preview`.

No DB change. No migration.

{STD_BACKEND}

## Steps
1. Verify baseline. 2. Back up `src/routes.php` and current `public_html/index.html` (`index.html.bak_before_p1_<ts>`). 3. Deploy backend files (controller + routes). 4. Read-only check: unauthenticated `GET /api/v1/company` → **401** (route exists; was 404), other routes unchanged, `php -l` clean. 5. Frontend: upload the {FE_UP} assets FIRST, hash-verify, build the runtime graph, CDN warm-up ×2 (200 + MIME + sha), switch `index.html` LAST (mode 644), keep old assets. 6. Owner manual QA (below).

## Verification — kept separate
* **Local (done):** PHP `test_company_settings` 20/20 incl. negative control; `test_company_logo` **12/12 on PHP 8.2 + a real mPDF install** (2026-09-22 — the mPDF-dependent check, previously skipped for lack of the library, now actually runs and asserts a PDF with a logo embeds an image object while one without embeds none, not merely that no exception was thrown); 14 real PDFs (invoice, credit note, purchase order, challan; full details, empty settings, legal==name, missing/hostile logo path) rendered through the real `DocumentBuilder`/`OrderService`/`CreditNoteService` and inspected, both as PDF and rasterized to PNG for direct visual confirmation (`samples/`) — this is the actual answer to "is the logo really printed", not a description of the code: the invoice and credit-note PNGs visibly show the logo image, the "Legal name:" line, and the full address block in the header; the empty-settings PNG shows none of them and is otherwise identical, confirming the additive-only claim by eye, not just by diff.
* Method note, for the record: mPDF was not installed in this repo or the rehearsal image; the render was made possible by staging `mpdf/mpdf` (a prior session's local Composer install, reused) plus the two Hind TrueType files the renderer requires, fetched fresh from Google Fonts' mirror of the Indian Type Foundry's (freely licensed, OFL) Hind typeface — used only to make LOCAL rendering possible; nothing was installed on production and no font/library choice was changed.
* **Production, read-only (at deploy):** route exists (401), asset graph 200/MIME/sha, index sha.
* **Authenticated production QA (OWNER):** sign in as SUPER_ADMIN → Company Settings; enter the **real** legal name, GSTIN, PAN, address, pincode; Save; confirm the banner clears; open an existing invoice PDF and a credit-note PDF preview and check the seller block. **Do not enter placeholder data.**

## Owner inputs / decisions
* The real company details (nothing is invented or pre-filled by the system). **Production settings are unchanged and stay unchanged until the owner decides.**
* **Historical-document handling (decision, `HISTORICAL_DOCUMENT_OPTIONS.md`):** documents are rendered live from the company record; invoices/credit notes store **no** seller snapshot; production's record has never been edited, so every invoice printed so far showed the company name only (no GSTIN/address/logo). After saving, a reprint of an old invoice shows details that were not on the copy the customer received. Option A (reprint with current details) is what this package implements. Option B (preserve at issuance; B1/B2/B3 for older documents) needs a new table and, for invoices, a change to protected `OrderService::raiseInvoice()` — **not included, needs explicit approval; and if B1 is chosen the freeze must happen BEFORE the first company detail is saved.** The system never invents historical seller details or labels new values as originals.
* Per-setting effect on already-issued documents (name/legal name/GSTIN/address/phone/logo appear on reprint; PAN/email not printed; state code only affects NEW orders; stored tax figures never recomputed): table in `HISTORICAL_DOCUMENT_OPTIONS.md`.
* Logo: JPEG/PNG/WebP/GIF/BMP print; HEIC/AVIF/TIFF are stored but not printed (the settings page says so).
* Leave the state code (27) unless it is genuinely wrong: changing it changes CGST+SGST vs IGST on NEW orders (the screen makes you confirm).

## Prerequisites still open before P1 can go live (deployment itself needs owner approval — not requested)
1. Owner approval to deploy (backend 4 files + frontend full-build upload per the SADMS procedure).
2. Owner decision A/B on historical documents; if B: which of B1/B2/B3, and explicit approval to touch the protected `OrderService::raiseInvoice()`; B1 timing (before first save).
3. Real company details from the owner (legal name, GSTIN, PAN, address, pincode, logo file) — entered by the owner in the screen, not by us.
4. Re-run the Chromium checks against the rebuilt frontend (see above) and the read-only pre-deploy verification (baseline hashes, `php -l` on PHP 8.2.33 on the server).
5. Post-deploy: owner prints one invoice and one credit-note PDF and checks the seller block and logo; no test data may be entered into production.

## Rollback — three questions (evidence: `RECOVERY_MATRIX.md`)
* **Disable future access:** delete `CompanyController.php`, restore `routes.php` → `/company` 404; restore `index.html.bak_before_p1_<ts>` (old assets stay).
* **Restore compatible code:** restore the backed-up `DocumentBuilder.php`, delete `CompanyLogo.php`. The logo and the legal-name line stop printing; name/GSTIN/address still print (the baseline builder prints them too).
* **Data already written:** saved company values stay in `tenants`, and **reverting the code does not change what a reprint shows** (the baseline builder also reads the record live). Reverting a value is a manual scoped update using `audit_logs` (`entity_type='company'`, from/to). PDFs already sent to customers cannot be recalled. Risk: low for the code; the data effect on reprints is real and is the reason for the owner decision above.
""")

w('P2_schema_foundation',f"""# P2 — Schema foundation (database only)

**Purpose.** Creates the schema objects the unreleased 7E/7F work reads and writes (M1–M4) and widens `stock_movements.type` (M5, found in the 2026-09-22 rehearsal: production's ENUM rejects the two movement types the returns/re-plan code writes). **Pure DDL; no code change**; the currently deployed code does not touch any of it.

{BASELINE}

## Dependencies
None. Must be applied BEFORE P3. Order (filename order): M1 `2026_09_14_vehicle_plan_order_items` → M2 `2026_09_14_vehicle_plan_replan_release_state` → M3 `2026_09_17_partial_delivery_closures_composite_idempotency` → M4 `2026_09_18_delivery_rejection_returns` → M5 `2026_09_22_stock_movement_types`.

## Inventory (`files/database/`)
| File | sha256 | What |
|---|---|---|
{table('P2_schema_foundation',lambda f:'forward migration' if '/migrations/' in f else ('guarded rollback' if 'rollback_' in f else 'notes'))}

| Migration | Effect | Risk |
|---|---|---|
| M1 | new empty table `vehicle_plan_order_items` | none |
| M2 | +5 NULL columns on `vehicle_plan_orders` (25 rows), FK, unique key, **DROP + re-ADD `chk_vpo_active_assignment`** as a three-state CHECK, +1 release CHECK | **the only non-trivial step**: DDL is not transactional — a failure between DROP and ADD leaves the constraint missing. Precheck below; run in a quiet window; rollback restores the original text. |
| M3 | widens `partial_delivery_closures` unique key to `(tenant_id, idempotency_key, order_item_id)` on an EMPTY table | none (0 rows) |
| M4 | 2 new empty tables `delivery_rejection_returns`, `delivery_return_reconsumptions` | none |
| M5 | `stock_movements.type` ENUM += `REJECTED_RETURN`, `RETURN_REDISPATCH` (appended; existing values keep their positions). Without it the first real return (P5) or re-dispatch (P6) fails with `Data truncated for column 'type'` and rolls back. | none: 0.1 s on 1341 rows, row count + checksum identical before/after on the real-data restore; the ENUM is a metadata change |

## Prechecks (read-only, run immediately before)
* `SELECT COUNT(*) FROM vehicle_plan_orders WHERE NOT ((removed_at IS NULL AND active_order_id IS NOT NULL AND active_order_id = order_id) OR (removed_at IS NOT NULL AND active_order_id IS NULL));` → **must be 0** (was 0 of 25 on 2026-09-21).
* `SELECT COUNT(*) FROM partial_delivery_closures;` → must be 0 for M3 as written (was 0).
* Fresh DB dump taken and `gzip -t` verified (the daily `~/backups/pod_automated` dump is NOT a substitute for a dump taken immediately before).

## Rehearsal evidence (local/isolated — NOT production)
* MariaDB **11.8.9** (production engine): production's structure-only DDL + M1–M4, each applied twice (idempotent) — clean. M5 re-verified 2026-09-22 on a fresh structure-only replica of the real production DDL (no customer data): applied, re-applied (idempotent, no-op), then a `stock_movements` row of type `RETURN_REDISPATCH` seeded — the rollback correctly **REFUSED** (`SIGNAL 45000: ROLLBACK REFUSED: stock_movements rows of type REJECTED_RETURN/RETURN_REDISPATCH exist`, enum left widened), and correctly **SUCCEEDED** once that row was removed (enum back to the original 5 values). `test_stock_movement_types.php` separately fails if the code is ever changed to write a type the production ENUM cannot hold.
* MariaDB 11.8.9 restore of a **real production backup** (2026-09-20 21:30): precheck 0; each migration < 0.1 s; checksums of orders, order_items, invoices, payments, retailers, products, stock_movements, delivery_events, credit_notes, plans, stops **identical before/after**; `vehicle_plan_orders` differs only by its 5 new NULL columns; 25 rows preserved.
* Rollbacks applied to that copy in reverse order → schema identical to pristine production (no column/index/check/FK differences); guards proven: rollback refuses while rows exist, succeeds once empty. The real-data copy was deleted afterwards.

## Steps
1. Verify baseline + prechecks. 2. Fresh dump + verify. 3. Apply M1, M2, M3, M4, M5 in filename order with `mysql <db> < file.sql`, checking exit code each. 4. Re-run the reconciliation (`database/MIGRATIONS.md` method) — all five now APPLIED. 5. Read-only: table/column counts unchanged elsewhere; site loads; a normal order list opens (owner). 6. Record in `schema_migrations` if P7 is live.

## Rollback
`database/rollbacks/*.sql` in reverse order (guarded — refuses once the feature has written rows). After real use, recovery = restore into a scratch DB and a reviewed scoped fix (see `docs/OPERATIONS.md`), never a blind restore over live data. **Known limitations:** M2 rollback is refused once any membership is released; M4 once any return exists; M5 once any row uses the new types; **M1 once P3 has created a single plan** (snapshot rows exist) — after P3 the schema is effectively one-way. Three questions: *disable access* — n/a (nothing reads these objects before P3); *restore code* — n/a (no code in this package); *data already written* — none by P2 itself; the M2 DROP/ADD of a CHECK is not transactional, so a crash between the two statements leaves the constraint missing until the migration is re-run (it is idempotent).
""")

BYFILE={'Domain/DriverPortalService.php':'driver delivery path: per-trip caps (7E3F), closure-aware limits','Domain/VehiclePlanService.php':'plan create/add/dispatch: writes item snapshots (M1), release/re-plan logic (dormant), dispatch stock re-consumption','Domain/DeliveryReconciliationService.php':'reads M2/M4 tables; adds `capabilities`; closeRemaining()','Domain/Stock.php':'new stock primitives (unused until P5/P6)','Domain/DeliveryItemProgressService.php':'closure-aware progress (additive, 0 removed lines)','Domain/PodEvidenceService.php':'small 7E3D change','Domain/OrderService.php':'CANCELLATION GUARD (2026-09-22, owner-authorized) — see the dedicated section below','Http/Controllers/VehiclePlanController.php':'eligible-orders/detail gain planning/remaining fields','Http/Controllers/VehiclePlanSummaryController.php':'summary gains planned-trip totals','Http/Controllers/DeliveryReconciliationController.php':'adds closeRemaining() (unrouted until P4)'}
w('P3_backend_convergence',f"""# P3 — Backend convergence (new code, all new routes still OFF)

**Purpose.** Brings production's backend files to the tested local versions so P4–P6 can each be a one-route change. Ships the re-planning **foundation**. **No new mutation route is registered**, and every capability reports `false`, so no new control can appear.

{BASELINE}

## Dependencies
**P2 applied** (the new code reads release-state columns and the new tables) and **P1's frontend live** (capability-aware gates; without them the new reconciliation keys would show three dead buttons). Nothing else.

## Inventory (`files/src/…`; unified diffs vs production in `patches/`)
| File | sha256 | Role |
|---|---|---|
{table('P3_backend_convergence',lambda f:BYFILE.get(f.replace('src/',''),'NEW file (not on production)' if not os.path.exists('P3_backend_convergence/patches/'+f.replace('src/','').replace('/','__')+'.diff') else 'replaces production file'))}

`routes.php` is **not** part of this package (no route change). The staged final tree (production + P1 + P3 + P4–P6 routes) was compared file-by-file with the tested local tree: **73/73 identical**.

## What changes for live users (be explicit)
* Driver detail now returns real `thisTrip*` fields and enforces the per-trip cap (7G4's frontend already renders them; against production they were previously synthesised). Behaviour for ordinary first-time trips is numerically identical (trip planned == ordered).
* Building/adding orders to a plan now writes item snapshot rows to `vehicle_plan_order_items` (M1).
* Eligible-orders / plan detail / summary responses gain additive fields.
* Reconciliation response gains keys + `capabilities` (all false).
* Orders **OUT_FOR_DELIVERY are still not plannable** in P3: the re-plan branch requires a release row, and no release route exists until P6.

## OrderService cancellation guard (2026-09-22, owner-authorized; protected file)

**Why this is here, and only here.** The guard reads `delivery_event_items`, `delivery_rejection_returns` (M4) and
`partial_delivery_closures` for the order being cancelled. `delivery_rejection_returns` does not exist on production
until M4 (part of P2) is applied, and no currently-deployed backend can ever write a `delivery_event_items` row for a
real order (that capability is P3's own `writeQuantityAwareDelivery()`), so the bug this closes is not reachable on
production today — it first becomes reachable the moment P3 goes live, which is also the first moment this fix needs
to be live. P3 already requires P2 applied, so the table this guard reads is guaranteed to exist by the time this
code runs. No new dependency was added to P3 for this — it was already exactly right.

**The defect.** `restoreStock()` (unchanged, not part of this diff) always credits the FULL ordered quantity back
on cancellation. That is only correct when nothing has happened to the dispatched stock since. Reachable today only
after P3 is live: a partly delivered order stays OUT_FOR_DELIVERY (still cancellable per the state machine);
cancelling it restored the full ordered quantity regardless of what was actually delivered, and — once P5/P4 are
also live — on top of whatever a return or closure had already resolved (double count).

**The fix.** One new guarded branch in `OrderService::transition()`, scoped to `CANCELLED` from `DISPATCHED`/
`OUT_FOR_DELIVERY` (the exact condition `restoreStock()` itself is already scoped by). It refuses the transition
(`HttpException::conflict`, 409) whenever ANY of these hold for the order: `SUM(delivery_event_items.delivered_qty) >
0` (customer already has some of it); an unreversed `delivery_rejection_returns` row (a rejected quantity was
already resolved — restocked or written off, either way `restoreStock()`'s assumption is wrong); an unreversed
`partial_delivery_closures` row (a remainder was formally written off as undeliverable). All three checks use
`reversed_at IS NULL`, the identical convention the pre-existing payment-reversal check just above it already uses.
The refusal message names both supported workflows: *"Part of this order has already been delivered, returned or
closed. Use Close remaining quantity or Receive return to resolve what is left, instead of cancelling the order."*
Enforced entirely on the backend (the check is inside `OrderService::transition()` itself, not a controller-level
or frontend-only gate) — any caller of `transition()`, present or future, gets it.

**Legacy evidence considered and found not to need a separate check.** Every currently-deployed Driver app only ever
sends the pre-quantity-aware ("legacy") request. That path is all-or-nothing: it moves the order straight from
DISPATCHED/OUT_FOR_DELIVERY to DELIVERED in the same transaction (a status `OrderStatus::TRANSITIONS` never allows
back to CANCELLED), or leaves a FAILED `delivery_events` row that writes no `delivery_event_items` at all. So the
legacy path can never leave behind the state this guard needs to catch — confirmed by test (§9 below), not assumed.

**Race safety.** Every writer of the three tables this guard reads — this method, `DriverPortalService::deliverOrder()`,
`DeliveryReturnService::receiveReturn()`, `DeliveryReconciliationService::closeRemaining()` — locks the SAME `orders`
row (`Database::lockRow()`) before touching anything else, and always did (pre-existing, unmodified in all four). A
concurrent cancel and a concurrent delivery/return/closure therefore always serialize on that lock; whichever
transaction commits first is what every other transaction observes. Proven under REAL concurrency, not by source
inspection alone — see the concurrency test below.

**Tests — `apps/api-php/test_order_cancel_guard.php` (deterministic, 10/10 PASS) and
`apps/api-php/test_order_cancel_guard_concurrency.php` (real concurrent processes/HTTP, 3/3 PASS, run repeatedly
[8+ runs] with a stable result):**
1. Ordinary cancellation (PENDING, and DISPATCHED with nothing delivered/returned/closed) still works — full
   restore is correct there and remains unchanged.
2. Partial delivery: cancellation refused; a full before/after snapshot (stock, status, `order_status_history`
   count, unreversed payment total) is asserted byte-identical across the refusal — nothing partially applied.
3. Precision check: fully rejected (0 delivered) with **no** return recorded yet still cancels normally — the
   guard does not over-block a case `restoreStock()` is actually correct for.
4. A return record alone (0 delivered) blocks cancellation — isolates the return-side check from the delivered-qty
   check.
5. A closure record blocks cancellation.
6. A **reversed** return/closure does **not** block (matches the existing payment-check convention exactly).
7. The legacy whole-order path reaches DELIVERED and writes zero `delivery_event_items` rows — confirms by
   assertion, not assumption, that it can never produce the state this guard blocks.
8. Real concurrency (two genuinely separate OS processes/HTTP, `php -S` + `proc_open`, mirroring
   `test_delivery6b_safety_concurrency.php` scenario 4D exactly): Admin-cancel vs Driver-partial-delivery on the
   same order, both the natural ordering AND (with a measured, deliberate head start proving the branch is not
   dead code) the reverse ordering — in every case exactly one side wins, the loser is cleanly refused (409/404,
   never a partial effect), and stock moves exactly once. A second race proves two duplicate concurrent cancel
   attempts on the same order also produce exactly one effect, never two.

## Retailer credit-exposure gate (2026-09-22, owner-authorized; protected file) — `Domain/RetailerExposure.php` (new) + `OrderService.php:180-197`

**The confirmed defect this closes.** `OrderService::create()`'s credit-limit check compared `retailers.outstanding_amount`
— a lifetime, never-decreasing total of DELIVERED value (`addOutstanding()`/`creditDeliveredQuantities()` below) — directly
against `credit_limit`. A retailer who had paid every order they were ever delivered in full could still be refused a new
one, because nothing about paying reduces that column. Full investigation, evidence and classification:
`RETAILER_BALANCE_FINDING.md`.

**The calculation — CORRECTED SAME DAY (2026-09-22), per order, floored per order, then summed** (`RetailerExposure.php`'s
own docblock has the full account; verified, not assumed, against every relevant write path):

    exposure(retailer) = Σ over each of the retailer's orders o: GREATEST(creditedValue(o) − orders.paid_amount(o), 0)

**A first version of this class computed `GREATEST(outstanding_amount − Σ ALL active payments, 0)` once at the retailer
level — found wrong the same day, before being accepted, and replaced before this package's contents were finalized.**
`PaymentService::create()` allows a payment up to an order's full `total_amount` from APPROVED onward — well before its
delivered outcome is known — so a retailer can legitimately pay one order in full in advance and have THAT order's
delivered value later come up short (closed/credit-noted for the remainder). Reproduced with the real handlers
(`test_retailer_exposure.php` checks 11–13): order A paid ₹1,000 in full on dispatch, delivered only ₹600 (the other ₹400
closed+credit-noted); order B delivered ₹400 in full, genuinely unpaid. The retailer-level formula summed to
`1000 outstanding − 1000 paid = 0`, silently letting order A's excess offset order B's real, separate ₹400 debt — a
direct violation of "no automatic cross-order allocation." The bug did not need a closure or credit note: an advance
payment alone, with the remainder still genuinely pending, reproduced it too (check 12).

The per-order floor fixes this structurally: order A's own term is `GREATEST(600 − 1000, 0) = 0` (its excess stays real
and visible in `payments`, but can never reduce anything else); order B's own term is `GREATEST(400 − 0, 0) = 400`; the
sum is the correct 400. No advance ever offsets a *different* order's debt, at any point in the paying order's own
lifecycle (checked immediately after payment, before delivery is even known — check 13), closure or credit note or not.

`creditedValue(order)` is computed fresh from the same delivered-value/rounding semantics `creditDeliveredQuantities()`
itself already uses (never re-invented): `OrderService::transition()`'s `$skipDeliveredFinancials` flag makes the two
writers of `outstanding_amount` strictly mutually exclusive per order (a legacy whole-order delivery writes NO
`delivery_event_items` at all and credits the full `total_amount`; a quantity-aware delivery credits incrementally via
`delivery_event_items`, whose per-attempt deltas telescope exactly to the SAME total recomputing the formula once from
the item's final cumulative delivered quantity — `SUM(delivery_event_items.delivered_qty)`, the identical figure
`DeliveryItemProgressService::forOrderItems()` already trusts — reproduces, with zero rounding drift). `paidValue(order)`
is `orders.paid_amount` — the transactionally-maintained cache `PaymentService::syncOrderCache()` writes inside the same
transaction as every payment create/reverse, so always in sync, and per-order-scoped by construction. Legacy orders (no
`delivery_event_items` history) fit without any invented allocation: DELIVERED → `total_amount`; anything earlier → 0.

Credit notes remain deliberately excluded from the subtraction, for the reason already established:
`DeliveryReconciliationService::closeRemaining()` computes `remaining = ordered − delivered − closed` and requires
`closeQty <= remaining`; `CreditNoteService::issue()` requires the cumulative issued quantity to stay `<= closedQty`. A
credit note can therefore only ever apply to quantity that was **never** added to `outstanding_amount` in the first
place — subtracting it again would double-credit the retailer for value never charged to them. Cancellation needs no
special case either: the 2026-09-22 cancellation guard already refuses to cancel an order with any delivered/returned/
closed evidence, and the pre-existing payment-reversal guard already refuses to cancel one with an active payment — a
cancelled order therefore has `creditedValue = 0` and `paidValue = 0`, contributing exactly 0 to the sum either way.

Query shape: exactly THREE queries regardless of order/retailer count (orders; their order_items; `SUM(delivered_qty)
GROUP BY order_item_id` over `delivery_event_items`) — never a multi-row JOIN across those tables in one statement, so
there is no one-to-many fan-out to double-count through. All tenant-scoped; the batched form additionally constrained to
the caller-supplied, already-tenant-scoped retailer id set.

**Where it now reads from, replacing three places that read the raw column as if it were live debt:**
* `OrderService::create()`'s credit-limit gate (`OrderService.php:176-201`) — the actual decision.
* `RetailerController::present()`/`index()`/`options()` — new `creditExposure` field (batched via
  `RetailerExposure::forRetailers()`, a fixed 3-query batch regardless of page size, never N+1) — shipped in **P8**, not
  here (see that package's manifest); `RetailerExposure.php` itself ships here because `OrderService.php`'s own gate
  needs it the moment P3 is live, before P8 exists.
* `DashboardController::myOrders()` — new `exposure` key; `available`/`usedPercent` now computed from it — also **P8**.
  **Correction, same day:** the frontend (`RetailerDashboard.tsx`) no longer falls back from `credit.exposure` to
  `credit.outstanding` anywhere — an earlier version fell back for the hint text only, leaving `available`/`usedPercent`
  unguarded on a pre-fix backend (they are present there, but computed the OLD wrong way). The whole card now shows an
  explicit "Not available yet" state when `exposure` is absent, never the old figures, never NaN, never invented zero
  debt. See P8's own manifest for the full account and `test/RetailerDashboard.creditHint.test.tsx` (6/6, both an older
  and the P8 backend response shape, side by side).

**`retailers.outstanding_amount` itself is untouched** — same two writers, same values, no backfill, no rewritten
semantics; confirmed directly in the closure/credit-note test below.

**Tests — `apps/api-php/test_retailer_exposure.php` (17/17 PASS on local MySQL AND on PHP 8.2.33 + MariaDB 11.8.9), run
against a full production-structure database (the vehicle-planning suite's own hand-maintained stub schemas have no
`retailer_price`/`unit_id`/`tax_rate_id` on `products`, so `OrderService::create()`'s real pricing cannot run against
them) — every scenario through the real `OrderService::create()`/`transition()`, `PaymentService`,
`DeliveryReconciliationService::closeRemaining()`, `CreditNoteService::issue()`:**
1. A fully-paid retailer (delivered + paid in full) can now place a new order that the OLD formula would have refused.
2. Genuine, unpaid debt still refuses correctly; a reversed payment goes back to refusing correctly too.
3. A partial payment leaves exposure at exactly the remainder.
4. **The double-deduction proof** (distinct from the cross-order counterexample below): 10 ordered, 6 delivered
   (credited), 2 closed, 2 left genuinely still pending — exposure is 600 after delivery, still 600 after the closure,
   still 600 after a credit note for the closed 2 is issued (a naive `invoice − creditNotes` calculation would show 800,
   wrongly counting the still-pending 2 as owed), and 0 once the true remainder (600) is paid.
5. Two orders, EXACTLY paid (no excess): the OTHER order's contribution is unaffected.
5b. Overpaying a SINGLE order beyond its own total is refused outright by `PaymentService::create()`.
6. Three orders, multiple payments each, one credit note: matches an independently-computed shadow total exactly, then a
   third by-hand figure — catching any join-fanout double-count definitively.
7. `credit_limit = 0` (unlimited, 972/972 retailers in production today) still accepts unconditionally, unchanged.
8. Cross-tenant/cross-retailer isolation.
9. A refused order leaves zero new order rows, zero audit rows, zero stock movement.
10. The batched form (`forRetailers()`) agrees exactly with the single form (`forRetailer()`).
11. **THE CROSS-ORDER COUNTEREXAMPLE, through closure + credit note**: order A paid ₹1,000 in full, delivered ₹600
    (closed+credit-noted for ₹400); order B delivered ₹400, unpaid. Exposure is 400 (order A's excess never reallocates)
    — the ORIGINAL (retailer-level) formula gave 0 here.
12. The SAME counterexample reproduces with **no closure and no credit note at all** — an advance payment alone is
    enough; the bug (and the fix) do not depend on that workflow.
13. An advance payment cannot offset a different order's debt **at any point** in its own lifecycle — checked
    immediately after payment, before delivery is even known.
14. The counterexample reaches the actual credit-limit **gate**, not just the helper: a tight limit correctly refuses a
    new order that the OLD formula would have wrongly accepted.

## Verification — kept separate
* **Local (done), on the production stack — MariaDB 11.8.9 + PHP 8.2.33, 2026-09-22 re-run:** full standalone backend suite 65 files / 1248 assertions / 0 failures (includes the chained acceptance suite, `test_stock_movement_types.php`, `test_order_cancel_guard.php`, and `test_retailer_exposure.php`, now 17 checks); the dedicated concurrency file (excluded from the standalone batch by convention, run separately like every other `*_concurrency.php` file) 3/3 PASS, repeated 8+ times, stable; `php -l` clean on all 75 files (73 + `OrderService.php` + `RetailerExposure.php`, new).
* **Mocked browser (done):** 192/192 driver + plan-create matrix and Order Detail gate combinations against the built frontend.
* **Production read-only at deploy:** `php -l`, hashes, routes unchanged (`routes.php` sha still `f3b5dbf8…`), unauthenticated probes unchanged (401/404 pattern), the 3 unreleased routes still 404.
* **Authenticated production QA (OWNER):** driver dashboard + open the dispatched trip + Delivered form shows sensible quantities (do **not** confirm a delivery); Vehicle Plans list/detail; Create Vehicle Plan renders. After the **first real plan** is created, read-only SQL: one `vehicle_plan_order_items` row set exists for it. No synthetic plan.

## Intermediate-state evidence (the state after P3 and before P4–P6) — `RECOVERY_MATRIX.md`, real-data restore, PHP 8.2 + MariaDB 11.8.9
* Same scenarios run on the production tree and on the P3 tree: **112 normalised business facts identical** (orders, statuses, stock, movements, invoices, balances, delivery events, plan states) except **+6 `vehicle_plan_order_items` rows**.
* **36 endpoints compared: additive keys only**, none removed, no existing value changed; capability keys all `false`.
* **47 of 47 real in-flight driver items** carry the values the 7G4 frontend already computes as fallback.
* P3 is **not** a no-op: it replaces 9 delivery/dispatch service/controller files (per-trip cap enforcement, snapshot writes, new response fields). Ordinary first-time trips are numerically identical (tested).

## Rollback — three questions
* **Disable future access:** nothing new is reachable (no route added; capabilities `false`).
* **Restore compatible code:** restore the 10 replaced files from backup (9 vehicle-planning files + `OrderService.php`, which now also carries the cancellation guard and the credit-exposure gate); delete the 6 new files (5 vehicle-planning + `RetailerExposure.php`). **Verified:** after the P3 code created a plan (snapshot rows), the *baseline* code read it, removed an order, cancelled, re-planned the order, planned→packed→dispatched, the driver delivered and the plan completed — all OK; P3 code then read both plans and ran another full trip — order DELIVERED, exactly one invoice, delivered == ordered. Rolling `OrderService.php` back below P3 also removes the cancellation guard and the credit-exposure gate — the same over-restore and over-refusal defects return until P3 is re-applied; **P8 must never be deployed while P3 is rolled back** (its `creditExposure` field would read `RetailerExposure`, which would no longer exist).
* **Business data already written:** snapshot rows in `vehicle_plan_order_items`; baseline code ignores them; every new-table FK is RESTRICT and the baseline application never hard-deletes their parents, so they do not obstruct it. *Limitation:* a manual bulk hard-delete of plans/orders would be blocked by those FKs, and the M1 rollback is refused from the first plan on. Risk: **medium** — core delivery/dispatch files; do it in a low-traffic window, never while a driver is mid-delivery.
""")

for pkg,title,route,cap,deps,extra in [
 ('P4_enable_7e4_closure','P4 — Enable remaining-quantity closure (7E4)','POST /orders/{id}/delivery-reconciliation/close-remaining','closeRemaining','P1, P2 (M1–M4; M3 is the closure key), P3',
  """**What it does.** A SUPER_ADMIN permanently closes the undeliverable remainder of a partly delivered OUT_FOR_DELIVERY order (the plan must be COMPLETED or the order unassigned). Writes only `partial_delivery_closures` + `audit_logs`; no stock, invoice, payment, plan or order-status change. It is the **only** source of credit-note eligibility.
**Owner decisions before real use:** (1) credit note on an already-paid invoice — `BUSINESS_DECISION_credit_note_and_payment.md`; note that 7G2 issuance is already live, so **the first closure makes a real credit note issuable immediately** and a credit note is a financial document that a route rollback does not undo; (2) cancel policy for partly delivered orders (see below — cancelling after a closure restores the full ordered quantity to stock; guard proposed, needs approval).
**Real-transaction QA (owner, only when a genuine closure is needed):** close a real remainder; confirm `CLOSED_WITH_SHORTFALL`, remaining 0, order still OUT_FOR_DELIVERY, no stock/payment/invoice change. No synthetic closure."""),
 ('P5_enable_7f2_returns','P5 — Enable rejected-goods returns (7F2)','POST /orders/{id}/delivery-reconciliation/returns','receiveReturn','P1, P2 (**M4 and M5** — M5 is required or the first restock fails), P3; recommended after P4',
  """**What it does.** A SUPER_ADMIN confirms rejected goods physically came back: **RESTOCK** (adds to `products.stock_qty` + a `stock_movements` row) or **WRITTEN_OFF** (no stock change). Idempotent; bounded by the pending-return quantity; independent of closure. **This is a stock mutation** (uses the new primitives in `Stock.php`, shipped dormant in P3).
**Blocker found in the 2026-09-22 rehearsal, still open:** **M5 must be applied first** — production's `stock_movements.type` ENUM rejects `REJECTED_RETURN`; without M5 the first RESTOCK fails and rolls back (no stock change, but no return recorded either). **Blocker found the same day, now fixed:** the cancel-after-return double count (an admin cancelling a partly delivered order on top of a RESTOCK would have restored the FULL ordered quantity again — ordered 30/delivered 18/returned 12 → stock +42 instead of +12) is closed by the cancellation guard now in `OrderService.php`, shipped as part of P3 — this package inherits it, no separate action needed here.
**Urgency note.** With 7G4 the quantity form works again, so real partial deliveries/rejections can now be recorded; until P5 they stay 'pending return' and stock is not restored.
**Real-transaction QA (owner, genuine returns only):** record a real return; verify stock +N once, `pending` decreases, replay adds nothing."""),
 ('P6_enable_replan','P6 — Enable release-for-replan (7E3B/7E3G) — re-planning enablement','POST /vehicle-plans/{id}/orders/{orderId}/release-for-replan','releaseForReplan','P1, P2 (**M2, M4, M5**), P3 (foundation), **P5 first** (re-plan reads the returns tables and re-consumes returned stock)',
  """**What it does.** After a trip completes, a SUPER_ADMIN releases the leftover quantity of an order so a new plan can carry it. Orders with unreturned rejected goods are blocked until returned; a second trip deducts stock only for what is actually re-consumed (returned units), never the delivered ones; cumulative delivered can never exceed ordered; closed quantity cannot be released.
**Recovery asymmetry (verified):** once a released order has a re-planned plan, going back to **baseline** code (below P3) leaves that plan stuck — baseline refuses to dispatch it ("out for delivery … only PACKED orders"), changes nothing, and displays the full ordered quantity (30) instead of the remaining (12). Roll back forward-only: remove the route (P6 off) but keep P3 code.
**Real-transaction QA (owner, a genuine reschedule only):** e.g. the real order with a `RESCHEDULE_REQUESTED` failure; verify stock is consumed exactly once overall and the order reaches DELIVERED on trip 2. No synthetic release."""),
]:
    w(pkg,f"""# {title}

**Purpose / scope.** One route + its capability flag; **no other file changes**. {extra.split(chr(10))[0]}

{BASELINE}

## Dependencies
{deps}. The Delivery Reconciliation UI already contains the control, hidden by the capability gate; it appears only when the backend reports `{cap}: true`, i.e. only when this route exists (both come from the same line pair in `routes.php`).

## Inventory
| File | sha256 | Action |
|---|---|---|
{table(pkg,lambda f:'TARGETED PATCH of routes.php — see patches/routes.php.diff (adds `'+route+'` and its Capabilities::enable line only)')}

{chr(10).join(extra.split(chr(10))[1:])}

## Steps
1. Verify baseline = the previous package's end state; back up `src/routes.php`. 2. Apply the package `routes.php`; `php -l`. 3. Read-only: unauthenticated `{route.split()[0]} …` → **401** (was 404); the other unreleased routes unchanged. 4. No frontend deploy needed. 5. Owner QA.

## Verification — kept separate
* **Local (done, PHP 8.2 + MariaDB):** the feature's own suites + chained acceptance suite; package routes.php loaded by the real autoloader enables exactly `{cap}` (and the earlier ones); frontend gate matrix in real Chromium (mocked API).
* **Production read-only:** 401 on the route; capability visible only to an authenticated read (owner).
* **Authenticated / real-transaction:** owner only, genuine business events only.

## Rollback — three questions (evidence: `RECOVERY_MATRIX.md`)
* **Disable future access:** restore the backed-up `routes.php` → route 404 and the capability turns off in the same step, so the UI hides the control automatically.
* **Restore compatible code:** the code is P3's; see the P3 manifest for going below P3 (and, for P6, the asymmetry above).
* **Business data already written:** **not undone by any rollback.** Closures / returns (stock) / releases are permanent facts by design (no reverse route); correcting one is a reviewed, scoped DB fix from a scratch restore — `docs/OPERATIONS.md`. Guarded schema rollbacks refuse while such rows exist. Risk: low for the route; the consequence of the first real use is permanent, so QA it with a genuine event only.
""")

w('P7_operations',"""# P7 — Operations (new scripts, migration tracking, documentation, backup schedule)

**Purpose.** Separates what already protects production from what this work adds locally, and lists exactly what is still to be installed, verified and configured. Nothing here changes application behaviour, and **nothing has been installed on production or copied off it.**

## A. Already exists on production (verified read-only 2026-09-21; not created by this work)
| Item | Evidence | Not verified |
|---|---|---|
| Daily automated backup: `~/backups/pod_automated/YYYY-MM-DD/` (~21:30 server time) via `scripts/backup_pod.sh` — consistent `mysqldump --single-transaction`, POD-evidence tar, SHA-256 manifest | 11 daily sets (Sep 10–20), 38 MB total; manifests present | The hPanel Cron Jobs entry itself (`crontab` is unavailable in the SSH shell); whether a failed run alerts anyone; that the newest set has `status=SUCCESS` at any given time |
| A mail relay config on the account (`~/.msmtprc`) | file present | that it is wired to backup/cron failures |

Not covered by anything that exists: `public_html/uploads` (≈290 MB of product/retailer photos), off-host copies, pruning of the daily sets, and a rehearsed restore.

## B. New in this repository (written and tested LOCALLY only — not installed anywhere)
| File | Purpose | Tested |
|---|---|---|
| `scripts/backup_uploads.sh` | weekly verified tar + manifest + retention of `public_html/uploads` | success, checksum-tamper failure, truncated-archive failure, missing-dir failure, retention pruning, byte-identical restore |
| `scripts/restore_drill.sh` | restore a backup into an ISOLATED scratch MariaDB and report row counts | run 2026-09-21 on a real backup in a local container: 1 s, 54 tables, counts consistent; refuses a non-scratch target |
| `scripts/run_backend_tests.sh` | strictly sequential backend suite runner (kills stray `php -S`) — **developer tool, not for the server** | used for every run |
| `database/schema_migrations.sql` | PROPOSED tracking table + 18 verified-applied rows (M1–M5 are recorded only after they are applied) | applied to scratch DBs only |
| `database/MIGRATIONS.md`, `README.md`, `docs/*` | ledger and rewritten operations/deployment docs (originals in `docs/legacy-node/`) | reviewed against the code |

Inventory with hashes:

| File | sha256 |
|---|---|
"""+"\n".join(f"| `{f}` | `{h[:12]}…` |" for h,f in sums('P7_operations'))+"""

## C. What remains — install / verify / configure (all need the owner; none done)
| # | Item | Kind | Who | Status |
|---|---|---|---|---|
| 1 | Confirm in hPanel → Cron Jobs that the daily `backup_pod.sh` entry exists and its command/time | verify | owner | not verified |
| 2 | Confirm the newest set's manifest says `status=SUCCESS` (read-only SSH check can be done on request) | verify | assistant (read-only) / owner | not re-checked since 2026-09-21 |
| 3 | **Failure alerts:** enable hPanel cron output e-mail, or wrap the command so a non-zero exit mails the owner; then prove it with one deliberately failing run in a scratch cron entry | configure + verify | owner | **not configured/verified** |
| 4 | Upload `backup_uploads.sh` to `~/domains/sadms.shop/scripts/` (chmod 700) | install | owner approval | not done |
| 5 | Add the weekly cron entry for it (e.g. Sunday 03:00) and confirm its first manifest | configure + verify | owner | not done |
| 6 | **Off-host storage:** choose a destination the owner controls (e.g. weekly download to an owner-held disk, or a cloud bucket the owner creates) and who performs it | decision + configure | owner | **not decided — nothing is uploaded anywhere; no destination has been used or assumed** |
| 7 | Pruning of the daily sets (currently 38 MB; add a `find … -mtime +N -delete` to the cron line or extend `backup_pod.sh`) | configure | owner | not done |
| 8 | Run `restore_drill.sh` on a workstation against a real backup, monthly | verify | owner | rehearsed once by the assistant on 2026-09-21 (local container) |
| 9 | Create `schema_migrations` (additive, reviewed) | install | owner approval | not done |

Data-handling note: a copy of an existing production backup was downloaded to this workstation, read-only, to run the rehearsals (`/tmp`); it was restored only into local scratch databases and is deleted at the end of the work. It was never uploaded or shared.

## Verification — kept separate
Local (done): the scripts as tabulated in B. Production: not applicable until installed; after items 4–5 the first weekly manifest must show `status=SUCCESS`. Off-host copy and alerts: pending owner decisions (items 3, 6).

## Rollback — three questions
* **Disable future access:** remove the cron entries. * **Restore compatible code:** nothing to restore (no application code). * **Data already written:** backup files are inert; `DROP TABLE schema_migrations` if it was created (nothing depends on it).
""")

w('P8_retailer_exposure',f"""# P8 — Retailer credit exposure (backend controllers + frontend; needs P2+P3, independent only of P4–P6)

**Purpose.** Exposes the corrected credit-exposure figure (`RetailerExposure`, shipped in **P3** — see that
package's own manifest for the full calculation and its verification) through the two screens that used to
compute the wrong thing from the raw `retailers.outstanding_amount` column: the retailer's own "Credit
available" card and the New Order screen's pre-submit "Credit remaining" warning. **A different problem
domain from P4–P6** (credit/payments, not vehicle planning) — it does not read anything P4, P5 or P6 add, and
does not need them. **It is NOT independent of P2 or P3** — see Dependencies immediately below.

{BASELINE}

## Dependencies
**P3 applied, and therefore — transitively — P2 as well**, since P3 itself requires P2 (P3's own manifest,
"Dependencies": P2 applied). P8 is not independently deployable before P2/P3: `Domain/RetailerExposure.php`
and `OrderService.php`'s own credit-limit gate are P3's own files; without P3 live,
`RetailerController.php`/`DashboardController.php` below would reference a class that does not exist.
Independent of P1's own subject matter (company settings), but **P1's frontend must already be
live** for the same reason every other frontend-touching package needs it: this package's frontend changes
ship inside the SAME single dist build P1 uploads (see "Frontend" below) — there is no separate P8 upload.
**Summary: P1 (frontend) → P2 → P3 → P8.** Independent only of P4, P5 and P6.

## Inventory (backend)
| File | sha256 | Action |
|---|---|---|
{table('P8_retailer_exposure',lambda f:'REPLACES production file: adds the creditExposure field to present()/index()/options() (batched, one query per page — never N+1)' if 'RetailerController' in f else 'REPLACES production file: adds the exposure field to myOrders(); available/usedPercent now computed from it')}

## Frontend — no separate upload; ships inside P1's dist build
`NewOrderPage.tsx` and `RetailerDashboard.tsx` are compiled into the SAME single-page-app bundle P1 already
uploads whole (React apps cannot be deployed as individual changed source files). Both changes are written to
**degrade safely on old data, independently of whether P3/P8's backend has been deployed yet** — this was
verified, not assumed (`test/NewOrderPage.creditCheck.test.tsx`, `test/RetailerDashboard.creditHint.test.tsx`).
**Correction, same day:** an earlier version of `RetailerDashboard.tsx` fell back from `credit.exposure` to
`credit.outstanding` for the hint text only, leaving `available`/`usedPercent` themselves unguarded (present
on a pre-fix backend, but computed the OLD wrong way — showing them would be indistinguishable from the
correct figures). That fallback is removed; the gate now covers the WHOLE card.
* `NewOrderPage.tsx`: the client-side `creditRemaining = creditLimit - outstandingAmount` calculation (the
  frontend half of the same confirmed defect) is **removed entirely**. The warning box now renders only when
  the API response carries a `creditExposure` field; on a backend from before this fix (field absent) the box
  does not render at all — never NaN, never an invented "no debt", never a silent fallback to the removed
  calculation. The real credit-limit decision always happens server-side regardless.
* `RetailerDashboard.tsx`: the ENTIRE "Credit available" card — value, progress-bar tone, and hint — is gated
  on `credit.exposure`'s presence. Present: shows the real figures (`available`/`usedPercent`, now correctly
  computed server-side from exposure). Absent (a backend from before this fix — exactly today's live response
  shape): the card shows an explicit "Not available yet" state (dash value, no progress bar, neutral tone) —
  never the stale `available`/`usedPercent` a pre-fix backend still sends, never NaN, never invented zero debt.

**Practical consequence:** P1's frontend (which now also carries these two pages) can be deployed BEFORE P3/P8's
backend with zero behavioural change on either screen from what is live today (an explicit "unavailable" state
where the New Order page previously showed nothing extra and the dashboard previously showed the always-wrong
figures) — never a WORSE or misleading state than before this fix. The corrected numbers appear the moment
P3+P8's backend follows. See P1's own manifest for the current build's hashes (`index.html` `{FE_INDEX}`, main
JS `{FE_JS}`) — this package does not restate them; deploying P1 again is what carries these two page changes
live, whenever that happens relative to P8's own backend deploy.

## What changes for live users
* The retailer's own dashboard "Credit available" card shows what they actually still owe, not a number that
  only ever grows — and shows an honest "not available yet" rather than a stale figure until the backend that
  computes it correctly is live.
* The New Order screen's pre-submit credit warning agrees with the actual server decision (previously it
  could show "exceeds limit" for a retailer the backend would in fact accept, or vice versa in principle).
* `RetailerController::index()`/`options()`/`show()` gain one field, `creditExposure` — additive only, nothing
  removed, `outstandingAmount` still present and unchanged.

## Verification — kept separate
* **Local (done):** the calculation itself is P3's own `test_retailer_exposure.php` (17/17, see that
  manifest, including the cross-order counterexample and its fix) — not repeated here. This package's own
  surface: `NewOrderPage.creditCheck.test.tsx` (4/4) and `RetailerDashboard.creditHint.test.tsx` (6/6, an
  older-backend response shape and the P8 response shape for the identical real-world state, side by side) —
  both revised same day to remove the fallback and cover the whole card — plus the full frontend suite
  825/825 (67 files), tsc clean, `php -l` clean on both controllers.
* **Mocked browser:** `browser_checks_phase8.js` 12/12 and the 7G4 driver/plan-create matrix 192/192, both
  re-run against the exact final candidate build these two pages are compiled into.
* **Production read-only at deploy:** `php -l`; `GET /retailers/options` response shape unchanged except the
  additive `creditExposure` key; `GET /dashboard/my-orders` likewise for `exposure`.
* **Authenticated / real-transaction (OWNER):** open the retailer's own dashboard and the New Order screen
  for a retailer with a real credit limit and a real balance; confirm the two numbers agree with each other
  and with a manually reasoned "delivered minus paid" figure.

## Rollback — three questions
* **Disable future access:** restore the backed-up `RetailerController.php`/`DashboardController.php` — the
  `creditExposure`/`exposure` fields disappear from the API responses. The frontend (still live, unchanged)
  then behaves exactly as it does on a pre-P8 backend: the New Order warning box stops rendering and the
  WHOLE dashboard credit card shows "Not available yet" (verified above, not merely assumed) — no error, no
  NaN, no stale/misleading figures, no regression to a WORSE state than before P8, only a return to the
  explicit-unavailable state this fix always shows in that circumstance.
* **Restore compatible code:** as above — no other file depends on these two controllers' new field.
* **Data already written:** none — this package writes nothing; `creditExposure`/`exposure` are computed
  fresh on every request, never stored. Risk: low.
""")
print('manifests written')
