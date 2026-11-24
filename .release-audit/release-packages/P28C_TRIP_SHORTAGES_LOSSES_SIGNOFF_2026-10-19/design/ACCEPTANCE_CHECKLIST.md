# P28c — acceptance checklist (to be proved by tests and rehearsal before any approval request)

Each item = an automated test (real HTTP, synthetic data, PHP 8.5 and 8.2) unless marked *UI* (vitest + preview
screenshot) or *Rehearsal* (deployment rehearsal on a clone with real P28b records).

## A. Direct Write Off removed (O1)
- [ ] A1 Order-level returns endpoint with disposition WRITTEN_OFF → 422 pointing to Declare Shortage; nothing written.
- [ ] A2 Exact replay of a pre-P28c write-off request (same key + fingerprint) still returns its original result; same key, other content → 409.
- [ ] A3 Trip receipt route still accepts only saleable / damaged.
- [ ] A4 The only code path creating WRITTEN_OFF is Approve Loss; every new WRITTEN_OFF has `shortage_id` (DB CHECK).
- [ ] A5 *UI* Receive Rejected Return shows no Write Off option; historical write-offs display "Written off before P28c (no shortage declaration)", unchanged bytes.

## B. Shortage and loss (O2)
- [ ] B1 Declare ≤ Aw; over → 422; requires driver explanation and admin reason (stored separately, explanation labelled "told to admin by the driver").
- [ ] B2 Declaring changes no stock and no W; line reads "Missing — under investigation".
- [ ] B3 Approve Loss is a separate request; ≤ M; requires its own reason and explicit confirmation flag; refused without a declaration.
- [ ] B4 Same Super Admin may declare and approve; both actions audited with user and time.
- [ ] B5 A receipt after declaration reduces M automatically (min rule); approval above the new M refused.
- [ ] B6 Withdraw only the open (unapproved) part; reason required.
- [ ] B7 Two simultaneous approvals of the same 1 KG → exactly one succeeds.

## C. Damaged decisions (O5)
- [ ] C1 Split 1 KG into 0.40 dispose + 0.60 inspected restock; Σ ≤ Gu; over → 422.
- [ ] C2 Inspected restock posts exactly one REJECTED_RETURN; replay → same decision and movement; dispose posts none.
- [ ] C3 Partial decision leaves the rest "Damaged — awaiting decision".
- [ ] C4 Whole-unit rule on BAG/PCS splits; exact-remainder exception only with same-source fractional history.
- [ ] C5 Simultaneous decisions on the same damaged fact cannot exceed its quantity.

## D. Linked recovery after loss (O6, Q1, Q2)
- [ ] D1 Recovery is a separate record linked to the loss: the loss fact, the source balance (E/R/G/W/M/Aw), reconsumption allocations and order quantities are byte-identical before and after.
- [ ] D2 Saleable part: exactly one REJECTED_RETURN +s; damaged part: no movement, "Damaged — awaiting decision (recovered)", blocks sign-off until decided.
- [ ] D3 Cumulative recoveries ≤ loss; partial recovery before and after replacement dispatch (§14.3); further recovery refused at U = 0.
- [ ] D4 Double tap (same key) → one record, stock once; same key other content → 409; two/three simultaneous requests with different keys → Σ ≤ loss, stock once per accepted request (§14.4).
- [ ] D5 After replacement dispatch: replacement trip's RETURN_REDISPATCH movement and allocations unchanged; `after_redispatch` recorded; order remaining/deliverable quantity unchanged.
- [ ] D6 Historical write-off: linked recovery allowed with the same limits; correction refused (Q2).
- [ ] D7 Recovery on a signed-off trip refused until Reopen; refused in RECEIPTS_PAUSED and ALL_PAUSED.

## E. Corrections (§7, D-1, D-2)
- [ ] E1 Restock correction: RETURN_CORRECTION −q once; refused when `Stock::availableFor` (stock − PENDING/APPROVED/PACKED) < q, computed under the product row lock; two simultaneous corrections of different entries cannot both reduce below availability; correction vs order creation in both orders (controlled interleavings) never leaves reserved above stock; two simultaneous orders for the last stock → one (test section L).
- [ ] E2 Redispatch guard: refused with an active reconsumption allocation, and while the order is on a later PLANNED or DISPATCHED trip.
- [ ] E3 Damaged receipt correction refused while a decision exists; dispose correction moves nothing; return-to-stock correction −q under the availability guard.
- [ ] E4 Loss correction returns the quantity to Missing; refused with a linked active recovery; historical write-off never.
- [ ] E5 Recovery correction: −s under the availability guard; refused while its damaged part has an active decision.
- [ ] E6 Every refusal explains the reason, changes nothing (table fingerprint), and never suggests a stock adjustment.
- [ ] E7 Corrections need a reason; refused on a signed-off trip, a CANCELLED order, and per the pause matrix.

## F. Sign-off and Reopen (O4)
- [ ] F1 Refused unless plan COMPLETED after go-live and every line has Aw = 0, M = 0, Gu = 0 and no inconsistency.
- [ ] F2 Records fingerprint; screen/print/Excel say "Physical stock reconciled — signed off … not a financial settlement".
- [ ] F3 Every write on the trip's sources refused while signed off; Reopen needs a reason; history keeps every sign-off/reopen.
- [ ] F4 Sign-off vs a simultaneous receipt/correction: serialised; never signs off a trip that just gained a pending quantity.
- [ ] F5 Commercial panel (delivered, closed, credit-note qty, payment status) shown separately, wording never "reconciled".

## G. Commercial vs physical (§9)
- [ ] G1 Close Remaining on a line with goods awaiting return leaves Awaiting return unchanged; sign-off still refused.
- [ ] G2 Credit note eligibility unchanged by receipts, shortages, losses, decisions or sign-off.
- [ ] G3 Approve Loss changes no order status, outstanding, invoice, payment or credit note (fingerprint of financial tables).
- [ ] G4 Re-planning (adding the order to a new trip) refused while M > 0; allowed after loss approval; replacement deducted once (Release itself unchanged from P28b).

## H. Balance and stock (§1)
- [ ] H1 Per source after every action: E = R + G + W + M + Aw and G = Gu + Gd + Gs.
- [ ] H2 Per product: stock change = −dispatch + R + Gs − corrections; W, M, Gu, Gd never move stock.
- [ ] H3 Worked examples §14.1–14.2 end-to-end: −7.40, then −6.70 (dispose branch) / −6.40 (return-to-stock branch); §14.3: final −5 with the replacement trip's −5 unchanged.
- [ ] H4 Loss ledger per loss: w = Rec_s + Rec_d + U, U ≥ 0, shown as Lost / Recovered after loss / Net lost.

## I. Preserved P28b controls (§12)
- [ ] I1 Pause matrix (design §12) action by action: RECEIPTS_PAUSED refuses receipts, recoveries, return-to-stock decisions, stock-reducing corrections and sign-off, and allows declare/withdraw/approve, dispose-only, non-stock corrections, reopen; ALL_PAUSED refuses every write; reads/Excel work; pause barrier waits for a write in flight.
- [ ] I2 Lock order plan → orders → products; deadlock retry; no lock-order inversion with the order-level route.
- [ ] I3 P28b test suite (129/129), P28a trip test, full backend suite unchanged apart from intended WRITTEN_OFF changes.
- [ ] I4 Cancellation guard, manual-status rule and legacy exception (DISABLED) unchanged.

## J. Older trips (O7)
- [ ] J1 Legacy trip label; no Sign off button or endpoint acceptance; no expectations created.
- [ ] J2 Attempt-line goods on legacy trips: receipt, Close, Release unchanged; shortage → loss → recovery allowed on existing pending-return lines only (Q3).
- [ ] J3 Shortage on never-attempted legacy quantity refused; no `trip_return_expectations` row is ever written for a legacy trip (§14.7).

## K. Reports (O8)
- [ ] K1 Excel state labels = screen = print (table §11); new columns Missing, Lost, Damaged awaiting/disposed/restocked; History sheet; no value columns.
- [ ] K2 "Return quantities resolved" (derived) and "Physical stock reconciled — signed off" (explicit) never interchanged.

## L. Release
- [ ] L1 *Rehearsal* M13 re-runnable; rollback SQL refuses with any P28c row; code rollback refuses with P28c records.
- [ ] L2 *Rehearsal* fresh preflight, verified backup, every installed file 644, HTTP checks with package bytes, server check.
- [ ] L3 *UI* desktop and phone previews of every dialog; no production test transaction.
