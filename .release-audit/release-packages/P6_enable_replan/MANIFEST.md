# P6 — Enable release-for-replan (7E3B/7E3G) — re-planning enablement

## ▶ CURRENT — DEPLOYED 2026-09-26T20:33:09Z (server UTC); live routes.php = c5aaa4d0d6cfdbadacd3f54139685f5b6662ca568d3733b7c1f3369a893efffb — see DEPLOYMENT_LOG.md "P6". Backup: `~/sadms_release_backups/pre_p6_20260926_203308Z/`. Owner authenticated QA pending (P4, P5, P6).

Everything below this section is history; where it conflicts, **this section wins**.

**What deploying P6 changes:** `src/routes.php` only — one SUPER_ADMIN route
`POST /vehicle-plans/{id}/orders/{orderId}/release-for-replan` and `Capabilities::enable(RELEASE_FOR_REPLAN)`.
**No PHP file, migration or frontend build.** The downstream re-planning routes (eligible orders, add order, plan,
dispatch, complete, driver delivery) are already live and unchanged; P6 only opens the release step.

### What release does
After a trip is **COMPLETED**, a SUPER_ADMIN releases an OUT_FOR_DELIVERY order's remaining quantity (ordered −
delivered − permanently closed) so a new plan can carry it. The original trip's history is untouched; the order keeps
its status; the old membership stops being the active assignment. On the next plan: items with **unresolved rejected
goods are excluded** until the return is recorded (P5); **closed quantity is never carried**; the second dispatch
deducts stock only for returned-and-restocked (or written-off, fresh) units — untouched remainder is never
re-deducted; **no second invoice**; final delivery credits the retailer once.

### Baseline verified read-only (2026-09-26T20:20Z)
* Live `routes.php` **`6086c3ec9543bb8e6f5187412f3668ff55dd659781306408a6a861612ff30e8c`** (P5). Other 78 `src` files =
  tested tree (0 mismatches) — incl. VehiclePlanService `41f68a53…` and VehiclePlanController (release handler already
  live). `index.html` `7239f69e…`. Capabilities: CLOSE_REMAINING, RECEIVE_RETURN, RECORD_REFUND; P6 markers 0.
* Schema live and ledgered: release columns + `uq_vpo_release_idempotency`, **`uq_vpo_active_order (tenant_id,
  active_order_id)`** (DB-level guarantee of one active plan assignment), `vehicle_plan_order_items`,
  `delivery_return_reconsumptions`, stock type `RETURN_REDISPATCH` — **no migration needed.**
* Production data: 13 plans, 1 COMPLETED; **0 release candidates** (no active OUT_FOR_DELIVERY order on a completed
  plan); 0 releases, 0 plan-item snapshots, 0 reconsumptions. The 652 OUT_FOR_DELIVERY orders are not on a completed
  plan, so release cannot apply to them. Do not manufacture a candidate.
* Live frontend already ships "Release Remaining for Re-planning" in `OrderDetailPage-DL5yYu5x.js` (served copy
  byte-identical), gated on `capabilities.releaseForReplan` AND data — **no frontend deploy needed.**

### The patch (use ONLY this)
* `patches/routes.php.diff` — sha256 `8047a294e17bca6d50d438b9182c0af239364696d21f1bd8e1fb28ca19002013` (content reviewed
  2026-09-27; no earlier recorded checksum). On a fresh read-only copy of live `6086c3ec…`: clean, `php -l` clean →
  **expected result `c5aaa4d0d6cfdbadacd3f54139685f5b6662ca568d3733b7c1f3369a893efffb`** = the exact `routes.php` the
  local test tree runs (byte-for-byte). Keeps close-remaining, returns and both refund routes with their capabilities.
* Old full-file snapshot moved to `STALE_DO_NOT_DEPLOY/`.
* `patches/routes.php.P6_DISABLE_new_releases.diff` — sha256 `0c259b3cf409a28a1a576a98875cc8f6de0fcc8e3ae9f429e88a853726930564`:
  comments out exactly the release route + capability (→ `3b0697de…`); keeps add-order/dispatch routes and all other
  capabilities; reverses cleanly. **P4, P5 and P11 switches all still apply after P6, and with P6 disabled.**

### Dependencies
P3 (dispatch backend), P4, P5 (re-plan reads returns / re-consumes returned stock), P11, P12 — all live.

### Focused verification (synthetic local data; capabilities as after P6: all four on)
Local MySQL and PHP 8.2.33 + MariaDB 11.8.9: **26 focused suites, 492 assertions, 0 failures** on both (`evidence/`),
incl. all release/re-plan suites (release, auth — DRIVER/SALES_EXECUTIVE/no-role 403 over HTTP, same-second ordering,
add, planned, dispatch — repeated redispatch chain A→B→C, idempotent/failed-retry, tenant isolation — reconsumption
— mixed FIRST_TIME+REPLAN, atomic rollback on insufficient stock — release state), the acceptance chain, returns
(incl. real-HTTP race), closure, refunds, exposure, documents, payments. New `tests/test_p6_integration.php` 7/7
(re-run in isolation on both stacks after P6-7 was added — `evidence/p6_integration_isolated_rerun.txt`):
1 **full sequence** paid ₹1,000 → trip 1 delivers 5 / rejects 3 → release → rejected units blocked until returned →
RESTOCK 3 → plan B carries exactly 5 → dispatch re-consumes only the 3 (one RETURN_REDISPATCH movement + allocation)
→ final delivery → DELIVERED; one invoice, one invoice snapshot, receipts unchanged, retailer ledger 1,000 once,
exposure 0, P12 PAID · 2 closure + re-plan + credit note → REFUND_DUE ₹200 until a real payout → PAID · 3 refusals
with zero writes: trip not completed, fully delivered, fully closed, already released, other tenant · 4 same-key
replay identical; only ONE active plan assignment · 5 failed redispatch rolls back completely · 6 capabilities and
release history · 7 **after P6 is disabled, an already-released order can still be planned, dispatched and delivered.**
Frontend (Chromium, exact live build): today no release button; after P6 it appears beside Close and Return; the dialog
sends nothing until confirmed (`screenshots/`).
**Full-suite status unchanged:** pre-existing `test_godown_controller.php` check 35 and the 390 px overflow remain
disclosed, unrelated, unresolved.

### Deployment procedure (only after explicit approval)
1. Read-only preflight: live `routes.php` = `6086c3ec…` (full hash above); other 78 files match; `index.html`
   `7239f69e…`; 0 releases. Drift → STOP.
2. Backup `routes.php` + DB dump + baseline (releases, active memberships, plan statuses, stock fingerprint, invoices)
   to `~/sadms_release_backups/pre_p6_<ts>/`, hash-verified.
3. Stage live + `patches/routes.php.diff`; verify **`c5aaa4d0…`**; `php -l`; re-check live unchanged; atomic `mv`.
4. Read-only verification: unauthenticated `POST /vehicle-plans/{id}/orders/{orderId}/release-for-replan` → **401**
   (was 404); close-remaining, returns, refunds 401; capabilities exactly CLOSE_REMAINING, RECEIVE_RETURN,
   RECORD_REFUND, RELEASE_FOR_REPLAN; other files unchanged; baseline identical; no PHP errors; all four disable
   patches apply (dry run).
5. **No test release, plan or dispatch on production.**

### Recovery — two different situations
**After a release but before any re-plan dispatch:** apply `patches/routes.php.P6_DISABLE_new_releases.diff` → no NEW
releases. It does **not** undo existing releases: those orders stay released (no active plan) and remain in the
eligible-orders list; they can still be added to a plan, dispatched and delivered on the existing live routes
(proven by P6-7). There is no "un-release" route; do not edit `vehicle_plan_orders` by hand.
**After re-planning (order on a new plan, possibly dispatched):** the same switch stops new releases only. The new plan,
its snapshot, any RETURN_REDISPATCH stock movement/allocation and deliveries are real records and stay; the order
continues on its new plan normally. **The dispatch backend (P3) must stay:** pre-P3 code cannot dispatch a released
order ("only PACKED orders") and would leave the plan stuck — never restore pre-P3 code. P11/P12 financial logic and
P4/P5 remain untouched by P6 and its switch.
**Never** restore a database backup over later transactions.

### Owner checklist
**A. Inspect only:** on an order whose trip is COMPLETED with undelivered quantity, Delivery Reconciliation shows
**Release Remaining for Re-planning**; open the dialog, read it, press Back. Today no such order exists — do not create one.
**B. First genuine release — only when a real undelivered remainder must go on another trip:** resolve any rejected
goods first (Receive Rejected Return), release with a real reason, check the order stays OUT_FOR_DELIVERY and appears in
the plan builder's eligible orders.
**C. Re-planning and dispatch (separate, deliberate steps):** add the order to a new plan, check the plan carries only
the remaining quantity, dispatch (stock falls only for re-stocked/written-off units), deliver. Check: no second invoice,
order DELIVERED at the end, payment status unchanged unless money actually moved. Credit notes and refunds remain
separate decisions.
**Still pending:** owner authenticated read-only QA for **P4 and P5** (checklist A in each manifest).

### Approval wording (P6 only)
> "GO — I authorize production deployment of P6_enable_replan only: applying `patches/routes.php.diff` (sha256
> 8047a294…) to the live `routes.php` (6086c3ec…), expected result c5aaa4d0…, which adds the SUPER_ADMIN
> `POST /vehicle-plans/{id}/orders/{orderId}/release-for-replan` route and the RELEASE_FOR_REPLAN capability. No PHP,
> migration or frontend change. No test release, plan, dispatch, return, closure, credit note, payment or refund on
> production."

---


**2026-09-26 — chain re-verified after P11 rev. 3.** This package's `patches/routes.php.diff` is UNCHANGED and
still applies cleanly after P11's (re-verified against a fresh read-only copy of live `e6718b3e…`). The end of the
P11 → P4 → P5 → P6 chain is now `c5aaa4d0d6cfdbad…` (was `11cab123…`) solely because P11's own route comment was
corrected. P11 now also enforces the collectible-amount payment limit and invoice billing basis before this package.

**Purpose / scope.** One route + its capability flag; **no other file changes**. **What it does.** After a trip completes, a SUPER_ADMIN releases the leftover quantity of an order so a new plan can carry it. Orders with unreturned rejected goods are blocked until returned; a second trip deducts stock only for what is actually re-consumed (returned units), never the delivered ones; cumulative delivered can never exceed ordered; closed quantity cannot be released.

**Baseline to verify before ANY package** (production 2026-09-21): `src/` = 67 files unchanged since the assessed 7G3 baseline; `src/routes.php` sha256 `f3b5dbf85a6b1749a3883f4d731ec537c7a22453185a12feba0447579e5e8414`; live `public_html/index.html` = 7G4 `115955ce77b6b5828b6aa8525db4a63cf5f2216c7b951d8d960ccc6b0935afda`. If any differs, STOP and re-baseline (a package is only valid against the baseline it was built from).

## Dependencies
P1, P2 (**M2, M4, M5**), P3 (foundation), **P5 first** (re-plan reads the returns tables and re-consumes returned stock). The Delivery Reconciliation UI already contains the control, hidden by the capability gate; it appears only when the backend reports `releaseForReplan: true`, i.e. only when this route exists (both come from the same line pair in `routes.php`).

**2026-09-25 — deployment-order update: `P11_refund_register` now precedes P4 in the chain.** Owner decision
of the same date records completed external refunds in SADMS for excess payments created by credit notes;
P11 must be live before P4 can make credit notes issuable. This package's own dependency on P4 (and, for P6,
on P5) is unchanged — only the position of the whole chain moves.

**Revised deployment order: `... -> P8 -> P10 -> P11 -> P4 -> P5 -> P6`.** This package's own
`patches/routes.php.diff` was re-verified 2026-09-25 against the live `routes.php` with P11's and the
preceding packages' patches applied in that exact sequence: applies cleanly, zero conflicts, `php -l` clean,
and the full chain reproduces the integrated local `src/routes.php` byte-for-byte (`11cab123d13355...`).


## Inventory
| File | sha256 | Action |
|---|---|---|
| `src/routes.php` | `04982b68b4cc…` | TARGETED PATCH of routes.php — see patches/routes.php.diff (adds `POST /vehicle-plans/{id}/orders/{orderId}/release-for-replan` and its Capabilities::enable line only) — **`04982b68b4cc…` is this package's own full `files/src/routes.php` snapshot, built BEFORE P10 existed; see the 2026-09-24 correction below.** |

**2026-09-24 correction — same issue and same fix as P4's/P5's manifests.** `files/src/routes.php` (sha256
`04982b68b4ccb143426833914ff33202ce9f6a6d6c3b5931abaf0182980ae606`) predates P10 and must **not** be
deployed as a raw file copy once P10 is live — it would silently discard P10's two report routes.
**`patches/routes.php.diff` remains valid, reverified**: applied cleanly (dry-run + real) on top of the
actual live routes.php with P10's, P4's, and P5's patches already applied in sequence (matching this
package's own hard "P5 first" dependency) — zero conflicts, `php -l` clean. **New expected result checksum
for this revised order: `5bbe66fc02f83f66e9f587046e08af086c052edb1703664878cf59af65924863`** (live
routes.php + P10's patch + P4's patch + P5's patch + this package's own patch, in that sequence). Not
authorized for deployment — depends on P5, which depends on P4, which remains deferred (paid-invoice policy
unresolved); preparation only.

**Recovery asymmetry (verified):** once a released order has a re-planned plan, going back to **baseline** code (below P3) leaves that plan stuck — baseline refuses to dispatch it ("out for delivery … only PACKED orders"), changes nothing, and displays the full ordered quantity (30) instead of the remaining (12). Roll back forward-only: remove the route (P6 off) but keep P3 code.
**Real-transaction QA (owner, a genuine reschedule only):** e.g. the real order with a `RESCHEDULE_REQUESTED` failure; verify stock is consumed exactly once overall and the order reaches DELIVERED on trip 2. No synthetic release.

## Steps
1. Verify baseline = the previous package's end state; back up `src/routes.php`. 2. Apply the package `routes.php`; `php -l`. 3. Read-only: unauthenticated `POST …` → **401** (was 404); the other unreleased routes unchanged. 4. No frontend deploy needed. 5. Owner QA.

**2026-09-25 wording clarification — same as P4's/P5's manifests.** Step 3 only proves the route exists
(404 → 401 for an unauthenticated caller); it never means unauthenticated access becomes allowed. A
wrong-role authenticated caller must still get 403, unchanged by this deployment. Step 5 (a real release +
second dispatch) is a separate, owner-initiated action on a genuine reschedule — never performed just to
obtain a 200, especially given P6's own irreversibility once a real re-plan exists.

## Verification — kept separate
* **Local (done, PHP 8.2 + MariaDB):** the feature's own suites + chained acceptance suite; package routes.php loaded by the real autoloader enables exactly `releaseForReplan` (and the earlier ones); frontend gate matrix in real Chromium (mocked API).
* **Production read-only:** 401 on the route; capability visible only to an authenticated read (owner).
* **Authenticated / real-transaction:** owner only, genuine business events only.

## 2026-09-25 status — P4/P5/P6 local work resumed and completed; still not deployed

**Baseline reconfirmed live (read-only SSH), byte-for-byte** — identical to P4's/P5's own 2026-09-25 status
notes: `routes.php` `e6718b3e72a066c…` (0 matches, P6 still fully deferred); `public_html/index.html`
`43ab2af22f53b317…` is P10's capability-aware frontend, confirmed still live, not 7G4.

**Local verification this session:** shares the 37-file/635-check sweep recorded in P4's manifest —
`test_vehicle_plan_release.php`, `test_vehicle_plan_release_auth.php`,
`test_vehicle_plan_release_ordering_consistency.php` (same-second release-chain determinism, cross-surface),
`test_vehicle_plan_replan_add.php`, `test_vehicle_plan_replan_dispatch.php`,
`test_vehicle_plan_replan_planned.php`, `test_vehicle_plan_replan_reconsumption.php` (mixed FIRST_TIME +
REPLAN dispatch: combined pre-validation, separate mutation, atomic rollback on insufficient stock),
`test_vehicle_plan_replan_release_state.php` — all 0 failures. Confirmed: only the actually-eligible
remaining (unclosed, unreturned-pending) quantity is releasable; a released order cannot be re-added to the
same plan or carry a second active membership; a second trip's dispatch consumes stock only for the
re-planned quantity (never re-deducting what trip 1 already delivered); duplicate dispatch/duplicate invoice
is prevented by the same idempotency/guard machinery already covering trip 1. The full authorized sequence —
partial delivery → return (where applicable) → close remaining → release for replan → second dispatch →
final delivery — was run end-to-end via `test_acceptance_end_to_end.php` S3, real services, real HTTP router.

**Still not authorized for deployment**: depends on P5, which depends on P4. The paid-invoice policy that
previously blocked P4 was **decided 2026-09-25** (minimal in-system refund register, implemented as
`P11_refund_register`), so the remaining gate is the owner's explicit go/no-go on the
`P11 -> P4 -> P5 -> P6` sequence. The recovery asymmetry below is unchanged and remains the sharpest
operational risk in this whole sequence — read it before any real production use.

## Rollback — three questions (evidence: `RECOVERY_MATRIX.md`)
* **Disable future access:** restore the backed-up `routes.php` → route 404 and the capability turns off in
  the same step. **2026-09-25 reconfirmed**: the live frontend is the capability-aware P10 candidate (not
  7G4), so this claim now holds without qualification — see the status note above for the historical caveat
  this replaces.
* **Restore compatible code:** the code is P3's; see the P3 manifest for going below P3 (and, for P6, the asymmetry above).
* **Business data already written:** **not undone by any rollback.** Closures / returns (stock) / releases are permanent facts by design (no reverse route); correcting one is a reviewed, scoped DB fix from a scratch restore — `docs/OPERATIONS.md`. Guarded schema rollbacks refuse while such rows exist. Risk: low for the route; the consequence of the first real use is permanent, so QA it with a genuine event only.
