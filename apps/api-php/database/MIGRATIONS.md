# Migration ledger

Verified state of every file in `migrations/` against the **live production schema**, reconciled
**2026-09-24** (supersedes the 2026-09-21 capture below for M1–M5; all other rows unchanged since then).
**Never infer that a migration ran because its file exists** — this table comes from comparing each file's
objects (tables, columns, index *columns*, constraints, enum values) directly against live production via
read-only `information_schema` queries over the established SSH connection (`SET SESSION TRANSACTION READ
ONLY`), immediately after each of M1–M5's own production execution. Index comparison uses the index's
columns, not just its name (a first pass on 2026-09-21 that matched names only wrongly reported `2026_09_17`
as applied).

Production has no migration-tracking table (reverified 2026-09-24: none matching `%migration%`). Migrations
are applied by hand with a backup first. `schema_migrations.sql` (this directory) proposes one; see
`docs/OPERATIONS.md` — **not yet created** (deferred until P7, which installs it, is deployed).

| File | Change | Production state (2026-09-24) | Objects verified |
|---|---|---|---|
| `2026_09_04_order_rate_change_requests.sql` | Rate-change approval | **APPLIED** | 1/1 |
| `2026_09_05_payment_tracking.sql` | Payment tracking | **APPLIED** | 7/7 |
| `2026_09_06_vehicle_plan_number_sequence.sql` | Vehicle plan numbering | **APPLIED** | 1/1 |
| `2026_09_06_vehicle_planning.sql` | Vehicle planning core | **APPLIED** | 3/3 |
| `2026_09_07_drivers.sql` | Drivers | **APPLIED** | 1/1 |
| `2026_09_07_users_role_driver.sql` | DRIVER role | **APPLIED** | 1/1 |
| `2026_09_07_vehicle_plan_driver_id.sql` | Plan driver link | **APPLIED** | 3/3 |
| `2026_09_08_delivery_events.sql` | Delivery events | **APPLIED** | 1/1 |
| `2026_09_08_godowns.sql` | Godowns | **APPLIED** | 1/1 |
| `2026_09_08_vehicle_plan_completion.sql` | Plan completion | **APPLIED** | 4/4 |
| `2026_09_08_vehicle_plan_godown_id.sql` | Plan godown link | **APPLIED** | 7/7 |
| `2026_09_08_vehicle_plan_orders_stop_id.sql` | Plan-order stop link | **APPLIED** | 3/3 |
| `2026_09_08_vehicle_plan_stops.sql` | Plan stops | **APPLIED** | 1/1 |
| `2026_09_09_pod_evidence.sql` | Proof of delivery evidence (6E) | **APPLIED** | 1/1 |
| `2026_09_10_delivery_events_pod_exceptions.sql` | POD exceptions (6E) | **APPLIED** | 6/6 |
| `2026_09_10_partial_delivery_foundation.sql` | Partial delivery + credit note tables (7B) | **APPLIED** | 3/3 |
| `2026_09_12_partial_delivery_closures.sql` | Closure table (7E1) | **APPLIED** | 1/1 |
| `2026_09_14_vehicle_plan_order_items.sql` | Plan item snapshots (7E2C) — M1 | **APPLIED** (2026-09-23/24) | 1/1 |
| `2026_09_14_vehicle_plan_replan_release_state.sql` | Release-for-replan state (7E3A) — M2 (repaired revision, sha256 `3333b7a276…`) | **APPLIED** (2026-09-24) | 9/9 (5 columns + FK + unique key + 2 CHECK constraints) |
| `2026_09_17_partial_delivery_closures_composite_idempotency.sql` | Closure idempotency key (7E4) — M3 (repaired revision, sha256 `6e503f1f4eeb…`) | **APPLIED** (2026-09-24) | 1/1 (`uq_pdc_idempotency` = `(tenant_id, idempotency_key, order_item_id)`, UNIQUE) |
| `2026_09_18_credit_notes_idempotency.sql` | Credit note idempotency (7G2) | **APPLIED** | 3/3 |
| `2026_09_18_delivery_rejection_returns.sql` | Physical returns tables (7F1) — M4 | **APPLIED** (2026-09-24) | 2/2 |
| `2026_09_22_stock_movement_types.sql` | `stock_movements.type` ENUM += `REJECTED_RETURN`, `RETURN_REDISPATCH` — M5 (needed by P5 restock and P6 re-dispatch; found in the staged-rollout rehearsal) | **APPLIED** (2026-09-24) | 1/1 (enum now has 7 values, original 5 unchanged in position) |

**All migrations in this ledger are now APPLIED — P2 (M1–M5) is complete on production.** See
`.release-audit/release-packages/P2_schema_foundation/DEPLOYMENT_LOG.md` (repo-relative:
`.release-audit/release-packages/DEPLOYMENT_LOG.md`) for the full execution record of each of M1–M5,
including checksums, backups, and post-execution verification evidence. M2 and M3 were each found to have a
guard defect during their own pre-execution review and were repaired (see
`P2_schema_foundation/MANIFEST.md`'s "M2/M3 repair history" sections) before being applied — the checksums
above are the repaired revisions actually executed, not the original packaged files.

Rules: (1) take a backup first; (2) apply one file at a time, in filename order; (3) after applying, re-run the reconciliation and record the result; (4) never edit an applied migration — add a new file.

## Pending — not applied to production

| File | Change | Production state | Objects |
|---|---|---|---|
| `2026_11_21_tally_sync.sql` | Tally sync agent: `tally_sync_jobs`, `tally_sync_job_deps`, `tally_agent_tokens` (additive, re-runnable; rollback guidance in `2026_11_21_tally_sync.ROLLBACK.sql`; see `docs/TALLY_SYNC.md`) | **NOT APPLIED** — local build 2026-11-21, packaged 2026-12-12 (`TALLY_SYNC_AGENT_2026-11-21`), not deployed | 0/3 |
