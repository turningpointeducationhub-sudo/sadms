# Production deployment log

Authorized sequence: **P2 → P1 → P7 → P3 → P9 → P8 → P4 → P5 → P6 → P10**. Each entry below records one
authorized, executed, and verified change. Nothing not listed here has been applied to production.

---

## P2 / M1 — `2026_09_14_vehicle_plan_order_items.sql`

* **Authorized**: explicit go for this single migration, 2026-09-24.
* **Target**: `sadms-hostinger` (`in-mum-web1994.main-hosting.eu`), database `u339720665_sadms`.
* **Migration sha256**: `4fc07730c9678e7aa9adce93fc8d5332f8f11682c45bbf086109c61256802970` — verified against
  `P2_schema_foundation/SHA256SUMS` before transfer, and reverified after transfer to the server (identical).
* **Immediate pre-execution checks** (all read-only, all passed):
  * `vehicle_plan_orders` invariant violations: 0.
  * `partial_delivery_closures` row count: 0.
  * `vehicle_plan_order_items` table: absent (so the "inspect existing schema, do not assume `IF NOT EXISTS`
    proves compatibility" branch did not apply — nothing existed to inspect).
  * Recovery backup (`~/sadms_release_backups/pre_release_20260923_180957Z/db_u339720665_sadms.sql.gz`)
    confirmed present, sha256 unchanged (`ae2a246a331265d786850b6ec2a6f30d15b756aa00175e0e1204ab48face0255`).
* **Execution**: 2026-09-23T18:37:06Z – 2026-09-23T18:37:11Z (UTC). `mysql "$DB_NAME" < <migration file>`.
  Exit code 0. No errors or warnings.
* **Post-execution verification**:
  * `SHOW CREATE TABLE vehicle_plan_order_items` — every column, type, default, `PRIMARY KEY`, `UNIQUE KEY`,
    the three secondary `KEY`s, all five `FOREIGN KEY` constraints, and all three `CHECK` constraints match
    the migration file exactly. One additional index, `fk_vpoi_order_item (order_item_id)`, is present —
    InnoDB/MariaDB's own automatic supporting index for a FK constraint whose column is not already the
    leftmost part of another index; expected engine behavior, not a deviation from the reviewed DDL.
    `ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci` — matches.
  * Row count: 0 (confirmed).
  * `vehicle_plan_orders` invariant violations: 0 (unchanged).
  * `partial_delivery_closures` row count: 0 (unchanged).
  * `vehicle_plan_orders` total rows: 25 (unchanged).
  * `information_schema.tables` count: 54 → 55 (exactly +1, the new table).
* **Result**: **SUCCESS.** No unreviewed action taken; nothing else touched.
* **Temp file cleanup**: the transferred copy of the migration file (`/tmp/m1_...sql` on the server) removed
  after execution.

---

## P2 / M2 — `2026_09_14_vehicle_plan_replan_release_state.sql`

* **Authorized**: explicit go for this single migration, 2026-09-24 — **NOT EXECUTED, precheck failed.**
* **Target/checksum**: host and `DB_NAME` reconfirmed unchanged; migration sha256
  `3ec26cc20835042c4566088c12daa77f7f14692c8fd6fb43c22e8808ec809ac0` verified against
  `P2_schema_foundation/SHA256SUMS` — matches.
* **Fresh pre-M2 backup taken and verified**: `~/sadms_release_backups/pre_m2_20260923_185320Z/`
  (`db_u339720665_sadms.sql.gz`, sha256 `042e8a0cf17b1c72842f3e2e959b3a09f00cd37a2993396ca6944eb3e51c00f3`) —
  confirmed to contain `vehicle_plan_order_items` (M1, present) and zero occurrences of
  `released_for_replan_at` (M2, correctly not yet applied). `mysqldump` log empty (no errors).
* **Current schema state confirmed**: all five target columns absent; existing
  `chk_vpo_active_assignment` is the original two-state form (`removed_at IS NULL AND active_order_id IS
  NOT NULL AND active_order_id = order_id) OR (removed_at IS NOT NULL AND active_order_id IS NULL)`) — matches
  what the migration expects to find and replace.
* **BLOCKING FINDING — the requested confirmation does not hold.** Traced the actual stored-procedure body:
  a single guard (`released_for_replan_at` column existence) gates SIX sequential `ALTER TABLE` statements —
  add 5 columns, add FK, add unique key, `DROP CONSTRAINT chk_vpo_active_assignment`, `ADD CONSTRAINT
  chk_vpo_active_assignment` (new 3-state form), `ADD CONSTRAINT chk_vpo_release_fields_consistent`. Each
  `ALTER TABLE` in MySQL/MariaDB implicitly commits on completion; a stored procedure does not make a
  sequence of DDL statements atomic. Because the guard tests only column existence, and the columns are
  added in the FIRST of the six statements, **any interruption after statement 1 — including exactly the
  DROP-then-ADD-CHECK window this precheck asked about — leaves `already_applied = 1` on any subsequent
  run, so the whole `IF` block, including the un-run ADD CONSTRAINT statements, is silently skipped.** In
  the specific case asked about (crash between `DROP CONSTRAINT chk_vpo_active_assignment` and the following
  `ADD CONSTRAINT chk_vpo_active_assignment`), a naive re-run reports clean success while the table
  permanently has **zero active-assignment CHECK enforcement** — not idempotent recovery, a silent
  correctness regression. **This corrects `P2_schema_foundation/MANIFEST.md`'s and `RECOVERY_MATRIX.md`'s
  existing claim** ("a crash between the two statements leaves the constraint missing until the migration is
  re-run (it is idempotent)") — that claim is accurate only for an interruption before the first ALTER runs,
  not for the DROP/ADD CHECK window specifically named in both this precheck and the existing documentation.
  Real recovery from that specific partial state requires either manually running the two missing `ADD
  CONSTRAINT` statements after inspecting exactly what committed, or restoring from a backup — never a blind
  re-run.
* **Secondary finding — item 5 unverifiable, not confirmed passing.** The migration documents no explicit
  concurrent-write control (no `LOCK TABLES`, no `ALGORITHM`/`LOCK` hint — grepped, none present). The
  application DB user lacks `PROCESS` privilege, so `information_schema.innodb_trx`/`SHOW PROCESSLIST` could
  not be queried to confirm no concurrent transaction is active against `vehicle_plan_orders` right now.
  Given the table's small size (25 rows) the practical risk is low, but the precondition as stated was not,
  and could not be, confirmed.
* **Result**: **NOT EXECUTED.** Per the standing instruction ("if any [check] fails, stop before modifying
  production and explain the exact issue"), no `ALTER TABLE` was run against production. Nothing was
  changed; M1 stands as the last applied change.

---

## P2 / M2 — LOCAL REPAIR (2026-09-24, no production access, no production change)

Authorization scope for this entry: local migration changes, tests, and package updates only. **Production
was not touched** — still exactly at M1 (see above); this entry documents local work only.

* **Target**: `database/migrations/2026_09_14_vehicle_plan_replan_release_state.sql`.
* **Original checksum** (refused at precheck above, never applied to production; preserved as audit
  evidence, not deleted): `3ec26cc20835042c4566088c12daa77f7f14692c8fd6fb43c22e8808ec809ac0`.
* **Repaired checksum** (new, recorded separately): `3333b7a2761f8a49cdc88e8a66f7d6181da24a86f2ff40f54f27086e702f9346`.
* **What changed**: replaced the single column-existence guard around six sequential `ALTER TABLE`
  statements with one independent, idempotent, definition-verifying check per object (5 columns, the FK, the
  unique key, and both CHECK constraints); combined the CHECK replacement into one atomic
  `ALTER TABLE ... DROP CONSTRAINT ..., ADD CONSTRAINT ...` statement; added a bounded
  `lock_wait_timeout`/`innodb_lock_wait_timeout` (10s); added a full final-schema re-verification block.
  Preserves the original migration's intended final schema and business rules exactly — every clean-run
  output is byte-identical to the original migration's own output, empirically confirmed.
* **Two cross-engine defects found and fixed during local testing** (both are genuine correctness bugs in
  the repair's own first draft, not in the original migration): `information_schema.CHECK_CONSTRAINTS` has
  no `TABLE_NAME` column on standard MySQL 8+ (MariaDB-only extension) — fixed by filtering on
  `CONSTRAINT_SCHEMA` + `CONSTRAINT_NAME` alone; MySQL 8+ re-serializes a stored CHECK expression with
  explicit parentheses around every sub-term where MariaDB 11.8.9 does not — fixed by stripping `(`/`)`
  from both sides before comparing. Also fixed, found during testing: two `SIGNAL MESSAGE_TEXT` strings
  exceeded MySQL/MariaDB's 128-byte limit (a class of bug this codebase has hit and fixed before, in the
  M6/P9 rollback script); a `SELECT ... INTO` variable-reuse bug (MySQL/MariaDB leave the target variable
  UNCHANGED, not NULL, when a query matches zero rows — a stale value from an earlier lookup was briefly
  mistaken for a different object's own definition on the very first clean-run test).
* **Local verification** (full detail and evidence in `P2_schema_foundation/MANIFEST.md`'s own "M2 repair —
  local verification evidence" section): clean install byte-identical to the original migration's output;
  idempotent re-run; recovery from all five partial states the original design could have left behind,
  including the exact dangerous DROP/ADD gap; rejection (not silent acceptance) of an incompatible existing
  column and CHECK definition; rejection of an invalid existing row via MariaDB's own real constraint
  validation, row left unmodified; concurrent-write handling (a held table lock causes a bounded, clear
  failure, not a hang); preservation of M1 and existing business data in a realistic fixture; the existing,
  unchanged rollback script confirmed compatible with the repaired migration's output; and
  `test_vehicle_plan_replan_release_state.php` (the real application-level suite for this exact migration)
  **21/21 passing**. All of the above run on MariaDB 11.8.9 (production's own engine); a representative
  subset also re-run on local MySQL 9.7, which is where both cross-engine defects were actually caught.
* **Unrelated finding, disclosed for completeness, not part of this repair's own scope**: rebuilding the
  broader local backend test suite surfaced a pre-existing, systemic gap between several checked-in stub
  test-schema files (`test_delivery6a_schema.sql`, `test_vehicle_plan_schema.sql`, and others) and the
  actual, incrementally-drifted local dev databases those files were meant to reproduce (e.g. `order_items`
  missing pricing columns present in every real fixture) — long-standing, predates this session's M2 work
  entirely, and is unrelated to this migration. Several affected local databases were partially restored
  (schema patched to add the missing columns) to unblock regression testing; a full reconciliation of every
  checked-in stub schema against current fixture expectations is a separate, follow-up local-environment
  maintenance item, not addressed further here.
* **Result**: **LOCAL REPAIR COMPLETE, packaged, and verified. NOT executed against production.** P2's own
  packaged copy (`P2_schema_foundation/files/database/migrations/2026_09_14_vehicle_plan_replan_release_state.sql`)
  and `SHA256SUMS` updated to the repaired checksum; `P2_schema_foundation/MANIFEST.md` and
  `RECOVERY_MATRIX.md` corrected to match. Ready for its own go/no-go before any production execution.

---

## P2 / M2 (REPAIRED) — PRODUCTION EXECUTION — 2026-09-24

* **Authorized**: explicit go for the repaired revision only (sha256 beginning `3333b7a2`); the original
  `3ec26cc2` revision explicitly excluded from execution.

### Before execution

* **Checksum chain verified**: canonical file, `P2_schema_foundation`'s packaged copy, its `SHA256SUMS`
  entry, and its `MANIFEST.md` all agree exactly:
  `3333b7a2761f8a49cdc88e8a66f7d6181da24a86f2ff40f54f27086e702f9346`. Canonical vs packaged file: byte-identical (`diff` empty).
* **Local stub-schema changes confirmed excluded**: P2's package inventory unchanged at 11 files; no test
  schema file, no `order_items` ALTER, present anywhere in it; nothing outside `P2_schema_foundation/`,
  `RECOVERY_MATRIX.md`, `DEPLOYMENT_LOG.md` was modified by that local recovery work. Only local MySQL dev
  databases (`sadms_delivery6a_test` etc.) were touched, never staged, never part of any package.
* **Prechecks refreshed against live production** (no assumption carried from yesterday):
  * Host `in-mum-web1994.main-hosting.eu`, `DB_NAME=u339720665_sadms` — unchanged.
  * M1 (`vehicle_plan_order_items`): table present, 0 rows — intact.
  * M2 columns: still absent (0/5) — confirmed not yet applied.
  * `vehicle_plan_orders`: **25 rows** (same as yesterday, reconfirmed fresh, not assumed), 0 invariant
    violations against the original two-state CHECK (so every existing row is compatible with the new,
    strictly-relaxed three-state CHECK by construction).
  * `partial_delivery_closures`: 0 rows.
  * Existing `chk_vpo_active_assignment`: confirmed still the original two-state form.
* **Fresh pre-M2 backup**: `~/sadms_release_backups/pre_m2_repaired_20260924_071030Z/`
  (`db_u339720665_sadms.sql.gz`, sha256 `2dc1dd4557508f83daaaa6e49486c876fafdab45794b56fe5c070745c3c93851`;
  `pre_m2_vehicle_plan_orders_schema.txt` capturing the exact pre-M2 `SHOW CREATE TABLE`). **Verified**:
  downloaded copy's sha256 matched the server-recorded value; restored into a disposable MariaDB 11.8.9
  database (`sadms_pre_m2_verify_20260924`, dropped immediately after) — 55 tables, `vehicle_plan_order_items`
  present, 25 `vehicle_plan_orders` rows, M2 columns correctly absent; disposable DB and local temp copy of
  production data both removed after verification.
* **Repaired migration staged**: `/tmp/m2_repaired_20260924.sql` on the server, mode 600; remote sha256
  reverified as `3333b7a2761f8a49cdc88e8a66f7d6181da24a86f2ff40f54f27086e702f9346` — exact match — before
  execution.

### Execution

* **Command**: `mysql "$DB_NAME" < /tmp/m2_repaired_20260924.sql` (credentials sourced from the server's own
  `.env`, never typed or printed). Tested session settings (`lock_wait_timeout`/`innodb_lock_wait_timeout =
  10`) and migration behavior unchanged from the verified local copy — nothing edited during execution.
* **Timing**: 2026-09-24T07:10:57Z – 2026-09-24T07:10:57Z (UTC; sub-second, matching the local timing
  observed on a 25-row table throughout testing).
* **Exit code 0.** No errors, no warnings.

### Verification (all read-only, immediately after)

* `SHOW CREATE TABLE vehicle_plan_orders` — byte-identical to every local clean-run result verified during
  the repair: all 5 new columns (`released_for_replan_at` `datetime(3)`, `released_by_user_id` `char(36)`,
  `release_reason` `varchar(500)`, `release_idempotency_key` `char(36)`, `release_request_fingerprint`
  `char(64)`, all nullable); `fk_vpo_released_by` (confirmed via `KEY_COLUMN_USUAGE`: `released_by_user_id`
  → `users.id`); `uq_vpo_release_idempotency` (confirmed via `STATISTICS`: `(tenant_id,
  release_idempotency_key)`, `NON_UNIQUE=0`, genuinely unique); both CHECK constraints present in exactly
  the intended final form.
* Row count: **25 — unchanged.**
* **All 25 existing rows have NULL in every one of the 5 new columns** (0 rows with any non-NULL value in
  them).
* Three-state invariant (`chk_vpo_active_assignment`'s own logic, re-checked independently in SQL): **0
  violations.**
* **M1 intact**: `vehicle_plan_order_items` table present, still 0 rows.
* Table count: 55 (unchanged from post-M1 state — M2 adds columns/constraints to an existing table, no new
  table).
* **No business-data mutation**: `orders` and `tenants` row counts read (966 and 1 respectively) purely as a
  sanity check that the connection/queries are hitting the real, live database — M2 touches only
  `vehicle_plan_orders`'s own schema and writes no data anywhere.
* Staged file removed from the server after execution.

### Result

**SUCCESS.** Repaired M2 fully applied to production, byte-for-byte matching every local verification.
Nothing else was touched. M3, M4, M5, any backfill, and any application-file/frontend deployment were **not**
run, per the standing instruction.

---

## P2 / M3 — LOCAL REPAIR (2026-09-24, no production access, no production change)

* **Authorized**: a local repair-and-verify pass for M3 only, proactively (not triggered by a failed
  precheck, unlike M2) — production remains at verified M1 + repaired M2. M3 itself explicitly not executed
  or staged against production under this task.
* **Target**: `database/migrations/2026_09_17_partial_delivery_closures_composite_idempotency.sql`, plus its
  rollback `database/rollbacks/rollback_2026_09_17_partial_delivery_closures_composite_idempotency.sql`.

### What was found

* **Original M3 migration**, sha256 `f17d36e8e622ff832fe3ef87cba7574cc034080e5ba6b1a3f2e4f98f2c5c356e`
  (preserved as audit evidence) — its single guard tests the wide index's own column composition. Reproduced
  the exact interruption scenario empirically (between `DROP INDEX` and `ADD UNIQUE KEY`) rather than
  assuming it behaves like M2: a re-run fails **loudly** with MariaDB error 1091 ("Can't DROP INDEX
  uq_pdc_idempotency; check that it exists") — materially safer than M2's silent false-success, but not
  self-healing: the table is left with zero idempotency constraint until someone intervenes manually. It
  also never validated that a pre-existing `uq_pdc_idempotency` was actually the recognized original form
  before unconditionally dropping it.
* **Original rollback**, sha256 `95814a89335f519e50ca327194309e85cf9cebffa1ee617e2c9674425d03004e` (preserved
  as audit evidence) — found, during the review this task's own instructions required, to have the SAME
  silent-false-success defect class as M2's ORIGINAL forward migration: its guard ("does `order_item_id`
  currently belong to `uq_pdc_idempotency`") reads FALSE both when genuinely already rolled back and when the
  index is entirely absent mid-interruption between the rollback's own DROP and ADD — so the latter case
  silently reports success (exit 0) while leaving zero idempotency constraint. Verified empirically, not
  inferred from the M2 finding.

### What was repaired

* **Repaired migration**, sha256 `6e503f1f4eeb395aa84cb58ea9377bdd4f8deaf8289d32b13ea9e140f4d98a94` — classifies
  the index's actual current state (column order AND uniqueness via `INFORMATION_SCHEMA.STATISTICS`, not just
  name or column count) into missing / already-correct / recognized-original / unexpected; adds the index
  directly when missing (no unconditional DROP); combines the recognized-original→final transition into one
  atomic `ALTER TABLE ... DROP INDEX ..., ADD UNIQUE KEY ...` statement (verified atomic on MariaDB 11.8.9 via
  a forced-failure test in the ADD clause — the DROP is rolled back too, original index survives intact);
  refuses with a precise, named error on any unrecognized definition; re-verifies the final state before
  reporting success; same bounded `lock_wait_timeout`/`innodb_lock_wait_timeout` (10s) as the M2 repair.
* **Repaired rollback**, sha256 `501ccd27b80354d2676f0cbd8ce32bd6a5f0eed39cdee988f8ade22dfe407e67` — same
  4-way classification pattern; the pre-existing "refuse while multi-item closures exist" duplicate-key guard
  re-tested and confirmed unchanged and still correct.
* **Cross-engine**: no divergence found for M3 (`INFORMATION_SCHEMA.STATISTICS` behaves identically on MySQL
  8+/9.7 and MariaDB 11.8.9, unlike `CHECK_CONSTRAINTS`, which the M2 repair found does differ) — confirmed
  empirically on both engines, not assumed safe from the M2 finding.

### Local verification summary (full detail in `P2_schema_foundation/MANIFEST.md`)

Clean install; idempotent re-run; recovery from the missing-index state (the key fix); rejection of three
kinds of unexpected existing definitions; atomicity of the combined statement under a forced failure; a
real-data test (duplicate tuple rejected, same-key-different-item accepted — the exact shape this migration
exists to unblock — existing rows unchanged); unrelated indexes/FKs preserved; bounded lock-wait concurrency
test; confirmed both key columns are `NOT NULL` on the real schema (so unique-index NULL-distinctness does
not apply here, checked rather than assumed); cross-engine confirmation on MySQL 9.7. Application-level
regression (`test_delivery_reconciliation.php`, `test_document_history.php`, `test_retailer_exposure.php`):
no new regressions.

### Read-only scan of remaining unapplied migrations for the same guard/drop-add pattern

* **M4** (`2026_09_18_delivery_rejection_returns.sql`): purely additive `CREATE TABLE IF NOT EXISTS` × 2 — no
  multi-statement guarded sequence at all. Not affected.
* **M5** (`2026_09_22_stock_movement_types.sql`): single atomic `ALTER TABLE ... MODIFY COLUMN` statement —
  structurally immune, no second statement for an interruption to fall between. Not affected.
* Neither file was modified under this task.

### Pre-existing, unrelated local-environment issue (disclosed, not caused by this task)

* Full regression testing surfaced that several checked-in stub test-schema files are stale relative to years
  of undocumented ad hoc `ALTER TABLE` statements applied directly to the real local dev databases (e.g.
  `order_items` missing pricing columns) — the same drift already disclosed during the M2 repair pass, not a
  new or separate finding. Not addressed further here; remains a deferred, out-of-scope follow-up item.

### Result

**LOCAL REPAIR COMPLETE, packaged, and verified. NOT executed against production.** P2's own packaged copies
(`P2_schema_foundation/files/database/migrations/2026_09_17_partial_delivery_closures_composite_idempotency.sql`
and `files/database/rollbacks/rollback_2026_09_17_partial_delivery_closures_composite_idempotency.sql`) and
`SHA256SUMS` updated to the repaired checksums; `P2_schema_foundation/MANIFEST.md` and `RECOVERY_MATRIX.md`
corrected to match, with the original checksums and findings preserved as audit evidence. M1 and M2 were not
touched by this task. Ready for its own go/no-go before any production execution.

---

## P2 / M3 (REPAIRED) — PRODUCTION EXECUTION — 2026-09-24

* **Authorized**: explicit go for the repaired revision only (migration sha256 beginning `6e503f1f4eeb`,
  rollback sha256 beginning `501ccd27b803`); the original migration/rollback revisions explicitly excluded
  from execution.

### Before execution

* **Checksum chain verified**: canonical migration file, `P2_schema_foundation`'s packaged copy, and its
  `SHA256SUMS` entry all agree exactly:
  `6e503f1f4eeb395aa84cb58ea9377bdd4f8deaf8289d32b13ea9e140f4d98a94`. Same three-way match confirmed for the
  rollback: `501ccd27b80354d2676f0cbd8ce32bd6a5f0eed39cdee988f8ade22dfe407e67`.
* **Rollback refusal guard reconfirmed**: the unconditional "refuse while multi-item closure rows exist"
  check (`SELECT COUNT(*) ... HAVING COUNT(*) > 1` → `SIGNAL 45000`) runs before the repaired state
  classification and is unchanged from the original — inspected directly in the file, not assumed from
  earlier local testing.
* **Production identity confirmed**: host `in-mum-web1994.main-hosting.eu`, `DB_NAME=u339720665_sadms`,
  tenant `dae0f79d-b2f8-4c9c-bbe2-e4c3bd22e90e` "My Distribution Company" — matches every prior action.
* **M1 reconfirmed intact**: `vehicle_plan_order_items` present, 0 rows.
* **M2 reconfirmed intact**: all 5 columns present on `vehicle_plan_orders`; FK `fk_vpo_released_by`
  present; unique key `uq_vpo_release_idempotency` present (2-column composite, as expected); both CHECK
  constraints (`chk_vpo_active_assignment`, `chk_vpo_release_fields_consistent`) present in their exact
  repaired final form (full clause text read and matched, not merely presence-checked); 25 rows unchanged.
* **`partial_delivery_closures` inspected**: table present, **0 rows** — empty-table precondition confirmed,
  so no data-compatibility question arises. `uq_pdc_idempotency`'s current definition read directly:
  `(tenant_id, idempotency_key)`, UNIQUE — the recognized original form, exactly the transition the repaired
  M3 is designed to make. All 10 other indexes and all FKs on the table enumerated for later comparison.
* **Fresh pre-M3 backup**: `~/sadms_release_backups/pre_m3_20260924_074221Z/`
  (`db_u339720665_sadms.sql.gz`, sha256 `2ef7b8f03f8541ab52494fb0e477aa2064561ea9d6c5e6cfa85d1766891bfaba`;
  `pre_m3_partial_delivery_closures_schema.txt` capturing the exact pre-M3 `SHOW CREATE TABLE`, sha256
  `0c75612a50562b8a6db2e82811681f99d204065153ca457faa3dd19083f325ec`). **Verified**: downloaded copies'
  checksums matched the server-recorded `SHA256SUMS` exactly; restored into a disposable MariaDB 11.8.9
  database (`sadms_pre_m3_verify_20260924`, dropped immediately after) — 55 tables, tenant row matched,
  `vehicle_plan_order_items` 0 rows, `vehicle_plan_orders` 25 rows, `partial_delivery_closures` 0 rows,
  restored `uq_pdc_idempotency` matched the live original form; `orders` count (971) cross-checked against a
  fresh live query — identical, confirming the backup is a current, faithful snapshot, not stale. Disposable
  DB and local temp copies both removed after verification.
* **Repaired migration staged**: `/tmp/m3_repaired_20260924.sql` on the server, mode 600; remote sha256
  reverified as `6e503f1f4eeb395aa84cb58ea9377bdd4f8deaf8289d32b13ea9e140f4d98a94` — exact match — before
  execution.

### Execution

* **Command**: `mysql "$DB_NAME" < /tmp/m3_repaired_20260924.sql` (credentials sourced from the server's own
  `.env`, never typed or printed). Tested session settings (`lock_wait_timeout`/`innodb_lock_wait_timeout =
  10`) and migration behavior unchanged from the verified local copy — nothing edited during execution.
* **Timing**: 2026-09-24T07:43:28Z – 2026-09-24T07:43:28Z (UTC; sub-second, matching local timing observed
  throughout testing on an empty table).
* **Exit code 0.** No errors, no warnings.

### Verification (all read-only, immediately after)

* **`uq_pdc_idempotency` final definition**: `(tenant_id, idempotency_key, order_item_id)`, in that exact
  column order, `NON_UNIQUE=0` — genuinely UNIQUE, exactly the intended final form.
* **Unrelated indexes preserved**: all 10 (`ix_pdc_tenant_order_item`, `ix_pdc_tenant_order`,
  `ix_pdc_source_plan`, `ix_pdc_source_event`, `ix_pdc_source_event_item`, `ix_pdc_tenant_reversed`,
  `fk_pdc_order`, `fk_pdc_order_item`, `fk_pdc_actor`, `fk_pdc_reversed_by`) plus `PRIMARY` — all present,
  unchanged.
* **All 8 foreign keys preserved**: `fk_pdc_actor`, `fk_pdc_order`, `fk_pdc_order_item`, `fk_pdc_reversed_by`,
  `fk_pdc_source_event`, `fk_pdc_source_event_item`, `fk_pdc_source_plan`, `fk_pdc_tenant` — all present with
  their original referenced tables/columns, matching the pre-execution `SHOW CREATE TABLE` capture exactly.
* **All 18 column definitions unchanged** — types and nullability identical to the pre-execution schema
  capture.
* **No business-data mutation**: `partial_delivery_closures` row count **0 — unchanged**.
* **M1 still intact**: table present, 0 rows.
* **M2 still intact**: 5 columns, 2 CHECK constraints, 25 rows in `vehicle_plan_orders` — all unchanged.
* **Table count**: 55 — unchanged (no table added or dropped).
* **Business-data sanity**: `orders` 971, `tenants` 1 — both read purely as a live-connection sanity check;
  identical to the pre-execution counts, confirming M3 touched only `partial_delivery_closures`'s own index
  definition and wrote no data anywhere.
* Staged file removed from the server after execution.

### Result

**SUCCESS.** Repaired M3 fully applied to production, byte-for-byte matching every local verification.
`uq_pdc_idempotency` is now `UNIQUE(tenant_id, idempotency_key, order_item_id)` in the exact intended form.
No business records were inserted, updated, or deleted. M1 and M2 remain intact and unchanged. M4, M5, any
backfill, and any application-file/frontend deployment were **not** run, per the standing instruction.

---

## P2 / M4 — PRODUCTION EXECUTION — 2026-09-24

* **Authorized**: explicit go for M4 as packaged (unmodified — confirmed during the M3 repair task's own
  read-only scan to have none of the M2/M3 guard-defect class).
* **File**: `database/migrations/2026_09_18_delivery_rejection_returns.sql`, sha256
  `ac0960e3a923ca86d6752c9c09d62b4761dff07fed8565a666591ef36ea3bd00`.

### Before execution

* **Checksum chain verified**: canonical file, `P2_schema_foundation`'s packaged copy, and its
  `SHA256SUMS` entry all agree exactly. Remote-staged file re-verified identical before execution (below).
* **Production identity confirmed**: host `in-mum-web1994.main-hosting.eu`, `DB_NAME=u339720665_sadms`,
  tenant `dae0f79d-b2f8-4c9c-bbe2-e4c3bd22e90e` "My Distribution Company".
* **M1 reconfirmed intact**: table present, 0 rows.
* **M2 reconfirmed intact**: 5 columns, FK, unique key, 2 CHECK constraints present; 25 rows unchanged.
* **M3 reconfirmed intact**: `uq_pdc_idempotency` = `(tenant_id, idempotency_key, order_item_id)`,
  `NON_UNIQUE=0`; `partial_delivery_closures` 0 rows.
* **Parent tables verified present**: `tenants`, `orders`, `order_items`, `delivery_event_items`, `products`,
  `users`, `stock_movements`, `vehicle_plans`, `vehicle_plan_orders` — all 9 tables M4's 16 foreign keys
  reference confirmed to exist.
* **Existing-table check**: `delivery_rejection_returns` and `delivery_return_reconsumptions` confirmed
  **absent** before execution — a clean `CREATE TABLE`, no existing definition to compare against, no
  `IF NOT EXISTS` compatibility assumption needed.
* **Baseline table count**: 55.
* **Fresh pre-M4 backup**: `~/sadms_release_backups/pre_m4_20260924_074744Z/`
  (`db_u339720665_sadms.sql.gz`, sha256 `9a6cabeb7484c075daecf4c913229ecab1f4f0b88178653358248127b632961c`;
  `pre_m4_table_list.txt`, sha256 `11a42969bd60dada7c421d858ad2677522387b14fe3a9c3b5b252f33f15e4b5a`).
  **Verified**: downloaded copies' checksums matched the server-recorded `SHA256SUMS` exactly; restored into
  a disposable MariaDB 11.8.9 database (`sadms_pre_m4_verify_20260924`, dropped immediately after) — 55
  tables, correct tenant, `orders` 972 (fresh live re-check: 973 — one order placed in the intervening
  minute, normal live-system drift, not staleness), `vehicle_plan_orders` 25, `partial_delivery_closures` 0,
  neither target table present. Disposable DB and local temp copies removed after verification.
* **Migration staged**: `/tmp/m4_20260924.sql` on the server, mode 600; remote sha256 reverified as
  `ac0960e3a923ca86d6752c9c09d62b4761dff07fed8565a666591ef36ea3bd00` — exact match — before execution.

### Execution

* **Command**: `mysql "$DB_NAME" < /tmp/m4_20260924.sql` (credentials sourced from the server's own `.env`,
  never typed or printed). Nothing edited during execution.
* **Timing**: 2026-09-24T07:48:46Z – 2026-09-24T07:48:46Z (UTC; sub-second — two `CREATE TABLE` statements
  against empty new tables).
* **Exit code 0.** No errors, no warnings.

### Verification (all read-only, immediately after)

* **Both tables exist**: `delivery_rejection_returns`, `delivery_return_reconsumptions`.
* **Both empty**: 0 rows each — no test/business records created.
* **Table count**: 55 → **57** — exactly +2, as expected.
* **Complete structural match, verified via `SHOW CREATE TABLE` against the migration file, not merely
  presence**: `delivery_rejection_returns` — all 18 columns (types/nullability/defaults), `PRIMARY KEY`,
  `uq_drr_idempotency (tenant_id, idempotency_key, delivery_event_item_id)`, 3 secondary indexes, 8 foreign
  keys, 4 CHECK constraints — all byte-identical to the source file's intent.
  `delivery_return_reconsumptions` — all 13 columns, `PRIMARY KEY`, 3 secondary indexes, 8 foreign keys, 2
  CHECK constraints — all byte-identical to the source file's intent. Both `ENGINE=InnoDB DEFAULT
  CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci`, matching the file.
* **M1 still intact**: table present, 0 rows.
* **M2 still intact**: 5 columns, 2 CHECK constraints, 25 rows in `vehicle_plan_orders` — unchanged.
* **M3 still intact**: `uq_pdc_idempotency` unchanged, `partial_delivery_closures` still 0 rows.
* **Business-data sanity**: `orders` 973, `tenants` 1 — consistent with the live count immediately before
  execution; no unrelated table touched.
* Staged file removed from the server after execution.

### Result

**SUCCESS.** Both tables created exactly as specified, empty, with every column/key/FK/constraint verified
against the migration file. Both `CREATE TABLE` statements completed (no partial-completion scenario arose —
noted for the record since it was explicitly anticipated). No business records created. M1, M2, and M3 remain
intact and unchanged. M5, any backfill, and any application-file/frontend deployment were **not** run, per
the standing instruction.

---

## P2 / M5 — PRODUCTION EXECUTION — 2026-09-24 — P2 COMPLETE

* **Authorized**: explicit go for M5 as packaged (unmodified — a single atomic `ALTER TABLE ... MODIFY
  COLUMN` wrapped in an idempotent guard; confirmed during the M3 read-only scan to be structurally immune to
  the M2/M3 guard-defect class).
* **File**: `database/migrations/2026_09_22_stock_movement_types.sql`, sha256
  `04b14e5ace1280aa098855474c0ea002ef4921f2095ce088b4ea8170006edad5`.

### Before execution

* **Checksum chain verified**: canonical file, `P2_schema_foundation`'s packaged copy, and its `SHA256SUMS`
  entry all agree exactly. Remote-staged file re-verified identical before execution (below).
* **Production identity confirmed**: host `in-mum-web1994.main-hosting.eu`, `DB_NAME=u339720665_sadms`,
  tenant `dae0f79d-b2f8-4c9c-bbe2-e4c3bd22e90e` "My Distribution Company".
* **M1–M4 reconfirmed intact**: M1 table present/0 rows; M2's 5 columns/FK/unique key/2 CHECK constraints
  present, 25 rows unchanged; M3's `uq_pdc_idempotency` = `(tenant_id, idempotency_key, order_item_id)`,
  `partial_delivery_closures` 0 rows; M4's two tables present, both 0 rows.
* **Current `stock_movements.type` inspected directly**: `enum('PURCHASE','SALE','RETURN','ADJUSTMENT',
  'DAMAGE')`, `NOT NULL`, no default — the exact pre-migration form the guard expects (not already applied,
  not unexpected). Migration preserves all 5 existing values in their original order/positions, appending
  only `REJECTED_RETURN` and `RETURN_REDISPATCH` at the end.
* **Row count and type distribution refreshed live, not assumed from the 2026-09-22 rehearsal's 1,341 rows**:
  **1,925** rows — `PURCHASE` 100, `SALE` 1609, `RETURN` 213, `ADJUSTMENT` 2, `DAMAGE` 1 (sums to 1,925).
* **Fresh pre-M5 backup** (recovery backup — retained): `~/sadms_release_backups/pre_m5_20260924_075353Z/`
  (`db_u339720665_sadms.sql.gz`, sha256 `44852dd4df81328ec340c4285bedb6a7ecb76a3ca75e4b914876552d0a649a91`;
  `pre_m5_stock_movements_schema.txt`, sha256
  `255272aa1a8e050a233a4db6cfd0c9db4c8aed85e243878daeafbf1744212bf0`; `pre_m5_type_distribution.txt`, sha256
  `23d6de97b1c41bbb8ed3776cd5beacc147122a6b28f68b0a82d3a77de8aedaf8`). **Verified**: downloaded copies'
  checksums matched the server-recorded `SHA256SUMS` exactly; restored into a disposable MariaDB 11.8.9
  database (`sadms_pre_m5_verify_20260924`, dropped immediately after verification — only the disposable
  copy and local temp files were removed, the server-side recovery backup itself was retained) — 57 tables,
  correct tenant, 1,925 rows, identical type distribution, original 5-value ENUM confirmed; a fresh live
  `SELECT COUNT(*)` immediately after matched exactly (1,925 = 1,925, no drift).
* **Migration staged**: `/tmp/m5_20260924.sql` on the server, mode 600; remote sha256 reverified as
  `04b14e5ace1280aa098855474c0ea002ef4921f2095ce088b4ea8170006edad5` — exact match — before execution.

### Execution

* **Command**: `mysql "$DB_NAME" < /tmp/m5_20260924.sql` (credentials sourced from the server's own `.env`,
  never typed or printed). Nothing edited during execution.
* **Timing**: 2026-09-24T07:56:18Z – 2026-09-24T07:56:18Z (UTC; sub-second — a metadata-only `ALTER TABLE
  ... MODIFY COLUMN` on 1,925 rows, matching the rehearsal's own 0.1s timing).
* **Exit code 0. No errors. No warnings** (the `mysql` CLI prints warnings automatically when present; none
  appeared — consistent with a pure enum-append, which cannot truncate or coerce any existing value).

### Verification (all read-only, immediately after)

* **Full column definition**: `type` = `enum('PURCHASE','SALE','RETURN','ADJUSTMENT','DAMAGE',
  'REJECTED_RETURN','RETURN_REDISPATCH')` — all 5 original values preserved in their exact original
  order/positions; `NOT NULL` preserved; no default (unchanged); `utf8mb4`/`utf8mb4_unicode_ci` (unchanged).
* **Full `SHOW CREATE TABLE`**: every other column, index, and foreign key on `stock_movements`
  byte-identical to before — only the `type` column's own enum list changed.
* **Row count**: 1,925 — **unchanged**. **Type distribution**: `PURCHASE` 100, `SALE` 1609, `RETURN` 213,
  `ADJUSTMENT` 2, `DAMAGE` 1 — **byte-identical to the pre-execution capture**. No business-data mutation,
  no truncation, no coercion.
* **M1–M4 all reconfirmed intact and unchanged** (same checks as pre-execution, all identical results).
* **Table count**: 57 — unchanged (no table added or dropped; this migration only modifies one column).
* **Business-data sanity**: `orders` 974, `tenants` 1 — consistent with ongoing live activity; no unrelated
  table touched.
* Staged file removed from the server after execution.

### Result

**SUCCESS.** `stock_movements.type` widened exactly as specified; all existing values and their positions
preserved; zero data mutation. M1–M4 remain intact and unchanged. **This completes all five P2 migrations on
production (M1–M5).** No backfill or application-file/frontend deployment was run, per the standing
instruction.

---

## P1 — BACKEND PAYLOAD PRODUCTION DEPLOYMENT — 2026-09-24 (frontend NOT deployed, by design)

* **Authorized**: backend payload only — 4 files, including the reviewed, tested company-settings write
  guard. Explicit exclusions: shared canonical P9 controller not substituted; only P1's own packaged files
  used. Frontend cutover deferred to P10 per this checkpoint's own accepted recommendation, with the
  documented P3–P6 capability/404 UX limitation retained in this record (see
  `.release-audit/FRONTEND_CUTOVER_ASSESSMENT_2026-09-24.md` for the full finding: the live 7G4 frontend's
  `close-remaining` mutation hook predates this project's capability-registry fix and could show as
  clickable slightly before its own route exists once P3 deploys — resulting in a clean 404, never a
  data-safety issue, self-resolving once each of P4/P5/P6 ships).

### Shell/background-process check (before deployment)

* Investigated a slow bash loop (task id `bvykx2etu`) backgrounded during the prior checkpoint, which wrote
  to the same two files (`UPLOAD_LIST_new_assets.txt`, `ALREADY_ON_ORIGIN.txt`) inside the frozen frontend
  candidate package. Confirmed via `ps`: no matching process currently running. Confirmed via file mtimes and
  line counts: both files still hold exactly the correct, Python-script-generated content (111/24), unchanged
  for 9+ minutes prior to this deployment — the background loop finished (or was superseded) harmlessly
  before it could overwrite the frozen candidate. Nothing was terminated (nothing needed to be); no unrelated
  work was touched.

### Before deployment

* **Baseline refreshed**: `routes.php` sha256 `f3b5dbf85a6b1749a3883f4d731ec537c7a22453185a12feba0447579e5e8414`,
  live `index.html` sha256 `115955ce77b6b5828b6aa8525db4a63cf5f2216c7b951d8d960ccc6b0935afda`, 67 PHP files —
  all match the recorded baseline exactly, no drift since the prior checkpoint.
* **M1–M5 reconfirmed intact** (all 5 read-only checks, identical to their known-good state).
* **Both new files reconfirmed absent**: `src/Http/Controllers/CompanyController.php`,
  `src/Support/CompanyLogo.php` — neither exists, confirmed via direct `ls`, not assumed.
* **All 4 payload checksums verified** against `P1_company_settings/SHA256SUMS`:
  `CompanyController.php` = `180c9d554f328ed7872a18c15cc715cd2b3470e1e089eca411122351304e18cf` (exact match
  to the required guarded checksum); `CompanyLogo.php` = `98f3e8d28a6dd897acfc8f0e415cf2fa16dcd156486492d5e437f090e2357863`;
  `DocumentBuilder.php` = `27c89a49bc21e299411b2feffc2c963e90bcd8302c09a748c63724544053216a`; patched
  `routes.php` = `773de564549cd52670e697866ea0855bff5cea855e3314aa2178e1df6b7fcce9`.
* **`routes.php` patch re-applied to a freshly-pulled copy of the actual live file** (not the earlier
  checkpoint's stale copy) — applied cleanly, output byte-identical to the packaged `files/src/routes.php`,
  `php -l` clean.
* **Pre-P1 backup**: `~/sadms_release_backups/pre_p1_20260924_090757Z/` —
  `routes.php.bak_before_p1_20260924_090757Z` (sha256 `f3b5dbf85a6b…`),
  `DocumentBuilder.php.bak_before_p1_20260924_090757Z` (sha256 `04b3bf0a3dff8ce65236d8afe10899c26e7dfa2a4a515e79b9ecea1e927e21bb`),
  `PRE_P1_STATE.txt` (records both new files' confirmed absence, and the live `index.html` hash at this
  moment). **Verified**: downloaded copies' checksums matched the server-recorded `SHA256SUMS` exactly.
* **Live frontend state recorded for later comparison**: `index.html` + all 3885 files under
  `public_html/assets/` hashed (3886 lines total) immediately before any backend file was touched.
* **All 4 candidate files staged** at `/tmp/p1_stage_20260924/` (mode 600), remote checksums and `php -l`
  reverified on the server's own PHP 8.2.33 — all 4 matched exactly and linted clean.

### Deployment (dependency order; new routes exposed only after their controller exists)

1. `src/Support/CompanyLogo.php` — new, no dependencies.
2. `src/Domain/DocumentBuilder.php` — replaced (depends on `CompanyLogo`).
3. `src/Http/Controllers/CompanyController.php` — new (depends on `CompanyLogo`).
4. `src/routes.php` — patched LAST (this is what actually exposes `/company`; depends on
   `CompanyController` already being in place).

All four copied with `chmod 644`, matching the existing file-permission convention on this host (spot-checked
against neighboring files first). Timing: 2026-09-24T09:08:37Z (all four steps, sub-second each).

### Verification (all read-only, immediately after)

* **Deployed hashes**: all 4 files re-hashed in place — exact match to the reviewed payload, no drift during
  transfer.
* **Guard present**: the "TEMPORARY, P1-deployment-window-only guard" comment and its `throw
  HttpException::conflict(...)` confirmed present in the live, deployed `CompanyController.php`.
* **`php -l` clean** on all 4 files, in place on the server.
* **`src/` file count**: 69 (67 + 2 new) — exactly as expected.
* **Auth/role restrictions intact**: `GET /api/v1/company` unauthenticated → **401** (route now exists — was
  404 before — and the SUPER_ADMIN auth check runs correctly); `PATCH /api/v1/company` unauthenticated →
  **401** (auth is checked before the write guard even executes, confirming the guard did not disturb the
  auth pipeline); `GET /api/v1/orders` unauthenticated → **401**, unchanged, confirming an unrelated
  pre-existing route was not affected by the `routes.php` patch.
* **Public site**: `https://sadms.shop/` → 200. **API health**: `/api/health` → 200.
* **No new application errors**: no PHP error log reachable at the usual paths on this host (consistent with
  prior sessions), and `php -l` + clean 401/200 responses on every checked route together show no fatal/parse
  errors were introduced.
* **Frontend unchanged**: re-hashed `index.html` + all `public_html/assets/` files (3886 lines) after
  deployment — **diffed against the pre-deployment capture: zero differences, byte-for-byte identical.** No
  frontend file was touched, as required.
* **M1–M5 reconfirmed intact** after deployment (all 5 checks, identical results to the pre-deployment check).
* **No company-settings save attempted; no production test records created.**
* **Authenticated UI checks (including the owner's Orders-list check) remain explicitly PENDING** — no
  existing authorized session was available to this task, and public HTTP 200 checks are not claimed as a
  substitute, per instruction.
* Staged directory `/tmp/p1_stage_20260924/` removed from the server after deployment.

### Result

**SUCCESS.** P1's backend payload (including the tested write guard) is live on production, verified
byte-for-byte against the reviewed package. Frontend is untouched (7G4 remains live, confirmed unchanged).
M1–M5 remain intact. No company-settings write occurred or is currently possible (guard active, verified via
route/auth behavior; full write-refusal behavior itself was tested locally, not re-tested against production
per "do not save company settings or create production test records"). Owner's authenticated Orders-list
check, and all other authenticated UI checks, remain pending. P7, P3, and every later package, and the
frontend cutover, were **not** touched, per the standing instruction.

---

## P7 — SCHEMA_MIGRATIONS TRACKING TABLE — 2026-09-24 (LIMITED SUBTASK ONLY)

* **Authorized**: creating `schema_migrations` and recording evidence-backed migration history only. No cron
  changes, alert configuration, backup pruning, off-host uploads, or application deployment were in scope or
  performed.
* **File**: `database/schema_migrations.sql`, sha256
  `6d46371bffd3babbcf66abd9fcef466188dc4665ed210e765edf9582e330b5f1` — verified against `P7_operations/`'s
  packaged copy and its own `SHA256SUMS` entry, exact match.

### Before execution

* **All 18 proposed historical entries individually reviewed against fresh production schema evidence** (not
  merely trusted from the file's own 2026-09-21 claim): one distinctive object per migration
  (table/column/ENUM value set) checked directly via `information_schema`, read-only. All 18 confirmed
  present and correct — including both `ENUM` columns (`number_sequences.document_type`,
  `users.role`) matched character-for-character against each migration's own definition. No discrepancies
  found; nothing needed correction or rejection.
* **`schema_migrations` confirmed absent** before execution (clean create, nothing to preserve or overwrite).
* **`document_seller_snapshots` (P9/M6) confirmed absent** — correctly excluded from this file; not marked
  applied.
* **M1–M5 addendum constructed** (`database/schema_migrations_m1_m5_addendum_2026-09-24.sql`) with real,
  non-invented evidence: `applied_at` for each is the actual recorded production execution timestamp from
  this log's own M1–M5 entries above (M1 `2026-09-23T18:37:06Z`; M2 repaired `2026-09-24T07:10:57Z`; M3
  repaired `2026-09-24T07:43:28Z`; M4 `2026-09-24T07:48:46Z`; M5 `2026-09-24T07:56:18Z`); `verified_at` uses
  `NOW(3)` (the genuine moment of this reconciliation, not a guess); `notes` records the **repaired**
  checksums actually executed for M2 (`3333b7a2761f…`) and M3 (`6e503f1f4eeb…`), each alongside its
  original, refused/superseded checksum as audit history, plus the plain sha256 for M1/M4/M5.
* **Combined SQL** (original file + addendum, byte-concatenated, nothing else changed): sha256
  `28d22b05c0113193f4816a90bb0da117e4f6ee728592e27b7951e721e05579af`. **Tested first on a disposable local
  MariaDB 11.8.9 database** (`sadms_schema_migrations_test`, dropped after) — clean execution, 23 rows,
  table definition matches the reviewed schema exactly.
* **Fresh pre-P7 backup**: `~/sadms_release_backups/pre_p7_schema_migrations_20260924_094217Z/`
  (`db_u339720665_sadms.sql.gz`, sha256 `79d27e21f58f99eac02b1dc281d0c3e9f2089f9d34a802d43cdb5688b5becda0`;
  `pre_p7_table_list.txt`, sha256 `e3f2585bfa820ba37674356fe60c3a4b06ac1e1263fee2f2c05a322abdcd97c2`).
  **Verified**: downloaded copies' checksums matched exactly; restored into a disposable MariaDB 11.8.9
  database (dropped after) — 57 tables (matching live production's pre-execution count exactly, `
  schema_migrations` correctly absent), cross-checked against a fresh live table count (57 = 57). Disposable
  DB and local temp copies removed after verification.
* **Combined SQL staged**: `/tmp/schema_migrations_combined_2026-09-24.sql` on the server, mode 600; remote
  sha256 reverified as `28d22b05c0113193f4816a90bb0da117e4f6ee728592e27b7951e721e05579af` — exact match —
  before execution.

### Execution

* **Command**: `mysql "$DB_NAME" < /tmp/schema_migrations_combined_2026-09-24.sql` (credentials from the
  server's own `.env`, never printed).
* **Timing**: 2026-09-24T09:45:59Z, exit code 0, no errors, no warnings.

### Verification (all read-only, immediately after)

* **Table definition**: matches the reviewed schema exactly (`filename VARCHAR(191) PRIMARY KEY`,
  `applied_at`/`verified_at DATETIME(3)`, `verified_via VARCHAR(191)`, `notes VARCHAR(500)`,
  `ENGINE=InnoDB CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci`).
* **23 rows total** (18 original + 5 new), each checked individually: filenames, `applied_at` values, and
  `verified_via`/`notes` all match what was reviewed — no drift between staged and executed content.
* **Zero future-dated `applied_at`** (`SELECT COUNT(*) WHERE applied_at > NOW()` → 0).
* **Zero duplicate filenames** (PRIMARY KEY plus an explicit `GROUP BY ... HAVING COUNT(*) > 1` check, both
  confirm none).
* **`document_seller_snapshots` / P9 / M6 NOT recorded as applied** — confirmed absent from the table.
* **M1–M5 rows carry the correct real `applied_at` timestamps and the repaired M2/M3 checksums** in `notes`,
  exactly as constructed.
* **Table count**: 57 → **58** — exactly +1, the new tracking table only.
* **M1–M5 reconfirmed intact** (all 5 checks, identical to their known-good state).
* **Business-data sanity**: `orders` 975 (consistent live growth), `tenants.updated_at` unchanged
  (`2026-08-03 16:32:43.170` — confirms no write occurred anywhere else).
* **P1's guarded backend unchanged**: all 4 file hashes re-verified byte-identical to the deployed payload.
* **7G4 frontend unchanged**: live `index.html` sha256 still `115955ce77b6b5828b6aa8525db4a63cf5f2216c7b951d8d960ccc6b0935afda`.
* Staged file removed from the server after execution.

### Result

**SUCCESS — this P7 subtask only.** `schema_migrations` created and populated with 23 evidence-backed rows
(18 pre-2026-09-21 migrations, individually reverified against live production; M1–M5 with real execution
timestamps and repaired-checksum history for M2/M3). **This does NOT mark P7 as a whole complete** — cron
verification/configuration, failure alerting, `backup_uploads.sh` installation + its weekly cron entry,
off-host backup destination, and daily-set retention/pruning all remain explicitly **PENDING**, per
instruction. Nothing else on production was touched.

---

## P3 — BACKEND CONVERGENCE — PRODUCTION DEPLOYMENT — 2026-09-24 (backend only; no route, frontend, schema, or cron change)

* **Authorized**: the reviewed 16-file P3 backend package only. No `routes.php` change, no frontend, no
  company-settings change, no schema, no cron. P1's write guard preserved. No P9 or later package.

### Before deployment

* **Package verified**: all 16 files match `SHA256SUMS` exactly (10 replaced, 6 new — cross-checked against
  the manifest's own classification).
* **Actual cumulative POST-P1 baseline established fresh** (not the stale pre-P1 67-file/original-routes.php
  state): `routes.php` sha256 `773de564549c…` (P1-patched, correct), live `index.html` sha256
  `115955ce77b6…` (7G4, unchanged), `src/` = **69** PHP files (67 + P1's 2 new) — all three match
  `DEPLOYMENT_LOG.md`'s own P1 entry exactly, confirming no drift since P1's deployment.
* **Zero file-path overlap between P1's 4 files and P3's 16 files** confirmed directly (`comm` against both
  file lists) — P3 cannot touch `CompanyController.php`, `CompanyLogo.php`, `DocumentBuilder.php`, or
  `routes.php` by construction, not merely by intent.
* **All 10 "replacement" diffs re-applied to freshly-downloaded copies of the ACTUAL live files** (not
  assumed from the package's own build-time claim) — all 10 applied cleanly and produced output byte-for-byte
  identical to the packaged target file. **Zero drift found; nothing to stop for.**
* **All 6 "new" files reconfirmed absent** via direct `ls` on the live server, immediately before backup.
* **Rollback-compatibility evidence (`rollback_compat.php`) confirmed to apply to the actual current
  code**: since the live pre-P3 files are proven byte-identical to what the diffs (and therefore the
  original rehearsal) were built against, the existing "baseline code correctly reads P3-written snapshot
  rows" evidence transfers directly — not re-derived, but its premise (that "baseline" means the actual live
  code) is now verified rather than assumed.
* **Dependency graph mapped** among the 16 files (via `use App\…` / `new …` grep, not assumed): 5 new leaf
  files with no interdependencies (`Capabilities`, `RemainingQuantityService`,
  `VehiclePlanSnapshotReadService`, `RetailerExposure`, `DeliveryReturnService` — each depends only on
  pre-existing `App\Core\*`/`Support\Money`/`Support\Uuid`, confirmed present); `DeliveryReturnController`
  depends on `DeliveryReturnService`; the 10 replaced files depend on various new leaf files
  (`DeliveryReconciliationService`→`Capabilities`; `OrderService`→`RetailerExposure`+`DeliveryReturnService`;
  `Stock`→`DeliveryReturnService`; `VehiclePlanService`→`DeliveryReturnService`;
  `VehiclePlanController`→`RemainingQuantityService`+`VehiclePlanSnapshotReadService`;
  `VehiclePlanSummaryController`→`VehiclePlanSnapshotReadService`).
* **Fresh pre-P3 backup**: `~/sadms_release_backups/pre_p3_20260924_095742Z/` —
  `db_u339720665_sadms.sql.gz` (sha256 `1af2e2f4debd513726fab2cd6116146799335fc3b95efad119d26cfea56eaf49`),
  the 10 files-to-be-replaced individually backed up under `files_before_p3/` (10 separate checksums),
  `PRE_P3_STATE.txt` recording all 6 new-file absence checks plus `routes.php`/`index.html`/
  `CompanyController.php`/`DocumentBuilder.php` hashes for later comparison. **Verified**: downloaded copies'
  checksums matched exactly; DB dump restored into a disposable MariaDB 11.8.9 database (dropped after) — 58
  tables, `schema_migrations` present with 23 rows, cross-checked against a fresh live count (58=58, 23=23).
  Disposable DB and local temp copies removed after verification.
* **All 16 files staged** at `/tmp/p3_stage_20260924/` (mode 600); remote checksums and `php -l` reverified
  on the server's own PHP 8.2.33 — all 16 matched exactly and linted clean.

### Deployment (sequential file copies — NOT an atomic operation; no atomic mechanism exists for this)

1. 5 new leaf files (no interdependencies): `Support/Capabilities.php`, `Domain/RemainingQuantityService.php`,
   `Domain/VehiclePlanSnapshotReadService.php`, `Domain/RetailerExposure.php`, `Domain/DeliveryReturnService.php`.
2. `Http/Controllers/DeliveryReturnController.php` (depends on step 1's `DeliveryReturnService.php`).
3. The 10 replaced files (their new-file dependencies now in place): `DeliveryItemProgressService.php`,
   `DeliveryReconciliationService.php`, `DriverPortalService.php`, `OrderService.php`,
   `PodEvidenceService.php`, `Stock.php`, `VehiclePlanService.php`,
   `Http/Controllers/DeliveryReconciliationController.php`, `Http/Controllers/VehiclePlanController.php`,
   `Http/Controllers/VehiclePlanSummaryController.php`.

All copied with `chmod 644`. Timing: 2026-09-24T09:58:43Z (all three steps, sub-second total). `routes.php`,
the frontend, company settings, schema, and cron were not touched by any step.

### Verification (all read-only, immediately after)

* **All 16 deployed hashes** re-checked in place — exact match to the reviewed payload.
* **`php -l` clean** on all 16 files, in place on the server.
* **All 16 classes confirmed to actually load** via the real production autoloader (`spl_autoload_register`
  in `src/autoload.php`), not merely syntax-checked: a small read-only script ran `class_exists()` (which
  triggers autoloading) against all 6 new and all 10 replaced class names — **all 16 loaded successfully**,
  no fatal errors. Script removed after the check.
* **P1's write guard confirmed unchanged**: `CompanyController.php` sha256 still `180c9d554f32…`, the
  `throw HttpException::conflict(...)` refusal still present (grep count 1).
* **`routes.php`/`DocumentBuilder.php`/`index.html` confirmed unchanged**: all three hashes identical to
  their P1-deployment values.
* **`src/` file count**: 69 → **75** (69 + 6 new) — exactly as expected.
* **Public site**: 200. **API health**: 200. **Route sanity** (unauthenticated, unchanged behavior):
  `GET /company` → 401 (unaffected), `GET /orders` → 401 (unaffected), `GET /vehicle-plans` → 401 (P3
  touches this controller's implementation but the route itself still resolves correctly, auth still
  enforced, no 404/500).
* **Frontend fully unchanged**: `index.html` + all 3885 asset files re-hashed (3886 lines) — identical count
  and `index.html` hash to the post-P1 state; P3 deploys zero frontend files by construction, so this
  confirms no accidental touch.
* **M1–M5 reconfirmed intact**, **migration ledger unchanged at 23 rows**.
* **`vehicle_plan_order_items` row count: 0`** — no real user has created a plan since deployment (moments
  ago); this is expected, not a check failure — P3 introduces no new route, so nothing new is
  externally triggerable yet, and any future real snapshot write is explicitly preserved per instruction
  (not something to prevent or roll back).
* **`tenants.updated_at` unchanged** — no company-settings write occurred.
* **Authenticated read-only checks** (driver details, eligible orders, plan details, summary, reconciliation
  responses, additive fields, `capabilities` map against actual registered routes): **NOT performed — no
  existing authorized authenticated session was available to this task.** Explicitly left pending, per
  instruction; no plans created, no deliveries closed, no orders cancelled, no business records touched to
  manufacture a test session.
* Staged directory `/tmp/p3_stage_20260924/` removed from the server after deployment.

### Result

**SUCCESS.** P3's 16-file backend payload is live on production, verified byte-for-byte against the reviewed
package, with the actual dependency order respected (not merely documented). P1's write guard, `routes.php`,
`DocumentBuilder.php`, and the entire 7G4 frontend are all confirmed unchanged. M1–M5 and the migration
ledger remain intact. **No new mutation route exists yet** — P3 ships convergence only; `capabilities` still
report `false` until P4/P5/P6 register their own routes. Authenticated UI/API checks (including the owner's
Orders-list check) remain explicitly pending. P9 and every later package were **not** touched, per the
standing instruction.

---

## P9 / M6 — `2026_09_23_document_seller_snapshots.sql` — PRODUCTION EXECUTION — 2026-09-24 (migration only)

* **Authorized**: M6 only, after a recovery precheck following a local background-task interruption
  (unrelated to production — a memory-pressure kill of a stale local frontend-asset-classification task from
  an earlier checkpoint). No P9 application files, backfill, or `CompanyController.php` replacement in scope.

### Recovery precheck (before anything else)

* **No P9 operation had started**: no P9/M6-related staged files found anywhere under `/tmp` on the server;
  `document_seller_snapshots` table confirmed absent; `src/Domain/DocumentSellerSnapshot.php` confirmed
  absent.
* **P3's all 16 deployed file hashes reconfirmed** — exact match to `DEPLOYMENT_LOG.md`'s own P3 entry, no
  drift.
* **P1's write guard reconfirmed deployed and unchanged**: `CompanyController.php` sha256 still
  `180c9d554f32…`, refusal still present.
* **`routes.php`/live `index.html` reconfirmed unchanged**.
* **M1–M5 and the P7 migration ledger (23 rows) reconfirmed intact.**
* The killed local background task (`bvykx2etu`, a stale asset-classification loop from an earlier
  checkpoint, already superseded by its own Python-script replacement at that time) was confirmed to have
  produced no output and to have left the frozen frontend candidate package's files unchanged since their
  original correct generation — nothing there needed restarting or repairing.

### Before execution

* **Checksum chain verified**: canonical migration file, `P9_document_history`'s packaged copy, and its
  manifest/`SHA256SUMS` entries all agree exactly:
  `76fb3ba9f0fc7575f4cc9728aef41c87c0dec68b3d8d4118fbc7ff13132553b3`.
* **Target table confirmed absent** on production (checked directly during the recovery precheck above) — a
  clean `CREATE TABLE`, nothing existing to inspect or preserve.
* **Fresh pre-M6 backup**: `~/sadms_release_backups/pre_m6_20260924_140727Z/`
  (`db_u339720665_sadms.sql.gz`, sha256 `3e4683e1f0eff102b014fe0b5012cdcdf83961632a58e7eba0edc772ad95dc5d`;
  `pre_m6_table_list.txt`, sha256 `6761bad3fdab6063c9ad59e2ac4080b1938352b395c44c5ff2326d490ed1fab6`;
  `pre_m6_ledger_count.txt`, sha256 `076320a2a08267b4c026d06573bba408ea68841e73cdc20e62cce59de165ece3`).
  **Verified**: downloaded copies' checksums matched exactly; restored into a disposable MariaDB 11.8.9
  database (dropped after) — 58 tables, `document_seller_snapshots` correctly absent, 23 ledger rows,
  cross-checked against fresh live counts (58=58, 23=23). Disposable DB and local temp copies removed after
  verification.
* **Migration staged**: `/tmp/m6_20260924.sql` on the server, mode 600; remote sha256 reverified as
  `76fb3ba9f0fc7575f4cc9728aef41c87c0dec68b3d8d4118fbc7ff13132553b3` — exact match — before execution.

### Execution

* **Command**: `mysql "$DB_NAME" < /tmp/m6_20260924.sql` (credentials from the server's own `.env`, never
  printed).
* **Timing**: 2026-09-24T14:08:01Z – 2026-09-24T14:08:02Z (UTC), exit code 0, no errors, no warnings.

### Verification (all read-only, immediately after)

* **Full table definition**: all 18 columns (types/nullability/defaults), `PRIMARY KEY`,
  `uq_dss_document (tenant_id, document_type, document_id)` UNIQUE, `ix_dss_tenant_type` secondary index,
  `fk_dss_tenant` FK to `tenants` — all match the migration file exactly.
* **Row count**: 0 — confirmed empty.
* **Table count**: 58 → **59** — exactly +1.
* **M1–M5 reconfirmed intact** (all 5 checks, identical results).
* **Business-data sanity**: `orders` 984, `invoices` 827, `credit_notes` 0, `tenants` 1 — read-only checks
  only; M6 touches none of these tables.
* Staged file removed from the server after execution.

### Migration ledger updated

* `schema_migrations` now has **24 rows** (was 23): added
  `2026_09_23_document_seller_snapshots.sql`, `applied_at` = `2026-09-24 14:08:01.000` (the real execution
  start time above, not invented), `verified_at` = `NOW(3)` at insertion, `verified_via` =
  "production execution + immediate post-execution schema verification", `notes` = the migration's actual
  sha256.

### Result

**SUCCESS.** M6 applied to production, verified byte-for-byte against the reviewed migration, table empty,
M1–M5 intact, ledger updated with real evidence. **P9's remaining actions — application file replacement
(`DocumentSellerSnapshot.php` new; `OrderService.php`, `CreditNoteService.php`, `DocumentController.php`,
`DocumentBuilder.php`, `CompanyController.php` superseded/replaced), the legacy-baseline backfill, and any
company-settings save — were NOT performed, per the standing instruction.** P1's temporary write guard
remains in place and untouched. Frontend cutover remains deferred to P10.

---

## P9 — BACKEND DEPLOYMENT, LEGACY BACKFILL, CONTROLLER TRANSITION — 2026-09-24

* **Authorized**: the remaining reviewed P9 backend deployment (5 files, excluding `CompanyController.php`
  initially), the legacy seller-snapshot backfill, and the `CompanyController.php` transition — gated on
  document-protection verification passing first. M6 (already applied) not rerun. Frontend untouched.

### 1. Baseline verification and backups

* **All 9 P9 packaged files verified against `SHA256SUMS`** (`sha256sum -c`) — all OK.
* **Actual cumulative baseline confirmed for each replacement, not assumed**:
  `OrderService.php` live hash `ed0ebff6f64d…` = exactly P3's deployed hash (correct POST-P3 baseline).
  `DocumentBuilder.php` live hash `27c89a49bc21…` = exactly P1's deployed hash. `CompanyController.php` live
  hash `180c9d554f32…` = exactly P1's guard (confirmed intact). `CreditNoteService.php`/`DocumentController.php`
  captured fresh from the live server (no package predecessor).
* **`Domain__OrderService.php.diff_from_P3` and `Domain__DocumentBuilder.php.diff_from_P1` applied to the
  actual live files** — both produced output byte-identical to P9's packaged targets. **Zero drift.**
* **`Http__Controllers__CompanyController.php.diff_from_P1` did NOT apply cleanly to the live file** —
  investigated, not treated as a stop condition: the live file is P1's *original* file plus this session's
  own separately-authorized temporary write guard, which `diff_from_P1` (built against P1's unmodified
  original) has no knowledge of. **Proven, not assumed**: reversing the write-guard's own diff against the
  live file reproduced P1's true original byte-for-byte (sha256 `398cda1ce602…`, exact match); applying
  P9's `diff_from_P1` to that reconstructed original then produced P9's exact packaged target
  (`425f61d6c51b…`, exact match). This confirms the eventual replacement is correct and does not "undo" the
  guard destructively — it is the intended transition, deployed only after verification (below).
* **`CreditNoteService.php`/`DocumentController.php` diffs reviewed directly** (live vs. target, no
  package-diff available) — confirmed minimal, additive, matching the manifest's own description exactly:
  one `DocumentSellerSnapshot::captureAtIssue()` call added to `CreditNoteService::issue()`; snapshot-first
  reads plus a `legacyNote()` helper added to `DocumentController`. No change to numbering, dates, statuses,
  amounts, tax calculations, or the untouched `purchaseOrder()`/`challan()` methods.
* **`DocumentSellerSnapshot.php` confirmed absent** before deployment.
* **Fresh pre-P9 backup**: `~/sadms_release_backups/pre_p9_20260924_141747Z/` — DB dump
  (`db_u339720665_sadms.sql.gz`, sha256 `1fb55c82cc95613b8766269f2e59e300bbf616e805271d68b8191b638678a864`),
  the 5 files-to-be-replaced individually backed up under `files_before_p9/` (5 separate checksums,
  matching their live pre-P9 hashes exactly), `PRE_P9_STATE.txt` (sha256
  `e9fd948e9a09f417204826647feb5d2bcad3f54362e27fa13ef460c5299c460e`) recording the
  `DocumentSellerSnapshot.php` absence check and `routes.php`/`index.html` hashes. **Verified**: downloaded
  copies' checksums matched exactly; DB dump restored into a disposable MariaDB 11.8.9 database (dropped
  after) — 59 tables, `document_seller_snapshots` present and empty, 24 ledger rows, cross-checked against
  fresh live counts (59=59, 24=24). Disposable DB and local temp copies removed after verification.

### 2. Deploy capture support

* **Dependency order**: `DocumentSellerSnapshot.php` first (confirmed leaf — only depends on pre-existing
  `App\Core\Database`, `App\Support\CompanyLogo`, `App\Support\Uuid`), then the 4 reviewed replacements
  (`OrderService.php`, `CreditNoteService.php`, `DocumentController.php`, `DocumentBuilder.php`).
  `CompanyController.php` explicitly NOT touched at this stage.
* **Timing**: 2026-09-24T14:20:07Z, `chmod 644` throughout.
* **Verified**: all 5 hashes match exactly; `php -l` clean on all 5, in place; **all 5 classes confirmed to
  actually load** via the real production autoloader (`class_exists()`, not merely syntax-checked);
  `CompanyController.php` reconfirmed unchanged (`180c9d554f32…`, guard still present); public site 200, API
  health 200, `GET /company`/`GET /orders` unauthenticated → 401 (unaffected).

### 3. Backfill preview and execution

* **`--dry-run` verified as a real, implemented flag by reading the script's own code** (not assumed from
  documentation alone) — `if ($dryRun) { …continue; }`, writes nothing.
* **Independent read-only SQL count taken BEFORE running the script**: single tenant (My Distribution
  Company), 827 invoices total / 0 already preserved / 827 needing a snapshot; `credit_notes` table
  genuinely empty (0 rows of any status, confirmed via `GROUP BY status` returning no rows) → 0 credit notes
  needing a snapshot.
* **Script's own `--dry-run` cross-checked against the independent count**: "827 invoice(s), 0 credit
  note(s) pending" — **exact match**. Confirmed `document_seller_snapshots` still 0 rows after the dry run.
* **Script staged and verified**: sha256 `3874c8a838ae7882c5fe32b662abd322de7b517bbb5a77eafe22181ba03fdf77`,
  matches canonical/packaged/`SHA256SUMS` exactly; placed at its own documented location
  (`scripts/backfill_document_seller_snapshots.php`, alongside the pre-existing `backup_pod.sh`) since its
  own `require __DIR__ . '/../src/autoload.php'` needs that relative position; `php -l` clean; re-verified
  in place before running.
* **Scope reviewed against the approved policy before execution**: reads current tenant record only (no
  UPDATE statement anywhere in the script — confirmed by full read); writes `source =
  'LEGACY_BASELINE_CAPTURED'` only; every row's `note` explicitly disclaims reconstructed issuance-time
  accuracy; `NOT EXISTS` guard prevents overwriting any existing snapshot; excludes credit notes not
  `status = 'ISSUED'`; touches no other document type. **Matches approved policy exactly.**
* **Execution**: 2026-09-24T14:21:25Z – 2026-09-24T14:21:26Z, no `--actor` (left `captured_by_user_id`
  `NULL` — no specific human user account applies to this run). Output: "captured: 827 (skipped, already
  existed: 0)"; tenant reported "READY — company settings can now be saved."

### 4. Verify protection, then transition the controller

* **Post-backfill verification (all read-only, independent of the script's own output)**:
  `document_seller_snapshots` = 827 rows, all `source = 'LEGACY_BASELINE_CAPTURED'`, all
  `document_type = 'INVOICE'`; fresh `invoices` count still 827 (confirms no concurrent issuance occurred
  during the ~1-second run — nothing to reconcile); independently re-derived gap query (not trusting the
  script's own exit message alone) → 0/0, matching exactly; `uq_dss_document` duplicate check → zero
  duplicates; `invoices`/`credit_notes`/`orders` row counts and `tenants.updated_at` all unchanged (no
  business-data or settings mutation by the backfill).
* **Representative snapshot inspected**: one row read in full — seller fields match the tenant's actual
  current (GSTIN/address-incomplete) record, `captured_at` is the real run time (not backdated), `note` text
  matches the approved, honest disclosure wording exactly.
* **Read path verified via the real class** (read-only, no PDF rendered, no route called):
  `DocumentSellerSnapshot::find()` correctly resolved the inspected snapshot; `DocumentSellerSnapshot::
  gapCounts()` independently returned `{invoices: 0, creditNotes: 0}` — the exact live count
  `CompanyController::update()`'s gate itself will evaluate, confirmed BEFORE that gate was deployed.
* **`CompanyController.php` reconfirmed as P1's exact guard immediately before the swap** (`180c9d554f32…`,
  refusal present).
* **P9's verified `CompanyController.php` staged, checksum-confirmed (`425f61d6c51b…`), `php -l` clean, then
  deployed**: 2026-09-24T14:22:16Z.
* **Verified after deployment**: hash matches exactly; `php -l` clean in place; class loads via the real
  autoloader; **the permanent, live-count gate confirmed present** (`DocumentSellerSnapshot::gapCounts()`
  called, `HttpException::conflict(...)` on a non-zero gap — grepped directly in the deployed file, not a
  static completion flag); `GET`/`PATCH /company` unauthenticated → 401 (unaffected); site 200, API health
  200.
* **No company-settings save was attempted** — the gate's now-passing state was confirmed via `gapCounts()`
  alone (read-only), never by calling `update()`.

### 5. Close-out verification

* **All 6 P9 backend files** re-hashed in place — exact match to the reviewed package.
* **`routes.php`/live `index.html`** unchanged (`773de564549c…` / `115955ce77b6…`).
* **P3's files** (spot-checked `Capabilities.php`, `RemainingQuantityService.php`) unchanged.
* **`src/` file count**: 75 → **76** (+1, `DocumentSellerSnapshot.php`).
* **M1 reconfirmed intact**; **migration ledger**: 24 rows (unchanged by this stage — no new migration
  recorded here, correctly, since M6 was already recorded in the prior checkpoint); **table count**: 59
  (unchanged — no new table in this stage); **`document_seller_snapshots`**: 827 rows.
* **Public site 200, API health 200** throughout.
* **Authenticated UI/API checks (driver details, eligible orders, plan/summary/reconciliation responses,
  and the owner's Orders-list check) remain explicitly PENDING** — no authorized session was available to
  this task at any point; nothing was fabricated to manufacture one.

### Result

**SUCCESS.** P9's backend is fully live: capture-on-issue wired into `OrderService`/`CreditNoteService`,
snapshot-first reads wired into `DocumentController`/`DocumentBuilder`, 827 legacy invoices protected via an
honest, disclosed, non-destructive backfill, and `CompanyController.php`'s temporary unconditional refusal
correctly replaced — only after independent verification that the real gate now evaluates to "ready" for
every tenant — by the permanent, live, tenant-specific `gapCounts()` gate. No real company details were
entered, no synthetic documents were issued, no business data was mutated. Frontend remains 7G4, unchanged,
still deferred to the combined cutover at P10. P8, P4, P5, P6, P10, and any frontend deployment were **not**
touched, per the standing instruction.

---

## P8 — RETAILER CREDIT EXPOSURE — BACKEND ONLY — 2026-09-24

* **Authorized**: the reviewed 2-file backend package only (`RetailerController.php`,
  `DashboardController.php`). No migration, frontend upload, route change, or business-data update.

### Before deployment

* **Both packaged files verified against `SHA256SUMS`** (`sha256sum -c`) — both OK:
  `RetailerController.php` = `2da92862823d…`, `DashboardController.php` = `ab02c1ebbd27…`.
* **Both diffs (`Http__Controllers__RetailerController.php.diff`,
  `Http__Controllers__DashboardController.php.diff`) applied to freshly-downloaded copies of the ACTUAL
  live files** (POST-P9 state) — both applied cleanly, output byte-identical to the packaged targets.
  **Zero drift.**
* **Diffs reviewed directly for scope/safety**: both are purely additive — one new `use
  App\Domain\RetailerExposure;` import each, a new `creditExposure`/`exposure` field, and (in
  `DashboardController`) `available`/`usedPercent` now computed from `exposure` instead of the raw
  `outstanding` column (the actual fix this package delivers — `outstanding` itself stays unchanged and
  still presented as before). Batched (never per-row/N+1) query pattern preserved in
  `RetailerController::index()`/`options()`. No `Auth::requireRole`/auth line touched by either diff; no
  route change (P8 ships no `routes.php`); tenant isolation preserved throughout via unchanged, pre-existing
  `Auth::tenantId()` (`RetailerController`) and `Auth::retailerId()` (`DashboardController::myOrders()`,
  confirmed already scoped to the authenticated caller's own retailer before this diff's insertion point).
* **`RetailerExposure.php` dependency (shipped by P3) confirmed present**, sha256 `8e301b1c8c73…` — exact
  match to its P3-deployed hash.
* **Fresh pre-P8 backup**: `~/sadms_release_backups/pre_p8_20260924_142813Z/` —
  `RetailerController.php.bak_before_p8_…` (sha256 `7d249c02d571…`),
  `DashboardController.php.bak_before_p8_…` (sha256 `c87039c806e3…`), `PRE_P8_STATE.txt` (recording both
  live hashes plus `routes.php`/`CompanyController.php`/`index.html` hashes for later comparison).
  **Verified**: downloaded copies' checksums matched exactly. **No database backup taken this stage** —
  correctly not required, P8 ships no migration and writes no business data.
* **Both files staged** at `/tmp/p8_stage_20260924/` (mode 600); remote checksums and `php -l` reverified on
  the server's own PHP 8.2.33 — both matched exactly and linted clean.

### Deployment

* Both files copied together (no interdependency between them; both depend only on the already-present
  `RetailerExposure.php`), `chmod 644`. Timing: 2026-09-24T14:28:32Z, sub-second.

### Verification (all read-only, immediately after)

* **Both deployed hashes** re-checked in place — exact match. **`php -l` clean** on both, in place.
* **All three relevant classes confirmed to actually load** via the real production autoloader
  (`RetailerController`, `DashboardController`, `RetailerExposure`) — `class_exists()`, not merely
  syntax-checked.
* **`creditExposure`/`exposure` calculation verified via the real class, read-only** (no HTTP/auth layer
  needed — the PHP class was invoked directly, not fabricated credentials): `RetailerExposure::forRetailer()`
  and `::forRetailers()` produced consistent results for a real retailer; **tenant-scoping confirmed directly
  in source** — `forRetailer()`'s own first query is `SELECT 1 FROM retailers WHERE id = :r AND tenant_id =
  :t` before any computation, and the class's own docblock states all three internal queries are
  `tenant_id`-scoped (the single real-retailer test returned `0.00` for both the correct and a deliberately
  wrong tenant id, which is consistent with — but does not by itself prove — isolation, since this retailer
  currently has zero exposure; the source-level guard is the actual proof).
* **`routes.php`, P9's `CompanyController.php` gate, and the live `index.html` all confirmed unchanged**
  (`773de564549c…` / `425f61d6c51b…` / `115955ce77b6…`).
* **Public site 200, API health 200.** **Route sanity**: `GET /retailers`/`GET /dashboard/my-orders`
  unauthenticated → 401, unaffected.
* **No business-data mutation**: `orders` 984, `retailers` 1026 (read-only counts, unchanged from
  pre-deployment), `tenants.updated_at` unchanged, `document_seller_snapshots` still 827 (P9's protection
  untouched), migration ledger still 24 rows.
* **Authenticated live response checks (retailer list/options with real `creditExposure` values, dashboard
  `myOrders` with real `exposure`/`available`/`usedPercent`) remain explicitly PENDING** — no existing
  authorized session was available; no credentials, users, or tokens were fabricated.
* Staged directory `/tmp/p8_stage_20260924/` removed from the server after deployment.

### Result

**SUCCESS.** P8's 2-file backend payload is live, verified byte-for-byte against the reviewed package, zero
drift from the actual POST-P9 production state, tenant isolation and existing behavior preserved. No route,
frontend, schema, or business-data change. `creditExposure`/`exposure` are now computed and returned by both
controllers but read by nothing yet (7G4 doesn't reference these fields) — fully dormant until the combined
frontend cutover at P10, same accepted pattern as P3–P6. P4, P5, P6, P10, and any frontend deployment were
**not** touched, per the standing instruction.

---

## P10 — VEHICLE PLAN SUMMARY → ORDER DETAILS → CLIENT REPORT — 2026-09-24 (backend + combined frontend cutover; P4–P6 deferred)

* **Authorized**: P10's backend controller, incremental routes patch, and the frozen combined frontend
  (`FRONTEND_FINAL_combined_candidate_2026-09-24`, not rebuilt). P4/P5/P6 explicitly deferred (paid-invoice
  policy unresolved).

### 1. Baseline and candidate reconfirmation

* **POST-P8 baseline reconfirmed fresh**: `routes.php` `773de564549c…`, `VehiclePlanSummaryController.php`
  `c019b771eaba…` (P3's), live `index.html` `115955ce77b6…`, P4/P5/P6 routes/capabilities confirmed absent
  (0 matches), P9's `CompanyController.php` guard and both P8 files confirmed unchanged — all exactly as
  recorded from the prior checkpoint.
* **P10 controller checksum verified**: `9d2c0cf2a5a880f2ea654b7375537390b733f1371285b395329cfc17e5ca5a7b`,
  matches package `SHA256SUMS` exactly.
* **Frozen frontend candidate reverified untouched**: full 136-file `dist/` re-hashed and diffed against its
  own `DIST_MANIFEST.sha256` — zero drift since freezing. **Not rebuilt**, per instruction.
* **Routes patch re-applied to a freshly-downloaded copy of the actual live `routes.php`** — applied
  cleanly, result byte-identical to the previously-verified expected hash
  (`e6718b3e72a066c7c473dc58cc7b8fdfc81054a7772f3508272a9e784b718838`).

### 2. PRE-P10 backup and manifests

* **PRE-P10 backup**: `~/sadms_release_backups/pre_p10_20260924_174721Z/` —
  `VehiclePlanSummaryController.php.bak_before_p10_…` (sha256 `c019b771eaba…`, matches live exactly),
  `routes.php.bak_before_p10_…` (sha256 `773de564549c…`, matches live exactly), and a complete copy of the
  live `public_html/` directory under `frontend_before_p10/` (4906 files) with its own generated
  `frontend_before_p10_manifest.sha256`. **Verified**: the three top-level files' checksums confirmed via
  download; the full frontend backup directory re-hashed **on the server itself** (4906 files — too many to
  practically download) and diffed against its own recorded manifest — zero differences, confirming no
  corruption between capture and verification. Backup `index.html` independently reconfirmed
  `115955ce77b6…`.
* **EXPECTED POST-P10 manifest recorded**: controller `9d2c0cf2a5a8…`; `routes.php` `e6718b3e72a0…`
  (computed by applying the routes patch to THIS backup's own routes.php, not assumed in advance); frontend
  = the frozen candidate's own `DIST_MANIFEST.sha256` (136 files, `index.html` `43ab2af22f53…`).

### 3. Backend deployment

* Controller deployed, then routes patch applied directly to the live `routes.php` (`patch` reported "Hunk
  #1 succeeded at 357 (offset -15 lines)" — informational context-matching note, not an error; resulting
  hash matched the pre-computed expected value exactly). Timing: 2026-09-24T17:48:52Z.
* **Verified**: both hashes match exactly; `php -l` clean on `routes.php`; class confirmed to load via the
  real autoloader; **P4/P5/P6 routes and `Capabilities::enable` calls confirmed absent (0 matches)**; P10's
  2 new routes confirmed present; P9's `CompanyController.php` and both P8 files confirmed byte-identical to
  their pre-deployment hashes; `src/` file count unchanged at 76 (P10 replaces one existing file, adds none);
  unauthenticated route checks: new routes → 401 (exist, auth-gated), existing summary/company routes → 401
  (unaffected); site 200, API health 200.

### 4. Frontend deployment

* **111 new assets uploaded** (`UPLOAD_LIST_new_assets.txt`) to `public_html/assets/`. **Verified**: all 111
  re-hashed on the server and cross-checked against the frozen candidate's manifest — 0 missing, 0
  mismatched; all 111 re-fetched over the live URL in two separate passes — 200 in both, correct
  content-types spot-checked. **24 already-on-origin files confirmed untouched** (not re-uploaded, per the
  established convention). **Existing `uploads/` directory (984 files, company logos etc., unrelated to this
  package) confirmed untouched.** A pre-existing, unrelated nested `assets/assets/` directory (15 files,
  dated 2026-08-25 — predates this entire release sequence) was found during a count-reconciliation check and
  confirmed untouched, not created by this deployment.
* **`index.html` switched last**: staged, checksum-reverified (`43ab2af22f53…`) immediately before the
  swap, then copied into place. Timing: 2026-09-24T17:51:30Z.
* **Verified**: live `index.html` hash matches exactly; site returns 200; the live page's own `<script>`/
  `<link>` tags (`index-cwDIXDMZ.js`, `query-FnI4vyIi.js`, `react-TJwUcDuc.js`, `index-DrnaU9vB.css`) all
  confirmed 200 over the live URL.
* **Previous frontend assets retained for recovery** — nothing deleted; PRE-P10 backup holds the complete
  prior `public_html/` state independently besides.

### 5. Report verification

* **Not re-tested against production directly** — no existing authorized production session was available,
  and none was fabricated (no login attempted, no token minted, no in-process auth bypass used against the
  live server or its database), per instruction.
* **Evidence relied on instead**: the exact same, byte-identical deployed code (controller + frontend) was
  already extensively verified in the immediately preceding local-preparation checkpoint, against a
  disposable local copy of a **fresh real production dump** (since deleted): dynamic product columns
  including a real Devanagari product name, a real issued `INV/` invoice number, real quantities and a real
  BILL AMT., correctly-empty CASH/ONLINE/BALANCE/TOTAL/REMARK columns, a working Client Report Excel
  download, the existing (unchanged) summary/export endpoints working alongside it, and P4/P5/P6 routes
  confirmed absent (404) in that same test. That verification is not repeated here since nothing in the
  deployed code changed between that test and this deployment (checksums match exactly throughout).
* **Screen/print/PDF rendering**: relies on P10's own extensive pre-integration Chromium-based verification
  (12/12 dedicated smoke checks, browser-check suites re-run against this exact build) — not re-run here, no
  code change since.
* **Remaining, explicitly pending**: the owner's own authenticated, live-production visual check (see below).

### Result

**SUCCESS.** P10's backend and the combined frontend are both live, verified byte-for-byte against the
reviewed candidate. P4/P5/P6 confirmed absent throughout, both before and after deployment. P9's document
protection and P8's credit-exposure responses confirmed unchanged. Public site and API health pass. The
report itself was not re-verified against production directly (no session available, none fabricated) — its
correctness rests on the identical code's already-completed local verification against real data, plus the
owner's own pending live check.

---

## MAIN EXPORT "ORDER DETAILS" LAYOUT CHANGE — `VehiclePlanSummaryController.php` — 2026-09-24

* **Authorized**: the reviewed combined-Excel-export change to `VehiclePlanSummaryController.php` only (see
  `.release-audit/CLIENT_REPORT_LAYOUT_CHANGE_2026-09-24.md` for the full design/test record). No migration,
  route change, frontend rebuild, or other file replacement. P4–P6 kept deferred throughout.

### Before deployment

* **Relaxed-plan-cap check**: confirmed by direct code inspection — zero `LIMIT` clauses anywhere in the
  controller, and `guardPlanCount()` (unchanged, reused for both sheets) explicitly **refuses with a clear,
  user-visible error** above `MAX_PLANS` (3000) rather than silently truncating. No concrete blocker found;
  the export either includes every matching record or refuses outright, never a silent partial result.
* **Candidate checksum verified against the reviewed document**: `c7729b9207173a32e1a85064849752e056d75e2d4910027087d4ee27506ff61a`
  — exact match to `CLIENT_REPORT_LAYOUT_CHANGE_2026-09-24.md`.
* **Live controller compared against the recorded PRE-change checksum**: live
  `9d2c0cf2a5a880f2ea654b7375537390b733f1371285b395329cfc17e5ca5a7b` = the checksum recorded as P10's own
  deployed state — exact match, **no unexpected drift**.
* **Full baseline reconfirmed unchanged**: `routes.php` (`e6718b3e72a0…`, P4/P5/P6 confirmed still absent —
  0 matches), P9's `CompanyController.php` guard (`425f61d6c51b…`), both P8 files (`2da92862823d…`,
  `ab02c1ebbd27…`), live `index.html` (`43ab2af22f53…`) — all exactly as recorded before touching anything.
* **Fresh backup**: `~/sadms_release_backups/pre_orderdetails_change_20260924_183226Z/`
  (`VehiclePlanSummaryController.php.bak_before_orderdetails_change_…`, sha256
  `9d2c0cf2a5a880f2ea654b7375537390b733f1371285b395329cfc17e5ca5a7b`). **Verified**: downloaded copy's
  checksum matched exactly; local temp copy removed after verification.
* **Candidate staged**: `/tmp/orderdetails_stage_20260924/`, mode 600; remote checksum and `php -l`
  reverified on the server's own PHP 8.2.33 — matched exactly, linted clean.

### Deployment

* Single file replace. Timing: 2026-09-24T18:33:02Z, `chmod 644`.

### Verification (all read-only, immediately after)

* **Deployed hash** re-checked in place — exact match (`c7729b920717…`). **`php -l` clean** in place. **Class
  confirmed to actually load** via the real production autoloader (`class_exists()`).
* **`routes.php`, P9's guard, both P8 files, and the live frontend `index.html` all reconfirmed unchanged**
  — identical hashes to pre-deployment.
* **Public site 200, API health 200.** **Route sanity**: `GET /reports/vehicle-plan-summary/export.xlsx` and
  `GET /reports/vehicle-plan-summary` unauthenticated → 401 (both routes exist, auth enforced, unaffected).
* **Authenticated download/visual check (both worksheets, date-wise combined rows, continuous numbering,
  only-used product columns, real invoice numbers, blank collection columns, the deduplicated Unique-order
  bill total) was NOT performed** — no existing authorized production session was available to this task,
  and none was fabricated. **Left explicitly pending for the owner**, per instruction — not claimed to have
  passed.
* **No test business records were created.**
* Staged directory `/tmp/orderdetails_stage_20260924/` removed from the server after deployment.

### Result

**SUCCESS.** The main "Download Excel" export's "Order Details" worksheet change is **LIVE on production**,
verified byte-for-byte against the reviewed candidate, with zero drift found anywhere in the surrounding
baseline (routes, P9's protection, P8's fields, the frontend). The separate "Client Report" button and the
on-screen "Detailed Items" tab are both untouched and unaffected — neither this file's other methods nor any
other file was modified. **The one remaining step is the owner's own authenticated download and visual check
of the actual workbook against real data — not yet performed, genuinely pending.**

---

## MAIN EXPORT "ORDER DETAILS" FIXES (AutoFilter range, real dates, compact print) — `VehiclePlanSummaryController.php` — 2026-09-24T21:05:35Z

* **Authorized** (owner GO, 2026-09-25 IST): the reviewed `VehiclePlanSummaryController.php` change only. No
  migration, route change, frontend change, database change, or other file. P4–P6 kept deferred throughout.
* **Reviewed source**: isolated repo `~/Downloads/sfa-oms-wt-vps-export-fix`, branch
  `fix/vps-export-filter-dates-print` (`4a11f89`), review package `review/` (patch, `SHA256SUMS`, README with the
  LibreOffice evidence: filter area rows 5–5 → 5–11 and genuinely filtering; PLAN DATE TEXT → VALUE dd/mm/yyyy;
  Order Details print 12 → 3 pages on the owner's real 2026-09-07 export, data identical in all 576 compared cells).
* **Fixes**: (1) AutoFilter now `A5:<last col><last order row>` — was header-only `A5:AF5`; every column label now
  sits unmerged in leaf row 5 (row 4 carries only RECEIVED over CASH/ONLINE), so filter menus are named;
  totals/notes stay outside the filter. (2) PLAN DATE written as Excel date serials, `dd/mm/yyyy`.
  (3) Print: content-sized widths; fitted one page wide when that is ≥ 80 %, otherwise 75 % with A:F and rows 4:5
  repeated and explicit column breaks keeping BILL AMT. + collection columns together on the last page.
  Only `buildCombinedOrderDetailSheet()` changed (+3 private helpers, 3 constants, 3 imports); the other 26
  functions — summary worksheet, every business calculation, Client Report button, on-screen tabs — byte-identical.

### Before deployment

* **Checksums**: review candidate = worktree = `86d40235d51b14576d56a6214ff51d772208ad10994b761a34d945a313a2123a`
  (matches `review/SHA256SUMS`); live and shared both = reviewed baseline
  `c7729b9207173a32e1a85064849752e056d75e2d4910027087d4ee27506ff61a` — no drift.
* **Shared source**: focused patch applied to `~/Downloads/sfa-oms/apps/api-php/src/Http/Controllers/VehiclePlanSummaryController.php`
  (dry-run clean, then applied; no `.orig`/`.rej`); result = `86d40235…` exactly, `php -l` clean. Only this one
  shared file edited; the parallel session's work (P4 files, `BUSINESS_DECISION_credit_note_and_payment.md`, etc.)
  untouched.
* **Surrounding live baseline reconfirmed**: `routes.php` `e6718b3e72a0…` (P4/P5/P6 markers: 0), P9
  `CompanyController.php` `425f61d6c51b…`, P8 `RetailerController.php` `2da92862823d…` / `DashboardController.php`
  `ab02c1ebbd27…`, `public_html/index.html` `43ab2af22f53…`, `src/` 117 files; full sha256 manifest of 102 live
  backend PHP files (`src/`, `vendor/composer/`) captured.
* **Backup**: `~/sadms_release_backups/pre_export_fix_20260924_210218Z/VehiclePlanSummaryController.php.bak_before_export_fix_20260924_210218Z`
  (mode 600) — sha256 `c7729b92…`; downloaded copy byte-identical to the reviewed baseline.
* **Staged**: `/tmp/export_fix_stage_20260924_210218Z/` (700/600) — `86d40235…`, `php -l` clean on the server's
  PHP 8.2.33. Export suites also re-run on PHP 8.2.33 (`sadms-php82` image): 12/12 + 14/14.

### Deployment

* Single file replace, guarded by both checksums in the same command; `chmod 644`. **2026-09-24T21:05:35Z.**

### Verification (read-only, immediately after)

* Live hash `86d40235…` in place; `php -l` clean; `class_exists()` true via the real `src/autoload.php`.
* **Manifest diff (102 backend files): exactly one line changed — this controller.** `routes.php`, P9, both P8
  files, `index.html`, `src/` count (117) and P4–P6 absence (0) all identical to before.
* Public site `https://sadms.shop/` 200. Unauthenticated `GET /api/v1/reports/vehicle-plan-summary`,
  `/export.xlsx`, `/order-details`, `/client-report.xlsx` → 401 (routes present, auth enforced).
  **Health note:** `/api/health` → 200, but that URL serves the SPA `index.html` (as it did for earlier entries
  here) — it is not an API probe. API liveness is evidenced instead by the PHP router's own JSON 401/404
  responses (`/api/v1/health` → JSON 404 "Route GET /health not found").
* Staging directory removed.
* **Authenticated download / desktop Excel check NOT performed** — no existing authorized production session was
  available; none was fabricated. Pending for the owner.

### Rollback (drift-checked)

1. Hash the live controller: `86d40235…` → proceed; `c7729b92…` → already rolled back; anything else → stop, investigate.
2. Copy the backup above over `src/Http/Controllers/VehiclePlanSummaryController.php`, `chmod 644`, confirm
   `c7729b92…`, `php -l`, `class_exists()`. No database step. Restore the shared file from the same backup (or
   reverse the patch) so the next deployment does not re-apply it unintentionally.

### Result

**SUCCESS — all three fixes LIVE**, byte-for-byte the reviewed candidate, only this file changed. New controller
baseline: **`86d40235d51b14576d56a6214ff51d772208ad10994b761a34d945a313a2123a`** (live + shared). **Pending (owner):**
authenticated download; open in desktop Excel; filter check; date check; print preview.
**Known follow-up (not in this scope):** the shared VPS test files still assert the pre-fix layout (row-4 labels,
text dates) — 12 of 81 checks fail until the reviewed `review/tests.patch` is applied (84/84 with it).

---

## P11 — REFUND REGISTER + COLLECTIBLE-AMOUNT RULE (rev. 3) — PRODUCTION DEPLOYMENT — 2026-09-26

* **Authorized** (owner GO, 2026-09-26): P11 rev. 3 only — M7, the manifest-listed backend files, the P11 routes
  patch and the verified frontend candidate. Owner accepted the invoice-based rounding behaviour (−₹8.10 aggregate
  change in open outstanding, no historical rewrite). **P4/P5/P6 NOT authorized.** No production refund, payment,
  credit note, closure, return or dispatch was created. Godown fixture failure and 390 px overflow remain
  disclosed and unresolved.

### 1. Preflight

* Candidate: package `SHA256SUMS` 0 bad; `DIST_MANIFEST.sha256` 0 bad (136 files, `index.html` `331d50e3…`).
  Manifest's actual list = M7 + **9 PHP files** (3 new, 6 replaced) + routes patch (an earlier summary said
  "seven backend files" — the manifest list was used).
* Live baseline (2026-09-26T15:11:06Z) matched the reviewed baseline exactly: routes `e6718b3e…`,
  CreditNoteService `e2218386…`, Capabilities `e854d626…`, RetailerExposure `8e301b1c…`, PaymentService
  `c0c4b2f0…`, PaymentReportController `7a1ae54c…`, OrderController `7c9ad28e…`, **VehiclePlanSummaryController
  `86d40235…`**, CompanyController `425f61d6…`, DocumentSellerSnapshot `58ba3603…`, DocumentBuilder `d753e90d…`,
  `index.html` `43ab2af2…`; 3 new files absent; 0 P4–P6/refund route markers; 59 tables, no `refunds`, ledger 24.
  Business snapshot: orders 1034, invoices 875, payments 4 (0 active, latest 2026-09-22 17:19:10), credit notes 0,
  closures 0, returns 0, seller snapshots 875.
* **Backup** `~/sadms_release_backups/pre_p11_20260926_151128Z/` (mode 700/600): `db_u339720665_sadms.sql.gz`
  (sha256 `497636ceeb79bb84…`, `--single-transaction`, gzip-tested, no dump errors) — **restore-verified** in a
  disposable MariaDB 11.8.9: 59 tables, 24 ledger rows, orders 1034, invoices 875, payments 4, credit notes 0,
  snapshots 875, no `refunds` (disposable DB dropped, laptop copy deleted); the 7 replaced/patched backend files
  (`backend/*.bak_before_p11_…`, each hash = live); full `public_html` copy `frontend_before_p11/` (5,033 files,
  manifest identical to live); table list, business counts, `BACKUP_SHA256SUMS`.
* Staging `~/p11_stage_20260926` (700): all staged hashes re-verified on the server. macOS tar had added 129
  AppleDouble `._*` files to staging — deleted before any live change; copies were made by explicit file list
  only. (Finding, not touched: live already holds **157 pre-existing `._*` files** from earlier deployments.)

### 2. Deployment

* **M7** `2026_09_25_refunds.sql` (sha256 `8207f63b796b0618…`, re-verified in staging, abort guards for hash and
  pre-existing table): **2026-09-26T15:19:25Z**, exit 0, no warnings. Verified: 20 columns incl. generated
  `active_reference`; PRIMARY, `uq_refunds_active_payout (tenant_id,method,active_reference)`,
  `uq_refunds_idempotency`, 5 secondary indexes; 7 FKs (tenants, orders, retailers, credit_notes, users×2,
  refunds); 0 rows; tables 59 → 60. **Ledger** row 25: `2026_09_25_refunds.sql`, applied_at
  `2026-09-26 15:19:25.000`, verified_at `2026-09-26 15:19:33.234`, notes = migration sha256.
* **Backend** 2026-09-26T15:21:25Z–15:21:26Z, dependency order, each file staged beside its target, hash- and
  lint-checked, then atomic `mv` (no partially written file ever visible): OrderFinancialPosition `309e9c59…`,
  RefundService `a3a817d2…`, RefundController `29234cbf…`, Capabilities `27149185…`, CreditNoteService
  `b3c73fc8…`, PaymentService `25ff5e88…`, RetailerExposure `d67830f3…`, PaymentReportController `64f5a4f5…`,
  OrderController `b081a5ca…`; then `routes.php` = patch applied to the current live file → `4fc7ed63…`
  (matches the pre-computed expected hash). Every intermediate state was compatible (new classes before their
  users; routes last). `src` PHP files 76 → 79.
* **Frontend**: 110 new assets uploaded 2026-09-26T15:58:34Z (none pre-existed; 110/110 server hashes match; 110/110
  HTTP 200); 25 already-on-origin files confirmed identical and not re-uploaded; **no asset removed**.
  `index.html` staged, hash-verified, atomic swap **2026-09-26T16:04:33Z** → `331d50e3…`; served copy identical;
  `index-BLfihkCN.js`, `query-FnI4vyIi.js`, `react-TJwUcDuc.js`, `index-DrnaU9vB.css` all 200 with correct
  content types; `/`, `/login`, `/orders`, `/orders/x`, `/reports/payment-summary` pages 200. Not rebuilt.

### 3. Verification (no business transactions)

* All 10 deployed files + routes + served `index.html` hash-match; `php -l` clean on every `src` file; all 9 P11
  classes plus VehiclePlanSummaryController/CompanyController/DocumentSellerSnapshot load via `src/autoload.php`.
* Unauthenticated HTTP: `POST /orders/{id}/refunds` and `…/refunds/{id}/correct` → **401** (were 404); orders,
  order detail, payments (GET/POST), credit-notes, retailers, company, delivery-reconciliation (GET),
  `/reports/payment-summary` → 401 (unchanged); **P4/P5/P6 `close-remaining`, `returns`, `release-for-replan` →
  404**. Routes: only `RECORD_REFUND` enabled; 0 P4–P6 markers.
* **Invoice-based calculation, read-only against production data** (server CLI, SELECT-only classes, no auth
  bypass): 837 fulfilled-scope open orders; total collectible **₹21,97,350.09** (was ₹21,97,358.19); **29 lower
  (Σ −₹9.40), 3 higher (Σ +₹1.30), 805 unchanged** — exactly the approved figures; independent invoice-basis
  recomputation: 0 mismatches; refund due shown on 0 orders; payment-limit rule == list rule on 72/72 sampled
  orders (incl. all 32 round-off orders). **Retailer exposure: identical to the pre-P11 code for all 1,033
  retailers** (credit-limit gate unchanged today; total ₹29,300.16, 14 retailers > 0).
* Protections: VehiclePlanSummaryController `86d40235…`, CompanyController `425f61d6…`, DocumentSellerSnapshot,
  DocumentBuilder, autoloader unchanged; seller snapshots 875 = before.
* Business counts after = before (orders 1034, invoices 875, payments 4/0 active, refunds 0, credit notes 0,
  closures 0, returns 0, snapshots 875); **0 payments/refunds/credit notes created since M7**. No PHP error log
  written since deployment.
* Kill switch dry-run against the live `routes.php`: applies cleanly, `php -l` clean, 0 active refund routes after.
* **Not done:** authenticated production screen QA — no production credentials available; none fabricated, no
  login attempted, no token minted. The UI rests on the local browser checks of this exact candidate build
  (18/19; the 1 = pre-existing 390 px overflow) plus the owner's own read-only QA (checklist in P11 MANIFEST).

### 4. Recovery (see P11 MANIFEST "Recovery after deployment")

* Recovery kit alongside the backup: `recovery/routes.php.KILL_SWITCH_disable_refund_mutations.diff`,
  `recovery/routes.php.diff`, read-only verification scripts.
* **No DB restore from this backup** once anything has been written after 2026-09-26T15:11:28Z — it would erase
  legitimate later transactions. Code rollback only after the compatibility check in the manifest.

### Result

**SUCCESS.** P11 rev. 3 is live and verified against the reviewed candidate; M7 applied and ledgered; approved
rounding effect confirmed exactly on production data; P4/P5/P6 absent; export fix, company guard and document
snapshots intact; no business transaction created. **Next focused task (before P4 acceptance, not in this
release):** make `payment_status` consistent with the collectible rule (an order settled at its net invoice after a
credit note would otherwise show PARTIAL with a ₹0.00 balance).

---

## P12 — PAYMENT-STATUS CONSISTENCY (settlement status) — PRODUCTION DEPLOYMENT — 2026-09-26 (server UTC)

* **Authorized** (owner GO): P12 only — M8, the five manifest-listed PHP files, the tested frontend candidate. No
  routes change, **P4/P5/P6 NOT authorized**. No payment, refund, credit note or delivery transaction created.
  Godown fixture failure and 390 px overflow remain disclosed and unresolved.

### 1. Preflight
* Candidate: `SHA256SUMS` 0 bad, `DIST_MANIFEST.sha256` 0 bad (138 files, `index.html` `7239f69e…`).
* Live = reviewed P11 baseline (2026-09-26T18:19:44Z): OrderFinancialPosition `309e9c59…`, PaymentService `25ff5e88…`,
  RefundService `a3a817d2…`, CreditNoteService `b3c73fc8…`, PaymentReportController `64f5a4f5…`, routes `4fc7ed63…`,
  index `331d50e3…`; VehiclePlanSummaryController `86d40235…`, CompanyController `425f61d6…`, DocumentSellerSnapshot
  `58ba3603…`, DocumentBuilder `d753e90d…`, RefundController/RetailerExposure/OrderController unchanged; enum
  3 values; UNPAID 1,034; 0 active payments / refunds / credit notes; last payment write 2026-09-22 17:19:28;
  orders fingerprint `b9149684a355902b9ff18399175ee764`.
* **Backup** `~/sadms_release_backups/pre_p12_20260926_182414Z/`: DB dump `af331b57c4dde499…` (restore-verified in a
  disposable MariaDB 11.8.9: 60 tables, ledger 25, orders 1,034, identical orders fingerprint; M8 also rehearsed
  there with `alter_algorithm=INSTANT` — succeeded, fingerprint unchanged; disposable DB dropped, laptop copy
  deleted), 6 backend files (5 targets + routes, all = live), full `public_html` (5,143 files, identical),
  state snapshot, `BACKUP_SHA256SUMS`; `recovery/` holds M8, its guarded ROLLBACK and the read-only verifier.
* Staged with macOS metadata suppressed (0 AppleDouble files); all staged hashes re-verified on the server.

### 2. Deployment
* **M8** `2026_09_26_orders_payment_status_settlement.sql` (sha256 `6e6954bc86e3ed18f50a67ca49e903a28b27fffe1dfe679cbaa12dab005a5c33`)
  at **2026-09-26T18:50:52Z**, session `alter_algorithm=INSTANT` (error instead of rebuild) and `lock_wait_timeout=10`
  (fail fast instead of queueing), guards for hash and current enum; exit 0. Result: `enum('UNPAID','PARTIAL','PAID',
  'REFUND_DUE','CREDITED')` default `'UNPAID'` NOT NULL; orders fingerprint identical before/after; UNPAID 1,034;
  tables 60. **Ledger** row 26 (applied_at `2026-09-26 18:50:52.000`). The row's `notes` hash was first typed
  truncated/incorrect by hand and corrected immediately to the real full sha256 (above) — no other ledger row touched.
* **PHP** 2026-09-26T19:00:55Z–19:00:56Z, staged + hash + lint + atomic rename, order OrderFinancialPosition
  `782db045…` → PaymentService `7c1b6efc…` → RefundService `db6d3c85…` → CreditNoteService `86a2546f…` →
  PaymentReportController `a159ef43…`. routes.php untouched (`4fc7ed63…`); `src` 79 files.
* **Frontend** 112 new assets 2026-09-26T19:05:25Z (none pre-existed; 112/112 hashes; 112/112 HTTP 200; 25 on-origin
  identical; nothing deleted); `index.html` atomic swap **2026-09-26T19:22:36Z** → `7239f69e…`; referenced assets
  200 with correct types; `/`, `/login`, `/orders`, `/orders/x`, `/payment-summary` 200. Not rebuilt.

### 3. Verification (read-only)
* All classes load via `src/autoload.php`; `settlementStatus()`/`refreshPaymentState()` present; every `src` file
  `php -l` clean; no PHP error log written since M8.
* HTTP unauthenticated: orders, payments, `/reports/payment-summary`, both refund routes → 401; P4/P5/P6 → 404.
* Production data (deployed classes, SELECT only): 1,034 orders — rule gives UNPAID for all, **stored ≠ rule: 0**;
  payment card status = stored and single-order = batch on 60/60 sampled orders; total collectible **₹21,97,350.09**
  and retailer exposure **₹29,300.16**, both identical to the P11 verification; Payment Summary's own status column
  over its default scope: UNPAID 837.
* P11 protection intact: 2 refund routes + `RECORD_REFUND`, `uq_refunds_active_payout`/`uq_refunds_idempotency`,
  kill switch still applies (dry run). Export fix, company guard, document snapshots (875) unchanged. Business counts
  unchanged; **0 financial writes since M8**.
* **Not done:** authenticated production screen/API QA (no credentials; none fabricated). The authenticated
  Orders/Payment Summary responses, filters and counts rest on the local HTTP test R11 and the browser checks of this
  exact build, plus the owner's read-only QA.

### Result
**SUCCESS.** P12 live and verified; no business row changed; P4/P5/P6 absent; P11 intact.

---

## P4 — ENABLE REMAINING-QUANTITY CLOSURE (7E4) — PRODUCTION DEPLOYMENT — 2026-09-26 (server UTC)

* **Authorized** (owner GO): P4 only — apply the reviewed `patches/routes.php.diff` to live `routes.php`. No other PHP,
  migration or frontend change; quarantined full-file snapshot NOT used. **P5/P6 NOT authorized.** No test closure,
  credit note, payment or refund created.
* **Preflight (2026-09-26T19:58:41Z):** package `SHA256SUMS` 0 bad; patch `f63e1f2187e245f5e68d4cf889a4f031a460192294a1003e68fd41bed75f8f20`,
  disable patch `2f7fe47360d43b423395adad27e6409e2fe35fd6bb05a1544ffacdf16fa9c132` (full hashes = manifest). Live
  `routes.php` `4fc7ed63eb9a2228cf3de699ec1d00febbd5315785a8c728a50ee0da577c5f68` = baseline; other 78 `src` files = tested
  tree (0 mismatches); `index.html` `7239f69e…`; close/P5/P6 markers 0; refund routes 2 + RECORD_REFUND; closures 0,
  credit notes 0, refunds 0, payments 4 (0 active), orders 1,034.
* **Backup** `~/sadms_release_backups/pre_p4_20260926_195919Z/` (700/600): `routes.php.bak_before_p4_…` (= baseline hash),
  DB dump (gzip-tested, record only), counts, `recovery/` (both patches, hash-verified on the server), `BACKUP_SHA256SUMS`.
* **Deployment 2026-09-26T19:59:20Z:** candidate = current live file + patch, staged beside it; full hash
  `681855687fb590f970d2be5129597f3787aee4d8c647398891d312caaf476c37` = expected; `php -l` clean; live re-checked unchanged
  immediately before; atomic `mv`. Live now `681855687fb590f970d2be5129597f3787aee4d8c647398891d312caaf476c37`.
* **Verification (read-only):** routes lint clean; controller/service/refund/credit-note/payment classes load,
  `closeRemaining()` present; other 78 `src` files unchanged; enabled capabilities exactly `CLOSE_REMAINING`,
  `RECORD_REFUND`; P5/P6 markers 0; refund routes 2. HTTP unauthenticated: close-remaining **401** (was 404),
  reconciliation read 401, refunds 401, credit-notes 401, orders 401, payment summary 401; **returns 404,
  release-for-replan 404**. Pages 200, `index.html` unchanged. Counts unchanged (closures 0, credit notes 0, refunds 0,
  payments 4/0 active, orders 1,034, all UNPAID, 0 closure audit rows). No PHP error log since deploy. P4 disable
  patch and P11 refund kill switch both apply cleanly (dry run, not applied).
* **Not done:** authenticated checks (wrong-role 403 on the live route, the button in the live UI) — no production
  credentials; none fabricated. Covered locally: HTTP role/tenant test P4-12 and the Chromium gate check on this exact
  frontend build; owner to confirm read-only (checklist A in P4 MANIFEST).

### Result
**SUCCESS.** Close-remaining route and capability live; P5/P6 absent; P11/P12 intact; no business transaction.

---

## P5 — ENABLE REJECTED-GOODS RETURNS (7F2) — PRODUCTION DEPLOYMENT — 2026-09-26 (server UTC)

* **Authorized** (owner GO): P5 only — apply the reviewed `patches/routes.php.diff` to live `routes.php`. No other PHP,
  migration, frontend or asset change; quarantined full-file snapshot NOT used. **P6 NOT authorized.** No test return,
  closure, credit note, payment, refund or dispatch created.
* **Preflight (2026-09-26T20:15:16Z):** package `SHA256SUMS` 0 bad; patch `fbf9203db4d044a429d60efea4d596f1959a5049ba357fa9960b93c73b3fd8b5`
  and disable patch `69f6c0a8c79d1ddcd93cf0e73378952ca08e2b1a340c85407875317380ded78c` = CURRENT manifest. Live `routes.php`
  `681855687fb590f970d2be5129597f3787aee4d8c647398891d312caaf476c37` = baseline; other 78 `src` files = tested tree;
  `index.html` `7239f69e…`; capabilities CLOSE_REMAINING, RECORD_REFUND; P5/P6 markers 0.
* **Backup** `~/sadms_release_backups/pre_p5_20260926_201649Z/` (700/600): `routes.php.bak_before_p5_…` (= baseline), DB
  dump (gzip-tested), `pre_p5_baseline.txt` (returns 0, stock movements 2,112, REJECTED_RETURN 0, last movement
  2026-09-26 11:19:52.504, stock fingerprint `8a0bed1948fff827bee36e541081413d`, closures 0, credit notes 0, refunds 0,
  payments 4, orders fingerprint `c5cc5129ebae405008f74b552fe1fff3`), `recovery/` (both patches, hash-verified),
  `BACKUP_SHA256SUMS`; `post_p5_baseline.txt` added after verification.
* **Deployment 2026-09-26T20:16:50Z:** candidate = current live file + patch, staged beside it; full hash
  `6086c3ec9543bb8e6f5187412f3668ff55dd659781306408a6a861612ff30e8c` = expected; `php -l` clean; live re-checked unchanged
  immediately before; atomic `mv`. Live now `6086c3ec9543bb8e6f5187412f3668ff55dd659781306408a6a861612ff30e8c`.
* **Verification (read-only):** routes lint clean; DeliveryReturnController (`receiveReturn()` present),
  DeliveryReturnService, Stock, reconciliation/refund/credit-note/payment classes load; other 78 `src` files unchanged;
  `index.html` unchanged; capabilities exactly CLOSE_REMAINING, RECEIVE_RETURN, RECORD_REFUND; routes: returns 1,
  close-remaining 1, refunds 2, P6 markers 0. HTTP unauthenticated: returns **401** (was 404), close-remaining 401,
  reconciliation 401, refunds 401, credit-notes 401, payments 401, orders 401, payment summary 401;
  **release-for-replan 404**; pages 200. Business/stock baseline **identical** before/after (above). No PHP error log
  since deploy. Dry runs (not applied): P5 disable, P4 disable and P11 refund kill switch all apply cleanly.
* **Not done:** authenticated checks (wrong-role 403 on the live route, the form in the live UI) — no production
  credentials; none fabricated. Covered locally (P5-12 HTTP role/tenant test; Chromium on this exact frontend build).
  **Owner authenticated read-only QA still pending for BOTH P4 and P5.**

### Result
**SUCCESS.** Returns route and capability live; P4 and P11/P12 intact; P6 absent; no return, stock movement or
financial transaction created by deployment.

---

## P6 — ENABLE RELEASE-FOR-REPLAN (7E3B/7E3G) — PRODUCTION DEPLOYMENT — 2026-09-26 (server UTC)

* **Authorized** (owner GO): P6 only — apply the reviewed `patches/routes.php.diff` to live `routes.php`. No other PHP,
  migration, frontend or asset change; quarantined full-file snapshot NOT used. No release, plan, dispatch, return,
  closure, credit note, payment, refund or synthetic data created.
* **Preflight (2026-09-26T20:33:08Z):** package `SHA256SUMS` 0 bad; patch `8047a294e17bca6d50d438b9182c0af239364696d21f1bd8e1fb28ca19002013`
  and disable patch `0c259b3cf409a28a1a576a98875cc8f6de0fcc8e3ae9f429e88a853726930564` = CURRENT manifest. Live `routes.php`
  `6086c3ec9543bb8e6f5187412f3668ff55dd659781306408a6a861612ff30e8c` = baseline; other 78 `src` files = tested tree;
  `index.html` `7239f69e…`.
* **Backup** `~/sadms_release_backups/pre_p6_20260926_203308Z/` (700/600): `routes.php.bak_before_p6_…` (= baseline), DB dump
  (gzip-tested), `baseline.sql` + `pre_p6_baseline.txt` (18 measures: releases 0, active memberships 18, memberships
  fingerprint `c48fd5fe…`, plans 13 + status fingerprint `c60909b6…`, plan-item snapshots 0, reconsumptions 0, stock
  movements 2,112, last movement 2026-09-26 11:19:52.504, stock fingerprint `8a0bed19…`, returns 0, closures 0,
  invoices 875, credit notes 0, refunds 0, payments 4, orders fingerprint `ae657740…`, delivery events 10),
  `src78_expected.sha256`, `recovery/` (both patches, hash-verified), `BACKUP_SHA256SUMS`.
* **Deployment 2026-09-26T20:33:09Z:** candidate = current live file + patch, staged beside it; full hash
  `c5aaa4d0d6cfdbadacd3f54139685f5b6662ca568d3733b7c1f3369a893efffb` = expected (= tested local routes.php); `php -l` clean;
  live re-checked unchanged immediately before; atomic `mv`. Live now `c5aaa4d0d6cfdbadacd3f54139685f5b6662ca568d3733b7c1f3369a893efffb`.
* **Verification (read-only):** routes lint clean; VehiclePlanController (`releaseForReplan()` present), VehiclePlanService,
  return/reconciliation/refund/payment/credit-note classes load; other 78 files unchanged; `index.html` unchanged (served
  copy `7239f69e…`); capabilities exactly RELEASE_FOR_REPLAN, CLOSE_REMAINING, RECEIVE_RETURN, RECORD_REFUND; routes:
  release 1, close 1, returns 1, refunds 2, addOrder 1, dispatch 1. HTTP unauthenticated: release-for-replan **401**
  (was 404); close-remaining, returns, refunds, refund correction, credit notes, payments, add-order, dispatch,
  eligible-orders, orders all 401; pages 200. **Post-deployment baseline identical on all 18 measures** (no release,
  plan, membership, dispatch, stock movement or financial change). No PHP error log since deploy. Dry runs (not
  applied): P6 disable, P5 disable, P4 disable and P11 refund kill switch all apply cleanly.
* **Not done:** authenticated checks (wrong-role 403 on the live route; the button in the live UI) — no production
  credentials; none fabricated. Covered locally (release auth suite over HTTP; Chromium on this exact frontend build).
  **Owner authenticated read-only QA pending for P4, P5 and P6.**

### Result
**SUCCESS.** Release-for-replan route and capability live; P4, P5, P11 and P12 intact; no business record created.
The P11 → P4 → P5 → P6 sequence is complete; live `routes.php` now equals the tested integrated tree.

---

## P13 — ORDER DETAIL MOBILE-WIDTH FIX (frontend only) — PRODUCTION DEPLOYMENT — 2026-09-27 (server UTC)

* **Authorized** (owner GO): P13 only — the tested frontend candidate. No backend, routes, schema or data change; no
  other fix bundled; nothing rebuilt; no older asset deleted or overwritten. No production transaction submitted.
* **Preflight (2026-09-27T08:01:10Z):** package `SHA256SUMS` 0 bad, `DIST_MANIFEST.sha256` 0 bad (138 files); live
  `index.html` `7239f69eb6fd6b3840542bfd49cc39550bba7bf31575aff1c783eacc5605ff3b` (P12 baseline); backend 79 files = tested tree;
  110 upload targets absent; 27 on-origin files identical; capabilities RELEASE_FOR_REPLAN, CLOSE_REMAINING,
  RECEIVE_RETURN, RECORD_REFUND. (Orders grew 1,034 → 1,047 → 1,051 through normal business; money tables unchanged.)
* **Backup** `~/sadms_release_backups/pre_p13_20260927_083857Z/`: `index.html.bak_before_p13_…` (full hash
  `7239f69eb6fd6b3840542bfd49cc39550bba7bf31575aff1c783eacc5605ff3b`), full `public_html` copy (5,263 files, identical to live) + manifest,
  `p12_build_dist_manifest.sha256`; all 138 files of the previous (P12) build confirmed present and identical on live.
* **Deployment:** 110 new assets uploaded 2026-09-27T09:11:24Z (staged, 111/111 staged hashes verified, 0 AppleDouble
  files; none pre-existed); 110/110 server hashes and HTTP 200. All 137 candidate assets verified on live before the
  switch. **`index.html` published 2026-09-27T09:11:57Z** by atomic rename → `b84fd5609686884721e531ceaeed160ecd61dfbecb90c839a77e95c4c15a06af`.
* **Verification:** public `index.html` = `b84fd560…` (full hash); all 137 assets downloaded over HTTPS = candidate
  (0 mismatches); entry `index-C1_va9l6.js`, `query-FnI4vyIi.js`, `react-TJwUcDuc.js` (application/x-javascript),
  `index-DrnaU9vB.css` (text/css) 200; pages `/`, `/login`, `/orders`, `/orders/x`, `/payment-summary`, `/driver`,
  `/vehicle-plan-summary` 200. Backend 79 files unchanged, routes `c5aaa4d0…`, all four capabilities present; payments
  4, refunds 0, credit notes 0, closures 0, returns 0, releases 0, ledger 26 — unchanged. No PHP error log. Previous
  build 137/137 assets still present (rollback-ready). Staging removed.
* **Layout on the shipped build** — Chromium loading the **live files from sadms.shop**, every `/api/v1` call intercepted
  in the browser and answered with **synthetic fixtures** (no production API request, no login, nothing submitted):
  360/390/414/1280 px, normal and 640 px-high screens, actions shown and hidden — page width = viewport, 0 overflowing
  elements, 0 clipped amounts, Order lines table scrolls inside its card with its Total column reachable, 5/5 dialogs fit
  with every button reachable (tall ones scroll vertically), 0 page errors, 0 write requests
  (`P13_mobile_order_detail/evidence/post_deploy_live/`). **Not done:** logged-in check on a real phone with real data —
  owner phone QA (P13 MANIFEST checklist).
* **Recovery:** restore `index.html.bak_before_p13_…` (`7239f69e…`) by staged atomic rename; both builds' assets stay.

### Result
**SUCCESS.** P13 live; frontend-only; backend, routes, database and capabilities unchanged.

---

## P14 — DELIVERY-EVENT ORDER (same-millisecond attempts) — PRODUCTION DEPLOYMENT — 2026-09-27 (server UTC)

* **Authorized** (owner GO): P14 only — M9 then the five reviewed PHP files, per the manifest. No routes, frontend,
  capability, settings or backup change. No delivery attempt or other business transaction created.

### 1. Preflight
* Package `SHA256SUMS` 0 bad; package files = local tested tree.
* Live = manifest baseline: DriverPortalService `30ac0d52…`, VehiclePlanController `098e0528…`,
  DeliveryReconciliationService `304dad07…`, PodEvidenceService `6e7400b5…`, VehiclePlanService `41f68a53…`;
  untouched DeliveryProgressClassifier `67988d1d…`, routes `c5aaa4d0…`, P13 `index.html` `b84fd560…`; `src` 123 files.
  MariaDB 11.8.9, PHP 8.2.33.
* **Backup** `~/sadms_release_backups/pre_p14_20260927_165159Z/`: DB dump `77139227ecccf719…` (restore-verified in a
  disposable MariaDB 11.8.9: 60 tables, orders 1,052, ledger 26, delivery_events fingerprint
  `c5da1b804186aa45965e1fd1ef1cf7f3` = live; M9 rehearsed on it; disposable DB dropped, laptop copy deleted), 7 backend
  files (5 targets + classifier + routes, all = live), index hash, `pre_p14_state.txt`, `BACKUP_SHA256SUMS`;
  `recovery/` holds M9, its ROLLBACK file, the clarified manifest and `verify_p14_readonly.php`.
* Recovery section clarified **before** deployment: code revert restores the defect; rollback keeps M9 and every
  recorded attempt number (the ROLLBACK file's DROP is not a rollback step).
* Staged on the server: 0 AppleDouble files, all hashes = inventory, server `php -l` clean.

### 2. Deployment
* **M9** `2026_09_27_delivery_events_order_sequence.sql` (sha256 `be451347b8397fdd9bdcbaabf002ebede2e30c90a126573c81fe7403e89e78f7`,
  checked on the server before running) at **2026-09-27T17:08:15Z**, `lock_wait_timeout=10`, guard "column absent";
  exit 0. Result: `order_event_seq int(10) unsigned NULL DEFAULT NULL`, `uq_delivery_events_order_seq (order_id,
  order_event_seq)` unique; 10 events, fingerprint identical before/after; 0 rows numbered; 60 tables.
  **Ledger** row 27 (applied_at `2026-09-27 17:08:15.000`, notes = the full sha256 read from the file).
* **PHP** 2026-09-27T17:09:20Z, each: live hash = baseline check, staged beside the target with the target's mode,
  hash + lint, atomic rename. Order: DriverPortalService `b16a7efa…` → VehiclePlanService `45dff63a…` →
  VehiclePlanController `d3b77b50…` → DeliveryReconciliationService `384d91de…` → PodEvidenceService `7bed582d…`.
  No `.p14new` left; `src` 123 files; routes `c5aaa4d0…`, classifier `67988d1d…`, `index.html` `b84fd560…` unchanged.

### 3. Verification (read-only)
* All 123 `src` files `php -l` clean; no log file written since M9.
* HTTP: `/`, `/login`, `/orders`, `/vehicle-plans` 200; `/api/v1/vehicle-plans`, `/driver/vehicle-plans`, `/orders`,
  `/payments`, `/orders/{id}/delivery-reconciliation`, `/orders/{id}/pod-evidence`, `/vehicle-plans/{id}/delivery-events`
  401 (GET only).
* `routes.php` still enables all four capabilities (closeRemaining, receiveReturn, releaseForReplan, recordRefund).
  (A CLI `Capabilities::all()` prints false because it does not load routes — not a production state.)
* `verify_p14_readonly.php` (session `TRANSACTION READ ONLY`, one outer transaction always rolled back), deployed
  classes on production data: admin plan detail latest attempt + history order, driver plan view (5 dispatched plans),
  Delivery Reconciliation attempt order — **14 comparisons, 0 differ** from the previous time-only order (production
  has no ties, so no visible change is expected); 0 events numbered.
* Business records vs pre-deploy snapshot: delivery_events 10 (fingerprint identical), orders 1,052 (0 created or
  updated since the backup), payments 4, refunds 0, credit notes 0, stock movements 2,114, invoices 875, tables 60 —
  all identical; only change = ledger 26 → 27.
* **Not done:** authenticated screen QA (no credentials; none fabricated) and any live delivery attempt (not allowed).
  The first real attempt after deployment will be the first to receive a number.

### 4. Recovery (see P14 MANIFEST "Recovery")
* Code: restore the 5 `backend/*.bak_before_p14_20260927_165159Z` files, reverse order, staged + atomic rename —
  **this brings the same-millisecond ordering defect back**. Keep M9 and all recorded numbers; do not run the DROP.
* Never restore the database dump over later work.

### Result
**SUCCESS.** P14 live; M9 applied; no business row changed; P13, routes, capabilities, stock/payment/refund/invoice/
document-history code untouched.

---

## P15 — BACKUP TOOLING INSTALL (inert) — 2026-09-27 19:24Z (server UTC)

* **Authorized** (owner): guided P15 setup; install only the reviewed tooling; preserve the application and the
  existing scheduled jobs; all deletion disabled until the first real off-server recovery succeeds.
* **Package:** revision 2026-09-28b (adds photo content SHA-256 manifest, synthetic version self-test, workstation
  version check — owner requirements 4/5); local tests server 46/46, workstation 10/10; `SHA256SUMS` 0 bad.
* **Preflight (read-only):** app = P14/P13 baseline (routes `c5aaa4d0…`, index `b84fd560…`, 5 P14 files = inventory);
  `backup_pod.sh` `39314348d5bb2539…`; hPanel jobs present (21:30 backup, 18:45 attendance — logs current);
  `~/sadms-backup` absent. Protected-backup fingerprints recorded: `sadms_release_backups` 20,503 files `051a8594c8fb0a92`,
  `~/backups` (excl. pod_automated) 2,953 files `4220caf3bbc6b0d1`, `domains/sadms.shop/backups` 7 files `e18f128bf99230f2`,
  40 `public_html.bak_*` folders.
* **Installed** `~/sadms-backup/` (700): 6 scripts (hashes = package), `backup.conf` + example (600, placeholders only),
  rclone v1.75.1 linux-amd64 (zip SHA-256 checked OK against the pinned value). Staging folder removed.
  The installer's last line (`rclone version | head -1`) exited 141 (SIGPIPE under pipefail) after everything was
  installed; fixed in the package (`sed -n 1p`).
* **Not done:** no rclone remote/secrets, no cron entry, no upload, no e-mail, `PRUNE_ENABLED` absent. Application
  files, database, cron jobs and all existing backups untouched.
* **2026-09-27 ~20:05Z (server) — P15 setup progress (no secrets, no upload, no schedule):** existing configuration
  detected first — server: no `rclone.conf`, deletion disabled; Mac: empty `~/.config/rclone`. `backup.conf`:
  `ALERT_TO` set to the owner's address, `ALERT_FROM` `backup-alerts@sadms.shop` marked best-effort (public DNS:
  `sadms.shop` has no MX/SPF) — Healthchecks.io is the primary alert path. Owner found the two-terminal procedure
  unworkable → guided Mac command `~/sadms-tools/connect_backup_drive.sh` (package rev. 28c, 12/12 tests) and
  checksum-verified rclone v1.75.1 (macOS) in `~/sadms-tools/bin/`. rclone's shared Google client is being retired in
  2026 → the owner's own Google sign-in client is required (developer-assisted, owner keeps the account + secret).

---

## P16 — ORDER PLACEMENT ROLE GATE — PRODUCTION DEPLOYMENT — 2026-09-28 (server UTC)

* **Authorized** (owner GO, with conditions). Only `src/Http/Controllers/OrderController.php`. No test account or order created.
* **Pre-checks:** (1) the earlier one-off `test_vehicle_plan_stops.php` failure: **not reproduced** in two logged
  full sweeps run sequentially with no other job (both 74/74 files, 1,418 assertions; stops 27/27 each) nor in 13
  isolated runs; its exact assertion could not be captured (the runner discarded failing output) — recorded as
  **unidentified, not confirmed unrelated**; the runner now prints failing assertions. (2) Role guard: extended test
  7/7 locally (both sweeps) and on PHP 8.2.33 + MariaDB 11.8.9 — drivers refused before any write; admin, executive
  (own shops) and retailer (own shop) unchanged; unauthenticated 401; another tenant's admin/executive refused, nothing
  written; driver status change still refused. Live controller as negative control: only G1 fails. (3) Candidate vs
  live: live = baseline `b081a5ca…`; diff = one inserted 7-line block, 0 lines removed; candidate
  `028b64d3685ed347df4d5b57715058fec923f70b44450016c2f6a9c380c2c887` = tested file; staged copy hash-checked.
* **Backup** `~/sadms_release_backups/pre_p16_20260928_081557Z/` (live file, `BACKUP_SHA256SUMS` OK, live hashes of
  routes/index at backup).
* **Deployed 2026-09-28T08:15:57Z** — baseline guard, staged beside the target with its mode, hash + `php -l`, atomic
  rename; staging removed.
* **Verification (read-only):** file hash = candidate; routes `c5aaa4d0…` and index `b84fd560…` unchanged; 79 `src`
  PHP files lint clean; no `.p16new`; error log not written since 04:52Z; `GET`/`POST /api/v1/orders` without a token
  → 401; `/` 200. Orders 1,095 (normal activity), placed only by SUPER_ADMIN (7) and SALES_EXECUTIVE (1,088).
* **Not verified:** an authenticated driver being refused on production, or an authenticated order after the deploy
  (no credentials used; none created).
* **Rollback:** restore the backed-up file by staged atomic rename.

### Result
**SUCCESS.** P16 live; no data changed; routes, frontend, schema and capabilities unchanged.

---

## P17 — SADMS BACKUP PUBLIC PAGES + MONITOR PRIVACY FIX — PRODUCTION DEPLOYMENT — 2026-09-28 (server UTC)

* **Authorized** (owner GO): publish the three `backup-app` pages (operator Turning Point Infotech Pvt. Ltd., contact
  turningpointeducationhub@gmail.com, dated on deployment) and install the corrected `run_job.sh` / `common.sh`.
* **Wording revised before publishing** per owner: operator named as backup-service operator; `drive.file` described
  as Google defines it (app-created files, or files a user explicitly opens/shares — the tool offers no way to do the
  latter), no absolute claim; "setup in progress / automated backups not yet active / deletion disabled"; actual
  credential handling (temporary local sign-in helper on 127.0.0.1, token passed over SSH into the server config, keys
  shown once and saved by the operator) and recovery steps. No placeholders remain; HTML structure valid; no scripts.
* **Preflight:** P17 and P15 `SHA256SUMS` 0 bad; installed scripts = recorded (`b88beae4…`, `0de77e12…`);
  `public_html/backup-app` absent; `.htaccess` `6336dfbc…`, app `index.html` `b84fd560…`, routes `c5aaa4d0…`.
* **Backup** `~/sadms_release_backups/pre_p17_20260928_090023Z/` (both scripts, verified; live hashes; note that no
  `backup-app` existed).
* **Deployed 2026-09-28T09:00:24Z:** staged hashes checked; pages renamed into `public_html/backup-app/` (755/644);
  scripts `bash -n`, atomic rename → `run_job.sh` `fe925608…`, `common.sh` `03e74cdc…`.
* **Verification:** `https://sadms.shop/backup-app/`, `/privacy.html`, `/terms.html` → 200, own titles, **byte-identical to
  the package**; all internal links 200, `https://sadms.shop/` 200, Google User Data Policy link 200, mailto present;
  `/backup-app` → 301 to `/backup-app/`; app `/` unchanged (200, app shell); `.htaccess`, `index.html`, routes unchanged;
  no staging leftovers. **Monitor test on the server** (throwaway config, local listener, alerts off): success pings
  empty, failure ping "job p17fail failed (exit 3)" — planted free-space figure and file name absent; test folder
  removed. No `rclone.conf`, no new cron entry, `PRUNE_ENABLED` absent; existing 21:30 / 18:45 jobs untouched.
* **Rollback:** remove `public_html/backup-app`; restore the two scripts from the backup.

### Result
**SUCCESS.** Pages public; monitor calls carry no log contents; app, routes, database and jobs unchanged.

* **2026-09-28 — P15 setup incident (no production change):** after a successful Google approval the owner exposed the
  two freshly generated encryption passwords in another chat before confirming them, and stopped the script (Control+C).
  Checked read-only: server has no `rclone.conf` (and no partial `.new`), backup state empty, deletion disabled, only
  the two original cron jobs; Mac has no rclone config, no temp files, no running helper. The script writes the server
  configuration only after both passwords are pasted back and confirmed → the pair was **never used; nothing was
  encrypted or uploaded**. Pair discarded; a new run generates a fresh pair. The Google approval of that run existed only
  in the script's memory (by design) and must be repeated; the Google client and domain are unchanged. Script now warns
  not to paste the passwords anywhere else (connect tests 17/17 ×2).

---

## P18 — HANDOVER SAFEGUARDS (OBS-1, OBS-10, OBS-2) — PRODUCTION DEPLOYMENT — 2026-09-29 (server UTC)

* **Authorized:** client approved P18 decisions 1–3 (`HANDOVER/RELEASE_READINESS_P18.md` §7); owner authorized deployment of P18 only. P19, closed-shortfall completion and all other deferred items NOT deployed.
* **Scope:** 6 backend files (`src/routes.php`, `src/Core/Auth.php`, `src/Domain/OrderFilter.php`, `src/Domain/OrderStatus.php`, `src/Domain/OrderService.php`, `src/Http/Controllers/OrderController.php`). No migration, no data change, no frontend change, no cron/backup change.
* **Pre-checks:** package SHA256SUMS OK; production = `BASELINE_SHA256SUMS` 6/6 (routes `c5aaa4d0…`, OrderController `028b64d3…`). Tested locally (108/108; full backend 75/75 files after two expectation updates; frontend 878/878) and on PHP 8.2.33 + MariaDB 11.8.9 (72/72 affected files); every intermediate swap state tested.
* **Backup:** `~/sadms_release_backups/pre_p18_20260929_132013Z/` (verified).
* **Deployed 2026-09-29T13:20:41Z–13:20:59Z** in the tested order with 6 s opcache pauses; each file hash-verified after rename: OrderStatus `b2e9d5a5…`, OrderService `1c03dc7d…`, Auth `3b4a98b8…`, OrderFilter `5c832e18…`, OrderController `a5b993be…`, routes `ebdbf802…`.
* **Verification:** lint 79/79; `/` 200; unauthenticated API 401 JSON; error log not written (checked 13:21Z and 14:49Z). **Owner-run authenticated check: 23 passed, 0 failed** — Driver 403 on all 9 restricted routes; Driver own-account/notifications/own trips 200; Super Admin tested routes 200. Evidence: `P18_handover_safeguards/evidence/production_verification_2026-09-29.md`.
* **Pending:** Sales Executive and Retailer browser checks on their own devices.
* **Rollback (not performed):** restore the 6 backed-up files in reverse order with the same pauses (routes → OrderController → OrderFilter/Auth/OrderService → OrderStatus). Rollback re-opens OBS-1, OBS-10 and OBS-2.

### Result
**SUCCESS — deployed; Driver and Super Admin verified in production; Sales Executive and Retailer checks pending.**
* **2026-09-29T18:39Z follow-up (read-only):** deployed files unchanged; error log quiet. Sales Executive S1–S5: **verified locally / code-reviewed; production UI pending** (no executive session available to the developer; none created). Added isolated checks S2x (Pending order with an invoice: no Cancel, cancel/approve 403) — 111/111 on deployed-identical code. Production: 0 executive/retailer cancellations since deployment. Retailer checks blocked (only retailer login suspended, left unchanged).

---

## P20 + P21 + P21a + P21b — DRIVER DELIVERED SCREEN, PAYMENTS AT THE DOOR, UPI QR, CHEQUE RESERVATION — PRODUCTION DEPLOYMENT — 2026-10-02 (server UTC)

* **Authorized** (owner, 2026-10-02, after phone testing; P21b rule approved): P20 + P21 + P21a + P21b + reversed-payment
  card label. Bundle `P21_RELEASE_2026-10-02/` (SHA256SUMS 0 bad; DIST_MANIFEST 146 files 0 bad; backend 9 files 0 bad).
  No production transaction, order, delivery, payment or setting was created; no demo account/UPI detail copied.
* **Pre-check (stop):** an earlier attempt was halted before any write — office/SE Add Payment could double-record a balance
  covered by a pending driver cheque. Fixed by P21b (approved); concurrency verified locally 309/309 (READ-COMMITTED).
* **Preflight (read-only, 2026-10-01T22:44Z):** index `b84fd560…` (P13); 5 backend files = P18 baseline
  (`backend/EXPECTED_PRODUCTION_BASELINE.sha256`, exact); 4 new files absent; M10 objects absent; `settings` +
  `uq_settings(tenant_id,key)` present, 0 `payments.*` rows; MariaDB 11.8.9 READ-COMMITTED; PHP 8.2.33; 1 tenant;
  0 active payments; live asset listing taken (4,156 assets).
* **Backup** `~/sadms_release_backups/pre_p21_20261002_035012Z/` (mode 700): `db_full.sql.gz` (mysqldump
  --single-transaction, exit 0, "Dump completed", gzip ok, 60/60 tables, stderr empty), `src.tar.gz` (123 files),
  `replaced_files/` (5 files + SHA256SUMS), `public_html/` copy (5,441 files, identical) + `public_html.sha256`,
  `index.html.bak_before_p21` (`b84fd560…`), `counts_before.txt`, `BACKUP_SHA256SUMS`.
* **M10** `2026_10_02_driver_delivery_collections.sql` (sha `31ba77028127d607…`) applied **2026-10-02T03:51:49Z**, exit 0:
  `delivery_collections` (11 constraints, 0 rows), `delivery_events.delivery_outcome`, `delivery_outcome_reason`; 11
  existing events untouched.
* **Backend** staged + `php -l` + hashes verified; installed by copy + atomic `mv`, ≥5 s apart, 03:52:06Z–03:52:32Z:
  4 new files → OrderService → PaymentService → DriverPortalService → DriverPortalController → `routes.php` LAST
  (`f891d32c2b74b7dd…`). API probes normal throughout; new routes answer 401 unauthenticated (registered).
* **Frontend** 119 new assets staged, verified, none pre-existing, installed no-overwrite **03:57:34Z**; all 119 served over
  HTTPS with matching hashes; 23 reused assets identical; 3 debug maps (`query-FnI4vyIi.js.map`, `react-TJwUcDuc.js.map`,
  `xlsx-CkFp8p6R.js.map`) untouched. **`index.html` switched 2026-10-02T03:58:17Z** (atomic rename, guarded on
  `b84fd560…`) → **`58a040ed730787ef6f6d84b62bbd323525af30546b1785c2682b744da2976bf4`**.
* **Verification (non-destructive):** backend 9/9 hashes = package; `src/` vs backup = exactly the 9 files; public_html vs
  backup = index + 119 assets (+1 staff attendance upload meanwhile); maps unchanged; DB counts identical before/after
  (orders 1,254, order_items 2,955, invoices 1,048, payments 4, delivery_events 11, stock_movements 2,665, credit_notes 0,
  settings 0, stock sum unchanged); `verify_p21_readonly.php` (READ ONLY, rolled back) PASS — M10 objects, no dummy UPI,
  office outcome view and driver trip detail build on real data; public `/login` at 390/1280: 200, new bundle, 0 page
  errors, only sadms.shop requested; error_log unchanged (6 old lines). Staging removed.
* **Not verified by me (needs a login):** signed-in admin/driver screens and role refusals — owner runs
  `P21_RELEASE_2026-10-02/post_deploy_readonly_check.sh` (GETs + one read-only quote). Business UPI details not yet set
  (drivers see "contact Admin").
* **Recovery:** frontend → restore `index.html.bak_before_p21`; backend → first resolve `CHEQUE_PENDING` rows, then restore
  `replaced_files/` (`routes.php` first) and remove the 4 new files; never drop `delivery_collections`.

### Result
**SUCCESS.** P20 + P21 + P21a + P21b live; migration M10 applied; no business data changed by the deployment.

## 2026-10-04 — CA / Tally Export release (21-column export + invoice issue snapshot + UTC invoice_date)
- Owner-authorised; CA Tally test import still pending (accepted by owner).
- Migrations `2026_10_04_ca_sales_export_batches.sql` (11:40:32Z) and `2026_10_05_invoice_issue_snapshots.sql` (11:40:33Z); both recorded in `schema_migrations`.
- Backend: 10 files 11:41:11–11:42:05Z (`OrderService.php` 11:41:59Z, `routes.php` last). Frontend: `index.html` `58a040ed…` → `67e03b42…` at 11:52:52Z, plus 125 new assets (26 shared assets untouched).
- Backup: `~/sadms_release_backups/pre_caexport_20261004_114002Z/`. No rollback. Business data unchanged. Batch B0001 (2026-10-03, 45 invoices) generated for verification, not marked imported.
- Pending: next real dispatch (snapshot/PDF check); CA test import.
- Details: `CA_TALLY_EXPORT_RELEASE_2026-10-05/DEPLOYMENT_LOG.md`.

## 2026-10-07 (UTC) — P22 + P23 combined release: SADMS Help Assistant (guided, no AI) + dashboard Top-products overflow fix
- Owner-authorised (exact approval wording). The separate GST rounding release was NOT deployed; coupgrade.com untouched.
- The first preflight stopped on a tooling fault (host has no /dev/fd, so `<(…)` failed). Production was unchanged; the script was fixed and re-rehearsed; the second preflight was ALL PASS.
- Migration M11 `2026_10_07_ask_sadms_assistant.sql` (18:57:34Z): 4 new assistant_* tables; ledger 29 → 30.
- Backend: 14 files 18:57:40–41Z (`routes.php` last). Frontend: `index.html` `67e03b42…` → `cd58d40b…` at 18:57:51Z, 61 new assets.
- Backup: `~/sadms_release_backups/pre_p22p23_20261007_185714Z/`. No rollback. Business counts unchanged.
- Pending (owner): signed-in web check (tools/7), SE/Driver browser checks, hPanel cron for assistant_purge.php, P21 signed-in check.
- Details: `P22_P23_COMBINED_RELEASE_2026-10-08/DEPLOYMENT_LOG.md`.

## 2026-10-11 (UTC) / 2026-10-12 (IST) — P24: Today's Approved Sales + IST day/month boundaries (dashboard widgets, retailer home)
- Owner-authorised (exact approval wording). Preceded by a read-only comparison: 97/97 live src = expected baseline, index cd58d40b…, 0 asset clashes. coupgrade.com untouched. No migration; no business data changed; no production test transactions.
- Preflight ALL PASS 19:55:21Z (incl. live DB connection time zone = UTC). PHP on the host is now 8.2.34.
- Backend: `src/Http/Controllers/DashboardController.php` ab02c1eb… → 174bc0fa… at 19:56:23Z (php -l clean). Frontend: `index.html` cd58d40b… → 77d24c99… at 19:56:43Z, 60 new assets, 18 identical, none overwritten.
- Backup: `~/sadms_release_backups/pre_p24_20261011_195531Z/` (68-table dump, checksums OK). No rollback. Server check ALL PASS; business counts unchanged; ledger 30.
- Anonymous checks: site serves 77d24c99…; all 78 assets 200 with package hashes; dashboard/orders/auth endpoints 401 without sign-in; error logs not written since 5 Oct.
- Not verified (needs sign-in): all signed-in screens. Pending (owner): tools/7 as Super Admin; Sales Executive phone check with genuine orders; admin month figures; retailer "Spend this month".
- Rollback: `bash tools/9_rollback.sh ~/sadms_release_backups/pre_p24_20261011_195531Z` (index first, then the controller; no DB step).
- Details: `P24_TODAY_APPROVED_SALES_2026-10-11/DEPLOYMENT_LOG.md`, `POST_DEPLOY_CHECKLIST.md` (incl. the known findings kept for separate work).

## 2026-10-12 (UTC) / 2026-10-13 (IST) — P25: retailer credit terms admin-only (S1) + portal-off / delete ends sessions (S3)
- Owner-authorised (exact approval wording, confirmed). Deployed first and verified before P26. coupgrade.com untouched. No migration; no business data changed; no production test transactions.
- Read-only live baseline 19:04:35Z: 97/97 src = P24; index.php 37231880…; index.html 77d24c99…. Preflight ALL PASS 19:05:08Z.
- Backend 19:05:18Z: AuthController ad154db4…, RetailerController 16f6f73f…, public_html/index.php 52bb17d4…. Server check ALL PASS; counts unchanged; ledger 30.
- Backup: `~/sadms_release_backups/pre_p25_20261012_190517Z/`. No rollback. Anonymous checks: protected routes 401, invalid refresh 401.
- Pending (owner, signed-in): see `P25_ACCESS_CONTROL_S1_S3_2026-10-12/POST_DEPLOY_CHECKLIST.md`.
- Details: `P25_ACCESS_CONTROL_S1_S3_2026-10-12/DEPLOYMENT_LOG.md`.

## 2026-10-12 (UTC) / 2026-10-13 (IST) — P26: no double restock after cancellation (G2), movement sign by type (S5), office close/release after first-trip Cancel Delivery (L-02)
- Owner-authorised (exact approval wording, confirmed). Started after P25 was verified. coupgrade.com untouched. No migration; no business data changed; no production test transactions.
- Read-only live baseline 19:06Z: src = P24 except P25's two files (package hashes); index.php 52bb17d4…; index.html 77d24c99…. Preflight ALL PASS 19:06:54Z (P25 accepted; 60 new assets, 0 clashes).
- Backend 19:07:19Z: OrderService 1227d3dd…, DeliveryReconciliationService 2cf8b9dd…, VehiclePlanService e906d89f…, DeliveryReturnService a08eaf1a…, ProductController 6fbc43f7…. Frontend index.html 77d24c99… → 8d4902b0… at 19:07:20Z (60 added, 18 identical).
- Backup: `~/sadms_release_backups/pre_p26_20261012_190711Z/`. No rollback. Server check ALL PASS; all 78 assets served with package hashes.
- Error log: one pre-deployment entry 12 Oct 11:43:26Z (DB connection "Operation not permitted", as on 5 Oct); nothing written since either deployment.
- Pending (owner, signed-in): see `P26_STOCK_DELIVERY_G2_S5_L02_2026-10-12/POST_DEPLOY_CHECKLIST.md`. Historical-impact investigation NOT approved, NOT run.
- Details: `P26_STOCK_DELIVERY_G2_S5_L02_2026-10-12/DEPLOYMENT_LOG.md`.

## 2026-10-13 (UTC) — Historical-impact investigation for G2, S5, S1, S3, L-02 (read-only; no deployment)
- Owner-approved (confirmed in own words). Server-confirmed READ ONLY sessions, SELECT only, rolled back; nothing changed.
- Result: no confirmed findings and no candidates. G2, S5, S3 and L-02 are determined as no impact (complete records since 3 Aug). S1: no executive-set restricted setting is in effect; changes later reverted cannot be determined (the audit trail has no field values).
- Report: `FINDINGS_HISTORICAL_IMPACT_PLAN_2026-10-12/HISTORICAL_IMPACT_REPORT_2026-10-13.md`. Owner checklist: `OWNER_CHECKLIST_P24_P25_P26_2026-10-13.md`.

## 2026-10-13 (UTC/IST) — P27: CA / Tally export uses the CA's full 44-column template layout (layout only)
- Owner-authorised 2026-10-13, acknowledging that the CA has not yet test-imported the full template. No migration; no financial or business data changed; no batch created or marked imported; GST-rounding/warning package NOT included; coupgrade.com and the CRM untouched.
- Read-only live baseline 07:00Z: 97/97 src = expected P26 state; index.php 52bb17d4…; index.html 8d4902b0…. Preflight ALL PASS 07:03:29Z (6/6 saved batch files intact).
- Backend 07:04:49Z: CaSalesExportProfile fa7b6209…, CaSalesExportWorkbook f91c3f31…, CaSalesExportService 90b788fe…. Frontend index.html 8d4902b0… → 0d0b13e4… at 07:04:55Z (60 added, 18 identical).
- Backup: `~/sadms_release_backups/pre_p27_20261013_070431Z/`. No rollback. Server check ALL PASS (counts unchanged; saved batches B0001–B0006 byte-identical; B0006 = b07d241b…). All 78 assets served with package hashes; CA routes 401 without sign-in; no error log written.
- Read-only live verification ALL PASS: live profile 44 columns A..AR; B0006 rows through the live writer: 39,795 values under matching headers, 23 additional columns blank, totals unchanged.
- Pending (owner, signed-in): preview on screen, B0006 download via the app, first new v3 batch, CA test import — `P27_CA_EXPORT_TEMPLATE_LAYOUT_2026-10-13/POST_DEPLOY_CHECKLIST.md`.
- Details: `P27_CA_EXPORT_TEMPLATE_LAYOUT_2026-10-13/DEPLOYMENT_LOG.md`.

## 2026-10-15 (UTC) — P28a: read-only Trip Stock Reconciliation view + report; whole-unit rule on Receive Rejected Return
- Owner-authorised (exact approval wording). No migration; no business data changed; no production test transactions; coupgrade.com and the CRM untouched.
- Before approval: legacy-order blocker for P28b resolved — test order SO/2026-27/00318 cancelled by the owner (06:19Z), verified read-only, legacy report A = 0 (see P28b package).
- Preflight ALL PASS 06:25:57Z (fresh live comparison: 97/97 src = recorded P27 state; index.php 52bb17d4; index.html 0d0b13e4; 62 new assets, 0 clashes).
- Backend 06:26:25Z (6 files, routes.php last). Frontend index.html 0d0b13e4 → 40ab1939 at 06:26:36Z (62 added, 18 identical). Server check ALL PASS.
- **Incident:** homepage 403 for ~45 s (06:26:36–06:27:21Z) — new frontend files installed mode 600 (package extracted with umask 077 + cp -p). Fixed by chmod 644 on exactly those files; backend files aligned 06:27:48Z; server check ALL PASS again; all assets 200; no error log written. No rollback.
- Backup: `~/sadms_release_backups/pre_p28a_20261015_062609Z/`.
- Pending (owner, signed-in): `P28A_TRIP_RECONCILIATION_VIEW_2026-10-13/POST_DEPLOY_CHECKLIST.md`.
- Details: `P28A_TRIP_RECONCILIATION_VIEW_2026-10-13/DEPLOYMENT_LOG.md`.


## 2026-10-18 (UTC) — P28b: expected returns at Complete Plan, Record Receipt (damaged held), dispatched-order cancel guard, manual-status rule, recovery mode
- Owner-authorised (exact MANIFEST §A wording, revised 2026-10-17 with the precision rule for expected-back rows). P28a accepted with its two display defects, fixed here. coupgrade.com and the CRM untouched; no production test transaction.
- Preflight ALL PASS 04:38:54Z (fresh: live = P28a, 99 files; index 40ab1939); legacy gate 1 A = 0.
- Backup `~/sadms_release_backups/pre_p28b_20261018_043905Z/` (BACKUP_SHA256SUMS 16/16 verified). M12 04:39:50Z (ledger 31). Backend 04:40:03Z (9 files, mode 644; go-live 04:40:03.111). Frontend index.html 40ab1939 → 33272093 at 04:40:24Z (63 added). Server check ALL PASS 04:40:35Z incl. web-readable files and legacy gate 2 A = 0. Step 7 not run (exception DISABLED). Step 8 retired P22_P23 / P26 / P28A rollback tools (originals preserved).
- No incident. Pending (owner, signed-in): `P28B_TRIP_RETURNS_RECEIPTS_2026-10-14/POST_DEPLOY_CHECKLIST.md`.
- Details: `P28B_TRIP_RETURNS_RECEIPTS_2026-10-14/DEPLOYMENT_LOG.md`. Separate open issue: `ISSUE_ORDER_ENTRY_UNIT_PRECISION_2026-10-17.md`.

## 2026-10-19 (UTC) — P28b1: Trip Stock Reconciliation product status wording (frontend only)
- Owner-authorised (MANIFEST §A). index.html 33272093 → 173bf5e7 at 03:25:04Z (63 assets added). No backend, migration, record or setting change; coupgrade.com and the CRM untouched; no production test transaction.
- Preflight ALL PASS 03:24:37Z; backup `~/sadms_release_backups/pre_p28b1_20261019_032444Z/` (4/4 verified); server check ALL PASS 03:25:15Z (81 files mode 644; HTTP 200 with package bytes for / and 65 files; P28b src/M12/control/records unchanged).
- No incident. Pending: owner look-only checks; genuine receipt + stock effect (P28b item 8).
- Details: `P28B1_TRIP_PRODUCT_STATUS_LABEL_2026-10-19/DEPLOYMENT_LOG.md`.

## 2026-10-20 (UTC) — P28c: Declare Shortage → Approve Loss (no direct Write Off), damaged decisions, linked loss recovery, guarded corrections, physical-stock sign-off with Reopen; order acceptance locks product rows
- Owner-authorised (exact MANIFEST §A wording). coupgrade.com and the CRM untouched; no production test transaction; legacy cancellation exception stays DISABLED; P28d not started.
- Preflight ALL PASS 09:42:32Z (fresh: live = P28b src 99 files, index 173bf5e7, PHP 8.2.34, ledger 31).
- Backup `~/sadms_release_backups/pre_p28c_20261020_094242Z/` (13/13 verified, 71-table dump complete). M13 a7bc7014 09:43:25Z (ledger 32). Backend 09:43:36Z (6 files, routes.php last, mode 644): TripReconciliationActionsService b3e53ab9, DeliveryReturnService 27f2cbb4, OrderService d29e7e1a, TripStockReconciliationService a784d3b3, TripStockReconciliationController d72a5ea1, routes 9cfeb476. Frontend index.html 173bf5e7 → 107f28e4 at 09:43:51Z (63 added). Server check ALL PASS 09:44:04Z (87 files 644, HTTP 200 with package bytes, counts unchanged). Step 7 status only (ACTIVE / DISABLED). Step 8 retired only P28B tools/9_rollback.sh (original preserved).
- No incident. Pending (owner, signed in, look only): `P28C_TRIP_SHORTAGES_LOSSES_SIGNOFF_2026-10-19/POST_DEPLOY_CHECKLIST.md`; genuine receipt + stock effect (P28b item 8).
- Details: `P28C_TRIP_SHORTAGES_LOSSES_SIGNOFF_2026-10-19/DEPLOYMENT_LOG.md`.

## 2026-10-22 (UTC) — P28d: loading confirmation before dispatch (database-enforced gate) + server-only emergency bypass; contains the P28c1 frontend fixes
- Owner-authorised (approval of the final 279-file package: index a8335be9, TripLoadingService 292eaa57, M14 aaf99ec0). coupgrade.com and the CRM untouched; no production test transaction; emergency bypass OFF; legacy cancellation exception DISABLED; P28c1 not deployed separately; P29 not deployed.
- Upload 19:18:14Z (279/279 OK on server). Preflight ALL PASS 19:18:26Z (live = P28c src 100 files, index 107f28e4, PHP 8.2.34, ledger 32; 7 PLANNED plans listed).
- Backup `~/sadms_release_backups/pre_p28d_20261022_191836Z/` (15/15 verified, 77-table dump complete). M14 aaf99ec0 19:19:03Z (ledger 33). Gate ON 19:19:15.725Z, then backend (8 files, routes.php last, mode 644): TripLoadingService 292eaa57 (new), TripLoadingController 02c84b5b (new), OrderService 8973eccf, VehiclePlanService 1d83bc62, TripStockReconciliationService a2c9e548, TripStockReconciliationController 74ea1148, VehiclePlanController 84e1586b, routes 6f0b080e. Frontend 19:19:21Z → index.html a8335be9. Server check ALL PASS 19:19:33Z. Bypass OFF. P28c tools/9_rollback.sh retired.
- No incident. Pending (owner, signed in, look only): `P28D_LOADING_CONFIRMATION_2026-10-22/POST_DEPLOY_CHECKLIST.md`.
- Details: `P28D_LOADING_CONFIRMATION_2026-10-22/DEPLOYMENT_LOG.md`.

## 2026-10-22 (UTC) — P29 Shop-wise Order Report: attempt 1 STOPPED at preflight — production NOT changed
- Owner approval (exact §A). Upload verified (244 files). Step 1 FAILED 20:11:39Z only on "P29 route not live yet" (HTTP 307 from the Hostinger CDN for unknown paths; following it → 404). All baseline checks passed.
- Stopped per the owner's rule: no backup, no rollback, no file changed (verified read-only). Details: `P29_ATTEMPT1_STOPPED_AT_PREFLIGHT_2026-10-22.md`.

## 2026-10-22 (UTC) — P29 attempt 2: deployed 20:19:28–33Z, step 5 FAILED on one check, ROLLED BACK 20:20:14Z — production = P28d (verified)
- Corrected tools (CDN self-redirect retry; deployed files unchanged, owner-approved retry). Preflight ALL PASS; backup `~/sadms_release_backups/pre_p29_20261022_201917Z` (verified).
- Step 5: everything passed except `/reports/shop-orders/summary.xlsx` 404 (other 3 P29 routes 401). 16 s later it answered 401 → transient (worker still on the previous routes.php). Per the owner's rule: rollback guard `--check` passed → `tools/9_rollback.sh` → P28d's own server check ALL PASS. No data changed.
- Details: `P29_ATTEMPT2_ROLLED_BACK_2026-10-22.md`.

## 2026-10-22 (UTC) — P29 Shop-wise Order Report DEPLOYED (attempt 3) 20:49:40–20:50:19Z — SERVER CHECK ALL PASS
- Owner-approved (exact §A; retries authorised). Preflight ALL PASS; backup `~/sadms_release_backups/pre_p29_20261022_204929Z` (verified). Backend 99783de9 / 7b55a36f / routes 05dd55a2; step 3 readiness: all 4 routes 401 in 5 consecutive rounds at 29 s (`.xlsx` 404s in the first 18 s, recorded). Frontend index.html 97b00049. Step 5 ALL PASS (single run). P28d preserved (its tools/6: only the 4 expected differences; gate, triggers, M14, bypass OFF, control ACTIVE/DISABLED).
- Pending: owner's 12 signed-in checks. Rollback order: P29 before P28d. Details: `P29_SHOP_ORDER_REPORT_2026-10-23/DEPLOYMENT_LOG.md`.

## 2026-10-23 (UTC) — P28D1: guarded P28d rollback tool (server staging only)
- Owner-approved. 04:37:19Z: staged P28d `tools/9_rollback.sh` 4a49b89b → guarded ad1a30e6 (original kept as `9_rollback.sh.superseded_by_P28D1` + `~/release_staging/_P28D1_superseded_tools/`). Guarded `--check`: REFUSED exit 7 while P29 is installed. No application, public_html, database or setting change (fingerprints identical). No incident.
- Details: `P28D1_ROLLBACK_GUARD_2026-10-23/DEPLOYMENT_LOG.md`.

## 2026-10-23 (UTC) — P29a shop selector (every retailer) + pending-filter notice DEPLOYED 05:04:44–05:04:57Z — SERVER CHECK ALL PASS
- Owner-approved (exact §A). Preflight ALL PASS; backup `~/sadms_release_backups/pre_p29a_20261023_050432Z` (verified). Backend ShopOrderReportService be7a8825, ShopOrderReportController e6da03e7 (routes.php unchanged 05dd55a2); frontend index.html 18aa5353. Step 3: 4 report routes 401 × 5 rounds at 9 s. Step 5 ALL PASS incl. server-side selector check 1,283 = SQL 1,283 in order. P28d intact (its tools/6: only the 4 known differences). Pending: owner's 12 signed-in checks. Rollback order P29a → P29 → P28d. Details: `P29A_SHOP_SELECTOR_ALL_RETAILERS_2026-10-23/DEPLOYMENT_LOG.md`.

## 2026-10-23 (UTC) — P29b mobile save safety DEPLOYED 11:37:13–11:37:41Z — SERVER CHECK ALL PASS
- Owner-approved (exact §A, confirmed in-session); all-clear from the P28d and P29 sessions. P30 (Hindi/Marathi) NOT deployed.
- Backup `~/sadms_release_backups/pre_p29b_20261023_113658Z` (verified). M15 d4800232 (ledger 34; orders/retailers.submission_key + unique
  indexes; existing rows unchanged). Backend OrderService cd5d1019, OrderController ab0ed361, RetailerController c32ba760 (routes.php unchanged
  05dd55a2). Frontend index.html f6589dba. Step 6 ALL PASS (single run). P28d (triggers, gate go-live, control, bypass 0) and P29/P29a
  (shop-report files, routes 401) preserved. Records SO/02261, SO/02262, RTL742539 unchanged.
- Rollback order now P29b → P29a → P29 → P28d (P29b guard --check: allowed). Pending: owner signed-in checks; field check on the SE's phone.
- Details: `P29B_MOBILE_SUBMISSION_SAFETY_2026-10-23/DEPLOYMENT_LOG.md`, server output `P29B_server_steps_2026-10-23.log`.

## 2026-10-24 (UTC) — P32 Today's Bookings cards: attempt 1 ROLLED BACK 03:12:14Z — production = P29b (verified)
- Owner-approved (exact §A); all-clear from all four sessions. Preflight ALL PASS (0 source/creator mismatches). Backup
  `~/sadms_release_backups/pre_p32_20261024_031126Z` (now in `rolled_back/`). Step 3 installed the 3 backend files but its read-only
  functional check silently did not run (process substitution needs /dev/fd, absent on the host) → treated as a failure → guarded
  rollback (check allowed). Frontend never installed. After: P29b's own server check ALL PASS; P28d/P29/P29a preserved.
- Not redeployed; tools fix + new owner approval needed. Details: `P32_TODAY_BOOKINGS_CARDS_2026-10-24/DEPLOYMENT_LOG.md`,
  `P32_server_steps_2026-10-24.log`.

## 2026-10-25 (UTC) — P32 Today's Bookings cards DEPLOYED (attempt 2, revision 2) 13:19:28–13:19:46Z — SERVER CHECK ALL PASS
- Owner-approved (exact §A revision 2); all-clear from all four sessions. Preflight ALL PASS (0 source/creator mismatches).
  Backup `~/sadms_release_backups/pre_p32_20261025_131913Z` (verified). Backend Clock 0711f914, OrderController 36ef2dc0,
  DashboardController 52dcc759 (routes.php unchanged 05dd55a2); frontend index.html 781610b6. Step 3 + step 5 functional checks
  ran 5/5 on the live code. Step 5 ALL PASS single run. P28d / P29 / P29a / P29b preserved.
- Rollback order now P32 → P29b → P29a → P29 → P28d. Pending: owner's signed-in checks (POST_DEPLOY_CHECKLIST.md).
- Details: `P32_TODAY_BOOKINGS_CARDS_2026-10-24/DEPLOYMENT_LOG.md`, `P32_server_steps_2026-10-24.log`.

## 2026-10-26 04:00:32Z — P30_NATIVE_LANGUAGE_SE_WORKFLOW_2026-10-23 DEPLOYED (codex-crm-81)

- Owner's exact MANIFEST §A approval given directly to codex-crm-81 (text matched §A exactly); all-clears codex-crm-22, -97,
  -f8, -cc. Package SHA256SUMS 83f56319987d0347… (510 files) verified locally and on the server after upload.
- Step 1 PREFLIGHT ALL PASS (live = P32 781610b6, src 104 = P32 state). Step 2 backup
  `~/sadms_release_backups/pre_p30_20261026_040002Z` (verified; holds P32 index 781610b6). Step 3: 66 assets added, 17
  identical, index.html → 34b59bd76387c59aa2914aa2053989b698574f30865e08e1ea91df9c34a31f11. Step 4 SERVER CHECK ALL PASS
  (single run). Frontend only: backend unchanged (Clock 0711f914, OrderController 36ef2dc0, DashboardController 52dcc759,
  ShopOrderReportService be7a8825, ShopOrderReportController e6da03e7, routes 05dd55a2); 84 files mode 644.
- Read-only after: P30 9_rollback --check allowed (nothing changed); P32 9_rollback --check REFUSES while P30 is live;
  report + dashboard routes 401 signed out; pages 200.
- Rollback order now P30 → P32 → P29b → P29a → P29 → P28d. Pending: owner's signed-in checks (POST_DEPLOY_CHECKLIST.md A1–A9)
  and a real workflow on Demo Exec's phone (B) — his incident stays open until then.
- Details: `P30_NATIVE_LANGUAGE_SE_WORKFLOW_2026-10-23/DEPLOYMENT_LOG.md`, `P30_server_steps_2026-10-26.log`.

## 2026-10-26 19:51:24Z (server clock) — P33_CA_EXPORT_FINAL_SHEET_2026-10-27 DEPLOYED (codex-crm-cc [c73c4e]) — SERVER CHECK ALL PASS

- The owner's approval text matched MANIFEST §A exactly. All-clears from codex-crm-22, -f8, -81, -97. Package SHA256SUMS d401ab2a… (209 files) verified on the server.
- Step 1 PREFLIGHT ALL PASS. Step 2 backup `~/sadms_release_backups/pre_p33_20261026_195058Z` (verified).
- Step 3 backend: CaSalesExportWorkbook 4a604295, CaSalesExportService 96f6e85c, CaSalesExportProfile 3d988195 (replacing P27 f91c3f31 / 90b788fe / fa7b6209); routes.php 05dd55a2 unchanged; functional check 6/6 on live data; 9 saved batches byte-identical.
- Step 4 frontend: index.html → fd701dccedf3e6a4ce0e104b7b25243a2c8ee4144367b89ea3294808f2f84de5. Step 5 SERVER CHECK ALL PASS (single run).
- P32 / P29 files unchanged; shop-order routes 401.
- Rollback order now P33 → P30 → P32 → P29b → P29a → P29 → P28d. Pending: owner's signed-in checks, the CA's Tally import, and the still-open P30 checks (A1–A9, Demo Exec's phone).
- Details: `P33_CA_EXPORT_FINAL_SHEET_2026-10-27/DEPLOYMENT_LOG.md`, `P33_server_steps_2026-10-27.log`.

## 2026-10-28 07:28:27Z (server clock) — P34_SALES_REPORT_FILTERS_2026-10-28 DEPLOYED (SADMS sales report filters [a3a5cb]) — SERVER CHECK ALL PASS

- The owner's approval text matched MANIFEST §A exactly (diffed byte-for-byte). All-clears from codex-crm-22, -f8, -81, -97, -cc [c73c4e], -cc [bb4518].
  Archive ba9ec0e1…; package SHA256SUMS (268 files) verified locally and on the server.
- Step 1 PREFLIGHT ALL PASS (live = P33: src 104, routes 05dd55a2, index fd701dcc; newest backup pre_p33). The package code ran on live data: 11/11.
  INFO: the old page's default "this month" started on 30 Sep (+35 orders, 81,974.00). No IST-midnight or duplicate-address differences.
- Step 2 backup `~/sadms_release_backups/pre_p34_20261028_072732Z` (verified).
- Step 3 backend: SalesReportService 78232093 (new), SalesReportController a4b1a19b (new), routes.php 05dd55a2 → d128ec86.
  src 106 files; 9 routes 401 in 5 rounds; functional check 11/11.
- Step 4 frontend: 70 assets added, 14 identical; index.html → cc3f0626b5ff60cb921bbe14f4d345ba2ba7a42b0a1827e7c0c57c9a1679c901.
- Step 5 SERVER CHECK ALL PASS (single run). 88 files at mode 644. No public_html file changed except index.html. Business
  counts unchanged. Ledger 34.
- After, read-only:
  * unchanged: Clock 0711f914, OrderController 36ef2dc0, DashboardController 52dcc759, ShopOrderReportService be7a8825,
    ShopOrderReportController e6da03e7, CaSalesExport Workbook 4a604295 / Service 96f6e85c / Profile 3d988195;
  * 401 signed out: P28d loading-checks / dispatch, the 4 shop-orders routes, CA profile, dashboard, orders;
  * pages 200;
  * P34 9_rollback --check allowed; P33's refuses (newer backup) as designed.
- Rollback order now P34 → P33 → P30 → P32 → P29b → P29a → P29 → P28d. Pending: the owner's signed-in checks (P34
  POST_DEPLOY_CHECKLIST.md), plus those still open for P33 and P30.
- Details: `P34_SALES_REPORT_FILTERS_2026-10-28/DEPLOYMENT_LOG.md`, `P34_server_steps_2026-10-28.log`.
- 07:30Z (codex-crm-22, read-only): P28d intact after P34 — routes d128ec86 with P28d routes present, index cc3f0626, src 106, ledger 34, triggers and gate present, bypass OFF; P28d guarded rollback --check REFUSES (exit 7, pre_p34 newer) as designed. Logged in P28d's DEPLOYMENT_LOG.

## 2026-10-29 — P35_VEHICLE_PLAN_READINESS_2026-10-29 DEPLOYED (codex-crm-f4, owner's exact MANIFEST §A approval)
- All 7 peer sessions gave an all-clear before SSH and were sent a done notice afterwards.
- Upload sha256 74940fe0…; SHA256SUMS b94d79d2… verified on the server (0 failures).
- Step 1 preflight 09:27:44Z: ALL PASS.
  * Isolation I1 READ-COMMITTED (u339720665_sadms@localhost); I2 INFO (no PROCESS privilege); I3 PASS (154 files).
  * Global isolation READ-COMMITTED; init_connect empty.
  * Package code check 7/7.
- Step 2 backup 09:27:57Z: `/home/u339720665/sadms_release_backups/pre_p35_20261029_092757Z`, sums OK.
- Step 3 backend 09:28:18Z: 6 files installed at mode 644; src/ 107 files; 7 routes answered 401 in 5 rounds; isolation PASS; check 7/7.
- Step 4 frontend 09:30:07Z: 69 assets added, 17 identical; index.html 056f2734….
- Step 5 server check 09:30:16Z, single run: SERVER CHECK ALL PASS.
  * Business counts unchanged; ledger 34 (no migration).
  * The switch is ON for 0 companies.
  * HTTP checks pass; isolation PASS; check 7/7.
- Peer read-only confirmations after deployment (all as expected):
  * ShopOrderReportService be7a8825, Controller e6da03e7, ShopOrderReportPage.tsx c050610c (live chunk Di7QBorL d0efb492);
    4 shop-orders routes 401.
  * SalesReportService 78232093, Controller a4b1a19b; sales-report routes 401.
  * Clock 0711f914, DashboardController 52dcc759, OrderController 959444dc (P35).
  * CA files 4a604295 / 96f6e85c / 3d988195 unchanged, controller = backup; ca-export/sales/{profile,preview,batches} 401.
  * Triggers trg_vp_loading_gate and trg_orders_loading_gate present; gate ACTIVE since 2026-10-22 19:19:15Z; 0 bypass
    windows.
  * Live src differs from the pre-P35 backup only in the 5 package files, plus the new controller.
  * P30 staging and the pre_p30 / pre_p33 / pre_p34 backups are present and untouched.
- NOT done (no approval): the switch was not enabled for any company; no plan or order was corrected; the database
  isolation setting was not changed; coupgrade.com and the CRM were not touched.
- Rollback order now P35 → P34 → P33 → P30 → P32 → P29b → P29a → P29 → P28d.
- 9_rollback --check was not run on production after the deployment; it was validated in the rehearsal.
- Pending: the owner's signed-in UI checks (P35 POST_DEPLOY_CHECKLIST A1–A9). Enabling the switch needs a separate
  approval (checklist C).
- Server log: `P35_server_steps_2026-10-29.log`.
- 2026-10-29 09:34:43Z (codex-crm-f4, owner-requested, read-only): P35 `9_rollback.sh pre_p35_20261029_092757Z --check`
  was run after all 7 peer sessions gave an all-clear (done notices sent).
  * **Exit 0**, no refusal: "guard: live = P34 + 6/6 P35 files, routes.php bd196252…, index.html 056f2734… — no other
    deployment found; rollback allowed / CHECK ONLY: nothing changed".
  * The staging SHA256SUMS still verify on the server, and live is unchanged afterwards (index 056f2734, routes
    bd196252, src 107).
  * No rollback was executed.
- Package checksum note: the local package `SHA256SUMS` (b94d79d2…) is kept **unchanged**. It now flags only
  `DEPLOYMENT_LOG.md`, because the post-deploy record was appended to it; the first 19 lines still hash to the listed
  f263da74…. Evidence is in `P35_post_deploy_checksum_evidence_2026-10-29/CHECKSUM_NOTE.md`.

## 2026-11-02 05:49:22–05:50:41Z (server clock) — P36_CA_EXPORT_SALES_IMPORT_2026-11-02 DEPLOYED (codex-crm-cc [c73c4e]) — SERVER CHECK ALL PASS
- The owner's approval text matched MANIFEST §A byte-for-byte. All-clears came from all 8 other sessions: codex-crm-81, -f8, -d9,
  -22, codex-crm-cc [bb4518], SADMS sales report filters, -97 and -f4.
- Upload archive sha256 4ed62ddf…; server `sha256sum -c SHA256SUMS` OK; `_p36.sh` d3c6e9e3, `p36_check.php` 1b63dc32.
- Step 1 PREFLIGHT ALL PASS: src 107 = P35, CA files = P33, routes bd196252, index 056f2734, ledger 34, PhpSpreadsheet 5.9.0,
  PHP 8.2.35, no backup newer than pre_p35.
- Step 2 backup `~/sadms_release_backups/pre_p36_20261102_054937Z`, verified. It lists 12 saved batches, all sha-ok:
  B1–B6 v2, B7–B9 v3, B10–B12 v4.
- Step 3 installed Workbook 1f5e5aa3, Service 78fd3129 and Profile 76cceffb; routes unchanged; 6 routes returned 401 in
  5 rounds (9 s).
  - Functional check 6/6 on live data: 3,027 lines, 133,188 cells = prepare(); sums 3,177,322.60 / 3,042,166.71 = the
    stored invoices.
  - All 12 batches re-download byte-identical; nothing written.
- Step 4: 67 assets added, 19 identical; index.html → 7ee514a3.
- Step 5 SERVER CHECK ALL PASS (single run): 90 files at mode 644; business counts unchanged; the same 6/6 functional check.
- Afterwards, read-only, all unchanged:
  - Clock 0711f914, DashboardController 52dcc759, OrderController 959444dc;
  - ShopOrderReportService be7a8825, ShopOrderReportController e6da03e7;
  - SalesReportService 78232093, SalesReportController a4b1a19b.
  - The 4 /reports/shop-orders routes and /reports/sales-report answer 401.
- Rollback order now: **P36 → P35 → P34 → P33 → P30 → P32 → P29b → P29a → P29 → P28d**. P35's rollback refuses while
  P36's backup is the newest.
- Pending:
  - the owner's signed-in checks (P36 POST_DEPLOY_CHECKLIST A1–A4; B is optional);
  - the CA's real Tally import (C1/C2). No Tally compatibility is claimed.
- Server log: `P36_server_steps_2026-11-02.log`.

## 2026-11-06 21:48:43–21:50:30Z (server clock; 2026-11-07 IST) — P37_VEHICLE_PLAN_FILTERS_INVOICES_VEHICLE_SUMMARY_2026-11-07 DEPLOYED (session <other-session>) — SERVER CHECK ALL PASS
- The owner's approval text matched APPROVAL_WORDING.md. Fresh all-clears (explicit replies before any SSH) from <other-session> and <other-session>; both work only on the separate JGS VPS. Done notices sent afterwards.
- Host in-mum-web1994.main-hosting.eu, user u339720665, app root ~/domains/sadms.shop (domain→path proven by the preflight). Upload archive sha256 0cd2115a…; server `sha256sum -c SHA256SUMS` OK (149 files); SHA256SUMS bcd0dcbe…, tools/_p37.sh 03de39e0…, tools/p37_check.php 491b8f32… as approved.
- Step 1 PREFLIGHT ALL PASS: src 107 = P36, three files = P36 baseline, routes bd196252…, index 7ee514a3…(full hash matched), ledger 34, PHP 8.2.35, PhpSpreadsheet 5.9.0, no later backup.
- Step 2 backup `~/sadms_release_backups/pre_p37_20261106_214858Z`, verified. Counts before: orders 2931, items 7871, invoices 2280, payments 7, stock_movements 6549, vehicle_plans 25, vehicle_plan_orders 63, ledger 34.
- Step 3 backend 21:49:33Z: VehiclePlanController, VehiclePlanSummaryController, routes.php (c70599a1…) installed at mode 644; 401 on all checked routes in 5 rounds (9 s); functional check 6/6 on live data (15 plans for one real vehicle = database; 11 invoice numbers shown, 11 real; read-only).
- Step 4 frontend 21:49:57Z: 68 assets added, 18 identical; index.html -> f062ba6c849366ba64b6b46dbae7020bf2e30173cb8cf9c87aa082518979708a.
- Step 5 SERVER CHECK ALL PASS (single run): src 107 = expected after P37, 90 files at 644, all business counts unchanged, ledger 34 (no migration), HTTP 70/70 files with the package's bytes, 11 routes 401.
- NOT done: no migration, no business data written, no enforcement setting changed; owner's signed-in checks (POST_DEPLOY_CHECKLIST.md) pending. Known untested: production-scale performance (see MANIFEST §8).
- Rollback order now: P37 → P36 → P35 → P34 → P33 → P30 → P32 → P29b → P29a → P29 → P28d. Staged package: ~/release_staging/P37_VEHICLE_PLAN_FILTERS_INVOICES_VEHICLE_SUMMARY_2026-11-07.

## 2026-11-14 15:57:37–16:05:40Z (server clock) — P44_SE_CARDS_ONLY_2026-11-14 DEPLOYED (session hiteshkulkarni-c0) — SERVER CHECK ALL PASS (with one approved, checker-only deviation)
- Owner's approval text matched APPROVAL_WORDING.md exactly. Fresh explicit all-clears (replies before any SSH) from hiteshkulkarni-1a (local security audit), -6a (local website), -9d (read-only SSH only; asked that public_html/staging/ not be deleted or overwritten — untouched, still only default.php). hiteshkulkarni-56 had left the session list and gave none.
- Host in-mum-web1994.main-hosting.eu, user u339720665, app root ~/domains/sadms.shop. Upload archive sha256 315c2038…; server `sha256sum -c SHA256SUMS` OK (227 files); SHA256SUMS ef3a25c3…, tools/_p44.sh 1f88b2ae…, tools/p44_check.php f311bfba… as approved.
- Step 1 PREFLIGHT ALL PASS (src 107 = P37, DashboardController 52dcc759…, routes c70599a1…, index f062ba6c…, ledger 34, no later backup, PHP 8.2.35).
- Step 2 backup `~/sadms_release_backups/pre_p44_20261114_155737Z`, checksums verified.
- Step 3 backend 15:58:02Z: DashboardController.php installed, 70db1e4e…, mode 644, 401 on all checked routes in 5 rounds. **Its read-only functional check FAILED: "companies 1, passed 0 (need 6…)"; the script stopped itself.**
  - Cause (read-only diagnosis): `PHP Fatal error: Uncaught Error: Call to undefined function exec() in tools/p44_check.php:69` — Hostinger's CLI PHP disables exec(); the checker runs itself through exec(). A defect in the checker, not in the installed code (hash correct). The local rehearsal did not show it because exec() works locally.
  - Stopped and reported to the owner. Owner then approved a limited deviation: enable exec() for the CHECKER PROCESS ONLY by a command-line flag; no php.ini, hosting setting, application file or approved tool file changed.
  - Exact override, evidence run (read-only, one company): `php -d disable_functions= tools/p44_check.php ~/domains/sadms.shop check dae0f79d-b2f8-4c9c-bbe2-e4c3bd22e90e` → 6/6 PASS, exit 0.
  - Step 5 was run with a temporary wrapper outside the package (`~/p44_override_bin/php`, put first on PATH for that one run, removed afterwards) that adds `-d disable_functions=` only when the php command line contains `p44_check.php`; all other php calls ran the real /usr/bin/php untouched.
- Before step 4 the owner-required state check passed: P44 backend, P37 index f062ba6c…, backup newest and verified, 0 of 67 new assets present, no intervening deployment.
- Step 4 frontend 16:05:40Z: 67 assets added, 19 identical; index.html → 52346af6d2b5cee00ffb7693c74331a653821d6fb611d002be31a35fb05a8461.
- Step 5 `bash tools/5_post_deploy_server_check.sh ~/sadms_release_backups/pre_p44_20261114_155737Z` (with the wrapper) — SERVER CHECK ALL PASS, every check run: src 107 = expected after P44 (0 differences); routes.php c70599a1…; 88 files at 644, none unreadable; index.php unchanged (52bb17d4…); no previously deployed public file removed or changed except index.html; business counts unchanged (orders 3186, items 8634, invoices 2282, payments 7, stock_movements 6554, vehicle_plans 27, vehicle_plan_orders 65, ledger 34); HTTP GET / = P44 index, entry files + all new assets 70/70 = 200 with the package's bytes; 6 routes 401 signed out; functional check 6/6 on live data — Admin and 23 salesperson logins answer, each card = independent recount of that salesperson's own bookings (23 checked), their sum = Admin card (28 bookings, ₹71,948.07 at the check), split by booker = company total, nothing written.
- Afterwards, read-only: controller 70db1e4e… mode 644, index 52346af6… mode 644 (publicly fetched hash identical), signed-out /dashboard/summary 401, public_html/staging/ unchanged, wrapper removed.
- NOT done / pending: the owner's signed-in checks (P44 POST_DEPLOY_CHECKLIST.md A/B, on a phone); no test transactions created; checker to be fixed separately (no exec()) — the sealed package was not modified. Known untested: real-phone display, production-scale speed.
- Rollback: `bash ~/release_staging/P44_SE_CARDS_ONLY_2026-11-14/tools/9_rollback.sh ~/sadms_release_backups/pre_p44_20261114_155737Z --check`, then without --check (restores exactly P37; refuses if anything newer was deployed). Rollback order now: P44 → P37 → P36 → P35 → P34 → P33 → P30 → P32 → P29b → P29a → P29 → P28d. Staged package: ~/release_staging/P44_SE_CARDS_ONLY_2026-11-14. (tools/9_rollback.sh does not call the checker or exec(), so it needs no override.)
