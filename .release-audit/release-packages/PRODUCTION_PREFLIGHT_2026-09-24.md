# Production preflight — 2026-09-24 (read-only)

Performed over SSH (`sadms-hostinger`, key `hostinger_sadms_2026`) and a read-only MySQL connection
(`SET SESSION TRANSACTION READ ONLY`). No write of any kind was executed — no migration, no backfill, no
INSERT/UPDATE/DELETE, no file created/replaced/permission-changed, no maintenance-mode toggle, no cache
clear, no service restart. Credentials were sourced remotely inside a single SSH command and never echoed.

## 1. Host / application / database / company identity

| Check | Result |
|---|---|
| SSH host | `in-mum-web1994.main-hosting.eu`, user `u339720665` (Hostinger shared hosting) |
| App directory | `~/domains/sadms.shop/` exists, alongside ~20 unrelated hosted domains on the same account — **confirmed scope: only `sadms.shop` touched by anything below** |
| `.env` | `APP_ENV=production`, `DB_NAME=u339720665_sadms`, `DB_HOST=localhost` (secrets not printed) |
| DB connectivity | confirmed, read-only session |
| Tenant/company scope | **1 tenant**: `dae0f79d-b2f8-4c9c-bbe2-e4c3bd22e90e`, "My Distribution Company" (`my-company`), active — matches the intended SADMS application, not a different business |
| `src/` file count | 67 PHP files — matches the recorded baseline count exactly |
| Live `routes.php` sha256 | `f3b5dbf85a6b1749a3883f4d731ec537c7a22453185a12feba0447579e5e8414` — **byte-identical to the recorded production baseline** |

## 2. Package status — P2 → P1 → P7 → P3 → P9 → P8 → P4 → P5 → P6 → P10

Determined from schema + file evidence together, not single-file/table presence alone.

| Package | Status | Evidence |
|---|---|---|
| **P2** (M1–M5) | **NOT APPLIED** | All 5 migration guard-markers absent: `vehicle_plan_order_items` table missing (M1); `vehicle_plan_orders.released_for_replan_at` column missing (M2); `partial_delivery_closures`'s `uq_pdc_idempotency` index does not include `order_item_id` (M3 — table exists, but pre-composite form); `delivery_rejection_returns` table missing (M4); `stock_movements.type` ENUM is still the original 5 values, `REJECTED_RETURN`/`RETURN_REDISPATCH` absent (M5). |
| **P1** | **NOT APPLIED** | `src/Http/Controllers/CompanyController.php` does not exist; live `routes.php` has no `/company` routes (confirmed by the exact baseline hash match above). |
| **P7** | **NOT APPLIED** (partially pre-existing) | `scripts/` contains only the pre-existing `backup_pod.sh`/`POD_BACKUP_RECOVERY.md`; P7's own `backup_uploads.sh`/`restore_drill.sh` are absent. `crontab -l` unavailable in this shell (Hostinger manages cron via hPanel, not shell crontab — expected, not itself evidence of anything). |
| **P3** | **NOT APPLIED** | `src/Domain/RetailerExposure.php` and `src/Domain/VehiclePlanSnapshotReadService.php` both absent. Live `OrderService.php` (diffed directly against the tested candidate) lacks both the cancellation guard/exposure-gate code AND P9's own addition — confirms P3's whole file set, not just one marker, is pre-P3. |
| **P9** | **NOT APPLIED** — ***with one documentation correction, see §4*** | `src/Domain/DocumentSellerSnapshot.php` absent; `document_seller_snapshots` table absent (M6). |
| **P8** | **NOT APPLIED** | `RetailerController.php`/`DashboardController.php` — zero occurrences of `creditExposure`/`RetailerExposure` in either live file. |
| **P4** | **NOT APPLIED** | No `close-remaining` route (routes.php baseline-identical). |
| **P5** | **NOT APPLIED** | No `returns` route (routes.php baseline-identical). |
| **P6** | **NOT APPLIED** | No `release-for-replan` route (routes.php baseline-identical). |
| **P10** | **NOT APPLIED** (and not yet deployable — see §3) | No `order-details`/`client-report.xlsx` routes; live `VehiclePlanSummaryController.php` (508 lines) is neither P3's (634 lines) nor P10's (final) version. |

**Overall: nothing from the prepared P1–P10 sequence has reached production. This is a from-scratch deployment
of the full sequence, not a continuation of a partial one.** One unrelated migration,
`2026_09_18_credit_notes_idempotency.sql` (not part of any P1–P10 package), is **already applied**
(`credit_notes.idempotency_key`/`request_fingerprint` columns present) — pre-existing, from an earlier phase,
not a gap in this sequence.

## 3. P10 snapshot prerequisites

* P2's migration M1 (`vehicle_plan_order_items`): **absent** — confirmed above.
* P3's `VehiclePlanSnapshotReadService.php`: **absent** — confirmed above.
* Both must be live before P10; neither is. P10 is correctly last in the sequence and is not currently
  deployable on its own.

## 4. Differences from the recorded deployment baseline — one concrete finding

Diffed the actual live files against the locally packaged candidates:

* `routes.php`, `OrderService.php`-vs-P3, `RetailerExposure.php`, `VehiclePlanSnapshotReadService.php`,
  `VehiclePlanSummaryController.php` — all consistent with "not yet deployed," no surprises.
* **`DocumentController.php` and `CreditNoteService.php` (both cited in `P9_document_history/MANIFEST.md` as
  "first package to ship this file") already exist live, pre-dating this entire P1–P10 sequence** — a
  pre-existing "Phase 7G2/7G3A" invoice/credit-note-document feature, not something P1–P8 introduces. Live
  `DocumentController.php` is 195 lines with a working `creditNote()` method already; live
  `CreditNoteService.php` is 952 lines. **Diffed directly against P9's packaged copies: the only differences
  are exactly P9's own intended additions** (the `DocumentSellerSnapshot::find()`/`captureAtIssue()` calls
  and the `legacyNote()` helper) — **no unexpected drift, no other change**. This means P9's deployable
  payload for these two files is correct and safe to apply, but P9's manifest text is factually wrong about
  them being new files, which also means the deployment procedure for them must be "replace an existing live
  file, with that live file backed up first" (same as every other file P9 touches), not "create a new file."
  **Recommend correcting `P9_document_history/MANIFEST.md` before deployment** — a documentation fix only,
  not a payload change; not done in this read-only pass, since it falls outside "read-only preflight only."
* No other unexpected difference found in any file checked.

## 5. Package checksum self-consistency (local, no production access)

All 10 packages' `SHA256SUMS` verified against their own `files/` contents: P1 (4/4), P2 (11/11), P3 (16/16),
P4 (1/1), P5 (1/1), P6 (1/1), P7 (5/5), P8 (2/2), P9 (9/9), P10 (1/1) — all OK, zero mismatches.

## 6. Disk space, backup tooling, recovery method

* `df -h`: 8.7T available of 21T on the relevant filesystem — no space constraint for any package (largest
  existing `public_html.bak_*` snapshots are ~100MB each).
* `mysqldump` available at `/usr/bin/mysqldump`.
* Existing recovery convention on this host: numbered `public_html.bak_before_<feature>_<ts>` and
  `index.html.backup.<ts>` directories/files (dozens present, confirming this is the account's own
  established, already-used pattern — not something invented for this plan).
* No production backup was created in this pass, per instruction.

## Blockers found

None that prevent proceeding with preparation. The one concrete issue (§4) is a documentation inaccuracy in
`P9_document_history/MANIFEST.md`, not a payload defect — the actual file diffs are clean. Recommend fixing
that manifest text before P9 deploys, so its own deployment instructions correctly say "backup and replace
the existing live file" for these two files rather than "create new file."

## Verified remaining deployment sequence

**P2 → P1 → P7 → P3 → P9 → P8 → P4 → P5 → P6 → P10** — unchanged, confirmed against current production state
(nothing pre-applied that would alter it) and against local package dependency documentation.
