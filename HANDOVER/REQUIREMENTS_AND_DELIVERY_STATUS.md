# SADMS — Requirements and Delivery Status

**Version:** 1.4 · **Status date:** 2026-09-29 (updated after the P18 release-readiness review) · **Overall verdict: NOT READY for final handover acceptance** (blockers in §3)

[← Handover index](README_HANDOVER.md) · [Client manual](CLIENT_OPERATING_MANUAL.md) · [Technical guide](TECHNICAL_ARCHITECTURE_AND_MAINTENANCE.md) · [Evidence](EVIDENCE_REGISTER.md)

---

## 1. Where the requirements come from

**No original client requirements document or signed scope exists** in the project (re-checked in the 2026-09-28 assessment, E35 §1). The scope below is therefore reconstructed from these sources, and each row names its source:

| Code | Source | What it proves | Limits |
|---|---|---|---|
| **RM** | `ROADMAP.md` Phases 1–3 "Done" (E38) | The baseline that was built before detailed owner instructions were recorded | Written by the developer; not a client-signed document. Describes the earlier Node design; features were re-implemented in PHP |
| **OI** | Owner instructions 2026-08-27 → 2026-09-27, each feature with an "APPROVED…" instruction, as tabulated in the final completion assessment (E35) | The owner asked for or approved the feature | The conversation transcripts themselves are **not part of this package**; E35 is the developer's summary of them |
| **BD** | Recorded business decisions: round-off reversal (2026-09-04), historical documents (2026-09-22), refund register (2026-09-26), backup choices (2026-09-27/28) (E34, E35, E39) | The owner decided the rule | As above |
| **CV** | Client verification recorded in developer notes (e.g. "client-verified on phone", 2026-08-31, 2026-09-01) (E39) | The owner checked the screen after deployment | Only where stated; informal |
| **OA** | Owner-confirmed checks quoted in E35 ("OA") | Authenticated owner acceptance | **No OA exists for releases P1–P17** |

Work before 2026-08-27 has no transcripts: evidence there is ROADMAP, code and production data only.

**Status categories used below**

| Category | Meaning |
|---|---|
| **Deployed · in use** | Code live on production (byte-identical, E01-c) **and** production data or owner checks show it working |
| **Deployed · not yet used** | Code live; the business event has not happened yet, so it has never run on real data |
| **Partial** | Live, but a specific gap prevents full use |
| **Not implemented** | Requested but not built |
| **Future idea** | Discussed or listed as a possibility; not approved or promised |
| **Cannot verify** | Not enough evidence either way |

No item is "implemented locally but not deployed": as of 2026-09-29 all 83 backend files and the frontend build are identical locally and on production (E01-c). The only local-only work is the **VPS Client Report isolated copy** superseded by the integrated version (E47) and backup tooling tests.

---

## 2. Traceability table

Deployment evidence: **DL** = `DEPLOYMENT_LOG.md` entry (E34); **H** = file-hash parity 2026-09-29 (E01-c); **N** = developer notes of deployment dates (E39). Verification: **P** = production data 2026-09-29 (E01-k) or 2026-09-28 (E35); **T** = automated tests (E40); **CV/OA** as above.

### A. Access and platform

| # | Requirement | Source | Module | Implementation evidence | Deployment evidence | Verification evidence | Status | Gap or action |
|---|---|---|---|---|---|---|---|---|
| A1 | Login, token refresh, single-device sessions for field roles, login throttling | RM Ph1 | Sign-in | E03, E04 | H | P: 16 active users (E01-k); logins daily (E35 A1); T | Deployed · in use | — |
| A2 | Forced password change after admin reset; exact 10-digit staff phone | OI 09-01 | Sign-in, Sales Executives | E04, E24 | N 09-01 | CV + OA 09-01 (E35 A2) | Deployed · in use | Retailer phone not held to 10 digits (by scope choice) |
| A3 | Role and company isolation | RM Ph1; OI 09-28 (P16) | All | E02, E05; P16 | DL P16, H | T 7/7; unauthenticated 401 (E01-a) | Deployed · verified | **OBS-1 fixed — P18 deployed 2026-09-29 13:20Z; Driver 403 on all 9 routes verified in production** |
| A4 | Company settings: legal name, GSTIN, address, logo on documents | OI (P1) | Company Settings | E22 | DL P1, H | P: only legal name/state set (E01-k) | **Partial** | **Client must enter GSTIN/PAN/address/city/PIN.** Logo is not printed |
| A5 | Old documents keep their original seller details | BD 09-22 (P9) | Documents | E22 | DL P9, H | P: 967 snapshots = 967 invoices | Deployed · in use | — |
| A6 | Audit trail | RM Ph1 | (no screen) | `Core/Audit.php` | H | P: active (E35 A6) | Deployed · in use | No screen to view it |
| A7 | Notifications bell + live updates | RM Ph2 | Notifications | E02 | H | P: 3,707 notifications (E35 A7) | Deployed · in use | In-app only |
| A8 | www → sadms.shop redirect | OI 09-01 | Hosting | `.htaccess` | E01-f | E01-a 301 | Deployed · in use | — |

### B. Master data

| # | Requirement | Source | Module | Implementation | Deployment | Verification | Status | Gap or action |
|---|---|---|---|---|---|---|---|---|
| B1 | Products with images, stock add, Rate column, bag size | RM Ph2–3; OI 08-28…08-31 | Products | E09, E24 | N 08-31, H | P: 58 active; stock purchases recorded (E35 B1) | Deployed · in use | Stock feature not client-verified (E39); **13 active products lack bag size** |
| B2 | Retailers: photo + GPS, simplified form, beat, newest first | OI 08-28…09-03 | Retailers | E24 | N, H | P: 1,056; OA 08-30 | Deployed · in use | Seven legacy balances await owner decision (E43) |
| B3 | Sales executives: photo, reset password, beat ownership | OI 08-29…09-01 | Sales Executives | E24 | N, H | OA 09-01 | Deployed · in use | — |
| B4 | Categories, brands, units, GST rates, areas, beats | RM Ph1 | Masters | E02 | H | P (E35 B4) | Deployed · in use | Price lists/offers/banners: API only, not in scope |
| B5 | Vehicles, drivers, godowns | OI (5A, 5E) | Vehicles/Drivers/Godowns | E24 | DL/N, H | P: 5 vehicles, 2 drivers, 1 godown (E35 B5) | Deployed · in use | — |

### C. Field force

| # | Requirement | Source | Module | Implementation | Deployment | Verification | Status | Gap or action |
|---|---|---|---|---|---|---|---|---|
| C1 | Attendance punch-in/out with selfie and GPS; history | OI 08-28, 09-03 | Attendance | E19 | N 08-24 → 09-03, H | P: 151 records to 2026-09-29 | Deployed · in use | Many days auto-closed Incomplete (practice); selfies public by link (OBS-5) |
| C2 | Nightly attendance finalisation | OI | Attendance job | `bin/finalize-attendance.php` | E01-h (hPanel job) | Log 2026-09-28 "Finalized 2 of 2" | Deployed · in use | — |
| C3 | Self-target at punch-in | OI 08-28 | Attendance | E19 | H | P (E35 C3) | Deployed · in use | — |
| C4 | Weekly beats per executive; today's beat | OI 08-28 | Beats | E20 | H | P: 103 weekday assignments (E35 C4) | Deployed · in use | — |
| C5 | Same-day beat change request with admin approval | OI 08-31 | Beats | E20 | H | P: 2 requests (E35 C5) | Deployed · in use | — |
| C6 | Executive mobile dashboard, home bar, labels | OI 08-31 | Dashboard | E25 | N 08-31, H | CV/OA 08-31 | Deployed · in use | — |

### D. Orders, documents and stock

| # | Requirement | Source | Module | Implementation | Deployment | Verification | Status | Gap or action |
|---|---|---|---|---|---|---|---|---|
| D1 | New order: search incl. Marathi, quantity input, bag/pieces display, mobile | OI 08-28…08-31 | New order | E07, E25 | N 08-31, H | CV/OA 08-31 (×2); P: orders daily | Deployed · in use | English search does not match Devanagari names (data, not code) |
| D2 | Server-enforced order lifecycle; admin transitions; salesperson filter | RM Ph2; OI 09-03 | Orders | E06, E07 | H | P: 1,165 orders | Deployed · in use | **Practice:** 714 Out for Delivery, 15 Delivered (OBS-9) |
| D3 | Order-specific rate approval | OI 09-04 | Rate requests | E21 | H | OA 09-04; P: 368 requests (E35 D3) | Deployed · in use | — |
| D4 | Exact-decimal totals, no rupee rounding, history corrected | BD 09-04 | Orders, Documents | E07 | N 09-05, H | P: totals = lines for every order (E35 D4) | Deployed · in use | 35 early invoices differ by ≤ ₹0.50 — accepted billing basis |
| D5 | Stock moves on dispatch; returns on post-dispatch cancel; cancellation guard | RM Ph2; OI 09-22 | Stock | E07, E09 | DL P3, H | P: no negative stock (E35 D5) | **Partial** | **OBS-10 fixed for executives/retailers — P18 deployed 2026-09-29; browser checks pending.** Office cancellation after dispatch unchanged (P19 decision); 168 cancelled orders keep an issued invoice (accountant decision) |
| D6 | Credit limit / exposure from real orders | RM Ph2; OI (P3/P8) | Retailers, Orders | E17 | DL P8, H | Verifier: exposure figure (E35 D6) | Deployed · not yet used | **All credit limits are 0** → check inactive until limits are set |
| D7 | Bill, challan, tax invoice (A5 layout, Devanagari, salesperson) | RM Ph2; OI 08-28…09-01 | Documents | E22 | N, H | OA 09-04 (bill PDF); P: 967 invoices | **Partial** | Seller GSTIN/address blank (A4) |

### E. Reporting

| # | Requirement | Source | Module | Implementation | Deployment | Verification | Status | Gap or action |
|---|---|---|---|---|---|---|---|---|
| E1 | Sales reports + CSV/Excel; orders export | RM Ph2; OI 08-31 | Sales Reports, Orders | E02 | N 08-31, H | CV/OA 08-31 | Deployed · in use | — |
| E2 | Order Summary analytics | OI 09-04 | Order Summary | E02 | H | none on production | Deployed · not yet used (**Cannot verify** use) | Owner check |
| E3 | Detailed order Excel | OI 09-04 | Order Summary | `OrderExportController` | H | Used in a 09-04 reconciliation (E35 E3) | Deployed · in use | — |
| E4 | Vehicle Plan Summary, Excel, Client Report | OI 09-12, 09-23/24 | Vehicle Plan Summary | `VehiclePlanSummaryController` (86d40235…) | DL 09-24, H | T 84/84 (VPS suites) | Deployed · not yet verified by owner | **Owner Excel check after the 09-24 fixes**; summary sheet still has text dates (open follow-up) |

### F. Money

| # | Requirement | Source | Module | Implementation | Deployment | Verification | Status | Gap or action |
|---|---|---|---|---|---|---|---|---|
| F1 | Payments: add, reverse, duplicate protection, overpayment guard | OI 09-05 | Payments | E15 | N 09-05, H | OA 09-05 (QA order); P: 4 payments, all reversed | Deployed · not yet used (live) | No real payment recorded yet |
| F2 | Payment / Collection Summary | OI 09-06; P12 | Payment Summary | E14 | DL P12, H | Verifier totals (E35 F2) | Deployed · in use | — |
| F3 | Payment status consistency (UNPAID…CREDITED) | BD 09-26 (P12) | Orders | E14 | DL P12, H | P: stored = rule for all orders (E35 F3) | Deployed · in use | — |
| F4 | Credit notes: issue, PDF, history | OI (7G1–7G4) | Credit notes | E13 | DL/N, H | T; 7G4 UI OA 09-20; P: 0 issued | Deployed · not yet used | Needs first genuine closure |
| F5 | Refund register (external payout record) | BD 09-26 (P11) | Refunds | E16 | DL P11, H | T; P: 0 refunds | Deployed · not yet used | — |

### G. Incentives and targets

| # | Requirement | Source | Module | Implementation | Deployment | Verification | Status | Gap or action |
|---|---|---|---|---|---|---|---|---|
| G1 | Bag configuration + bag snapshot on order lines | OI 08-28 | Products, Orders | E07, `BagCalculator` | N 08-28, H | P: most recent lines carry bag data (E35 G1) | Deployed · in use | 13 products without bag size |
| G2 | Incentives: bag metric, daily/monthly schemes, progress UI | RM Ph3; OI 08-29 | Incentives | E18 | N 08-29, H | OA 08-31 (dashboard heading) | **Partial** | **No active scheme** (all deleted by admin 2026-08-31); counts Delivered orders only |
| G3 | Targets panel | RM Ph1; baseline | Targets | E18, `bin/ensure-targets.php` | H (script) | P: no targets after 2026-08-31 | **Partial** | Job never scheduled; encodes retired KG scheme — **owner decision** |

### H. Logistics

| # | Requirement | Source | Module | Implementation | Deployment | Verification | Status | Gap or action |
|---|---|---|---|---|---|---|---|---|
| H1 | Vehicle plans: create, capacity, plan, dispatch (stock + invoice) | OI 09-06 → | Vehicle Plans | E10 | N/DL, H | OA 09-06 (UI QA); P: 13 plans | Deployed · in use (lightly) | 6 plans Dispatched since 09-19 not completed |
| H2 | Driver portal, driver accounts, password reset | OI 09-07 | My Deliveries | E11 | N, H | Controlled production QA 09-06/07 (E35 H2) | Deployed · in use (lightly) | Driver acceptance checks pending |
| H3 | Stops, GPS, route map, sequencing, godown | OI 09-07/08 | Vehicle Plans | E10 | N, H | P: 14 stops (E35 H3) | Deployed · in use (lightly) | One unexplained historic test failure (E35 §3.9) |
| H4 | Delivery execution: arrive, deliver, fail, skip; trip completion | OI 09-08 | Driver portal | E11 | N, H | P: 10 events, 1 completed plan | Deployed · in use (lightly) | — |
| H5 | Proof of delivery: private storage, photo, signature, admin review, backup | OI 09-09/10 | POD | E23 | N, H | Genuine QA 09-09 (E35 H5) | Deployed · in use (lightly) | — |
| H6 | Partial (item-level) delivery | OI (7A–7D) | Driver portal | E11 | N, H | T; P: 0 item-level rows | Deployed · not yet used | **OBS-2 fixed — P18 deployed 2026-09-29**. Closed-shortfall orders can never become Delivered (policy decision) |
| H7 | Close remaining / receive return / release for re-planning | OI (P4/P5/P6) | Delivery Reconciliation | E12 | DL P4–P6, H | T; P: 0 closures, returns, releases | Deployed · not yet used | Owner checks A4, T1–T4 (E36) |
| H8 | Correct order of same-moment delivery attempts | OI 09-27 (P14) | Delivery history | E10 | DL P14, H | T 9/9; read-only 14/14 | Deployed · in use | Owner checks A7/A8 |
| H9 | Order Detail fits phone screens | OI 09-27 (P13) | Order details | frontend | DL P13, H (index) | Browser tests 360/390/414 px | Deployed · not yet verified by owner | **Owner phone check** |

### I. Operations

| # | Requirement | Source | Module | Implementation | Deployment | Verification | Status | Gap or action |
|---|---|---|---|---|---|---|---|---|
| I1 | Daily database + delivery-proof backup | OI (6E4) | Backups | E31 | E01-h | Logs daily SUCCESS (latest 2026-09-28) | Deployed · in use | Photos (uploads) not in this job |
| I2 | Off-server encrypted copy, alerts, retention, restore test | BD 09-27/28 (P15) | Backups | E32 | Tooling installed 09-27; Drive connected 09-28 | Manual runs VERIFIED (latest 2026-09-29 08:41Z); **restore test PASS 2026-09-29** | **Partial** | **Not scheduled**; failure alert test A passed 11:37 UTC (owner-confirmed), missed-run test B pending; deletion disabled — see continuity guide |
| I3 | Migration ledger | OI (P7) | Database | E29 | DL P7 | P: 27 rows | Deployed · in use | Base schema has no file (tech debt) |
| I4 | Documentation of the real system | OI 09-21 | Docs | E37 + this package | — | — | Partial | README/ROADMAP outdated (OBS-6) |
| I5 | Public pages required for the Google backup app | BD 09-28 (P17) | Hosting | `public_html/backup-app/` | DL P17 | E01-a 200 | Deployed | — |

### Items that are **not** in the delivered scope

| Item | Source | Category | Note |
|---|---|---|---|
| Android/iOS mobile apps | none found | **Future idea** | The web app is used on phones |
| Multi-company SaaS / subscriptions | none found | **Future idea** | Code supports several companies; one exists |
| E-mail / SMS notifications | ROADMAP Phase 4 #4 | **Future idea** | |
| Retailer self-ordering screen as a separate product | ROADMAP Phase 4 #5 | **Cannot verify / ambiguous** | The New order screen is open to retailers; portal acceptance pending an active retailer login |
| Offers at cart time, price lists, banners | ROADMAP Phase 4 #6; unused tables | **Future idea** | |
| Incentive payout close-out / ledger | ROADMAP Phase 4 #3 | **Future idea** | |
| Tally/GST return export, purchase management, multi-warehouse stock | E35 §4 owner-scope list | **Future idea** | |
| Object storage, Redis, image pipeline | ROADMAP Phase 4 | **Future idea** | |

---

## 3. Blockers to final handover acceptance

1. **Seller GSTIN, PAN and address are not on tax documents** — the client must enter them in Company Settings (no code needed).
2. **Off-site backups are not automated or monitored** — connected and restore-tested once, but not scheduled, no failure alerts, deletion disabled.
3. **No owner acceptance is recorded for releases P1–P17** — the read-only checklist has not been completed.
4. **Source code is not in a client-owned location.** A verified private archive and a Git-ready copy now exist, but only on the developer's computer; the client-owned repository destination is not yet identified.
5. ~~OBS-1~~ **Resolved 2026-09-29** (P18 deployed and verified for Driver/Super Admin).

Not a blocker by itself but needs a decision before first use: OBS-2 (partial delivery + manual Delivered) and OBS-10 (cancellation after dispatch; 168 invoiced orders cancelled).

Also needed for a clean handover (not blocking by themselves): incentive/target decisions; the seven legacy balances; account ownership transfers (see [ACCESS_BACKUP_AND_CONTINUITY.md](ACCESS_BACKUP_AND_CONTINUITY.md)).

---

## 4. Outstanding-work register

"Suggested owner" is a proposal for discussion; **none of these has been agreed.**

| # | Item | Priority | Business impact | Proposed next action | Suggested owner |
|---|---|---|---|---|---|
| 1 | Hand over complete source code; create a client-owned Git repository | **Critical** | Without it the client cannot fix or change the app | **Archive done and verified 2026-09-29; Git copy staged (not committed).** Next: client names the repository host/account/name and an administrator; then commit, push, and client confirms download | Client (destination) + Developer |
| 2 | Enter company GSTIN, PAN, address, city, PIN (and confirm state 27) | **Critical** | Tax invoices lack mandatory seller details | Client enters in Company Settings; print one new Bill to check; old invoices stay unchanged | Client |
| 3 | Schedule off-site backup, health check and weekly digest; test alerts | **High** | A silent backup failure could lose business data | Ping addresses set and alert test A passed (2026-09-29). Next: test B, then the owner adds the three hPanel cron lines (continuity guide §3.4) | Client (hPanel) + Developer |
| 4 | Transfer or confirm client ownership of hosting, domain, Google backup account/OAuth client, and store the two backup encryption passwords | **High** | Losing any of these can stop the site or make backups unreadable | Follow the ownership register (continuity guide §4) | Client + Developer |
| 5 | Owner read-only acceptance checklist (A1–D3) | **High** | Nothing from P1–P17 is formally accepted | Run [TRAINING_AND_ACCEPTANCE_CHECKLIST.md](TRAINING_AND_ACCEPTANCE_CHECKLIST.md) Part C | Client |
| 6 | Deploy the P18 fixes for OBS-1, OBS-2, OBS-10 | **High** | Driver logins expose company data; double counting; unsafe cancellations | **Approved and deployed 2026-09-29 13:20Z; Driver + Super Admin verified (23/23).** Remaining: Sales Executive and Retailer browser checks | Client (checks) |
| 7 | Decide how orders become **Delivered** (714 Out for Delivery, 15 Delivered) | **High** | Incentives and delivered reports under-count | Choose: mark delivered by trips, by hand, or change the incentive basis (code change) | Client |
| 8 | Incentive scheme and Targets page decision | Medium | Screens show nothing meaningful | Define a scheme in Incentives; retire or redefine Targets | Client (+ Developer if scheduling a job) |
| 9 | Complete or cancel 6 vehicle plans stuck in Dispatched and 3 Planned / 1 Draft | Medium | Blocks reconciliation for those orders; confusing reports | Admin reviews each plan | Client |
| 10 | Seven legacy retailer balances: (a) owed / (b) not owed / (c) unknown | Medium | Old dues are not visible anywhere | Owner answers per retailer (internal file E43); developer proposes design only if (a) | Client |
| 11 | Bag size for 13 active products | Medium | Those products do not count for bag incentives | Admin edits products | Client |
| 12 | Confirm SSL auto-renewal (certificate expires 2026-10-31) and domain/hosting renewal dates | Medium | Site warning or outage | Check in hPanel | Client |
| 13 | Owner checks: Vehicle Plan Summary Excel, phone layout (P13), delivery history (P14) | Medium | Unverified outputs | Part of the acceptance checklist | Client |
| 14 | Confirm the proposed cancellation boundary (executives/retailers: Pending/Approved/Packed, not invoiced) and decide on Super Admin cancellation after dispatch | **High** | Stock restored while goods are out; invoiced orders cancelled | P18 implements the executive/retailer rule locally; the office path is unchanged. **P19 proposal** (separate package, not applied) blocks it for every role — see RELEASE_READINESS §2 | Client |
| 14a | Treatment of the 168 cancelled orders that carry issued tax invoices (invoice value ₹5,49,910.63; no payments, credit notes or refunds; stock nets to zero on every order; 3 still attached to 2 Dispatched trips) | **High** | Tax-document consistency | Restricted per-order reconciliation prepared outside Git for the owner and accountant; **no data change without their decision** | Client (+ accountant) |
| 15 | Decide whether attendance selfies may stay publicly reachable by link (OBS-5) | Low–Medium | Privacy | Business decision; code change if not | Client, then Developer |
| 16 | Add SPF/MX for sadms.shop (optional) | Low | Backup alert e-mails may land in spam or be dropped | DNS change in hPanel | Client |
| 17 | Clean up stale docs and `.bak` files; generate a base `schema.sql`; add order-submission duplicate key | Low | Maintenance clarity and robustness | After Git exists | Incoming developer |
| 18 | Enable backup retention (deletion) after reviewing a dry run | Low (until disk fills) | Disk growth on a shared account | Review the prune dry run; create the switch file | Client approval + Developer |
