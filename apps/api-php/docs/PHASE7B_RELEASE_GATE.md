# Phase 7B — Partial Delivery Data Foundation: Release Gate

Release-gate review only. Nothing in this document has been executed
against production. No deploy has happened.

## Production drift check (read-only, verified live against production)

- MariaDB version: `11.8.9-MariaDB-log` — identical to the version this
  migration's CHECK-constraint syntax was already proven against in
  Phase 6E3A (`chk_delivery_events_*`, confirmed live in
  `information_schema.TABLE_CONSTRAINTS` on this exact database).
- `delivery_event_items`, `credit_notes`, `credit_note_items` — confirmed
  **do not exist** on production (`SHOW TABLES LIKE ...` empty for all
  three). No name conflict.
- Every column type/FK target the migration assumes was re-verified
  against a fresh `SHOW CREATE TABLE` pulled from production during this
  gate review (not reused from an earlier audit): `orders.id`,
  `order_items.id`, `order_items.quantity`, `invoices.*` money/tax
  columns, `retailers.id`, `tenants.id`, `users.id`, `delivery_events.id`.
  All match byte-for-byte. Zero drift between the migration and current
  production schema.

## Migration safety review

- Contains **only** three `CREATE TABLE IF NOT EXISTS` statements — no
  `ALTER`, `DELETE`, `UPDATE`, `DROP`, `INSERT`, or `TRUNCATE` anywhere in
  the file (grepped explicitly for this gate).
- No generated/virtual columns anywhere (grepped for `GENERATED
  ALWAYS`/`VIRTUAL`/`STORED` — no matches).
- FK dependency graph is a strict DAG, verified by listing every
  `REFERENCES` in the file: `delivery_event_items` and `credit_notes` each
  depend only on pre-existing tables; `credit_note_items` depends on
  `credit_notes`, `order_items`, and `delivery_event_items` — nothing
  depends back on `credit_note_items`. No circularity, and the file's own
  `CREATE TABLE` statement order already respects this (each table is
  created only after everything it references).
- FK `ON DELETE` actions are not novel — each one directly mirrors an
  already-live production pattern: `delivery_event_items`' plain RESTRICT
  FKs mirror `pod_evidence`'s own FKs into `delivery_events`/`orders`;
  `credit_notes.tenant_id`/`order_id` CASCADE mirrors
  `invoices.tenant_id`/`order_id` CASCADE exactly; `credit_note_items
  .credit_note_id` CASCADE mirrors `order_items.order_id` CASCADE exactly.
- Idempotent: applied to the local test database twice in immediate
  succession during this gate review, exit code 0 both times, identical
  resulting schema.

## Per-table review

**`delivery_event_items`** — UUID `id`, `tenant_id`, `delivery_event_id`
FK (RESTRICT), `order_item_id` FK (RESTRICT), `ordered_qty` snapshot,
`delivered_qty`/`rejected_qty`, `rejection_reason`, `return_status`,
`created_at`. All 4 CHECK constraints present and production-compatible
(non-negative quantities; `delivered_qty + rejected_qty <= ordered_qty`;
reason required iff `rejected_qty > 0`; `return_status` consistent with
rejection). `UNIQUE(delivery_event_id, order_item_id)` — confirmed
per-attempt, not global-per-item: the local test suite's own test 2
proves the same `order_item_id` can appear across two separate
`delivery_events` rows (repeat delivery attempts remain possible), while
test 3 proves a second row for the *same* attempt+item is rejected.

**`credit_notes`** — multiple credit notes per order are allowed
(no `UNIQUE(order_id)`, unlike `invoices`; proven by local test 10c).
`credit_note_number` is unique only within `(tenant_id,
credit_note_number)`, matching `invoices.uq_invoice_number`'s exact
shape. `invoice_id`/`order_id`/`retailer_id` FKs point at the correct
tables. Every money/tax column (`subtotal`, `taxable_amount`,
`cgst_amount`, `sgst_amount`, `igst_amount`, `cess_amount`, `round_off`,
`total_amount`) and the `is_inter_state`/`place_of_supply` pair are typed
identically to `invoices`' real production columns. No route, controller,
or service in this codebase writes to this table — grepped and confirmed
zero references outside the migration and the test harness. `status`
(DRAFT/ISSUED/CANCELLED) is inert: nothing ever sets it to anything but
its own `DEFAULT 'DRAFT'`.

**`credit_note_items`** — `CHECK (quantity > 0)` present and verified
(local test 10b). `order_item_id` FK correct. `delivery_event_item_id` FK
is nullable/optional, correctly allowing a credit note line not tied to a
specific delivery attempt (e.g. a future manual adjustment). Tax/rate/
money column shapes (`rate`, `tax_rate`, `cess_rate`, `taxable_amount`,
`cgst_amount`/`sgst_amount`/`igst_amount`/`cess_amount`, `line_total`)
match `order_items`' real production columns exactly. No duplicate or
conflicting unique constraints — only the primary key.

## Legacy safety

`orders`, `invoices`, `delivery_events`, `order_items`, `pod_evidence`,
`payments`, and every stock-related table are structurally untouched —
the migration contains no statement that references them except as an
FK *target* (a read relationship, not a write). No backfill exists or is
planned. Every historical delivery remains valid with zero rows in the
three new tables — `DeliveryItemProgressService::deliveryProgress()`
already handles that case explicitly (a `DELIVERED` order with no rows
reads as `FULL`).

## Test-environment note

`test_delivery6a_bootstrap.php`'s shared cleanup-list edit (adding
`credit_note_items`/`credit_notes`/`delivery_event_items`, for the exact
reason `pod_evidence` was added there previously) is a **test-only**
file. Confirmed directly against production: `find
~/domains/sadms.shop/src ~/domains/sadms.shop -maxdepth 1 -iname
"test_*"` returns nothing — production has never had any `test_*.php`
file at any deployed location, at any point in this engagement. This edit
ships with nothing.

The `test_retailer_destroy_case.php` failure (its own bootstrap targets a
local database, `sadms_f2_test`, that does not exist in this environment)
is confirmed still present, unchanged, and **unrelated** to Phase 7B —
re-verified with the same exact error during this gate's fresh regression
run. Not a Phase 7B regression; not addressed in this phase per explicit
instruction.

## Deployment plan (future — not executed)

1. **DB backup** — run the existing Phase 6E4 backup script manually
   once immediately before migrating: `bash
   ~/domains/sadms.shop/scripts/backup_pod.sh` produces a full `mysqldump`
   (not POD-scoped — it dumps the whole database) plus checksummed
   manifest under `~/backups/pod_automated/`. This is the fastest
   available *verified* full-DB backup mechanism already proven working
   in production (Phase 6E4 gate). A dedicated pre-migration backup
   naming/location is a reasonable enhancement but not required — the
   artifact's content is what matters, and it already covers the whole
   schema.
2. **Schema snapshot** — `SHOW TABLES` + row counts for `orders`,
   `order_items`, `invoices`, `delivery_events`, `pod_evidence` captured
   and saved locally, to diff against post-migration counts in step 6.
3. **Run migration** — `mysql <db> < database/migrations/2026_09_10_partial_delivery_foundation.sql`
   via SSH, exactly as every prior phase's migration in this engagement
   was applied.
4. **Verify all 3 tables** — `SHOW CREATE TABLE` for each of the three
   new tables; confirm columns/constraints/indexes match this gate
   review's documented schema exactly.
5. **Run migration a second time** — confirm exit code 0, confirm `SHOW
   CREATE TABLE` output is byte-identical to step 4 (proves the
   idempotency already verified locally holds in production too).
6. **Verify zero production row changes** — re-run the same `SHOW
   TABLES`/row-count snapshot from step 2 and diff against it; the three
   new tables should show 0 rows (nothing writes to them yet), and every
   pre-existing table's row count must be identical to step 2.
7. **No backend/frontend deployment** — this release is a database
   migration only. No `src/` file changes, no `public_html/` rebuild, no
   Vite build/deploy sequence. Confirmed nothing in this phase touched
   any application file that would require one.

## Rollback guidance (future — not executed)

Because the three new tables are additive, unused (no route/service
writes to them), and empty immediately after migration, the safest
rollback posture if anything appears wrong post-migration is: **do
nothing** — leave the tables in place. They have no foreign key pointing
*into* any existing table's behavior (nothing existing reads or writes
them), so their mere existence cannot affect any current production
feature.

If a genuine migration **defect** is proven (not merely "we changed our
mind about the design") and a clean rollback is truly needed before any
real data has been written to these tables:

```sql
DROP TABLE IF EXISTS credit_note_items;
DROP TABLE IF EXISTS credit_notes;
DROP TABLE IF EXISTS delivery_event_items;
```

in that exact order (children before parents, mirroring the FK
dependency graph documented above). This is safe **only** while all three
tables are empty — confirmed via `SELECT COUNT(*)` on each immediately
before dropping. **Do not drop any of these tables once a future phase
(7C+) has caused real data to exist in them** — at that point, dropping
becomes a real, business-data-destroying action requiring the same
scrutiny as any other production data change, not a routine rollback
step.
