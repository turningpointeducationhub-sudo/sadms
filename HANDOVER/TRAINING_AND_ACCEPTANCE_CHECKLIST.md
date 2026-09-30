# SADMS — Training and Handover Acceptance

**Version:** 1.4 · **Prepared:** 2026-09-29 · **Status:** training **not yet delivered**; acceptance **not yet signed**; access transfer **not yet evidenced**

[← Handover index](README_HANDOVER.md) · [Client manual](CLIENT_OPERATING_MANUAL.md) · [Requirements and status](REQUIREMENTS_AND_DELIVERY_STATUS.md) · [Access and continuity](ACCESS_BACKUP_AND_CONTINUITY.md)

> **Important — there is no test or staging site.** Everything done in SADMS during training happens on the live system with real stock, invoices and money records. Training therefore uses **read-only walk-throughs** plus **genuine business events as they occur**. **Do not create test orders, payments, deliveries, returns, closures, credit notes or refunds for practice.**

---

## Part A — Training agenda by role

| Session | Audience | Duration (suggested) | Content | Manual sections |
|---|---|---|---|---|
| A1 | Owner / Super Admin | 2 h | Sign-in and password; dashboard; Company Settings (enter real GST details together); products and stock; retailers; sales executives and beats; vehicles/drivers/godowns | §5.1–5.7, 5.12 |
| A2 | Owner / Super Admin | 2 h | Order lifecycle and what each status does; rate requests; documents; vehicle plans end-to-end; completing trips; Delivery Reconciliation (walk-through only) | §5.10–5.14, §6.1–6.5 |
| A3 | Owner / Super Admin + accounts person | 1.5 h | Payments, reversals, payment status, Payment / Collection Summary; credit notes vs returns vs refunds; reports and Excel exports; daily/weekly/monthly checklists; correcting mistakes | §5.15–5.19, §7, §8 |
| A4 | Sales Executives | 1 h (on their phones) | Sign-in, one-device rule; Punch in/out; My Beat Today and beat change; New order and Submit Order (once); rate change request; Order History and export; adding a payment; My Incentive | §5.1, 5.8–5.10, 5.15 |
| A5 | Drivers | 45 min (on their phones) | My Deliveries; navigation; Arrived; Delivered with quantities, rejected quantity and reason; photo and signature; Failed/Skip reasons; Retry | §5.13 |
| A6 | Retailer (if the portal is used) | 20 min | Sign-in; dashboard; own orders; placing an order | §2, §5.10 |
| A7 | Owner + incoming developer | 2 h | Technical guide walk-through; deployment and rollback rules; backups and restore test; accounts and credentials; observations OBS-1…OBS-10 | Technical guide; continuity guide |

## Part B — Practical demonstration scenarios

| # | Scenario | How to demonstrate safely |
|---|---|---|
| B1 | Follow one real order from Pending to Delivered | Use today's real orders as they are processed |
| B2 | Read an order's Payment summary and Credit note card and explain Balance, Outstanding and payment status | Read-only on any order |
| B3 | Build a real vehicle plan for tomorrow's trip; dispatch it; driver delivers; complete the plan | Only with a real trip |
| B4 | Partial delivery → return → closure → credit note (manual §6.4–6.5) | **Only when a real short delivery happens.** Until then, walk through the manual and screens without saving |
| B5 | Record a real payment; reverse one entered wrongly | Only with real money received |
| B6 | Export Sales Reports and the Vehicle Plan Summary Excel; open the Client Report | Read-only |
| B7 | Punch in/out and beat change (executive) | Real working day |
| B8 | Check the last backup and read a Healthchecks dashboard | After P15 scheduling is complete |

## Part C — Owner read-only acceptance checklist

Adapted from the developer's internal checklist (E36). **You are only looking** — do not press anything that saves, confirms, records, issues, releases, dispatches or delivers. Result for each line: **Passed · Failed · Awaiting genuine eligible transaction.** For a failure, note the screen and the order/plan number only.

| # | Role | Where | Expected | Result | Date / initials |
|---|---|---|---|---|---|
| C1 | Super Admin | **Orders** list, then an order's **Credit note** card | Payment status follows the rules in manual §5.15 | | |
| C2 | Super Admin | Open any order | All cards load; Payment summary **Balance** = Credit note **Outstanding** | | |
| C3 | Super Admin | Same order, Credit note card | **Record completed refund** only if Refund due > ₹0.00 | | |
| C4 | Super Admin | Delivery Reconciliation | Loads; action buttons only when the order is eligible | | |
| C5 | Super Admin | **Payment / Collection Summary** | Five payment-status filters; each shows only that status | | |
| C6 | Super Admin | **Vehicle Plan Summary** | **Download Excel** and a plan's Client Report open; rows match the screen | | |
| C7 | Super Admin | A plan with delivery attempts | Latest-attempt badge = newest entry in the plan's delivery history | | |
| C8 | Super Admin | An order with attempts → Delivery Reconciliation | Attempts listed oldest → newest; last one matches C7 | | |
| C9 | Super Admin | An old invoice PDF, opened twice | Same seller details, amounts and number as before | | |
| C10 | Super Admin | **Company Settings** (do not save during this check) | Shows legal name and the missing-details notice until details are entered | | |
| C11 | Super Admin | Phone → Orders → any order | No sideways scrolling; all amounts and buttons visible; rotate the phone | | |
| C12 | Driver | **My Deliveries** | Own plans only; no admin menus | | |
| C13 | Driver | Open an assigned plan (look only) | Delivered / Failed / Skip only for orders still out for delivery on a Dispatched plan | | |
| C14 | Driver | Phone layout | No sideways scrolling | | |
| C15 | Sales Executive | **Order History** | Only own orders, each with Balance and payment status | | |
| C16 | Sales Executive | Open an order | No reconciliation, credit-note, refund or re-plan controls (status buttons may appear but are refused — OBS-10) | | |
| C17 | Sales Executive | **Payment / Collection Summary** | Own orders only | | |
| C18 | Sales Executive | **My Beat Today** | Loads | | |
| C19 | Retailer | Dashboard and Orders | Own shop only; no payment/credit controls — **needs an active retailer login** | | |

**Genuine-event checks** (record when the real event first happens): T1 partial delivery · T2 closure · T3 return restock/write-off · T4 release and re-dispatch · T5 credit note · T6 completed refund — expected results are in the client manual §5.13–5.17 and §6.

## Part D — Handover checklist

| # | Item | Evidence required | Done? | Date |
|---|---|---|---|---|
| D1 | Complete source archive delivered to the client | Archive file name + SHA-256; client confirms receipt | ☐ (archive created and verified 2026-09-29; not yet delivered) | |
| D2 | Client-owned private Git repository created and populated | Repository URL; first commit | ☐ | |
| D3 | Incoming developer builds the frontend from source and the output matches or deploys cleanly | Build log | ☐ | |
| D4 | This handover package delivered (Markdown + combined PDF) | File list | ☐ | |
| D5 | Hosting account ownership confirmed; passwords changed; 2FA on | Owner confirmation (no values) | ☐ | |
| D6 | Domain registrar ownership and renewal confirmed | Owner confirmation | ☐ | |
| D7 | SSL auto-renewal confirmed | hPanel screen | ☐ | |
| D8 | Super Admin password changed and stored | Owner confirmation | ☐ | |
| D9 | Database password and JWT secret rotated after developer exit | Developer + owner confirmation | ☐ | |
| D10 | Outgoing developer SSH access removed | hPanel screen | ☐ | |
| D11 | Backup encryption passwords stored in two places | Owner confirmation | ☐ | |
| D12 | Off-site backup scheduled; Healthchecks alerts tested | Job logs; alert received | ☐ | |
| D13 | Monthly restore test scheduled (owner + developer) | Calendar entry | ☐ | |
| D14 | Company GSTIN/PAN/address entered; new Bill checked | Owner confirmation | ☐ | |
| D15 | Owner read-only checklist (Part C) completed | Filled table | ☐ | |
| D16 | Training sessions A1–A6 delivered | Attendance list | ☐ | |
| D17 | Decisions recorded: Delivered practice, incentives, targets, cancel rule (OBS-10), selfie privacy (OBS-5), seven legacy balances | Signed notes | ☐ | |
| D18 | OBS-1, OBS-2, OBS-10 verified and fixed | Test results; deployment record | ☐ (fixed and **deployed** 2026-09-29 13:20Z; Driver + Super Admin verified; executive/retailer checks pending) | 2026-09-29 |

## Part E — Unresolved questions and missing assets

**Missing assets**
1. Frontend and backend **source code** in a client-owned location (currently only on the developer's computer; not in Git).
2. An original **requirements document or signed scope** — none exists.
3. **Screenshots** for the manual (list in the client manual §10).
4. A **base database schema file** (tables created before 2026-09-04 have no migration).
5. Evidence that `.env` configuration is backed up.

**Questions for the client**
1. Who is the registered holder of the Hostinger account and the `sadms.shop` domain, and when do they renew?
2. What are the company's GSTIN, PAN and registered address (to be entered by you in Company Settings)?
3. How should orders become **Delivered** in daily practice (through trips, by hand, or should incentives use another basis)?
4. Which incentive scheme should be active, and should the **Targets** page be kept (redefined) or retired?
5. Should Sales Executives and Retailers be allowed to cancel orders after dispatch (OBS-10)?
6. Are publicly reachable attendance selfies acceptable (OBS-5)?
7. For each of the seven legacy retailer balances: (a) owed, with amount and date; (b) not owed; (c) unknown?
8. Will the retailer portal be used? If so, which shops should get a login?
9. Who will receive backup alerts, and who will run the monthly restore test?
10. Should SADMS move to its own hosting plan rather than share with seven other sites?
11. Who is the incoming developer or support provider, and from what date?
12. Should the public `/backup-app/` pages continue to name Turning Point Infotech Pvt. Ltd. as operator after handover?

13. Should drivers be able to open or print invoices/challans of their own assigned deliveries (OBS-1)?
14. How should the 168 cancelled orders that still carry issued tax invoices be treated (with your accountant)?
15. Where should the client-owned Git repository be created, and who administers it?

**Questions for the incoming developer to verify**
1. Implement and test the corrections for OBS-1, OBS-2 and OBS-10 once decided (tests in `evidence/OBS_VERIFICATION_2026-09-29/`).
2. OBS-8 table-count reconciliation.
3. The unexplained one-off failure in `test_vehicle_plan_stops.php` (E35 §3.9).

## Part F — Handover acceptance record (blank template)

| Field | Entry |
|---|---|
| Date | |
| Place / meeting link | |
| Client representative(s) (name, role) | |
| Developer representative(s) (name, role) | |
| Incoming developer / support provider (if any) | |
| Other attendees | |

**Delivered items** (tick and note version/identifier)

| Item | Delivered | Identifier / notes |
|---|---|---|
| Source code archive | ☐ | |
| Git repository | ☐ | |
| Handover documentation (this package) | ☐ | |
| Live application at https://sadms.shop | ☐ | Frontend index `b84fd560…`, routes `c5aaa4d0…` (2026-09-29) |
| Account access (list, no passwords) | ☐ | |
| Backup access and encryption passwords (confirm stored, no values) | ☐ | |
| Training sessions | ☐ | |

**Exceptions** (items not delivered or not accepted, with reason)

| # | Exception | Reason | Agreed follow-up |
|---|---|---|---|
| | | | |
| | | | |

**Pending work at the date of acceptance** (copy open rows from REQUIREMENTS_AND_DELIVERY_STATUS.md §4)

| # | Item | Responsible | Target date |
|---|---|---|---|
| | | | |
| | | | |

**Declarations**

The client confirms receipt of the items ticked above and the exceptions listed. This record does not by itself confirm acceptance of any item marked as an exception or pending.

| | Client | Turning Point Infotech Pvt. Ltd. |
|---|---|---|
| Name | | |
| Designation | | |
| Signature | | |
| Date | | |
