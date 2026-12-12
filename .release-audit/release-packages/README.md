# SADMS release packages — 2026-09-21 (updated 2026-09-23)

Ten separately reviewable production packages. **Nothing here has been deployed.** Each package has `MANIFEST.md` (inventory with hashes, dependencies, prechecks, steps, verification, rollback, owner inputs), `files/` (exact tested files, server layout), `patches/` (unified diffs against the production baseline, or against whichever package first shipped a given file — P8, P9 and P10 all do this, see their own manifests) and `SHA256SUMS`.

**2026-12-12 — `TALLY_SYNC_AGENT_2026-11-21`** (Tally sync agent: 13 backend files, 1 additive migration, the `/tally-sync` screen, and the office PC's zip with its own Node.js) — **packaged and rehearsed on the production versions (PHP 8.2.33, MariaDB 11.8.9), NOT deployed; deployment not authorised.** Its `README.md` has the procedure, and `RELEASE_STATUS.md` lists what is pending.

**2026-09-28 — Final completion assessment:** `FINAL_COMPLETION_ASSESSMENT_2026-09-28.md` (internal) — verdict **NOT READY** (52 approved requirements: 39 verified, 6 partial, 0 missing, 7 unverified). **`P16_order_create_role_gate`** (driver could place orders) **DEPLOYED 2026-09-28T08:15:57Z**, verified read-only. Production-only `bin/finalize-attendance.php`, `bin/ensure-targets.php`, `public_html/index.php` synced into the repository.

**2026-09-28 — `P15_backup_setup`:** encrypted off-server copies (rclone crypt → owner Google Drive), result-based health check + independent monitor, gated verified-only retention, workstation restore test — **prepared and tested locally (40/40 + 7/7), NOT installed**; waits for 4 owner answers (`P15_backup_setup/SETUP_CHECKLIST.md`). Handoff corrected (payment-status rule incl. reversals/refunds, driver-button eligibility, no opening-balance write — `opening_balance` is read by no calculation). Internal documents: do not publish.

**2026-09-27 — Final acceptance handoff:** `OWNER_QA_AND_HANDOFF_2026-09-27.md` consolidated (role-grouped read-only checklist incl. P13 phone + P14 history checks; acceptance table; company details and seven-balance decisions). `BACKUP_PLAN_2026-09-27.md`: read-only backup inspection + one recommended setup (encrypted Google Drive copies via rclone, alerts, retention, monthly restore drill) — **plan only, nothing installed**. Application **not yet accepted** (owner checks pending).

**2026-09-27 — `P14_delivery_event_order`** (same-millisecond delivery-attempt ordering defect: per-order attempt number + additive M9) **DEPLOYED 2026-09-27** (M9 17:08:15Z, ledger 27; PHP 17:09:20Z); verified read-only; owner QA pending. Separately, `TESTONLY_godown_fixture_2026-09-27/` fixed godown check 35 (test data only, no release).

**2026-09-27 — `P13_mobile_order_detail`** (frontend-only Order Detail mobile-width fix) **DEPLOYED 2026-09-27T09:11:57Z** (index b84fd560…); owner phone QA pending.

## Order and dependencies
```
P1  Company settings + frontend F1  ── (F1 gates must precede P3; the SAME frontend build now also carries P8's/P9's UI)
P2  Schema foundation (M1..M5, DB only)
P3  Backend convergence (dormant; needs P1 frontend live + P2) — also ships the cancellation guard and RetailerExposure
P4  Enable 7E4 closure      needs P1,P2,P3
P5  Enable 7F2 returns      needs P1,P2,P3   (after P4 recommended)
P6  Enable re-planning      needs P1,P2,P3 and P5
P7  Operations              independent — can go any time, sensible right after P1
P8  Retailer credit exposure  needs P1 frontend live + P3 (and therefore, TRANSITIVELY, P2 — P3 itself needs P2; P8 is
                             NOT independently deployable before P2/P3). Independent only of P4/P5/P6 (a different
                             problem domain — nothing in P8 reads anything P4/P5/P6 add).
P9  Document history (Option B)  needs P1, P2, AND P3 live (schema M6 + supersedes one file each from P1's and P3's
                             own already-packaged copies — see P9's own manifest for exactly which, and why
                             deploying P9 before P1/P3 would overwrite files that do not yet exist on the server).
                             Independent of P4/P5/P6/P8 (a different problem domain; touches no file any of them own).
P10 VPS Client Report        needs P2+P3 (VehiclePlanSnapshotReadService + vehicle_plan_order_items, neither on
                             production today) AND must be deployed LAST — after every package that ships a full
                             `routes.php` (P1/P4/P5/P6) or a full frontend build (P1/P9), since a whole-file/whole-
                             build deploy of any of those after P10 would silently drop its two routes or its UI.
                             Supersedes P3's own copy of VehiclePlanSummaryController.php.
                             ⚠ 2026-09-25: P3 and P10 are both LIVE and their packaged controller copies are now
                             OBSOLETE — the live/shared controller is 86d40235… (see INTEGRATED_SOURCE_BASELINE.md).
                             Never redeploy either package's VehiclePlanSummaryController.php. Independent of P4/P5/P6/P8/P9
                             otherwise (a different problem domain; touches no file any of them own except the shared
                             routes.php/frontend build, handled by going last).
P11 Refund register + collectible-amount rule   needs P2,P3,P8,P9,P10 live (all are) and MUST precede P4.
                             M7 (`refunds`) MUST be applied before any P11 PHP file. Supersedes live
                             CreditNoteService (P9), Capabilities + RetailerExposure (P3) and the unpackaged live
                             PaymentService, PaymentReportController and OrderController; full frontend build =
                             live 2026-09-24 build + P11 source only. Once a refund exists, recovery is the kill
                             switch + fix-forward, never a refund-unaware rollback. See P11's MANIFEST (rev. 3).
```
**2026-09-26 — P11 DEPLOYED (16:04:33Z).** **P12 DEPLOYED 2026-09-26 (index.html 19:22:36Z, server UTC)** — settlement-status consistency. **P4 DEPLOYED 2026-09-26T19:59:20Z** (routes 68185568…). **P5 DEPLOYED 2026-09-26T20:16:50Z** (routes 6086c3ec…). **P6 DEPLOYED 2026-09-26T20:33:09Z** (routes c5aaa4d0… = tested integrated tree). The P11 → P4 → P5 → P6 sequence is complete. **Owner authenticated read-only QA pending for P4, P5 and P6.** Consolidated owner checklist + remaining work: `OWNER_QA_AND_HANDOFF_2026-09-27.md`. Previously noted task: (everything else listed below is already live — see
`DEPLOYMENT_LOG.md`). Each still needs its own explicit owner go/no-go; none is approved.

Original recommended sequence (historical): **P2 → P1 → P7 → P3 → P9 → P8 → P4 → P5 → P6 → P10** (P9 and P8 both need P2+P3 like every
package from here on, so neither can move earlier than P3; P9 is placed immediately after P3 because its own
migration and writer code must be live, and the one-time backfill must have run, before the very first real
company-settings save — see P9's own "why it cannot leave a gap" section; P8 has no such ordering pressure and is
placed right after only for grouping; P10 goes last because it is the only package with a hard dependency on being
deployed AFTER every routes.php/frontend-replacing package, not before), each deployed, verified in production, and
owner-QA'd before the next. Never bundle.

## Why this shape (the entanglement, resolved)
The tested backend is one coherent set (67 test files, 1295 assertions on local MySQL = production's stack once
also verified on PHP 8.2.33 + MariaDB 11.8.9 — P9's own `test_document_history.php` adds 14 of those, P10's own
`test_vehicle_plan_summary_client_report.php` adds 21 more). Deploying it piecemeal would need untested hybrid
files, and deploying it whole would have turned on three buttons whose routes did not exist (the 7G3 incident
class). Fix: an explicit **capability registry** — a capability is enabled on the exact `routes.php` line that
registers its route; the reconciliation API reports it; the frontend requires the capability AND the data (older
backends without a map behave as before). So P3 ships all the code dormant and P4/P5/P6 are each one route. P9
uses the analogous pattern for its own cutover: a **live, self-verifying gate**
(`DocumentSellerSnapshot::gapCounts()`) rather than a one-time flag — see P9's own manifest. P10 is read-only
(reports nothing new, stores nothing), so it needed no gate of its own — only correct placement in the sequence.

## Evidence classes (never mixed)
* **LOCAL:** unit/integration suites on local MySQL 9 / PHP 8.5; and — stronger — on **PHP 8.2.33 + MariaDB 11.8.9** (`sadms-php82` image + `mariadb:11.8`), the production stack.
* **ISOLATED REHEARSAL:** migrations + rollbacks on production's structure-only DDL, and on a restore of a real production backup (deleted afterwards).
* **MOCKED BROWSER:** real Chromium on the built app with only `/api/v1` answered locally.
* **PRODUCTION READ-ONLY:** hash/route/asset checks at deploy time.
* **AUTHENTICATED PRODUCTION / REAL TRANSACTION:** owner only, genuine business events only. **None has been performed for any of this work.**

## Status summary (2026-09-22) — where things actually stand right now

- [x] **Retailer-exposure corrections (post-payment excess + dashboard fallback): locally verified, not deployed.**
  Per-order-floored calculation (`RetailerExposure.php`), the credit-limit gate, both controllers, and both
  frontend pages — 17/17 + 4/4 + 6/6 focused tests, full backend suite (65 files) and frontend suite (67 files)
  green on both PHP stacks, Chromium checks green against the rebuilt final candidate. See `EVIDENCE.md`.
- [ ] **Seven unexplained `outstanding_amount` balances: investigated, unresolved — owner confirmation needed.**
  `SEVEN_BALANCE_RECONCILIATION.md` — none of the 7 were creatable by any application code path; **does not
  block P3/P8** (the fixed exposure calculation never reads that column). Nothing was corrected, written off,
  or added to any figure.
- [x] **Historical-document reprint semantics: decided (Option B, B1-style legacy preservation) and
  implemented — locally verified, not deployed.** `HISTORICAL_DOCUMENT_OPTIONS.md` records the decision;
  `P9_document_history/MANIFEST.md` is the full implementation record (migration, writers, cutover gate,
  one-time backfill, real PDF evidence, deployment sequence, rollback). An already-issued invoice or credit
  note now reprints with the seller details it was actually issued with, frozen at issuance — never today's
  settings. Supersedes P1's original Option-A framing (its own manifest text still describes Option A as
  "what this package implements," written before this decision; P9's manifest is the current, correct
  statement of behaviour once both are live).
- [ ] **Credit note issued against an already-paid invoice: pending owner decision.**
  `BUSINESS_DECISION_credit_note_and_payment.md` — unresolved, untouched by any work in this repository.
- [ ] **Off-host backup storage and failure alerts: not configured.** P7 ships the scripts
  (`backup_uploads.sh`, `restore_drill.sh`); the destination choice and the cron/alert wiring on the server are
  owner actions and have not been done (see P7's own manifest, section C, for the itemized remaining list).
- [ ] **Known event-ordering flake (`test_delivery6c.php` check 6, ~1/7 runs on the rehearsal stack): unresolved,
  disclosed, not fixed.** Pre-existing, unrelated to any work in this session; not hidden, not claimed fixed.
- [x] **Vehicle Plan Summary → Order Details → Client Report: implemented, integrated, locally verified, not
  deployed.** `P10_vps_client_report/MANIFEST.md` — dynamic product/unit columns, actual issued invoice
  numbers, split-order disclosure, blank collection fields, screen/print/Excel parity, existing Detailed
  Items and two-sheet export unchanged. Integrated into this shared tree from an isolated second-terminal
  branch, independently re-verified (not merely trusted) before and after integration.
- [ ] **All ten production packages (P1–P10): undeployed.** No production operations were performed during
  this session; current production state was not reverified. The recorded baseline (`src/` 67 files,
  `routes.php` sha `f3b5dbf8…`, live `index.html` = 7G4) is from the previous read-only verification, not
  this session — re-verify it fresh immediately before any real deploy.

## Owner acceptance checklist (the application is NOT complete until every line is ticked)
- [ ] P1 live; company details entered (real values) — **only after P9 is also live and its one-time backfill
  has run** (P9's cutover gate refuses the save otherwise); an invoice and a credit-note PDF show the correct
  seller block; banner cleared.
- [x] Decision recorded on invoice **reprint semantics** — Option B, implemented in P9 (was: pending).
- [ ] P9 live; the one-time backfill has run against production (`--actor=<owner's user id>`) and reports
  READY for every tenant; a real invoice's PDF is unchanged before/after a real company-settings save.
- [ ] Decision recorded on **credit note vs payment** (`BUSINESS_DECISION_credit_note_and_payment.md`).
- [ ] P7: hPanel cron confirmed (daily DB+POD, weekly uploads); failure e-mail confirmed; **off-host copy** destination chosen; a restore drill run on a workstation.
- [ ] P2 applied in a quiet window; reconciliation re-run shows all 23 migration files APPLIED (includes M5, found 2026-09-22 — without it the first P5 return fails).
- [ ] P3 live; driver dashboard/trip/Delivered form and Vehicle Plans/Create verified by the owner (no confirmation of a delivery just to test); after the first real plan, snapshot rows exist.
- [ ] P4 live; a **real** shortfall closed once: status CLOSED_WITH_SHORTFALL, no stock/payment/invoice change.
- [ ] A **real** credit note issued for it (after the decision): PDF, totals (Model C), payment summary correct.
- [ ] P5 live; a **real** return recorded: stock +N exactly once, pending decreases, replay adds nothing.
- [ ] P6 live; a **real** reschedule completed on a second trip: stock consumed once overall, order DELIVERED, invoice untouched.
- [ ] P8 live; a real retailer with a real credit limit and a real balance: the retailer's own dashboard "Credit available" and the New Order screen's "Credit remaining" agree with each other and with a manually reasoned figure; a genuinely fully-paid retailer can place a new order (the confirmed defect this closes).
- [ ] P10 live (last — after P1,P4,P5,P6,P9); a real vehicle plan's Client Report shows the correct dynamic
  product columns, real issued invoice numbers, correct split-order marking on a real split order, and the
  existing Detailed Items/two-sheet export are unchanged.
- [ ] Roles verified: SALES_EXECUTIVE / DRIVER / RETAILER cannot see or call the admin controls.
- [ ] Backend suite green when run **sequentially** (`scripts/run_backend_tests.sh`), frontend suite green, Chromium matrix green on the deployed build.
- [ ] Docs handed over (README, docs/ARCHITECTURE, OPERATIONS, DEPLOYMENT, MIGRATIONS ledger).
- [ ] Owner sign-off per role (admin, salesperson, driver).
