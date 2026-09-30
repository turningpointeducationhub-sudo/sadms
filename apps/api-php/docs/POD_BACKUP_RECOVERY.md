# POD Backup & Recovery — Vehicle Planning Phase 6E4

Operational documentation for `scripts/backup_pod.sh`. This phase is
infrastructure only — no application/business logic changes.

## What gets backed up, and why both halves are required

Proof-of-Delivery evidence exists as two independent, non-substitutable
pieces:

- **Database rows** (`pod_evidence` metadata, `delivery_events`
  association/exception columns, and the orders/plans they reference) —
  describe *what evidence exists and its status*, but contain no image
  bytes.
- **Private files** under `storage/pod_evidence/` — the actual photo/
  signature bytes, but meaningless without the DB rows that say which
  order/event/status they belong to.

A DB-only backup loses every photo and signature. A files-only backup
loses the ability to say which order a recovered file belongs to, or
whether it was ever legitimately attached. `backup_pod.sh` always
produces both, from the same run, so neither is ever restored without
the other's matching context.

## What each run produces

One directory per calendar day, `~/backups/pod_automated/YYYY-MM-DD/`,
holding one **set** per invocation (multiple runs on the same day get
distinct timestamped filenames, nothing is overwritten):

| File | Contents |
|---|---|
| `sadms_db_<ts>.sql.gz` | Full `mysqldump` of the application database (all tables — not a POD-only subset; see the script's own header comment for why a narrower dump would just trade one insufficiency for another) |
| `pod_evidence_<ts>.tar.gz` | `tar` of `storage/pod_evidence/` exactly as it stood at that moment |
| `manifest_<ts>.txt` | timestamp, hostname, script version, both filenames, both SHA-256 checksums, evidence file count, evidence byte count, `status=SUCCESS` |

All three files are `chmod 600`, owner-only, and the whole
`~/backups/` tree sits outside `public_html/` — never web-accessible.

## Consistency model

This is a **crash-consistent operational backup**, not a fully
transactional filesystem+database snapshot. Ordinary shared hosting
gives no LVM/ZFS-style atomic snapshot across both a MySQL instance and
a filesystem at once. What this script *does* guarantee:

- Both artifacts are captured in the same run, seconds apart.
- The DB dump uses `mysqldump --single-transaction`, so InnoDB tables
  are captured from one consistent point-in-time view rather than
  torn mid-write.
- Both artifacts are verified structurally sound (`gzip -t`, `tar -tzf`,
  and a source-vs-archived file-count check) before the run is ever
  reported as a success — a run that produces a corrupt or incomplete
  artifact is a **failure**, not a partial success.

A POD photo that was mid-upload in the few seconds between the DB dump
and the tar could, in the rarest case, be recorded in the DB as
`ATTACHED` but not yet reflected in that day's evidence tar (or vice
versa for something mid-transaction). This is why recovery — see below
— always requires judgment about *what changed since the backup*, not
blind restoration.

## Recovery scenarios

### A. Evidence-file-only recovery (e.g. one photo file was lost/corrupted)

This is the common case and should almost always be handled narrowly:

1. Identify the most recent `pod_evidence_<ts>.tar.gz` that still
   contains the needed file (evidence paths are stable:
   `storage/pod_evidence/<uuid>/<year>/<month>/<uuid>.<ext>`).
2. Extract **only that file** to a temporary location:
   `tar xzf pod_evidence_<ts>.tar.gz -C /tmp/recover storage/pod_evidence/<path>`.
3. Copy just that one file into the live
   `storage/pod_evidence/<path>` on production, preserving the
   original filename exactly (the DB row's stored path must still
   resolve).
4. Do **not** extract or restore the full archive over the live
   directory — that would silently reintroduce any file that was
   legitimately deleted or replaced since the backup was taken, and
   `PodEvidenceService` never re-derives POD status from the
   filesystem, so a DB row already pointing at a working file must
   not be touched.

### B. Metadata/database recovery considerations

A full `pod_evidence` or `delivery_events` table restore is riskier
than it looks, because those tables share the same database as every
other live business table (orders, payments, invoices, stock, vehicle
plans). **Never blindly restore an old full DB dump over newer business
activity** — doing so would roll back real orders, payments, and stock
movements that happened after the backup.

If POD metadata itself is corrupted or lost (not files, not other
business data):

1. Restore the DB dump into a **separate, scratch** MySQL database
   first (never directly into production) —
   `gunzip -c sadms_db_<ts>.sql.gz | mysql <scratch_db>`.
2. From the scratch database, extract only the specific
   `pod_evidence` / `delivery_events` rows needed, cross-checked
   against production's current `orders`/`vehicle_plan_orders`
   state to confirm those orders/events still exist and haven't been
   superseded.
3. Re-insert only those specific rows into production via a reviewed,
   manual, scoped statement — never a table-level `DROP`/`REPLACE`
   against a live table.
4. If evidence files referenced by recovered rows are also missing,
   pair this with an (A)-style narrow file recovery from the matching
   timestamp's evidence archive.

### C. Full disaster recovery (total data loss)

Only applicable if the live database and/or `storage/pod_evidence/`
are both gone entirely (e.g. account-level failure), not for isolated
POD issues:

1. Restore the most recent verified DB dump to a fresh database
   (`gunzip -c ... | mysql`), confirmed via the same `gzip -t` +
   line-count/table-presence checks this script itself performs.
2. Restore the most recent verified evidence archive: `tar xzf
   pod_evidence_<ts>.tar.gz -C ~/domains/sadms.shop/`.
3. Accept that any business activity between the backup's timestamp
   and the moment of loss is gone — this is an inherent property of
   daily backups on shared hosting, not something this script can
   avoid. The manifest's `timestamp` field tells you exactly how much
   of a gap to expect and communicate.
4. Re-verify the application boots against the restored DB before
   resuming normal operation, and treat the restored `storage/
   pod_evidence/.htaccess` (it's part of the tar) as load-bearing —
   it is what keeps the directory non-web-listable.

## Verified (2026-09-10, production, read-only test)

- `gzip -t` and `tar -tzf` both independently re-verified against a
  live-produced backup, outside the script's own checks.
- DB dump decompresses cleanly; contains `pod_evidence` and
  `delivery_events` table definitions and the exception-flag columns.
- Evidence archive extracts cleanly; extracted file count (5) matches
  the manifest's `evidence_file_count` (5).
- Both SHA-256 checksums, recomputed independently, matched the
  manifest exactly.
- Concurrent-run protection (`flock`) verified: a second invocation
  while the lock is held exits 0 immediately without creating any
  artifacts.
- Failure-path cleanup verified: a run pointed at a deliberately
  broken, fully scratch DB config failed at the `mysqldump` step and
  removed only its own (never-created) artifacts and its own empty
  date directory — real production backups were confirmed untouched
  before and after.
- All test artifacts (`~/tmp_podtest_*`, `~/backups/.recovery_test_*`)
  were self-contained scratch directories, deleted immediately after
  each test. Production DB was never restored to. Production
  `storage/pod_evidence/` file count, sizes, and modification times
  were confirmed unchanged throughout.
