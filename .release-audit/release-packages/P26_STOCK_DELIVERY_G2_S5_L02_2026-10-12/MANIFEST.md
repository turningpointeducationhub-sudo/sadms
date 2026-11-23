# P26 — Stock and delivery: double restock after cancellation (G2), stock-movement direction (S5), office follow-up after a first-trip "Cancel Delivery" (L-02)

**Status: PREPARED AND TESTED LOCALLY — NOT DEPLOYED, NOT APPROVED.** Prepared 2026-10-12. Scope: **sadms.shop only.**
Deploy only on the owner's explicit approval. Independent of P25 (no shared file); either may go first. Since the 2026-10-12 review, steps 1 and 6 accept P25's
files when they are exactly P25's packaged form, all together (`backend/COMPANION_DEPLOYED_SRC.sha256`). Both orders were
rehearsed, with rollbacks in either order (§R).

| Layer | Change |
|---|---|
| Backend | 5 files (`backend/DEPLOY_FILES.sha256`): `src/Domain/OrderService.php`, `src/Domain/DeliveryReconciliationService.php`, `src/Domain/VehiclePlanService.php`, `src/Domain/DeliveryReturnService.php`, `src/Http/Controllers/ProductController.php` |
| Frontend | 2 source files (`frontend/src_patches/`): `DeliveryReconciliationSection.tsx`, `ProductsPage.tsx` → build `index.html` **8d4902b0…**, 60 new assets (`frontend/NEW_ASSETS.txt`) |
| Database | no migration, no data change |

Baseline: production after P24 — `src/` = `backend/EXPECTED_PRODUCTION_SRC.sha256` (97 files), frontend `index.html`
**77d24c99…**. Built in `.release-audit/work/P26_stock_delivery/tree` (copy of the P24 tree). Build reproducibility:
the unmodified P24 tree rebuilds byte-for-byte to the live 77d24c99… (all 79 files and maps) **only with**
`VITE_API_URL=https://sadms.shop/api/v1`; the tree's own `apps/web/.env` points at `http://localhost:4000` and must never
be used for a production build. P26 was built with the production value and contains no `localhost` reference.
Nothing in production was accessed while preparing this package.

## 1. Findings, reproduced on the deployed code

Harness `tests_not_deployed/repro_findings.php` (real API of the P24 tree, local, fictional data);
`evidence/baseline_P24.log`. Checks state the **correct** behaviour, so FAIL = defect reproduced.

| | Reproduced on P24 | Cause |
|---|---|---|
| **G2** | First-trip Cancel Delivery → admin cancels the order (stock back to 100/50, correct) → "Receive Rejected Return" RESTOCK of the same goods → **200**, stock **110/54**. Retry and simultaneous cancel + return (3 of 5 rounds both succeeded) gave the same double count. | Cancelling a dispatched order credits the **full** ordered quantity (`OrderService::restoreStock()`); its guard refuses a cancellation *after* a return, but `DeliveryReturnService::receiveReturn()` never checked for a return *after* a cancellation. |
| **S5** | `DAMAGE` with quantity **+5** → **200**, stock 100 → **105**. Also accepted: PURCHASE −5, RETURN −1, quantity 0. | `adjustStock()` validates the type and the resulting balance only; the type never constrains the sign. Screen convention (hint "Positive to add stock, negative to remove it"): the quantity is signed and **Damage / loss is negative**. |
| **L-02** | First-trip Cancel Delivery, trip completed → "Close Remaining Quantity" and "Release Remaining for Re-planning" both **409** ("Only an order that is OUT_FOR_DELIVERY…"); a new plan refuses the order (422, "dispatched"). Only exit: pressing "Out for Delivery" by hand. | See §2. |

### L-02 — intended state, explained before changing it

The P21 specification (owner-accepted, deployed 2026-10-02) defines **Cancel Delivery = this attempt only**: a FAILED
delivery event, every quantity PENDING_RETURN, **no order status change**, no stock / invoice / payment change, **no
order cancellation**; the office then decides in Delivery Reconciliation — *receive return → close + credit note, or
release for redelivery* (P21 MANIFEST, question 6). The code implements the attempt exactly so
(`DriverPortalService`: "FAILED (zero delivered): no transition() call at all"). The defect is that both office
decisions require OUT_FOR_DELIVERY, a status a first trip that delivered nothing never reaches; so the specified
follow-up was impossible without a manual step the guide had to document as a workaround.

**Not changed:** the driver's attempt still changes nothing commercially (asserted), and it is never treated as a
cancellation of the order. **Changed:** Close Remaining Quantity and Release for Re-planning now also accept an order
that is DISPATCHED **and has at least one recorded delivery attempt**, under the same trip rules as before (close: not
on a DRAFT/PLANNED/DISPATCHED plan; release: plan COMPLETED). As its first write, inside the office action's own
transaction, the order takes the DISPATCHED → OUT_FOR_DELIVERY step — the exact manual workaround, through the
unchanged `OrderService::transition()` (same history row and notification), rolled back if the action fails. Re-planning
then works unchanged (it recognises a released order by OUT_FOR_DELIVERY). A DISPATCHED order with **no** attempt is
unaffected.

## 2. Fixes (smallest local change)

| | File | Change |
|---|---|---|
| G2 | `DeliveryReturnService::receiveReturn()` | after the idempotent-replay lookup, under the order-row lock: order CANCELLED → **409** "This order was cancelled and its full quantity was already returned to stock by the cancellation. Nothing can be returned against it again. Record damaged or missing goods as a stock adjustment instead." (RESTOCK and WRITTEN_OFF alike) |
| G2 | `DeliveryReconciliationSection.tsx` | "Receive Rejected Return" hidden on a CANCELLED order, with that explanation shown instead |
| S5 | `ProductController::adjustStock()` | PURCHASE and RETURN must be > 0, DAMAGE < 0, ADJUSTMENT either; 0 refused for all — **422** on the quantity field |
| S5 | `ProductsPage.tsx` | labels "Damage / loss (stock out)", "Return (stock in)"; hint states the rule |
| L-02 | `OrderService` | `isDispatchedWithAttempt()`, `advanceAttemptedDispatch()` |
| L-02 | `DeliveryReconciliationService::closeRemaining()`, `VehiclePlanService::releaseForReplan()` | accept DISPATCHED + attempt; advance after the trip precondition passes |
| L-02 | `DeliveryReconciliationSection.tsx` | Close / Release buttons also shown for DISPATCHED + attempt (Release: resolution OPEN) |

## 3. Stock effects and permissions

* **G2:** removes the second credit. Cancellation itself is unchanged (still restores the full ordered quantity once).
  A return recorded **before** a cancellation still makes the cancellation refuse (existing guard) — so the two can
  never both apply. Concurrency: both paths lock the same order row; asserted over repeated simultaneous rounds.
* **S5:** removes the wrong-direction movements; correct entries behave exactly as before (incl. "below zero" refusal).
* **L-02:** no stock effect: closing never moves stock; re-planning takes stock again only for goods that were restocked
  (unchanged RETURN_REDISPATCH rule, asserted: 100 → 90 on re-dispatch).
* **Permissions:** all three actions remain **Super Admin only**; no role gains or loses a route.

## 4. Recovery considerations

* A cancelled order that still shows goods "pending return" can no longer be "returned". If goods physically came back
  damaged or missing, record it as a stock adjustment (Damage / loss, negative) with a remark naming the order.
* Past double restocks (G2) and wrong-direction movements (S5) are **not** touched by this package; see
  `../FINDINGS_HISTORICAL_IMPACT_PLAN_2026-10-12/` (read-only plan, not run).
* L-02 backlog: after deployment, existing stuck orders can be processed from Delivery Reconciliation once their trip
  is completed.

## 5. Tests

| | Result | Evidence |
|---|---|---|
| New backend suite `test_stock_delivery_remediation.php` (real HTTP, own DB) | **35/35** on P26; fails on unmodified P24 (G2, S5, then L-02 setup refused) | `evidence/new_tests_against_baseline_P24.log` |
| Harness G2 + S5 + L-02 (30 checks) | P24: **19 FAIL** (G2 6, S5 8 — some after the first wrong +5 — L-02 5); P26: **30/30** | `evidence/baseline_P24.log`, `evidence/candidate_P26.log` |
| Full backend suite (PHP 8.2, MariaDB 11.8 container) | **80/81 files**, per-file counts identical to the P24 record + the new suite | `evidence/backend_full_P26.log` |
| — the 1 failing file | `test_ca_sales_export.php` 42 passed, 1 failed — identical on P24, P25, P26 (assertion of the undeployed GST package) | `evidence/ca_export_test_clean_db_comparison.log` |
| — a first full run | had 2 more failures caused by my own parallel test runs stopping its servers; both files re-run in isolation: 46/46 and 22/22 on P26 and on P24 | `evidence/backend_full_P26_run1_disturbed.log`, `evidence/driver_suites_isolated_rerun.log` |
| Frontend `tsc --noEmit` / vitest | clean / **933/933** (P24 928 + 5 new) | `evidence/frontend_tsc_P26.log`, `evidence/frontend_vitest_P26.log` |
| New frontend tests on the P24 screen code | the 2 behaviour tests fail as expected; 3 guards of unchanged behaviour pass | `evidence/frontend_new_tests_against_baseline_P24.log` |
| P25 + P26 together | harness **51/51**; full suite **81/82** (same single CA-export assertion) | `evidence/combined_P25_P26.log`, `evidence/backend_full_combined_P25_P26.log` |
 Deployment rehearsal (simulated server: PHP 8.2.33 image, production layout + recorded P24 files and live build, 30-row ledger) | preflight ALL PASS (60 new assets, 0 clashes); frontend-before-backend refused; backup → backend → frontend (8d4902b0…) → server check ALL PASS; rollback restored 77d24c99… and the five baseline files; redeploy ALL PASS | `evidence/rehearsal_P26.log` |

Adjacent workflows verified: restock while DISPATCHED and its replay; cancel refused after a return; partial
delivery + restock (90 → 94); full re-plan cycle to DELIVERED; credit note → CREDITED after a close; a refused close
rolls back the status step; close replay creates nothing twice; stock below zero still refused; orders without an
attempt unchanged.

## 6. Deployment (owner approval required)

Upload this folder to `~/release_staging/`, then on the server:

1. `bash tools/1_preflight_readonly.sh` — all PASS (also prints two INFO counts: cancelled orders still showing
   pending returns, and DISPATCHED orders with a recorded attempt; and whether P25 is installed).
2. `bash tools/2_backup_before_release.sh` → note the backup directory.
3. *(no step 3: no migration)*
4. `bash tools/4_install_backend.sh` — **backend first** (OrderService before the two services that call it).
5. `bash tools/5_install_frontend.sh` — refuses unless step 4 is installed; assets first, `index.html` last.
6. `bash tools/6_post_deploy_server_check.sh <backup dir>` — all PASS.
7. Owner checks (no live transactions needed): Products → Add stock shows the new hint; an order that is cancelled and
   still shows a pending return shows the explanation instead of "Receive Rejected Return".

## 7. Rollback and its limits

`bash tools/9_rollback.sh <backup dir>` — `index.html` first, then the five backend files in reverse order. No
database change to undo. **Limits:** closures, releases and their OUT_FOR_DELIVERY step made while P26 was live stay —
they are valid states under the P24 code (identical to the manual workaround); stock movements recorded meanwhile stay
(they are correct ones). The 60 new assets stay on disk, unreferenced and harmless.

## 8. Business decisions

* **None blocks the package.** L-02 implements the follow-up the owner accepted in P21 (question 6) without changing
  what the driver's Cancel Delivery does.
* S5 now also refuses PURCHASE/RETURN with a negative quantity and any zero quantity (same defect class: the movement
  type contradicting the stock change). If the owner prefers to restrict only Damage / loss, that is a one-line change.
* Optional, separately: whether a DISPATCHED order whose trip was completed **without any recorded attempt** should
  also be closable/re-plannable (unchanged here; still needs the manual "Out for Delivery").

## R. Review 2026-10-12 (scope unchanged; deployed files unchanged)

* **Rule confirmed:** Purchase and Return > 0, Damage / loss < 0, Adjustment either sign, 0 refused (422).
* **Supplement** `tests_not_deployed/backend/test_p26_review_supplement.php`: **32/32 on P26**
  (`evidence/review_supplement_P26.log`). On P24 the cancel-first races double-credit and the L-02 cases cannot start
  (`evidence/review_supplement_P24_baseline.log`).
  1. *Cancel then return:* main suite (full, retry, partial, write-off → 409, stock once).
  2. *Return then cancel:* partial restock, full restock, full write-off, partial write-off and partial closure. Each
     one makes the cancellation refuse (409), with no "cancelled after dispatch" credit, and stock moves exactly once.
     This is the existing P24 guard, now asserted.
  3. *Concurrency:* **evidence gap corrected.** The earlier "simultaneous" rounds ran on a one-worker PHP server, so the
     requests never truly overlapped at the database. Re-tested with 4 workers and the order row held. Both requests
     were confirmed waiting on the lock at the same time (`innodb_trx` LOCK WAIT = 2), then the lock was released, in
     both orders × RESTOCK/WRITTEN_OFF. Whoever is first in line wins and the other gets 409; stock ends 100/50 (90/46
     when a write-off wins). On P24, cancel-first gave both 200 and stock 110/54.
  4. *L-02 preconditions:* another tenant's admin gets 404 with no row written. An executive gets 403. A plan the order
     is not on gets 404. A trip still running gets 409 (main suite). An order with no attempt gets 409 (main suite). A
     fully DELIVERED order gets 409 for both actions. A fully closed order gets 422 on a further close and 409 on
     release. Release with goods still pending return is allowed (as for OUT_FOR_DELIVERY in P24), but re-planning those
     goods stays refused (409) and stock is unchanged.
  5. *Rollback:* a fault injected after the internal status step (first closure row, second closure row, plan
     membership update) gives 5xx. The order row is byte-identical and every table's row count is unchanged (no
     history, notification, closure or audit row). The same request then succeeds once. Audit writes are best-effort by
     P24 design, so they are not a failure point.
* **Gap found and fixed (tooling only):** see the P25 manifest §R. Steps 1 and 6 now accept P25's two `src` files in
  exactly their packaged form. `evidence/rehearsal_combined_P25_P26.log`.
* **Live-baseline requirements:** `src/` = P24's 97 files, except P25's two controllers in exactly P25's packaged form.
  The five replaced files are at the P24 hashes listed in step 1. `public_html/index.html` 77d24c99…, 60 new asset
  names free, PHP 8.2, ledger 30 rows.

## A. Approval wording (owner)

> **I approve deployment of P26_STOCK_DELIVERY_G2_S5_L02_2026-10-12 to sadms.shop: the five backend files OrderService.php (1227d3dd), DeliveryReconciliationService.php (2cf8b9dd), VehiclePlanService.php (e906d89f), DeliveryReturnService.php (a08eaf1a) and ProductController.php (6fbc43f7), and the frontend build index.html 8d4902b0. Returns against a cancelled order are refused. Stock entries must match their type: Purchase and Return positive, Damage / loss negative, Adjustment either sign, zero refused. After a completed trip, the office may close or release an order whose delivery was attempted but not accepted. Backup first, backend before frontend, follow the package steps in order, stop and roll back on any failed check. Do not change coupgrade.com.**
