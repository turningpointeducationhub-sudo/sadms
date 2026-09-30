# P2 — Schema foundation (database only)

**Purpose.** Creates the schema objects the unreleased 7E/7F work reads and writes (M1–M4) and widens `stock_movements.type` (M5, found in the 2026-09-22 rehearsal: production's ENUM rejects the two movement types the returns/re-plan code writes). **Pure DDL; no code change**; the currently deployed code does not touch any of it.

**Baseline to verify before ANY package** (production 2026-09-21): `src/` = 67 files unchanged since the assessed 7G3 baseline; `src/routes.php` sha256 `f3b5dbf85a6b1749a3883f4d731ec537c7a22453185a12feba0447579e5e8414`; live `public_html/index.html` = 7G4 `115955ce77b6b5828b6aa8525db4a63cf5f2216c7b951d8d960ccc6b0935afda`. If any differs, STOP and re-baseline (a package is only valid against the baseline it was built from).

## Dependencies
None. Must be applied BEFORE P3. Order (filename order): M1 `2026_09_14_vehicle_plan_order_items` → M2 `2026_09_14_vehicle_plan_replan_release_state` → M3 `2026_09_17_partial_delivery_closures_composite_idempotency` → M4 `2026_09_18_delivery_rejection_returns` → M5 `2026_09_22_stock_movement_types`.

## M2 repair history (2026-09-24) — audit trail, preserved

* **M1 and the repaired M2 are both applied to production** (2026-09-23/24 and 2026-09-24 respectively — see
  `DEPLOYMENT_LOG.md` for both executions, checksums, and full verification evidence). **M3 onward remain
  unapplied.**
* **Original M2**, sha256 `3ec26cc20835042c4566088c12daa77f7f14692c8fd6fb43c22e8808ec809ac0` — **never applied
  to production.** Its own precheck (see `PRODUCTION_PREFLIGHT_2026-09-24.md`/`DEPLOYMENT_LOG.md`) found that
  its single column-existence guard around six sequential `ALTER TABLE` statements meant an interruption
  after the `DROP CONSTRAINT chk_vpo_active_assignment` step, before the matching `ADD CONSTRAINT`, would
  leave the table with **zero active-assignment CHECK enforcement**, and a naive re-run would silently skip
  re-adding it (the guard only checked whether the columns existed, which they already would). Execution was
  refused before touching production, per that precheck's own finding.
* **Repaired M2**, sha256 `3333b7a2761f8a49cdc88e8a66f7d6181da24a86f2ff40f54f27086e702f9346` — replaces the
  single guard with one independent, idempotent check per object (5 columns, 1 FK, 1 unique key, 2 CHECK
  constraints), combines the CHECK replacement into one atomic `ALTER TABLE ... DROP CONSTRAINT ..., ADD
  CONSTRAINT ...` statement (verified on MariaDB 11.8.9 that a failure rolls back the whole statement,
  never leaving the gap), adds a bounded `lock_wait_timeout`/`innodb_lock_wait_timeout` so a concurrent
  writer causes a fast, clear failure rather than a hang, and ends with a full re-verification of the
  intended final schema. See the migration file's own "2026-09-24 REPAIR" header for the complete design
  rationale and the two cross-engine (MySQL 8+/MariaDB) fixes found while testing it. **Applied to
  production 2026-09-24** — see `DEPLOYMENT_LOG.md` for the full execution record.
* The original checksum and this history are kept here deliberately, as audit evidence of what was found and
  refused — not deleted or overwritten.

## M3 repair history (2026-09-24) — audit trail, preserved

* **Original M3**, sha256 `f17d36e8e622ff832fe3ef87cba7574cc034080e5ba6b1a3f2e4f98f2c5c356e` — **never applied
  to production; superseded before its own go/no-go was reached.** Local repair-and-verify pass (requested
  proactively, before an execution attempt, unlike M2's precheck-triggered repair) found: unlike M2's guard
  (a silent false-success), M3's own single guard — "does `uq_pdc_idempotency` currently have `order_item_id`
  as one of its columns" — fails **loudly** on a re-run after an interruption between its `DROP INDEX` and
  `ADD UNIQUE KEY` (verified empirically: MariaDB error 1091, "Can't DROP INDEX ... check that it exists," not
  a silent success) — a materially safer, but still not self-healing, failure mode. It also never validated
  that a pre-existing `uq_pdc_idempotency` was actually the recognized original form before unconditionally
  dropping and replacing it.
* **Repaired M3**, sha256 `6e503f1f4eeb395aa84cb58ea9377bdd4f8deaf8289d32b13ea9e140f4d98a94` — classifies the
  index's actual current state (column order AND uniqueness, via `INFORMATION_SCHEMA.STATISTICS`) into
  missing / already-correct / recognized-original / unexpected, adding the intended index directly when
  missing (no unconditional `DROP` attempted), combining the original→final transition into one atomic
  `ALTER TABLE ... DROP INDEX ..., ADD UNIQUE KEY ...` statement, refusing with a precise error on any
  unrecognized definition, the same bounded `lock_wait_timeout`/`innodb_lock_wait_timeout` as M2, and a final
  re-verification block. **The corresponding rollback script
  (`rollback_2026_09_17_partial_delivery_closures_composite_idempotency.sql`) had the SAME class of defect as
  M2's original migration — a silent false-success on a specific interruption — and was repaired identically;
  see that file's own new checksum below and its "2026-09-24 REPAIR" header.** Not yet applied to production —
  local-only, packaged and ready for its own go/no-go.
* **Read-only scan of the two remaining unapplied migrations (M4, M5) for this same guard/drop-add pattern**:
  M4 (`2026_09_18_delivery_rejection_returns.sql`) uses only `CREATE TABLE IF NOT EXISTS` (purely additive,
  no multi-statement guarded sequence at all). M5 (`2026_09_22_stock_movement_types.sql`) uses a single
  atomic `ALTER TABLE ... MODIFY COLUMN` statement (structurally immune — there is no second statement for
  an interruption to fall between). **Neither has this defect class; neither was modified.**
* The original M3/rollback checksums and this history are kept here deliberately, as audit evidence — not
  deleted or overwritten.

## Inventory (`files/database/`)
| File | sha256 | What |
|---|---|---|
| `database/migrations/2026_09_14_vehicle_plan_order_items.sql` | `4fc07730c967…` | forward migration — **applied to production** |
| `database/migrations/2026_09_14_vehicle_plan_replan_release_state.sql` | `3333b7a276…` (repaired; original `3ec26cc208…` refused, see above) | forward migration — NOT yet applied |
| `database/migrations/2026_09_17_partial_delivery_closures_composite_idempotency.sql` | `6e503f1f4eeb…` (repaired; original `f17d36e8e622…`, see above) | forward migration — NOT yet applied |
| `database/migrations/2026_09_18_delivery_rejection_returns.sql` | `ac0960e3a923…` | forward migration |
| `database/migrations/2026_09_22_stock_movement_types.sql` | `04b14e5ace12…` | forward migration |
| `database/rollbacks/README.md` | `25385cfb5703…` | notes |
| `database/rollbacks/rollback_2026_09_14_vehicle_plan_order_items.sql` | `ba6e4a6cf017…` | guarded rollback |
| `database/rollbacks/rollback_2026_09_14_vehicle_plan_replan_release_state.sql` | `ca927b61787e…` | guarded rollback |
| `database/rollbacks/rollback_2026_09_17_partial_delivery_closures_composite_idempotency.sql` | `501ccd27b803…` (repaired; original `95814a89335f…`, see above) | guarded rollback |
| `database/rollbacks/rollback_2026_09_18_delivery_rejection_returns.sql` | `d4164ef8851b…` | guarded rollback |
| `database/rollbacks/rollback_2026_09_22_stock_movement_types.sql` | `87702a6b6174…` | guarded rollback |

| Migration | Effect | Risk |
|---|---|---|
| M1 | new empty table `vehicle_plan_order_items` | none |
| M2 | +5 NULL columns on `vehicle_plan_orders` (25 rows), FK, unique key, **DROP + re-ADD `chk_vpo_active_assignment`** as a three-state CHECK (now one atomic statement, not two — see repair history above), +1 release CHECK | **repaired 2026-09-24**: the DROP/ADD gap that made an interrupted run unsafe is closed (combined single-statement replacement, verified atomic on MariaDB 11.8.9); every object is independently idempotent and re-verified at the end of the run; a bounded lock wait replaces an unbounded one. Precheck below; run in a quiet window; rollback restores the original text. |
| M3 | widens `partial_delivery_closures` unique key to `(tenant_id, idempotency_key, order_item_id)` on an EMPTY table (DROP + re-ADD `uq_pdc_idempotency`, now one atomic statement, not two — see repair history above) | **repaired 2026-09-24** (proactively, before any execution attempt): original guard's failure mode on interruption was loud (error 1091), not silent, but not self-healing either, and never validated the pre-existing index's actual shape before dropping it. Now independently classifies the index's real current state and re-verifies at the end; combined single-statement replacement verified atomic on MariaDB 11.8.9; same bounded lock wait as M2. Practically low-risk regardless (0 rows in every real environment), but the guard itself is now correct rather than merely low-consequence. Rollback also repaired — see below. |
| M4 | 2 new empty tables `delivery_rejection_returns`, `delivery_return_reconsumptions` | none |
| M5 | `stock_movements.type` ENUM += `REJECTED_RETURN`, `RETURN_REDISPATCH` (appended; existing values keep their positions). Without it the first real return (P5) or re-dispatch (P6) fails with `Data truncated for column 'type'` and rolls back. | none: 0.1 s on 1341 rows, row count + checksum identical before/after on the real-data restore; the ENUM is a metadata change |

## Prechecks (read-only, run immediately before)
* `SELECT COUNT(*) FROM vehicle_plan_orders WHERE NOT ((removed_at IS NULL AND active_order_id IS NOT NULL AND active_order_id = order_id) OR (removed_at IS NOT NULL AND active_order_id IS NULL));` → **must be 0** (was 0 of 25 on 2026-09-21).
* `SELECT COUNT(*) FROM partial_delivery_closures;` → must be 0 for M3 as written (was 0).
* Fresh DB dump taken and `gzip -t` verified (the daily `~/backups/pod_automated` dump is NOT a substitute for a dump taken immediately before).

## M2 repair — local verification evidence (2026-09-24, NOT production)

All on MariaDB 11.8.9 (production's own engine/version) unless noted; a representative subset re-run on
local MySQL 9.7 for cross-engine confidence (this codebase's established local test stack), which is where
both cross-engine issues below were actually found.

* **Clean install**: from the exact pre-M2 schema (production baseline + M1) → byte-identical
  `SHOW CREATE TABLE vehicle_plan_orders` to the original (unrepaired) migration's own output.
* **Re-run after completion**: no-op, no error, schema unchanged.
* **Every partial state the ORIGINAL migration's six-statement, one-guard design could have left behind**,
  constructed by hand and fed to the REPAIRED migration: columns-only; columns+FK; columns+FK+unique-key
  (old CHECK still present); columns+FK+unique-key with the old CHECK DROPPED and not yet replaced (the
  exact dangerous gap the repair exists to close); columns+FK+unique-key+new-CHECK with the second CHECK
  still missing. **All five converge to the byte-identical correct final schema.**
* **Rejection, not silent acceptance, of an incompatible existing definition**: a column with the wrong type
  and a CHECK constraint matching neither the original nor the intended final form each stop the migration
  with a precise, named `SIGNAL`, leaving the object untouched.
* **Rejection of an invalid existing row**: a row violating the invariant (constructed by disabling the old
  CHECK, inserting, and leaving it in place) causes the real `ADD CONSTRAINT` validation to fail with
  MariaDB's own error (1644/4025) — the row is left completely unmodified; a later re-run succeeds once the
  data is fixed.
* **Concurrent writes**: a session holding `LOCK TABLES vehicle_plan_orders WRITE` causes a concurrent run of
  the migration to fail cleanly after the configured `lock_wait_timeout` (10s) with a real lock-wait error,
  not an indefinite hang; nothing is left partially applied; a subsequent run after the lock clears succeeds.
* **M1 and existing business data preserved**: a fixture with an ACTIVE membership, a REMOVED membership, and
  M1's own table populated — every pre-existing column value, table count, and M1's own table are
  byte-identical before and after; the five new columns are NULL on both existing rows.
* **Rollback compatibility**: the existing, unchanged `rollback_2026_09_14_vehicle_plan_replan_release_state.sql`
  run against the repaired migration's output restores the exact true pre-M2 schema.
* **Application-level regression**: `test_vehicle_plan_replan_release_state.php` (the dedicated suite for
  this exact migration, run against real `VehiclePlanService`/`OrderService` code, not just raw SQL) —
  **21/21 passing**, including checks A/B/C added for this repair (migration applies cleanly; applies twice,
  idempotently; five columns present with the correct types).
* **Two cross-engine defects found and fixed** while testing (both would have made the repair itself fail on
  standard MySQL 8+, though production runs MariaDB): `information_schema.CHECK_CONSTRAINTS` has no
  `TABLE_NAME` column on MySQL (MariaDB-only extension) — fixed by filtering on `CONSTRAINT_SCHEMA` +
  `CONSTRAINT_NAME` only, which is sufficient since CHECK constraint names are schema-unique on both engines;
  MySQL re-serializes a stored CHECK expression with explicit parentheses around every sub-term where
  MariaDB does not — fixed by stripping all `(`/`)` from both the stored clause and the comparison literals
  before comparing. Both confirmed empirically on real MySQL 9.7 and MariaDB 11.8.9, not merely reasoned
  about.

## M3 repair — local verification evidence (2026-09-24, NOT production)

All on MariaDB 11.8.9 (production's own engine/version) unless noted; a representative subset re-run on
local MySQL 9.7 for cross-engine confidence, per the same discipline used for M2 (no cross-engine defect was
actually found for M3 — `INFORMATION_SCHEMA.STATISTICS` behaves identically on both engines — but this was
confirmed empirically, not assumed from the M2 finding).

* **Original retry behavior, reproduced before any repair was written**: from the exact pre-M3 schema, the
  ORIGINAL migration applied cleanly once. Interrupted by hand between its `DROP INDEX` and `ADD UNIQUE KEY`
  (index absent, neither form present) and re-run: fails with a real MariaDB error 1091 ("Can't DROP INDEX
  uq_pdc_idempotency; check that it exists") — loud, not silent — leaving the table with **no** idempotency
  constraint until manually fixed. Materially different from, and safer than, M2's original silent-success
  defect, but confirmed NOT self-healing on its own.
* **Clean install**: from the exact pre-M3 schema → byte-identical `SHOW CREATE TABLE
  partial_delivery_closures` to the original (unrepaired) migration's own output.
* **Idempotent re-run after success**: no-op, no error, index unchanged.
* **Recovery from the missing-index state** (the key fix): the index manually dropped and left absent →
  repaired migration adds the intended wide index directly, with no `DROP` attempted — confirmed it does NOT
  raise error 1091 the way the original did.
* **Rejection of unexpected definitions** — each stops with the named `SIGNAL`, index left untouched: (a) an
  index named `uq_pdc_idempotency` covering the wrong columns entirely; (b) the correct three columns but in
  the wrong order; (c) the correct two original columns but created as a plain (non-unique) `KEY`, not a
  `UNIQUE KEY`.
* **Atomicity of the combined statement**: a forced failure inside the `ADD UNIQUE KEY` clause (a bad column
  reference) while the recognized-original state's combined `DROP INDEX ..., ADD UNIQUE KEY ...` statement
  runs — confirmed the whole statement rolls back, the original narrow index survives fully intact, matching
  the same proof already established for M2's CHECK replacement.
* **Real, non-empty data** (this migration's own comments note production tables are empty pre-7E4, but the
  repair was tested against representative rows regardless, not assumed safe from row count alone): rows
  inserted under the original narrow key; migration applied; a duplicate `(tenant_id, idempotency_key,
  order_item_id)` tuple correctly REJECTED by the new unique key; a row sharing the same `(tenant_id,
  idempotency_key)` but a DIFFERENT `order_item_id` — the exact multi-item-closure shape this migration
  exists to unblock — correctly ACCEPTED; all pre-existing rows' data unchanged before/after.
* **NULL handling explicitly checked, not inferred**: confirmed both `idempotency_key` and `order_item_id`
  are `NOT NULL` on the real schema, so MySQL/MariaDB's "every NULL is distinct" unique-index behavior does
  not apply here — every row always carries concrete values in every part of the key.
* **Unrelated indexes and FKs preserved**: `ix_pdc_tenant_order_item`, `ix_pdc_tenant_order`,
  `ix_pdc_source_plan`, `ix_pdc_source_event`, and this table's foreign keys are byte-identical before/after
  in every scenario above.
* **Concurrent writes**: a session holding `LOCK TABLES partial_delivery_closures WRITE` causes a concurrent
  run to fail cleanly after the configured `lock_wait_timeout` (10s), not hang; nothing left partially
  applied; a subsequent run after the lock clears succeeds.
* **Rollback script's own defect found and fixed**: reviewing `rollback_2026_09_17_...sql` (per this task's
  own instruction to check the rollback, not merely the forward migration) found it had the SAME class of
  bug as M2's ORIGINAL forward migration — its single guard ("does `order_item_id` currently belong to
  `uq_pdc_idempotency`") reads FALSE both when already rolled back correctly AND when the index is entirely
  absent mid-interruption, so the latter case SILENTLY no-ops with exit 0 while leaving zero constraint.
  Verified empirically. Repaired with the same 4-way classification pattern; its pre-existing "refuse while
  multi-item closures exist" duplicate-key guard re-tested and confirmed still correct, unchanged.
* **Read-only scan of M4/M5 for the same guard pattern**: M4 uses only `CREATE TABLE IF NOT EXISTS`
  (purely additive); M5 uses one atomic `ALTER TABLE ... MODIFY COLUMN` (single statement, no gap possible).
  Neither is affected; neither was modified.
* **Application-level regression**: `test_delivery_reconciliation.php`, `test_document_history.php`,
  `test_retailer_exposure.php` run — no new regressions; the one set of failures in
  `test_delivery_reconciliation.php` traced to a pre-existing, unrelated local stub-schema/database drift
  (see `DEPLOYMENT_LOG.md`'s M3 entry), not to this migration.

## Rehearsal evidence (local/isolated — NOT production)
* MariaDB **11.8.9** (production engine): production's structure-only DDL + M1–M4, each applied twice (idempotent) — clean. M5 re-verified 2026-09-22 on a fresh structure-only replica of the real production DDL (no customer data): applied, re-applied (idempotent, no-op), then a `stock_movements` row of type `RETURN_REDISPATCH` seeded — the rollback correctly **REFUSED** (`SIGNAL 45000: ROLLBACK REFUSED: stock_movements rows of type REJECTED_RETURN/RETURN_REDISPATCH exist`, enum left widened), and correctly **SUCCEEDED** once that row was removed (enum back to the original 5 values). `test_stock_movement_types.php` separately fails if the code is ever changed to write a type the production ENUM cannot hold.
* MariaDB 11.8.9 restore of a **real production backup** (2026-09-20 21:30): precheck 0; each migration < 0.1 s; checksums of orders, order_items, invoices, payments, retailers, products, stock_movements, delivery_events, credit_notes, plans, stops **identical before/after**; `vehicle_plan_orders` differs only by its 5 new NULL columns; 25 rows preserved.
* Rollbacks applied to that copy in reverse order → schema identical to pristine production (no column/index/check/FK differences); guards proven: rollback refuses while rows exist, succeeds once empty. The real-data copy was deleted afterwards.

## Steps
1. Verify baseline + prechecks. 2. Fresh dump + verify. 3. Apply M1, M2, M3, M4, M5 in filename order with `mysql <db> < file.sql`, checking exit code each. 4. Re-run the reconciliation (`database/MIGRATIONS.md` method) — all five now APPLIED. 5. Read-only: table/column counts unchanged elsewhere; site loads; a normal order list opens (owner). 6. Record in `schema_migrations` if P7 is live.

## Rollback
`database/rollbacks/*.sql` in reverse order (guarded — refuses once the feature has written rows). After real use, recovery = restore into a scratch DB and a reviewed scoped fix (see `docs/OPERATIONS.md`), never a blind restore over live data. **Known limitations:** M2 rollback is refused once any membership is released; M4 once any return exists; M5 once any row uses the new types; **M1 once P3 has created a single plan** (snapshot rows exist) — after P3 the schema is effectively one-way. Three questions: *disable access* — n/a (nothing reads these objects before P3); *restore code* — n/a (no code in this package); *data already written* — none by P2 itself.

**2026-09-24 correction to this section**: it previously said the M2 DROP/ADD of a CHECK "is not
transactional, so a crash between the two statements leaves the constraint missing until the migration is
re-run (it is idempotent)." That is wrong for the original M2 (its single guard, testing only whether the
new columns existed, meant a re-run after such a crash silently skipped re-adding the CHECK — see the M2
repair history above) — it was found and refused at precheck, never applied to production. The repaired M2
genuinely closes this gap: the DROP and re-ADD are now one atomic `ALTER TABLE` statement (a failure rolls
back both together, verified on MariaDB 11.8.9), and every object M2 touches has its own independent,
idempotent, re-verified guard — a re-run after ANY interruption point converges to the correct final schema
or stops with a precise, named error, never a silent gap. The rollback script itself (`rollback_2026_09_14_
vehicle_plan_replan_release_state.sql`) was reviewed against this same concern and left unchanged: it still
uses two separate DROP-then-ADD statements for its own CHECK restoration, but its failure mode under
interruption is a loud, real SQL error on re-run (the constraint it tries to re-drop no longer exists), not
a silently-accepted false success — a materially different, already-safe failure mode, so no change was
judged necessary there.

**2026-09-24 correction, M3**: the ORIGINAL `rollback_2026_09_17_partial_delivery_closures_composite_
idempotency.sql` DID have the same silent-false-success defect class M2's original forward migration had —
found during the M3 repair-and-verify pass, not previously documented. Its single guard ("does
`order_item_id` currently belong to `uq_pdc_idempotency`") reads FALSE both when already rolled back
correctly and when the index is entirely absent mid-interruption between its own DROP and ADD, so the latter
case silently reported success (exit 0) while leaving the table with no idempotency constraint at all —
verified empirically. This is now repaired (checksum `501ccd27b803…`, original `95814a89335f…` preserved as
audit evidence): the same per-object-state classification used for the forward migration, combined into one
atomic `ALTER TABLE` statement, with the pre-existing "refuse while multi-item closures exist" guard left
unchanged and re-confirmed working. Not yet applied to production — local-only, awaiting its own go/no-go
alongside the repaired forward migration. The ORIGINAL M3 forward migration itself did not have this
defect class (see the M3 repair history section above) — only its rollback did.
