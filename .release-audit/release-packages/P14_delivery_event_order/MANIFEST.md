# P14 — Delivery-event order (latest attempt is the one recorded last)

**Status: DEPLOYED 2026-09-27** (server UTC: M9 17:08:15Z, ledger row 27 · PHP 17:09:20Z), verified read-only — see
`DEPLOYMENT_LOG.md` "P14". Backup/kit: `~/sadms_release_backups/pre_p14_20260927_165159Z/`. No business row changed;
no delivery attempt created. Owner authenticated QA pending (see below).

## Root cause

`test_delivery6c.php` check 6 records three Failed attempts on one order and expects the third to be reported as the
latest. It intermittently reported the first or second. The test's expectation is correct; the application was wrong:

* `delivery_events.created_at` is DATETIME(3). Attempts recorded in the same millisecond tie.
* Every reader ordered by `created_at` only (undefined order among ties) or `created_at, id` (`id` = random UUID v4).
  The latter is *stable* but not *true*: it picks whichever attempt got the larger random id.
* Consumers affected: the admin "latest attempt" badge and exception count (`VehiclePlanController`, batched
  classifier input), plan detail `latestEvent`, the delivery-history list, the driver's own latest attempt
  (`DriverPortalService`), Delivery Reconciliation attempt history, POD evidence ordering, and the trip
  **completion snapshot** (`VehiclePlanService::complete()`) — the last one is persisted.

Real-world likelihood is low (two submissions for one order within 1 ms — e.g. a double-tap retry with a different
idempotency key, or two devices), and **production has 0 such ties today** (10 events, 5 with an order, one order
with 2 events, 0 same-order or same-plan created_at ties, all with sub-second precision; read-only 2026-09-27).

## The fix

* **M9** (additive): `delivery_events.order_event_seq INT UNSIGNED NULL` + `UNIQUE (order_id, order_event_seq)`.
* **Writer** (`DriverPortalService`, 3 order-event inserts: legacy deliver, quantity-aware deliver, fail/skip):
  `order_event_seq = MAX(order_event_seq)+1` for the order, computed inside the transaction that already holds the
  plan row lock and the order row lock, so attempts on one order are serialized and the number is their true
  recording order. The unique key is a backstop. `created_at` is assigned by the database in the same locked
  statement, so it can never contradict the number. The ARRIVED (stop-level, no order) insert is unchanged.
* **Readers** (9 queries): `ORDER BY created_at, order_event_seq, id` (same direction throughout). Time stays the
  primary order — distinct timestamps behave exactly as before; the number only decides true ties; `id` remains only
  as a final deterministic fallback for legacy rows.
* **No historical ordering is invented:** existing rows keep `NULL`. Their `created_at` values are already distinct
  (no ties in production), so they remain correctly ordered by time.

Untouched: P6 release/replan ordering (`vehicle_plan_orders.released_for_replan_at`), stock movements, invoices,
credit notes, refunds, payments, routes, frontend, capabilities, company settings, backups, retailer balances.
No response shape changes; no frontend build.

## Baseline (live, read-only 2026-09-27; = P6 tree, routes `c5aaa4d0…`)

| Live file | sha256 |
|---|---|
| `src/Domain/DriverPortalService.php` | `30ac0d520a666aed5bf484d4d79670e9094b5593b7c341fe7b77442e5a60b0a4` |
| `src/Http/Controllers/VehiclePlanController.php` | `098e0528f3496b78d2da272be2fba317a301bc907578c550c89f9114d3ff63fd` |
| `src/Domain/DeliveryReconciliationService.php` | `304dad071d97f3ed34c79889162d12937f34ce90a97f28b49ed07969f42d2578` |
| `src/Domain/PodEvidenceService.php` | `6e7400b5e1b96e70195424807e2df8b2fe2e7aedcb0763a514a55f92f88c298b` |
| `src/Domain/VehiclePlanService.php` | `41f68a5352114c273282f3964d13c09608056021cb6a7c038fc37a9652742854` |
| untouched: `src/Domain/DeliveryProgressClassifier.php` | `67988d1d05e8f235b93440b5855181d31ce9e1c238717251dedc648cd47de7e1` |

## Inventory

| File | sha256 | Change |
|---|---|---|
| `files/database/migrations/2026_09_27_delivery_events_order_sequence.sql` (M9) | `be451347b8397fdd9bdcbaabf002ebede2e30c90a126573c81fe7403e89e78f7` | add column + unique key; no row updated |
| `files/database/migrations/…order_sequence.ROLLBACK.sql` | `c8e7b508bae2f8f025614455fd92c2d15dd570f16385ed921079104b205dbd0a` | count check; DROP commented out |
| `files/src/Domain/DriverPortalService.php` | `b16a7efa9003b8ebef16bf273f4c7f0487560eaa492d76999bd1d2644f9856ca` | writer (3 inserts + `nextOrderEventSeq()`), 2 readers |
| `files/src/Http/Controllers/VehiclePlanController.php` | `d3b77b509d45a504fcf78ab67d70089b2b013cb66c597dd98e61be1d700f222c` | 1 reader (progress badge) |
| `files/src/Domain/DeliveryReconciliationService.php` | `384d91deeac062c6148f8342563ad8f52af555806f6b37f4bac989b71b4f2d65` | 1 reader (attempt history) |
| `files/src/Domain/PodEvidenceService.php` | `7bed582d8bfee616282f4bfaf90171f7a5f01d417f70678973cf1cd611c020e3` | 2 readers |
| `files/src/Domain/VehiclePlanService.php` | `45dff63a9189150c5ad618305860017c87c3366fa4523f6cf3de64cadb69b800` | 3 readers (completion snapshot, detail latestEvent, history list) |
| `patches/*.diff_from_live_c5aaa4d0` | — | each verified to reproduce `files/` exactly from the live copy |
| `tests/test_delivery_event_ordering.php` (new) + updated test schema files | — | test-only; not deployed |

## Verification

* **Deterministic reproduction** — `test_delivery_event_ordering.php` (9 checks): forces a same-millisecond tie and
  rewrites ids so the attempt recorded **last** has the **smallest** id (the old rule is asserted to pick the wrong
  one), then checks every consumer over real HTTP / service calls: admin badge + exception count, history list
  (newest first), driver view, reconciliation attempts, completion snapshot, quantity-aware delivery after a failure;
  distinct timestamps; legacy NULL rows; **two simultaneous real HTTP Failed submissions** (both 200, numbers 1 and 2,
  badge = the one committed second); DB rejects a duplicate number; 30 repeated tie runs.
* **Negative control** — same test against the five live files: **1/9** (only the distinct-timestamp case passes —
  i.e. normal behaviour is unchanged); the tie cases report `SHOP_CLOSED` instead of the last attempt.
* `test_delivery6c.php` 15 consecutive runs 17/17 each.
* **Full regression:** local PHP 8.5 + MySQL 9.7 — 73/73 files, 1,410 assertions + 5/5 concurrency suites (25);
  PHP 8.2.33 + MariaDB 11.8.9 — 73/73, 1,410 + 5/5 (25). `evidence/`.
* **M9 rehearsed on a copy of the production database** (pre-P6 dump 2026-09-26 20:33Z, hash-verified against the
  server checksum; `delivery_events` unchanged since) in MariaDB 11.8.9: applied in 0.07 s; fingerprint of all
  original columns of all 10 rows identical before/after; rollback → table CHECKSUM identical to the original;
  re-apply clean. The copy was dropped and the dump deleted afterwards.

## Deployment (executed as written, 2026-09-27 — see DEPLOYMENT_LOG.md)

1. Verify the baseline table (drift → STOP). Back up the 5 PHP files and the DB (restore-verified), as for P12.
2. **M9 first.** Confirm the column + key exist and `SELECT COUNT(*) FROM delivery_events` is unchanged. The old code
   ignores the column (nullable, not referenced) — this intermediate state is safe indefinitely.
3. PHP files, each staged + atomic rename, in this order: `DriverPortalService` (writer) → `VehiclePlanService` →
   `VehiclePlanController` → `DeliveryReconciliationService` → `PodEvidenceService`. Every intermediate state works:
   readers and writer only need the column, which M9 already added.
4. Read-only checks: plan list/detail, driver My Deliveries and Delivery Reconciliation load; hashes = inventory;
   `SELECT COUNT(*) FROM delivery_events WHERE order_event_seq IS NOT NULL` = 0 until the next real attempt.

No routes, frontend, cron, capability or settings change. P4/P5/P6 enablement is unaffected.

## Recovery (clarified before deployment, 2026-09-27)

* **Reverting the code brings the defect back.** The pre-P14 files order same-millisecond attempts arbitrarily /
  by random id again, for every screen listed under "Root cause". A code revert is a way out of an unexpected P14
  problem, not a neutral state.
* **Code rollback is always compatible:** restore the 5 backed-up PHP files (reverse order: PodEvidenceService,
  DeliveryReconciliationService, VehiclePlanController, VehiclePlanService, DriverPortalService — each staged +
  atomic rename). Old code neither writes nor reads the column; its inserts simply leave it NULL.
* **Rollback keeps M9 and every recorded attempt number.** Do NOT drop the column or the key as part of a rollback:
  the numbers are the only record of the true order of same-millisecond attempts and cannot be reconstructed later.
  The ROLLBACK file's count query may be run for information; its commented DROP is **not** a rollback step (it would
  only ever be a separate, explicitly approved schema clean-up, after confirming no number is needed).
* Redeploying P14 later continues each order's numbering from its highest recorded number (MAX+1).
* Known edge after a rollback-and-redeploy cycle: an event written by the old code (NULL number) that ties to the
  millisecond with a numbered event on the same order sorts as the earlier one. Unreachable without both a rollback
  and a same-millisecond tie on one order.
* Never restore the database dump over later work.

## Separate, test-only (no release)

`../TESTONLY_godown_fixture_2026-09-27/` — `test_godown_controller.php` check 35 fixture fix. Not part of P14 and
not deployed anywhere: tests are not shipped to production.

## Owner read-only QA (no transactions)

1. **Vehicle Plans** → open a dispatched plan: loads; each order's latest-attempt badge and the delivery history look
   as before (production has no same-millisecond attempts, so nothing should change visibly).
2. **Driver → My Deliveries** → open the trip: loads as before (look only).
3. An order with delivery history → **Delivery Reconciliation**: attempts listed oldest → newest as before.
