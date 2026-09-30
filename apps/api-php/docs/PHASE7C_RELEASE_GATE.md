# Phase 7C — Quantity-Level Partial Delivery: Release Gate

Release-gate review only. Nothing in this document has been executed
against production. No deploy has happened.

## 1. Production drift check

SHA-256 comparison, local vs. production, fetched fresh this gate:

| File | Status |
|---|---|
| `src/Domain/OrderService.php` | Production: 651 lines, zero Phase 7C markers. Local: 776 lines. Delta matches exactly the two known edits (transition() signature/closure/DELIVERED-branch guard + new creditDeliveredQuantities() method). |
| `src/Domain/DriverPortalService.php` | Production: 1161 lines, zero Phase 7C markers. Local: 1530 lines. Delta matches exactly the known additions. |
| `src/Http/Controllers/DriverPortalController.php` | Production: 122 lines, zero Phase 7C markers. Local: 141 lines. |
| `src/Domain/DeliveryItemProgressService.php` | **Confirmed absent from production** (`ls` → No such file or directory) — created in Phase 7B, never deployed (7B was database-only). **Must be included in the Phase 7C deploy or every quantity-aware request will fatal at runtime** (`Class "App\Domain\DeliveryItemProgressService" not found") — legacy/no-items requests are unaffected either way, since that code path never references the class. This exact failure mode was reproduced and fixed once already, in this session's own HTTP concurrency test infrastructure. |

Protected files — SHA-256 identical, local vs. production, byte-for-byte:

- `src/Domain/OrderStatus.php`
- `src/Domain/VehiclePlanService.php`
- `src/Domain/PaymentService.php`
- `src/Domain/PodEvidenceService.php`
- `src/Domain/Stock.php`

Zero drift on all five. No STOP condition triggered.

## 2. Production schema prerequisite

Fresh `SHOW CREATE TABLE`, re-verified this gate (not reused from the
Phase 7B/7C deploy turns):

- `delivery_event_items`: all 10 columns, `UNIQUE(delivery_event_id,
  order_item_id)`, all 4 CHECK constraints
  (`chk_delivery_event_items_qty_non_negative`,
  `_qty_within_ordered`, `_reason_pairing`, `_return_status_pairing`),
  all 3 FKs (tenant/event/order_item) — identical to the Phase 7B deploy
  gate's own verified schema.
- `credit_notes` / `credit_note_items`: identical, unchanged.
- Row counts: **0 / 0 / 0** — still completely empty, as expected (7C
  has not been deployed, nothing has written to them).

## 3. Legacy compatibility gate

Re-proven, fresh, this gate (test A + the full regression suite):

- A no-`items` request takes the legacy branch in `attemptDeliverOrder()`
  — statement-for-statement identical to the pre-Phase-7C code.
- `DISPATCHED -> OUT_FOR_DELIVERY -> DELIVERED` still chains through the
  same two unmodified `OrderService::transition()` calls.
- Full outstanding credit still fires exactly once (test A: the entire
  order's `total_amount` is credited in one increment).
- Full target credit still fires exactly once, including `ORDER_COUNT`
  (test A: `WEIGHT_KG`/`REVENUE` credited in full, `ORDER_COUNT` reaches
  exactly `1.000`).
- The response for a legacy call carries no `deliveryProgress`/`items`
  keys (test A asserts their explicit absence) — `presentQuantityAwareOutcome()`
  is only ever reached from the `items !== null` branches.
- Every one of the 13 pre-existing delivery-related suites (6A, 6B, 6B
  safety concurrency/financial, 6C, 6D, 6D2, 6D concurrency, 6E1 + its 3
  sibling suites, 6E3, 6E3A, 6E3B) passes at its original count.

## 4. Quantity-aware financial review

`OrderService::creditDeliveredQuantities()` re-read in full this gate.
Confirmed:

- Accepted value is computed solely from `order_items.line_total`
  (immutable) and quantities sourced from `delivery_event_items` — never
  from `retailers.outstanding_amount` (mutable).
- The telescoping formula (`round(lineTotal × cumulativeAfter /
  orderedQty) − round(lineTotal × cumulativeBefore / orderedQty)`) is
  fully deterministic — pure function of its inputs, no hidden state.
- Cumulative credit per item cannot exceed `line_total`: proven
  mathematically (cumulative-after only ever reaches exactly `line_total`
  when `cumulativeQtyAfter == orderedQty`, and the write path's own
  cumulative-validation already guarantees `cumulativeQtyAfter` can never
  exceed `orderedQty` — see section 7) and empirically (test I, this
  gate's GST1/GST2).
- Final cumulative credit equals the exact original `line_total` — proven
  in the original Phase 7C suite (test D, I) and **re-proven this gate
  against real GST-computed values** (see GST spot-check below).
- `retailers.outstanding_amount` is incremented only by the computed
  accepted value — no other write path touches it from this method.
- `REVENUE` and `WEIGHT_KG` targets increment proportionally (test J,
  this gate's GST1).
- `ORDER_COUNT` increments exactly once, only on `$isFinalCompletion`
  (test J).
- No call to any payment-status, invoice, stock, or credit-note code
  anywhere in this method — confirmed by direct reading, not inference.

### GST/discount/fractional spot-check (new this gate)

Closes the specific remaining risk flagged in the original Phase 7C
FINAL RETURN (whose own test fixtures deliberately used `tax_rate=0` for
hand-verification). `test_delivery7c_gate_gst.php` builds `order_items`
through the **real** `App\Support\Gst::line()` computation — the exact
function `OrderService::create()` itself calls — with:

- **GST1**: 18% GST (9% CGST + 9% SGST, intra-state), 10% discount,
  fractional quantity (7.500) and fractional unit price (₹133.33), split
  across **two** delivery attempts (4.5 then 3.0). Real computed
  `line_total = ₹1061.98`. Cumulative credit after both attempts:
  **₹1061.98 — exact match.**
- **GST2**: 12% GST + 1.5% cess, inter-state (IGST), fractional quantity
  (3.333), single-attempt full delivery. Cumulative credit: exact match
  to the real computed `line_total`.

Both passed. **GST_DISCOUNT_SPOTCHECK=PASSED.**

## 5. Full-completion double-credit proof

1. The final accepted increment is credited through
   `creditDeliveredQuantities()` — called unconditionally whenever
   `event_type === 'DELIVERED'`, **before** the status-transition calls.
2. `OrderService::transition(..., 'DELIVERED', ..., true)` — traced
   directly: the `$toStatus === 'DELIVERED'` branch wraps
   `creditTargets()`/`addOutstanding()` in `if
   (!$skipDeliveredFinancials)`; passing `true` skips both, unconditionally.
3. Order becomes DELIVERED exactly once — structurally guaranteed by
   `OrderStatus`'s unchanged transition graph (`DELIVERED => []`,
   terminal) — completely untouched by this phase (confirmed via the
   SHA-256 drift check, section 1).
4. `delivered_at` is set by the same unmodified line inside `transition()`
   regardless of the new parameter.
5. Cumulative financial credit equals the original commercial total
   exactly — proven in section 4.
6. No second financial credit occurs — proven directly by test B (single-
   attempt full delivery: exactly `total_amount` credited, once) and test
   D (two-attempt completion: the sum of both increments equals
   `line_total` exactly, with no excess). **Re-proven this gate under a
   genuine concurrency race** (`test_delivery7c_gate_extra.php`, check
   X2): two simultaneous requests each claiming the final remaining
   quantity — exactly one creates a new `delivery_event_items` row and
   one financial increment; the other, arriving after the order is
   already `DELIVERED`, hits the pre-existing (unmodified)
   "already-delivered" branch and performs zero new writes. Outstanding
   moved by exactly the one expected increment (`400.00`), never twice.

All existing callers that omit the 4th parameter (`VehiclePlanService`,
the generic Admin status endpoint, every pre-7C test) default to `false`
— confirmed both by the parameter's own default value and by the full
regression suite's unchanged pass counts (nothing about their behavior
could have changed without a visible test failure).

## 6. Zero-delivery / refusal path

Re-verified (test E, this gate unchanged): `event_type=FAILED`,
`delivery_event_items` still written (full rejected quantity,
`PENDING_RETURN`), order status left exactly as it was pre-attempt (no
`transition()` call at all), zero outstanding/target credit, remaining
quantity stays fully available (`remainingQty` unchanged). No new
`OrderStatus` value anywhere — confirmed via the section-1 drift check on
`OrderStatus.php` itself (byte-identical to production).

## 7. Partial path

Re-verified (tests C, H, this gate unchanged): `DISPATCHED ->
OUT_FOR_DELIVERY` fires correctly on the first attempt; a partial
attempt leaves the order at `OUT_FOR_DELIVERY` (never reaches
`DELIVERED`); cumulative delivered persists correctly across attempts
(test D); `rejected_qty` never reduces `remaining` (test C explicitly
asserts `remainingQty == 4`, not `0`, after a 6-delivered/4-rejected
attempt); stock untouched (test L); invoice untouched (no `raiseInvoice()`
call anywhere in the new code, confirmed by reading); payment untouched
(test K).

**Re-planning remaining quantity into a new vehicle plan remains
deferred to Phase 7E** — unchanged finding from the Phase 7C
pre-implementation audit (`VehiclePlanService.php`'s own
`ORDER_ELIGIBLE_STATUSES`/`active_order_id` membership rules were never
touched, confirmed by the section-1 byte-identical hash).

## 8. Idempotency and canonicalization

Re-verified (tests G1-G3 unchanged) plus one new check this gate:

- Item arrays sorted by `orderItemId` ascending before hashing
  (`assertAndNormalizeItemsPayload()`).
- Numeric values normalized via `Money::weight()` before both validation
  and hashing.
- Same logical payload, items reordered → identical fingerprint → replay
  (test G1: reordered-item replay returns the *same* `eventId`, zero new
  rows).
- Same key + changed quantity → 409 (test G2).
- Same key + changed reason → 409 (test G3).
- **Same key + changed POD exception field → 409** (new this gate, test
  X1) — closes the one idempotency case the original suite didn't
  explicitly exercise.

No regression to legacy idempotency — the underlying
`findIdempotentEvent()`/`assertFingerprintMatches()` mechanism itself is
completely unmodified; only the payload fed into `buildFingerprint()` is
extended.

## 9. Concurrency gate

Re-run fresh this gate, genuine concurrent HTTP requests throughout
(`php -S` + `PHP_CLI_SERVER_WORKERS=4` + `curl_multi`, the same
already-proven technique as `test_delivery6d_concurrency.php`):

- **Two partial submissions racing the same remaining quantity**
  (`test_delivery7c_concurrency.php`, check F): two simultaneous 8-of-10
  requests — exactly one succeeds, cumulative delivered never exceeds
  10.
- **Two different items on the same order** (check F2): no false
  conflict between unrelated items.
- **Final attempt racing another final attempt** (new this gate, check
  X2): two simultaneous requests each claiming the exact remaining
  quantity that would complete the order — exactly one creates a new row
  and one financial credit; cumulative delivered is exactly the ordered
  quantity, never exceeded; order reaches `DELIVERED` exactly once.
- **Admin cancellation racing partial delivery**: not built as a fresh
  HTTP race this gate — analytically proven instead, from the same
  evidence the Phase 7C pre-implementation audit already established:
  `OrderService::transition()` locks the identical `orders` row first
  (unchanged, confirmed via the section-1 hash), so any concurrent
  Admin-cancellation path (which also flows through `transition()`) is
  serialized by the same lock a delivery attempt already takes. This is
  the same lock every other order-status-changing path in this codebase
  has always used — not a new interaction this phase introduces.
- **Plan completion racing partial delivery**: not built as a fresh HTTP
  race this gate — analytically proven instead: `attemptComplete()`
  locks `vehicle_plans` then member `orders` (confirmed unchanged,
  `VehiclePlanService.php` hash identical to production), the *same*
  plan-then-order order `attemptDeliverOrder()` uses — consistent lock
  ordering across both paths rules out lock-order-inversion deadlock; a
  genuine race simply serializes.

**Lock order preserved**: `vehicle_plans` row, then `orders` row —
identical to pre-Phase-7C, confirmed by direct code reading (the new
cumulative-quantity read/validate/write all happen strictly after both
existing locks are already held, with no new lock acquired).

## 10. API contract / compatibility window

The currently-deployed Driver UI sends no `items` field and never will
until Phase 7D ships. Since the quantity-aware branch is entered *only*
when the `items` key is present in the request body
(`array_key_exists('items', $payload)` in `deliverOrder()`), there is no
window in which deploying this backend change could alter the deployed
frontend's behavior — the legacy branch is not merely "still supported,"
it is the *only* branch the current frontend can ever reach. Confirmed
by the full regression suite (every existing suite continues to exercise
only the legacy branch and passes unchanged) and directly by test A.

## 11. Deployment scope

Exactly 4 backend files, 0 frontend files, 0 new migration (Phase 7B's
schema is already live and confirmed unchanged, section 2):

1. `src/Domain/OrderService.php` (modified)
2. `src/Domain/DriverPortalService.php` (modified)
3. `src/Http/Controllers/DriverPortalController.php` (modified)
4. `src/Domain/DeliveryItemProgressService.php` (**new** — first-time
   deploy, created in Phase 7B, never shipped)

No other application file requires deployment. Test routers/bootstraps
(`test_delivery6e1_router.php`, `test_delivery6a_bootstrap.php`, and
every `test_*.php` file) are confirmed to never have been present on
production at any point in this engagement (re-verified in the Phase 7B
deploy turn) and are not part of this deployment scope.

## 12. Backup plan (steps prepared, not executed this gate)

1. **Full DB backup**: `bash ~/domains/sadms.shop/scripts/backup_pod.sh`
   — the existing, tested Phase 6E4 script; despite its name it dumps the
   **entire** database via `mysqldump`, not a POD-scoped subset. Verify
   via the same independent re-check already proven twice in this
   engagement: `gzip -t` on the `.sql.gz`, SHA-256 recompute against the
   manifest.
2. **POD private files backup**: the same script run also produces
   `pod_evidence_<ts>.tar.gz` from `storage/pod_evidence/` — verify via
   `tar -tzf`.
3. **Backup the 3 existing backend files being replaced**: `cp
   ~/domains/sadms.shop/src/Domain/OrderService.php
   ~/domains/sadms.shop/src/Domain/OrderService.php.bak_before_7c_<timestamp>`
   (and the same pattern for `DriverPortalService.php` and
   `DriverPortalController.php`) — a simple file-level copy, mirroring
   the established SADMS deploy convention of backing up every file
   before overwrite.
4. **`DeliveryItemProgressService.php` is a new production file** — no
   "before" copy is possible or needed; rollback for this one file is
   simply deleting it (safe, since nothing references it until the other
   3 files are also deployed).
5. Verify every uploaded file with `php -l` on production immediately
   after upload, before considering the deploy complete — the established
   convention for every prior PHP deploy in this engagement.

### Production baseline, captured this gate (read-only)

| Metric | Value |
|---|---|
| `delivery_events` | 6 |
| `delivery_event_items` | 0 |
| Orders by status | PENDING 3, APPROVED 48, PACKED 3, DISPATCHED 20, OUT_FOR_DELIVERY 215, DELIVERED 6, CANCELLED 46 |
| Retailers / total outstanding | 642 retailers, ₹277,728.00 |
| Targets | 145 rows (WEIGHT_KG metric only currently in use), ₹0.000 total achieved |
| Payments (non-reversed) | 0 rows |
| `stock_movements` | 565 |
| Server time at capture | 2026-09-10 16:34:54.649 UTC |

Note: 215 orders currently sit at `OUT_FOR_DELIVERY` in production — this
is pre-existing data, not something this phase's deploy affects (the new
code is entirely inert until Phase 7D's frontend starts sending `items`),
but worth being aware of as context for how many orders are already in a
status the quantity-aware path could eventually apply to.

No business writes occurred while capturing this baseline — every query
above is a plain `SELECT`/`COUNT`/`SUM`.
