# Staged rollout — what each package can and cannot undo (2026-09-22)

Nothing here was deployed. Evidence = differential rehearsals on a **restore of a real production backup** (2026-09-20 21:30, deleted afterwards) in
MariaDB 11.8.9 with PHP 8.2.33: `baseline` = the production `src/` tree, `final` = production + P1 + P3 + P4–P6 routes; scripts in
`rehearsal/staged_rollout/`. "Harmless" is not used anywhere below unless a test shows it.

Three questions per package, answered separately, because they have different answers:
**A. Disable future access** (stop new use)  ·  **B. Restore compatible code** (go back to the previous files)  ·  **C. Business data already written** (what stays behind, and what it means).

## Summary

| Pkg | A. Disable future access | B. Restore previous code | C. Data already written | Reversibility |
|---|---|---|---|---|
| P1 | delete 2 routes / restore `index.html` | yes, tested paths | tenant row values stay (audit trail has from/to); **reprints keep showing them** | code: full · data: manual scoped update |
| P2 | nothing uses the objects yet | guarded rollbacks (M1–M5) | none at P2 alone; **after P3 has run once, the M1 rollback is refused** | one-way once used |
| P3 | none needed (no new route) | yes — verified for plan paths | snapshot rows in `vehicle_plan_order_items` (ignored by old code) | code: full · schema: one-way after first plan |
| P4 | restore `routes.php` | yes | closure rows are permanent (no reverse route); **first closure makes real credit notes issuable** | data: no undo |
| P5 | restore `routes.php` | yes | stock +N and `REJECTED_RETURN` movements are permanent | data: no undo; **needs M5 first** |
| P6 | restore `routes.php` | **only forward-safe**: baseline code cannot dispatch a released order | release state + re-planned plans | data: no undo; plan may be stuck under baseline code |
| P7 | remove cron entries | n/a | backup files, optional tracking table | full |
| P8 | restore `RetailerController.php`/`DashboardController.php` | n/a (independent files) | none — computed fresh, never stored | full |
| P9 | before any snapshot rows exist: guarded rollback refuses if any exist, so this state is always trivially reversible | **before any snapshot rows exist:** yes, restore P1's/P3's own prior copies of the 2/1 files P9 supersedes. **After real snapshot rows exist: NOT a safe restore** — see below | `document_seller_snapshots` rows (incl. embedded `logo_data_uri`) are the only record of what an issued document actually showed; **must be preserved, never dropped, once any exist** | code: full only before first snapshot · data: one-way after |
| P10 | restore from a deployment-time PRE-P10 backup of the controller/routes.php/frontend (never from another package's own copy) | yes — but only after the complete current file set is classified against BOTH a PRE-P10 and an EXPECTED POST-P10 manifest: matches POST-P10 → restore; matches PRE-P10 already → report already-complete, no action; matches neither → stop, report differences | none — every figure computed fresh on every request; nothing stored | data: full · code: valid only against its own deployment-time manifests, not evergreen |
| P11 | kill switch: `routes.php.KILL_SWITCH_disable_refund_mutations.diff` (refund routes 404, actions hidden, all figures/limits stay refund-aware) | full restore ONLY while `refunds` is empty; once any refund exists, refund-unaware code must not be restored — fix forward | `refunds` rows + `audit_logs` = money that left the business: never deleted/edited, table never dropped once non-empty | code: full while empty · after first refund: forward-only + kill switch |

## Findings this rehearsal added (fixed or escalated)

1. **DEFECT FOUND AND FIXED LOCALLY — production's `stock_movements.type` ENUM rejects two values the new code writes.** Production:
   `ENUM('PURCHASE','SALE','RETURN','ADJUSTMENT','DAMAGE')`; code writes `REJECTED_RETURN` (P5 restock) and `RETURN_REDISPATCH` (P6 re-dispatch).
   The first real return on production would have failed with `Data truncated for column 'type'` and rolled back. The 1206-assertion suite could not see it
   because its test schemas declare the column `VARCHAR(20)`. Correction: **M5** `2026_09_22_stock_movement_types.sql` (append two enum values, idempotent,
   0.1 s, 1341 rows + checksum identical before/after on the real-data restore) with a guarded rollback (refuses once rows use the new values), and
   `test_stock_movement_types.php` (8 checks) which fails if the code ever writes a type the production enum cannot hold. Column-type comparison of every
   table against the test schema found no other write-relevant difference (notification types and order statuses written by the code are all in
   production's enums).
2. **FIXED LOCALLY (2026-09-22, owner-authorized) — cancelling a partly delivered order over-restored stock.** A partly
   delivered order stays `OUT_FOR_DELIVERY`, which the status machine lets an admin cancel; `restoreStock()` returns the
   **full ordered quantity**. Rehearsal (ordered 30, delivered 18, rejected 12): baseline cancel → stock +30 (18 too many);
   with a P5 RESTOCK of 12 first → +12 then +30 = **+42 vs a true +12**; after a P4 closure the same over-restore happens
   (50 restored, 30 delivered). **Correction to the earlier finding text:** this is not reachable on production *today* —
   `delivery_event_items` can only ever hold a row once P3's quantity-aware delivery path is live (confirmed: 0 rows on
   production, and the currently-deployed `DriverPortalService` has no code path that writes one), and
   `delivery_rejection_returns` (M4) does not exist on production until P2 is applied. It first becomes reachable the
   moment P3 goes live — which is also the earliest point the fix needs to be live, and P3 already requires P2 applied,
   so the table the fix depends on is guaranteed to exist by then. Fixed with a guarded, backend-only addition to
   `OrderService::transition()` (owner-authorized to touch this protected file for this narrow change only), now shipped
   as part of P3 (`Domain/OrderService.php` is P3's 10th replaced file). Refuses cancellation whenever the order has any
   delivered quantity, an unreversed return record, or an unreversed closure record — the identical `reversed_at IS NULL`
   convention the pre-existing payment-reversal check already uses — with a message naming the two supported workflows
   (Close remaining quantity / Receive return). 10/10 deterministic tests + 3/3 real-concurrency tests (two separate OS
   processes/HTTP, both orderings, plus a duplicate-cancel race) — see P3's manifest for the full account. Balance still
   stays 954 for a cancelled order regardless (see `RETAILER_BALANCE_FINDING.md` — separate, unresolved, out of this
   guard's scope: it only prevents the STOCK double-count, never redefines the balance/credit semantics).

## P1 — Company settings (+ document rendering + frontend F1)
**2026-09-23: read this section's B/C answers as "if P9 is not deployed." If P9 IS deployed, see P9's own
section below instead — its answers supersede this one** (the historical-document decision is now settled:
Option B, implemented in P9 — see `HISTORICAL_DOCUMENT_OPTIONS.md` and `P9_document_history/MANIFEST.md`).
* **A. Disable:** delete `CompanyController.php` + restore `routes.php` (route 404) and restore `index.html.bak_before_p1_<ts>` (old assets stay). Documents keep working.
* **B. Restore code:** restore backed-up `DocumentBuilder.php` and delete `Support/CompanyLogo.php`. Tested: the P1 builder with **empty** settings renders the same body as
  production's builder (only the header layout is additive). Rolling the builder back removes the logo and the "Legal name:" line from PDFs; the name, GSTIN and address
  lines are printed by the baseline builder too.
* **C. Data:** saved values stay in `tenants`. **Going back in code does not change what a reprint shows** — the baseline builder also reads `tenants` live, so an old invoice
  reprinted after rollback still shows the new GSTIN/address. Reverting a value = manual scoped update using `audit_logs` (`entity_type='company'`, from/to).
  PDFs already downloaded/emailed by customers cannot be recalled. Reprint semantics: **decided and implemented, see P9 below** (was: `HISTORICAL_DOCUMENT_OPTIONS.md`, owner decision pending).
* **State code:** changing it affects only **new** orders (verified earlier); existing orders/invoices keep frozen tax fields; changing it back does not re-tax anything.

## P2 — Schema M1–M5
* **A. Disable:** not applicable — nothing reads these objects until P3.
* **B. Restore:** `database/rollbacks/` in reverse order (M5 → M1). Each is **guarded**: it refuses (SIGNAL 45000) when the objects hold data (M1 snapshot rows, M2 released memberships, M3 multi-item closures, M4 returns/re-consumptions, M5 rows of the new types). Tested: refuse-while-rows-exist, succeed-once-empty, idempotent.
* **C. Data:** none is written by P2 itself. **2026-09-24 correction**: this line previously said a crash
  between M2's DROP and re-ADD of `chk_vpo_active_assignment` "leaves the constraint missing (rollback/re-run
  restores it)" — found wrong (production preflight, 2026-09-24, before M2 was ever applied to production):
  the original migration's single column-existence guard meant a naive re-run after such a crash would
  silently skip re-adding the constraint, not restore it. That M2 was refused at precheck and never applied.
  A repaired M2 (`P2_schema_foundation/MANIFEST.md`'s own "M2 repair history" section, new sha256
  `3333b7a2761f…`) replaces the DROP+ADD with one atomic `ALTER TABLE` statement (verified on MariaDB 11.8.9
  that a failure rolls back both together) and gives every object M2 touches its own independent,
  idempotent, re-verified guard — a re-run after any interruption now converges to the correct schema or
  stops with a precise error, never a silent gap. Run in a quiet window after the precheck (0 violating rows
  of 25) regardless.
  **2026-09-24 correction, M3.** A separate, proactive local repair-and-verify pass (before M3 was ever
  attempted against production) found M3's own original guard behaves differently from M2's: its interrupted
  re-run fails LOUDLY (MariaDB error 1091, "Can't DROP INDEX ... check that it exists") rather than silently
  succeeding — a materially safer, but not self-healing, failure — and it never validated that a pre-existing
  `uq_pdc_idempotency` was actually the recognized original form before dropping it. More importantly, M3's
  own **rollback script** (`rollback_2026_09_17_partial_delivery_closures_composite_idempotency.sql`) turned
  out to have the SAME silent-false-success defect class as M2's original forward migration: its guard reads
  "already rolled back" both when genuinely already rolled back and when the index is entirely absent
  mid-interruption, so the latter case silently reports success while leaving zero idempotency constraint.
  Both the forward migration (new sha256 `6e503f1f4eeb…`, original `f17d36e8e622…` preserved) and the
  rollback (new sha256 `501ccd27b803…`, original `95814a89335f…` preserved) are repaired with the same
  per-object-state classification and combined-atomic-statement technique established for M2 — see
  `P2_schema_foundation/MANIFEST.md`'s "M3 repair history" and "M3 repair — local verification evidence"
  sections for the full account. Neither is yet applied to production.
* **Once P3 is live and a plan has been created, M1 cannot be rolled back** (rows exist). That is by design; recovery then is restore-into-scratch + reviewed scoped fix (`docs/OPERATIONS.md`).

## P3 — Backend convergence (no new route) — the intermediate state
Evidence (real-data restore, identical scenario on baseline vs P3 code; scripts `flow.php`, `read_endpoint.php`, `rollback_compat.php`):
* **Business state identical:** 112 normalised facts (orders, statuses, stock, movements, invoices, balances, delivery events, plan states) — differences: only **+6 `vehicle_plan_order_items` rows** (the snapshots). Nothing else.
* **API: additive only** across 36 endpoints (plan list/detail, eligible orders, driver list/detail, reconciliation, summary report): new keys only, **no key removed**, no value changed on existing keys. New capability keys all `false`.
* **In-flight production trips:** the 47 real driver items on the 6 dispatched plans carry values identical to the 7G4 frontend's fallback computation, so drivers see the same quantities before and after.
* **Not a no-op — be precise:** P3 changes the delivery/dispatch **services** (9 replaced files) even though no route is added: the driver delivery path now enforces a per-trip cap, plan creation writes snapshot rows, and responses gain fields. For ordinary first-time trips these are numerically identical (tested); for anything else the tested suites cover it (61 files, 1206 assertions, 0 failures on the production stack).
* **A. Disable:** no new access exists to disable. Frontend is unchanged by P3 (P1's gates must already be live).
* **B. Restore code:** tested (`rollback_compat.php`): after P3 code created a plan (5 snapshot rows), **baseline code** read it, removed an order, cancelled, re-planned the same order, planned→packed→dispatched, the driver delivered, the plan completed — every step OK; P3 code then read both plans and created/dispatched/delivered another plan (3 snapshot rows) — OK; the order ended DELIVERED with exactly one invoice and delivered == ordered.
* **C. Data:** snapshot rows remain and are ignored by baseline code. Every new-table FK is `RESTRICT` and baseline never hard-deletes their parents (checked), so leftovers do not block baseline operation. **Limitation:** a manual bulk hard-delete of plans/orders would be blocked by those FKs — not something the application does.

## P4 — Enable closure (`POST …/close-remaining`)
* **A. Disable:** restore `routes.php` → route 404 and the capability turns off in the same file, so the UI hides the button. Tested: capability registry enables only on the route line (CAP-1..4, CAP-A..F).
* **B. Restore code:** P3 stays. If P3 is also rolled back, baseline reads a database that contains closure rows without error (post-flow read comparison: 0 exceptions; baseline shows no closure detail — keys absent, none wrong).
* **C. Data:** a closure is permanent — there is **no reversal route** (the table has reversal columns for a future one). It writes only `partial_delivery_closures` + `audit_logs` (verified: no stock/invoice/payment change; order stays `OUT_FOR_DELIVERY`).
  **Effect to plan for:** the first closure makes credit-note issuance possible, and 7G2 issuance is already live. A credit note is a financial document and is not undone by a route rollback. `BUSINESS_DECISION_credit_note_and_payment.md` (credit note on an already-paid invoice) must be settled **before the first real closure is credited**.
  **Cancel hazard fixed** (finding 2 — the guard shipped in P3 already covers orders reaching P4/P5's states).

## P5 — Enable returns (`POST …/returns`) — needs M5
* **A. Disable:** restore `routes.php` (route 404, capability off).
* **B. Restore code:** P3 code stays; baseline code reading post-return data: no error (post-flow read comparison), returns simply not shown.
* **C. Data:** RESTOCK adds stock and a `REJECTED_RETURN` movement — **permanent; a route rollback does not reverse it**, and M5's rollback is refused while those rows exist. Idempotent (replay adds nothing — tested). **Blocked until:** M5 applied (finding 1) and the cancel guard decided (finding 2). Verified end-to-end on the restore: ordered 30 → delivered 18 → return RESTOCK 12 → stock +12 exactly once.

## P6 — Enable release-for-replan — needs P5
* **A. Disable:** restore `routes.php` (route 404). Already-released orders and re-planned PLANNED plans **stay**; P3 code (unchanged) can dispatch them, so removing only the route strands nothing.
* **B. Restore code — NOT symmetric:** verified on the restore: with P3+P5+P6 data present (released order, plan 2 PLANNED for the remaining 12), **baseline code refuses to dispatch it** ("out for delivery … Only PACKED orders can be dispatched"), changes nothing (fail-closed), and shows plan 2 with the full ordered quantity (30) instead of the remaining (12) — a display error. So rolling code back below P3 while a re-planned plan exists leaves that plan stuck until P3 is re-applied (cancelling it under baseline code was not tested → **unverified**).
* **C. Data:** release rows, snapshots, the `RETURN_REDISPATCH` movement (order_id NULL, reference = plan number by design) are permanent. Verified on the restore: ordered 30 → 18 delivered → return 12 → release → plan 2 → dispatch (stock −12) → delivered 12 → **DELIVERED, one invoice, stock 829 = 859 − 30, balance 1590 = 30 × 53**.

## P7 — Operations
* **A. Disable:** remove the cron entries. **B.** n/a (new scripts only; no app code). **C.** backups already written are inert files; `DROP TABLE schema_migrations` if created.
* Existing production backups vs new scripts: see `P7_operations/MANIFEST.md` ("Existing vs new") — the daily DB+POD backup already exists; nothing new is installed or scheduled by this repository until the owner does it.

## P8 — Retailer credit exposure (2026-09-22; needs P2+P3 transitively, independent only of P4/P5/P6)
* **Dependency correction:** P8 needs P3, and P3 itself needs P2 (P3's own manifest) — so P8 is **not**
  independently deployable before P2/P3, only before P4/P5/P6. An earlier draft of this document said P8
  needed "P3, not P2" — that omitted P3's own prerequisite; corrected here.
* **A. Disable future access:** restore the backed-up `RetailerController.php`/`DashboardController.php` → the `creditExposure`/`exposure` fields disappear from the API. **Verified, not assumed:** the frontend then behaves exactly as it does on a pre-P8 backend — `test/NewOrderPage.creditCheck.test.tsx` and `test/RetailerDashboard.creditHint.test.tsx` prove the New Order warning box stops rendering and the WHOLE "Credit available" card (value, progress bar, hint) shows an explicit "Not available yet" state — not NaN, not an invented figure, and (as of the 2026-09-22 correction) no fallback to the stale `outstanding`-derived `available`/`usedPercent` either.
* **B. Restore compatible code:** nothing else depends on these two controllers' new field; restoring them is independent of P3 (`RetailerExposure.php`/`OrderService.php`'s own gate can stay live with no reader of `creditExposure` left — harmless, since nothing else calls it).
* **C. Data already written:** none — `creditExposure`/`exposure` are computed fresh on every request from `RetailerExposure`, never stored. Rolling P8 back removes a read, not a write.
* **Frontend note:** P8's two page changes ship inside P1's own single dist build (a React app cannot be deployed as separate changed source files) — see P1's own recovery entry for the frontend rollback path; it is unaffected by whether P8's backend is live, by design (the presence-gated fields above).
* **Ordering hazard:** P8's backend must never be live while P3 is rolled back — `RetailerExposure.php` (P3-owned) would not exist for these controllers to call. Note for precision: `RetailerExposure.php`'s own queries (`retailers`, `orders`, `order_items`, `delivery_event_items`, `delivery_events`) do not directly touch any M1–M5 (P2) table — but it ships as one file among P3's whole tested set, which P2 must precede as a package regardless, so the dependency chain (P8 needs P3 needs P2) holds at the deployment level even though this one file's own queries would not, by themselves, require it. P8 has no such hazard toward P4/P5/P6: a different problem domain, entirely unread by them.

## P9 — Document history (2026-09-23/24; needs P1+P2+P3, independent of P4/P5/P6/P8)

**2026-09-24 correction.** The original version of this section said `CreditNoteService.php` and
`DocumentController.php` were "P9-owned outright" and pointed rollback at "P1's/P3's own prior copies" for
all five backend files P9 touches. Both are wrong: `CreditNoteService.php` and `DocumentController.php`
already exist in production, predating this entire P1–P10 sequence (confirmed 2026-09-24 by direct SSH
inspection — live `DocumentController.php` is 195 lines with a working `creditNote()` method already; live
`CreditNoteService.php` is 952 lines; both diff cleanly against P9's packaged copies with no unexpected
difference beyond P9's own intended additions). Neither P1 nor P3 nor any other package here ships either
file, so "P1's/P3's own prior copy" does not exist for them to restore from. See
`P9_document_history/MANIFEST.md`'s own Deployment/Rollback sections for the full corrected procedure; this
is the summary.

* **A. Disable future access — before any real snapshot exists:** delete `DocumentSellerSnapshot.php`
  (genuinely new, nothing to restore); restore each of `OrderService.php`, `DocumentBuilder.php`,
  `CompanyController.php`, `CreditNoteService.php`, `DocumentController.php` from **its own deployment-time
  backup** (the live file captured immediately before P9 replaced it — see the Deployment section in P9's
  own manifest) — never from another package's stored copy, and never deleted as if any of the five were
  new. The M6 table's own guarded rollback (`rollback_2026_09_23_document_seller_snapshots.sql`) refuses
  (SIGNAL 45000) if any row exists — so this path is only available in the narrow window before the backfill
  has ever run and before any document has been issued under this feature.
* **B. Restore compatible code — NOT the same answer before and after real snapshot rows exist.** Before:
  yes, restoring each file's own deployment-time backup is safe and complete (no snapshot exists for any
  document, so live-tenant rendering was already what every reprint showed). **After real snapshot rows
  exist: NOT a safe restore.** Restoring `DocumentBuilder.php`/`DocumentController.php` to their pre-P9 state
  removes the snapshot-first read path entirely — every invoice/credit-note reprint (old and new alike)
  would go back to rendering the LIVE tenant record. The moment anyone next saves company settings, that
  would silently change what an already-issued document shows on reprint — precisely the outcome this whole
  package exists to prevent, and the reason P1's own original manifest text flagged the risk in the first
  place (see P1's manifest, "Historical-document handling"). The only safe code change past this point is
  narrower: revert `CompanyController.php`'s cutover gate alone (stop refusing saves) while leaving
  `DocumentController.php`'s snapshot-first read path in place — existing snapshots keep protecting the
  documents they already cover; only the "refuse to save until every document is protected" guarantee is
  lost. This has not been separately rehearsed (no production snapshot rows exist to rehearse against) and
  needs its own review before use, not a reflexive "restore the old file(s)."
* **C. Data already written:** `document_seller_snapshots` rows — including each row's own `logo_data_uri` (the embedded, already-rendered logo bytes, not a path) — are the **only** record of what an issued document actually showed once the corresponding upload could have since been replaced or the settings changed. They require no separate backup (nothing external is referenced) but must never be dropped, truncated, or bulk-deleted once written. `LEGACY_BASELINE_CAPTURED` rows are additionally the only record that a document's seller details were ever preserved at all (as an honest capture-time baseline, not verified issuance-time history — the row's own `note` and `captured_at` say so).
* **Cutover safety, rehearsed (see `P9_document_history/MANIFEST.md` for the full sequence):** `CompanyController::update()`'s gate is a **live count** (`DocumentSellerSnapshot::gapCounts()`) against real `invoices`/`credit_notes`/`document_seller_snapshots` data, not a one-time flag set at deploy time — it stays correct even if the writer code, the gate, and the backfill script are deployed slightly out of order, or if the backfill is interrupted and re-run later. A real concurrent race (a live invoice dispatch racing a company-settings save, same tenant) was rehearsed with two genuinely separate OS processes (`test_document_history.php` check 5): `SELECT ... FOR UPDATE` on the `tenants` row, taken by both the snapshot writer and the settings-save gate, serializes the two — a snapshot is never a hybrid of old and new company fields.
* **Ordering hazard:** P9's backend must never be live while P1 or P3 is rolled back below the version P9 was built against — `DocumentBuilder.php`'s `logo_data_uri` handling and `CompanyController.php`'s gate (P1-superseding), and `OrderService::raiseInvoice()`'s snapshot call (P3-superseding), would not exist. P9 has no such hazard toward P4/P5/P6/P8 — a different problem domain, entirely unread by them, and unread by P9 in turn.

## P10 — VPS Client Report (2026-09-23/24; needs P2+P3, must be deployed LAST — after P1/P4/P5/P6/P9)

> **⚠ 2026-09-25 — current `VehiclePlanSummaryController.php` recovery point.** Live = `86d40235…` (export
> fixes, 2026-09-24T21:05:35Z). Its rollback target is
> `~/sadms_release_backups/pre_export_fix_20260924_210218Z/VehiclePlanSummaryController.php.bak_before_export_fix_20260924_210218Z`
> (`c7729b92…`); drift-checked procedure in `DEPLOYMENT_LOG.md` ("MAIN EXPORT 'ORDER DETAILS' FIXES"). Restoring
> the older P10 backup (`c019b771…`) or P10's packaged file would also undo the 2026-09-24 layout change — only do
> that deliberately. The P10 procedure below is historical.

**2026-09-24 correction.** The original version of this section treated P10 as trivially reversible by
restoring P3's own packaged controller and deleting two route lines, on the reasoning that P10 is
"read-only" (true of its *data effect*, not of its *deployment footprint*). That reasoning is wrong for a
rollback procedure: P10 deploys three real runtime artifacts — a backend controller, a `routes.php` patch,
and a full frontend build — and by the time P10 is live, `routes.php` already carries P1's, and possibly
P4's/P5's/P6's, own cumulative additions; "P3's packaged copy" of the controller is a snapshot from BEFORE
this report existed and is not verified to equal the actual file live on the server the moment before P10
deploys (a hotfix or an out-of-band edit between P3's deploy and P10's would make them differ silently). No
DB rollback is needed — P10 introduces no migration — but the CODE/frontend rollback needs the same rigor
as any other package's.

**2026-09-24, second pass: two manifests, not one.** A single "current vs. backup" comparison cannot tell
"rollback already done" (current equals the backup) apart from "unexpected drift" (current equals neither
the backup nor what P10 was supposed to produce) — both simply "don't match." This procedure compares the
current state against TWO reference manifests and classifies before acting.

**PRE-P10 manifest (prepared now; NOT yet performed — nothing here is deployed).** Immediately before
deploying P10, once P1, P2, P3, P4, P5, P6, P7, P8 and P9 are confirmed live, capture the actual live state
of exactly what P10 is about to replace or patch — nothing inferred from any package's own `files/`:
1. `src/Http/Controllers/VehiclePlanSummaryController.php` → copy to
   `VehiclePlanSummaryController.php.bak_before_p10_<ts>`; record its sha256.
2. `src/routes.php` (the live, cumulative file at that moment) → copy to
   `routes.php.bak_before_p10_<ts>`; record its sha256.
3. The complete live frontend asset directory plus the live `index.html` (every file the live `index.html`
   actually references, not `index.html` alone) → copy to a timestamped directory
   `frontend_before_p10_<ts>/`; record a sha256 manifest of every file in it — matching the discipline
   `SADMS Vite deploy rules` already requires for every other frontend package here.
4. P10 introduces no other server-side runtime file beyond these three (confirmed against its own
   `SHA256SUMS`/`DIST_MANIFEST.sha256` — nothing else is in its deployable payload).
5. **Verify backup integrity immediately**: re-hash the three backup copies just made and confirm they equal
   what step 1–3 just recorded. A backup that fails this check must not be relied on later.

**EXPECTED POST-P10 manifest — compute right after taking the PRE-P10 backup, before touching any live
file.** This is what P10 is supposed to produce, not an assumption: controller = P10's own
`files/…/VehiclePlanSummaryController.php` (already in `P10_vps_client_report/SHA256SUMS`); `routes.php` =
`patches/routes.additions.patch` applied to a COPY of the PRE-P10 routes.php backup just taken (hash the
result — this reflects the real cumulative file THIS deployment will produce, never assumed in advance);
frontend = P10's own `frontend/DIST_MANIFEST.sha256` (already recorded). Record all three before proceeding
with the actual deploy.

**Before restoring anything, check the complete affected file set as one unit, against both manifests.**
1. Hash the CURRENTLY deployed controller, `routes.php`, and the full frontend asset set — all three,
   completely, before deciding anything about any one of them.
2. Classify the complete set:
   * **Everything matches EXPECTED POST-P10** → normal state, P10 deployed and unchanged since. Proceed to
     restore (below).
   * **Everything matches PRE-P10** → **rollback is already complete** (or P10 never actually took effect).
     Report this; take no restore action.
   * **Anything else** (some files match POST-P10, some match PRE-P10, or any file matches neither
     manifest) → mixed or unexpected state. **Stop. Restore nothing. Report exactly which file(s) are
     unexpected and how they differ from both manifests**, for manual review — a blind restore here could
     discard a legitimate later change (a genuine hotfix, or a package deployed after P10 that also touches
     one of these three files).
3. **Restore, only after a full "everything matches EXPECTED POST-P10" determination:** restore the verified
   PRE-P10 backup — controller, `routes.php`, and the complete frontend asset directory + `index.html`
   together (atomic swap for the frontend, matching every other frontend rollback here).
4. **After restoration:** re-hash the restored controller, `routes.php`, and frontend asset set and verify
   they match the PRE-P10 manifest exactly. For the frontend, additionally verify every asset the restored
   `index.html` references returns 200 before considering the rollback complete.
5. This procedure is valid only against the specific PRE-P10/EXPECTED POST-P10 manifests produced at THIS
   deployment. It is **not evergreen** — invoking it later requires the same three-way check against
   whatever is live then, not an assumption carried forward from this document.

* **C. Data already written:** none. Every value in the report — product columns, quantities, invoice
  numbers, BILL AMT. — is computed fresh from `vehicle_plan_orders`, `vehicle_plan_order_items` (P2/P3),
  `orders`, `invoices`, and `products` on every request; nothing is written to any table by either new route.
  CASH/ONLINE/BALANCE/TOTAL/REMARK are reserved for handwritten entry off-system and are never populated or
  read by this package. No database rollback step is needed for P10 itself.
* **P9 and every earlier package are untouched by this procedure** — the backup and restore target only the
  three files P10 itself deployed, at their P10-deploy-time state. `document_seller_snapshots`,
  `DocumentBuilder.php`, `CompanyController.php`, P9's own frontend content, and every other package's own
  data and code are never read or written by this rollback.
* **Ordering hazard — the reverse of P9's:** P9 and P8 each have a hazard if deployed too early relative to
  P3; P10 has a hazard if deployed too LATE relative to nothing on the read side, but a hazard on the WRITE
  side of `routes.php`/frontend: any of P1/P4/P5/P6 (full `routes.php`) or P1/P9 (full frontend `dist`)
  deployed AFTER P10 would silently discard P10's two routes or its UI, with no error at deploy time — the
  routes would simply stop existing and the button/section would vanish from the next full-build frontend.
  This is why P10 is placed last in the recommended sequence rather than patched into every earlier
  package's own `routes.php`/frontend copy.


## P11 — Refund register + collectible-amount rule (rev. 3, 2026-09-26; needs P2+P3+P8+P9+P10; before P4)

> **DEPLOYED 2026-09-26T16:04:33Z.** Backup/kit: `~/sadms_release_backups/pre_p11_20260926_151128Z/` (incl.
> `recovery/`). Before ANY recovery run the read-only Step 0 in `P11_refund_register/MANIFEST.md`: a full code
> rollback is compatible only when no refund, no post-P11 credit note and no post-P11 payment/reversal exists
> (payments on the 32 round-off orders need review). Never restore the DB dump once later writes exist.

* **Deploy:** M7 → PHP (new, then replaced) → `routes.php` → frontend. M7 must precede the PHP: the Orders list,
  payments card, retailer list/dashboard, credit check and Payment Summary all read `refunds`.
* **Recovery while `refunds` is empty:** full restore of the 7 backed-up PHP files, `routes.php`, `public_html`;
  then (optional) drop M7.
* **Recovery once any refund exists:** (1) kill switch — apply
  `P11_refund_register/patches/routes.php.KILL_SWITCH_disable_refund_mutations.diff` (works on P11 alone and after
  P4–P6; reverses cleanly): refund writes stop; refund table, audit history, refund-aware balances, payment limit
  and credit-limit check all stay. (2) fix forward with a refund-aware corrected file. SADMS has no application
  maintenance mode; a full write stop needs a separately approved web-server-level block. Never restore pre-P11
  financial code or the pre-P11 frontend, never drop `refunds`, never edit/delete refund rows.
* Nothing here can detect a real payout made twice outside SADMS.
