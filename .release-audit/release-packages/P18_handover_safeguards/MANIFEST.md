# P18 — Handover safeguards (OBS-1, OBS-10, OBS-2)

**Status: FIXED LOCALLY, NOT DEPLOYED.** Prepared 2026-09-29. The rules below are **proposals for client review**; the
client has not accepted them. No production file, data, schedule or setting was changed. Nothing committed or pushed.

Baseline = production on 2026-09-29 (hashes in `BASELINE_SHA256SUMS`, identical to the live server files read that
morning: routes `c5aaa4d0…`, OrderController `028b64d3…`). The working tree `~/Downloads/sfa-oms` now carries these
changes, so it **no longer equals production** for the 6 files below until P18 is deployed or reverted.
The verified source archive `~/SADMS_Recovery/2026-09-29/…_r3.tar.gz` is unchanged (pre-P18).

## Files (backend only; no migration, no frontend source change)

| File | Change | +/− lines |
|---|---|---|
| `src/routes.php` | OBS-1: nine order-data read routes change from `['*']` to `['SUPER_ADMIN','SALES_EXECUTIVE','RETAILER']` | +12 −9 |
| `src/Core/Auth.php` | OBS-1: `orderScope()` — explicit SUPER_ADMIN branch; any other role gets `AND 1 = 0` (default-deny) | +4 −1 |
| `src/Domain/OrderFilter.php` | OBS-1: same default-deny for report/export filters | +4 −0 |
| `src/Domain/OrderStatus.php` | OBS-10: `FIELD_CANCELLABLE_FROM = PENDING, APPROVED, PACKED`; `allowedFor(role, status, hasInvoice)` | +26 −0 |
| `src/Domain/OrderService.php` | OBS-10 guard (under the order row lock): Sales Executive/Retailer cancellation refused (403) unless status is Pending/Approved/Packed **and** no invoice row exists. OBS-2 guard: a whole-order `DELIVERED` (not the item-level driver path) refused (409) when item-level delivery rows exist; new `hasItemLevelDelivery()` | +35 −0 |
| `src/Http/Controllers/OrderController.php` | `allowedTransitions` = what this role may actually request (via `allowedFor`), minus `DELIVERED` when item-level deliveries exist — the Order details buttons follow automatically | +7 −1 |

Tests added: `apps/api-php/test_handover_safeguards.php` (+ `_router.php`), `apps/web/test/OrderDetailPage.roleActions.test.tsx`.
Tests updated (they encoded the old behaviour; originals in `baseline_tests/`): `test_delivery6e3b.php` (+ router: retailer identity header), `test_document_credit_note.php` check 32.
Copies in `tests/`; exact files in `files/`; unified diffs in `patches/`; checksums in `SHA256SUMS`.

## Behaviour after P18

| Who | Before | After |
|---|---|---|
| Driver | Could read every order, invoice/bill/challan PDF, payment and the sales report | 403 on those 9 routes. Driver Portal (own trips, arrival, delivery, proof photos), notifications, live events, sign-in and password change unchanged |
| Sales Executive / Retailer | Could cancel own orders in any status before Delivered (stock restored, invoice left issued); saw forward buttons the server refused | May cancel own orders only while Pending/Approved/Packed and not invoiced; after that 403 "…ask the office"; no refused buttons shown |
| Super Admin | Could press Delivered on a partially delivered order (double counting) | Refused with a message pointing to Delivery Reconciliation; button hidden. All other admin actions unchanged, **including cancelling after dispatch** |
| Driver whole-order delivery request (API without item quantities) on a partially delivered order | Double counted | Refused (409). The current driver screen always sends item quantities, so it is unaffected |

## Remaining paths and gaps (reported, not redesigned)

* **Super Admin cancellation after dispatch still restores the full stock and leaves the tax invoice issued** (157 historical cases). Only three code paths ever add stock back: order cancellation (`OrderService::restoreStock`), Receive Rejected Return → RESTOCK, and manual stock adjustment. Vehicle-plan cancel/remove never touch stock.
* **Closed shortfall never completes an order.** After Close Remaining Quantity the order stays Out for Delivery permanently (it was so before P18 as well; P18 only removes the double-counting manual escape). Proposed separate change (needs a client decision on the incentive basis): when delivered + closed quantity equals ordered for every line, move the order to DELIVERED through `transition(..., skipDeliveredFinancials: true)` so no value is re-credited; decide whether incentives should then count delivered quantity only (IncentiveEngine currently sums ordered `order_items` of Delivered orders).
* **Incentive definition inconsistency:** fully delivered orders count ordered = delivered quantity (consistent); partially delivered + closed orders count nothing; manual-Delivered orders (pre-P18, 0 cases with item-level rows in production) would have counted the full ordered quantity.
* Order placement still has no duplicate-submission key (OBS-4), unchanged.

## Proposal (not implemented): driver access to documents of its own trips

The current driver screens do **not** request invoices, bills or challans (they call only `/driver/*`, `/evidence/{id}/view`, `/notifications`, `/events`, `/auth/*`). If the client wants drivers to open them:
1. New DRIVER-only routes `GET /driver/vehicle-plans/{planId}/orders/{orderId}/challan.pdf` (and `invoice.pdf` if wanted).
2. Authorise inside the handler: plan in the driver's tenant, `vehicle_plans.driver_id` = the signed-in driver, plan status DISPATCHED (optionally COMPLETED within N days), order is an active (not removed) member of that plan; otherwise one uniform 404.
3. Reuse `DocumentBuilder` exactly as `DocumentController` does (invoice from its frozen snapshot); audit each print with the driver as actor.
4. Tests: own trip 200; other driver's trip, other tenant, removed membership, non-dispatched plan, unrelated order → 404; the nine general routes stay 403.
5. Decision needed: which documents (challan only, or invoice too), and whether prices should be visible to drivers.

## Verification (2026-09-29, local only)

| Test | Result |
|---|---|
| `test_handover_safeguards.php` on the patched tree | **108 passed, 0 failed** |
| Same test on the production baseline (negative control) | 57 passed, **51 failed** — exactly the OBS-1/10/2 checks (+ consequent A5/A6) |
| Full backend suite `scripts/run_backend_tests.sh` (sequential, local PHP 8.5 / MySQL 9) | 75 files: **73 passed, 2 failed**, 1,522 assertions passed. The 2 failures asserted the old behaviour (a Driver used as the example order reader; document routes expected as `['*']`); after updating those assertions both pass (14/14, 33/33). `evidence/backend_suite_full.txt`, `evidence/backend_rerun_updated_tests.txt` |
| Frontend `vitest run` + `tsc --noEmit` | **72 files, 878/878** (incl. new `OrderDetailPage.roleActions.test.tsx` 4/4); `tsc` clean |
| PHP 8.2.33 + MariaDB 11.8.9 rehearsal (production stack, Docker, ARM build) | **72/72 affected files pass, 1,487 assertions** (the 3 unrelated files — company logo, phone validation, stock movement types — not run). `evidence/rehearsal_php82_mariadb118.txt` |
| Six-step swap, every intermediate state (P18 scenario after each file) | No HTTP 500 / fatal in any state; wrong order (controller first) → 6 × HTTP 500. `evidence/staged_swap_intermediate_states.txt` |
| `post_deploy_readonly_check.sh` on synthetic data | 23/23. `evidence/post_deploy_check_on_synthetic_data.txt` |
| Authenticated production check | **Not done** (nothing deployed) |

## Proposed deployment procedure (for review; follows docs/DEPLOYMENT.md "Backend")

Pre-requisites: client approval of the three rules; decision on driver documents; a quiet period; SSH access.
1. **Preflight (read-only):** hash the 6 production files; each must equal `BASELINE_SHA256SUMS`. Any mismatch → stop.
2. Optionally run `test_handover_safeguards.php` + the full suite on the PHP 8.2 / MariaDB 11.8 rehearsal image.
3. **Backup:** `~/sadms_release_backups/pre_p18_<UTC>/` — copy the 6 files with modes, `BACKUP_SHA256SUMS`, record live `index.html` and routes hashes. No database dump is required (no schema or data change) but take one if the reviewer prefers.
4. **Upload** the 6 files from `files/` to staging names beside their targets; verify SHA-256 against `SHA256SUMS`; `php -l` each on the server.
5. **Switch** with `mv` (atomic per file) in the **tested dependency order with pauses** (server opcache re-reads each file on its own ≤ 2 s timer): (a) `OrderStatus.php` → wait ≥ 5 s; (b) `OrderService.php`, `Auth.php`, `OrderFilter.php` → wait ≥ 5 s; (c) `OrderController.php` → wait ≥ 5 s → `routes.php`. Never swap `OrderController.php` before (a)/(b) — tested to cause HTTP 500.
6. **Verify (read-only):** `GET /api/v1/auth/me` → 401 JSON; `GET /api/v1/orders` without token → 401; site `/` 200; error log quiet for 10 minutes; lint all `src` files.
7. **Owner authenticated checks** (`post_deploy_readonly_check.sh` for Super Admin + Driver; browser checks for other roles — see `HANDOVER/RELEASE_READINESS_P18.md` §6): driver — My Deliveries works, the Orders URL shows "Access denied"/403; executive — cancel a *genuinely unwanted* Pending order only if one exists, a dispatched order shows no Cancel; admin — a normal order still moves through all statuses. Never create test orders on production.
8. Record in `DEPLOYMENT_LOG.md`.

**Rollback:** restore the 6 backed-up files by staged atomic rename in the **reverse** order with the same pauses: `routes.php` → `OrderController.php` → `OrderFilter.php`, `Auth.php`, `OrderService.php` → `OrderStatus.php` (no data migration to undo). Rollback re-opens OBS-1/2/10; data written while P18 was live is unaffected because P18 writes no data.
