# P5 — Enable rejected-goods returns (7F2)

## ▶ CURRENT — DEPLOYED 2026-09-26T20:16:50Z (server UTC); live routes.php = 6086c3ec9543bb8e6f5187412f3668ff55dd659781306408a6a861612ff30e8c — see DEPLOYMENT_LOG.md "P5". Backup: `~/sadms_release_backups/pre_p5_20260926_201649Z/`. Owner authenticated QA pending (P4 and P5).

Everything below this section is history; where it conflicts, **this section wins**.

**What deploying P5 changes:** `src/routes.php` only — the `DeliveryReturnController` import, one SUPER_ADMIN route
`POST /orders/{id}/delivery-reconciliation/returns`, and `Capabilities::enable(RECEIVE_RETURN)` (plus removal of one
blank line). **No PHP file, migration or frontend build.**

### What a return does (so the owner knows what the first real use means)
A return confirms that goods the driver recorded as **rejected** physically came back. Per delivery-event item, at
most the rejected quantity not yet returned. Two dispositions: **RESTOCK** — adds exactly the returned quantity to
saleable `products.stock_qty` with one `REJECTED_RETURN` stock movement; **WRITTEN_OFF** — records the outcome, no
stock change. It never creates or changes a credit note, refund, payment, invoice, order status or delivered qty.
**P4 closure and P5 return are independent:** closure is commercial (will not be delivered / creditable), return is
physical (goods back); closing does not change what can be returned and returning does not change what can be
closed or credited.

### Baseline verified read-only (2026-09-26T20:03Z)
* Live `routes.php` **`681855687fb590f970d2be5129597f3787aee4d8c647398891d312caaf476c37`** (P4). Other 78 `src` files =
  tested tree (0 mismatches), incl. DeliveryReturnController `3cc202be…`, DeliveryReturnService `870c4bc4…`,
  Stock `d3ed8472…`; `DeliveryReturnController::receiveReturn` loads through the live autoloader. `index.html`
  `7239f69e…`. Capabilities: CLOSE_REMAINING, RECORD_REFUND; P5/P6 markers 0.
* Schema already live and ledgered: `delivery_rejection_returns` (+ `uq_drr_idempotency (tenant_id,
  idempotency_key, delivery_event_item_id)`), `delivery_return_reconsumptions`, `stock_movements.type` includes
  `REJECTED_RETURN` (M5) — **no migration needed** (the old "M5 first" blocker is resolved).
* Production data: 0 delivery-event items, 0 rejections, 0 pending returns, 0 returns, 0 REJECTED_RETURN movements —
  nothing is waiting to be returned today.
* Live frontend already ships the "Receive Rejected Return" form in `OrderDetailPage-DL5yYu5x.js` (served copy
  byte-identical), gated on `capabilities.receiveReturn` AND data — **no frontend deploy needed**.

### The patch (use ONLY this)
* `patches/routes.php.diff` — sha256 `fbf9203db4d044a429d60efea4d596f1959a5049ba357fa9960b93c73b3fd8b5` (content reviewed
  2026-09-27; no earlier recorded checksum). On a fresh read-only copy of live `68185568…`: clean, `php -l` clean →
  **expected result `6086c3ec9543bb8e6f5187412f3668ff55dd659781306408a6a861612ff30e8c`**. Result keeps P4's route +
  CLOSE_REMAINING, both P11 refund routes + RECORD_REFUND; capabilities CLOSE_REMAINING, RECEIVE_RETURN,
  RECORD_REFUND; P6 lines 0. P6's patch still applies afterwards (chain = tested `c5aaa4d0…`).
* Old full-file snapshot moved to `STALE_DO_NOT_DEPLOY/` (predates P10/P11/P4 — would delete their routes).
* `patches/routes.php.P5_DISABLE_future_returns.diff` — sha256 `69f6c0a8c79d1ddcd93cf0e73378952ca08e2b1a340c85407875317380ded78c`:
  comments out exactly the P5 route + capability (→ `4860eae2…` from the post-P5 file); keeps P4/P11 lines;
  applies after P6 too; reverses cleanly. P4's own disable patch still applies after P5 (independent switches).

### Dependencies
P4, P11, P12 live (they are). **P6 is not a prerequisite:** returns need no re-plan; with P5 on and P6 off the UI
shows Close Remaining + Receive Rejected Return and no re-plan action (Chromium-verified); the P6 capability stays false.

### Focused verification (synthetic local data; capabilities exactly as after P5: RECORD_REFUND + CLOSE_REMAINING + RECEIVE_RETURN)
Local MySQL and PHP 8.2.33 + MariaDB 11.8.9: **18 focused suites, 400 assertions, 0 failures** on both (`evidence/`),
incl. real-HTTP concurrency (`test_delivery_return_write_path.php`) and the return-vs-dispatch race
(`test_delivery_return_dispatch_race.php`). New `tests/test_p5_integration.php` 12/12:
1 capabilities; return works without P6 · 2 RESTOCK +4 exactly once, one movement, same-key replay adds nothing ·
3 WRITTEN_OFF: no stock change, no movement · 4 split 2+2: stock +2 only; further returns refused, zero writes ·
5 refused before any write: over-rejected, zero, negative, unsupported disposition, other order's item, same key with
changed payload · 6 no credit note/refund/payment/invoice change; P12 status, receipts, invoice snapshot, delivered qty,
order status, retailer ledger unchanged · 7 closure does not change return eligibility; closure → return both succeed ·
8 return → closure succeeds; credit eligibility unchanged by a return · 9 paid ₹800 → closure → credit note →
REFUND_DUE ₹200 → RESTOCK changes no balance → refund recorded → PAID · 10 retailer exposure unchanged · 11 cancel
after a return refused, stock unchanged; P6 capability off · 12 real HTTP: no role / DRIVER / SALES_EXECUTIVE → 403,
other tenant → 404, nothing written.
Frontend (Chromium, exact live build): today — Close Remaining shown, no Receive Rejected Return; P5-only — both
shown, no re-plan; the return form sends nothing until submitted (`screenshots/`).
**Full-suite status unchanged:** pre-existing `test_godown_controller.php` check 35 fixture failure and the 390 px
Order Detail overflow remain disclosed, unrelated, unresolved.

### Deployment procedure (only after explicit approval)
1. Read-only preflight: live `routes.php` = `68185568…` (full hash above); other 78 `src` files match; `index.html`
   `7239f69e…`; 0 returns. Drift → STOP.
2. Backup `routes.php` (+ DB dump for the record) to `~/sadms_release_backups/pre_p5_<ts>/`, hash-verified.
3. Stage live + `patches/routes.php.diff`; verify **`6086c3ec…`**; `php -l`; re-check live unchanged; atomic `mv`.
4. Read-only verification: unauthenticated `POST …/returns` → **401** (was 404); close-remaining 401; refunds 401;
   `release-for-replan` still **404**; capabilities exactly CLOSE_REMAINING, RECEIVE_RETURN, RECORD_REFUND; classes
   load; no PHP errors; returns / REJECTED_RETURN movements still 0; stock totals unchanged; disable patch applies (dry run).
5. **No test return on production.**

### Recovery
* **Stop future return recording:** apply `patches/routes.php.P5_DISABLE_future_returns.diff` (keeps P4 and P11/P12).
  The route 404s and the UI hides the form in the same step.
* **This does NOT undo anything already recorded:** return rows, their stock movements and the stock they added stay —
  they record goods that physically came back. Never delete them or hand-edit stock; a genuinely mistaken return is a
  separate, reviewed correction.
* **Never** restore a database backup over later transactions. No P4/P11/P12 file is touched by P5 or its recovery.

### Owner checklist
**A. Inspect only (no Save):** on a partly delivered order with rejected goods and a completed trip, Delivery
Reconciliation shows **Receive Rejected Return**; open it, check quantities offered equal the rejected-not-yet-returned
amount and both RESTOCK and write-off are offered; close with Back. No re-plan action exists.
**B. First genuine physical return — only when goods actually come back:** enter the exact quantity counted, choose
RESTOCK only if saleable (else WRITTEN_OFF), with a real reason. Check: stock rose by exactly that quantity (RESTOCK
only), pending return fell, nothing financial changed.
**C. Separate actions, NOT authorized by deploying P5:** closure of the undelivered remainder (P4), credit notes,
refunds, and any re-planning (P6, not deployed).
**Still pending from P4:** the owner's authenticated read-only check (P4 checklist A — the Close Remaining button in the
live UI and wrong-role 403) has not been reported yet.

### Approval wording (P5 only)
> "GO — I authorize production deployment of P5_enable_7f2_returns only: applying `patches/routes.php.diff`
> (sha256 fbf9203d…) to the live `routes.php` (681855687f…), expected result 6086c3ec…, which adds the SUPER_ADMIN
> `POST /orders/{id}/delivery-reconciliation/returns` route and the RECEIVE_RETURN capability. No PHP, migration or
> frontend change. No test return, closure, credit note, payment or refund on production. P6 remains unapproved."

---


**2026-09-26 — chain re-verified after P11 rev. 3.** This package's `patches/routes.php.diff` is UNCHANGED and
still applies cleanly after P11's (re-verified against a fresh read-only copy of live `e6718b3e…`). The end of the
P11 → P4 → P5 → P6 chain is now `c5aaa4d0d6cfdbad…` (was `11cab123…`) solely because P11's own route comment was
corrected. P11 now also enforces the collectible-amount payment limit and invoice billing basis before this package.

**Purpose / scope.** One route + its capability flag; **no other file changes**. **What it does.** A SUPER_ADMIN confirms rejected goods physically came back: **RESTOCK** (adds to `products.stock_qty` + a `stock_movements` row) or **WRITTEN_OFF** (no stock change). Idempotent; bounded by the pending-return quantity; independent of closure. **This is a stock mutation** (uses the new primitives in `Stock.php`, shipped dormant in P3).

**Baseline to verify before ANY package** (production 2026-09-21): `src/` = 67 files unchanged since the assessed 7G3 baseline; `src/routes.php` sha256 `f3b5dbf85a6b1749a3883f4d731ec537c7a22453185a12feba0447579e5e8414`; live `public_html/index.html` = 7G4 `115955ce77b6b5828b6aa8525db4a63cf5f2216c7b951d8d960ccc6b0935afda`. If any differs, STOP and re-baseline (a package is only valid against the baseline it was built from).

## Dependencies
P1, P2 (**M4 and M5** — M5 is required or the first restock fails), P3; recommended after P4. The Delivery Reconciliation UI already contains the control, hidden by the capability gate; it appears only when the backend reports `receiveReturn: true`, i.e. only when this route exists (both come from the same line pair in `routes.php`).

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
| `src/routes.php` | `25c14ac08838…` | TARGETED PATCH of routes.php — see patches/routes.php.diff (adds `POST /orders/{id}/delivery-reconciliation/returns` and its Capabilities::enable line only) — **`25c14ac08838…` is this package's own full `files/src/routes.php` snapshot, built BEFORE P10 existed; see the 2026-09-24 correction below.** |

**2026-09-24 correction — same issue and same fix as P4's manifest.** `files/src/routes.php` (sha256
`25c14ac08838e723ceff6e3f6b69f92d4061f334b1e0ce072b1651863644e195`) predates P10 and must **not** be
deployed as a raw file copy once P10 is live — it would silently discard P10's two report routes.
**`patches/routes.php.diff` remains valid, reverified**: applied cleanly (dry-run + real) on top of the
actual live routes.php with P10's patch AND P4's own patch already applied in sequence (matching P5's own
"recommended after P4" ordering) — zero conflicts, `php -l` clean. **New expected result checksum for this
revised order: `75358004dde82ee6a96175e60308eb03c2ceeb4caefd8803e5bdfb56638be0ac`** (live routes.php + P10's
patch + P4's patch + this package's own patch, applied in that sequence). Not authorized for deployment —
P4 itself remains deferred (paid-invoice policy unresolved) and this package depends on it; preparation
only.

**Blocker found in the 2026-09-22 rehearsal, still open:** **M5 must be applied first** — production's `stock_movements.type` ENUM rejects `REJECTED_RETURN`; without M5 the first RESTOCK fails and rolls back (no stock change, but no return recorded either). **Blocker found the same day, now fixed:** the cancel-after-return double count (an admin cancelling a partly delivered order on top of a RESTOCK would have restored the FULL ordered quantity again — ordered 30/delivered 18/returned 12 → stock +42 instead of +12) is closed by the cancellation guard now in `OrderService.php`, shipped as part of P3 — this package inherits it, no separate action needed here.
**Urgency note.** With 7G4 the quantity form works again, so real partial deliveries/rejections can now be recorded; until P5 they stay 'pending return' and stock is not restored.
**Real-transaction QA (owner, genuine returns only):** record a real return; verify stock +N once, `pending` decreases, replay adds nothing.

## Steps
1. Verify baseline = the previous package's end state; back up `src/routes.php`. 2. Apply the package `routes.php`; `php -l`. 3. Read-only: unauthenticated `POST …` → **401** (was 404); the other unreleased routes unchanged. 4. No frontend deploy needed. 5. Owner QA.

**2026-09-25 wording clarification — same as P4's manifest.** Step 3 only proves the route exists (404 → 401
for an unauthenticated caller); it never means unauthenticated access becomes allowed. A wrong-role
authenticated caller must still get 403, unchanged by this deployment. Step 5 (a real return) is a separate,
owner-initiated action on a genuine rejected-goods event — never performed just to obtain a 200.

## Verification — kept separate
* **Local (done, PHP 8.2 + MariaDB):** the feature's own suites + chained acceptance suite; package routes.php loaded by the real autoloader enables exactly `receiveReturn` (and the earlier ones); frontend gate matrix in real Chromium (mocked API).
* **Production read-only:** 401 on the route; capability visible only to an authenticated read (owner).
* **Authenticated / real-transaction:** owner only, genuine business events only.

## 2026-09-25 status — P4/P5/P6 local work resumed and completed; still not deployed

**Baseline reconfirmed live (read-only SSH), byte-for-byte** — identical to P4's manifest's own 2026-09-25
status note: `routes.php` `e6718b3e72a066c…` (0 matches, P5 still fully deferred); `public_html/index.html`
`43ab2af22f53b317…` is P10's capability-aware frontend, confirmed still live, not 7G4.

**M5 dependency reconfirmed** (`stock_movements.type` ENUM including `REJECTED_RETURN`) — present on
production, verified via read-only `SHOW COLUMNS`; **not reapplied**, exactly per instruction. This
package's own RESTOCK path depends on it and would fail on the first attempt without it; it is already there.

**Local verification this session:** shares the same 37-file/635-check sweep recorded in P4's manifest —
`test_delivery_rejection_returns.php`, `test_delivery_return_dispatch_race.php` (real concurrent HTTP race,
return-confirmation vs. plan-dispatch), `test_delivery_return_write_path.php` (reversed-fact safety) all
0 failures. Confirmed: returns cannot exceed the eligible pending quantity, cannot be recorded twice
(idempotent), and RESTOCK only ever adds the actually-returned quantity to `products.stock_qty` — never the
full ordered/delivered quantity — so saleable stock cannot be incorrectly inflated.

**Still not authorized for deployment**: depends on P4. The paid-invoice policy that previously blocked P4 was
**decided 2026-09-25** (minimal in-system refund register, implemented as `P11_refund_register`), so the
remaining gate is the owner's explicit go/no-go on the `P11 -> P4 -> P5 -> P6` sequence, not an open question.

## Rollback — three questions (evidence: `RECOVERY_MATRIX.md`)
* **Disable future access:** restore the backed-up `routes.php` → route 404 and the capability turns off in
  the same step. **2026-09-25 reconfirmed**: the live frontend is the capability-aware P10 candidate (not
  7G4), so this claim now holds without qualification — see the status note above for the historical caveat
  this replaces.
* **Restore compatible code:** the code is P3's; see the P3 manifest for going below P3 (and, for P6, the asymmetry above).
* **Business data already written:** **not undone by any rollback.** Closures / returns (stock) / releases are permanent facts by design (no reverse route); correcting one is a reviewed, scoped DB fix from a scratch restore — `docs/OPERATIONS.md`. Guarded schema rollbacks refuse while such rows exist. Risk: low for the route; the consequence of the first real use is permanent, so QA it with a genuine event only.
